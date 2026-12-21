<?php

namespace App\Service\Finance;

use App\Entity\Tenant\Classroom;
use App\Entity\Tenant\DepartmentHead;
use App\Entity\Tenant\Enrollment;
use App\Entity\Tenant\FeeStructure;
use App\Entity\Tenant\FormTeacher;
use App\Entity\Tenant\Invoice;
use App\Entity\Tenant\School;
use App\Entity\Tenant\Session;
use App\Entity\Tenant\Staff;
use App\Entity\Tenant\Student;
use App\Entity\Tenant\Subject;
use App\Entity\Tenant\SubjectTeacher;
use App\Entity\Tenant\Term;
use App\Entity\Tenant\YearGroupMaster;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Moving the school from one term to the next.
 *
 * A new term starts with an EMPTY fee schedule: `fee_structure` is keyed by
 * `(classroom, term)`, so nothing carries over and no invoice can be raised
 * until the bursary types every row again. This service copies the schedule,
 * activates the term and (optionally) bills the roll.
 *
 * It is deliberately split into small, explicit steps. Nothing here runs on a
 * timer: activating a term changes which bill every screen shows, so a human
 * presses the button after reading what it will do.
 */
final class TermRolloverService
{
    /** How far ahead the dashboard starts asking for the next term. */
    private const WARN_DAYS = 14;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TuitionInvoiceBuilder $invoices,
    ) {
    }

    /**
     * The dashboard nudge, or null when there is nothing to say.
     *
     * Runs from 14 days before the end date and keeps running after it, because
     * a term that has ended while still being "active" stops the terminal from
     * billing the next one.
     *
     * @return array{level: string, days: int, message: string, next: string}|null
     */
    public function notice(?Term $activeTerm): ?array
    {
        if ($activeTerm === null) {
            return [
                'level' => 'failed',
                'days' => 0,
                'message' => 'No term is active.',
                'next' => 'Next Term',
            ];
        }

        $end = $activeTerm->getEndDate();
        if ($end === null) {
            return null;
        }

        $days = (int) (new \DateTimeImmutable('today'))->diff($end->setTime(0, 0))->format('%r%a');

        if ($days < 0) {
            $over = abs($days);

            return [
                'level' => 'failed',
                'days' => $days,
                'message' => sprintf(
                    '%s ended %d day%s ago — %s has not started yet.',
                    $activeTerm->getName(),
                    $over,
                    $over === 1 ? '' : 's',
                    $this->suggestNextTermName($activeTerm)
                ),
                'next' => $this->suggestNextTermName($activeTerm),
            ];
        }

        if ($days <= self::WARN_DAYS) {
            return [
                'level' => 'pending',
                'days' => $days,
                'message' => $days === 0
                    ? sprintf('%s ends today.', $activeTerm->getName())
                    : sprintf('%s ends in %d day%s.', $activeTerm->getName(), $days, $days === 1 ? '' : 's'),
                'next' => $this->suggestNextTermName($activeTerm),
            ];
        }

        return null;
    }

    /**
     * Other terms that can legitimately follow this one.
     *
     * ONLY later terms. Offering an earlier term invited the bursar to copy
     * Second Term's schedule over First Term's — rewriting history instead of
     * moving forward.
     *
     * @return list<Term>
     */
    public function candidateTerms(Term $source): array
    {
        $session = $source->getSession();
        if ($session === null) {
            return [];
        }

        $terms = $this->em->getRepository(Term::class)->findBy(
            ['session' => $session],
            ['startDate' => 'ASC']
        );

        return array_values(array_filter(
            $terms,
            fn (Term $term): bool => $this->isLaterTerm($term, $source)
        ));
    }

    /** Whether `$candidate` comes after `$source` on the calendar. */
    public function isLaterTerm(Term $candidate, Term $source): bool
    {
        if ($candidate->getId() === $source->getId()) {
            return false;
        }

        $candidateStart = $candidate->getStartDate();
        $sourceStart = $source->getStartDate();

        if ($candidateStart !== null && $sourceStart !== null) {
            return $candidateStart > $sourceStart;
        }

        // Undated terms: fall back to creation order, which is the only signal
        // left. A term created later is the next one.
        return $candidate->getId() !== null
            && $source->getId() !== null
            && $candidate->getId() > $source->getId();
    }

    /**
     * "First Term" → "Second Term"; "Second Semester" → "First Semester" in a
     * two-period year. The word and the count both come from Settings.
     *
     * A guess, never a rule: the wizard shows it in an editable field.
     */
    public function suggestNextTermName(Term $term): string
    {
        $name = mb_strtolower((string) $term->getName());
        $position = $this->ordinal($name);

        // Existing data may already say "Semester"; follow it rather than
        // relabelling a school's own terms.
        $label = str_contains($name, 'semester') ? 'Semester' : $this->termLabel();

        if ($position === null) {
            return 'Next ' . $label;
        }

        $next = $position + 1;
        if ($next > $this->termsPerSession()) {
            $next = 1;
        }

        return $this->ordinalWord($next) . ' ' . $label;
    }

    /** "2026/2027" → "2027/2028". */
    public function suggestSessionName(?Session $session): string
    {
        $name = trim((string) $session?->getName());

        if (preg_match('/(\d{4})\s*\/\s*(\d{4})/', $name, $m) === 1) {
            return sprintf('%d/%d', (int) $m[1] + 1, (int) $m[2] + 1);
        }

        return $name === '' ? '' : $name . ' (next)';
    }

    /**
     * The session the next term probably belongs to.
     *
     * Moving from First to Second Term stays in the SAME session; only after the
     * last term does the calendar roll into a new one. Getting this wrong would
     * create "2027/2028 · Second Term", which no report expects to exist.
     */
    public function suggestedSessionName(Term $term): string
    {
        if ($this->isLastTermOfSession($term)) {
            return $this->suggestSessionName($term->getSession());
        }

        return (string) $term->getSession()?->getName();
    }

    /** Whether this term is the final one in its session. */
    public function isLastTermOfSession(Term $term): bool
    {
        $session = $term->getSession();
        if ($session === null) {
            return true;
        }

        $start = $term->getStartDate();

        foreach ($session->getTerms() as $other) {
            if ($other === $term) {
                continue;
            }

            $otherStart = $other->getStartDate();

            if ($otherStart === null) {
                // Undated: creation order is the only signal left. A lower id is
                // an earlier term (the common case: a First Term set up before
                // dates were decided), not one that comes after this one.
                if ($other->getId() !== null && $term->getId() !== null && $other->getId() > $term->getId()) {
                    return false;
                }

                continue;
            }

            if ($start === null || $otherStart > $start) {
                return false;
            }
        }

        /*
         * No later term exists — but most schools create terms one at a time,
         * so a lone "First Term" is the COMMON mid-session case, not the end of
         * the year. Only call it the last period when its position reaches the
         * school's configured count (3 terms, or 2 semesters).
         */
        $position = $this->ordinal(mb_strtolower((string) $term->getName()));

        if ($position !== null && $position >= $this->termsPerSession()) {
            return true;
        }

        return $session->getTerms()->count() >= $this->termsPerSession();
    }

    /** How many periods this school runs: 3 terms, or 2 semesters. */
    private function termsPerSession(): int
    {
        try {
            $school = $this->em->getRepository(School::class)->findOneBy([]);
        } catch (\Throwable) {
            return School::TERMS_THREE;
        }

        return $school instanceof School ? $school->getTermsPerSession() : School::TERMS_THREE;
    }

    private function termLabel(): string
    {
        return $this->termsPerSession() === School::TERMS_TWO ? 'Semester' : 'Term';
    }

    /** 1 for first/1st, 2 for second/2nd, … null when the name says neither. */
    private function ordinal(string $name): ?int
    {
        return match (true) {
            str_contains($name, 'first'), str_contains($name, '1st') => 1,
            str_contains($name, 'second'), str_contains($name, '2nd') => 2,
            str_contains($name, 'third'), str_contains($name, '3rd') => 3,
            str_contains($name, 'fourth'), str_contains($name, '4th') => 4,
            default => null,
        };
    }

    private function ordinalWord(int $position): string
    {
        return [1 => 'First', 2 => 'Second', 3 => 'Third', 4 => 'Fourth'][$position] ?? 'Next';
    }

    /**
     * What the copy would write, without writing it.
     *
     * `SESSION` lines are included: the biller (`TuitionInvoiceBuilder::quote()`)
     * already ignores them outside a first term, and when the next term IS a new
     * session's first term they must be there.
     *
     * @return array{
     *     groups: list<array{classroom: string, items: list<array{name: string, frequency: string, base: float, next: float}>, base: float, next: float}>,
     *     rows: int,
     *     base: float,
     *     next: float
     * }
     */
    public function preview(Term $source, float $increase = 0.0): array
    {
        $groups = [];
        $rows = 0;
        $baseTotal = 0.0;
        $nextTotal = 0.0;

        foreach ($this->em->getRepository(FeeStructure::class)->findBy(['term' => $source]) as $fee) {
            $item = $fee->getFeeItem();
            if ($item === null) {
                continue;
            }

            $classroom = $fee->getClassroom();
            $key = $classroom?->getId() ?? 0;

            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'classroom' => $classroom?->getName() ?? '—',
                    'items' => [],
                    'base' => 0.0,
                    'next' => 0.0,
                ];
            }

            $base = (float) $fee->getAmount();
            $next = $this->increase($base, $increase);

            $groups[$key]['items'][] = [
                'name' => $item->getName() ?? 'Fee',
                'frequency' => $this->frequency($item->getFrequency()),
                'base' => $base,
                'next' => $next,
            ];
            $groups[$key]['base'] += $base;
            $groups[$key]['next'] += $next;
            $baseTotal += $base;
            $nextTotal += $next;
            $rows++;
        }

        usort($groups, static fn (array $a, array $b): int => strcmp($a['classroom'], $b['classroom']));

        return [
            'groups' => array_values($groups),
            'rows' => $rows,
            'base' => round($baseTotal, 2),
            'next' => round($nextTotal, 2),
        ];
    }

    /**
     * Copy the source term's schedule onto the target term.
     *
     * Refuses to append to a term that already has fees unless `$replace` is
     * set: a second click would otherwise double every line, and the bill for
     * one pupil would quietly be twice the school's fee.
     *
     * @return array{created: int, removed: int, existing: int, base: float, next: float}
     */
    public function copySchedule(
        Term $source,
        Term $target,
        float $increase = 0.0,
        bool $replace = false,
    ): array {
        $result = ['created' => 0, 'removed' => 0, 'existing' => 0, 'base' => 0.0, 'next' => 0.0];

        $existing = $this->em->getRepository(FeeStructure::class)->findBy(['term' => $target]);

        if ($existing !== [] && !$replace) {
            $result['existing'] = count($existing);

            return $result;
        }

        foreach ($existing as $fee) {
            $this->em->remove($fee);
            $result['removed']++;
        }

        foreach ($this->em->getRepository(FeeStructure::class)->findBy(['term' => $source]) as $fee) {
            $item = $fee->getFeeItem();
            if ($item === null) {
                continue;
            }

            $base = (float) $fee->getAmount();
            $next = $this->increase($base, $increase);

            $copy = (new FeeStructure())
                ->setTerm($target)
                ->setClassroom($fee->getClassroom())
                ->setFeeItem($item)
                ->setAmount(number_format($next, 2, '.', ''));

            $this->em->persist($copy);

            $result['created']++;
            $result['base'] += $base;
            $result['next'] += $next;
        }

        return $result;
    }

    /**
     * Make this the one active term, and its session the active session.
     *
     * Same guarantee the Academic screen gives: exactly one term is active, so
     * `findOneBy(['isActive' => true])` keeps meaning "the term we are in".
     */
    public function activate(Term $term): void
    {
        $this->em->createQueryBuilder()
            ->update(Term::class, 't')
            ->set('t.isActive', 'false')
            ->getQuery()
            ->execute();

        $session = $term->getSession();
        if ($session !== null) {
            $this->em->createQueryBuilder()
                ->update(Session::class, 's')
                ->set('s.isActive', 'false')
                ->getQuery()
                ->execute();
        }

        /*
         * The bulk UPDATE bypasses the identity map, so in memory the term may
         * still say "active". Re-reading it makes `setIsActive(true)` a real
         * change — otherwise, re-running a rollover on the term that is ALREADY
         * active writes nothing and leaves the school with no active term.
         */
        $this->em->refresh($term);
        $term->setIsActive(true);

        if ($session !== null) {
            $this->em->refresh($session);
            $session->setIsActive(true);
        }

        $this->em->flush();
    }

    /**
     * What earlier terms still owe, school-wide.
     *
     * Shown on the result screen and never used to block: a school must be able
     * to start a term with debt. The point is that the admin SEES it, because
     * changing term moves nothing.
     *
     * @return array{pupils: int, total: float}
     */
    public function arrearsBefore(Term $term): array
    {
        if ($term->getId() === null) {
            return ['pupils' => 0, 'total' => 0.0];
        }

        $sql = 'SELECT COUNT(DISTINCT i.student_id) AS pupils,'
            . ' COALESCE(SUM(i.total_amount - i.paid_amount), 0) AS total'
            . ' FROM invoice i JOIN term t ON t.id = i.term_id'
            . ' WHERE i.type = :type'
            . ' AND i.student_id IS NOT NULL'
            . ' AND i.total_amount - i.paid_amount > 0.005'
            . ' AND i.term_id <> :term';

        $params = ['type' => Invoice::TYPE_ACADEMIC, 'term' => $term->getId()];

        $start = $term->getStartDate();
        if ($start !== null) {
            // Undated terms cannot be ordered, so they count as earlier rather
            // than disappearing from the total.
            $sql .= ' AND (t.start_date IS NULL OR t.start_date < :start)';
            $params['start'] = $start->format('Y-m-d');
        }

        $row = $this->em->getConnection()->fetchAssociative($sql, $params) ?: [];

        return [
            'pupils' => (int) ($row['pupils'] ?? 0),
            'total' => round((float) ($row['total'] ?? 0), 2),
        ];
    }

    /**
     * How many pupils this term would bill.
     *
     * Used by the result screen so "bill the roll" is offered only when there is
     * a roll, using exactly the selection {@see billAll()} will use.
     */
    public function billableCount(Term $term): int
    {
        $count = 0;

        foreach ($this->roll($term) as $row) {
            if ($row['classroom'] instanceof Classroom) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * The pupils this term bills, with the class each one is in.
     *
     * Enrolments are the source of truth when they exist. Imported and demo
     * schools often have none, and the terminal already falls back to the
     * pupil's current class in that case — so the bulk action must too, or it
     * would silently bill nobody.
     *
     * @return list<array{student: Student, classroom: ?Classroom}>
     */
    private function roll(Term $term): array
    {
        $session = $term->getSession();
        if ($session === null) {
            return [];
        }

        /** @var list<Enrollment> $enrollments */
        $enrollments = $this->em->getRepository(Enrollment::class)->findBy(['session' => $session]);

        if ($enrollments !== []) {
            $roll = [];
            foreach ($enrollments as $enrollment) {
                $student = $enrollment->getStudent();
                if ($student instanceof Student) {
                    $roll[] = ['student' => $student, 'classroom' => $enrollment->getClassroom()];
                }
            }

            return $roll;
        }

        $roll = [];
        foreach ($this->em->getRepository(Student::class)->findAll() as $student) {
            if ($student instanceof Student) {
                $roll[] = ['student' => $student, 'classroom' => $student->getCurrentClass()];
            }
        }

        return $roll;
    }

    /**
     * Bill every pupil for this term from its fee schedule.
     *
     * Deleting an invoice is not the same as not raising one, so a pupil who
     * already has a bill is counted and skipped — this action is safe to run
     * twice, which is the only way a school can trust it.
     *
     * @return array{generated: int, existing: int, noClass: int, noFees: int, total: float, markedReturning: int}
     */
    public function billAll(Term $term): array
    {
        $result = ['generated' => 0, 'existing' => 0, 'noClass' => 0, 'noFees' => 0, 'total' => 0.0, 'markedReturning' => 0];

        // Who is "new" is a fact about THIS term: a pupil who was already on the
        // roll in an earlier term is returning and must not be billed the
        // one-time intake items again. This has to run before any invoice is
        // built, and it writes the type only — history is never re-priced.
        $result['markedReturning'] = $this->markReturningFor($term)['marked'];

        foreach ($this->roll($term) as $row) {
            $student = $row['student'];
            $classroom = $row['classroom'];

            if (!$classroom instanceof Classroom) {
                $result['noClass']++;
                continue;
            }

            $already = $this->em->getRepository(Invoice::class)->findOneBy([
                'student' => $student,
                'term' => $term,
                'type' => Invoice::TYPE_ACADEMIC,
            ]);

            if ($already instanceof Invoice) {
                $result['existing']++;
                continue;
            }

            $invoice = $this->invoices->build($student, $classroom, $term, $student->getStudentType());

            if ($invoice === null) {
                $result['noFees']++;
                continue;
            }

            $result['generated']++;
            $result['total'] += (float) $invoice->getTotalAmount();
        }

        $this->em->flush();

        return $result;
    }

    /**
     * New intake becomes returning once a later term is billed.
     *
     * `student.student_type` is a fact about the pupil, set at admission. Nothing
     * moved it between terms, so `billAll()` kept billing uniform, books and the
     * ID card in Second Term to a pupil who joined in First Term. A pupil who
     * already has an academic bill for another term — or an enrolment in an
     * earlier session — is returning for this term.
     *
     * This writes the field ONLY. It deliberately does not call
     * {@see \App\Service\Students\StudentTypeService::change()}, which re-cuts
     * every academic bill the pupil has and would strip the one-time lines off
     * the term in which they were genuinely a new intake.
     *
     * Idempotent: it never flips RETURNING back to NEW.
     *
     * @return array{marked: int, remainingNew: int, total: int}
     */
    public function markReturningFor(Term $term): array
    {
        $roll = $this->roll($term);
        $result = ['marked' => 0, 'remainingNew' => 0, 'total' => count($roll)];

        $students = [];
        foreach ($roll as $row) {
            $id = $row['student']->getId();
            if ($id !== null) {
                $students[$id] = $row['student'];
            }
        }

        if ($students === []) {
            return $result;
        }

        $prior = $this->studentsWithPriorHistory(array_keys($students), $term);

        foreach ($students as $id => $student) {
            if ($student->getStudentType() === Student::TYPE_NEW && isset($prior[$id])) {
                $student->setStudentType(Student::TYPE_RETURNING);
                ++$result['marked'];
            }

            if ($student->getStudentType() === Student::TYPE_NEW) {
                ++$result['remainingNew'];
            }
        }

        return $result;
    }

    /** What the rollover preview should say about staff carry-over. */
    public function staffCounts(Term $source): array
    {
        $session = $source->getSession();

        return [
            'subject' => (int) $this->em->getRepository(SubjectTeacher::class)->count(['term' => $source]),
            'form' => (int) $this->em->getRepository(FormTeacher::class)->count(['term' => $source]),
            'hod' => $session !== null ? (int) $this->em->getRepository(DepartmentHead::class)->count(['session' => $session]) : 0,
            'ygm' => $session !== null ? (int) $this->em->getRepository(YearGroupMaster::class)->count(['session' => $session]) : 0,
        ];
    }

    /**
     * Copy teacher and leader assignments to the new term.
     *
     * Subject teachers and form teachers are per-term assignments, so a new term
     * starts empty and the admin has to assign everyone again by hand. HODs and
     * Year Group Masters hang off the SESSION, so they follow automatically inside
     * a session and only need copying when the rollover opens a new session.
     *
     * Copy only: nothing on the source term is touched, and an assignment that is
     * already there is left alone (idempotent).
     *
     * @return array{subject: int, form: int, hod: int, ygm: int, skipped: int}
     */
    public function carryStaff(Term $source, Term $target): array
    {
        $result = ['subject' => 0, 'form' => 0, 'hod' => 0, 'ygm' => 0, 'skipped' => 0];

        // Subject teachers — key on staff | subject | classroom.
        $existing = [];
        foreach ($this->em->getRepository(SubjectTeacher::class)->findBy(['term' => $target]) as $row) {
            $existing[$this->assignmentKey([$row->getStaff()?->getId(), $row->getSubject()?->getId(), $row->getClassroom()?->getId()])] = true;
        }
        foreach ($this->em->getRepository(SubjectTeacher::class)->findBy(['term' => $source]) as $row) {
            $staff = $row->getStaff();
            $subject = $row->getSubject();
            $classroom = $row->getClassroom();
            if (!$staff instanceof Staff || !$subject instanceof Subject || !$classroom instanceof Classroom) {
                continue;
            }
            $key = $this->assignmentKey([$staff->getId(), $subject->getId(), $classroom->getId()]);
            if (isset($existing[$key])) {
                ++$result['skipped'];
                continue;
            }
            $existing[$key] = true;
            $copy = (new SubjectTeacher())
                ->setStaff($staff)
                ->setSubject($subject)
                ->setClassroom($classroom)
                ->setTerm($target);
            $this->em->persist($copy);
            ++$result['subject'];
        }

        // Form teachers — key on staff | classroom.
        $existing = [];
        foreach ($this->em->getRepository(FormTeacher::class)->findBy(['term' => $target]) as $row) {
            $existing[$this->assignmentKey([$row->getStaff()?->getId(), $row->getClassroom()?->getId()])] = true;
        }
        foreach ($this->em->getRepository(FormTeacher::class)->findBy(['term' => $source]) as $row) {
            $staff = $row->getStaff();
            $classroom = $row->getClassroom();
            if (!$staff instanceof Staff || !$classroom instanceof Classroom) {
                continue;
            }
            $key = $this->assignmentKey([$staff->getId(), $classroom->getId()]);
            if (isset($existing[$key])) {
                ++$result['skipped'];
                continue;
            }
            $existing[$key] = true;
            $copy = (new FormTeacher())
                ->setStaff($staff)
                ->setClassroom($classroom)
                ->setTerm($target);
            $this->em->persist($copy);
            ++$result['form'];
        }

        // Per-session leaders follow only when the session itself changes.
        $sourceSession = $source->getSession();
        $targetSession = $target->getSession();

        if ($sourceSession !== null && $targetSession !== null && !$this->sameSession($sourceSession, $targetSession)) {
            $existing = [];
            foreach ($this->em->getRepository(DepartmentHead::class)->findBy(['session' => $targetSession]) as $row) {
                $existing[$this->assignmentKey([$row->getStaff()?->getId(), $row->getDepartment()?->getId()])] = true;
            }
            foreach ($this->em->getRepository(DepartmentHead::class)->findBy(['session' => $sourceSession]) as $row) {
                $staff = $row->getStaff();
                $department = $row->getDepartment();
                if (!$staff instanceof Staff || $department === null) {
                    continue;
                }
                $key = $this->assignmentKey([$staff->getId(), $department->getId()]);
                if (isset($existing[$key])) {
                    ++$result['skipped'];
                    continue;
                }
                $existing[$key] = true;
                $copy = (new DepartmentHead())
                    ->setStaff($staff)
                    ->setDepartment($department)
                    ->setSession($targetSession);
                $this->em->persist($copy);
                ++$result['hod'];
            }

            $existing = [];
            foreach ($this->em->getRepository(YearGroupMaster::class)->findBy(['session' => $targetSession]) as $row) {
                $existing[$this->assignmentKey([$row->getStaff()?->getId(), $row->getYearGroup()?->getId()])] = true;
            }
            foreach ($this->em->getRepository(YearGroupMaster::class)->findBy(['session' => $sourceSession]) as $row) {
                $staff = $row->getStaff();
                $yearGroup = $row->getYearGroup();
                if (!$staff instanceof Staff || $yearGroup === null) {
                    continue;
                }
                $key = $this->assignmentKey([$staff->getId(), $yearGroup->getId()]);
                if (isset($existing[$key])) {
                    ++$result['skipped'];
                    continue;
                }
                $existing[$key] = true;
                $copy = (new YearGroupMaster())
                    ->setStaff($staff)
                    ->setYearGroup($yearGroup)
                    ->setSession($targetSession);
                $this->em->persist($copy);
                ++$result['ygm'];
            }
        }

        return $result;
    }

    /**
     * Pupils on this term's roll who were already here before it.
     *
     * Prior history is an ACADEMIC bill for any other term, or an enrolment in a
     * different session. A store invoice is not a term, and an enrolment in the
     * target's own session does not prove the pupil was here last term (new
     * intakes are enrolled mid-session too).
     *
     * @param list<int> $studentIds
     *
     * @return array<int, true>
     */
    private function studentsWithPriorHistory(array $studentIds, Term $term): array
    {
        if ($studentIds === []) {
            return [];
        }

        $prior = [];

        $rows = $this->em->createQueryBuilder()
            ->select('DISTINCT IDENTITY(i.student) AS sid')
            ->from(Invoice::class, 'i')
            ->andWhere('i.student IN (:ids)')
            ->andWhere('i.type = :academic')
            ->andWhere('i.term != :term')
            ->setParameter('ids', $studentIds)
            ->setParameter('academic', Invoice::TYPE_ACADEMIC)
            ->setParameter('term', $term)
            ->getQuery()
            ->getArrayResult();

        foreach ($rows as $row) {
            if ($row['sid'] !== null) {
                $prior[(int) $row['sid']] = true;
            }
        }

        $session = $term->getSession();
        if ($session !== null) {
            $rows = $this->em->createQueryBuilder()
                ->select('DISTINCT IDENTITY(e.student) AS sid')
                ->from(Enrollment::class, 'e')
                ->andWhere('e.student IN (:ids)')
                ->andWhere('e.session != :session')
                ->setParameter('ids', $studentIds)
                ->setParameter('session', $session)
                ->getQuery()
                ->getArrayResult();

            foreach ($rows as $row) {
                if ($row['sid'] !== null) {
                    $prior[(int) $row['sid']] = true;
                }
            }
        }

        return $prior;
    }

    /** @param list<?int> $ids */
    private function assignmentKey(array $ids): string
    {
        return implode('|', array_map(static fn (?int $id): string => (string) ($id ?? 0), $ids));
    }

    private function sameSession(Session $a, Session $b): bool
    {
        if ($a === $b) {
            return true;
        }

        return $a->getId() !== null && $b->getId() !== null && $a->getId() === $b->getId();
    }

    /** A percentage increase, rounded to the naira-friendly two decimals. */
    private function increase(float $base, float $percent): float
    {
        $percent = max(-100.0, min(1000.0, $percent));

        return round($base * (1 + $percent / 100), 2);
    }

    private function frequency(?string $frequency): string
    {
        $value = strtoupper(trim((string) $frequency));

        return $value === '' ? 'TERM' : $value;
    }
}
