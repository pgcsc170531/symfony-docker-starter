<?php

namespace App\Service\Fees;

use App\Entity\Tenant\Application;
use App\Entity\Tenant\Classroom;
use App\Entity\Tenant\Expense;
use App\Entity\Tenant\Invoice;
use App\Entity\Tenant\Payment;
use App\Entity\Tenant\Student;
use App\Entity\Tenant\StudentAdvance;
use App\Entity\Tenant\Term;
use App\Repository\Tenant\ExpenseRepository;
use App\Repository\Tenant\InvoiceRepository;
use App\Repository\Tenant\PaymentRepository;
use App\Repository\Tenant\StudentDiscountRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one place every fee figure is calculated.
 *
 * Controllers and Twig must never add up money themselves: the day a report
 * and the invoice screen disagree about a balance, the school stops trusting
 * the whole system. Definitions live in
 * docs/payments/FEES-REPORTING-DESIGN.md §3.
 *
 * `invoice.total_amount` is NET of `discount_applied`; gross is
 * `total_amount + discount_applied` (Invoice::getGrossBilled()).
 */
final class FeeReportService
{
    // ── Discount report states ──────────────────────────────────────────
    // The award, the money and the wording are three different facts; these
    // names are how the report says which one is wrong.
    public const DISCOUNT_APPLIED  = 'applied';
    public const DISCOUNT_UNBILLED = 'unbilled';
    public const DISCOUNT_ZERO     = 'zero';
    public const DISCOUNT_ORPHAN   = 'orphan';
    public const DISCOUNT_RENAMED  = 'renamed';

    /**
     * Human labels for the states, used by the filter and the badges.
     *
     * @return array<string, string>
     */
    public static function discountStates(): array
    {
        return [
            self::DISCOUNT_APPLIED  => 'Applied',
            self::DISCOUNT_UNBILLED => 'Assigned — not billed',
            self::DISCOUNT_ZERO     => 'Billed — nothing waived',
            self::DISCOUNT_ORPHAN   => 'Invoice only (award removed)',
            self::DISCOUNT_RENAMED  => 'Rule changed after billing',
        ];
    }

