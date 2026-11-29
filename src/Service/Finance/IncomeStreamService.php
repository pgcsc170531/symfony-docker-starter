<?php

namespace App\Service\Finance;

use App\Entity\Tenant\Payment;
use App\Entity\Tenant\RefundRequest;
use App\Entity\Tenant\StudentAdvance;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Every naira that actually arrived in a period — the bank's view.
 *
 * This is the one report that answers "does the bank statement agree with the
 * school?". It is deliberately NOT a fee report: it counts money by the date it
 * moved, never by the bill it paid.
 *
 *   • payments   — confirmed, any method except ADVANCE, by `confirmedAt ?? createdAt`;
 *   • advances   — `student_advance.received_on`, whatever bill they end up paying;
 *   • refunds    — money the school paid back, by `settled_at`, subtracted.
 *
 * A draw from an advance is **not** money in: the cash was banked when the
 * advance was recorded. It is returned as `advanceDraws` so the page can say so
 * in one line instead of hiding the difference between Collected and the bank.
 *
 * Pending payments are excluded on purpose: a claimed slip is not money.
 */
final class IncomeStreamService
{
    /** The screen shows the newest slice; the CSV exports the whole period. */
    public const SCREEN_LIMIT = 300;

    /** What SettlementService writes for a gateway payment. */
    private const METHOD_ONLINE = 'ONLINE';

    /** Cash channels in the order a bursar counts them. */
    private const CHANNELS = [
        Payment::METHOD_CASH,
        Payment::METHOD_TRANSFER,
        Payment::METHOD_POS,
        self::METHOD_ONLINE,
        Payment::METHOD_CHEQUE,
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @return array{
     *     rows: list<array{at: \DateTimeImmutable, payer: string, what: string, channel: string, reference: ?string, amount: float, kind: string}>,
     *     shown: int,
     *     total: int,
     *     channels: list<array{label: string, amount: float}>,
     *     received: float,
     *     advancePortion: float,
     *     refunds: float,
     *     net: float,
     *     advanceDraws: float
     * }
     */
    public function forPeriod(\DateTimeInterface $from, \DateTimeInterface $to, int $limit = self::SCREEN_LIMIT): array
    {
        $start = \DateTimeImmutable::createFromInterface($from)->setTime(0, 0, 0);
        $end = \DateTimeImmutable::createFromInterface($to)->setTime(23, 59, 59);

        $rows = array_merge(
            $this->paymentRows($start, $end),
            $this->advanceRows($start, $end),
            $this->refundRows($start, $end),
        );

        usort($rows, static fn (array $a, array $b): int => $b['at'] <=> $a['at']);

        $channels = $this->channelTotals($start, $end);
        $received = array_sum(array_column($channels, 'amount'));
        $refunds = $this->refundTotal($start, $end);

        $advancePortion = 0.0;
        foreach ($channels as $channel) {
            $advancePortion += $channel['advance'];
        }

        return [
            'rows'           => array_slice($rows, 0, $limit),
            'shown'          => min(count($rows), $limit),
            'total'          => count($rows),
            'channels'       => array_map(
                static fn (array $c): array => ['label' => $c['label'], 'amount' => $c['amount']],
                array_values(array_filter($channels, static fn (array $c): bool => $c['amount'] > 0.005))
            ),
            'received'       => round($received, 2),
            'advancePortion' => round($advancePortion, 2),
            'refunds'        => round($refunds, 2),
            'net'            => round($received - $refunds, 2),
            'advanceDraws'   => $this->advanceDrawTotal($start, $end),
        ];
    }

    /** @return list<array{at: \DateTimeImmutable, payer: string, what: string, channel: string, reference: ?string, amount: float, kind: string}> */
    private function paymentRows(\DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $rows = $this->em->createQueryBuilder()
            ->select(
                'p.amount AS amount',
                'p.method AS method',
                'p.referenceCode AS reference',
                'p.confirmedAt AS confirmedAt',
                'p.createdAt AS createdAt',
                'i.invoiceNumber AS invoiceNumber',
                'i.buyerName AS buyerName',
                'i.type AS invoiceType',
                's.firstName AS firstName',
                's.middleName AS middleName',
                's.lastName AS lastName',
            )
            ->from(Payment::class, 'p')
            ->join('p.invoice', 'i')
            ->leftJoin('i.student', 's')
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
            $method = (string) $row['method'];
            $out[] = [
                'at'        => $this->moment($row['confirmedAt'] ?? null, $row['createdAt'] ?? null),
                'payer'     => $this->name($row) ?? (string) ($row['buyerName'] ?? 'Walk-in customer'),
                'what'      => (string) $row['invoiceNumber'] . ($row['invoiceType'] === 'STORE' ? ' · store' : ''),
                'channel'   => $this->channelLabel($method),
                'reference' => $row['reference'] !== null ? (string) $row['reference'] : null,
                'amount'    => round((float) $row['amount'], 2),
                'kind'      => 'payment',
            ];
        }

        return $out;
    }

