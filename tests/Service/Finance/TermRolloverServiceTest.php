<?php

namespace App\Tests\Service\Finance;

use App\Entity\Tenant\Classroom;
use App\Entity\Tenant\Enrollment;
use App\Entity\Tenant\FeeItem;
use App\Entity\Tenant\FeeStructure;
use App\Entity\Tenant\FormTeacher;
use App\Entity\Tenant\School;
use App\Entity\Tenant\Session;
use App\Entity\Tenant\Staff;
use App\Entity\Tenant\Student;
use App\Entity\Tenant\Subject;
use App\Entity\Tenant\SubjectTeacher;
use App\Entity\Tenant\Term;
use App\Service\Finance\TermRolloverService;
use App\Service\Finance\TuitionInvoiceBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Moving to the next term is a money action, so the two things that can go
 * quietly wrong are pinned here: nagging on the wrong day, and a copy that
 * duplicates (or silently skips) the fee schedule.
 */
final class TermRolloverServiceTest extends TestCase
{
    public function testItStaysSilentWhileTheTermIsFarFromOver(): void
    {
        $term = $this->term('First Term')->setEndDate(new \DateTimeImmutable('+40 days'));

        self::assertNull($this->service()->notice($term));
    }

    public function testItWarnsTwoWeeksBeforeTheEnd(): void
    {
        $term = $this->term('First Term')->setEndDate(new \DateTimeImmutable('+10 days'));

        $notice = $this->service()->notice($term);

        self::assertNotNull($notice);
        self::assertSame('pending', $notice['level']);
        self::assertSame(10, $notice['days']);
        self::assertSame('Second Term', $notice['next']);
    }

    public function testItTurnsRedOnceTheEndDateHasPassed(): void
    {
        $term = $this->term('First Term')->setEndDate(new \DateTimeImmutable('-3 days'));

        $notice = $this->service()->notice($term);

        self::assertNotNull($notice);
        self::assertSame('failed', $notice['level']);
        self::assertSame(-3, $notice['days']);
        self::assertStringContainsString('ended 3 days ago', $notice['message']);
    }

    public function testAnEmptyCalendarIsReported(): void
    {
        $notice = $this->service()->notice(null);

        self::assertNotNull($notice);
        self::assertSame('failed', $notice['level']);
    }

    public function testTheNextTermNameFollowsTheTermOrder(): void
    {
        $service = $this->service();

        self::assertSame('Second Term', $service->suggestNextTermName($this->term('First Term')));
        self::assertSame('Third Term', $service->suggestNextTermName($this->term('Second Term')));
        self::assertSame('First Term', $service->suggestNextTermName($this->term('Third Term')));
    }

    public function testTheNextSessionNameIsIncremented(): void
    {
        $session = (new Session())->setName('2026/2027');

        self::assertSame('2027/2028', $this->service()->suggestSessionName($session));
    }

    public function testTheNextTermStaysInTheSameSessionUntilTheLastTerm(): void
    {
        $session = (new Session())->setName('2026/2027');
        $first = (new Term())->setName('First Term')->setStartDate(new \DateTimeImmutable('2026-09-01'));
        $second = (new Term())->setName('Second Term')->setStartDate(new \DateTimeImmutable('2027-01-05'));
        $third = (new Term())->setName('Third Term')->setStartDate(new \DateTimeImmutable('2027-05-01'));
        $session->addTerm($first);
        $session->addTerm($second);
        $session->addTerm($third);

        $service = $this->service();

        // First → Second is still 2026/2027; only Third rolls the calendar over.
        self::assertFalse($service->isLastTermOfSession($first));
        self::assertSame('2026/2027', $service->suggestedSessionName($first));
        self::assertFalse($service->isLastTermOfSession($second));

        self::assertTrue($service->isLastTermOfSession($third));
        self::assertSame('2027/2028', $service->suggestedSessionName($third));
    }

    public function testALoneFirstTermIsTreatedAsMidSession(): void
    {
        // Most schools create one term at a time. A single "First Term" must not
        // be mistaken for the end of the year and roll into a new session.
        $session = (new Session())->setName('2026/2027');
        $first = (new Term())->setName('First Term')->setStartDate(new \DateTimeImmutable('2026-09-01'));
        $session->addTerm($first);

        $service = $this->service();

        self::assertFalse($service->isLastTermOfSession($first));
        self::assertSame('2026/2027', $service->suggestedSessionName($first));
        self::assertSame('Second Term', $service->suggestNextTermName($first));
    }

    public function testThePreviewGroupsByClassAndAppliesTheIncrease(): void
    {
        $fee = $this->fee('JSS 1', 'Tuition Fee', 'TERM', 50_000.0);

        $preview = $this->service(fees: [$fee])->preview($this->term('First Term'), 7.5);

        self::assertSame(1, $preview['rows']);
        self::assertCount(1, $preview['groups']);
        self::assertSame('JSS 1', $preview['groups'][0]['classroom']);
        self::assertEqualsWithDelta(50_000.0, $preview['groups'][0]['base'], 0.001);
        self::assertEqualsWithDelta(53_750.0, $preview['groups'][0]['next'], 0.001);
        self::assertEqualsWithDelta(53_750.0, $preview['groups'][0]['items'][0]['next'], 0.001);
    }

