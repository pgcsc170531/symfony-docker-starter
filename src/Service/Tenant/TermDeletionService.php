<?php

namespace App\Service\Tenant;

use App\Entity\Tenant\AssessmentScheme;
use App\Entity\Tenant\AttendanceRegister;
use App\Entity\Tenant\BehaviourRating;
use App\Entity\Tenant\FeeImportBatch;
use App\Entity\Tenant\FeeStructure;
use App\Entity\Tenant\FormTeacher;
use App\Entity\Tenant\Invoice;
use App\Entity\Tenant\Payment;
use App\Entity\Tenant\ReportArchive;
use App\Entity\Tenant\ReportShareToken;
use App\Entity\Tenant\ReportVerification;
use App\Entity\Tenant\ResultApproval;
use App\Entity\Tenant\ResultComponentScore;
use App\Entity\Tenant\ResultPrint;
use App\Entity\Tenant\StudentTermAttendance;
use App\Entity\Tenant\StudentTermRemark;
use App\Entity\Tenant\SubjectTeacher;
use App\Entity\Tenant\Term;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Removing a term that was created in error.
 *
 * A term is not a folder: invoices, the fee schedule, teacher assignments and
 * pupil records all hang off it. The only safe deletion is a term that has:
 *
 *   • no money on its bills (no CONFIRMED payment, advance draws included),
 *   • no school records (results, attendance, behaviour, remarks, reports),
 *   • and is not the active term.
 *
 * When those hold, the term's billing scaffolding is removed with it: its
 * invoices, fee schedule, teacher assignments and any non-confirmed payment
 * rows (reversed / declined / pending — never real money). Pupils, guards and
 * advances are untouched.
 *
 * The guard is re-checked inside delete() as well as on the confirmation page:
 * a stale form must not delete a term that gained a payment in the meantime.
 */
