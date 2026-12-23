<?php

namespace App\Tests\Service\Finance;

use App\Entity\Tenant\Invoice;
use App\Entity\Tenant\Payment;
use App\Entity\Tenant\Student;
use App\Entity\Tenant\StudentAdvance;
use App\Service\Finance\AdvancePaymentService;
use App\Service\Finance\PaymentReferenceGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Money paid ahead must settle a bill as a REAL payment.
 *
 * The expensive mistake this guards against is settling a term from an advance
 * by zeroing the invoice: the school then has a ₦0 bill and no record of the
 * revenue, and a physical audit cannot match the bank credit to anything. Every
 * assertion here therefore checks the `Payment` row as well as the invoice.
 */
final class AdvancePaymentServiceTest extends TestCase
{
    public function testItSettlesTheBillInFullFromAnAdvance(): void
    {
        $student = $this->student();
        $advance = $this->advance($student, 60_000.0);
        $invoice = $this->invoice($student, 50_000.0);

        $payments = $this->service($advance)->applyTo($invoice);

        self::assertCount(1, $payments);
        $payment = $payments[0];
        self::assertSame(Payment::METHOD_ADVANCE, $payment->getMethod());
        self::assertSame(Payment::STATUS_CONFIRMED, $payment->getStatus());
        self::assertSame('ADV-2026-0001', $payment->getAdvance()?->getReference());
        self::assertEqualsWithDelta(50_000.0, (float) $payment->getAmount(), 0.001);

        // What the auditor reads: the credit, when it arrived, and what it paid.
        self::assertStringContainsString('Paid from advance ADV-2026-0001', (string) $payment->getNote());
        self::assertStringContainsString('received 12 Sep 2026 by cash', (string) $payment->getNote());
        self::assertStringContainsString('settles invoice INV-2026-0001 in full', (string) $payment->getNote());

        self::assertSame(Invoice::STATUS_PAID, $invoice->getStatus());
        self::assertEqualsWithDelta(50_000.0, (float) $invoice->getPaidAmount(), 0.001);
    }

    public function testItPartCoversAndStatesTheShortfall(): void
    {
        $student = $this->student();
        $advance = $this->advance($student, 20_000.0);
        $invoice = $this->invoice($student, 50_000.0);

        $payments = $this->service($advance)->applyTo($invoice);

        self::assertCount(1, $payments);
        $payment = $payments[0];
        self::assertEqualsWithDelta(20_000.0, (float) $payment->getAmount(), 0.001);

        self::assertStringContainsString('part-covers invoice INV-2026-0001', (string) $payment->getNote());
        self::assertStringContainsString('₦30,000.00 left to pay', (string) $payment->getNote());

        // The shortfall is still owed — never hidden by rounding the bill away.
        self::assertSame(Invoice::STATUS_PARTIAL, $invoice->getStatus());
        self::assertEqualsWithDelta(30_000.0, $invoice->getBalanceDue(), 0.001);
    }

    public function testNoAdvanceChangesNothing(): void
    {
        $student = $this->student();
        $invoice = $this->invoice($student, 50_000.0);

        self::assertSame([], $this->service(null)->applyTo($invoice));
        self::assertSame(Invoice::STATUS_UNPAID, $invoice->getStatus());
        self::assertEqualsWithDelta(0.0, (float) $invoice->getPaidAmount(), 0.001);
    }

    public function testAnAlreadyPaidBillIsNeverDrawnTwice(): void
    {
        $student = $this->student();
        $advance = $this->advance($student, 60_000.0);

        $invoice = $this->invoice($student, 50_000.0)
            ->setPaidAmount('50000.00')
            ->setStatus(Invoice::STATUS_PAID);

        self::assertSame([], $this->service($advance)->applyTo($invoice));
        self::assertEqualsWithDelta(50_000.0, (float) $invoice->getPaidAmount(), 0.001);
    }

    public function testAClosedAdvanceIsNotUsed(): void
    {
        $student = $this->student();
        $advance = $this->advance($student, 60_000.0)->setIsClosed(true);
        $invoice = $this->invoice($student, 50_000.0);

        self::assertSame([], $this->service($advance)->applyTo($invoice));
        self::assertSame(Invoice::STATUS_UNPAID, $invoice->getStatus());
    }

