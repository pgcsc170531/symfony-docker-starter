<?php

namespace App\Tests\Service\Fees;

use App\Entity\Tenant\DiscountType;
use App\Entity\Tenant\Student;
use App\Entity\Tenant\StudentDiscount;
use App\Repository\Tenant\ExpenseRepository;
use App\Repository\Tenant\InvoiceRepository;
use App\Repository\Tenant\PaymentRepository;
use App\Repository\Tenant\StudentDiscountRepository;
use App\Service\Fees\FeeReportService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The discount report has to keep three facts apart — the award, the money on
 * the bill, and the wording on the bill — and name every row's state. The
 * failure it guards against is a report that lumps "no bill yet", "bill with
 * nothing waived" and "real waiver" into one total, so a broken rule looks like
 * a working one.
 */
final class DiscountReportTest extends TestCase
{
    /** @var list<StudentDiscount> */
    private array $assignments = [];

    /** @var list<array<string, mixed>> */
    private array $invoiceRows = [];

    private int $nextRuleId = 1;

    private function service(): FeeReportService
    {
        $invoices = $this->createStub(InvoiceRepository::class);
        $invoices->method('discountReportRows')->willReturn($this->invoiceRows);

        $awards = $this->createStub(StudentDiscountRepository::class);
        $awards->method('findAllDetailed')->willReturn($this->assignments);

        return new FeeReportService(
            $invoices,
            $awards,
            $this->createStub(PaymentRepository::class),
            $this->createStub(ExpenseRepository::class),
            $this->createStub(EntityManagerInterface::class),
        );
    }

    private function student(int $id, string $first, string $last, string $admission): Student
    {
        $student = (new Student())->setFirstName($first)->setLastName($last);
        $student->setAdmissionNumber($admission);

        $property = new \ReflectionProperty(Student::class, 'id');
        $property->setAccessible(true);
        $property->setValue($student, $id);

        return $student;
    }

    private function rule(string $name, string $mode, string $value, bool $all = false): DiscountType
    {
        $rule = (new DiscountType())
            ->setName($name)
            ->setMode($mode)
            ->setValue($value)
            ->setAppliesToAll($all);

        // Unsaved entity: give it an id so the rule filter has something to match.
        $property = new \ReflectionProperty(DiscountType::class, 'id');
        $property->setAccessible(true);
        $property->setValue($rule, $this->nextRuleId++);

        return $rule;
    }

    private function award(Student $student, DiscountType $rule): void
    {
        $this->assignments[] = (new StudentDiscount())
            ->setStudent($student)
            ->setDiscountType($rule);
    }

    /** @param array<string, mixed> $overrides */
    private function bill(int $studentId, string $first, string $last, array $overrides = []): void
    {
        $this->invoiceRows[] = array_merge([
            'invoiceId'       => 100 + $studentId,
            'invoiceNumber'   => 'INV-' . $studentId,
            'discount'        => '0.00',
            'label'           => null,
            'net'             => '0.00',
            'paid'            => '0.00',
            'status'          => 'UNPAID',
            'createdAt'       => new \DateTimeImmutable(),
            'studentId'       => $studentId,
            'firstName'       => $first,
            'lastName'        => $last,
            'admissionNumber' => 'ADM-' . $studentId,
            'guardian'        => 'Guardian ' . $studentId,
            'phone'           => '0803000000' . $studentId,
            'classId'         => 7,
            'class'           => 'JSS 1A',
        ], $overrides);
    }

    public function testEveryAwardIsClassifiedAndCountedByPupil(): void
    {
        $staff = $this->rule('Staff Child', 'PERCENTAGE', '50');
        $sibling = $this->rule('Sibling Rebate', 'FIXED', '5000');
        $full = $this->rule('Full Scholarship', 'PERCENTAGE', '100', true);

        // 1 — applied: billed, money off, wording matches the rule.
        $this->award($this->student(1, 'Ada', 'Obi', 'ADM-1'), $staff);
        $this->bill(1, 'Ada', 'Obi', [
            'discount' => '34000.00', 'label' => 'Staff Child (50%)',
            'net' => '8000.00', 'paid' => '8000.00', 'status' => 'PAID',
        ]);

        // 2 — billed, but nothing was waived (levies only, tuition-only rule).
        $this->award($this->student(2, 'Musa', 'Bello', 'ADM-2'), $staff);
        $this->bill(2, 'Musa', 'Bello', ['net' => '12000.00']);

        // 3 — assigned, never billed.
        $this->award($this->student(3, 'Ngozi', 'Eze', 'ADM-3'), $sibling);

        // 4 — invoice still carries money, but the award was removed.
        $this->bill(4, 'Tunde', 'Ade', [
            'discount' => '3000.00', 'label' => 'Old Rule (10%)', 'net' => '7000.00',
        ]);

        // 5 — rule renamed after billing, bill still open.
        $this->award($this->student(5, 'Halima', 'Yusuf', 'ADM-5'), $full);
        $this->bill(5, 'Halima', 'Yusuf', [
            'discount' => '9000.00', 'label' => 'Old Name (100% — all fees)',
            'net' => '1000.00',
        ]);

        $data = $this->service()->discountReport(null);
        $states = array_column($data['rows'], 'state', 'studentId');

        self::assertSame('applied', $states[1]);
        self::assertSame('zero', $states[2]);
        self::assertSame('unbilled', $states[3]);
        self::assertSame('orphan', $states[4]);
        self::assertSame('renamed', $states[5]);

        self::assertSame(5, $data['totals']['pupils']);
        self::assertSame(4, $data['totals']['billed']);
        self::assertSame(1, $data['totals']['unbilled']);
        self::assertSame(1, $data['totals']['zero']);
        self::assertSame(1, $data['totals']['orphans']);
        self::assertSame(1, $data['totals']['renamed']);

        // 34,000 + 3,000 + 9,000 — the orphan's money is real and must count.
        self::assertSame(46000.0, $data['totals']['waived']);
        // Gross: 42,000 (Ada) + 12,000 (Musa) + 10,000 (Tunde) + 10,000 (Halima).
        self::assertSame(74000.0, $data['totals']['gross']);
        self::assertSame(62.2, $data['totals']['effectiveRate']);
    }

