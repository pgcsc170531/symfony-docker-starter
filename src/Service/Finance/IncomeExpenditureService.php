<?php

namespace App\Service\Finance;

use App\Entity\Tenant\Invoice;
use App\Entity\Tenant\Payment;
use App\Entity\Tenant\StudentAdvance;
use App\Service\Fees\FeeReportService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The school's income statement, on three clocks.
 *
 * Every money figure in the app is one of these, and none may be guessed at:
 *
 *   • EARNED   — bills raised in the period (`invoice.createdAt`), net of
 *                discounts. What the school was owed.
 *   • SETTLED  — money applied to bills in the period, by ANY method including
 *                advance draws. A bill settled from credit IS settled.
 *   • RECEIVED — money that actually arrived: payments that are not advance
 *                draws, by `confirmedAt ?? createdAt`, plus advances received,
 *                less refunds paid out. This is the bank's number.
 *
 * A draw moves money from the Held clock to the Settled clock. It is never
 * Received — that cash was banked when the advance was recorded.
 *
 * `outstanding` is deliberately NOT `earned − settled` (that breaks as soon as
 * this period's money pays an older bill). It is the unpaid balance of the
 * invoices raised in the period, which is what a family actually still owes.
 *
 * Definitions live in docs/finance/INCOME-REPORTS-REVIEW.md §3.
 */
final class IncomeExpenditureService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly FeeReportService $fees,
    ) {
    }

    /**
     * @return array{
     *     lines: list<array{key: string, label: string, earned: float, settled: float, received: float}>,
     *     totals: array{earned: float, settled: float, received: float},
     *     advancesReceived: float,
     *     advancesHeld: float,
     *     outstanding: float,
     *     applicationFeesWaived: float,
     *     expenses: array{total: float, entries: int, byCategory: array<string, float>},
     *     cashSurplus: float,
     *     earnedSurplus: float
     * }
     */
    public function forPeriod(\DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $start = \DateTimeImmutable::createFromInterface($from)->setTime(0, 0, 0);
        $end = \DateTimeImmutable::createFromInterface($to)->setTime(23, 59, 59);

        $earned = $this->byType(false, $start, $end);
        $settled = $this->byType(true, $start, $end);

        // Application (form) fees never become an invoice; they are paid on the
        // spot, so paid = earned = settled = received. Waived is a memo, never
        // income.
        $applications = $this->fees->applicationFeeTotals($start, $end);
        $applicationPaid = $applications['paid'];

        $lines = [];
        foreach ([
            Invoice::TYPE_ACADEMIC => 'Academic fees',
            Invoice::TYPE_STORE    => 'Store sales',
        ] as $type => $label) {
            $lines[] = [
                'key'      => strtolower($type),
                'label'    => $label,
                'earned'   => round($earned['all'][$type] ?? 0.0, 2),
                'settled'  => round($settled['all'][$type] ?? 0.0, 2),
                'received' => round($settled['cash'][$type] ?? 0.0, 2),
            ];
        }

        $lines[] = [
            'key'      => 'application',
            'label'    => 'Application fees',
            'earned'   => round($applicationPaid, 2),
            'settled'  => round($applicationPaid, 2),
            'received' => round($applicationPaid, 2),
        ];

        $totals = [
            'earned'   => round(array_sum(array_column($lines, 'earned')), 2),
            'settled'  => round(array_sum(array_column($lines, 'settled')), 2),
            'received' => round(array_sum(array_column($lines, 'received')), 2),
        ];

        $advancesReceived = $this->advancesReceived($start, $end);
        $expenses = $this->fees->expenseTotals($start, $end);

        $received = round($totals['received'] + $advancesReceived, 2);

        return [
            'lines'                 => $lines,
            'totals'                => $totals,
            'advancesReceived'      => round($advancesReceived, 2),
            'advancesHeld'          => $this->advancesHeld(),
            'outstanding'           => $this->outstandingForPeriod($start, $end),
            'applicationFeesWaived' => round($applications['waived'], 2),
            'expenses'              => $expenses,
            // The cash view is the one that pays salaries; earned is the other
            // honest lens, and it is shown so nobody mistakes one for the other.
            'cashSurplus'           => round($received - $expenses['total'], 2),
            'earnedSurplus'         => round($totals['earned'] - $expenses['total'], 2),
        ];
    }

    /**
     * Payments in the period grouped by the type of invoice they settled.
     *
     * `all` includes advance draws (settlement); `cash` excludes them, because a
     * draw brought in no money.
     *
     * @return array{all: array<string, float>, cash: array<string, float>}
     */
    private function byType(bool $payments, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        if (!$payments) {
            $rows = $this->em->createQueryBuilder()
                ->select('i.type AS type', 'COALESCE(SUM(i.totalAmount), 0) AS total')
                ->from(Invoice::class, 'i')
                ->andWhere('i.createdAt BETWEEN :start AND :end')
                ->setParameter('start', $start)
                ->setParameter('end', $end)
                ->groupBy('i.type')
                ->getQuery()
                ->getArrayResult();

            $all = [];
            foreach ($rows as $row) {
                $all[(string) $row['type']] = round((float) $row['total'], 2);
            }

            return ['all' => $all, 'cash' => $all];
        }

        $base = fn () => $this->em->createQueryBuilder()
            ->select('i.type AS type', 'COALESCE(SUM(p.amount), 0) AS total')
            ->from(Payment::class, 'p')
            ->join('p.invoice', 'i')
            ->andWhere('p.status = :confirmed')
            ->andWhere('COALESCE(p.confirmedAt, p.createdAt) BETWEEN :start AND :end')
            ->setParameter('confirmed', Payment::STATUS_CONFIRMED)
            ->setParameter('start', $start)
            ->setParameter('end', $end)
            ->groupBy('i.type');

        $map = static function (array $rows): array {
            $out = [];
            foreach ($rows as $row) {
                $out[(string) $row['type']] = round((float) $row['total'], 2);
            }

            return $out;
        };

        $all = $map($base()->getQuery()->getArrayResult());
        $cash = $map(
            $base()
                ->andWhere('p.method != :advance')
                ->setParameter('advance', Payment::METHOD_ADVANCE)
                ->getQuery()
                ->getArrayResult()
        );

        return ['all' => $all, 'cash' => $cash];
    }

    /** Money a family handed over during the period, whatever bill it will pay. */
    private function advancesReceived(\DateTimeImmutable $start, \DateTimeImmutable $end): float
    {
        return (float) $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(a.amount), 0)')
            ->from(StudentAdvance::class, 'a')
            ->andWhere('a.receivedOn BETWEEN :start AND :end')
            // Deleted advances were never received: they stay out of the cashbook.
            ->andWhere('a.deletedAt IS NULL')
            ->setParameter('start', $start)
            ->setParameter('end', $end)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Credit still held: recorded, not yet applied, on advances still open.
     * In the bank, not income — the line that explains Received > Settled.
     */
    private function advancesHeld(): float
    {
        $open = (float) $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(a.amount), 0)')
            ->from(StudentAdvance::class, 'a')
            ->andWhere('a.isClosed = false')
            ->andWhere('a.deletedAt IS NULL')
            ->getQuery()
            ->getSingleScalarResult();

        $drawn = (float) $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(p.amount), 0)')
            ->from(Payment::class, 'p')
            ->join('p.advance', 'a')
            ->andWhere('a.isClosed = false')
            ->andWhere('a.deletedAt IS NULL')
            ->andWhere('p.status = :confirmed')
            ->andWhere('p.method = :advance')
            ->setParameter('confirmed', Payment::STATUS_CONFIRMED)
            ->setParameter('advance', Payment::METHOD_ADVANCE)
            ->getQuery()
            ->getSingleScalarResult();

        return round(max(0.0, $open - $drawn), 2);
    }

    /**
     * What families still owe on the bills raised in this period.
     *
     * Summed from the invoices themselves, not from earned − settled: this
     * period's money may have paid an older bill, and that must not make the
     * bills of this period look settled.
     */
    private function outstandingForPeriod(\DateTimeImmutable $start, \DateTimeImmutable $end): float
    {
        $row = $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(i.totalAmount), 0) AS billed', 'COALESCE(SUM(i.paidAmount), 0) AS paid')
            ->from(Invoice::class, 'i')
            ->andWhere('i.createdAt BETWEEN :start AND :end')
            ->setParameter('start', $start)
            ->setParameter('end', $end)
            ->getQuery()
            ->getSingleResult();

        return round(max(0.0, (float) $row['billed'] - (float) $row['paid']), 2);
    }
}
