<?php

namespace App\Service\Finance;

use App\Entity\Tenant\Invoice;
use App\Entity\Tenant\Payment;
use App\Entity\Tenant\Student;
use App\Entity\Tenant\StudentAdvance;
use App\Service\Finance\PaymentReferenceGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Money paid ahead, and the invoices it settles.
 *
 * A family hands over a term — or three sessions — in advance. That money is
 * recorded once as a {@see StudentAdvance}, and every invoice raised afterwards
 * for that pupil is **paid from it automatically**, with a real `Payment` row
 * that says so.
 *
 * Two rules keep this auditable:
 *
 *  1. **A draw-down is a payment, not a discount.** The invoice shows the full
 *     fee and a payment against it, because that is what happened: the school
 *     banked the cash months ago. Zeroing the bill instead would hide revenue.
 *  2. **Every draw-down carries the remark.** `Payment.note` states the advance
 *     reference, when the money was received, how, and what it covers — so a
 *     physical audit can match one bank credit to several terms of invoices.
 */
final class AdvancePaymentService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PaymentReferenceGenerator $references,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** What is left of an advance: what was paid, minus what has been drawn. */
    public function balance(StudentAdvance $advance): float
    {
        // A deleted entry never happened, and a reversed receipt created no
        // credit at all — either way there is nothing left to spend.
        if ($advance->isDeleted() || $advance->isReversed()) {
            return 0.0;
        }

        $used = (float) $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(p.amount), 0)')
            ->from(Payment::class, 'p')
            ->andWhere('p.advance = :advance')
            ->andWhere('p.status = :status')
            ->setParameter('advance', $advance)
            ->setParameter('status', Payment::STATUS_CONFIRMED)
            ->getQuery()
            ->getSingleScalarResult();

        /*
         * A draw-down written a moment ago is persisted but NOT flushed, so the
         * SUM above cannot see it yet. Settling several invoices in one action
         * would otherwise spend the same credit once per invoice.
         */
        $used += $this->pendingDraws($advance);

        return round(max(0.0, (float) $advance->getAmount() - $used), 2);
    }

    /** Draws written earlier in this same request, before the flush. */
    private function pendingDraws(StudentAdvance $advance): float
    {
        $pending = 0.0;

        foreach ($this->em->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
            if (!$entity instanceof Payment || $entity->getStatus() !== Payment::STATUS_CONFIRMED) {
                continue;
            }

            $drawnFrom = $entity->getAdvance();
            $sameAdvance = $drawnFrom === $advance
                || ($drawnFrom?->getId() !== null && $drawnFrom->getId() === $advance->getId());

            if ($sameAdvance) {
                $pending += (float) $entity->getAmount();
            }
        }

        return $pending;
    }

    /**
     * Every open advance with money left, oldest first.
     *
     * A family can hand the money over in two or three transfers; that is one
     * credit, not two wallets. The bill must be settled from ALL of them — the
     * first advance was the only one ever looked at, so a pupil who paid ₦10,000
     * and then ₦20,000 left ₦20,000 untouched and the bill still looked unpaid.
     *
     * Only an open advance with money left qualifies; a closed one stops drawing
     * straight away, which is how a refund or a departure is handled.
     *
     * @return list<StudentAdvance>
     */
    public function openAdvancesFor(Student $student): array
    {
        $advances = $this->em->getRepository(StudentAdvance::class)->findBy(
            ['student' => $student, 'isClosed' => false],
            ['id' => 'ASC']
        );

        $open = [];
        foreach ($advances as $advance) {
            if ($advance->isReversed() || $advance->isDeleted()) {
                continue;
            }

            if ($this->balance($advance) > 0.005) {
                $open[] = $advance;
            }
        }

        return $open;
    }

    /** The advance an invoice should be settled from first, if any. */
    public function openAdvanceFor(Student $student): ?StudentAdvance
    {
        return $this->openAdvancesFor($student)[0] ?? null;
    }

    /** Total spendable credit across every open advance on this pupil. */
    public function availableCredit(Student $student): float
    {
        $total = 0.0;

        foreach ($this->openAdvancesFor($student) as $advance) {
            $total += $this->balance($advance);
        }

        return round($total, 2);
    }

    /**
     * Settle an invoice from the pupil's advance credit.
     *
     * Draws from every open advance, oldest first, until the bill is settled or
     * the credit runs out — one payment per advance drawn. Returns the payments
     * written; an empty list means nothing was drawn (no credit, or the invoice
     * is already paid).
     *
     * @return list<Payment>
     */
    public function applyTo(Invoice $invoice): array
    {
        $student = $invoice->getStudent();
        if (!$student instanceof Student) {
            return [];
        }

        if ((float) $invoice->getBalanceDue() <= 0.005) {
            return [];
        }

        $payments = [];

        foreach ($this->openAdvancesFor($student) as $advance) {
            $balanceDue = (float) $invoice->getBalanceDue();
            if ($balanceDue <= 0.005) {
                break;
            }

            $available = $this->balance($advance);
            if ($available <= 0.005) {
                continue;
            }

            // Draw what the credit can cover, never more. A family who paid ₦80,000
            // ahead of an ₦84,600 bill has ₦4,600 left to pay — the school must see
            // that balance rather than an invoice it cannot explain.
            $draw = round(min($available, $balanceDue), 2);
            $remaining = round($balanceDue - $draw, 2);

            if ($remaining > 0.005) {
                $this->logger->info('Advance {ref} part-covers invoice {invoice}: ₦{draw} of ₦{due}.', [
                    'ref' => $advance->getReference(),
                    'invoice' => $invoice->getInvoiceNumber(),
                    'draw' => $draw,
                    'due' => $balanceDue,
                ]);
            }

            $payment = (new Payment())
                ->setInvoice($invoice)
                ->setAdvance($advance)
                ->setAmount(number_format($draw, 2, '.', ''))
                ->setMethod(Payment::METHOD_ADVANCE)
                ->setReferenceCode($this->references->next())
                ->setStatus(Payment::STATUS_CONFIRMED)
                ->setConfirmedAt(new \DateTimeImmutable())
                ->setConfirmedBy($advance->getCreatedBy() ?: 'ADVANCE')
                ->setNote($this->remark($advance, $invoice, $draw, $balanceDue, $remaining));

            $this->em->persist($payment);

            $invoice->setPaidAmount((string) ((float) $invoice->getPaidAmount() + $draw));
            $invoice->setStatus($remaining > 0.005 ? Invoice::STATUS_PARTIAL : Invoice::STATUS_PAID);

            $payments[] = $payment;
        }

        return $payments;
    }

    /**
     * The pupil's unpaid ACADEMIC bills, oldest term first.
     *
     * Store invoices are deliberately excluded: a shop sale at the counter is
     * not school fees, and letting a termly advance swallow it would hide where
     * the money went.
     *
     * @return list<Invoice>
     */
    public function outstandingInvoices(Student $student): array
    {
        /** @var list<Invoice> $invoices */
        $invoices = $this->em->getRepository(Invoice::class)->unpaidAcademicForStudent($student);

        return $invoices;
    }

    /** The line an auditor reads on the invoice. */
    private function remark(StudentAdvance $advance, Invoice $invoice, float $amount, float $due, float $remaining): string
    {
        $received = $advance->getReceivedOn()?->format('j M Y') ?? 'date not recorded';
        $how = StudentAdvance::METHODS[$advance->getMethod()] ?? $advance->getMethod();

        $parts = [
            sprintf('Paid from advance %s', $advance->getReference()),
            sprintf('received %s by %s', $received, strtolower($how)),
        ];

        if ($advance->getCoversNote()) {
            $parts[] = 'covers ' . $advance->getCoversNote();
        }

        if ($advance->getRemark()) {
            $parts[] = trim($advance->getRemark());
        }

        $parts[] = $remaining > 0.005
            ? sprintf(
                'part-covers invoice %s (%s of %s; %s left to pay)',
                $invoice->getInvoiceNumber() ?? 'new invoice',
                '₦' . number_format($amount, 2),
                '₦' . number_format($due, 2),
                '₦' . number_format($remaining, 2)
            )
            : sprintf('settles invoice %s in full (%s)', $invoice->getInvoiceNumber() ?? 'new invoice', '₦' . number_format($amount, 2));

        return implode(' · ', $parts);
    }

    /**
     * Every movement on a pupil's advance credit, oldest first, with a running
     * balance — the statement a parent or an auditor reads.
     *
     * Credits are money the family handed over; debits are what the school used
     * it for. Nothing that was undone is allowed to move the balance: a deleted
     * or reversed receipt is a single grey log line with no money on it, and a
     * draw-down whose invoice payment was cancelled is shown as cancelled — the
     * amount printed struck through, out of the totals — because the office
     * must still be able to see that the bill was once paid from this credit.
     *
     * @return array{
     *     entries: list<array{at: \DateTimeImmutable, type: string, title: string, detail: ?string, reference: ?string, amount: float, balance: float, advance: ?StudentAdvance, payment: ?Payment}>,
     *     credits: float,
     *     debits: float,
     *     balance: float
     * }
     */
    public function ledger(Student $student): array
    {
        /** @var list<StudentAdvance> $advances */
        $advances = $this->em->getRepository(StudentAdvance::class)->findBy(
            ['student' => $student],
            ['id' => 'ASC']
        );

        $entries = [];
        $sequence = 0;

        foreach ($advances as $advance) {
            // A deleted entry never happened: it contributes no credit, no draw
            // and no balance — only a log line saying it was removed, so the
            // cashbook stays clean and the audit trail still shows the removal.
            if ($advance->isDeleted()) {
                $deletedAt = $advance->getDeletedAt() ?? $advance->getCreatedAt();

                $entries[] = [
                    'at' => $deletedAt,
                    'sortAt' => $deletedAt->format('Y-m-d'),
                    'sortSeq' => $sequence++,
                    'type' => 'note',
                    'title' => 'Advance deleted — removed from the cashbook',
                    'detail' => trim(sprintf(
                        'Received %s · %s%s',
                        $advance->getReceivedOn()?->format('j M Y') ?? 'date not set',
                        $advance->getDeletionReason() ?: 'no reason recorded',
                        $advance->getDeletedBy() ? ' · deleted by ' . $advance->getDeletedBy() : ''
                    )),
                    'reference' => $advance->getReference(),
                    'amount' => 0.0,
                    'advance' => $advance,
                    'payment' => null,
                ];

                continue;
            }

            // A reversed receipt is out of the ledger as well: the money went
            // back, so it is no longer a credit and no longer a movement. One
            // log line says it happened and why; nothing moves the balance.
            if ($advance->isReversed()) {
                $reversedAt = $advance->getReversedAt() ?? $advance->getCreatedAt();

                $entries[] = [
                    'at' => $reversedAt,
                    'sortAt' => $reversedAt->format('Y-m-d'),
                    'sortSeq' => $sequence++,
                    'type' => 'note',
                    'title' => 'Advance reversed — removed from the ledger',
                    'detail' => trim(sprintf(
                        'Received %s · reversed %s%s · %s',
                        $advance->getReceivedOn()?->format('j M Y') ?? 'date not set',
                        $reversedAt->format('j M Y'),
                        $advance->getReversedBy() ? ' by ' . $advance->getReversedBy() : '',
                        $advance->getReversalReason() ?: 'no reason recorded'
                    )),
                    'reference' => $advance->getReference(),
                    'amount' => 0.0,
                    'advance' => $advance,
                    'payment' => null,
                ];

                continue;
            }

            $receivedAt = $advance->getReceivedOn() ?? $advance->getCreatedAt();

            $entries[] = [
                'at' => $receivedAt,
                'sortAt' => $receivedAt->format('Y-m-d'),
                'sortSeq' => $sequence++,
                'type' => 'credit',
                'title' => 'Advance received',
                'detail' => trim(sprintf(
                    '%s%s',
                    $advance->getMethodLabel(),
                    $advance->getCoversNote() ? ' · covers ' . $advance->getCoversNote() : ''
                )),
                'reference' => $advance->getReference(),
                'amount' => (float) $advance->getAmount(),
                'advance' => $advance,
                'payment' => null,
            ];

            /** @var list<Payment> $draws */
            $draws = $this->em->getRepository(Payment::class)->findBy(
                ['advance' => $advance],
                ['id' => 'ASC']
            );

            foreach ($draws as $draw) {
                $drawnAt = $draw->getConfirmedAt() ?? $draw->getCreatedAt();

                /*
                 * A draw whose invoice payment was cancelled is NOT money: it is
                 * out of the totals and leaves the balance where it was. It is
                 * still shown, struck through, because the office has to be able
                 * to see that this credit once paid that bill and the payment
                 * was cancelled on the invoice.
                 */
                if ($draw->getStatus() === Payment::STATUS_CANCELLED) {
                    $cancelledAt = $draw->getReversedAt() ?? $drawnAt;

                    $entries[] = [
                        'at' => $cancelledAt,
                        'sortAt' => $cancelledAt->format('Y-m-d'),
                        'sortSeq' => $sequence++,
                        'type' => 'note',
                        'title' => sprintf(
                            'Invoice %s payment cancelled — the money is back on the credit',
                            $draw->getInvoice()?->getInvoiceNumber() ?? '—'
                        ),
                        'detail' => trim(sprintf(
                            '₦%s drawn %s%s · %s',
                            number_format((float) $draw->getAmount(), 2),
                            $drawnAt->format('j M Y'),
                            $draw->getReversedBy() ? ' · cancelled ' . $cancelledAt->format('j M Y') . ' by ' . $draw->getReversedBy() : ' · cancelled ' . $cancelledAt->format('j M Y'),
                            $draw->getReversalReason() ?: 'no reason recorded'
                        )),
                        'reference' => $draw->getReferenceCode(),
                        'amount' => (float) $draw->getAmount(),
                        'advance' => $advance,
                        'payment' => $draw,
                    ];

                    continue;
                }

                $entries[] = [
                    'at' => $drawnAt,
                    'sortAt' => $drawnAt->format('Y-m-d'),
                    'sortSeq' => $sequence++,
                    'type' => 'debit',
                    'title' => sprintf(
                        'Paid invoice %s from this advance',
                        $draw->getInvoice()?->getInvoiceNumber() ?? '—'
                    ),
                    'detail' => $draw->getNote() ?: null,
                    'reference' => $draw->getReferenceCode(),
                    'amount' => (float) $draw->getAmount(),
                    'advance' => $advance,
                    'payment' => $draw,
                ];
            }
        }

        usort($entries, static fn (array $a, array $b): int => [$a['sortAt'], $a['sortSeq']] <=> [$b['sortAt'], $b['sortSeq']]);

        $credits = 0.0;
        $debits = 0.0;
        $running = 0.0;

        foreach ($entries as &$entry) {
            if ($entry['type'] === 'credit') {
                $credits += $entry['amount'];
                $running += $entry['amount'];
            } elseif ($entry['type'] === 'debit') {
                $debits += $entry['amount'];
                $running -= $entry['amount'];
            }

            $entry['balance'] = round($running, 2);
            unset($entry['sortAt'], $entry['sortSeq']);
        }
        unset($entry);

        return [
            'entries' => $entries,
            'credits' => round($credits, 2),
            'debits' => round($debits, 2),
            'balance' => round($running, 2),
        ];
    }

    /**
     * Delete an advance that was never real — it was entered by mistake.
     *
     * Deleting removes it from balances and from every cashbook, so the day book
     * counts only money the school actually banked. The deletion is logged (who,
     * when, why) and the row stays in the database; that is the difference from
     * a reversal, which keeps the entry and posts a contra movement. A reversed
     * receipt may be deleted too — that is how the office wipes a reversal off
     * the pupil's ledger and leaves only the log line. Only an advance with
     * nothing confirmed against it can be deleted: a used advance is undone from
     * the bottom up by reversing its draw-downs on their invoices first.
     *
     * @return array{ok: bool, error: ?string}
     */
    public function delete(StudentAdvance $advance, string $reason, string $actor): array
    {
        $reason = trim($reason);

        if ($advance->isDeleted()) {
            return ['ok' => false, 'error' => 'This advance has already been deleted.'];
        }

        if ($reason === '') {
            return ['ok' => false, 'error' => 'Give the reason. A deletion with no reason is a hole in the audit trail.'];
        }

        $drawn = (float) $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(p.amount), 0)')
            ->from(Payment::class, 'p')
            ->andWhere('p.advance = :advance')
            ->andWhere('p.status = :status')
            ->setParameter('advance', $advance)
            ->setParameter('status', Payment::STATUS_CONFIRMED)
            ->getQuery()
            ->getSingleScalarResult();

        if ($drawn > 0.005) {
            return [
                'ok' => false,
                'error' => sprintf(
                    '₦%s of this advance has already paid invoices. Reverse those draw-down payments on their invoices first, then delete this advance.',
                    number_format($drawn, 2)
                ),
            ];
        }

        $advance->markDeleted($reason, $actor);
        $this->em->flush();

        $this->logger->warning('Advance {ref} deleted: {reason}', [
            'ref' => $advance->getReference(),
            'reason' => $reason,
        ]);

        return ['ok' => true, 'error' => null];
    }

    /**
     * Undo the receipt of an advance: the money was booked by mistake, or handed
     * back to the family.
     *
     * Only an advance with nothing confirmed against it can be reversed — a used
     * advance is undone from the bottom up by reversing its draw-downs at the
     * payment desk (which returns the credit) and then reversing the receipt.
     * The row is never deleted: the reason, the actor and the moment stay on it.
     *
     * @return array{ok: bool, error: ?string}
     */
    public function reverse(StudentAdvance $advance, string $reason, string $actor): array
    {
        $reason = trim($reason);

        if ($advance->isReversed()) {
            return ['ok' => false, 'error' => 'This advance has already been reversed.'];
        }

        if ($reason === '') {
            return ['ok' => false, 'error' => 'Give the reason. A reversal with no reason is a hole in the audit trail.'];
        }

        $drawn = (float) $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(p.amount), 0)')
            ->from(Payment::class, 'p')
            ->andWhere('p.advance = :advance')
            ->andWhere('p.status = :status')
            ->setParameter('advance', $advance)
            ->setParameter('status', Payment::STATUS_CONFIRMED)
            ->getQuery()
            ->getSingleScalarResult();

        if ($drawn > 0.005) {
            return [
                'ok' => false,
                'error' => sprintf(
                    '₦%s of this advance has already paid invoices. Reverse those draw-down payments at the payment desk first (the credit returns), then reverse the receipt.',
                    number_format($drawn, 2)
                ),
            ];
        }

        $advance->markReversed($reason, $actor);
        $this->em->flush();

        $this->logger->warning('Advance {ref} reversed: {reason}', [
            'ref' => $advance->getReference(),
            'reason' => $reason,
        ]);

        return ['ok' => true, 'error' => null];
    }

    /** Allocate the next advance reference, e.g. ADV-2026-0004. */
    public function nextReference(): string
    {
        $year = (new \DateTimeImmutable())->format('Y');
        $count = (int) $this->em->getRepository(StudentAdvance::class)
            ->createQueryBuilder('a')
            ->select('COUNT(a.id)')
            ->getQuery()
            ->getSingleScalarResult();

        do {
            $count++;
            $reference = sprintf('ADV-%s-%04d', $year, $count);
        } while ($this->em->getRepository(StudentAdvance::class)->findOneBy(['reference' => $reference]) !== null);

        return $reference;
    }
}