    public function testAnAdvanceAlreadySpentIsNotUsed(): void
    {
        $student = $this->student();
        $advance = $this->advance($student, 60_000.0);
        $invoice = $this->invoice($student, 50_000.0);

        // ₦60,000 received, ₦60,000 already drawn: nothing is left.
        self::assertSame([], $this->service($advance, used: 60_000.0)->applyTo($invoice));
        self::assertSame(Invoice::STATUS_UNPAID, $invoice->getStatus());
    }

    public function testADeletedAdvanceIsNeverUsed(): void
    {
        $student = $this->student();

        // Entered by mistake, then deleted: the money never arrived, so the
        // bill it would have paid must stay unpaid and no cashbook line exists.
        $advance = $this->advance($student, 60_000.0)->markDeleted('Entered twice', 'bursar@gakonline.ng');
        $invoice = $this->invoice($student, 50_000.0);

        self::assertSame([], $this->service($advance)->applyTo($invoice));
        self::assertSame(Invoice::STATUS_UNPAID, $invoice->getStatus());
        self::assertEqualsWithDelta(0.0, (float) $invoice->getPaidAmount(), 0.001);
    }

    public function testSeveralBillsNeverSpendTheSameCreditTwice(): void
    {
        $student = $this->student();
        $advance = $this->advance($student, 60_000.0);

        $first = $this->invoice($student, 50_000.0)->setInvoiceNumber('INV-2026-0001');
        $second = $this->invoice($student, 50_000.0)->setInvoiceNumber('INV-2026-0002');
        $third = $this->invoice($student, 50_000.0)->setInvoiceNumber('INV-2026-0003');

        $service = $this->service($advance);

        self::assertCount(1, $service->applyTo($first));

        // Only ₦10,000 of the ₦60,000 is left — the ₦50,000 above is persisted
        // but not flushed, and must still count against the credit.
        $secondPayments = $service->applyTo($second);
        self::assertCount(1, $secondPayments);
        $secondPayment = $secondPayments[0];
        self::assertEqualsWithDelta(10_000.0, (float) $secondPayment->getAmount(), 0.001);
        self::assertSame(Invoice::STATUS_PARTIAL, $second->getStatus());

        // The credit is gone: the third bill is untouched.
        self::assertSame([], $service->applyTo($third));
        self::assertSame(Invoice::STATUS_UNPAID, $third->getStatus());
    }

    public function testABillIsSettledFromEveryAdvanceTheFamilyPaid(): void
    {
        $student = $this->student();

        // A family that paid in two transfers: ₦10,000 in September, ₦20,000 in
        // October. The bill is ₦25,000 — more than either advance holds.
        $first = $this->advance($student, 10_000.0)->setReference('ADV-2026-0001');
        $second = $this->advance($student, 20_000.0)
            ->setReference('ADV-2026-0002')
            ->setReceivedOn(new \DateTimeImmutable('2026-10-03'));

        $invoice = $this->invoice($student, 25_000.0);

        $payments = $this->service([$first, $second])->applyTo($invoice);

        self::assertCount(2, $payments);

        // Oldest advance first, then the next, until the bill is settled.
        self::assertSame('ADV-2026-0001', $payments[0]->getAdvance()?->getReference());
        self::assertEqualsWithDelta(10_000.0, (float) $payments[0]->getAmount(), 0.001);

        self::assertSame('ADV-2026-0002', $payments[1]->getAdvance()?->getReference());
        self::assertEqualsWithDelta(15_000.0, (float) $payments[1]->getAmount(), 0.001);

        self::assertSame(Invoice::STATUS_PAID, $invoice->getStatus());
        self::assertEqualsWithDelta(25_000.0, (float) $invoice->getPaidAmount(), 0.001);
    }

