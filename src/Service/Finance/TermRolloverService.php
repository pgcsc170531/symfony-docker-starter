<?php

namespace App\Service\Finance;

use App\Entity\Tenant\Classroom;
use App\Entity\Tenant\Enrollment;
use App\Entity\Tenant\FeeStructure;
use App\Entity\Tenant\Invoice;
use App\Entity\Tenant\Session;
use App\Entity\Tenant\Student;
use App\Entity\Tenant\Term;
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
     * Other terms already in this session, so the school can pick one instead of
     * creating it. Ordered by start date.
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
            static fn (Term $term): bool => $term->getId() !== $source->getId()
        ));
    }

    /**
     * "First Term" → "Second Term", "Third Term" → "First Term".
     *
     * A guess, never a rule: the wizard shows it in an editable field.
     */
    public function suggestNextTermName(Term $term): string
    {
        $name = mb_strtolower((string) $term->getName());

        if (str_contains($name, 'first') || str_contains($name, '1st')) {
            return 'Second Term';
        }

        if (str_contains($name, 'second') || str_contains($name, '2nd')) {
            return 'Third Term';
        }

        if (str_contains($name, 'third') || str_contains($name, '3rd')) {
            return 'First Term';
        }

        return 'Next Term';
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

            // A term with no date cannot be placed; assume it comes after.
            if ($otherStart === null) {
                return false;
            }

            if ($start === null || $otherStart > $start) {
                return false;
            }
        }

        return true;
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
     *     rows: int
     * }
     */
    public function preview(Term $source, float $increase = 0.0): array
    {
        $groups = [];
        $rows = 0;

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
            $rows++;
        }

        usort($groups, static fn (array $a, array $b): int => strcmp($a['classroom'], $b['classroom']));

        return ['groups' => array_values($groups), 'rows' => $rows];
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

            $session->setIsActive(true);
        }

        $term->setIsActive(true);
        $this->em->flush();
    }

    /**
     * Bill every enrolled pupil for this term from its fee schedule.
     *
     * Deleting an invoice is not the same as not raising one, so a pupil who
     * already has a bill is counted and skipped — this action is safe to run
     * twice, which is the only way a school can trust it.
     *
     * @return array{generated: int, existing: int, noClass: int, noFees: int, total: float}
     */
    public function billAll(Term $term): array
    {
        $result = ['generated' => 0, 'existing' => 0, 'noClass' => 0, 'noFees' => 0, 'total' => 0.0];

        $session = $term->getSession();
        if ($session === null) {
            return $result;
        }

        /** @var list<Enrollment> $enrollments */
        $enrollments = $this->em->getRepository(Enrollment::class)->findBy(['session' => $session]);

        foreach ($enrollments as $enrollment) {
            $student = $enrollment->getStudent();
            $classroom = $enrollment->getClassroom();

            if (!$student instanceof Student) {
                continue;
            }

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