    public function testTheCopyRefusesToDoubleAnExistingSchedule(): void
    {
        $service = $this->copyService(
            sourceFees: [$this->fee('JSS 1', 'Tuition Fee', 'TERM', 50_000.0)],
            targetFees: [$this->fee('JSS 1', 'Tuition Fee', 'TERM', 50_000.0)]
        );

        $result = $service->copySchedule($this->term('First Term'), $this->term('Second Term'), 0.0, false);

        self::assertSame(0, $result['created']);
        self::assertSame(1, $result['existing']);
    }

    public function testTheCopyWritesEveryLineWhenTheTermIsEmpty(): void
    {
        $service = $this->copyService(sourceFees: [
            $this->fee('JSS 1', 'Tuition Fee', 'TERM', 40_000.0),
            $this->fee('JSS 1', 'Books', 'SESSION', 5_000.0),
        ]);

        $result = $service->copySchedule($this->term('First Term'), $this->term('Second Term'), 10.0, false);

        // SESSION items are copied too: they matter when the next term is a new
        // session's first term, and the biller ignores them otherwise.
        self::assertSame(2, $result['created']);
        self::assertEqualsWithDelta(49_500.0, $result['next'], 0.001);
    }

    public function testTheBillableCountFallsBackToThePupilsCurrentClass(): void
    {
        // Imported and demo schools have pupils but no enrolment rows. The
        // terminal already bills from `currentClass` in that case, so the bulk
        // action must agree instead of offering "bill 0 students".
        $withClass = (new Student())->setFirstName('Aisha')->setLastName('Bello')
            ->setCurrentClassroom((new Classroom())->setName('JSS 1A'));
        $withoutClass = (new Student())->setFirstName('Musa')->setLastName('Bello');

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(function (string $class) use ($withClass, $withoutClass) {
            $repository = $this->createStub(EntityRepository::class);
            $repository->method('findBy')->willReturn($class === Enrollment::class ? [] : []);
            $repository->method('findAll')->willReturn([$withClass, $withoutClass]);

            return $repository;
        });

        $builder = (new \ReflectionClass(TuitionInvoiceBuilder::class))->newInstanceWithoutConstructor();
        $service = new TermRolloverService($em, $builder);

        $term = (new Term())->setName('Second Term')
            ->setSession((new Session())->setName('2026/2027'));

        self::assertSame(1, $service->billableCount($term));
    }

    public function testATwoSemesterYearRollsOverAfterTheSecondSemester(): void
    {
        $school = (new School())->setTermsPerSession(School::TERMS_TWO);

        $session = (new Session())->setName('2026/2027');
        $first = (new Term())->setName('First Semester')->setStartDate(new \DateTimeImmutable('2026-09-01'));
        $second = (new Term())->setName('Second Semester')->setStartDate(new \DateTimeImmutable('2027-01-05'));
        $session->addTerm($first);
        $session->addTerm($second);

        $service = $this->service(school: $school);

        self::assertSame('Second Semester', $service->suggestNextTermName($first));
        self::assertFalse($service->isLastTermOfSession($first));

        // Two semesters is the whole year: the calendar rolls over here.
        self::assertTrue($service->isLastTermOfSession($second));
        self::assertSame('2027/2028', $service->suggestedSessionName($second));
        self::assertSame('First Semester', $service->suggestNextTermName($second));
    }

    public function testAnUndatedEarlierTermDoesNotHideTheEndOfTheYear(): void
    {
        // Real demo shape: First Term was created before its dates were decided,
        // so it has none. Second Term is still the last period of a 2-term year.
        $school = (new School())->setTermsPerSession(School::TERMS_TWO);
        $session = (new Session())->setName('2026/2027');

        $first = (new Term())->setName('First Term');
        $second = (new Term())->setName('Second Term')->setStartDate(new \DateTimeImmutable('2026-11-28'));

        $this->withIds($first, 1);
        $this->withIds($second, 2);

        $session->addTerm($first);
        $session->addTerm($second);

        $service = $this->service(school: $school);

        self::assertTrue($service->isLastTermOfSession($second));
        self::assertSame('2027/2028', $service->suggestedSessionName($second));
    }

