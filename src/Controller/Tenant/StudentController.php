<?php

namespace App\Controller\Tenant;

use App\Entity\Tenant\Student;
use App\Entity\Tenant\ClassSubject;
use App\Entity\Tenant\Enrollment; 
use App\Entity\Tenant\Invoice; 
use App\Entity\Tenant\Guardian; 
use App\Entity\Tenant\Classroom;
use App\Entity\Tenant\Term;
use App\Form\StudentType; 
use App\Form\StudentAdmissionType;
use App\Form\PhotoUploadType; 
use App\Service\Enrollment\ClassPlacement;
use App\Service\Results\AssessmentSchemeResolver;
use App\Service\Students\StudentTypeService;
use App\Service\Subjects\PupilSubjects;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\String\Slugger\SluggerInterface; 
use Symfony\Component\HttpFoundation\File\UploadedFile; 
use Symfony\Component\HttpFoundation\File\Exception\FileException; 
use Doctrine\ORM\Tools\Pagination\Paginator;

#[Route('/students')]
#[IsGranted('ROLE_BURSAR')]
class StudentController extends AbstractController
{
    public function __construct(private AssessmentSchemeResolver $schemes)
    {
    }

    #[Route('/', name: 'app_tenant_student_index', methods: ['GET', 'POST'])]
    public function index(Request $request, EntityManagerInterface $em): Response
    {
        $searchQuery = $request->query->get('q', '');
        $classId = $request->query->get('class_id', ''); 
        $financeStatus = $request->query->get('finance_status', ''); 
        
        $currentPage = max(1, (int) $request->query->get('page', 1));
        $limit = 20; 

        $classrooms = $em->getRepository(Classroom::class)->findAll();

        $qb = $em->getRepository(Student::class)->createQueryBuilder('s')
            ->orderBy('s.id', 'DESC'); 

        if ($searchQuery) {
            $qb->andWhere('s.firstName LIKE :query OR s.middleName LIKE :query OR s.lastName LIKE :query OR s.admissionNumber LIKE :query')
               ->setParameter('query', '%' . $searchQuery . '%');
        }

        if ($classId) {
            // `current_class` is the column this list has always filtered on; the
            // modern one answers for pupils admitted since it started being written.
            $qb->andWhere('s.currentClass = :classId OR (s.currentClass IS NULL AND s.currentClassroom = :classId)')
               ->setParameter('classId', $classId);
        }

        if ($financeStatus === 'debtor') {
            $qb->join('s.invoices', 'i')
               ->andWhere("i.status != 'PAID'");
        } elseif ($financeStatus === 'cleared') {
            $qb->leftJoin('s.invoices', 'i', \Doctrine\ORM\Query\Expr\Join::WITH, "i.status != 'PAID'")
               ->andWhere('i.id IS NULL');
        }

        $qb->setFirstResult(($currentPage - 1) * $limit)
           ->setMaxResults($limit);

        $paginator = new Paginator($qb);
        $totalItems = count($paginator);
        $totalPages = max(1, ceil($totalItems / $limit)); 

        // ======================================================
        // 🟢 NEW: SPLIT DEBT CALCULATOR FOR THE UI BADGES
        // ======================================================
        $studentDebts = [];
        
        foreach ($paginator as $student) {
            $academicDebt = 0.0;
            $storeDebt = 0.0;
            
            foreach ($student->getInvoices() as $invoice) {
                if ($invoice->getStatus() !== 'PAID') {
                    $due = (float)$invoice->getTotalAmount() - (float)$invoice->getPaidAmount();
                    
                    if ($invoice->getType() === 'ACADEMIC') {
                        $academicDebt += $due;
                    } elseif ($invoice->getType() === 'STORE') {
                        $storeDebt += $due;
                    }
                }
            }
            
            $studentDebts[$student->getId()] = [
                'academic' => $academicDebt,
                'store' => $storeDebt,
                'total' => $academicDebt + $storeDebt
            ];
        }
        // ======================================================

        return $this->render('tenant/student/index.html.twig', [
            'students' => $paginator,
            'classrooms' => $classrooms, 
            'current_page' => $currentPage,
            'total_pages' => $totalPages,
            'selected_class' => $classId, 
            'finance_status' => $financeStatus,
            'studentDebts' => $studentDebts // 🟢 Pass the calculated split debts to Twig!
        ]);
    }

