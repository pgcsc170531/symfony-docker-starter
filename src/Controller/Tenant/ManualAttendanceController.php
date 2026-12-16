<?php

namespace App\Controller\Tenant;

use App\Entity\Tenant\Classroom;
use App\Entity\Tenant\FormTeacher;
use App\Entity\Tenant\School;
use App\Entity\Tenant\Student;
use App\Entity\Tenant\StudentTermAttendance;
use App\Entity\Tenant\Term;
use App\Service\SchoolLife\ManualAttendance;
use App\Service\SchoolLife\SchoolCalendar;
use App\Service\SchoolLife\TermRelease;
use App\Service\Subjects\PupilSubjects;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Quick manual attendance totals for a class and term.
 *
 * Enabled only while the school's report-card attendance mode is "Manual
 * totals". Teachers enter days present and days absent; the report card turns
 * each day into two sessions (morning + afternoon) and uses the term calendar
 * for the opening total. Switching the setting back to Daily register next term
 * hides this menu and leaves the daily register untouched.
 */
#[Route('/manual-attendance')]
#[IsGranted('ROLE_TEACHER')]
final class ManualAttendanceController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PupilSubjects $pupils,
        private readonly SchoolCalendar $calendar,
        private readonly ManualAttendance $manual,
        private readonly TermRelease $release,
    ) {
    }

    #[Route('', name: 'app_tenant_manual_attendance', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $school = $this->em->getRepository(School::class)->findOneBy([]);
        if (!$school instanceof School || $school->getReportAttendanceMode() !== School::REPORT_ATTENDANCE_MANUAL) {
            $this->addFlash('error', 'Manual attendance is switched off. An administrator can turn it on in Settings → Report card → Attendance on the card.');

            return $this->redirectToRoute('app_tenant_dashboard');
        }

        $term = $this->em->getRepository(Term::class)->findOneBy(['isActive' => true]);
        if (!$term instanceof Term) {
            throw $this->createNotFoundException('No active term. Ask an administrator to activate one.');
        }

        $classroom = $this->resolveClassroom($request, $term);
        $roster = $this->pupils->roster($classroom);
        usort($roster, static fn (Student $a, Student $b) => strcasecmp(
            ($a->getLastName() ?? '') . ' ' . ($a->getFirstName() ?? ''),
            ($b->getLastName() ?? '') . ' ' . ($b->getFirstName() ?? '')
        ));

        $schoolDays = count($this->calendar->schoolDays($term));
        $locked = $this->release->isReleased($classroom, $term);

        if ($request->isMethod('POST')) {
            return $this->save($request, $classroom, $term, $roster, $schoolDays, $locked);
        }

        $existing = $this->manual->forTermAndStudents(
            $term,
            array_map(static fn (Student $student): int => (int) $student->getId(), $roster)
        );

        return $this->render('tenant/manual_attendance/index.html.twig', [
            'term' => $term,
            'classroom' => $classroom,
            'classes' => $this->availableClasses($term),
            'roster' => $roster,
            'existing' => $existing,
            'schoolDays' => $schoolDays,
            'totalSessions' => $schoolDays * StudentTermAttendance::SESSIONS_PER_DAY,
            'locked' => $locked,
        ]);
    }

    /** @param list<Student> $roster */
    private function save(
        Request $request,
        Classroom $classroom,
        Term $term,
        array $roster,
        int $schoolDays,
        bool $locked,
    ): Response {
        $redirect = $this->redirectToRoute('app_tenant_manual_attendance', [
            'classroom' => $classroom->getId(),
        ]);

        if ($locked) {
            $this->addFlash('error', 'This term is released. Attendance totals are read-only.');

            return $redirect;
        }

        if (!$this->isCsrfTokenValid(
            'manual_attendance_' . $classroom->getId() . '_' . $term->getId(),
            (string) $request->request->get('_token')
        )) {
            $this->addFlash('error', 'That form expired. Please try again.');

            return $redirect;
        }

        $params = $request->request->all();
        $presentInputs = (array) ($params['present'] ?? []);
        $absentInputs = (array) ($params['absent'] ?? []);

        $existing = $this->manual->forTermAndStudents(
            $term,
            array_map(static fn (Student $student): int => (int) $student->getId(), $roster)
        );

        $staff = $this->getUser()?->getStaff();
        $actor = $this->getUser()?->getUserIdentifier() ?? 'staff';
        $saved = 0;
        $cleared = 0;
        $invalid = [];

        foreach ($roster as $student) {
            $id = (int) $student->getId();
            $presentRaw = trim((string) ($presentInputs[$id] ?? ''));
            $absentRaw = trim((string) ($absentInputs[$id] ?? ''));
            $row = $existing[$id] ?? null;

            if ($presentRaw === '' && $absentRaw === '') {
                if ($row !== null) {
                    $this->em->remove($row);
                    ++$cleared;
                }
                continue;
            }

            if ($presentRaw !== '' && !preg_match('/^\d+$/', $presentRaw)) {
                $invalid[] = $student->getFullName();
                continue;
            }
            if ($absentRaw !== '' && !preg_match('/^\d+$/', $absentRaw)) {
                $invalid[] = $student->getFullName();
                continue;
            }

            $present = $presentRaw === '' ? null : (int) $presentRaw;
            $absent = $absentRaw === '' ? null : (int) $absentRaw;

            // Entering one field is enough; the other is the remaining school days.
            if ($present === null) {
                $present = max(0, $schoolDays - (int) $absent);
            }
            if ($absent === null) {
                $absent = max(0, $schoolDays - $present);
            }

            if ($schoolDays > 0 && $present + $absent > $schoolDays) {
                $invalid[] = $student->getFullName();
                continue;
            }

            if ($row === null) {
                $row = (new StudentTermAttendance())
                    ->setStudent($student)
                    ->setTerm($term);
                $this->em->persist($row);
            }

            $row->setPresentDays($present)
                ->setAbsentDays($absent)
                ->touch($staff, $actor);
            ++$saved;
        }

        $this->em->flush();

        if ($saved > 0 || $cleared > 0) {
            $parts = [];
            if ($saved > 0) {
                $parts[] = sprintf('%d %s saved.', $saved, $saved === 1 ? 'pupil' : 'pupils');
            }
            if ($cleared > 0) {
                $parts[] = sprintf('%d manual total%s cleared.', $cleared, $cleared === 1 ? '' : 's');
            }
            $this->addFlash('success', implode(' ', $parts));
        } else {
            $this->addFlash('info', 'Nothing changed.');
        }

        if ($invalid !== []) {
            $this->addFlash('error', sprintf(
                'Present + absent days cannot exceed the %d school days for: %s.',
                $schoolDays,
                implode(', ', array_unique($invalid))
            ));
        }

        return $redirect;
    }

    /** The class this user is form master of for the active term, if any. */
    private function formTeacherClassroom(Term $term): ?Classroom
    {
        $staff = $this->getUser()?->getStaff();
        if (!$staff) {
            return null;
        }

        $assignment = $this->em->getRepository(FormTeacher::class)->findOneBy([
            'staff' => $staff,
            'term' => $term,
        ]);

        return $assignment?->getClassroom();
    }

    private function resolveClassroom(Request $request, Term $term): Classroom
    {
        $own = $this->formTeacherClassroom($term);
        $requested = (int) $request->query->get('classroom', 0);

        if ($requested > 0 && ($own === null || $this->isGranted('ROLE_ADMIN'))) {
            $classroom = $this->em->getRepository(Classroom::class)->find($requested);
            if (!$classroom) {
                throw $this->createNotFoundException('No such class.');
            }

            return $classroom;
        }

        if ($own) {
            return $own;
        }

        if ($this->isGranted('ROLE_ADMIN')) {
            $classroom = $this->em->getRepository(Classroom::class)->findOneBy([], ['name' => 'ASC']);
            if ($classroom) {
                return $classroom;
            }
        }

        throw $this->createAccessDeniedException(
            'You are not a form master for the active term, so you have no class to look after.'
        );
    }

    /** @return list<Classroom> */
    private function availableClasses(Term $term): array
    {
        $own = $this->formTeacherClassroom($term);
        if ($own && !$this->isGranted('ROLE_ADMIN')) {
            return [$own];
        }

        return $this->em->getRepository(Classroom::class)->findBy([], ['name' => 'ASC']);
    }
}