final class TermDeletionService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Everything that stops this term being deleted, in words an admin can act on.
     *
     * @return list<array{code: string, message: string}>
     */
    public function blockers(Term $term): array
    {
        $blockers = [];

        if ($term->isActive()) {
            $blockers[] = [
                'code' => 'active',
                'message' => 'This is the active term. Make another term active first.',
            ];
        }

        $payments = $this->em->createQueryBuilder()
            ->select('COUNT(p.id) AS total', 'COALESCE(SUM(p.amount), 0) AS amount')
            ->from(Payment::class, 'p')
            ->join('p.invoice', 'i')
            ->andWhere('i.term = :term')
            ->andWhere('p.status = :confirmed')
            ->setParameter('term', $term)
            ->setParameter('confirmed', Payment::STATUS_CONFIRMED)
            ->getQuery()
            ->getArrayResult()[0] ?? [];

        $count = (int) ($payments['total'] ?? 0);
        if ($count > 0) {
            $blockers[] = [
                'code' => 'payments',
                'message' => sprintf(
                    '%d confirmed payment%s totalling ₦%s are recorded against this term\'s bills. Reverse them first.',
                    $count,
                    $count === 1 ? '' : 's',
                    number_format((float) ($payments['amount'] ?? 0), 2)
                ),
            ];
        }

        $records = [
            ResultComponentScore::class => ['result score row', 'result score rows'],
            ResultApproval::class => ['result approval', 'result approvals'],
            AssessmentScheme::class => ['assessment scheme', 'assessment schemes'],
            AttendanceRegister::class => ['attendance register', 'attendance registers'],
            StudentTermAttendance::class => ['attendance summary', 'attendance summaries'],
            BehaviourRating::class => ['behaviour rating', 'behaviour ratings'],
            StudentTermRemark::class => ['term remark', 'term remarks'],
            ReportArchive::class => ['archived report', 'archived reports'],
            ReportVerification::class => ['report verification code', 'report verification codes'],
            ReportShareToken::class => ['report share link', 'report share links'],
            ResultPrint::class => ['result print run', 'result print runs'],
            FeeImportBatch::class => ['fee import batch', 'fee import batches'],
        ];

        foreach ($records as $class => [$singular, $plural]) {
            $n = (int) $this->em->getRepository($class)->count(['term' => $term]);
            if ($n > 0) {
                $blockers[] = [
                    'code' => 'records',
                    'message' => sprintf(
                        '%d %s exist for this term. A term with school records is history, not a mistake — keep it.',
                        $n,
                        $n === 1 ? $singular : $plural
                    ),
                ];
            }
        }

        return $blockers;
    }

    /**
     * What deleting this term would remove, for the confirmation screen.
     *
     * @return array{invoices: int, billed: float, feeRows: int, subjectAssignments: int, formAssignments: int, payments: int}
     */
    public function summary(Term $term): array
    {
        $row = $this->em->createQueryBuilder()
            ->select('COUNT(i.id) AS total', 'COALESCE(SUM(i.totalAmount), 0) AS billed')
            ->from(Invoice::class, 'i')
            ->andWhere('i.term = :term')
            ->setParameter('term', $term)
            ->getQuery()
            ->getArrayResult()[0] ?? [];

        $nonConfirmedPayments = (int) $this->em->createQueryBuilder()
            ->select('COUNT(p.id)')
            ->from(Payment::class, 'p')
            ->join('p.invoice', 'i')
            ->andWhere('i.term = :term')
            ->andWhere('p.status != :confirmed')
            ->setParameter('term', $term)
            ->setParameter('confirmed', Payment::STATUS_CONFIRMED)
            ->getQuery()
            ->getSingleScalarResult();

        return [
            'invoices' => (int) ($row['total'] ?? 0),
            'billed' => round((float) ($row['billed'] ?? 0), 2),
            'feeRows' => (int) $this->em->getRepository(FeeStructure::class)->count(['term' => $term]),
            'subjectAssignments' => (int) $this->em->getRepository(SubjectTeacher::class)->count(['term' => $term]),
            'formAssignments' => (int) $this->em->getRepository(FormTeacher::class)->count(['term' => $term]),
            'payments' => $nonConfirmedPayments,
        ];
    }

    /** How many confirmed payments sit on this term's bills. */
    public function confirmedPaymentCount(Term $term): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(p.id)')
            ->from(Payment::class, 'p')
            ->join('p.invoice', 'i')
            ->andWhere('i.term = :term')
            ->andWhere('p.status = :confirmed')
            ->setParameter('term', $term)
            ->setParameter('confirmed', Payment::STATUS_CONFIRMED)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * The confirmed payments that stop this term being deleted.
     *
     * The term edit screen lists the first three with a link to each invoice,
     * so the admin can go straight to the receipt that needs reversing instead
     * of hunting for it; the rest are a click away on the term's payments page
     * (the full list is not loaded into the edit form).
     *
     * @return list<array{id: int, invoiceId: ?int, invoiceNumber: ?string, pupil: string, amount: float, method: string, methodLabel: string, paidAt: ?\DateTimeImmutable}>
     */
    public function blockingPayments(Term $term, int $limit = 3, int $offset = 0): array
    {
        $rows = $this->em->createQueryBuilder()
            ->select(
                'p.id AS id',
                'i.id AS invoiceId',
                'i.invoiceNumber AS invoiceNumber',
                'i.buyerName AS buyerName',
                's.firstName AS firstName',
                's.middleName AS middleName',
                's.lastName AS lastName',
                'p.amount AS amount',
                'p.method AS method',
                'p.confirmedAt AS confirmedAt',
                'p.createdAt AS createdAt'
            )
            ->from(Payment::class, 'p')
            ->join('p.invoice', 'i')
            ->leftJoin('i.student', 's')
            ->andWhere('i.term = :term')
            ->andWhere('p.status = :confirmed')
            ->setParameter('term', $term)
            ->setParameter('confirmed', Payment::STATUS_CONFIRMED)
            ->orderBy('p.id', 'ASC')
            ->setFirstResult(max(0, $offset))
            ->setMaxResults(max(1, $limit))
            ->getQuery()
            ->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $name = trim(implode(' ', array_filter([
                (string) ($row['firstName'] ?? ''),
                (string) ($row['middleName'] ?? ''),
                (string) ($row['lastName'] ?? ''),
            ], static fn (string $part): bool => trim($part) !== '')));

            $method = strtoupper((string) ($row['method'] ?? 'CASH'));
            $paidAt = $row['confirmedAt'] ?? $row['createdAt'] ?? null;

            $out[] = [
                'id' => (int) $row['id'],
                'invoiceId' => $row['invoiceId'] !== null ? (int) $row['invoiceId'] : null,
                'invoiceNumber' => $row['invoiceNumber'] !== null ? (string) $row['invoiceNumber'] : null,
                'pupil' => $name !== '' ? $name : ((string) ($row['buyerName'] ?? '') ?: 'Walk-in customer'),
                'amount' => round((float) $row['amount'], 2),
                'method' => $method,
                'methodLabel' => Payment::METHOD_LABELS[$method] ?? ucfirst(strtolower($method)),
                'paidAt' => $paidAt instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($paidAt) : null,
            ];
        }

        return $out;
    }

    /**
     * Delete the term and its billing scaffolding — never pupil records.
     *
     * @return array{invoices: int, billed: float, feeRows: int, subjectAssignments: int, formAssignments: int, payments: int}
     *
     * @throws \DomainException when a blocker is present
     */
    public function delete(Term $term, string $actor): array
    {
        $blockers = $this->blockers($term);
        if ($blockers !== []) {
            throw new \DomainException($blockers[0]['message']);
        }

        $summary = $this->summary($term);
        $termName = (string) $term->getName();
        $termId = (int) $term->getId();

        $connection = $this->em->getConnection();
        $connection->beginTransaction();

        try {
            // Removing an invoice also removes its items and its non-confirmed
            // payments (both are mapped with cascade remove). Confirmed payments
            // were refused above, so no real money is ever deleted here.
            foreach ($this->em->getRepository(Invoice::class)->findBy(['term' => $term]) as $invoice) {
                $this->em->remove($invoice);
            }

            foreach ($this->em->getRepository(FeeStructure::class)->findBy(['term' => $term]) as $fee) {
                $this->em->remove($fee);
            }

            foreach ($this->em->getRepository(SubjectTeacher::class)->findBy(['term' => $term]) as $row) {
                $this->em->remove($row);
            }

            foreach ($this->em->getRepository(FormTeacher::class)->findBy(['term' => $term]) as $row) {
                $this->em->remove($row);
            }

            $this->em->remove($term);
            $this->em->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            $this->em->clear();
            throw $e;
        }

        $this->logger->warning(
            'Term "{term}" (#{id}) deleted by {actor}: {invoices} invoices (₦{billed}), {fees} fee rows, {subject} subject and {form} form-teacher assignments removed.',
            [
                'term' => $termName,
                'id' => $termId,
                'actor' => $actor,
                'invoices' => $summary['invoices'],
                'billed' => number_format($summary['billed'], 2),
                'fees' => $summary['feeRows'],
                'subject' => $summary['subjectAssignments'],
                'form' => $summary['formAssignments'],
            ]
        );

        return $summary;
    }
}
