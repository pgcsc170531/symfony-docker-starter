<?php

namespace App\Controller\Tenant;

use App\Entity\Tenant\ClassSubject;
use App\Entity\Tenant\Classroom;
use App\Entity\Tenant\DepartmentHead;
use App\Entity\Tenant\FormTeacher;
use App\Entity\Tenant\GradingScale;
use App\Entity\Tenant\Guardian;
use App\Entity\Tenant\ReportShareToken;
use App\Entity\Tenant\ReportArchive;
use App\Entity\Tenant\ResultApproval;
use App\Entity\Tenant\ResultComponentScore;
use App\Entity\Tenant\ResultPrint;
use App\Entity\Tenant\School;
use App\Entity\Tenant\Session;
use App\Entity\Tenant\Staff;
use App\Entity\Tenant\Student;
use App\Entity\Tenant\Subject;
use App\Entity\Tenant\SubjectTeacher;
use App\Entity\Tenant\Term;
use App\Entity\Tenant\User;
use App\Entity\Tenant\YearGroupMaster;
use Doctrine\ORM\EntityManagerInterface;
use App\Service\Results\AssessmentSchemeResolver;
use App\Service\Results\ReportAccessGate;
use App\Service\Results\ReportArchiveService;
use App\Service\Results\ReportPdfRendererInterface;
use App\Service\Results\ReportShareService;
use App\Service\Results\ResultCompletion;
use App\Service\Results\ResultMailer;
use App\Service\Results\ResultSheetBuilder;
use App\Service\Results\TranscriptPdfRenderer;
use App\Service\Pdf\A4PdfRenderer;
use App\Service\Subjects\PupilSubjects;use App\Service\SchoolLife\TermRelease;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/reports')]
#[IsGranted('ROLE_USER')]
class ResultReportController extends AbstractController
{
    private ?array $cachedGradingScales = null;

    public function __construct(
        private EntityManagerInterface $em,
        private ResultSheetBuilder $sheetBuilder,
        private ReportPdfRendererInterface $pdfRenderer,
        private ReportShareService $shareService,
        private ReportAccessGate $gate,
        private ResultMailer $mailer,
        private TranscriptPdfRenderer $transcriptRenderer,
        private ReportArchiveService $archives,
        private TermRelease $release,
        private AssessmentSchemeResolver $schemes,
        private PupilSubjects $pupils,
        private ResultCompletion $completion,
        private A4PdfRenderer $pdf,
    ) {
    }

    #[Route('', name: 'app_tenant_reports_hub')]
    #[IsGranted('ROLE_TEACHER')]
    public function hub(): Response
    {
        $staff = $this->currentStaff();

        return $this->render('tenant/reports/hub.html.twig', [
            'isAdmin' => $this->isGranted('ROLE_ADMIN'),
            'hasFormTeacher' => $staff && $this->em->getRepository(FormTeacher::class)->findOneBy(['staff' => $staff]),
            'hasHod' => $staff && $this->em->getRepository(DepartmentHead::class)->findOneBy(['staff' => $staff]),
            'hasYgm' => $staff && $this->em->getRepository(YearGroupMaster::class)->findOneBy(['staff' => $staff]),
        ]);
    }

    // ------------------------------------------------------------
    // 20. Teacher report
    // ------------------------------------------------------------

    #[Route('/teacher', name: 'app_tenant_report_teacher_index')]
    #[IsGranted('ROLE_TEACHER')]
    public function teacherIndex(): Response
    {
        $staff = $this->getStaff();
        $assignments = $this->em->getRepository(SubjectTeacher::class)->findBy(['staff' => $staff], ['term' => 'ASC']);

        return $this->render('tenant/reports/teacher_index.html.twig', ['assignments' => $assignments]);
    }

    #[Route('/teacher/{id}', name: 'app_tenant_report_teacher_show')]
    #[IsGranted('ROLE_TEACHER')]
    public function teacherShow(SubjectTeacher $assignment): Response
    {
        $this->assertOwnAssignment($assignment);

        $classSubject = $this->resolveClassSubject($assignment);
        if (!$classSubject) {
            throw $this->createNotFoundException('This subject has not been registered for the class.');
        }

        $matrix = $this->scoresByStudent($classSubject, $assignment->getTerm());
        $components = $this->componentsFor($classSubject, $assignment->getTerm());

        // Sort students by total descending.
        uasort($matrix, fn ($a, $b) => $b['total'] <=> $a['total']);

        return $this->render('tenant/reports/teacher_show.html.twig', [
            'assignment' => $assignment,
            'classSubject' => $classSubject,
            'matrix' => $matrix,
            'components' => $components,
        ]);
    }

    // ------------------------------------------------------------
    // 21. Form Teacher broadsheet
    // ------------------------------------------------------------

    #[Route('/form-teacher', name: 'app_tenant_report_form_teacher_index')]
    #[IsGranted('ROLE_TEACHER')]
    public function formTeacherIndex(): Response
    {
        // Superseded by the class broadsheet screens: one sheet, one template,
        // one place to fix. Kept as a redirect so old bookmarks and the printed
        // staff manual still land somewhere useful.
        return $this->redirectToRoute('app_tenant_report_broadsheet_index');
    }

    #[Route('/form-teacher/{id}', name: 'app_tenant_report_form_teacher_show')]
    #[IsGranted('ROLE_TEACHER')]
    public function formTeacherShow(FormTeacher $assignment): Response
    {
        $staff = $this->getStaff();
        if ($assignment->getStaff()?->getId() !== $staff->getId() && !$this->isGranted('ROLE_ADMIN')) {
            throw $this->createAccessDeniedException();
        }

        return $this->redirectToRoute('app_tenant_report_broadsheet_show', [
            'classroom' => $assignment->getClassroom()?->getId(),
            'term' => $assignment->getTerm()?->getId(),
        ]);
    }

    // ------------------------------------------------------------
    // 21b. Class broadsheet for the head teacher
    // ------------------------------------------------------------

    /**
     * Which class broadsheets this user can open.
     *
     * The head teacher sees every class for the session's active term. A form
     * teacher sees exactly the classes she holds, for exactly the terms she
     * holds them for — the assignment is the permission, so there is nothing
     * extra to check when the sheet opens.
     */
    #[Route('/broadsheets', name: 'app_tenant_report_broadsheet_index')]
    #[IsGranted('ROLE_TEACHER')]
    public function broadsheetIndex(Request $request): Response
    {
        $isAdmin = $this->isGranted('ROLE_ADMIN');
        $assignments = $isAdmin
            ? []
            : $this->em->getRepository(FormTeacher::class)->findBy(['staff' => $this->getStaff()]);

        $byId = [];
        if ($isAdmin) {
            foreach ($this->em->getRepository(Session::class)->findBy([], ['id' => 'DESC']) as $session) {
                $byId[$session->getId()] = $session;
            }
        } else {
            foreach ($assignments as $assignment) {
                $session = $assignment->getTerm()?->getSession();
                if ($session) {
                    $byId[$session->getId()] = $session;
                }
            }
        }
        $sessions = array_values($byId);
        usort($sessions, static fn (Session $a, Session $b): int => (int) $b->getId() <=> (int) $a->getId());

        $sessionId = (int) $request->query->get('session', 0);
        $session = $sessionId > 0 ? ($byId[$sessionId] ?? null) : ($sessions[0] ?? null);

        $terms = $isAdmin && $session
            ? $this->em->getRepository(Term::class)->findBy(['session' => $session], ['id' => 'ASC'])
            : [];

        $entries = [];
        $term = null;
        if ($session) {
            if ($isAdmin) {
                $term = $this->pickTerm($terms, (int) $request->query->get('term', 0)) ?? $this->activeTerm($session);
                foreach ($term ? $this->em->getRepository(Classroom::class)->findBy([], ['name' => 'ASC']) : [] as $classroom) {
                    $entries[] = ['classroom' => $classroom, 'term' => $term];
                }
            } else {
                foreach ($assignments as $assignment) {
                    $assignmentTerm = $assignment->getTerm();
                    $classroom = $assignment->getClassroom();
                    if (!$assignmentTerm || !$classroom || $assignmentTerm->getSession()?->getId() !== $session->getId()) {
                        continue;
                    }
                    $entries[(int) $classroom->getId()] = ['classroom' => $classroom, 'term' => $assignmentTerm];
                }
                $entries = array_values($entries);
                usort($entries, static fn (array $a, array $b): int => strcasecmp($a['classroom']->getName() ?? '', $b['classroom']->getName() ?? ''));
                $term = $entries[0]['term'] ?? null;
            }
        }

        return $this->render('tenant/reports/broadsheet_index.html.twig', [
            'sessions' => $sessions,
            'session' => $session,
            'terms' => $terms,
            'term' => $term,
            'entries' => $entries,
            'isAdmin' => $isAdmin,
        ]);
    }