    public function __construct(
        private readonly InvoiceRepository $invoices,
        private readonly StudentDiscountRepository $discounts,
        private readonly PaymentRepository $payments,
        private readonly ExpenseRepository $expenses,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * Headline numbers for a term.
     *
     * Two clocks, never mixed:
     *   • SETTLEMENT (`collected`, by `invoice.term`) — a bill paid from an
     *     advance is settled, so the figure stays whole and `outstanding` keeps
     *     working;
     *   • CASH (`cashReceivedInTerm`, `advancesReceivedInTerm`, by the date the
     *     money moved) — this is the one that reconciles to the bank.
     *
     * `advanceDraws` is the part of `collected` that brought in no new cash.
     * `byChannel` says what the rest was paid with — cash, transfer, POS,
     * online, cheque — and `Advance` last, because that money was banked when
     * the family paid ahead. Money-received figures (the bank view) belong to
     * the collections report, not here.
     *
     * @return array{
     *     netBillable: float, discount: float, collected: float, advanceDraws: float,
     *     cashCollected: float, outstanding: float, credit: float, pending: float,
     *     collectionRate: ?float,
     *     byChannel: list<array{method: string, label: string, amount: float}>
     * }
     */
    public function termTotals(Term $term, bool $includeStore = false): array
    {
        $net = $this->invoices->netBillableForTerm($term, $includeStore);
        $collected = $this->invoices->collectedForTerm($term, $includeStore);
        $advanceDraws = $this->advanceDrawsForTerm($term, $includeStore);

        return [
            'netBillable'    => $net,
            'discount'       => $includeStore ? 0.0 : $this->invoices->discountForTerm($term),
            'collected'      => $collected,
            'advanceDraws'   => $advanceDraws,
            'cashCollected'  => max(0.0, $collected - $advanceDraws),
            'outstanding'    => max(0.0, $net - $collected),
            'credit'         => max(0.0, $collected - $net),
            'pending'        => $this->payments->pendingForTerm($term, $includeStore),
            'collectionRate' => $net > 0.0 ? round($collected / $net * 100, 1) : null,
            'byChannel'      => $includeStore ? [] : $this->collectedByChannel($term),
        ];
    }

    /**
     * What `collected` was paid with: cash, bank transfer, POS, online, cheque,
     * advance — in that order, zero rows dropped.
     *
     * `Advance` is last because it is the only one that is not new cash: the
     * money was banked when the family paid ahead. Its own report lives on
     * /finance/advance.
     *
     * @return list<array{method: string, label: string, amount: float}>
     */
    private function collectedByChannel(Term $term): array
    {
        $rows = $this->em->createQueryBuilder()
            ->select('p.method AS method', 'SUM(p.amount) AS total')
            ->from(Payment::class, 'p')
            ->join('p.invoice', 'i')
            ->andWhere('i.term = :term')
            ->andWhere('i.type = :type')
            ->andWhere('p.status = :confirmed')
            ->setParameter('term', $term)
            ->setParameter('type', Invoice::TYPE_ACADEMIC)
            ->setParameter('confirmed', Payment::STATUS_CONFIRMED)
            ->groupBy('p.method')
            ->getQuery()
            ->getArrayResult();

        $totals = [];
        foreach ($rows as $row) {
            $totals[(string) $row['method']] = round((float) $row['total'], 2);
        }

        // 'ONLINE' is what SettlementService writes for a gateway payment; it
        // has no constant of its own in Payment::METHOD_*.
        $order = [
            Payment::METHOD_CASH,
            Payment::METHOD_TRANSFER,
            Payment::METHOD_POS,
            'ONLINE',
            Payment::METHOD_CHEQUE,
            Payment::METHOD_ADVANCE,
        ];

        $byChannel = [];
        foreach ($order as $method) {
            $amount = $totals[$method] ?? 0.0;
            if ($amount <= 0.005) {
                continue;
            }

            $byChannel[] = [
                'method' => $method,
                // "Advance" alone reads like a channel the desk offered; it is
                // not — the bill was paid FROM money banked earlier.
                'label'  => $method === Payment::METHOD_ADVANCE
                    ? 'Paid from advance'
                    : (Payment::METHOD_LABELS[$method] ?? ucfirst(strtolower($method))),
                'amount' => $amount,
            ];
        }

        return $byChannel;
    }

    /**
     * Families that still owe money for the term, largest balance first.
     *
     * Pupils with no guardian come back as one group with `guardianId = null`
     * and `guardian = 'No guardian assigned'` so they cannot disappear.
     *
     * @return array<int, array{guardianId: ?int, guardian: ?string, phone: ?string, invoiced: float, paid: float, outstanding: float, pupils: int}>
     */
    public function guardianDebtors(?Term $term, ?Classroom $classroom = null): array
    {
        $children = $term !== null
            ? $this->invoices->childBalancesForTerm($term, $classroom)
            : $this->invoices->childBalancesForAllTerms($classroom);

        return $this->groupFamilies($children);
    }

    /**
     * Same list, every term — the "who owes us money, full stop" view.
     *
     * @return array<int, array{guardianId: ?int, guardian: ?string, phone: ?string, invoiced: float, paid: float, outstanding: float, pupils: int}>
     */
    public function guardianDebtorsAllTerms(?Classroom $classroom = null): array
    {
        return $this->groupFamilies($this->invoices->childBalancesForAllTerms($classroom));
    }

    /**
     * @param array<int, array<string, mixed>> $children
     *
     * @return array<int, array{guardianId: ?int, guardian: ?string, phone: ?string, invoiced: float, paid: float, outstanding: float, pupils: int}>
     */
    private function groupFamilies(array $children): array
    {
        $families = [];
        foreach ($children as $child) {
            $key = $child['guardianId'] ?? 0;

            if (!isset($families[$key])) {
                $families[$key] = [
                    'guardianId'  => $child['guardianId'],
                    'guardian'    => $child['guardian'] ?? null,
                    'phone'       => $child['phone'] ?? null,
                    'invoiced'    => 0.0,
                    'paid'        => 0.0,
                    'outstanding' => 0.0,
                    'pupils'      => 0,
                    'children'    => [],
                ];
            }

            $families[$key]['invoiced'] += $child['invoiced'];
            $families[$key]['paid'] += $child['paid'];
            $families[$key]['outstanding'] += $child['outstanding'];
            $families[$key]['pupils']++;
            $families[$key]['children'][] = $child;
        }

        $debtors = [];
        foreach ($families as $family) {
            if ($family['outstanding'] <= 0.0) {
                continue;
            }
            if ($family['guardianId'] === null) {
                $family['guardian'] = 'No guardian assigned';
            }
            $debtors[] = $family;
        }

        usort($debtors, static fn (array $a, array $b): int => $b['outstanding'] <=> $a['outstanding']);

        return $debtors;
    }

    /**
     * One pupil's whole ledger, newest invoice first, with a running balance.
     *
     * @return array{student: Student, term: ?Term, invoices: Invoice[], lines: array<int, array<string, mixed>>, totals: array{net: float, paid: float, pending: float, outstanding: float}}
     */
    public function statement(Student $student, ?Term $term = null, bool $includeStore = false): array
    {
        $invoices = $this->invoices->forStudent($student, $term, $includeStore);

        $lines = [];
        $totals = ['net' => 0.0, 'paid' => 0.0, 'pending' => 0.0, 'outstanding' => 0.0];

        foreach ($invoices as $invoice) {
            $net = $invoice->getNetBillable();
            $paid = (float) $invoice->getPaidAmount();
            $pending = 0.0;

            $lines[] = [
                'date'   => $invoice->getCreatedAt(),
                'label'  => 'Invoice ' . $invoice->getInvoiceNumber(),
                'detail' => ($invoice->getType() === Invoice::TYPE_STORE ? 'Store · ' : '')
                    . ($invoice->getTerm()?->getName() ?? ''),
                'debit'  => $net,
                'credit' => 0.0,
            ];

            $payments = $invoice->getPayments()->toArray();
            usort($payments, static fn (Payment $a, Payment $b): int => ($a->getPaidAt()?->getTimestamp() ?? 0) <=> ($b->getPaidAt()?->getTimestamp() ?? 0));

            foreach ($payments as $payment) {
                if ($payment->getStatus() === Payment::STATUS_PENDING) {
                    $pending += (float) $payment->getAmount();
                    continue;
                }
                if ($payment->getStatus() !== Payment::STATUS_CONFIRMED) {
                    continue;
                }

                $lines[] = [
                    'date'   => $payment->getPaidAt(),
                    'label'  => 'Payment ' . ($payment->getReferenceCode() ?? '#' . $payment->getId()),
                    'detail' => trim(($payment->getMethod() ?? '') . ' ' . ($payment->getReference() ?? '')),
                    'debit'  => 0.0,
                    'credit' => (float) $payment->getAmount(),
                ];
            }

            $totals['net'] += $net;
            $totals['paid'] += $paid;
            $totals['pending'] += $pending;
        }

        usort($lines, static fn (array $a, array $b): int => ($a['date']?->getTimestamp() ?? 0) <=> ($b['date']?->getTimestamp() ?? 0));

        $running = 0.0;
        foreach ($lines as &$line) {
            $running += (float) $line['debit'] - (float) $line['credit'];
            $line['balance'] = $running;
        }
        unset($line);

        $totals['outstanding'] = max(0.0, $totals['net'] - $totals['paid']);

        // A pupil may not have `current_classroom` set (mid-session import), but
        // the invoice itself knows the class they were billed in.
        $classroom = $student->getCurrentClassroom()?->getName();
        if ($classroom === null) {
            foreach (array_reverse($invoices) as $invoice) {
                if ($invoice->getClassroom() !== null) {
                    $classroom = $invoice->getClassroom()->getName();
                    break;
                }
            }
        }

        return [
            'student'   => $student,
            'term'      => $term,
            'invoices'  => $invoices,
            'lines'     => $lines,
            'totals'    => $totals,
            'classroom' => $classroom,
        ];
    }

    /** @return Payment[] */
    public function dailyPayments(\DateTimeImmutable $day): array
    {
        return $this->payments->forDay($day->setTime(0, 0, 0), $day->setTime(23, 59, 59));
    }

    // ──────────────────────────────────────────────────────────────────
    //  Phase 2 — register, reconciliation, matrix, expenses
    // ──────────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $filters
     * @return array{rows: Payment[], total: int, page: int, pages: int, perPage: int}
     */
    public function paymentRegister(array $filters, int $page = 1, int $perPage = 50): array
    {
        return $this->payments->register($filters, $page, $perPage);
    }

    /** @param array<string, mixed> $filters */
    public function paymentRegisterTotals(array $filters): array
    {
        return $this->payments->registerTotals($filters);
    }

    /**
     * R8 — method × status, plus proofs that have waited more than 48 hours.
     *
     * @return array{rows: array<int, array{method: string, status: string, entries: int, total: float}>, stale: Payment[]}
     */
    public function reconciliation(Term $term): array
    {
        $cutoff = (new \DateTimeImmutable())->modify('-48 hours');

        return [
            'rows'  => $this->payments->methodBreakdownForTerm($term),
            'stale' => $this->payments->stalePendingForTerm($term, $cutoff),
        ];
    }

    /**
     * R6 — every pupil in a class, with PAID / PARTIAL / UNPAID / NOT BILLED.
     *
     * Status is derived from the amounts, not trusted from the stored column:
     * a drifted `invoice.status` must not tell a parent they are cleared.
     *
     * @return array{rows: array<int, array{studentId: int, pupil: string, admissionNumber: ?string, invoiceId: ?int, invoiced: float, paid: float, outstanding: float, status: string}>, summary: array{paid: int, partial: int, unpaid: int, notBilled: int, total: int}}
     */
    public function classMatrix(Term $term, Classroom $classroom): array
    {
        $rows = [];
        $summary = ['paid' => 0, 'partial' => 0, 'unpaid' => 0, 'notBilled' => 0, 'total' => 0];

        foreach ($this->invoices->matrixForClass($term, $classroom) as $row) {
            $invoiced = $row['invoiced'];
            $paid = $row['paid'];

            if ($row['invoiceId'] === null) {
                $status = 'NOT BILLED';
                $summary['notBilled']++;
            } elseif ($paid >= $invoiced - 0.01 && $invoiced > 0) {
                $status = 'PAID';
                $summary['paid']++;
            } elseif ($paid > 0) {
                $status = 'PARTIAL';
                $summary['partial']++;
            } else {
                $status = 'UNPAID';
                $summary['unpaid']++;
            }

            $row['status'] = $status;
            $row['outstanding'] = max(0.0, $invoiced - $paid);
            $rows[] = $row;
            $summary['total']++;
        }

        return ['rows' => $rows, 'summary' => $summary];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{rows: Expense[], total: int, page: int, pages: int, perPage: int}
     */
    public function expenseRegister(array $filters, int $page = 1, int $perPage = 50): array
    {
        return $this->expenses->register($filters, $page, $perPage);
    }

    /** @param array<string, mixed> $filters */
    public function expenseRegisterTotals(array $filters): array
    {
        return $this->expenses->totals($filters);
    }

    /**
     * R7 — every scholarship/discount, what it actually waived, and the rows
     * where the award and the bill disagree.
     *
     * A discount exists in three places and they drift apart in real life:
     * the AWARD (`student_discount` — entitlement now), the MONEY
     * (`invoice.discount_applied` — what the bill took off) and the WORDING
     * (`invoice.discount_label` — a snapshot of the rule name when the bill was
     * priced). This report reconciles them and labels every row with a state,
     * because "no discount" and "discount that silently produced ₦0" look
     * identical in a plain total.
     *
     * Counting is by PUPIL, not by invoice: a term can hold a re-issued bill,
     * and the bursar asks "who is on this rule", not "how many documents".
     *
     * @param array{rule?: int|string|null, classroom?: int|null, state?: string, q?: string} $filters
     * @return array{
     *     rows: list<array<string, mixed>>,
     *     totals: array<string, mixed>,
     *     breakdown: list<array<string, mixed>>
     * }
     */
    public function discountReport(?Term $term, array $filters = []): array
    {
        // ── 1. The bills, grouped per pupil ────────────────────────────────
        $bills = [];
        foreach ($this->invoices->discountReportRows($term) as $row) {
            $studentId = (int) $row['studentId'];

            if (!isset($bills[$studentId])) {
                $bills[$studentId] = [
                    'pupil'           => trim($row['firstName'] . ' ' . $row['lastName']),
                    'admissionNumber' => $row['admissionNumber'],
                    'guardian'        => $row['guardian'],
                    'phone'           => $row['phone'],
                    'classId'         => null,
                    'class'           => null,
                    'applied'         => 0.0,
                    'gross'           => 0.0,
                    'net'             => 0.0,
                    'paid'            => 0.0,
                    'invoices'        => [],
                    'labels'          => [],
                    // A bill with real money against it can never be re-priced,
                    // so its wording is history rather than a defect.
                    'settled'         => true,
                ];
            }

            $bill = &$bills[$studentId];

            $discount = (float) $row['discount'];
            $net = (float) $row['net'];
            $paid = (float) $row['paid'];

            if ($bill['classId'] === null && $row['classId'] !== null) {
                $bill['classId'] = (int) $row['classId'];
                $bill['class'] = $row['class'];
            }

            $bill['applied'] += $discount;
            $bill['net'] += $net;
            $bill['gross'] += $net + $discount;
            $bill['paid'] += $paid;
            $bill['invoices'][] = [
                'id'       => (int) $row['invoiceId'],
                'number'   => $row['invoiceNumber'],
                'status'   => $row['status'],
                'discount' => $discount,
            ];

            $label = trim((string) ($row['label'] ?? ''));
            if ($label !== '') {
                $bill['labels'][$label] = true;
            }

            if ((string) $row['status'] !== Invoice::STATUS_PAID || $paid <= 0.005) {
                $bill['settled'] = false;
            }

            unset($bill);
        }

        // ── 2. The awards, joined to those bills ───────────────────────────
        $rows = [];
        $awarded = [];

        foreach ($this->discounts->findAllDetailed() as $assignment) {
            $student = $assignment->getStudent();
            if ($student === null || $student->getId() === null) {
                continue;
            }

            $studentId = (int) $student->getId();
            $awarded[$studentId] = true;
            $rule = $assignment->getDiscountType();
            $bill = $bills[$studentId] ?? null;
            $currentClass = $student->getCurrentClass();

            $row = [
                'studentId'       => $studentId,
                'pupil'           => $student->getFullName(),
                'admissionNumber' => $student->getAdmissionNumber(),
                'guardian'        => $bill['guardian'] ?? $student->getGuardian()?->getFullName(),
                'phone'           => $bill['phone'] ?? $student->getGuardian()?->getPhoneNumber(),
                'classId'         => $bill['classId'] ?? $currentClass?->getId(),
                'class'           => $bill['class'] ?? $currentClass?->getName(),
                'ruleId'          => $rule?->getId(),
                'rule'            => $rule?->getName() ?? 'Discount',
                'mode'            => $rule?->getMode() ?? '—',
                'value'           => $rule?->getValue() ?? '0',
                'scope'           => $rule === null ? '—' : ($rule->isAppliesToAll() ? 'All fees' : 'Tuition'),
                'applied'         => $bill['applied'] ?? 0.0,
                'gross'           => $bill['gross'] ?? 0.0,
                'net'             => $bill['net'] ?? 0.0,
                'paid'            => $bill['paid'] ?? 0.0,
                'invoiceCount'    => count($bill['invoices'] ?? []),
                'invoices'        => $bill['invoices'] ?? [],
                'billed'          => $bill !== null,
                'billedAs'        => $bill ? implode(' · ', array_keys($bill['labels'])) : null,
            ];

            // Does the bill's wording still name this rule? A rename (or an
            // edit to the value) changes the label only on bills that were
            // re-priced, so drift is computed once and shown as evidence.
            $ruleName = $rule?->getName();
            $row['labelDrift'] = false;
            if ($bill !== null && $ruleName !== null && $ruleName !== '') {
                foreach (array_keys($bill['labels']) as $label) {
                    if (!str_starts_with($label, $ruleName . ' (')) {
                        $row['labelDrift'] = true;
                        break;
                    }
                }
            }

            $row['state'] = $this->discountState($row, $bill);

            $rows[] = $row;
        }

        // ── 3. Bills that still carry a discount with no award behind it ───
        // Removing an award does not rewrite an invoice that already went out.
        // That money is real, so it is reported, never dropped.
        foreach ($bills as $studentId => $bill) {
            if (isset($awarded[$studentId]) || $bill['applied'] <= 0.005) {
                continue;
            }

            $rows[] = [
                'studentId'       => $studentId,
                'pupil'           => $bill['pupil'],
                'admissionNumber' => $bill['admissionNumber'],
                'guardian'        => $bill['guardian'],
                'phone'           => $bill['phone'],
                'classId'         => $bill['classId'],
                'class'           => $bill['class'],
                'ruleId'          => null,
                'rule'            => 'Invoice only',
                'mode'            => '—',
                'value'           => '0',
                'scope'           => '—',
                'applied'         => $bill['applied'],
                'gross'           => $bill['gross'],
                'net'             => $bill['net'],
                'paid'            => $bill['paid'],
                'invoiceCount'    => count($bill['invoices']),
                'invoices'        => $bill['invoices'],
                'billed'          => true,
                'billedAs'        => implode(' · ', array_keys($bill['labels'])),
                'labelDrift'      => $bill['labels'] !== [],
                'state'           => self::DISCOUNT_ORPHAN,
            ];
        }

        // ── 4. Filters ─────────────────────────────────────────────────────
        $classroom = isset($filters['classroom']) ? (int) $filters['classroom'] : 0;
        $state = (string) ($filters['state'] ?? '');
        $query = trim((string) ($filters['q'] ?? ''));
        $needle = $query !== '' ? mb_strtolower($query) : null;
        $ruleFilter = $filters['rule'] ?? null;

        // Everything except the rule is applied before the breakdown, so the
        // per-rule table always describes the same population as the list.
        $scoped = array_values(array_filter($rows, static function (array $row) use ($classroom, $state, $needle): bool {
            if ($classroom > 0 && (int) ($row['classId'] ?? 0) !== $classroom) {
                return false;
            }
            if ($state !== '' && $row['state'] !== $state) {
                return false;
            }
            if ($needle !== null) {
                $haystack = mb_strtolower(implode(' ', array_filter([
                    $row['pupil'],
                    $row['admissionNumber'],
                    $row['guardian'],
                    $row['rule'],
                ])));
                if (!str_contains($haystack, $needle)) {
                    return false;
                }
            }

            return true;
        }));

        $breakdown = $this->discountBreakdown($scoped);

        $filtered = array_values(array_filter($scoped, static function (array $row) use ($ruleFilter): bool {
            if ($ruleFilter === null || $ruleFilter === '') {
                return true;
            }
            if ($ruleFilter === 'none') {
                return $row['ruleId'] === null;
            }

            return (int) $row['ruleId'] === (int) $ruleFilter;
        }));

        usort($filtered, static function (array $a, array $b): int {
            $byAmount = $b['applied'] <=> $a['applied'];

            return $byAmount !== 0 ? $byAmount : strcasecmp($a['pupil'], $b['pupil']);
        });

        // ── 5. Totals ──────────────────────────────────────────────────────
        $waived = round(array_sum(array_column($filtered, 'applied')), 2);
        $gross = round(array_sum(array_column($filtered, 'gross')), 2);
        $countState = static fn (string $want): int => count(array_filter(
            $filtered,
            static fn (array $row): bool => $row['state'] === $want
        ));

        return [
            'rows'      => $filtered,
            'breakdown' => $breakdown,
            'totals'    => [
                'waived'      => $waived,
                'gross'       => $gross,
                'pupils'      => count($filtered),
                'awarded'     => count(array_filter($filtered, static fn (array $row): bool => $row['ruleId'] !== null)),
                'billed'      => count(array_filter($filtered, static fn (array $row): bool => $row['billed'])),
                'unbilled'    => $countState(self::DISCOUNT_UNBILLED),
                'zero'        => $countState(self::DISCOUNT_ZERO),
                'orphans'     => $countState(self::DISCOUNT_ORPHAN),
                'renamed'     => $countState(self::DISCOUNT_RENAMED),
                // What the waiver actually cost as a share of the bills it
                // touched — "₦120k waived" means nothing without "out of what".
                'effectiveRate' => $gross > 0.005 ? round($waived / $gross * 100, 1) : null,
            ],
        ];
    }

    /**
     * Per-rule totals for the breakdown table.
     *
     * Keyed on rule id, with invoice-only rows collapsed into one "none"
     * group, so a deleted award still has a line instead of vanishing.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function discountBreakdown(array $rows): array
    {
        $groups = [];
        $totalWaived = 0.0;

        foreach ($rows as $row) {
            $key = $row['ruleId'] === null ? 'none' : 'rule-' . $row['ruleId'];

            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'key'    => $key,
                    'ruleId' => $row['ruleId'],
                    'rule'   => $row['rule'],
                    'mode'   => $row['mode'],
                    'value'  => $row['value'],
                    'scope'  => $row['scope'],
                    'pupils' => 0,
                    'billed' => 0,
                    'waived' => 0.0,
                    'share'  => null,
                ];
            }

            $groups[$key]['pupils']++;
            if ($row['billed']) {
                $groups[$key]['billed']++;
            }
            $groups[$key]['waived'] += $row['applied'];
            $totalWaived += $row['applied'];
        }

        foreach ($groups as &$group) {
            $group['waived'] = round($group['waived'], 2);
            $group['share'] = $totalWaived > 0.005 ? round($group['waived'] / $totalWaived * 100, 1) : null;
        }
        unset($group);

        $groups = array_values($groups);
        usort($groups, static fn (array $a, array $b): int => $b['waived'] <=> $a['waived']);

        return $groups;
    }

    /**
     * Classify one award+bill pair.
     *
     * Order matters: "no bill" beats "nothing waived", because an unbilled pupil
     * has no waiver *yet* — a zero-waiver row is a bill that exists and was not
     * reduced, which is a different problem.
     *
     * @param array<string, mixed>      $row
     * @param array<string, mixed>|null $bill
     */
    private function discountState(array $row, ?array $bill): string
    {
        if ($bill === null) {
            return self::DISCOUNT_UNBILLED;
        }

        if (($row['applied'] ?? 0.0) <= 0.005) {
            return self::DISCOUNT_ZERO;
        }

        // Editing a rule re-prices open bills only. On a settled bill the old
        // wording is a record of what the family was told, not an error.
        if (!$bill['settled'] && ($row['labelDrift'] ?? false)) {
            return self::DISCOUNT_RENAMED;
        }

        return self::DISCOUNT_APPLIED;
    }

    /**
     * R10 — applications with their fee state in a period.
     *
     * @return Application[]
     */
    public function applicationFeeRegister(\DateTimeInterface $from, \DateTimeInterface $to, string $status = '', string $channel = ''): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('a')
            ->from(Application::class, 'a')
            ->andWhere('(a.feePaidAt BETWEEN :from AND :to) OR (a.feePaidAt IS NULL AND a.createdAt BETWEEN :from AND :to)')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('a.createdAt', 'DESC')
            ->setMaxResults(500);

        if ($status !== '') {
            $qb->andWhere('a.feeStatus = :status')->setParameter('status', $status);
        }
        if ($channel !== '') {
            $qb->andWhere('a.feeChannel = :channel')->setParameter('channel', $channel);
        }

        return $qb->getQuery()->getResult();
    }

    /** The term immediately before this one, by start date (or id when undated). */
    public function previousTerm(Term $term): ?Term
    {
        $qb = $this->em->getRepository(Term::class)->createQueryBuilder('t')
            ->andWhere('t.id != :id')
            ->setParameter('id', $term->getId())
            ->setMaxResults(1);

        if ($term->getStartDate() !== null) {
            $qb->andWhere('t.startDate < :start')
               ->setParameter('start', $term->getStartDate())
               ->orderBy('t.startDate', 'DESC');
        } else {
            $qb->orderBy('t.id', 'DESC');
        }

        return $qb->getQuery()->getOneOrNullResult();
    }

    /** @return array<int, array{classId: ?int, class: ?string, pupils: int, billed: float, collected: float, outstanding: float}> */
    public function classCollection(Term $term): array
    {
        return $this->invoices->classCollectionForTerm($term);
    }

    /**
     * The day's cash book.
     *
     * Three different things, deliberately kept apart:
     *   - cash/bank receipts   — confirmed payments that actually brought money in;
     *   - advances received    — money banked today as an advance (no bill yet);
     *   - advance draws        — bills settled from credit banked EARLIER. Not cash.
     *
     * Cash in = cash/bank + advances received. Advance draws are shown as a memo
     * so a bank reconciliation cannot add them twice.
     *
     * @return array{confirmed: array<string, float>, pending: array<string, float>, confirmedTotal: float, pendingTotal: float, advanceTotal: float, cashTotal: float, advancesReceived: float, cashInTotal: float}
     */
    public function dailyCollections(\DateTimeImmutable $day): array
    {
        $totals = $this->payments->dailyByMethod(
            $day->setTime(0, 0, 0),
            $day->setTime(23, 59, 59)
        );

        $advancesReceived = (float) $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(a.amount), 0)')
            ->from(StudentAdvance::class, 'a')
            ->andWhere('a.receivedOn = :day')
            ->andWhere('a.reversedAt IS NULL')
            ->andWhere('a.deletedAt IS NULL')
            ->setParameter('day', $day->setTime(0, 0, 0))
            ->getQuery()
            ->getSingleScalarResult();

        $totals['advancesReceived'] = $advancesReceived;
        $totals['cashInTotal'] = $totals['cashTotal'] + $advancesReceived;

        return $totals;
    }

