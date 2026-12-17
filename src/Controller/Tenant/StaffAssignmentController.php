<?php

namespace App\Controller\Tenant;

use App\Entity\Tenant\Classroom;
use App\Entity\Tenant\Department;
use App\Entity\Tenant\DepartmentHead;
use App\Entity\Tenant\FormTeacher;
use App\Entity\Tenant\Session;
use App\Entity\Tenant\Staff;
use App\Entity\Tenant\Subject;
use App\Entity\Tenant\SubjectTeacher;
use App\Entity\Tenant\Term;
use App\Entity\Tenant\User;
use App\Entity\Tenant\YearGroup;
use App\Entity\Tenant\YearGroupMaster;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/staff-assignments')]
#[IsGranted('ROLE_ADMIN')]
class StaffAssignmentController extends AbstractController
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    #[Route('/year-group-master', name: 'app_tenant_year_group_master', methods: ['GET', 'POST'])]
    public function yearGroupMaster(Request $request): Response
    {
        if ($request->isMethod('POST')) {
            $staffId = $request->request->get('staff');
            $yearGroupId = $request->request->get('year_group');
            $sessionId = $request->request->get('session');

            if ($staffId && $yearGroupId && $sessionId) {
                $staff = $this->resolveStaff((int) $staffId);
                $yearGroup = $this->em->getRepository(YearGroup::class)->find($yearGroupId);
                $session = $this->em->getRepository(Session::class)->find($sessionId);

                if ($staff && $yearGroup && $session) {
                    $existing = $this->em->getRepository(YearGroupMaster::class)->findOneBy([
                        'staff' => $staff,
                        'yearGroup' => $yearGroup,
                        'session' => $session,
                    ]);

                    if (!$existing) {
                        $ygm = new YearGroupMaster();
                        $ygm->setStaff($staff)
                            ->setYearGroup($yearGroup)
                            ->setSession($session);
                        $this->em->persist($ygm);
                        $this->em->flush();
                        $this->addFlash('success', 'Year Group Master assigned.');
                    } else {
                        $this->addFlash('warning', 'That assignment already exists.');
                    }
                } else {
                    $this->addFlash('error', 'That staff member, year group or session could not be found. Pick the person again from the search list.');
                }
            } else {
                $this->addFlash('error', 'Choose a staff member, a year group and a session.');
            }

            return $this->redirectToRoute('app_tenant_year_group_master');
        }

        return $this->render('tenant/staff_assignment/year_group_master.html.twig', [
            'staffOptions' => $this->staffOptions(),
            'yearGroups' => $this->em->getRepository(YearGroup::class)->findBy([], ['name' => 'ASC']),
            'sessions' => $this->em->getRepository(Session::class)->findBy([], ['id' => 'DESC']),
            'assignments' => $this->em->getRepository(YearGroupMaster::class)->findBy([], ['session' => 'DESC']),
        ]);
    }

    #[Route('/year-group-master/{id}/remove', name: 'app_tenant_year_group_master_remove', methods: ['POST'])]
    public function removeYearGroupMaster(YearGroupMaster $assignment, Request $request): Response
    {
        if ($this->isCsrfTokenValid('ygm' . $assignment->getId(), $request->request->get('_token'))) {
            $this->em->remove($assignment);
            $this->em->flush();
            $this->addFlash('success', 'Assignment removed.');
        }

        return $this->redirectToRoute('app_tenant_year_group_master');
    }

    #[Route('/form-teacher', name: 'app_tenant_form_teacher', methods: ['GET', 'POST'])]
    public function formTeacher(Request $request): Response
    {
        if ($request->isMethod('POST')) {
            $staffId = $request->request->get('staff');
            $classroomId = $request->request->get('classroom');
            $termId = $request->request->get('term');

            if ($staffId && $classroomId && $termId) {
                $staff = $this->resolveStaff((int) $staffId);
                $classroom = $this->em->getRepository(Classroom::class)->find($classroomId);
                $term = $this->em->getRepository(Term::class)->find($termId);

                if ($staff && $classroom && $term) {
                    $existing = $this->em->getRepository(FormTeacher::class)->findOneBy([
                        'staff' => $staff,
                        'classroom' => $classroom,
                        'term' => $term,
                    ]);

                    if (!$existing) {
                        $formTeacher = new FormTeacher();
                        $formTeacher->setStaff($staff)
                            ->setClassroom($classroom)
                            ->setTerm($term);
                        $this->em->persist($formTeacher);
                        $this->em->flush();
                        $this->addFlash('success', 'Form Teacher assigned.');
                    } else {
                        $this->addFlash('warning', 'That assignment already exists.');
                    }
                } else {
                    $this->addFlash('error', 'That staff member, class or term could not be found. Pick the person again from the search list.');
                }
            } else {
                $this->addFlash('error', 'Choose a staff member, a class and a term.');
            }

            return $this->redirectToRoute('app_tenant_form_teacher');
        }

        return $this->render('tenant/staff_assignment/form_teacher.html.twig', [
            'staffOptions' => $this->staffOptions(),
            'classrooms' => $this->em->getRepository(Classroom::class)->findBy([], ['name' => 'ASC']),
            'terms' => $this->em->getRepository(Term::class)->findBy([], ['id' => 'DESC']),
            'assignments' => $this->em->getRepository(FormTeacher::class)->findBy([], ['term' => 'DESC']),
        ]);
    }

    #[Route('/form-teacher/{id}/remove', name: 'app_tenant_form_teacher_remove', methods: ['POST'])]
    public function removeFormTeacher(FormTeacher $assignment, Request $request): Response
    {
        if ($this->isCsrfTokenValid('ft' . $assignment->getId(), $request->request->get('_token'))) {
            $this->em->remove($assignment);
            $this->em->flush();
            $this->addFlash('success', 'Assignment removed.');
        }

        return $this->redirectToRoute('app_tenant_form_teacher');
    }

    #[Route('/hod', name: 'app_tenant_hod', methods: ['GET', 'POST'])]
    public function hod(Request $request): Response
    {
        if ($request->isMethod('POST')) {
            $staffId = $request->request->get('staff');
            $departmentId = $request->request->get('department');
            $sessionId = $request->request->get('session');

            if ($staffId && $departmentId && $sessionId) {
                $staff = $this->resolveStaff((int) $staffId);
                $department = $this->em->getRepository(Department::class)->find($departmentId);
                $session = $this->em->getRepository(Session::class)->find($sessionId);

                if ($staff && $department && $session) {
                    $existing = $this->em->getRepository(DepartmentHead::class)->findOneBy([
                        'staff' => $staff,
                        'department' => $department,
                        'session' => $session,
                    ]);

                    if (!$existing) {
                        $hod = new DepartmentHead();
                        $hod->setStaff($staff)
                            ->setDepartment($department)
                            ->setSession($session);
                        $this->em->persist($hod);
                        $this->em->flush();
                        $this->addFlash('success', 'HOD assigned.');
                    } else {
                        $this->addFlash('warning', 'That assignment already exists.');
                    }
                } else {
                    $this->addFlash('error', 'That staff member, department or session could not be found. Pick the person again from the search list.');
                }
            } else {
                $this->addFlash('error', 'Choose a staff member, a department and a session.');
            }

            return $this->redirectToRoute('app_tenant_hod');
        }

        return $this->render('tenant/staff_assignment/hod.html.twig', [
            'staffOptions' => $this->staffOptions(),
            'departments' => $this->em->getRepository(Department::class)->findBy([], ['name' => 'ASC']),
            'sessions' => $this->em->getRepository(Session::class)->findBy([], ['id' => 'DESC']),
            'assignments' => $this->em->getRepository(DepartmentHead::class)->findBy([], ['session' => 'DESC']),
        ]);
    }

    #[Route('/hod/{id}/remove', name: 'app_tenant_hod_remove', methods: ['POST'])]
    public function removeHod(DepartmentHead $assignment, Request $request): Response
    {
        if ($this->isCsrfTokenValid('hod' . $assignment->getId(), $request->request->get('_token'))) {
            $this->em->remove($assignment);
            $this->em->flush();
            $this->addFlash('success', 'Assignment removed.');
        }

        return $this->redirectToRoute('app_tenant_hod');
    }

    private function staffOptions(): array
    {
        $options = [];
        foreach ($this->em->getRepository(User::class)->findBy([], ['id' => 'ASC']) as $user) {
            if ($this->isStaffAccount($user)) {
                $options[] = [
                    'id' => $user->getId(),
                    'name' => $user->getFullName() ?? $user->getEmail(),
                ];
            }
        }

        return $options;
    }

    private function isStaffAccount(User $user): bool
    {
        foreach (['ROLE_TENANT_SUPER_ADMIN', 'ROLE_ADMIN', 'ROLE_BURSAR', 'ROLE_STORE', 'ROLE_TEACHER', 'ROLE_HOD'] as $role) {
            if (in_array($role, $user->getRoles(), true)) {
                return true;
            }
        }

        return false;
    }

    private function resolveStaff(?int $userId): ?Staff
    {
        $user = $this->em->getRepository(User::class)->find($userId);
        if (!$user) {
            return null;
        }

        $staff = $this->em->getRepository(Staff::class)->findOneBy(['user' => $user]);
        if (!$staff) {
            $staff = new Staff();
            $staff->setUser($user);
            $this->em->persist($staff);
        }

        return $staff;
    }

    /** Look up an existing staff row without creating one. */
    private function findStaff(?int $userId): ?Staff
    {
        if (!$userId) {
            return null;
        }

        return $this->em->getRepository(Staff::class)->findOneBy(['user' => $userId]);
    }

    #[Route('/subject-teacher', name: 'app_tenant_subject_teacher', methods: ['GET', 'POST'])]
    public function subjectTeacher(Request $request): Response
    {
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('subject_teacher_bulk', (string) $request->request->get('_token'))) {
                $this->addFlash('error', 'That form expired. Please try again.');

                return $this->redirectToRoute('app_tenant_subject_teacher');
            }

            $staffId = $request->request->get('staff');
            $termId = $request->request->get('term');

            /*
             * One teacher, any number of subjects, any number of classes, one submit.
             *
             * A nursery teacher takes every subject in one class; a secondary teacher
             * takes one subject across three arms. Both are the same gesture here:
             * tick the subjects, tick the classes, submit. Every (teacher, subject,
             * class, term) combination becomes its own row, because that is what a
             * mark, an approval and a report anchor to.
             */
            $subjectIds = array_values(array_unique(array_map(
                'intval',
                array_filter((array) ($request->request->all()['subjects'] ?? []), 'is_scalar')
            )));

            // A page rendered before subjects became a list still posts one subject.
            if ($subjectIds === [] && $request->request->get('subject')) {
                $subjectIds = [(int) $request->request->get('subject')];
            }

            $classroomIds = array_values(array_unique(array_map(
                'intval',
                array_filter((array) ($request->request->all()['classrooms'] ?? []), 'is_scalar')
            )));

            if (!$staffId || $subjectIds === [] || !$termId || $classroomIds === []) {
                $this->addFlash('error', 'Choose a staff member, at least one subject, a term and at least one class.');

                return $this->redirectToRoute('app_tenant_subject_teacher');
            }

            $staff = $this->resolveStaff((int) $staffId);
            $term = $this->em->getRepository(Term::class)->find($termId);
            $subjects = $this->em->getRepository(Subject::class)->findBy(['id' => $subjectIds]);
            $classrooms = $this->em->getRepository(Classroom::class)->findBy(['id' => $classroomIds]);

            if (!$staff || !$term || $subjects === [] || $classrooms === []) {
                $this->addFlash('error', 'That staff member, subject or term could not be found. Pick the person again from the search list.');

                return $this->redirectToRoute('app_tenant_subject_teacher');
            }

            // One query for the whole submission: every assignment this teacher already
            // holds for the term, keyed subject|class.
            $existing = [];
            foreach ($this->em->getRepository(SubjectTeacher::class)->findBy([
                'staff' => $staff,
                'term' => $term,
            ]) as $row) {
                $existing[sprintf('%d|%d', (int) $row->getSubject()?->getId(), (int) $row->getClassroom()?->getId())] = true;
            }

            $created = 0;
            $skipped = 0;

            foreach ($subjects as $subject) {
                foreach ($classrooms as $classroom) {
                    $key = sprintf('%d|%d', (int) $subject->getId(), (int) $classroom->getId());

                    if (isset($existing[$key])) {
                        ++$skipped;

                        continue;
                    }

                    // Hold the pair in memory too, so this request cannot insert it twice.
                    $existing[$key] = true;

                    $assignment = new SubjectTeacher();
                    $assignment->setStaff($staff)
                        ->setSubject($subject)
                        ->setClassroom($classroom)
                        ->setTerm($term);
                    $this->em->persist($assignment);
                    ++$created;
                }
            }

            $this->em->flush();

            $teacher = $staff->getUser()?->getFullName() ?? $staff->getUser()?->getEmail() ?? 'The teacher';
            $subjectCount = count($subjects);
            $classCount = count($classrooms);
            $termLabel = (string) $term->getName();

            if ($created > 0) {
                $message = sprintf(
                    '%s set to teach %d subject%s in %d class%s for %s — %d assignment%s.',
                    $teacher,
                    $subjectCount,
                    $subjectCount === 1 ? '' : 's',
                    $classCount,
                    $classCount === 1 ? '' : 'es',
                    $termLabel,
                    $created,
                    $created === 1 ? '' : 's'
                );
                if ($skipped > 0) {
                    $message .= sprintf(' %d already existed and %s left alone.', $skipped, $skipped === 1 ? 'was' : 'were');
                }
                $this->addFlash('success', $message);
            } else {
                $this->addFlash('info', sprintf(
                    '%s already teaches %d subject%s in %d class%s for %s — nothing was added.',
                    $teacher,
                    $subjectCount,
                    $subjectCount === 1 ? '' : 's',
                    $classCount,
                    $classCount === 1 ? '' : 'es',
                    $termLabel
                ));
            }

            return $this->redirectToRoute('app_tenant_subject_teacher', ['tab' => 'assigned']);
        }

        $q = trim((string) $request->query->get('q', ''));

        // Match the row, not a table: staff name or email, subject, class or term.
        $qb = $this->em->getRepository(SubjectTeacher::class)->createQueryBuilder('st')
            ->join('st.staff', 'staff')->addSelect('staff')
            ->join('staff.user', 'u')->addSelect('u')
            ->join('st.subject', 'sub')->addSelect('sub')
            ->join('st.classroom', 'classroom')->addSelect('classroom')
            ->join('st.term', 't')->addSelect('t')
            ->orderBy('t.id', 'DESC')
            ->addOrderBy('u.fullName', 'ASC')
            ->addOrderBy('sub.name', 'ASC')
            ->addOrderBy('classroom.name', 'ASC');

        if ($q !== '') {
            $qb->andWhere('LOWER(u.fullName) LIKE :q'
                    . ' OR LOWER(u.email) LIKE :q'
                    . ' OR LOWER(sub.name) LIKE :q'
                    . ' OR LOWER(classroom.name) LIKE :q'
                    . ' OR LOWER(t.name) LIKE :q')
                ->setParameter('q', '%' . mb_strtolower($q) . '%');
        }

        /*
         * One card per teacher per term — not one per class or per subject.
         * A teacher who takes ten subjects in one arm is one assignment list,
         * not ten cards repeating the same name; editing it should open one
         * panel with every subject and class already ticked.
         */
        $rows = $qb->getQuery()->getResult();
        $groups = [];
        foreach ($rows as $row) {
            $key = sprintf(
                '%d|%d',
                (int) $row->getStaff()?->getId(),
                (int) $row->getTerm()?->getId()
            );

            $groups[$key] ??= [
                'staff' => $row->getStaff(),
                'term' => $row->getTerm(),
                'subjects' => [],
                'classrooms' => [],
                'rows' => [],
            ];

            $groups[$key]['rows'][] = $row;

            if ($row->getSubject()) {
                $groups[$key]['subjects'][(int) $row->getSubject()->getId()] = $row->getSubject();
            }
            if ($row->getClassroom()) {
                $groups[$key]['classrooms'][(int) $row->getClassroom()->getId()] = $row->getClassroom();
            }
        }

        foreach ($groups as &$group) {
            uasort($group['subjects'], static fn (Subject $a, Subject $b): int => strcasecmp(
                (string) $a->getName(),
                (string) $b->getName()
            ));
            uasort($group['classrooms'], static fn (Classroom $a, Classroom $b): int => strcasecmp(
                (string) $a->getName(),
                (string) $b->getName()
            ));

            $teacher = $group['staff']?->getUser();
            $group['edit'] = [
                'staff_id' => $teacher?->getId(),
                'staff_name' => $teacher?->getFullName() ?: $teacher?->getEmail(),
                'term_id' => $group['term']?->getId(),
                'subjects' => array_keys($group['subjects']),
                'classrooms' => array_keys($group['classrooms']),
            ];
        }
        unset($group);

        // Pick list for the form: every class under its level, so "all the JSS 1
        // arms" is one glance instead of a scan of a flat list.
        $classroomGroups = [];
        foreach ($this->em->getRepository(Classroom::class)->findBy([], ['name' => 'ASC']) as $classroom) {
            $classroomGroups[$classroom->getYearGroup()?->getName() ?? 'Other classes'][] = $classroom;
        }
        uksort($classroomGroups, 'strnatcasecmp');

        return $this->render('tenant/staff_assignment/subject_teacher.html.twig', [
            'staffOptions' => $this->staffOptions(),
            'subjectGroups' => $this->subjectGroups(),
            'classroomGroups' => $classroomGroups,
            'terms' => $this->em->getRepository(Term::class)->findBy([], ['id' => 'DESC']),
            'groups' => $groups,
            'assignmentCount' => count($rows),
            'q' => $q,
            'tab' => $request->query->get('tab') === 'assigned' ? 'assigned' : 'assign',
        ]);
    }

    /**
     * Edit one teacher's whole assignment for a term in one place: change the
     * teacher or term, and add or drop subjects and classes. Saving reconciles
     * every subject × class pair. Cancel closes the Alpine panel with no request.
     */
    #[Route('/subject-teacher/edit', name: 'app_tenant_subject_teacher_edit', methods: ['POST'])]
    public function editSubjectTeacher(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('subject_teacher_edit', (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'That form expired. Please try again.');

            return $this->redirectToRoute('app_tenant_subject_teacher', ['tab' => 'assigned']);
        }

        $oldStaff = $this->findStaff((int) $request->request->get('old_staff'));
        $oldTerm = $this->em->getRepository(Term::class)->find((int) $request->request->get('old_term'));

        $newStaff = $this->resolveStaff((int) $request->request->get('staff'));
        $newTerm = $this->em->getRepository(Term::class)->find((int) $request->request->get('term'));

        $subjectIds = array_values(array_unique(array_map(
            'intval',
            array_filter((array) ($request->request->all()['subjects'] ?? []), 'is_scalar')
        )));
        $classroomIds = array_values(array_unique(array_map(
            'intval',
            array_filter((array) ($request->request->all()['classrooms'] ?? []), 'is_scalar')
        )));

        $subjects = $subjectIds === []
            ? []
            : $this->em->getRepository(Subject::class)->findBy(['id' => $subjectIds]);
        $classrooms = $classroomIds === []
            ? []
            : $this->em->getRepository(Classroom::class)->findBy(['id' => $classroomIds]);

        if (!$oldStaff || !$oldTerm || !$newStaff || !$newTerm || $subjects === [] || $classrooms === []) {
            $this->addFlash('error', 'Choose a teacher, a term, at least one subject and at least one class.');

            return $this->redirectToRoute('app_tenant_subject_teacher', ['tab' => 'assigned']);
        }

        // Desired pairs: every selected subject in every selected class.
        $desired = [];
        foreach ($subjects as $subject) {
            foreach ($classrooms as $classroom) {
                $desired[sprintf('%d|%d', (int) $subject->getId(), (int) $classroom->getId())] = [$subject, $classroom];
            }
        }

        $repo = $this->em->getRepository(SubjectTeacher::class);
        $oldRows = $repo->findBy(['staff' => $oldStaff, 'term' => $oldTerm]);

        $sameGroup = $oldStaff->getId() === $newStaff->getId()
            && $oldTerm->getId() === $newTerm->getId();

        $created = 0;
        $removed = 0;

        if ($sameGroup) {
            // Same teacher and term: keep row ids and only add or drop pairs.
            $current = [];
            foreach ($oldRows as $row) {
                $current[sprintf('%d|%d', (int) $row->getSubject()?->getId(), (int) $row->getClassroom()?->getId())] = $row;
            }

            foreach ($desired as $key => [$subject, $classroom]) {
                if (isset($current[$key])) {
                    continue;
                }

                $assignment = new SubjectTeacher();
                $assignment->setStaff($newStaff)
                    ->setSubject($subject)
                    ->setClassroom($classroom)
                    ->setTerm($newTerm);
                $this->em->persist($assignment);
                ++$created;
            }

            foreach ($current as $key => $row) {
                if (!isset($desired[$key])) {
                    $this->em->remove($row);
                    ++$removed;
                }
            }

            $this->em->flush();
        } else {
            // Changing teacher or term: clear the old load, then create the new
            // pairs, skipping any pair that already exists elsewhere.
            foreach ($oldRows as $row) {
                $this->em->remove($row);
                ++$removed;
            }
            if ($oldRows !== []) {
                $this->em->flush();
            }

            $existing = [];
            foreach ($repo->findBy(['staff' => $newStaff, 'term' => $newTerm]) as $row) {
                $existing[sprintf('%d|%d', (int) $row->getSubject()?->getId(), (int) $row->getClassroom()?->getId())] = true;
            }

            foreach ($desired as $key => [$subject, $classroom]) {
                if (isset($existing[$key])) {
                    continue;
                }

                $assignment = new SubjectTeacher();
                $assignment->setStaff($newStaff)
                    ->setSubject($subject)
                    ->setClassroom($classroom)
                    ->setTerm($newTerm);
                $this->em->persist($assignment);
                $existing[$key] = true;
                ++$created;
            }

            $this->em->flush();
        }

        $teacherName = $newStaff->getUser()?->getFullName() ?: $newStaff->getUser()?->getEmail() ?: 'The teacher';
        $this->addFlash('success', sprintf(
            '%s — %s updated: %d subject%s × %d class%s = %d assignment%s (%d added, %d removed).',
            $teacherName,
            (string) $newTerm->getName(),
            count($subjects), count($subjects) === 1 ? '' : 's',
            count($classrooms), count($classrooms) === 1 ? '' : 'es',
            count($desired), count($desired) === 1 ? '' : 's',
            $created,
            $removed
        ));

        return $this->redirectToRoute('app_tenant_subject_teacher', ['tab' => 'assigned']);
    }

    #[Route('/subject-teacher/{id}/remove', name: 'app_tenant_subject_teacher_remove', methods: ['POST'])]
    public function removeSubjectTeacher(SubjectTeacher $assignment, Request $request): Response
    {
        if ($this->isCsrfTokenValid('st' . $assignment->getId(), $request->request->get('_token'))) {
            $this->em->remove($assignment);
            $this->em->flush();
            $this->addFlash('success', 'Assignment removed.');
        }

        return $this->redirectToRoute('app_tenant_subject_teacher', ['tab' => 'assigned']);
    }

    private function subjectGroups(): array
    {
        $groups = [];
        foreach ($this->em->getRepository(Subject::class)->findBy([], ['name' => 'ASC']) as $subject) {
            $label = $subject->getDepartment() ? $subject->getDepartment()->getName() : 'No Department';
            $groups[$label][] = $subject;
        }
        ksort($groups);

        return $groups;
    }
}
