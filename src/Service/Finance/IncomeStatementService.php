<?php

namespace App\Service\Finance;

use App\Entity\Tenant\Application;
use App\Entity\Tenant\Expense;
use App\Entity\Tenant\Payment;
use App\Entity\Tenant\RefundRequest;
use App\Entity\Tenant\StudentAdvance;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The daily income statement — the school's day book.
 *
 * One row per real movement of money, grouped by the day it happened:
 *
 *   IN   invoice receipts (academic and store), application fees, advances received;
 *   OUT  refunds paid out, and every expense by category (the sub-head).
 *
 * An income row names the pupil the way the office does: full name, admission
 * number, class, invoice and channel. An expense row names the sub-head
 * (category), the brief description (title), the payee and the method.
 *
 * Deliberately excluded:
 *   • advance DRAWS — the cash was banked when the advance was recorded; applying
 *     it to a bill moves nothing (the rule in docs/finance/INCOME-REPORTS-REVIEW.md §3);
 *   • pending / declined / reversed payments — a claim is not money.
 *
 * This is the same "received" clock as {@see IncomeStreamService}, but grouped by
 * day and with the pupil detail needed to read it as a cash book.
 */
final class IncomeStatementService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @return array{
     *     days: list<array{
     *         date: \DateTimeImmutable,
     *         entries: list<array{kind: string, at: \DateTimeImmutable, category: ?string, title: string, detail: string, method: string, amount: float}>,
     *         received: float,
     *         spent: float,
     *         net: float
     *     }>,
     *     totals: array{received: float, spent: float, net: float, receipts: int, expenses: int},
     *     from: \DateTimeImmutable,
     *     to: \DateTimeImmutable
     * }
     */
    public function forPeriod(\DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $start = \DateTimeImmutable::createFromInterface($from)->setTime(0, 0, 0);
        $end = \DateTimeImmutable::createFromInterface($to)->setTime(23, 59, 59);

        $entries = array_merge(
            $this->invoiceReceipts($start, $end),
            $this->applicationFees($start, $end),
            $this->advances($start, $end),
            $this->refunds($start, $end),
            $this->expenses($start, $end),
        );

        $days = [];
        foreach ($entries as $entry) {
            $key = $entry['at']->format('Y-m-d');
            if (!isset($days[$key])) {
                $days[$key] = [
                    'date' => new \DateTimeImmutable($key . ' 00:00:00'),
                    'entries' => [],
                    'received' => 0.0,
                    'spent' => 0.0,
                    'net' => 0.0,
                ];
            }
            $days[$key]['entries'][] = $entry;
        }

        $totals = ['received' => 0.0, 'spent' => 0.0, 'net' => 0.0, 'receipts' => 0, 'expenses' => 0];

        foreach ($days as &$day) {
            // Receipts first (oldest to newest), then refunds, then expenses —
            // the order a cash book is read in.
            usort($day['entries'], static function (array $a, array $b): int {
                $order = ['income' => 0, 'refund' => 1, 'expense' => 2];
                $cmp = ($order[$a['kind']] ?? 9) <=> ($order[$b['kind']] ?? 9);

                return $cmp !== 0 ? $cmp : $a['at']->getTimestamp() <=> $b['at']->getTimestamp();
            });

            foreach ($day['entries'] as $entry) {
                if ($entry['kind'] === 'expense') {
                    $day['spent'] += $entry['amount'];
                    $totals['spent'] += $entry['amount'];
                    ++$totals['expenses'];
                } elseif ($entry['kind'] === 'refund') {
                    $day['received'] -= $entry['amount'];
                    $totals['received'] -= $entry['amount'];
                } else {
                    $day['received'] += $entry['amount'];
                    $totals['received'] += $entry['amount'];
                    ++$totals['receipts'];
                }
            }

            $day['received'] = round($day['received'], 2);
            $day['spent'] = round($day['spent'], 2);
            $day['net'] = round($day['received'] - $day['spent'], 2);
        }
        unset($day);

        usort($days, static fn (array $a, array $b): int => $b['date']->getTimestamp() <=> $a['date']->getTimestamp());

        $totals['received'] = round($totals['received'], 2);
        $totals['spent'] = round($totals['spent'], 2);
        $totals['net'] = round($totals['received'] - $totals['spent'], 2);

        return [
            'days' => $days,
            'totals' => $totals,
            'from' => $start,
            'to' => $end,
        ];
    }

    /**
     * @return list<array{kind: string, at: \DateTimeImmutable, category: ?string, title: string, detail: string, method: string, amount: float}>
     */
    private function invoiceReceipts(\DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $rows = $this->em->createQueryBuilder()
            ->select(
                'p.amount AS amount',
                'p.method AS method',
                'p.confirmedAt AS confirmedAt',
                'p.createdAt AS createdAt',
                'i.invoiceNumber AS invoiceNumber',
                'i.type AS invoiceType',
                'i.buyerName AS buyerName',
                's.firstName AS firstName',
                's.middleName AS middleName',
                's.lastName AS lastName',
                's.admissionNumber AS admissionNumber',
                'c.name AS classroomName'
            )
            ->from(Payment::class, 'p')
            ->join('p.invoice', 'i')
            ->leftJoin('i.student', 's')
            ->leftJoin('i.classroom', 'c')
            ->andWhere('p.status = :confirmed')
            ->andWhere('p.method != :advance')
            ->andWhere('COALESCE(p.confirmedAt, p.createdAt) BETWEEN :start AND :end')
            ->setParameter('confirmed', Payment::STATUS_CONFIRMED)
            ->setParameter('advance', Payment::METHOD_ADVANCE)
            ->setParameter('start', $start)
            ->setParameter('end', $end)
            ->getQuery()
            ->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $name = $this->fullName($row) ?? ((string) ($row['buyerName'] ?? '') ?: 'Walk-in customer');
            $isStore = (string) $row['invoiceType'] === 'STORE';
            $method = $this->channelLabel((string) $row['method']);

            if ($isStore) {
                $title = $name . ' · Store sale';
            } else {
                $parts = array_values(array_filter(
                    [
                        $name,
                        ($row['admissionNumber'] ?? null) !== null ? (string) $row['admissionNumber'] : null,
                        ($row['classroomName'] ?? null) !== null ? (string) $row['classroomName'] : null,
                    ],
                    static fn (?string $part): bool => $part !== null && $part !== ''
                ));
                $title = implode(' · ', $parts);
            }

            $out[] = [
                'kind' => 'income',
                'at' => $this->moment($row['confirmedAt'] ?? null, $row['createdAt'] ?? null),
                'category' => null,
                'title' => $title,
                'detail' => trim((string) $row['invoiceNumber'] . ' · ' . $method),
                'method' => $method,
                'amount' => round((float) $row['amount'], 2),
            ];
        }

        return $out;
    }

    /**
     * @return list<array{kind: string, at: \DateTimeImmutable, category: ?string, title: string, detail: string, method: string, amount: float}>
     */
    private function applicationFees(\DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $rows = $this->em->createQueryBuilder()
            ->select(
                'a.feeAmount AS amount',
                'a.feeChannel AS channel',
                'a.feeReference AS reference',
                'a.feePaidAt AS feePaidAt',
                'a.createdAt AS createdAt',
                'a.firstName AS firstName',
                'a.lastName AS lastName'
            )
            ->from(Application::class, 'a')
            ->andWhere('a.feeStatus = :paid')
            ->andWhere('COALESCE(a.feePaidAt, a.createdAt) BETWEEN :start AND :end')
            ->setParameter('paid', Application::FEE_PAID)
            ->setParameter('start', $start)
            ->setParameter('end', $end)
            ->getQuery()
            ->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $amount = round((float) ($row['amount'] ?? 0), 2);
            if ($amount <= 0.005) {
                continue;
            }

            $name = trim((string) ($row['firstName'] ?? '') . ' ' . (string) ($row['lastName'] ?? ''));
            $channel = $this->applicationChannelLabel((string) ($row['channel'] ?? ''));

            $out[] = [
                'kind' => 'income',
                'at' => $this->moment($row['feePaidAt'] ?? null, $row['createdAt'] ?? null),
                'category' => null,
                'title' => ($name !== '' ? $name . ' · ' : '') . 'Application fee',
                'detail' => trim('Form fee · ' . $channel),
                'method' => $channel,
                'amount' => $amount,
            ];
        }

        return $out;
    }

    /**
     * @return list<array{kind: string, at: \DateTimeImmutable, category: ?string, title: string, detail: string, method: string, amount: float}>
     */
    private function advances(\DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $rows = $this->em->createQueryBuilder()
            ->select(
                'a.amount AS amount',
                'a.method AS method',
                'a.reference AS reference',
                'a.receivedOn AS receivedOn',
                's.firstName AS firstName',
                's.middleName AS middleName',
                's.lastName AS lastName',
                's.admissionNumber AS admissionNumber',
                'c.name AS classroomName'
            )
            ->from(StudentAdvance::class, 'a')
            ->join('a.student', 's')
            ->leftJoin('s.currentClassroom', 'c')
            ->andWhere('a.receivedOn BETWEEN :start AND :end')
            ->setParameter('start', $start)
            ->setParameter('end', $end)
            ->getQuery()
            ->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $title = implode(' · ', array_values(array_filter(
                [
                    $this->fullName($row),
                    ($row['admissionNumber'] ?? null) !== null ? (string) $row['admissionNumber'] : null,
                    ($row['classroomName'] ?? null) !== null ? (string) $row['classroomName'] : null,
                ],
                static fn (?string $part): bool => $part !== null && $part !== ''
            ))) ?: 'Advance received';

            $channel = $this->channelLabel((string) ($row['method'] ?? 'CASH'));
            $reference = trim((string) ($row['reference'] ?? ''));

            $out[] = [
                'kind' => 'income',
                'at' => $this->moment($row['receivedOn'] ?? null),
                'category' => null,
                'title' => $title,
                'detail' => trim('Advance received' . ($reference !== '' ? ' · ' . $reference : '') . ' · ' . $channel),
                'method' => $channel,
                'amount' => round((float) $row['amount'], 2),
            ];
        }

        return $out;
    }

    /**
     * @return list<array{kind: string, at: \DateTimeImmutable, category: ?string, title: string, detail: string, method: string, amount: float}>
     */
    private function refunds(\DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $rows = $this->em->createQueryBuilder()
            ->select(
                'r.amount AS amount',
                'r.settledAt AS settledAt',
                'r.transferReference AS transferReference',
                'i.buyerName AS buyerName',
                's.firstName AS firstName',
                's.middleName AS middleName',
                's.lastName AS lastName',
                's.admissionNumber AS admissionNumber',
                'c.name AS classroomName'
            )
            ->from(RefundRequest::class, 'r')
            ->join('r.payment', 'p')
            ->join('p.invoice', 'i')
            ->leftJoin('i.student', 's')
            ->leftJoin('i.classroom', 'c')
            ->andWhere('r.status = :paid')
            ->andWhere('r.settledAt BETWEEN :start AND :end')
            ->setParameter('paid', RefundRequest::STATUS_PAID)
            ->setParameter('start', $start)
            ->setParameter('end', $end)
            ->getQuery()
            ->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $name = $this->fullName($row) ?? ((string) ($row['buyerName'] ?? '') ?: 'Walk-in customer');
            $reference = trim((string) ($row['transferReference'] ?? ''));

            $out[] = [
                'kind' => 'refund',
                'at' => $this->moment($row['settledAt'] ?? null),
                'category' => null,
                'title' => $name . ' · Refund paid out',
                'detail' => trim('Refund' . ($reference !== '' ? ' · ' . $reference : '')),
                'method' => 'Bank transfer',
                'amount' => round((float) $row['amount'], 2),
            ];
        }

        return $out;
    }

    /**
     * @return list<array{kind: string, at: \DateTimeImmutable, category: ?string, title: string, detail: string, method: string, amount: float}>
     */
    private function expenses(\DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $rows = $this->em->createQueryBuilder()
            ->select(
                'e.amount AS amount',
                'e.title AS title',
                'e.payee AS payee',
                'e.method AS method',
                'e.expenseDate AS expenseDate',
                'c.name AS category'
            )
            ->from(Expense::class, 'e')
            ->join('e.category', 'c')
            ->andWhere('e.expenseDate BETWEEN :start AND :end')
            ->setParameter('start', $start)
            ->setParameter('end', $end)
            ->orderBy('e.expenseDate', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $category = (string) $row['category'];
            $title = trim((string) $row['title']);
            $payee = trim((string) ($row['payee'] ?? ''));
            $method = $this->channelLabel((string) ($row['method'] ?? 'CASH'));

            $detailParts = [];
            if ($payee !== '') {
                $detailParts[] = 'Paid to ' . $payee;
            }
            $detailParts[] = $method;

            $out[] = [
                'kind' => 'expense',
                'at' => $this->moment($row['expenseDate'] ?? null),
                'category' => $category,
                'title' => $title !== '' ? $title : $category,
                'detail' => implode(' · ', $detailParts),
                'method' => $method,
                'amount' => round((float) $row['amount'], 2),
            ];
        }

        return $out;
    }

    private function channelLabel(string $method): string
    {
        $method = strtoupper(trim($method));

        if ($method === 'ONLINE') {
            return 'Online';
        }

        return Payment::METHOD_LABELS[$method] ?? ($method !== '' ? ucfirst(strtolower($method)) : '—');
    }

    private function applicationChannelLabel(string $channel): string
    {
        return match ($channel) {
            Application::CHANNEL_CASH => 'Cash',
            Application::CHANNEL_OFFLINE => 'Bank transfer',
            Application::CHANNEL_ONLINE => 'Online',
            default => $channel !== '' ? ucfirst(str_replace('_', ' ', $channel)) : '—',
        };
    }

    private function moment(mixed $primary, mixed $fallback = null): \DateTimeImmutable
    {
        $value = $primary ?? $fallback;

        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value);
        }

        if ($value === null || $value === '') {
            return new \DateTimeImmutable();
        }

        return new \DateTimeImmutable((string) $value);
    }

    /**
     * `Student::getFullName()` is computed, so the query selects the parts.
     *
     * @param array<string, mixed> $row
     */
    private function fullName(array $row): ?string
    {
        $first = trim((string) ($row['firstName'] ?? ''));
        if ($first === '') {
            return null;
        }

        $middle = trim((string) ($row['middleName'] ?? ''));
        $last = trim((string) ($row['lastName'] ?? ''));

        return trim($first . ($middle !== '' ? ' ' . $middle : '') . ($last !== '' ? ' ' . $last : ''));
    }
}