    /** @return list<array{at: \DateTimeImmutable, payer: string, what: string, channel: string, reference: ?string, amount: float, kind: string}> */
    private function advanceRows(\DateTimeImmutable $start, \DateTimeImmutable $end): array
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
            )
            ->from(StudentAdvance::class, 'a')
            ->join('a.student', 's')
            ->andWhere('a.receivedOn BETWEEN :start AND :end')
            ->setParameter('start', $start)
            ->setParameter('end', $end)
            ->getQuery()
            ->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'at'        => $this->moment($row['receivedOn'] ?? null, null),
                'payer'     => $this->name($row) ?? '—',
                'what'      => 'Paid in advance',
                'channel'   => $this->channelLabel((string) $row['method']),
                'reference' => $row['reference'] !== null ? (string) $row['reference'] : null,
                'amount'    => round((float) $row['amount'], 2),
                'kind'      => 'advance',
            ];
        }

        return $out;
    }

    /** @return list<array{at: \DateTimeImmutable, payer: string, what: string, channel: string, reference: ?string, amount: float, kind: string}> */
    private function refundRows(\DateTimeImmutable $start, \DateTimeImmutable $end): array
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
            )
            ->from(RefundRequest::class, 'r')
            ->join('r.payment', 'p')
            ->join('p.invoice', 'i')
            ->leftJoin('i.student', 's')
            ->andWhere('r.status = :paid')
            ->andWhere('r.settledAt BETWEEN :start AND :end')
            ->setParameter('paid', RefundRequest::STATUS_PAID)
            ->setParameter('start', $start)
            ->setParameter('end', $end)
            ->getQuery()
            ->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'at'        => $this->moment($row['settledAt'] ?? null, null),
                'payer'     => $this->name($row) ?? (string) ($row['buyerName'] ?? '—'),
                'what'      => 'Refund paid out',
                'channel'   => 'Bank transfer',
                'reference' => $row['transferReference'] !== null ? (string) $row['transferReference'] : null,
                'amount'    => -round((float) $row['amount'], 2),
                'kind'      => 'refund',
            ];
        }

        return $out;
    }

    /**
     * Cash channels with advances folded into the channel they were paid by —
     * a transfer that came in as an advance is still a bank transfer.
     *
     * @return list<array{method: string, label: string, amount: float, advance: float}>
     */
    private function channelTotals(\DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $payments = $this->sumByMethod(Payment::class, 'p', 'p.method', 'COALESCE(p.confirmedAt, p.createdAt)', $start, $end, [
            'p.status = :confirmed' => ['confirmed' => Payment::STATUS_CONFIRMED],
            'p.method != :advance'  => ['advance' => Payment::METHOD_ADVANCE],
        ]);

        $advances = $this->sumByMethod(StudentAdvance::class, 'a', 'a.method', 'a.receivedOn', $start, $end);

        $out = [];
        foreach (self::CHANNELS as $method) {
            $out[] = [
                'method'  => $method,
                'label'   => $this->channelLabel($method),
                'amount'  => round(($payments[$method] ?? 0.0) + ($advances[$method] ?? 0.0), 2),
                'advance' => round($advances[$method] ?? 0.0, 2),
            ];
        }

        return $out;
    }

    /**
     * @param array<string, array<string, string>> $conditions
     * @return array<string, float>
     */
    private function sumByMethod(
        string $entity,
        string $alias,
        string $methodField,
        string $dateField,
        \DateTimeImmutable $start,
        \DateTimeImmutable $end,
        array $conditions = [],
    ): array {
        $qb = $this->em->createQueryBuilder()
            ->select($methodField . ' AS method', 'SUM(' . $alias . '.amount) AS total')
            ->from($entity, $alias)
            ->andWhere($dateField . ' BETWEEN :start AND :end')
            ->setParameter('start', $start)
            ->setParameter('end', $end)
            ->groupBy($methodField);

        foreach ($conditions as $expression => $parameters) {
            $qb->andWhere($expression);
            foreach ($parameters as $name => $value) {
                $qb->setParameter($name, $value);
            }
        }

        $out = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $out[(string) $row['method']] = round((float) $row['total'], 2);
        }

        return $out;
    }

    private function refundTotal(\DateTimeImmutable $start, \DateTimeImmutable $end): float
    {
        return (float) $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(r.amount), 0)')
            ->from(RefundRequest::class, 'r')
            ->andWhere('r.status = :paid')
            ->andWhere('r.settledAt BETWEEN :start AND :end')
            ->setParameter('paid', RefundRequest::STATUS_PAID)
            ->setParameter('start', $start)
            ->setParameter('end', $end)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Bills settled from advance credit in the period — no money moved, so it is
     * a memo that explains why "Collected" and the bank disagree.
     */
    private function advanceDrawTotal(\DateTimeImmutable $start, \DateTimeImmutable $end): float
    {
        return (float) $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(p.amount), 0)')
            ->from(Payment::class, 'p')
            ->andWhere('p.status = :confirmed')
            ->andWhere('p.method = :advance')
            ->andWhere('COALESCE(p.confirmedAt, p.createdAt) BETWEEN :start AND :end')
            ->setParameter('confirmed', Payment::STATUS_CONFIRMED)
            ->setParameter('advance', Payment::METHOD_ADVANCE)
            ->setParameter('start', $start)
            ->setParameter('end', $end)
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function channelLabel(string $method): string
    {
        return $method === self::METHOD_ONLINE
            ? 'Online'
            : (Payment::METHOD_LABELS[$method] ?? ucfirst(strtolower($method)));
    }

    private function moment(mixed $primary, mixed $fallback): \DateTimeImmutable
    {
        $value = $primary ?? $fallback;

        return $value instanceof \DateTimeInterface
            ? \DateTimeImmutable::createFromInterface($value)
            : new \DateTimeImmutable((string) $value);
    }

    /**
     * `Student::getFullName()` is computed, so the query cannot select it — the
     * three columns are put back together here.
     *
     * @param array<string, mixed> $row
     */
    private function name(array $row): ?string
    {
        $first = trim((string) ($row['firstName'] ?? ''));
        if ($first === '') {
            return null;
        }

        $middle = trim((string) ($row['middleName'] ?? ''));
        $last = trim((string) ($row['lastName'] ?? ''));

        return trim($first . ' ' . ($middle !== '' ? $middle . ' ' : '') . $last);
    }
}
