<?php

namespace App\Service\Results;

use App\Entity\Tenant\ClassSubject;
use App\Entity\Tenant\Classroom;
use App\Entity\Tenant\Enrollment;
use App\Entity\Tenant\ResultComponentScore;
use App\Entity\Tenant\Student;
use App\Entity\Tenant\Term;
use App\Service\Subjects\PupilSubjects;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Is this class's result entry finished?"
 *
 * The admin prints a report card only when there is a complete card to print.
 * Completion is measured here, once, as **marks entered / marks expected**:
 * every pupil who sits the subject, multiplied by every component the school's
 * assessment scheme counts (CA 1, CA 2 … Exams, and Practical when enabled).
 *
 * It deliberately does not look at the approval chain. A card can be fully
 * entered and still be waiting for an HOD; that is a question for the approval
 * hub, not for the printer. Printing never releases results — the parent portal
 * unlocks only through the normal year-group release.
 */
final class ResultCompletion
{
    public function __construct(
        private EntityManagerInterface $em,
        private PupilSubjects $pupils,
        private AssessmentSchemeResolver $schemes,
    ) {
    }

    /**
     * @return array{
     *     pupils: int,
     *     subjects: int,
     *     expected: int,
     *     entered: int,
     *     missing: int,
     *     percent: int,
     *     complete: bool
     * }
     */
    public function forClassroom(Classroom $classroom, Term $term): array
    {
        $roster = $this->roster($classroom, $term);
        $sessionId = $term->getSession()?->getId();

        // Only the class subjects that belong to this term's session. A room
        // carries last year's catalogue too; those sheets are not this term's work.
        $subjects = array_values(array_filter(
            $this->em->getRepository(ClassSubject::class)->findBy(['classroom' => $classroom]),
            static fn (ClassSubject $classSubject): bool => $sessionId === null
                || $classSubject->getSession()?->getId() === $sessionId
        ));

        // One query for every mark in the term, indexed by class subject and
        // pupil, so a school with twenty arms does not run a query per sheet.
        $scoreIndex = $this->scoreIndex($subjects, $term);

        $expected = 0;
        $entered = 0;
        $subjectsWithTakers = 0;

        foreach ($subjects as $classSubject) {
            $takers = $this->pupils->takerIds($classSubject, $roster);
            if ($takers === []) {
                continue;
            }

            $subjectsWithTakers++;

            $scheme = $this->schemes->resolve($classroom, $classSubject, $term);
            $components = $this->schemes->components($scheme);

            $expected += count($takers) * count($components);

            $csId = (int) $classSubject->getId();
            foreach (array_keys($takers) as $studentId) {
                foreach ($components as $component) {
                    if (isset($scoreIndex[$csId][$studentId][$component])) {
                        $entered++;
                    }
                }
            }
        }

        $missing = max(0, $expected - $entered);
        $percent = $expected > 0 ? (int) min(100, floor($entered / $expected * 100)) : 0;

        return [
            'pupils' => count($roster),
            'subjects' => $subjectsWithTakers,
            'expected' => $expected,
            'entered' => $entered,
            'missing' => $missing,
            'percent' => $percent,
            'complete' => $expected > 0 && $entered >= $expected,
        ];
    }

    /**
     * The pupils whose cards would print — the same roster the report sheet uses:
     * an enrolment for the term's session first, then the pupil's current class.
     *
     * @return list<Student>
     */
    private function roster(Classroom $classroom, Term $term): array
    {
        $session = $term->getSession();
        $students = [];

        if ($session) {
            foreach ($this->em->getRepository(Enrollment::class)->findBy([
                'classroom' => $classroom,
                'session' => $session,
            ]) as $enrollment) {
                if ($enrollment->getStudent()) {
                    $students[(int) $enrollment->getStudent()->getId()] = $enrollment->getStudent();
                }
            }
        }

        if ($students === []) {
            foreach ($this->em->getRepository(Student::class)->findBy(['currentClassroom' => $classroom]) as $student) {
                $students[(int) $student->getId()] = $student;
            }
        }

        uasort($students, static fn (Student $a, Student $b) => strcasecmp(
            ($a->getLastName() ?? '') . ' ' . ($a->getFirstName() ?? ''),
            ($b->getLastName() ?? '') . ' ' . ($b->getFirstName() ?? '')
        ));

        return array_values($students);
    }

    /**
     * @param list<ClassSubject> $subjects
     *
     * @return array<int, array<int, array<string, true>>> class subject id → pupil id → component → true
     */
    private function scoreIndex(array $subjects, Term $term): array
    {
        if ($subjects === []) {
            return [];
        }

        /** @var list<ResultComponentScore> $rows */
        $rows = $this->em->getRepository(ResultComponentScore::class)
            ->createQueryBuilder('r')
            ->andWhere('r.term = :term')
            ->andWhere('r.classSubject IN (:subjects)')
            ->setParameter('term', $term)
            ->setParameter('subjects', $subjects)
            ->getQuery()
            ->getResult();

        $index = [];
        foreach ($rows as $row) {
            $csId = (int) $row->getClassSubject()?->getId();
            $studentId = (int) $row->getStudent()?->getId();
            $component = (string) $row->getComponent();

            if ($csId > 0 && $studentId > 0 && $component !== '') {
                $index[$csId][$studentId][$component] = true;
            }
        }

        return $index;
    }
}