    public function testAReversedReceiptIsOnlyALogLineInTheLedger(): void
    {
        $student = $this->student();

        // ₦100,000 genuinely received and drawn; a second ₦50,000 entered by
        // mistake and reversed. The ledger reports ₦100,000 in, ₦60,000 out and
        // ₦40,000 left: the reversed receipt is a grey log line, not money.
        $live = $this->advance($student, 100_000.0)->setReference('ADV-2026-0001');
        $reversed = $this->advance($student, 50_000.0)
            ->setReference('ADV-2026-0002')
            ->markReversed('Entered twice', 'head@gakonline.ng');

        $draw = (new Payment())
            ->setAmount('60000.00')
            ->setMethod(Payment::METHOD_ADVANCE)
            ->setStatus(Payment::STATUS_CONFIRMED)
            ->setReferenceCode('2611001')
            ->setConfirmedAt(new \DateTimeImmutable('2026-09-14'))
            ->setAdvance($live)
            ->setInvoice($this->invoice($student, 60_000.0)->setInvoiceNumber('INV-2026-0002'));

        $ledger = $this->ledger([$live, $reversed], ['ADV-2026-0001' => [$draw]])->ledger($student);

        self::assertEqualsWithDelta(100_000.0, $ledger['credits'], 0.001);
        self::assertEqualsWithDelta(60_000.0, $ledger['debits'], 0.001);
        self::assertEqualsWithDelta(40_000.0, $ledger['balance'], 0.001);

        $notes = array_values(array_filter($ledger['entries'], static fn (array $e): bool => $e['type'] === 'note'));
        self::assertCount(1, $notes);
        self::assertSame('ADV-2026-0002', $notes[0]['reference']);
        self::assertStringContainsString('Entered twice', (string) $notes[0]['detail']);
    }

    public function testACancelledDrawStaysVisibleButMovesNothing(): void
    {
        $student = $this->student();
        $advance = $this->advance($student, 100_000.0)->setReference('ADV-2026-0001');

        // The draw was reversed on its invoice: the office must still see that
        // the bill was once paid from this credit, but no naira may move.
        $draw = (new Payment())
            ->setAmount('60000.00')
            ->setMethod(Payment::METHOD_ADVANCE)
            ->setStatus(Payment::STATUS_CANCELLED)
            ->setReferenceCode('2611001')
            ->setConfirmedAt(new \DateTimeImmutable('2026-09-14'))
            ->setReversedAt(new \DateTimeImmutable('2026-09-20'))
            ->setReversedBy('head@gakonline.ng')
            ->setReversalReason('Recorded against the wrong pupil')
            ->setAdvance($advance)
            ->setInvoice($this->invoice($student, 60_000.0)->setInvoiceNumber('INV-2026-0002'));

        $ledger = $this->ledger([$advance], ['ADV-2026-0001' => [$draw]])->ledger($student);

        self::assertEqualsWithDelta(100_000.0, $ledger['credits'], 0.001);
        self::assertEqualsWithDelta(0.0, $ledger['debits'], 0.001);
        self::assertEqualsWithDelta(100_000.0, $ledger['balance'], 0.001);

        $notes = array_values(array_filter($ledger['entries'], static fn (array $e): bool => $e['type'] === 'note'));
        self::assertCount(1, $notes);
        self::assertSame($draw, $notes[0]['payment']);
        self::assertEqualsWithDelta(60_000.0, $notes[0]['amount'], 0.001);
        self::assertStringContainsString('INV-2026-0002', $notes[0]['title']);
    }

    public function testADeletedReceiptLeavesNoTraceInTheLedger(): void
    {
        $student = $this->student();

        // ₦69,000 entered twice and deleted: the pupil's statement must not even
        // mention it — the register's deletion log is where it is on record.
        $live = $this->advance($student, 100_000.0)->setReference('ADV-2026-0001');
        $deleted = $this->advance($student, 69_000.0)
            ->setReference('ADV-2026-0002')
            ->markDeleted('Entered twice', 'saminu@edus.ng');

        $ledger = $this->ledger([$live, $deleted], [])->ledger($student);

        self::assertEqualsWithDelta(100_000.0, $ledger['credits'], 0.001);
        self::assertEqualsWithDelta(0.0, $ledger['debits'], 0.001);
        self::assertEqualsWithDelta(100_000.0, $ledger['balance'], 0.001);

        self::assertCount(1, $ledger['entries']);
        self::assertSame('ADV-2026-0001', $ledger['entries'][0]['reference']);
    }