    /**
     * Expenses in a period, grouped by category.
     *
     * @return array{total: float, entries: int, byCategory: array<string, float>}
     */
    public function expenseTotals(\DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $rows = $this->em->createQueryBuilder()
            ->select('c.name AS category, COUNT(e.id) AS entries, SUM(e.amount) AS total')
            ->from(Expense::class, 'e')
            ->join('e.category', 'c')
            ->andWhere('e.expenseDate BETWEEN :from AND :to')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->groupBy('c.id')
            ->addGroupBy('c.name')
            ->orderBy('SUM(e.amount)', 'DESC')
            ->getQuery()
            ->getArrayResult();

        $byCategory = [];
        $total = 0.0;
        $entries = 0;
        foreach ($rows as $row) {
            $amount = (float) $row['total'];
            $byCategory[(string) $row['category']] = $amount;
            $total += $amount;
            $entries += (int) $row['entries'];
        }

        return ['total' => $total, 'entries' => $entries, 'byCategory' => $byCategory];
    }

    /**
     * Application (form) fees in a period, by status and channel.
     *
     * The money lives on `application.fee_*`, not in `payment` — see
     * FEES-REPORTING-DESIGN §3.2a. Count it exactly once.
     *
     * @return array{paid: float, waived: float, awaiting: float, unpaid: float, byChannel: array<string, float>, applications: int}
     */
    public function applicationFeeTotals(\DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $rows = $this->em->createQueryBuilder()
            ->select('a.feeStatus AS status, a.feeChannel AS channel, COUNT(a.id) AS applications, SUM(COALESCE(a.feeAmount, 0)) AS total')
            ->from(Application::class, 'a')
            ->andWhere('COALESCE(a.feePaidAt, a.createdAt) BETWEEN :from AND :to')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->groupBy('a.feeStatus')
            ->addGroupBy('a.feeChannel')
            ->getQuery()
            ->getArrayResult();

        $totals = [
            'paid'         => 0.0,
            'waived'       => 0.0,
            'awaiting'     => 0.0,
            'unpaid'       => 0.0,
            'byChannel'    => [],
            'applications' => 0,
        ];

        foreach ($rows as $row) {
            $amount = (float) $row['total'];
            $status = (string) $row['status'];
            $totals['applications'] += (int) $row['applications'];

            if ($status === Application::FEE_PAID) {
                $totals['paid'] += $amount;
                $channel = (string) ($row['channel'] ?? 'unknown');
                $totals['byChannel'][$channel] = ($totals['byChannel'][$channel] ?? 0.0) + $amount;
            } elseif ($status === Application::FEE_WAIVED) {
                $totals['waived'] += $amount;
            } elseif ($status === Application::FEE_AWAITING_CONFIRMATION) {
                $totals['awaiting'] += $amount;
            } else {
                $totals['unpaid'] += $amount;
            }
        }

        return $totals;
    }

