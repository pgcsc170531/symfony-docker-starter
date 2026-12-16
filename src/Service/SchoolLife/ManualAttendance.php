<?php

namespace App\Service\SchoolLife;

use App\Entity\Tenant\Student;
use App\Entity\Tenant\StudentTermAttendance;
use App\Entity\Tenant\Term;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reads the manual attendance totals entered by a form teacher.
 *
 * The card talks in attendance sessions (morning + afternoon), so every manual
 * day is multiplied by two. The opening total comes from the school calendar
 * (weekdays minus custom holidays), giving the same 140/144 figure the school
 * expects; if the term has no dates yet we fall back to the entered days.
 */
final class ManualAttendance
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SchoolCalendar $calendar,
    ) {
    }

    /** @return array<int, StudentTermAttendance> keyed by student id */
    public function forTermAndStudents(Term $term, array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }

        $rows = $this->em->getRepository(StudentTermAttendance::class)->findBy([
            'term' => $term,
            'student' => $studentIds,
        ]);

        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row->getStudent()?->getId();
            if ($id > 0) {
                $out[$id] = $row;
            }
        }

        return $out;
    }

    public function find(Student $student, Term $term): ?StudentTermAttendance
    {
        return $this->em->getRepository(StudentTermAttendance::class)
            ->findOneBy(['student' => $student, 'term' => $term]);
    }

    /**
     * @return array{present: int, late: int, absent: int, excused: int, opened: int, unmarked: int, rate: float|null}|null
     */
    public function forStudent(Student $student, Term $term): ?array
    {
        $row = $this->find($student, $term);
        if ($row === null) {
            return null;
        }

        return $this->summary($row, count($this->calendar->schoolDays($term)));
    }

    /**
     * @return array{present: int, late: int, absent: int, excused: int, opened: int, unmarked: int, rate: float|null}
     */
    public function summary(StudentTermAttendance $row, int $schoolDays): array
    {
        $presentDays = $row->getPresentDays();
        $absentDays = $row->getAbsentDays();
        $days = $schoolDays > 0 ? $schoolDays : $presentDays + $absentDays;
        $sessions = StudentTermAttendance::SESSIONS_PER_DAY;

        $opened = $days * $sessions;
        $present = $presentDays * $sessions;
        $absent = $absentDays * $sessions;
        $unmarked = max(0, $days - $presentDays - $absentDays) * $sessions;

        return [
            'present' => $present,
            'late' => 0,
            'absent' => $absent,
            'excused' => 0,
            'opened' => $opened,
            'unmarked' => $unmarked,
            'rate' => $opened > 0 ? round($present / $opened * 100, 1) : null,
        ];
    }
}