    #[Route('/{id}/finance', name: 'app_tenant_student_finance', methods: ['GET'])]
    public function financeProfile(Student $student, EntityManagerInterface $em): Response
    {
        $invoices = $em->getRepository(Invoice::class)->findBy(
            ['student' => $student],
            ['id' => 'DESC']
        );

        return $this->render('tenant/student/finance.html.twig', [
            'student' => $student,
            'invoices' => $invoices
        ]);
    }

  #[Route('/{id}/profile', name: 'app_tenant_student_profile', methods: ['GET'])]
    public function profile(Student $student, EntityManagerInterface $em, PupilSubjects $pupils): Response
    {
        // 1. Fetch Enrollment
        $currentEnrollment = $em->getRepository(Enrollment::class)->findOneBy(
            ['student' => $student],
            ['id' => 'DESC'] 
        );
        
        // 2. Fetch Guardian and Siblings
        $guardian = $student->getGuardian();
        $siblings = [];
        
        if ($guardian) {
            $siblings = $em->getRepository(Student::class)->findBy(
                ['guardian' => $guardian]
            );
            
            $siblings = array_filter($siblings, function($sibling) use ($student) {
                return $sibling->getId() !== $student->getId();
            });
        }

        // 3. Fetch Recent Invoices
        $recentInvoices = $em->getRepository(Invoice::class)->findBy(
            ['student' => $student],
            ['createdAt' => 'DESC'],
            3
        );
        
        // 4. Calculate Total Balance
        $allInvoices = $em->getRepository(Invoice::class)->createQueryBuilder('i')
            ->where('i.student = :student')
            ->andWhere('i.status != :paidStatus')
            ->setParameter('student', $student)
            ->setParameter('paidStatus', 'PAID')
            ->getQuery()
            ->getResult();

        $totalBalance = 0;
        foreach ($allInvoices as $inv) {
            $totalBalance += ($inv->getTotalAmount() - $inv->getPaidAmount());
        }

        // ======================================================
        // 🟢 NEW: CHECK IF CURRENT TERM FEES ARE GENERATED
        // ======================================================
        $activeTerm = $em->getRepository(Term::class)->findOneBy(['isActive' => true]);
        $hasCurrentTermFee = false;

        if ($activeTerm) {
            $currentFeeInvoice = $em->getRepository(Invoice::class)->findOneBy([
                'student' => $student,
                'term' => $activeTerm,
                'type' => 'ACADEMIC'
            ]);
            $hasCurrentTermFee = $currentFeeInvoice !== null;
        }

        // What this pupil actually takes — the same list the report card averages,
        // so a pupil who drops an elective is not counted against the whole arm.
        $classroom = $student->getCurrentClass() ?? $student->getCurrentClassroom();
        $session = $activeTerm?->getSession();
        $subjectsTaken = [];
        $totalSubjects = 0;

        if ($classroom !== null && $session !== null) {
            $totalSubjects = count($em->getRepository(ClassSubject::class)->findBy([
                'classroom' => $classroom,
                'session' => $session,
            ]));
            $subjectsTaken = $pupils->subjectsFor($student, $classroom, $session);
        }

        return $this->render('tenant/student/profile.html.twig', [
            'student' => $student,
            'enrollment' => $currentEnrollment,
            'guardian' => $guardian,
            'siblings' => $siblings,
            'recentInvoices' => $recentInvoices,
            'totalBalance' => $totalBalance, 
            'activeTerm' => $activeTerm,             // 🟢 Pass to Twig
            'hasCurrentTermFee' => $hasCurrentTermFee, // 🟢 Pass to Twig
            'subjectsTaken' => $subjectsTaken,
            'totalSubjects' => $totalSubjects,
        ]);
    }

    #[Route('/{id}/print/idcard', name: 'app_tenant_student_print_idcard', methods: ['GET'])]
    public function printIdCard(Student $student, EntityManagerInterface $em): Response
    {
        $currentEnrollment = $em->getRepository(Enrollment::class)->findOneBy(
            ['student' => $student],
            ['id' => 'DESC'] 
        );

        return $this->render('tenant/student/print/idcard.html.twig', [
            'student' => $student,
            'enrollment' => $currentEnrollment, 
        ]);
    }