    public function testAPupilWithAnEarlierBillIsMarkedReturningBeforeBilling(): void
    {
        $session = (new Session())->setName('2026/2027');
        $term = (new Term())->setName('Second Term')->setSession($session);

        $returning = (new Student())->setFirstName('Aisha')->setLastName('Bello')
            ->setStudentType(Student::TYPE_NEW);
        $fresh = (new Student())->setFirstName('Musa')->setLastName('Bello')
            ->setStudentType(Student::TYPE_NEW);
        $this->setId($returning, 10);
        $this->setId($fresh, 11);

        $enrollments = [
            (new Enrollment())->setStudent($returning)->setSession($session),
            (new Enrollment())->setStudent($fresh)->setSession($session),
        ];

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(function (string $class) use ($enrollments) {
            $repository = $this->createStub(EntityRepository::class);
            $repository->method('findBy')->willReturn($class === Enrollment::class ? $enrollments : []);

            return $repository;
        });

        // First query: prior academic bills → pupil 10. Second: other-session
        // enrolments → none (same session).
        $calls = 0;
        $em->method('createQueryBuilder')->willReturnCallback(function () use (&$calls) {
            $calls++;
            $qb = $this->createStub(QueryBuilder::class);
            foreach (['select', 'from', 'andWhere', 'setParameter'] as $method) {
                $qb->method($method)->willReturnSelf();
            }
            $query = $this->createStub(Query::class);
            $query->method('getArrayResult')->willReturn($calls === 1 ? [['sid' => 10]] : []);
            $qb->method('getQuery')->willReturn($query);

            return $qb;
        });

        $builder = (new \ReflectionClass(TuitionInvoiceBuilder::class))->newInstanceWithoutConstructor();
        $result = (new TermRolloverService($em, $builder))->markReturningFor($term);

        self::assertSame(1, $result['marked']);
        self::assertSame(1, $result['remainingNew']);
        self::assertSame(Student::TYPE_RETURNING, $returning->getStudentType());
        self::assertSame(Student::TYPE_NEW, $fresh->getStudentType());
    }

    public function testCarryStaffCopiesSubjectAndFormTeachersIntoTheNewTerm(): void
    {
        $session = (new Session())->setName('2026/2027');
        $source = (new Term())->setName('First Term')->setSession($session);
        $target = (new Term())->setName('Second Term')->setSession($session);

        $staff = new Staff();
        $this->setId($staff, 1);
        $subject = (new Subject())->setName('Mathematics');
        $this->setId($subject, 2);
        $classroom = (new Classroom())->setName('JSS 1A');
        $this->setId($classroom, 3);

        $sourceSubject = (new SubjectTeacher())
            ->setStaff($staff)->setSubject($subject)->setClassroom($classroom)->setTerm($source);
        $sourceForm = (new FormTeacher())
            ->setStaff($staff)->setClassroom($classroom)->setTerm($source);

        $calls = [];
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(function (string $class) use (&$calls, $sourceSubject, $sourceForm) {
            $repository = $this->createStub(EntityRepository::class);
            $repository->method('findBy')->willReturnCallback(function () use (&$calls, $class, $sourceSubject, $sourceForm) {
                $calls[$class] = ($calls[$class] ?? 0) + 1;

                // First call asks the target (empty); the second asks the source.
                if ($calls[$class] === 1) {
                    return [];
                }

                return match ($class) {
                    SubjectTeacher::class => [$sourceSubject],
                    FormTeacher::class => [$sourceForm],
                    default => [],
                };
            });

            return $repository;
        });

        $builder = (new \ReflectionClass(TuitionInvoiceBuilder::class))->newInstanceWithoutConstructor();
        $result = (new TermRolloverService($em, $builder))->carryStaff($source, $target);

        self::assertSame(1, $result['subject']);
        self::assertSame(1, $result['form']);
        // Same session: HODs and Year Group Masters already carry over.
        self::assertSame(0, $result['hod']);
        self::assertSame(0, $result['ygm']);
    }

    /** Doctrine normally assigns ids; tests need them for the ordering fallback. */
    private function withIds(Term $term, int $id): void
    {
        $property = new \ReflectionProperty(Term::class, 'id');
        $property->setValue($term, $id);
    }

    private function setId(object $entity, int $id): void
    {
        $property = new \ReflectionProperty($entity, 'id');
        $property->setValue($entity, $id);
    }

    /** @param list<FeeStructure> $fees */
    private function service(array $fees = [], ?School $school = null): TermRolloverService
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturn($fees);

        return $this->build($repository, $school);
    }

    /**
     * `copySchedule()` asks the repository twice: the target term first, then
     * the source. The stub answers in that order.
     *
     * @param list<FeeStructure> $sourceFees
     * @param list<FeeStructure> $targetFees
     */
    private function copyService(array $sourceFees, array $targetFees = []): TermRolloverService
    {
        $calls = 0;
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturnCallback(
            static function () use (&$calls, $sourceFees, $targetFees): array {
                $calls++;

                return $calls === 1 ? $targetFees : $sourceFees;
            }
        );

        return $this->build($repository);
    }

    private function build(EntityRepository $repository, ?School $school = null): TermRolloverService
    {
        $repository->method('findOneBy')->willReturn($school);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        // TuitionInvoiceBuilder is final; these paths never call it, so an
        // uninitialised instance is enough.
        $builder = (new \ReflectionClass(TuitionInvoiceBuilder::class))->newInstanceWithoutConstructor();

        return new TermRolloverService($em, $builder);
    }

    private function term(string $name): Term
    {
        return (new Term())->setName($name);
    }

    private function fee(string $classroom, string $item, string $frequency, float $amount): FeeStructure
    {
        return (new FeeStructure())
            ->setClassroom((new Classroom())->setName($classroom))
            ->setFeeItem((new FeeItem())->setName($item)->setFrequency($frequency))
            ->setAmount(number_format($amount, 2, '.', ''));
    }
}
