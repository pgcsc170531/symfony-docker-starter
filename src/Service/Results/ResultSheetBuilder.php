<?php

namespace App\Service\Results;

use App\Entity\Tenant\BehaviourRating;
use App\Entity\Tenant\ClassSubject;
use App\Entity\Tenant\Classroom;
use App\Entity\Tenant\Enrollment;
use App\Entity\Tenant\FormTeacher;
use App\Entity\Tenant\GradingScale;
use App\Entity\Tenant\School;
use App\Entity\Tenant\Student;
use App\Entity\Tenant\StudentTermRemark;
use App\Entity\Tenant\Term;
use App\Service\SchoolLife\AttendanceSummary;
use App\Service\SchoolLife\ManualAttendance;
use App\Service\SchoolLife\TermRelease;
use App\Service\Subjects\PupilSubjects;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Everything a report card needs, computed once.
 *
 * The screen and the PDF both read this exact structure, so a parent can never see
 * one set of figures and download another. Nothing is rounded differently in two
 * places, and no second implementation of "what is a class average" can drift.
 *
 * Positions use **competition ranking** (1, 2, 2, 4) — two pupils on 85 are both
 * second, and the next is fourth. The alternative (1, 2, 2, 3) invents a position
 * that nobody holds.
 */
final class ResultSheetBuilder
{
    public function __construct(
        private EntityManagerInterface $em,
        private AttendanceSummary $attendance,
        private ManualAttendance $manualAttendance,
        private TermRelease $release,
        private AssessmentSchemeResolver $schemes,
        private ResultTrendBuilder $trend,
        private PupilSubjects $pupils,
        private ReportCardPresentation $presentation,
        private SchoolDays $schoolDays,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(Student $student, Term $term): array
    {
        $classroom = $this->classroomFor($student, $term);
        if (!$classroom) {
            return [
                'empty' => true,
                'student' => $student,
                'term' => $term,
                'presentation' => $this->presentation->forClassroom(null, null),
            ];
        }

        $school = $this->em->getRepository(School::class)->findOneBy([]);
        $grading = $this->gradingScale();

        $classSubjects = $this->pupils->subjectsFor($student, $classroom, $term->getSession());

        $rosterStudents = $this->pupils->roster($classroom);
        $roster = array_map(static fn (Student $pupil): int => (int) $pupil->getId(), $rosterStudents);
        $totalsBySubject = $this->totalsForClassroom($classroom, $term);

        // ── Subject rows ────────────────────────────────────────────────
        $subjects = [];
        $obtained = 0.0;
        $obtainable = 0.0;
        $subjectsWithResults = 0;
        $classSums = [];
        $classMaxes = [];

        foreach ($classSubjects as $classSubject) {
            /** @var ClassSubject $classSubject */
            $scheme = $this->schemes->resolve($classroom, $classSubject, $term);
            $subjectMax = $this->schemes->maximum($scheme);

            $csId = (int) $classSubject->getId();
            $mine = $totalsBySubject[$csId][(int) $student->getId()] ?? null;
            // Summed through the scheme, not by adding up whatever rows exist: a
            // mark left over from a CA the school has since dropped must not count
            // towards a total that is now out of a smaller maximum.
            // Whole numbers only: a mark is never reported to a parent as 13.6.
            $total = $mine === null ? null : (int) round($this->schemes->total($scheme, $mine['components']));

            $classTotals = [];
            $takers = $this->pupils->takerIds($classSubject, $rosterStudents);
            foreach ($roster as $studentId) {
                if (!isset($takers[$studentId])) {
                    continue;
                }

                $row = $totalsBySubject[$csId][$studentId] ?? null;
                if ($row !== null) {
                    $pupilTotal = (int) round($this->schemes->total($scheme, $row['components']));
                    $classTotals[$studentId] = $pupilTotal;
                    $classSums[$studentId] = ($classSums[$studentId] ?? 0) + $pupilTotal;
                    $classMaxes[$studentId] = ($classMaxes[$studentId] ?? 0) + $subjectMax;
                }
            }

            $average = $classTotals === [] ? null : (int) round(array_sum($classTotals) / count($classTotals));
            $highest = $classTotals === [] ? null : max($classTotals);
            $position = ($total === null || $classTotals === []) ? null : $this->competitionRank($classTotals, $total);

            $grade = $total === null ? null : $this->grade($grading, $total);

            $subjects[] = [
                'name' => $classSubject->getSubject()?->getName() ?? '—',
                'components' => array_map(
                    static fn ($value): int => (int) round((float) $value),
                    $mine['components'] ?? [],
                ),
                'ca_count' => $scheme['ca_count'],
                'ca_max' => $scheme['ca_max'],
                'theory_max' => $scheme['theory_max'],
                'practical_max' => $scheme['practical_max'],
                'exam_mode' => $scheme['exam_mode'],
                'total' => $total,
                'max' => $subjectMax,
                'grade' => $grade['grade'] ?? null,
                'remark' => $grade['remark'] ?? null,
                'class_average' => $average,
                'class_highest' => $highest,
                'position' => $position,
                'position_of' => count($classTotals),
            ];

            if ($total !== null) {
                $obtained += $total;
                $obtainable += $subjectMax;
                $subjectsWithResults++;
            }
        }

        $percentage = $obtainable > 0 ? (int) round($obtained / $obtainable * 100) : null;

        // ── Class standing across the whole term ────────────────────────
        // Each pupil is measured on the subjects they actually take, not on the
        // current pupil's list — electives and exemptions differ pupil by pupil.
        $classPercentages = [];
        foreach ($roster as $studentId) {
            if (($classMaxes[$studentId] ?? 0) > 0) {
                $classPercentages[$studentId] = (int) round(($classSums[$studentId] ?? 0) / $classMaxes[$studentId] * 100);
            }
        }

        $classAverage = $classPercentages === [] ? null : (int) round(array_sum($classPercentages) / count($classPercentages));
        $classHighest = $classPercentages === [] ? null : max($classPercentages);
        $classLowest = $classPercentages === [] ? null : min($classPercentages);
        $position = ($percentage === null || $classPercentages === []) ? null : $this->competitionRank($classPercentages, $percentage);

        $attendanceMode = $this->presentation->attendanceMode($school);
        $attendance = $attendanceMode === School::REPORT_ATTENDANCE_MANUAL
            ? $this->manualAttendance->forStudent($student, $term)
            : $this->attendance->forStudent($student, $term, $classroom);

        return [
            'empty' => false,
            'student' => $student,
            'term' => $term,
            'classroom' => $classroom,
            'school' => $school,
            'subjects' => $subjects,
            'summary' => [
                'obtained' => (int) round($obtained),
                'obtainable' => (int) round($obtainable),
                'percentage' => $percentage,
                'grade' => $percentage === null ? null : ($this->grade($grading, $percentage)['grade'] ?? null),
                'position' => $position,
                'of' => count($classPercentages),
                'class_average' => $classAverage,
                'class_highest' => $classHighest,
                'class_lowest' => $classLowest,
                'subjects_entered' => $subjectsWithResults,
                'subjects_total' => count($classSubjects),
            ],
            'grading' => $grading,
            'attendance' => $attendance,
            // How long the term was, in weekdays — shown instead of the register
            // when the school asks for day counts (report_attendance_mode).
            'school_days' => $this->schoolDays->inTerm($term),
            'behaviour' => $this->behaviourFor($student, $term),
            'remark' => $this->remarkFor($student, $term),
            'form_teacher' => $this->formTeacherFor($classroom, $term),
            // The term is "released" when every subject has passed the year-group
            // gate. A share link is only issued for a released term, so a parent
            // can never forward figures the school has not signed off.
            'released' => $this->release->isReleased($classroom, $term),
            'next_term' => $this->nextTerm($term),
            // What the parents actually ask: the day the next term starts. A
            // school that sets one term at a time records it on the term itself.
            'return_date' => $this->nextTerm($term)['start'] ?? $term->getResumptionDate(),
            'pupil_count' => count($roster),
            'trend' => $this->trend->build($student, $term),
            // How this school wants its card to look, resolved for this class: a
            // rank may be printed for JSS 2 and withheld for Nursery 1 in the
            // same school, from one setting.
            'presentation' => $this->presentation->forClassroom($school, $classroom),
        ];
    }

    // ──────────────────────────────────────────────────────────────────
    //  Internals
    // ──────────────────────────────────────────────────────────────────

    /**
     * The class a pupil sat the term in: the pupil's current class first, and
     * only an enrolment for the term's session when the pupil carries no class
     * column at all. This is the same rule every other result screen uses, so a
     * stale enrolment can never put a moved pupil back in his old arm.
     *
     * Public because the report gate must ask the same question the report does —
     * otherwise a pupil is refused a card that the builder would happily produce.
     */
    public function classroomFor(Student $student, Term $term): ?Classroom
    {
        $current = $student->getCurrentClass();
        if ($current !== null) {
            return $current;
        }

        $session = $term->getSession();
        if ($session) {
            $enrollment = $this->em->getRepository(Enrollment::class)->findOneBy(
                ['student' => $student, 'session' => $session],
                ['enrolledAt' => 'ASC']
            );
            if ($enrollment?->getClassroom()) {
                return $enrollment->getClassroom();
            }
        }

        return null;
    }

    /** @return list<int> */
    private function rosterIds(Classroom $classroom): array
    {
        $ids = [];
        foreach ($this->pupils->roster($classroom) as $student) {
            $ids[] = (int) $student->getId();
        }

        return array_values(array_unique($ids));
    }

    /**
     * One query for the whole class: every component score, grouped by
     * class-subject → student → component.
     *
     * No total is computed here on purpose. A raw sum of the rows would include a
     * component the scheme has dropped, and each subject has its own scheme — the
     * total is summed through AssessmentSchemeResolver::total() where the scheme
     * is known.
     *
     * @return array<int, array<int, array{components: array<string, float>}>>
     */
    private function totalsForClassroom(Classroom $classroom, Term $term): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT rcs.class_subject_id AS cs, rcs.student_id AS sid, rcs.component AS c, rcs.score AS s
               FROM result_component_score rcs
               INNER JOIN class_subject cs2 ON cs2.id = rcs.class_subject_id
              WHERE cs2.classroom_id = :classroom AND rcs.term_id = :term',
            ['classroom' => $classroom->getId(), 'term' => $term->getId()]
        );

