<?php

namespace App\Service\SchoolLife;

use App\Entity\Tenant\AttendanceRegister;
use App\Entity\Tenant\Classroom;
use App\Entity\Tenant\Term;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Per-pupil attendance totals for one class and one term.
 *
 * Two deliberate rules, both from ATTENDANCE-AND-BEHAVIOUR-DESIGN.md:
 *
 *  1. **`opened` means attendance sessions actually taken**, never the length of
 *     the term. Nigerian school practice takes attendance twice a day (morning
 *     and afternoon), so a FULL-day register counts as two sessions while an
 *     explicit AM/PM pair counts one each. If a form master skipped three days
 *     the card says 2 fewer sessions, not 2 more — we never invent attendance
 *     nobody recorded.
 *
 *  2. **A pupil admitted mid-term is measured from their enrolment date**, so a
 *     child who joined in week six is not shown as 12% attendance.
 *
 * Days where a pupil has no entry at all are reported as `unmarked` rather than
 * being silently counted as present or absent.
 */
final class AttendanceSummary
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * @param array<int, array{student: \App\Entity\Tenant\Student, from: \DateTimeImmutable}> $roster
     *
     * @return array{
     *     opened: int,
     *     rows: array<int, array{
     *         student: \App\Entity\Tenant\Student,
     *         present: int, late: int, absent: int, excused: int,
     *         opened: int, unmarked: int, rate: float|null
     *     }>
     * }
     */
    public function forClassroomTerm(Classroom $classroom, Term $term, array $roster): array
    {
        [$registers, $entriesByStudent] = $this->load($classroom, $term);

        $openedTotal = 0;
        foreach ($registers as $register) {
            $openedTotal += $register['weight'];
        }
        $rows = [];

        foreach ($roster as $studentId => $info) {
            $student = $info['student'];
            $from = $info['from'];

            $present = $late = $absent = $excused = $unmarked = $opened = 0;

            foreach ($registers as $register) {
                if ($register['date'] < $from->format('Y-m-d')) {
                    continue; // before this pupil joined
                }
                $weight = $register['weight'];
                $opened += $weight;

                $status = $entriesByStudent[$studentId][$register['id']] ?? null;
                match ($status) {
                    'P' => $present += $weight,
                    'L' => $late += $weight,
                    'A' => $absent += $weight,
                    'E' => $excused += $weight,
                    default => $unmarked += $weight,
                };
            }

            $attended = $present + $late;
            $rows[$studentId] = [
                'student' => $student,
                'present' => $present,
                'late' => $late,
                'absent' => $absent,
                'excused' => $excused,
                'opened' => $opened,
                'unmarked' => $unmarked,
                'rate' => $opened > 0 ? round($attended / $opened * 100, 1) : null,
            ];
        }

        return ['opened' => $openedTotal, 'rows' => $rows];
    }

    /** @return array<int, array{present: int, late: int, absent: int, excused: int, opened: int, unmarked: int, rate: float|null}> */
    public function forStudent(\App\Entity\Tenant\Student $student, Term $term, ?Classroom $classroom = null): array
    {
        $classroom ??= $student->getCurrentClassroom();
        if (!$classroom) {
            return ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0, 'opened' => 0, 'unmarked' => 0, 'rate' => null];
        }

        $summary = $this->forClassroomTerm($classroom, $term, [
            (int) $student->getId() => ['student' => $student, 'from' => $term->getStartDate() ?? new \DateTimeImmutable()],
        ]);

        return $summary['rows'][(int) $student->getId()] ?? [
            'present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0,
            'opened' => 0, 'unmarked' => 0, 'rate' => null,
        ];
    }

    /**
     * @return array{0: list<array{id: int, date: string, weight: int}>, 1: array<int, array<int, string>>}
     *         [ordered registers with session weight, studentId => registerId => status]
     */
    private function load(Classroom $classroom, Term $term): array
    {
        $conn = $this->em->getConnection();

        $registerRows = $conn->fetchAllAssociative(
            'SELECT id, register_date, slot FROM attendance_register
              WHERE classroom_id = :c AND term_id = :t
              ORDER BY register_date ASC, slot ASC',
            ['c' => $classroom->getId(), 't' => $term->getId()]
        );

        $registers = [];
        $byRegister = [];
        foreach ($registerRows as $row) {
            $id = (int) $row['id'];
            $dateKey = substr((string) $row['register_date'], 0, 10);
            $slot = strtoupper((string) ($row['slot'] ?? AttendanceRegister::SLOT_FULL));
            // A full-day register is both sittings; explicit AM/PM registers are one each.
            $weight = $slot === AttendanceRegister::SLOT_FULL ? 2 : 1;
            $registers[] = ['id' => $id, 'date' => $dateKey, 'weight' => $weight];
            $byRegister[$id] = $dateKey;
        }

        if ($registers === []) {
            return [[], []];
        }

        $entryRows = $conn->fetchAllAssociative(
            'SELECT e.student_id, e.register_id, e.status
               FROM attendance_entry e
               INNER JOIN attendance_register r ON r.id = e.register_id
              WHERE r.classroom_id = :c AND r.term_id = :t',
            ['c' => $classroom->getId(), 't' => $term->getId()]
        );

        $byStudent = [];
        foreach ($entryRows as $row) {
            $registerId = (int) $row['register_id'];
            if (!isset($byRegister[$registerId])) {
                continue;
            }
            $byStudent[(int) $row['student_id']][$registerId] = (string) $row['status'];
        }

        return [$registers, $byStudent];
    }
}