    public function testTheRuleFilterKeepsOnlyThatRulesPupils(): void
    {
        $staff = $this->rule('Staff Child', 'PERCENTAGE', '50');
        $sibling = $this->rule('Sibling Rebate', 'FIXED', '5000');

        $this->award($this->student(1, 'Ada', 'Obi', 'ADM-1'), $staff);
        $this->bill(1, 'Ada', 'Obi', ['discount' => '34000.00', 'label' => 'Staff Child (50%)', 'net' => '8000.00']);
        $this->award($this->student(2, 'Musa', 'Bello', 'ADM-2'), $sibling);
        $this->bill(2, 'Musa', 'Bello', ['discount' => '5000.00', 'label' => 'Sibling Rebate (₦5,000 off)', 'net' => '7000.00']);

        $data = $this->service()->discountReport(null, ['rule' => $sibling->getId()]);

        self::assertCount(1, $data['rows']);
        self::assertSame(2, $data['rows'][0]['studentId']);
        self::assertSame(5000.0, $data['totals']['waived']);

        // The breakdown keeps describing the whole population so the bursar
        // can see what the other rules cost before switching.
        self::assertCount(2, $data['breakdown']);
    }

    public function testTheBreakdownTotalsEachRuleSeparately(): void
    {
        $staff = $this->rule('Staff Child', 'PERCENTAGE', '50');
        $sibling = $this->rule('Sibling Rebate', 'FIXED', '5000');

        $this->award($this->student(1, 'Ada', 'Obi', 'ADM-1'), $staff);
        $this->bill(1, 'Ada', 'Obi', ['discount' => '34000.00', 'label' => 'Staff Child (50%)', 'net' => '8000.00']);
        $this->award($this->student(2, 'Musa', 'Bello', 'ADM-2'), $staff);
        $this->bill(2, 'Musa', 'Bello', ['discount' => '10000.00', 'label' => 'Staff Child (50%)', 'net' => '0.00']);
        $this->award($this->student(3, 'Ngozi', 'Eze', 'ADM-3'), $sibling);
        $this->bill(3, 'Ngozi', 'Eze', ['discount' => '5000.00', 'label' => 'Sibling Rebate (₦5,000 off)', 'net' => '7000.00']);

        $data = $this->service()->discountReport(new \App\Entity\Tenant\Term());
        $staffRow = $data['breakdown'][0];

        self::assertSame('Staff Child', $staffRow['rule']);
        self::assertSame(2, $staffRow['pupils']);
        self::assertSame(44000.0, $staffRow['waived']);
        self::assertSame(89.8, $staffRow['share']);

        self::assertSame('Sibling Rebate', $data['breakdown'][1]['rule']);
        self::assertSame(5000.0, $data['breakdown'][1]['waived']);
    }

    public function testTheStateFilterCanFindUnbilledAwards(): void
    {
        $this->award($this->student(1, 'Ada', 'Obi', 'ADM-1'), $this->rule('Staff Child', 'PERCENTAGE', '50'));
        $this->bill(1, 'Ada', 'Obi', ['discount' => '34000.00', 'label' => 'Staff Child (50%)', 'net' => '8000.00']);
        $this->award($this->student(2, 'Musa', 'Bello', 'ADM-2'), $this->rule('Staff Child', 'PERCENTAGE', '50'));

        $data = $this->service()->discountReport(null, ['state' => FeeReportService::DISCOUNT_UNBILLED]);

        self::assertCount(1, $data['rows']);
        self::assertSame(2, $data['rows'][0]['studentId']);
        self::assertSame(0.0, $data['totals']['waived']);
    }

    public function testSearchingMatchesPupilNameAndAdmissionNumber(): void
    {
        $this->award($this->student(1, 'Ada', 'Obi', 'APP/2026/0001'), $this->rule('Staff Child', 'PERCENTAGE', '50'));
        $this->award($this->student(2, 'Musa', 'Bello', 'APP/2026/0002'), $this->rule('Staff Child', 'PERCENTAGE', '50'));

        $byName = $this->service()->discountReport(null, ['q' => 'musa']);
        self::assertCount(1, $byName['rows']);
        self::assertSame('Musa Bello', $byName['rows'][0]['pupil']);

        $byAdmission = $this->service()->discountReport(null, ['q' => '0001']);
        self::assertCount(1, $byAdmission['rows']);
        self::assertSame(1, $byAdmission['rows'][0]['studentId']);
    }
}