    #[Route('/{id}/upload/photo', name: 'app_tenant_student_upload_photo', methods: ['GET', 'POST'])]
    public function uploadPhoto(
        Student $student, 
        Request $request, 
        EntityManagerInterface $em,
        SluggerInterface $slugger 
    ): Response
    {
        $form = $this->createForm(PhotoUploadType::class); 
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            
            /** @var UploadedFile $photoFile */
            $photoFile = $form->get('photoFile')->getData();

            if ($photoFile) {
                $originalFilename = pathinfo($photoFile->getClientOriginalName(), PATHINFO_FILENAME);
                $safeFilename = $slugger->slug($originalFilename);
                $newFilename = $safeFilename.'-'.$student->getId().'-'.uniqid().'.'.$photoFile->guessExtension();

                try {
                    $photoFile->move(
                        $this->getParameter('student_photos_directory'),
                        $newFilename
                    );
                } catch (FileException $e) {
                    $this->addFlash('error', 'Could not save the photo file: ' . $e->getMessage());
                    return $this->redirectToRoute('app_tenant_student_profile', ['id' => $student->getId()]);
                }

                $student->setProfilePictureFilename($newFilename);
                $em->flush();

                $this->addFlash('success', 'Profile picture uploaded successfully!');
                return $this->redirectToRoute('app_tenant_student_profile', ['id' => $student->getId()]);
            }
        }