    #[Route('/broadsheets/{classroom}', name: 'app_tenant_report_broadsheet_show')]
    #[IsGranted('ROLE_TEACHER')]
    public function broadsheetShow(Classroom $classroom, Request $request): Response
    {
        $term = $this->termFromRequest($request);
        $this->assertBroadsheetAccess($classroom, $term);

        return $this->renderBroadsheet($classroom, $term, $this->isGranted('ROLE_ADMIN'));
    }

    /**
     * The broadsheet on paper: A4 landscape, every subject's CA total, exam,
     * total and grade, with the class rank. The only landscape document in the
     * product — a 40 × 10 subject grid cannot be read on portrait A4.
     */
    #[Route('/broadsheets/{classroom}/pdf', name: 'app_tenant_report_broadsheet_pdf', methods: ['GET'])]
    #[IsGranted('ROLE_TEACHER')]
    public function broadsheetPdf(Classroom $classroom, Request $request): Response
    {
        set_time_limit(60);
        ini_set('memory_limit', '512M');

        $term = $this->termFromRequest($request);
        $this->assertBroadsheetAccess($classroom, $term);

        $data = $this->buildBroadsheet($classroom, $term);
        $school = $this->em->getRepository(School::class)->findOneBy([]);

        $pdf = $this->pdf->renderLandscape('tenant/reports/pdf/broadsheet.pdf.twig', [
            'classroom' => $classroom,
            'term' => $term,
            'classSubjects' => $data['classSubjects'],
            'columns' => $data['columns'],
            'showPractical' => $data['showPractical'],
            'rows' => $data['rows'],
            'maxima' => $data['maxima'],
            'classAverage' => $data['classAverage'],
            'completion' => $data['completion'],
            'school' => $school,
            'logo' => $this->pdf->uploadedImageDataUri($school?->getLogoFilename()),
            'generated_at' => new \DateTimeImmutable(),
        ]);

        return new Response($pdf, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Length' => (string) strlen($pdf),
            'Content-Disposition' => sprintf(
                'attachment; filename="broadsheet-%s-%s.pdf"',
                $this->slugify((string) $classroom->getName()),
                $this->slugify((string) $term->getName())
            ),
            'Cache-Control' => 'private, no-cache, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function assertBroadsheetAccess(Classroom $classroom, Term $term): void
    {
        if ($this->isGranted('ROLE_ADMIN')) {
            return;
        }

        $staff = $this->getStaff();
        $assignment = $this->em->getRepository(FormTeacher::class)->findOneBy([
            'staff' => $staff,
            'classroom' => $classroom,
            'term' => $term,
        ]);

        if (!$assignment) {
            throw $this->createAccessDeniedException('Only the form teacher or the head teacher can download this broadsheet.');
        }
    }

    private function renderBroadsheet(Classroom $classroom, Term $term, bool $adminView): Response
    {
        $data = $this->buildBroadsheet($classroom, $term);

        return $this->render('tenant/reports/form_teacher_show.html.twig', [
            'classroom' => $classroom,
            'term' => $term,
            'classSubjects' => $data['classSubjects'],
            'columns' => $data['columns'],
            'showPractical' => $data['showPractical'],
            'rows' => $data['rows'],
            'maxima' => $data['maxima'],
            'classAverage' => $data['classAverage'],
            'completion' => $data['completion'],
            'adminView' => $adminView,
        ]);
    }

    /**
     * Every pupil against every subject, with a percentage average and a rank.
     *
     * The same roster and the same subject totals as the report card: the
     * enrolment for the term first (studentsForClassroom), the school's scheme
     * for each subject's maximum, and PupilSubjects to drop exempt/opted-out
     * learners. A broadsheet that disagrees with the card is worse than none.
     *
     * @return array{
     *     classSubjects: list<ClassSubject>,
     *     columns: array<int, list<array{component: string, label: string, max: int}>>,
     *     rows: list<array<string, mixed>>,
     *     maxima: array<int, float>,
     *     classAverage: int|null
     * }
     */
    private function buildBroadsheet(Classroom $classroom, Term $term): array
    {
        $roster = $this->studentsForClassroom($classroom, $term);

        $classSubjects = array_values(array_filter(
            $this->em->getRepository(ClassSubject::class)->findBy([
                'classroom' => $classroom,
                'session' => $term->getSession(),
            ]),
            fn (ClassSubject $cs): bool => $this->pupils->takerIds($cs, $roster) !== []
        ));

        usort($classSubjects, static fn (ClassSubject $a, ClassSubject $b): int => strcasecmp(
            $a->getSubject()?->getName() ?? '',
            $b->getSubject()?->getName() ?? ''
        ));

        $maxima = [];
        $columns = [];
        $scores = [];
        $takers = [];
        foreach ($classSubjects as $cs) {
            $csId = (int) $cs->getId();
            $scheme = $this->schemes->resolve($classroom, $cs, $term);
            $maxima[$csId] = $this->schemes->maximum($scheme);
            $columns[$csId] = $this->schemes->columns($scheme);
            $scores[$csId] = $this->scoresByStudent($cs, $term);
            $takers[$csId] = $this->pupils->takerIds($cs, $roster);
        }

        $rows = [];
        $averages = [];
        $showPractical = false;
        foreach ($classSubjects as $cs) {
            foreach ($columns[(int) $cs->getId()] as $column) {
                if ($column['component'] === 'practical') {
                    $showPractical = true;
                }
            }
        }

        // ── How much of the sheet has actually been entered ─────────────────
        // A broadsheet that silently averages a half-marked class is worse than
        // no broadsheet: the average looks authoritative and is built on a
        // missing exam. Count expected marks (takers × the columns this school's
        // scheme prints) against the marks that exist, per subject, so the head
        // teacher can see exactly which subject is short and of what.
        $completion = ['expected' => 0, 'entered' => 0, 'subjects' => []];

        foreach ($classSubjects as $cs) {
            $csId = (int) $cs->getId();
            $takerIds = $takers[$csId];
            $expectedForSubject = count($takerIds) * count($columns[$csId]);
            $entered = 0;
            $missing = [];

            foreach (array_keys($takerIds) as $sid) {
                $entry = $scores[$csId][(int) $sid] ?? null;

                foreach ($columns[$csId] as $column) {
                    $value = $entry['components'][$column['component']] ?? null;

                    if ($value === null || $value === '') {
                        $missing[$column['label']] = ($missing[$column['label']] ?? 0) + 1;
                        continue;
                    }

                    $entered++;
                }
            }

            $completion['expected'] += $expectedForSubject;
            $completion['entered'] += $entered;
            $completion['subjects'][] = [
                'name' => $cs->getSubject()?->getName() ?? 'Subject',
                'expected' => $expectedForSubject,
                'entered' => $entered,
                // Floored, never rounded up: 1595 of 1600 is 99%, and a page that
                // says (100%) beside "entries not complete" reads as a bug.
                'percent' => $missing === []
                    ? 100
                    : ($expectedForSubject > 0 ? (int) floor($entered / $expectedForSubject * 100) : 100),
                'missing' => $missing,
                'complete' => $missing === [],
            ];
        }

        $completion['percent'] = $completion['expected'] > 0
            ? (int) floor($completion['entered'] / $completion['expected'] * 100)
            : 100;

        // Worst first: the subject a teacher forgot is the one to act on.
        $completion['incomplete'] = array_values(array_filter($completion['subjects'], static fn (array $s): bool => !$s['complete']));
        usort($completion['incomplete'], static fn (array $a, array $b): int => $a['percent'] <=> $b['percent']);
        $completion['complete'] = $completion['incomplete'] === [];

        foreach ($roster as $student) {
            $sid = (int) $student->getId();
            $subjects = [];
            $obtained = 0.0;
            $obtainable = 0.0;
            $marked = 0;

            foreach ($classSubjects as $cs) {
                $csId = (int) $cs->getId();

                // A pupil who does not take this subject is not averaged on it,
                // whatever stale mark row might still be in the table.
                if (!isset($takers[$csId][$sid])) {
                    $subjects[$csId] = null;
                    continue;
                }

                $entry = $scores[$csId][$sid] ?? null;

                if ($entry === null) {
                    $subjects[$csId] = null;
                    continue;
                }

                // The broadsheet reports the CA subtotal, the exam and the
                // final total — not each test separately. The card still holds
                // the individual CA marks.
                $caTotal = 0.0;
                $hasCa = false;
                foreach ($entry['components'] as $key => $value) {
                    if (str_starts_with((string) $key, 'ca')) {
                        $caTotal += (float) $value;
                        $hasCa = true;
                    }
                }

                $subjects[$csId] = [
                    'ca_total' => $hasCa ? (int) round($caTotal) : null,
                    'exam' => isset($entry['components']['theory']) ? (int) round((float) $entry['components']['theory']) : null,
                    'practical' => isset($entry['components']['practical']) ? (int) round((float) $entry['components']['practical']) : null,
                    'total' => (int) round($entry['total']),
                    'grade' => $entry['grade'],
                ];

                $obtained += $entry['total'];
                $obtainable += $maxima[$csId];
                $marked++;
            }

            $average = $obtainable > 0 ? (int) round($obtained / $obtainable * 100) : null;
            if ($average !== null) {
                $averages[] = $average;
            }

            $rows[] = [
                'student' => $student,
                'subjects' => $subjects,
                'obtained' => (int) round($obtained),
                'obtainable' => (int) round($obtainable),
                'marked' => $marked,
                'average' => $average,
                'position' => null,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => ($b['average'] ?? -1) <=> ($a['average'] ?? -1)
            ?: ($b['obtained'] ?? 0) <=> ($a['obtained'] ?? 0)
            ?: strcasecmp($a['student']->getFullName(), $b['student']->getFullName()));

        // Competition ranking: 1, 2, 2, 4 — a tie shares the place.
        $position = 0;
        $last = null;
        foreach ($rows as $i => &$row) {
            if ($row['average'] === null) {
                continue;
            }
            if ($row['average'] !== $last) {
                $position = $i + 1;
                $last = $row['average'];
            }
            $row['position'] = $position;
        }
        unset($row);

        return [
            'classSubjects' => $classSubjects,
            'columns' => $columns,
            'showPractical' => $showPractical,
            'rows' => $rows,
            'maxima' => $maxima,
            'completion' => $completion,
            'classAverage' => $averages === [] ? null : (int) round(array_sum($averages) / count($averages)),
        ];
    }

    // ------------------------------------------------------------
    // 22. HOD subject master
    // ------------------------------------------------------------

    #[Route('/hod', name: 'app_tenant_report_hod_index')]
    #[IsGranted('ROLE_TEACHER')]
    public function hodIndex(): Response
    {
        $staff = $this->getStaff();
        $hodAssignments = $this->em->getRepository(DepartmentHead::class)->findBy(['staff' => $staff]);

        $departments = [];
        foreach ($hodAssignments as $hod) {
            $subjects = $this->em->getRepository(Subject::class)->findBy(['department' => $hod->getDepartment()], ['name' => 'ASC']);
            $departments[] = [
                'assignment' => $hod,
                'subjects' => $subjects,
            ];
        }

        return $this->render('tenant/reports/hod_index.html.twig', ['departments' => $departments]);
    }

    #[Route('/hod/{id}', name: 'app_tenant_report_hod_show')]
    #[IsGranted('ROLE_TEACHER')]
    public function hodShow(Subject $subject, Request $request): Response
    {
        $staff = $this->getStaff();
        $department = $subject->getDepartment();
        if (!$department) {
            throw $this->createAccessDeniedException();
        }

        $hod = $this->em->getRepository(DepartmentHead::class)->findOneBy([
            'staff' => $staff,
            'department' => $department,
        ]);
        if (!$hod && !$this->isGranted('ROLE_ADMIN')) {
            throw $this->createAccessDeniedException();
        }

        $sessionId = $request->query->get('session');
        $session = $sessionId ? $this->em->getRepository(Session::class)->find($sessionId) : $hod?->getSession();
        $term = $session ? $this->activeTerm($session) : null;

        $classSubjects = $this->em->getRepository(ClassSubject::class)->findBy([
            'subject' => $subject,
            'session' => $session,
        ], ['classroom' => 'ASC']);

        $groups = [];
        foreach ($classSubjects as $cs) {
            $matrix = $this->scoresByStudent($cs, $term);
            uasort($matrix, fn ($a, $b) => $b['total'] <=> $a['total']);
            $groups[] = [
                'classSubject' => $cs,
                'term' => $term,
                'matrix' => $matrix,
                'average' => $matrix ? (int) round(array_sum(array_column($matrix, 'total')) / count($matrix)) : null,
            ];
        }

        return $this->render('tenant/reports/hod_show.html.twig', [
            'subject' => $subject,
            'session' => $session,
            'groups' => $groups,
        ]);
    }

    // ------------------------------------------------------------
    // 23. Year Group Master status board
    // ------------------------------------------------------------

    #[Route('/year-group', name: 'app_tenant_report_year_group_index')]
    #[IsGranted('ROLE_TEACHER')]
    public function yearGroupIndex(): Response
    {
        $staff = $this->getStaff();
        $assignments = $this->em->getRepository(YearGroupMaster::class)->findBy(['staff' => $staff]);

        $groups = [];
        foreach ($assignments as $ygm) {
            $term = $this->activeTerm($ygm->getSession());
            $classrooms = $this->em->getRepository(Classroom::class)->findBy(['yearGroup' => $ygm->getYearGroup()]);
            $classSubjects = $classrooms
                ? $this->em->getRepository(ClassSubject::class)->findBy(['classroom' => $classrooms, 'session' => $ygm->getSession()])
                : [];

            $items = [];
            foreach ($classSubjects as $cs) {
                $approval = $this->approvalFor($cs, $term);
                $matrix = $this->scoresByStudent($cs, $term);
                $items[] = [
                    'classSubject' => $cs,
                    'approval' => $approval,
                    'average' => $matrix ? (int) round(array_sum(array_column($matrix, 'total')) / count($matrix)) : null,
                ];
            }

            $groups[] = [
                'assignment' => $ygm,
                'term' => $term,
                'items' => $items,
            ];
        }

        return $this->render('tenant/reports/year_group.html.twig', ['groups' => $groups]);
    }

    // ------------------------------------------------------------
    // 24. Admin dashboard
    // ------------------------------------------------------------

    #[Route('/admin', name: 'app_tenant_report_admin_index')]
    #[IsGranted('ROLE_ADMIN')]
    public function adminIndex(Request $request): Response
    {
        $sessions = $this->em->getRepository(Session::class)->findBy([], ['id' => 'DESC']);
        $sessionId = $request->query->get('session');
        $session = $sessionId ? $this->em->getRepository(Session::class)->find($sessionId) : ($sessions[0] ?? null);
        $terms = $session
            ? $this->em->getRepository(Term::class)->findBy(['session' => $session], ['id' => 'ASC'])
            : [];
        $term = $session
            ? ($this->pickTerm($terms, (int) $request->query->get('term', 0)) ?? $this->activeTerm($session))
            : null;

        $rows = [];
        if ($term) {
            $classSubjects = $this->em->getRepository(ClassSubject::class)->findBy(['session' => $session], ['classroom' => 'ASC']);
            foreach ($classSubjects as $cs) {
                $matrix = $this->scoresByStudent($cs, $term);
                $distribution = array_fill_keys(['A1', 'B2', 'B3', 'C4', 'C5', 'C6', 'D7', 'E8', 'F9'], 0);
                foreach ($matrix as $entry) {
                    $distribution[$entry['grade']] = ($distribution[$entry['grade']] ?? 0) + 1;
                }
                $rows[] = [
                    'classSubject' => $cs,
                    'count' => count($matrix),
                    'average' => $matrix ? (int) round(array_sum(array_column($matrix, 'total')) / count($matrix)) : null,
                    'distribution' => $distribution,
                ];
            }
        }

        return $this->render('tenant/reports/admin.html.twig', [
            'sessions' => $sessions,
            'session' => $session,
            'terms' => $terms,
            'term' => $term,
            'rows' => $rows,
        ]);
    }

    // ------------------------------------------------------------
    // 25. Student / Parent result sheet
    // ------------------------------------------------------------

    #[Route('/student', name: 'app_tenant_report_student')]
    public function studentSheet(Request $request): Response
    {
        $students = $this->studentsForCurrentUser();
        if (!$students) {
            return $this->noLinkedStudents();
        }

        // One term at a time: the card is a document for a term, not a transcript.
        // Defaults to the active term; ?term=<id> lets a parent look back.
        // An empty ?term= must mean "default", not a 400.
        $termId = (int) $request->query->get('term', 0);
        $term = $termId > 0
            ? $this->em->getRepository(Term::class)->find($termId)
            : $this->em->getRepository(Term::class)->findOneBy(['isActive' => true]);

        if (!$term) {
            throw $this->createNotFoundException('No academic term is available yet.');
        }

        $sheets = [];
        $shares = [];
        $shareUrls = [];
        $shareNotices = [];
        $emailNotices = [];
        foreach ($students as $student) {
            $studentId = (int) $student->getId();
            $withheld = !$this->isGranted('ROLE_ADMIN') && $this->gate->isWithheld($student);

            // Unapproved marks are not a report card. Staff may preview a sheet
            // that is still in the approval chain; a parent may not see one.
            // The class is resolved the way the sheet itself resolves it — an
            // enrolment for the term first, then the pupil record.
            $classroom = $this->sheetBuilder->classroomFor($student, $term);
            $released = $classroom !== null && $this->release->isReleased($classroom, $term);
            $maySee = $released || $this->isGranted('ROLE_TEACHER');

            if ($withheld) {
                $sheets[] = ['withheld' => true, 'student' => $student, 'outstanding' => $this->gate->outstanding($student)];
            } elseif (!$maySee) {
                $sheets[] = ['not_released' => true, 'student' => $student];
            } else {
                $sheets[] = $this->sheetBuilder->build($student, $term);
            }
            $shares[$studentId] = $withheld ? [] : $this->shareService->activeFor($student, $term);

            // Session, not flash: base.html.twig renders every flash bag before
            // the page body, which would swallow a card-specific panel.
            $url = $request->getSession()->remove('report_share_url_' . $studentId);
            if ($url) {
                $shareUrls[$studentId] = $url;
            }
            $notice = $request->getSession()->remove('report_share_notice_' . $studentId);
            if ($notice) {
                $shareNotices[$studentId] = $notice;
            }
            $emailNotice = $request->getSession()->remove('report_email_notice_' . $studentId);
            if ($emailNotice) {
                $emailNotices[$studentId] = $emailNotice;
            }
        }

        return $this->render('tenant/reports/card.html.twig', [
            'sheets' => $sheets,
            'shares' => $shares,
            'share_urls' => $shareUrls,
            'share_notices' => $shareNotices,
            'email_notices' => $emailNotices,
            'term' => $term,
        ]);
    }

    /**
     * The PDF is the artefact that gets printed, forwarded and shown to relatives.
     * It is rendered from the same ResultSheetBuilder structure as the screen, so a
     * parent can never download different figures from the ones they just read.
     */
    private function classroomOf(Student $student, ?Term $term = null): ?Classroom
    {
        $term ??= $this->em->getRepository(Term::class)->findOneBy(['isActive' => true]);

        return $term ? $this->sheetBuilder->classroomFor($student, $term) : $student->getCurrentClass();
    }

    #[Route('/student/pdf', name: 'app_tenant_report_student_pdf', methods: ['GET'])]
    public function studentPdf(Request $request): Response
    {
        [$student, $term] = $this->studentAndTerm($request);

        if (!$this->isGranted('ROLE_ADMIN') && $this->gate->isWithheld($student)) {
            $response = $this->render('tenant/reports/withheld.html.twig', [
                'student' => $student,
                'term' => $term,
                'school' => $this->gate->school(),
                'outstanding' => $this->gate->outstanding($student),
            ]);
            $response->setStatusCode(Response::HTTP_PAYMENT_REQUIRED);
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

            return $response;
        }

        $classroom = $this->classroomOf($student);
        if (!$this->isGranted('ROLE_TEACHER') && (!$classroom || !$this->release->isReleased($classroom, $term))) {
            $response = $this->render('tenant/reports/not_released.html.twig', [
                'student' => $student,
                'term' => $term,
                'school' => $this->gate->school(),
            ]);
            $response->setStatusCode(Response::HTTP_CONFLICT);
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

            return $response;
        }

        $sheet = $this->sheetBuilder->build($student, $term);

        if ($sheet['empty'] ?? false) {
            throw $this->createNotFoundException('There is no report card for this pupil and term.');
        }

        // Screen proof of the print document: same template, same context, so a
        // layout or watermark can be checked without opening a PDF viewer.
        if ($request->query->get('format') === 'html') {
            return $this->render(
                $this->pdfRenderer->templateFor($sheet),
                $this->pdfRenderer->context($sheet)
            );
        }

        $pdf = $this->pdfRenderer->render($sheet);
        $this->archives->record($student, $term, ReportArchive::KIND_CARD, $pdf, $this->getUser()?->getUserIdentifier());

        $name = preg_replace('/[^A-Za-z0-9]+/', '-', (string) $student->getFullName()) ?: 'pupil';
        $termName = preg_replace('/[^A-Za-z0-9]+/', '-', (string) $term->getName()) ?: 'term';
        $filename = sprintf('report-%s-%s.pdf', trim($name, '-'), trim($termName, '-'));

        $disposition = $request->query->getBoolean('inline') ? 'inline' : 'attachment';
        $response = new Response($pdf);
        $response->headers->set('Content-Type', 'application/pdf');
        $response->headers->set('Content-Disposition', $disposition . '; filename="' . $filename . '"');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * Creates a signed 30-day link the parent can send on WhatsApp.
     *
     * Refused unless the term is final-approved: the public link is the point at
     * which a figure leaves the school, so it must be a figure the school signed
     * off (RESULT-CARD-DESIGN.md §9 items 1 and 3).
     */
    #[Route('/student/share', name: 'app_tenant_report_student_share', methods: ['POST'])]
    public function shareStudentSheet(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('report_share', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('That form expired. Reload the page and try again.');
        }

        [$student, $term] = $this->studentAndTerm($request);

        if ($this->gate->isWithheld($student)) {
            $this->addFlash('error', 'A share link cannot be created while outstanding fees are on the account.');
            return $this->redirectToRoute('app_tenant_report_student', ['term' => $term->getId()]);
        }

        $sheet = $this->sheetBuilder->build($student, $term);

        if ($sheet['empty'] ?? false) {
            $this->addFlash('report_error_' . $student->getId(), 'There is no report card to share for this term.');
            return $this->redirectToRoute('app_tenant_report_student', ['term' => $term->getId()]);
        }

        if (!($sheet['released'] ?? false)) {
            $this->addFlash(
                'report_error_' . $student->getId(),
                'Sharing opens when the term is final-approved. The card is still in progress.'
            );
            return $this->redirectToRoute('app_tenant_report_student', ['term' => $term->getId()]);
        }

        /** @var User|null $user */
        $user = $this->getUser();
        $created = $this->shareService->create($student, $term, $user);

        $url = $this->generateUrl(
            'app_tenant_report_shared',
            ['token' => $created['token']],
            UrlGeneratorInterface::ABSOLUTE_URL
        );
        $request->getSession()->set('report_share_url_' . $student->getId(), $url);

        return $this->redirectToRoute('app_tenant_report_student', ['term' => $term->getId()]);
    }

    /**
     * Email the PDF to the parent who asked for it. The attachment is the same
     * document the Download button produces, including its verification code.
     */
    #[Route('/student/email', name: 'app_tenant_report_student_email', methods: ['POST'])]
    public function emailStudentSheet(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('report_email', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('That form expired. Reload the page and try again.');
        }

        [$student, $term] = $this->studentAndTerm($request);

        if ($this->gate->isWithheld($student)) {
            $request->getSession()->set('report_email_notice_' . $student->getId(), 'The report cannot be emailed while outstanding fees remain.');
            return $this->redirectToRoute('app_tenant_report_student', ['term' => $term->getId()]);
        }

        $sheet = $this->sheetBuilder->build($student, $term);
        if ($sheet['empty'] ?? false) {
            $request->getSession()->set('report_email_notice_' . $student->getId(), 'There is no report card to email for this term.');
            return $this->redirectToRoute('app_tenant_report_student', ['term' => $term->getId()]);
        }

        $guardian = $student->getGuardian();
        $user = $this->getUser();
        $toEmail = $guardian?->getEmail() ?: ($user instanceof User ? $user->getEmail() : null);
        $toName = $guardian?->getFullName() ?: ($user instanceof User ? $user->getFullName() : null);

        $pdf = $this->pdfRenderer->render($sheet);
        $filename = sprintf(
            'report-%s-%s.pdf',
            trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', (string) $student->getFullName()), '-') ?: 'pupil',
            trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', (string) $term->getName()), '-') ?: 'term'
        );

        $school = $sheet['school'] ?? $this->gate->school();
        if (!$school) {
            $request->getSession()->set('report_email_notice_' . $student->getId(), 'The school profile is incomplete; the report could not be emailed.');
            return $this->redirectToRoute('app_tenant_report_student', ['term' => $term->getId()]);
        }

        $this->archives->record($student, $term, ReportArchive::KIND_CARD, $pdf, $this->getUser()?->getUserIdentifier());
        $sent = $this->mailer->send($school, $student, $term, $pdf, $filename, $toEmail, $toName);

        $request->getSession()->set(
            'report_email_notice_' . $student->getId(),
            $sent
                ? 'Report emailed to ' . $toEmail . '.'
                : 'We could not send that email. Check the address on the parent record or try again later.'
        );

        return $this->redirectToRoute('app_tenant_report_student', ['term' => $term->getId()]);
    }

    /**
     * The session transcript: all terms, all subjects, one printable record.
     */
    #[Route('/student/transcript', name: 'app_tenant_report_student_transcript', methods: ['GET'])]
    public function studentTranscript(Request $request): Response
    {
        [$student, $term] = $this->studentAndTerm($request);

        if (!$this->isGranted('ROLE_ADMIN') && $this->gate->isWithheld($student)) {
            return $this->withheldResponse($student, $term);
        }

        $sheet = $this->sheetBuilder->build($student, $term);
        if ($sheet['empty'] ?? false) {
            throw $this->createNotFoundException('There is no transcript for this pupil and term.');
        }

        return $this->render('tenant/reports/transcript.html.twig', [
            'sheet' => $sheet,
            'term' => $term,
        ]);
    }

    #[Route('/student/transcript/pdf', name: 'app_tenant_report_student_transcript_pdf', methods: ['GET'])]
    public function studentTranscriptPdf(Request $request): Response
    {
        [$student, $term] = $this->studentAndTerm($request);

        if (!$this->isGranted('ROLE_ADMIN') && $this->gate->isWithheld($student)) {
            return $this->withheldResponse($student, $term);
        }

        $sheet = $this->sheetBuilder->build($student, $term);
        if ($sheet['empty'] ?? false) {
            throw $this->createNotFoundException('There is no transcript for this pupil and term.');
        }

        $pdf = $this->transcriptRenderer->render($sheet);
        $this->archives->record($student, $term, ReportArchive::KIND_TRANSCRIPT, $pdf, $this->getUser()?->getUserIdentifier());
        $name = preg_replace('/[^A-Za-z0-9]+/', '-', (string) $student->getFullName()) ?: 'pupil';

        $response = new Response($pdf);
        $response->headers->set('Content-Type', 'application/pdf');
        $response->headers->set(
            'Content-Disposition',
            ($request->query->getBoolean('inline') ? 'inline' : 'attachment') . '; filename="transcript-' . trim($name, '-') . '.pdf"'
        );
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * PTA-day batch print: every report in the class, one per printed page.
     * This is the printer-friendly screen; it deliberately does not create a
     * single giant PDF, because a browser print dialog already paginates.
     */
    #[Route('/class/{classroom}/print', name: 'app_tenant_report_class_print', methods: ['GET'])]
    #[IsGranted('ROLE_TEACHER')]
    public function classPrint(Classroom $classroom, Request $request): Response
    {
        $termId = (int) $request->query->get('term', 0);
        $term = $termId > 0
            ? $this->em->getRepository(Term::class)->find($termId)
            : $this->em->getRepository(Term::class)->findOneBy(['isActive' => true]);

        if (!$term) {
            throw $this->createNotFoundException('No academic term is available.');
        }

        if (!$this->isGranted('ROLE_ADMIN')) {
            $staff = $this->currentStaff();
            $assignment = $staff ? $this->em->getRepository(FormTeacher::class)->findOneBy([
                'staff' => $staff,
                'term' => $term,
            ]) : null;

            if (!$assignment || (int) $assignment->getClassroom()?->getId() !== (int) $classroom->getId()) {
                throw $this->createAccessDeniedException('Only the form teacher or an administrator can print this class.');
            }
        }

        $sheets = [];
        foreach ($this->studentsForClassroom($classroom, $term) as $student) {
            $withheld = !$this->isGranted('ROLE_ADMIN') && $this->gate->isWithheld($student);
            $sheets[] = $withheld
                ? ['withheld' => true, 'student' => $student, 'outstanding' => $this->gate->outstanding($student)]
                : $this->sheetBuilder->build($student, $term);
        }

        return $this->render('tenant/reports/class_print.html.twig', [
            'classroom' => $classroom,
            'term' => $term,
            'sheets' => $sheets,
        ]);
    }

    // ------------------------------------------------------------
    // 26. Admin — offline result printing
    // ------------------------------------------------------------

    /**
     * The printer's desk.
     *
     * The admin sees every class in a session and how much of its result entry
     * is finished. A class at 100% can be printed; an unfinished one says how
     * many marks are still missing, so the admin knows who to chase.
     *
     * This is deliberately separate from the release chain. A printed card goes
     * home in a pupil's hand; the parent portal still unlocks only through the
     * year-group approval, so printing never publishes a result online.
     */
    #[Route('/printing', name: 'app_tenant_result_printing_index')]
    #[IsGranted('ROLE_ADMIN')]
    public function printingIndex(Request $request): Response
    {
        $sessions = $this->em->getRepository(Session::class)->findBy([], ['id' => 'DESC']);
        $sessionId = (int) $request->query->get('session', 0);
        $session = $sessionId > 0
            ? $this->em->getRepository(Session::class)->find($sessionId)
            : ($sessions[0] ?? null);

        // Every term of the chosen session is offered, not just the active one:
        // the office reprints cards for a term that has already closed, and it
        // has to be able to look back at what was issued then.
        $terms = $session
            ? $this->em->getRepository(Term::class)->findBy(['session' => $session], ['id' => 'ASC'])
            : [];
        $term = $this->pickTerm($terms, (int) $request->query->get('term', 0))
            ?? ($session ? $this->activeTerm($session) : null);

        $rows = [];
        $stats = $term ? $this->printStatsByClassroom($term) : [];

        if ($term) {
            foreach ($this->em->getRepository(Classroom::class)->findBy([], ['name' => 'ASC']) as $classroom) {
                $completion = $this->completion->forClassroom($classroom, $term);
                if ($completion['pupils'] === 0) {
                    continue;
                }

                $classStats = $stats[(int) $classroom->getId()] ?? ['runs' => 0, 'copies' => 0];

                $rows[] = [
                    'classroom' => $classroom,
                    'completion' => $completion,
                    'runs' => $classStats['runs'],
                    'copies' => $classStats['copies'],
                ];
            }
        }

        return $this->render('tenant/reports/printing/index.html.twig', [
            'sessions' => $sessions,
            'session' => $session,
            'terms' => $terms,
            'term' => $term,
            'rows' => $rows,
        ]);
    }

    /**
     * The printer's desk for one class: the tally and the PDF downloads.
     *
     * Only a fully entered class opens it; anything else is sent to a page that
     * says exactly what is missing.
     */
    #[Route('/printing/{classroom}', name: 'app_tenant_result_printing_class', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function printingClass(Classroom $classroom, Request $request): Response
    {
        $term = $this->termFromRequest($request);
        $completion = $this->completion->forClassroom($classroom, $term);

        if (!$completion['complete']) {
            return $this->renderIncomplete($classroom, $term, $completion);
        }

        return $this->render('tenant/reports/printing/class.html.twig', [
            'classroom' => $classroom,
            'term' => $term,
            'students' => $this->studentsForClassroom($classroom, $term),
            'runs' => $this->printRunCount($classroom, $term),
            'copies' => $this->printCopyCount($classroom, $term),
            'student_counts' => $this->studentPrintCounts($classroom, $term),
        ]);
    }

    /**
     * The offline copy. One PDF for the whole class, one report card per page,
     * built from the same print template as the single card — so the page a
     * parent receives and the page in the class set are the same document.
     *
     * Rendering happens before the run is recorded: a failed PDF must not count
     * as a copy that left the office.
     */
    #[Route('/printing/{classroom}/pdf', name: 'app_tenant_result_printing_pdf', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function printingPdf(Classroom $classroom, Request $request): Response
    {
        $term = $this->termFromRequest($request);
        $this->assertPrintToken($request);

        $completion = $this->completion->forClassroom($classroom, $term);
        if (!$completion['complete']) {
            $this->addFlash('error', 'Result entry is not complete for this class, so no PDF was generated.');

            return $this->redirectToRoute('app_tenant_result_printing_class', [
                'classroom' => $classroom->getId(),
                'term' => $term->getId(),
            ]);
        }

        set_time_limit(120);
        ini_set('memory_limit', '512M');

        $printable = $this->printableFor($classroom, $term);
        if ($printable['sheets'] === []) {
            throw $this->createNotFoundException('There are no report cards to print for this class.');
        }

        $pdf = $this->pdfRenderer->renderClass($printable['sheets']);
        $this->recordPrintRun($classroom, $term, $printable['students']);

        return $this->pdfResponse($pdf, sprintf(
            'report-cards-%s-%s.pdf',
            $this->slugify((string) $classroom->getName()),
            $this->slugify((string) $term->getName())
        ));
    }

    /**
     * The same HTML Dompdf turns into the class PDF, in a browser tab. This is
     * the screen proof of the print layout — not a second document.
     */
    #[Route('/printing/{classroom}/preview', name: 'app_tenant_result_printing_preview', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function printingPreview(Classroom $classroom, Request $request): Response
    {
        $term = $this->termFromRequest($request);
        $completion = $this->completion->forClassroom($classroom, $term);

        if (!$completion['complete']) {
            return $this->renderIncomplete($classroom, $term, $completion);
        }

        // Forty full cards (trend, attendance, behaviour, remarks) is a heavy
        // build; the same ceiling as the PDF keeps the proof from timing out.
        set_time_limit(120);
        ini_set('memory_limit', '512M');

        $printable = $this->printableFor($classroom, $term);
        if ($printable['sheets'] === []) {
            throw $this->createNotFoundException('There are no report cards to preview for this class.');
        }

        // One card is enough to judge the layout, and a single sheet keeps the
        // proof fast (forty full cards exceed the request timeout).
        $sheets = [$printable['sheets'][0]];

        return $this->render(
            $this->pdfRenderer->classTemplateFor($sheets),
            $this->pdfRenderer->classContext($sheets)
        );
    }

    /** One pupil's PDF, for the copy that was lost. */
    #[Route('/printing/{classroom}/student/{student}/pdf', name: 'app_tenant_result_printing_student_pdf', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function printingStudentPdf(Classroom $classroom, Student $student, Request $request): Response
    {
        // Building one sheet still reads the class totals and the session trend,
        // which can take longer than the default 30 seconds on a large school.
        set_time_limit(60);
        ini_set('memory_limit', '512M');

        $term = $this->termFromRequest($request);
        $this->assertPrintToken($request);
        $this->assertStudentInClass($classroom, $student, $term);

        $completion = $this->completion->forClassroom($classroom, $term);
        if (!$completion['complete']) {
            $this->addFlash('error', 'Result entry is not complete for this class, so no PDF was generated.');

            return $this->redirectToRoute('app_tenant_result_printing_class', [
                'classroom' => $classroom->getId(),
                'term' => $term->getId(),
            ]);
        }

        $sheet = $this->sheetBuilder->build($student, $term);
        if ($sheet['empty'] ?? false) {
            throw $this->createNotFoundException('There is no report card for this pupil and term.');
        }

        $pdf = $this->pdfRenderer->render($sheet);
        $this->recordPrintRun($classroom, $term, [$student]);

        return $this->pdfResponse($pdf, sprintf(
            'report-card-%s-%s.pdf',
            $this->slugify($student->getFullName()),
            $this->slugify((string) $term->getName())
        ));
    }

    /** @param array<string, mixed> $completion */
    private function renderIncomplete(Classroom $classroom, Term $term, array $completion): Response
    {
        return $this->render('tenant/reports/printing/incomplete.html.twig', [
            'classroom' => $classroom,
            'term' => $term,
            'completion' => $completion,
            'runs' => $this->printRunCount($classroom, $term),
            'copies' => $this->printCopyCount($classroom, $term),
        ]);
    }

    /**
     * The pupils and the sheets that will actually print. A pupil with no sheet
     * is neither on the PDF nor counted as a copy.
     *
     * @return array{students: list<Student>, sheets: list<array<string, mixed>>}
     */
    private function printableFor(Classroom $classroom, Term $term): array
    {
        $students = [];
        $sheets = [];

        foreach ($this->studentsForClassroom($classroom, $term) as $student) {
            $sheet = $this->sheetBuilder->build($student, $term);
            if ($sheet['empty'] ?? false) {
                continue;
            }

            $students[] = $student;
            $sheets[] = $sheet;
        }

        return ['students' => $students, 'sheets' => $sheets];
    }

    private function pdfResponse(string $pdf, string $filename): Response
    {
        return new Response($pdf, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Length' => (string) strlen($pdf),
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'private, no-cache, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function slugify(string $value): string
    {
        $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower($value)) ?? '';

        return trim($slug, '-') ?: 'report';
    }

    private function termFromRequest(Request $request): Term
    {
        $termId = (int) ($request->query->get('term') ?: $request->request->get('term'));
        $term = $termId > 0
            ? $this->em->getRepository(Term::class)->find($termId)
            : $this->em->getRepository(Term::class)->findOneBy(['isActive' => true]);

        if (!$term) {
            throw $this->createNotFoundException('No academic term is available.');
        }

        return $term;
    }

    private function assertPrintToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid('result_print', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('That print form expired. Reload the page and try again.');
        }
    }

    private function assertStudentInClass(Classroom $classroom, Student $student, Term $term): void
    {
        foreach ($this->studentsForClassroom($classroom, $term) as $candidate) {
            if ((int) $candidate->getId() === (int) $student->getId()) {
                return;
            }
        }

        throw $this->createNotFoundException('That pupil is not in this class for the selected term.');
    }

    /**
     * One row per card issued. Every pupil on the same action shares the run
     * reference, which is how "printed 3 times" is counted without a batch table.
     *
     * @param list<Student> $students
     */
    private function recordPrintRun(Classroom $classroom, Term $term, array $students): void
    {
        if ($students === []) {
            return;
        }

        $runRef = bin2hex(random_bytes(16));
        $by = $this->getUser()?->getUserIdentifier();
        $at = new \DateTimeImmutable();

        foreach ($students as $student) {
            $print = (new ResultPrint())
                ->setClassroom($classroom)
                ->setTerm($term)
                ->setStudent($student)
                ->setRunRef($runRef)
                ->setPrintedBy($by)
                ->setPrintedAt($at);

            $this->em->persist($print);
        }

        $this->em->flush();
    }

    /** @return array<int, array{runs: int, copies: int}> classroom id → totals */
    private function printStatsByClassroom(Term $term): array
    {
        $rows = $this->em->getRepository(ResultPrint::class)
            ->createQueryBuilder('p')
            ->select('IDENTITY(p.classroom) AS classroomId', 'COUNT(DISTINCT p.runRef) AS runs', 'COUNT(p.id) AS copies')
            ->andWhere('p.term = :term')
            ->setParameter('term', $term)
            ->groupBy('p.classroom')
            ->getQuery()
            ->getArrayResult();

        $stats = [];
        foreach ($rows as $row) {
            $stats[(int) $row['classroomId']] = [
                'runs' => (int) $row['runs'],
                'copies' => (int) $row['copies'],
            ];
        }

        return $stats;
    }

    /** @return array<int, int> pupil id → copies printed */
    private function studentPrintCounts(Classroom $classroom, Term $term): array
    {
        $rows = $this->em->getRepository(ResultPrint::class)
            ->createQueryBuilder('p')
            ->select('IDENTITY(p.student) AS studentId', 'COUNT(p.id) AS copies')
            ->andWhere('p.classroom = :classroom')
            ->andWhere('p.term = :term')
            ->setParameter('classroom', $classroom)
            ->setParameter('term', $term)
            ->groupBy('p.student')
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['studentId']] = (int) $row['copies'];
        }

        return $counts;
    }

    private function printRunCount(Classroom $classroom, Term $term): int
    {
        return (int) $this->em->getRepository(ResultPrint::class)
            ->createQueryBuilder('p')
            ->select('COUNT(DISTINCT p.runRef)')
            ->andWhere('p.classroom = :classroom')
            ->andWhere('p.term = :term')
            ->setParameter('classroom', $classroom)
            ->setParameter('term', $term)
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function printCopyCount(Classroom $classroom, Term $term): int
    {
        return (int) $this->em->getRepository(ResultPrint::class)
            ->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->andWhere('p.classroom = :classroom')
            ->andWhere('p.term = :term')
            ->setParameter('classroom', $classroom)
            ->setParameter('term', $term)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** A parent can withdraw a link they have already sent. */
    #[Route('/student/share/{id}/revoke', name: 'app_tenant_report_student_share_revoke', methods: ['POST'], requirements: ['id' => '\\d+'])]
    public function revokeStudentShare(ReportShareToken $share, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('report_share_revoke_' . $share->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('That form expired. Reload the page and try again.');
        }

        $student = $share->getStudent();
        if (!$student) {
            throw $this->createNotFoundException('No such share link.');
        }
        $this->assertStudentAccess($student);

        $this->shareService->revoke($share);
        $request->getSession()->set('report_share_notice_' . $student->getId(), 'That link has been revoked.');

        return $this->redirectToRoute('app_tenant_report_student', [
            'term' => $share->getTerm()?->getId(),
        ]);
    }

    // ------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------

    private function withheldResponse(Student $student, Term $term): Response
    {
        $response = $this->render('tenant/reports/withheld.html.twig', [
            'student' => $student,
            'term' => $term,
            'school' => $this->gate->school(),
            'outstanding' => $this->gate->outstanding($student),
        ]);
        $response->setStatusCode(Response::HTTP_PAYMENT_REQUIRED);
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function getStaff(): Staff
    {
        $staff = $this->currentStaff();
        if (!$staff) {
            throw $this->createAccessDeniedException('No staff profile linked to your account.');
        }

        return $staff;
    }

    private function currentStaff(): ?Staff
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return null;
        }

        return $user->getStaff();
    }

    private function studentsForCurrentUser(): array
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return [];
        }

        if ($user->getStudent()) {
            return [$user->getStudent()];
        }

        $guardian = $this->em->getRepository(Guardian::class)->findOneBy(['user' => $user]);
        if ($guardian) {
            return $guardian->getStudents()->toArray();
        }

        return [];
    }

    /**
     * Resolve the pupil and term for a card request, enforcing the guardian link.
     * A query-string id is never trusted on its own.
     *
     * @return array{0: Student, 1: Term}
     */
    private function studentAndTerm(Request $request): array
    {
        $students = $this->studentsForCurrentUser();
        if (!$students) {
            throw $this->createAccessDeniedException('No student records are linked to your account.');
        }

        $studentId = (int) ($request->query->get('student') ?: $request->request->get('student'));
        $student = null;
        foreach ($students as $candidate) {
            if ($studentId > 0 && (int) $candidate->getId() === $studentId) {
                $student = $candidate;
                break;
            }
        }
        if (!$student) {
            if (count($students) === 1) {
                $student = $students[0];
            } else {
                throw $this->createNotFoundException('Choose which child this report is for.');
            }
        }

        $termId = (int) ($request->query->get('term') ?: $request->request->get('term'));
        $term = $termId > 0
            ? $this->em->getRepository(Term::class)->find($termId)
            : $this->em->getRepository(Term::class)->findOneBy(['isActive' => true]);

        if (!$term) {
            throw $this->createNotFoundException('No academic term is available yet.');
        }

        return [$student, $term];
    }

    /**
     * The class roster is the pupil's **current class** — the same roster the
     * class score sheet and result entry use (PupilSubjects::roster()). Reading
     * enrolments first put a pupil moved out of the arm back on its broadsheet
     * whenever an old enrolment row still pointed at it.
     *
     * @return list<Student>
     */
    private function studentsForClassroom(Classroom $classroom, Term $term): array
    {
        $students = $this->pupils->roster($classroom);

        uasort($students, static fn (Student $a, Student $b) => strcasecmp(
            ($a->getLastName() ?? '') . ' ' . ($a->getFirstName() ?? ''),
            ($b->getLastName() ?? '') . ' ' . ($b->getFirstName() ?? '')
        ));

        return array_values($students);
    }

    private function assertStudentAccess(Student $student): void
    {
        foreach ($this->studentsForCurrentUser() as $candidate) {
            if ((int) $candidate->getId() === (int) $student->getId()) {
                return;
            }
        }

        throw $this->createAccessDeniedException('That pupil is not linked to your account.');
    }

    /**
     * A staff account has no pupils of its own, so "My Results" is simply the wrong
     * page for it. Send staff to the report tools with an explanation, and show a
     * parent a calm page that says what to do next — never a raw Symfony 403.
     */
    private function noLinkedStudents(): Response
    {
        $user = $this->getUser();

        // A staff account has no pupils of its own. Some admin accounts have no
        // Staff row at all, so the role is the reliable signal — ROLE_PARENT is
        // the only role that should ever reach a child's card.
        if ($user instanceof User && ($user->getStaff() !== null || !$this->isGranted('ROLE_PARENT'))) {
            $this->addFlash(
                'info',
                'Report cards are shown to parent accounts. Use the report tools below to review results.'
            );

            return $this->redirectToRoute(
                $this->isGranted('ROLE_TEACHER') ? 'app_tenant_reports_hub' : 'app_tenant_dashboard'
            );
        }

        $response = $this->render('tenant/reports/no_students.html.twig');
        $response->setStatusCode(Response::HTTP_FORBIDDEN);
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    private function assertOwnAssignment(SubjectTeacher $assignment): void
    {
        $staff = $this->currentStaff();
        if ($this->isGranted('ROLE_ADMIN')) {
            return;
        }
        if (!$staff || $assignment->getStaff()->getId() !== $staff->getId()) {
            throw $this->createAccessDeniedException();
        }
    }

    private function resolveClassSubject(SubjectTeacher $assignment): ?ClassSubject
    {
        return $this->em->getRepository(ClassSubject::class)->findOneBy([
            'subject' => $assignment->getSubject(),
            'classroom' => $assignment->getClassroom(),
            'session' => $assignment->getTerm()->getSession(),
        ]);
    }

    private function activeTerm(Session $session): ?Term
    {
        $term = $this->em->getRepository(Term::class)->findOneBy(['session' => $session, 'isActive' => true], ['id' => 'ASC']);
        if (!$term) {
            $term = $this->em->getRepository(Term::class)->findOneBy(['session' => $session], ['id' => 'DESC']);
        }

        return $term;
    }

    /**
     * The term the office picked, but only if it belongs to the session on
     * screen — a hand-edited ?term= must not pull another session's marks in.
     *
     * @param list<Term> $terms
     */
    private function pickTerm(array $terms, int $termId): ?Term
    {
        if ($termId <= 0) {
            return null;
        }

        foreach ($terms as $term) {
            if ((int) $term->getId() === $termId) {
                return $term;
            }
        }

        return null;
    }

    /**
     * @return array<int, array{student: Student, components: array<string, float>, total: float, grade: string}>
     */
    private function scoresByStudent(ClassSubject $classSubject, ?Term $term): array
    {
        if (!$term) {
            return [];
        }

        $rows = $this->em->getRepository(ResultComponentScore::class)->findBy([
            'classSubject' => $classSubject,
            'term' => $term,
        ]);

        // A pupil who does not take this subject — unticked (exempt) or an
        // elective they never opted into — is not in this subject's figures: no
        // count, no average, no grade distribution. Stale marks stay in the
        // table but never reach a sheet or a board.
        $classroom = $classSubject->getClassroom();
        $takerIds = $classroom !== null ? $this->pupils->takerIds($classSubject) : [];

        $byStudent = [];
        foreach ($rows as $row) {
            $sid = (int) $row->getStudent()->getId();

            if ($classroom !== null && !isset($takerIds[$sid])) {
                continue;
            }

            $byStudent[$sid]['student'] = $row->getStudent();
            $byStudent[$sid]['components'][$row->getComponent()] = (float) $row->getScore();
        }

        // Summed through the school's scheme: a CA the school has dropped is not
        // added in, and a CA the scheme has but the pupil has not sat counts zero.
        $scheme = $this->schemes->resolve(
            $classSubject->getClassroom(),
            $classSubject,
            $term
        );

        foreach ($byStudent as &$entry) {
            $entry['total'] = $this->schemes->total($scheme, $entry['components']);
            $entry['grade'] = $this->gradeFor($entry['total']);
        }
        unset($entry);

        return $byStudent;
    }

    /**
     * The component columns to print for this subject, in order.
     *
     * Driven by the scheme — a school on two CAs gets CA 1 and CA 2 columns even
     * if a stray `ca3` row is still in the table.
     */
    private function componentsFor(ClassSubject $classSubject, Term $term): array
    {
        $scheme = $this->schemes->resolve($classSubject->getClassroom(), $classSubject, $term);
        $allowed = $this->schemes->components($scheme);

        $present = [];
        foreach ($this->em->getRepository(ResultComponentScore::class)->findBy([
            'classSubject' => $classSubject,
            'term' => $term,
        ]) as $row) {
            $present[$row->getComponent()] = true;
        }

        $sorted = array_intersect($allowed, array_keys($present));

        return array_values($sorted);
    }

    private function approvalFor(ClassSubject $classSubject, ?Term $term): ?ResultApproval
    {
        if (!$term) {
            return null;
        }

        return $this->em->getRepository(ResultApproval::class)->findOneBy([
            'classSubject' => $classSubject,
            'term' => $term,
        ]);
    }

    private function gradeFor(float $total): string
    {
        foreach ($this->gradingScales() as $scale) {
            if ($total >= $scale->getMinScore() && $total <= $scale->getMaxScore()) {
                return (string) $scale->getGrade();
            }
        }

        // Fallback default scale.
        if ($total >= 75) {
            return 'A1';
        }
        if ($total >= 70) {
            return 'B2';
        }
        if ($total >= 60) {
            return 'B3';
        }
        if ($total >= 50) {
            return 'C4';
        }
        if ($total >= 45) {
            return 'C5';
        }
        if ($total >= 40) {
            return 'C6';
        }
        if ($total >= 35) {
            return 'D7';
        }
        if ($total >= 30) {
            return 'E8';
        }

        return 'F9';
    }

    /** @return GradingScale[] */
    private function gradingScales(): array
    {
        if ($this->cachedGradingScales === null) {
            $this->cachedGradingScales = $this->em->getRepository(GradingScale::class)->findBy([], ['minScore' => 'DESC']);
        }

        return $this->cachedGradingScales;
    }
}