    /**
     * Income statement for a term.
     *
     * Two bases on purpose:
     *   • accrual — what the term was worth (billed, net of discounts);
     *   • cash    — what actually arrived (confirmed payments).
     * Expenses are the same in both. A school can be profitable on paper and
     * unable to pay salaries; the cash column is the one that pays them.
     *
     * @return array<string, mixed>
     */
    public function incomeStatement(Term $term): array
    {
        $start = $term->getStartDate();
        $end = $term->getEndDate();

        $academicNet = $this->invoices->netBillableForTerm($term);
        $academicCollected = $this->invoices->collectedForTerm($term);
        $allNet = $this->invoices->netBillableForTerm($term, true);
        $allCollected = $this->invoices->collectedForTerm($term, true);

        $periodMissing = $start === null || $end === null;

        $applicationFees = $periodMissing
            ? ['paid' => 0.0, 'waived' => 0.0, 'awaiting' => 0.0, 'unpaid' => 0.0, 'byChannel' => [], 'applications' => 0]
            : $this->applicationFeeTotals($start, $end);

        $expenses = $periodMissing
            ? ['total' => 0.0, 'entries' => 0, 'byCategory' => []]
            : $this->expenseTotals($start, $end);

        $storeNet = max(0.0, $allNet - $academicNet);
        $storeCollected = max(0.0, $allCollected - $academicCollected);
        $advanceDraws = $this->advanceDrawsForTerm($term);

        $accrualIncome = $academicNet + $storeNet + $applicationFees['paid'] + $applicationFees['waived'];
        $cashIncome = $academicCollected + $storeCollected + $applicationFees['paid'];

        return [
            'periodMissing'  => $periodMissing,
            'period'         => ['start' => $start, 'end' => $end],
            'academic'       => [
                'accrued'   => $academicNet,
                'collected' => $academicCollected,
                'outstanding' => max(0.0, $academicNet - $academicCollected),
                'discount'  => $this->invoices->discountForTerm($term),
            ],
            'store'          => [
                'accrued'   => $storeNet,
                'collected' => $storeCollected,
            ],
            'applicationFees' => $applicationFees,
            'income'         => [
                'accrual' => $accrualIncome,
                'cash'    => $cashIncome,
                // Money settled from credit banked in an earlier period. It is
                // real income for this term, but it is NOT cash received now.
                'advanceDraws' => $advanceDraws,
                'cashReceived' => max(0.0, $cashIncome - $advanceDraws),
            ],
            'expenses'       => $expenses,
            'net'            => [
                'accrual' => $accrualIncome - $expenses['total'],
                'cash'    => $cashIncome - $expenses['total'],
            ],
        ];
    }

    /**
     * Advance draws settled against invoices belonging to this term.
     *
     * The money was banked when the advance was recorded, so these amounts are
     * settlement — and income — for the term, but not cash received during it.
     */
    private function advanceDrawsForTerm(Term $term, bool $includeStore = false): float
    {
        $qb = $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(p.amount), 0)')
            ->from(Payment::class, 'p')
            ->join('p.invoice', 'i')
            ->andWhere('i.term = :term')
            ->andWhere('p.status = :confirmed')
            ->andWhere('p.method = :advance')
            ->setParameter('term', $term)
            ->setParameter('confirmed', Payment::STATUS_CONFIRMED)
            ->setParameter('advance', Payment::METHOD_ADVANCE);

        if (!$includeStore) {
            $qb->andWhere('i.type = :type')->setParameter('type', Invoice::TYPE_ACADEMIC);
        }

        return (float) $qb->getQuery()->getSingleScalarResult();
    }
}