        return $this->render('tenant/student/upload_photo.html.twig', [
            'student' => $student,
            'form' => $form->createView(), 
        ]);
    }

    #[Route('/{id}/edit', name: 'app_tenant_student_edit', methods: ['GET', 'POST'])]
    public function edit(
        Student $student,
        Request $request,
        EntityManagerInterface $em,
        ClassPlacement $placement,
        StudentTypeService $types,
    ): Response {
        // Whether a pupil is a new intake or a returning pupil decides whether
        // they are billed for uniform, books and the ID card, so only a super
        // admin may move them between the two. Everyone else still sees the
        // value — it is on the bill — but the field is locked.
        $mayChangeType = $this->isGranted('ROLE_TENANT_SUPER_ADMIN');
        $originalType = $student->getStudentType();

        $form = $this->createForm(StudentAdmissionType::class, $student, [
            'lock_student_type' => !$mayChangeType,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // The form maps straight onto the entity, so read the submitted value
            // and then hand the entity back in its pre-edit state: the change (and
            // the re-pricing that goes with it) belongs to StudentTypeService.
            $submittedType = $student->getStudentType();
            $student->setStudentType($originalType);

            if ($submittedType !== $originalType) {
                if (!$mayChangeType) {
                    throw $this->createAccessDeniedException(
                        'Only a super admin can change a pupil between new intake and returning.'
                    );
                }

                $result = $types->change($student, $submittedType, $this->getUser()?->getUserIdentifier() ?? 'system');

                $this->addFlash('success', $result['repriced'] > 0
                    ? sprintf(
                        'Student type changed to %s. %d bill%s re-priced, ₦%s → ₦%s.',
                        $result['to'] === Student::TYPE_RETURNING ? 'returning' : 'new intake',
                        $result['repriced'],
                        $result['repriced'] === 1 ? '' : 's',
                        number_format($result['from_total'], 2),
                        number_format($result['to_total'], 2)
                    )
                    : sprintf(
                        'Student type changed to %s. No bill needed re-pricing.',
                        $result['to'] === Student::TYPE_RETURNING ? 'returning' : 'new intake'
                    ));

                foreach ($result['warnings'] as $warning) {
                    $this->addFlash('warning', $warning);
                }
            }

            // A class change on this form must move the pupil out of the old class,
            // not add him to a second one. ClassPlacement writes both class columns
            // and drags this session's enrolment along, so every roster agrees.
            if ($form->has('currentClass')) {
                $placement->place($student, $form->get('currentClass')->getData());
            }

            $em->flush();

            $this->addFlash('success', 'Student profile updated successfully!');
            return $this->redirectToRoute('app_tenant_student_profile', ['id' => $student->getId()]);
        }

        return $this->render('tenant/student/edit.html.twig', [
            'form' => $form->createView(),
            'student' => $student,
            'may_change_type' => $mayChangeType,
        ]);
    }

    #[Route('/class/{id}/score-sheet', name: 'app_tenant_class_score_sheet', methods: ['GET'])]
    public function printScoreSheet(Classroom $classroom, EntityManagerInterface $em, PupilSubjects $pupils): Response
    {
        // The same roster every other screen uses. Three links to a class exist in
        // this schema (`current_classroom`, `current_class` and an enrollment row)
        // and a sheet that reads only one of them can print an empty class.
        $students = $pupils->roster($classroom);

        /** @var \App\Entity\Tenant\User $user */
        $tenant = $this->getUser()->getTenant();

        // A blank sheet is filled in by hand and then typed into the entry screen,
        // so its columns must be the columns that screen will show: two CAs for a
        // school that keeps two, three for a school that keeps three. Hard-coding
        // CA1–CA3 handed a two-CA school a sheet with a column that does not exist.
        $term = $em->getRepository(Term::class)->findOneBy(['isActive' => true]);

        $scheme = $this->schemes->forClassroom($classroom, $term);

        $columns = [];
        foreach ($this->schemes->components($scheme) as $key) {
            $columns[] = [
                'label' => match ($key) {
                    'theory' => 'Exams',
                    'practical' => 'Practical',
                    default => 'CA ' . substr($key, 2),
                },
                'lastCa' => $key === 'ca' . $scheme['ca_count'],
                'max' => match ($key) {
                    'theory' => $scheme['theory_max'],
                    'practical' => $scheme['practical_max'],
                    default => $scheme['ca_max'],
                },
            ];
        }

        return $this->render('tenant/student/print_score_sheet.html.twig', [
            'classroom' => $classroom,
            'students' => $students,
            'tenant' => $tenant,
            'term' => $term,
            'columns' => $columns,
            'caTotalMaximum' => $scheme['ca_max'] * $scheme['ca_count'],
            'maximum' => $this->schemes->maximum($scheme),
        ]);
    }

    #[Route('/export', name: 'app_tenant_student_export', methods: ['GET'])]
    public function exportCsv(Request $request, EntityManagerInterface $em): Response
    {
        $searchQuery = $request->query->get('q', '');
        $classId = $request->query->get('class_id', ''); 
        $financeStatus = $request->query->get('finance_status', ''); 

        $qb = $em->getRepository(Student::class)->createQueryBuilder('s')
            ->orderBy('s.firstName', 'ASC'); 

        if ($searchQuery) {
            $qb->andWhere('s.firstName LIKE :q OR s.middleName LIKE :q OR s.lastName LIKE :q OR s.admissionNumber LIKE :q')
               ->setParameter('q', '%' . $searchQuery . '%');
        }

        if ($classId) {
            $qb->andWhere('s.currentClass = :classId OR (s.currentClass IS NULL AND s.currentClassroom = :classId)')
               ->setParameter('classId', $classId);
        }

        if ($financeStatus === 'debtor') {
            $qb->join('s.invoices', 'i')
               ->andWhere("i.status != 'PAID'");
        } elseif ($financeStatus === 'cleared') {
            $qb->leftJoin('s.invoices', 'i', \Doctrine\ORM\Query\Expr\Join::WITH, "i.status != 'PAID'")
               ->andWhere('i.id IS NULL');
        }

        $students = $qb->getQuery()->getResult();

        $fp = fopen('php://temp', 'w');

        // 🟢 UPDATED: Excel Columns now show exact split debts!
        fputcsv($fp, ['Admission No', 'First Name', 'Middle Name', 'Last Name', 'Gender', 'Class', 'Academic Debt', 'Store Debt', 'Total Debt', 'Guardian Name', 'Guardian Phone']);

        foreach ($students as $student) {
            $academicDebt = 0.0;
            $storeDebt = 0.0;

            // Calculate exact split debts for the Excel export
            foreach ($student->getInvoices() as $invoice) {
                if ($invoice->getStatus() !== 'PAID') {
                    $due = (float)$invoice->getTotalAmount() - (float)$invoice->getPaidAmount();
                    if ($invoice->getType() === 'ACADEMIC') $academicDebt += $due;
                    if ($invoice->getType() === 'STORE') $storeDebt += $due;
                }
            }

            fputcsv($fp, [
                $student->getAdmissionNumber() ?? 'PENDING',
                $student->getFirstName(),
                $student->getMiddleName() ?? '',
                $student->getLastName(),
                $student->getGender(),
                $student->getCurrentClass() ? $student->getCurrentClass()->getName() : 'Unassigned',
                $academicDebt, // Academic Debt Column
                $storeDebt,    // Store Debt Column
                $academicDebt + $storeDebt, // Total Debt Column
                $student->getGuardian() ? $student->getGuardian()->getFullName() : 'N/A',
                $student->getGuardian() ? $student->getGuardian()->getPhoneNumber() : 'N/A',
            ]);
        }

        rewind($fp);
        $csvContent = stream_get_contents($fp);
        fclose($fp);

        $response = new Response($csvContent);
        $response->headers->set('Content-Type', 'text/csv');
        $response->headers->set('Content-Disposition', 'attachment; filename="student_directory_export.csv"');

        return $response;
    }
}