        $out = [];
        foreach ($rows as $row) {
            $cs = (int) $row['cs'];
            $sid = (int) $row['sid'];
            $out[$cs][$sid]['components'][(string) $row['c']] = (float) $row['s'];
        }

        return $out;
    }

    /**
     * Competition ranking: equal scores share a place, the next place skips.
     *
     * @param array<int, float> $scores
     */
    private function competitionRank(array $scores, float $mine): int
    {
        $better = 0;
        foreach ($scores as $score) {
            if ($score > $mine + 0.0001) {
                $better++;
            }
        }

        return $better + 1;
    }

    /** @return list<array{grade: string, min: float, max: float, remark: string|null}> */
    private function gradingScale(): array
    {
        $rows = $this->em->getRepository(GradingScale::class)->findBy([], ['minScore' => 'DESC']);

        $out = [];
        foreach ($rows as $scale) {
            $out[] = [
                'grade' => (string) $scale->getGrade(),
                'min' => (float) $scale->getMinScore(),
                'max' => (float) $scale->getMaxScore(),
                'remark' => $scale->getRemark(),
            ];
        }

        return $out;
    }

    /**
     * @param list<array{grade: string, min: float, max: float, remark: string|null}> $grading
     *
     * @return array{grade: string, remark: string|null}|null
     */
    private function grade(array $grading, float $score): ?array
    {
        foreach ($grading as $band) {
            if ($score >= $band['min'] - 0.0001 && $score <= $band['max'] + 0.0001) {
                return ['grade' => $band['grade'], 'remark' => $band['remark']];
            }
        }

        // Fall back to the highest band the score clears, so a score above the top
        // of the scale still prints something defensible.
        foreach ($grading as $band) {
            if ($score >= $band['min']) {
                return ['grade' => $band['grade'], 'remark' => $band['remark']];
            }
        }

        return null;
    }

    /**
     * @return array{AFFECTIVE: list<array{label: string, score: int}>, PSYCHOMOTOR: list<array{label: string, score: int}>}
     */
    private function behaviourFor(Student $student, Term $term): array
    {
        $out = ['AFFECTIVE' => [], 'PSYCHOMOTOR' => []];

        $ratings = $this->em->getRepository(BehaviourRating::class)
            ->createQueryBuilder('r')
            ->addSelect('t')
            ->join('r.trait', 't')
            ->andWhere('r.student = :student')
            ->andWhere('r.term = :term')
            ->andWhere('t.isActive = :active')
            ->setParameter('student', $student)
            ->setParameter('term', $term)
            ->setParameter('active', true)
            ->orderBy('t.sortOrder', 'ASC')
            ->getQuery()
            ->getResult();

        foreach ($ratings as $rating) {
            $trait = $rating->getTrait();
            $domain = $trait?->getDomain();
            if ($domain === null || !isset($out[$domain])) {
                continue;
            }
            $out[$domain][] = ['label' => $trait->getLabel(), 'score' => $rating->getScore()];
        }

        return $out;
    }

    /**
     * @return array{
     *     text: string|null, author: string|null, updated_at: \DateTimeImmutable|null,
     *     hod: array{text: string|null, author: string|null, updated_at: \DateTimeImmutable|null},
     *     principal: array{text: string|null, author: string|null, updated_at: \DateTimeImmutable|null}
     * }|null
     */
    private function remarkFor(Student $student, Term $term): ?array
    {
        $remark = $this->em->getRepository(StudentTermRemark::class)->findOneBy([
            'student' => $student,
            'term' => $term,
        ]);

        if (!$remark) {
            return null;
        }

        return [
            'text' => $remark->getText(),
            'author' => $remark->getAuthor()?->getUser()?->getFullName(),
            'updated_at' => $remark->getUpdatedAt() ?? $remark->getCreatedAt(),
            'hod' => [
                'text' => $remark->getHodText(),
                'author' => $remark->getHodAuthor()?->getUser()?->getFullName(),
                'updated_at' => $remark->getHodUpdatedAt(),
            ],
            'principal' => [
                'text' => $remark->getPrincipalText(),
                'author' => $remark->getPrincipalAuthor()?->getUser()?->getFullName(),
                'updated_at' => $remark->getPrincipalUpdatedAt(),
            ],
        ];
    }

    /**
     * @return array{name: string, title: string|null}|null
     */
    private function formTeacherFor(Classroom $classroom, Term $term): ?array
    {
        $assignment = $this->em->getRepository(FormTeacher::class)->findOneBy([
            'classroom' => $classroom,
            'term' => $term,
        ]);

        $staff = $assignment?->getStaff();
        $name = $staff?->getUser()?->getFullName();
        if (!$name) {
            return null;
        }

        return ['name' => $name, 'title' => $staff?->getTitle()];
    }

    /** @return array{name: string, start: \DateTimeImmutable|null}|null */
    private function nextTerm(Term $term): ?array
    {
        $session = $term->getSession();
        if (!$session || !$term->getEndDate()) {
            return null;
        }

        $next = $this->em->getRepository(Term::class)
            ->createQueryBuilder('t')
            ->andWhere('t.session = :session')
            ->andWhere('t.startDate > :end')
            ->setParameter('session', $session)
            ->setParameter('end', $term->getEndDate())
            ->orderBy('t.startDate', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $next ? ['name' => (string) $next->getName(), 'start' => $next->getStartDate()] : null;
    }
}
