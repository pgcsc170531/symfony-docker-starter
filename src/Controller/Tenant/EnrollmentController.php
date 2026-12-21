<?php

namespace App\Controller\Tenant;

use App\Entity\Tenant\Classroom;
use App\Entity\Tenant\Enrollment;
use App\Entity\Tenant\Session;
use App\Entity\Tenant\Student;
use App\Entity\Tenant\Term;
use App\Service\Enrollment\ClassPlacement;
use App\Service\Finance\TuitionInvoiceBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/enrollment')]
#[IsGranted('ROLE_BURSAR')]
class EnrollmentController extends AbstractController
{
    public function __construct(
        private TuitionInvoiceBuilder $invoices,
        private ClassPlacement $placement,
    ) {}

    #[Route('/promote', name: 'app_tenant_enrollment_promote', methods: ['GET', 'POST'])]
    public function promote(Request $request, EntityManagerInterface $em): Response
    {
        // 1. Fetch Lists for Dropdowns
        $sessions = $em->getRepository(Session::class)->findBy([], ['id' => 'DESC']);
        $classrooms = $em->getRepository(Classroom::class)->findAll();

        if ($request->isMethod('POST')) {
            // 2. Get Form Data
            $sourceSessionId = $request->request->get('source_session');
            $targetSessionId = $request->request->get('target_session');
            $sourceClassId = $request->request->get('source_class');
            $targetClassId = $request->request->get('target_class');
            $selectedStudentIds = $request->request->all('students');

            // 3. Validation
            if (!$sourceSessionId || !$targetSessionId || !$sourceClassId || !$targetClassId) {
                $this->addFlash('error', 'Please select all sessions and classes.');
                return $this->redirectToRoute('app_tenant_enrollment_promote');
            }

            // 4. Load Entities
            $targetSession = $em->getRepository(Session::class)->find($targetSessionId);
            $sourceClass = $em->getRepository(Classroom::class)->find($sourceClassId);
            $targetClass = $em->getRepository(Classroom::class)->find($targetClassId);

            // 5. Fetch ALL students currently in the Source Class
            $currentEnrollments = $em->getRepository(Enrollment::class)->findBy([
                'session' => $sourceSessionId,
                'classroom' => $sourceClassId
            ]);

            $promotedCount = 0;
            $repeatedCount = 0;

            foreach ($currentEnrollments as $oldEnrollment) {
                $student = $oldEnrollment->getStudent();
                
                // Prevent duplicate enrollment in the target session
                $existing = $em->getRepository(Enrollment::class)->findOneBy([
                    'student' => $student,
                    'session' => $targetSession
                ]);

                if ($existing) {
                    // Promoting inside the same session is a class change, not a
                    // promotion: move the one enrolment he already has instead of
                    // leaving him in the class he was moved out of.
                    if ((int) $sourceSessionId === (int) $targetSessionId) {
                        $moved = in_array($student->getId(), $selectedStudentIds) ? $targetClass : $sourceClass;
                        $existing->setClassroom($moved);
                        $this->placement->place($student, $moved, $targetSession);
                        $em->persist($student);
                    }

                    continue;
                }

                $newEnrollment = new Enrollment();
                $newEnrollment->setStudent($student);
                $newEnrollment->setSession($targetSession);
                $newEnrollment->setEnrolledAt(new \DateTimeImmutable());

                // CHECK: Is this student in the "Selected" list?
                if (in_array($student->getId(), $selectedStudentIds)) {
                    // YES -> Promote to Target Class
                    $newEnrollment->setClassroom($targetClass);
                    $newEnrollment->setIsRepeating(false);
                    
                    // 🟢 SYNC: both class columns plus this session's enrolment
                    $this->placement->place($student, $targetClass, $targetSession);

                    // 🚀 AUTOMATION: Bill them for the new class
                    $this->autoGenerateInvoice($em, $student, $targetClass, $targetSession);

                    $promotedCount++;
                } else {
                    // NO -> Repeat Source Class
                    $newEnrollment->setClassroom($sourceClass);
                    $newEnrollment->setIsRepeating(true); 

                    // 🟢 SYNC: both class columns plus this session's enrolment
                    $this->placement->place($student, $sourceClass, $targetSession);

                    // 🚀 AUTOMATION: Bill them for the repeating class
                    $this->autoGenerateInvoice($em, $student, $sourceClass, $targetSession);

                    $repeatedCount++;
                }

                $em->persist($newEnrollment);
                $em->persist($student);
            }

            $em->flush();

            $this->addFlash('success', "Process Complete! Promoted: $promotedCount, Repeating: $repeatedCount. Invoices Generated.");
            return $this->redirectToRoute('app_tenant_student_index');
        }

        return $this->render('tenant/enrollment/promote.html.twig', [
            'sessions' => $sessions,
            'classrooms' => $classrooms,
        ]);
    }

    #[Route('/api/students/{sessionId}/{classId}', name: 'app_tenant_api_students', methods: ['GET'])]
    public function getStudents(int $sessionId, int $classId, EntityManagerInterface $em): Response
    {
        $enrollments = $em->getRepository(Enrollment::class)->findBy([
            'session' => $sessionId,
            'classroom' => $classId
        ]);

        $data = [];
        foreach ($enrollments as $enrol) {
            $data[] = [
                'id' => $enrol->getStudent()->getId(),
                'name' => $enrol->getStudent()->getFullName(),
                'adm' => $enrol->getStudent()->getAdmissionNumber(),
            ];
        }

        return $this->json($data);
    }

    /**
     * Bill a pupil for the target session's active term.
     *
     * Promotion moves the pupil out of the previous session, so they are a
     * RETURNING pupil for the new one — mark them before billing, or the one-time
     * intake items (uniform, books, ID card) would be charged a second time.
     *
     * This used to be a second copy of the fee loop that ignored item frequency
     * and student type. Every path now goes through
     * {@see TuitionInvoiceBuilder::build()}: frequency rules, discounts, duplicate
     * protection and advance credit all live there.
     */
    private function autoGenerateInvoice(EntityManagerInterface $em, $student, $classroom, $session): void
    {
        // 1. The active term in the TARGET session, else its first term.
        $term = $em->getRepository(Term::class)->findOneBy([
            'session' => $session,
            'isActive' => true,
        ]);

        if (!$term) {
            $term = $em->getRepository(Term::class)->findOneBy([
                'session' => $session,
            ], ['startDate' => 'ASC']);
        }

        if (!$term instanceof Term) {
            return;
        }

        if ($student instanceof Student && $student->getStudentType() === Student::TYPE_NEW) {
            $student->setStudentType(Student::TYPE_RETURNING);
        }

        // 2. The builder skips a pupil who already has a bill for the term.
        $this->invoices->build($student, $classroom, $term, $student->getStudentType());
    }
}