    private function student(): Student
    {
        return (new Student())->setFirstName('Aisha')->setLastName('Bello');
    }

    private function advance(Student $student, float $amount): StudentAdvance
    {
        return (new StudentAdvance())
            ->setStudent($student)
            ->setAmount(number_format($amount, 2, '.', ''))
            ->setReference('ADV-2026-0001')
            ->setMethod(StudentAdvance::METHOD_CASH)
            ->setReceivedOn(new \DateTimeImmutable('2026-09-12'))
            ->setCreatedBy('bursar@gakonline.ng');
    }

    private function invoice(Student $student, float $total): Invoice
    {
        $invoice = new Invoice();
        $invoice->setStudent($student);
        $invoice->setInvoiceNumber('INV-2026-0001');
        $invoice->setTotalAmount(number_format($total, 2, '.', ''));
        $invoice->setPaidAmount('0');
        $invoice->setStatus(Invoice::STATUS_UNPAID);

        return $invoice;
    }

    /**
     * A service wired for ledger() only: the pupil's advances, and the draws
     * hanging off each of them keyed by advance reference.
     *
     * @param list<StudentAdvance> $advances
     * @param array<string, list<Payment>> $draws
     */
    private function ledger(array $advances, array $draws): AdvancePaymentService
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturnCallback(
            static function (array $criteria) use ($advances, $draws): array {
                $advance = $criteria['advance'] ?? null;

                if ($advance instanceof StudentAdvance) {
                    return $draws[$advance->getReference() ?? ''] ?? [];
                }

                return $advances;
            }
        );

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $em->method('getConnection')->willThrowException(new \RuntimeException('no database'));

        return new AdvancePaymentService($em, new PaymentReferenceGenerator($em), new NullLogger());
    }

    /**
     * A service wired to an in-memory stand-in for the advance ledger.
     *
     * `balance()` asks for the sum of CONFIRMED draws; `$used` is that sum.
     * `openAdvanceFor()` reads the open advances for the pupil.
     */
    /** @param StudentAdvance|list<StudentAdvance>|null $openAdvance */
    private function service(StudentAdvance|array|null $openAdvance, float $used = 0.0): AdvancePaymentService
    {
        $openAdvances = is_array($openAdvance) ? array_values($openAdvance) : ($openAdvance !== null ? [$openAdvance] : []);

        $sum = $this->createStub(Query::class);
        $sum->method('getSingleScalarResult')->willReturn($used);

        $qb = $this->createStub(QueryBuilder::class);
        foreach (['select', 'from', 'andWhere', 'setParameter', 'orderBy', 'addOrderBy'] as $method) {
            $qb->method($method)->willReturnSelf();
        }
        $qb->method('getQuery')->willReturn($sum);

        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturnCallback(
            static fn (array $criteria): array => array_values(array_filter(
                $openAdvances,
                static fn (StudentAdvance $advance): bool => ($criteria['isClosed'] ?? false) === false && !$advance->isClosed()
            ))
        );

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('createQueryBuilder')->willReturn($qb);
        $em->method('getRepository')->willReturn($repository);

        // Persisted-but-unflushed rows, so `balance()` can see a draw made
        // earlier in the same request.
        $pending = [];
        $unitOfWork = $this->createStub(UnitOfWork::class);
        $unitOfWork->method('getScheduledEntityInsertions')->willReturnCallback(
            function () use (&$pending): array {
                return $pending;
            }
        );
        $em->method('getUnitOfWork')->willReturn($unitOfWork);
        $em->method('persist')->willReturnCallback(
            static function (object $entity) use (&$pending): void {
                $pending[] = $entity;
            }
        );

        // The reference generator probes the payment table; with no connection it
        // falls back to the in-month floor, which is all this test needs.
        $em->method('getConnection')->willThrowException(new \RuntimeException('no database'));

        return new AdvancePaymentService($em, new PaymentReferenceGenerator($em), new NullLogger());
    }
}
