<?php

namespace App\Controller\Tenant;

use App\Entity\Tenant\Payment;
use App\Entity\Tenant\Student;
use App\Entity\Tenant\StudentAdvance;
use App\Service\Finance\AdvancePaymentService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Advance payments — money a family has paid before the bills exist.
 *
 * Bursary only. A teacher cannot see or record this, for the same reason a
 * teacher cannot see fees: it is the office's ledger, not the classroom's.
 */
#[Route('/finance/advance')]
#[IsGranted('ROLE_BURSAR')]
class AdvancePaymentController extends AbstractController
{
    public function __construct(
        private readonly AdvancePaymentService $advances,
    ) {
    }

    #[Route('/', name: 'app_tenant_advance_index', methods: ['GET', 'POST'])]
    public function index(Request $request, EntityManagerInterface $em): Response
    {
        if ($request->isMethod('POST')) {
            return $this->record($request, $em);
        }

        $advances = $em->getRepository(StudentAdvance::class)->findBy([], ['id' => 'DESC']);

        $rows = [];
        $totalPaid = 0.0;
        $totalLeft = 0.0;

        foreach ($advances as $advance) {
            $left = $this->advances->balance($advance);
            $used = (float) $advance->getAmount() - $left;

            $totalPaid += (float) $advance->getAmount();
            $totalLeft += $advance->isClosed() ? 0.0 : $left;

            $rows[] = [
                'advance' => $advance,
                'left' => $left,
                'used' => $used,
            ];
        }

        $search = (string) $request->query->get('q', '');
        $studentId = (int) $request->query->get('student', 0);
        $student = $studentId > 0 ? $em->getRepository(Student::class)->find($studentId) : null;

        // What this pupil still owes — the money an advance recorded TODAY can
        // clear. The automatic draw only runs when an invoice is created, so an
        // older bill needs this explicit figure and action.
        $outstanding = [];
        $outstandingTotal = 0.0;
        if ($student instanceof Student) {
            $outstanding = $this->advances->outstandingInvoices($student);
            foreach ($outstanding as $invoice) {
                $outstandingTotal += $invoice->getBalanceDue();
            }
        }

        return $this->render('tenant/finance/advance/index.html.twig', [
            'rows' => $rows,
            'totalPaid' => $totalPaid,
            'totalLeft' => $totalLeft,
            'methods' => StudentAdvance::METHODS,
            'search' => $search,
            'found' => $this->searchStudents($em, $search),
            'student' => $student,
            'outstanding' => $outstanding,
            'outstandingTotal' => $outstandingTotal,
        ]);
    }

    /** Record new money paid ahead. */
    private function record(Request $request, EntityManagerInterface $em): Response
    {
        $studentId = (int) $request->request->get('student_id');
        $student = $em->getRepository(Student::class)->find($studentId);

        if (!$student instanceof Student) {
            $this->addFlash('error', 'Choose the pupil this advance belongs to.');

            return $this->redirectToRoute('app_tenant_advance_index');
        }

        $amount = (float) preg_replace('/[^0-9.]/', '', (string) $request->request->get('amount', '0'));
        if ($amount <= 0) {
            $this->addFlash('error', 'Enter the amount received.');

            return $this->redirectToRoute('app_tenant_advance_index');
        }

        $receivedOn = (string) $request->request->get('received_on', '');
        try {
            $received = $receivedOn !== '' ? new \DateTimeImmutable($receivedOn) : new \DateTimeImmutable();
        } catch (\Exception) {
            $received = new \DateTimeImmutable();
        }

        $advance = (new StudentAdvance())
            ->setStudent($student)
            ->setAmount(number_format($amount, 2, '.', ''))
            ->setReference($this->advances->nextReference())
            ->setMethod((string) $request->request->get('method', StudentAdvance::METHOD_CASH))
            ->setReceivedOn($received)
            ->setCoversNote($this->clean($request->request->get('covers_note')))
            ->setRemark($this->clean($request->request->get('remark')))
            ->setCreatedBy($this->getUser()?->getUserIdentifier());

        $em->persist($advance);
        $em->flush();

        /*
         * Optional, and off by default: the bursar may be recording next year's
         * fees, which must not silently wipe last term's arrears. When ticked,
         * the credit is spent on the pupil's unpaid ACADEMIC bills, oldest term
         * first, exactly as the explicit "Settle outstanding bills" button does.
         */
        $settled = [];
        if ($request->request->getBoolean('settle_now')) {
            $settled = $this->advances->applyToOutstanding($student);
            if ($settled !== []) {
                $em->flush();
            }
        }

        if ($settled === []) {
            /*
             * Say what the credit can do for the bills that ALREADY exist.
             * "Any invoice raised will be paid automatically" is true but
             * useless to a bursar standing in front of an unpaid bill — and it
             * is exactly the confusion this screen exists to remove.
             */
            $existing = $this->advances->outstandingInvoices($student);
            $existingTotal = 0.0;
            foreach ($existing as $invoice) {
                $existingTotal += $invoice->getBalanceDue();
            }

            if ($existingTotal > 0.005) {
                $this->addFlash('success', sprintf(
                    'Advance %s recorded for %s — ₦%s. ₦%s is already owed on %d existing bill%s: use “Settle outstanding bills”, or draw it from the payment terminal.',
                    $advance->getReference(),
                    $student->getFullName(),
                    number_format($amount, 2),
                    number_format($existingTotal, 2),
                    count($existing),
                    count($existing) === 1 ? '' : 's'
                ));
            } else {
                $this->addFlash('success', sprintf(
                    'Advance %s recorded for %s — ₦%s. Anything billed later will be paid from it automatically.',
                    $advance->getReference(),
                    $student->getFullName(),
                    number_format($amount, 2)
                ));
            }
        } else {
            $settledTotal = 0.0;
            foreach ($settled as $payment) {
                $settledTotal += (float) $payment->getAmount();
            }

            $this->addFlash('success', sprintf(
                'Advance %s recorded for %s — ₦%s. %d outstanding bill%s settled from it (₦%s).',
                $advance->getReference(),
                $student->getFullName(),
                number_format($amount, 2),
                count($settled),
                count($settled) === 1 ? '' : 's',
                number_format($settledTotal, 2)
            ));
        }

        return $this->redirectToRoute('app_tenant_advance_index', ['student' => $student->getId()]);
    }

    /**
     * Settle the pupil's outstanding ACADEMIC bills from their advance.
     *
     * The action exists because an advance recorded after the invoices were
     * raised never draws itself: the automatic settlement happens at invoice
     * creation. Oldest term first, until the credit runs out.
     */
    #[Route('/settle/{id}', name: 'app_tenant_advance_settle', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function settle(int $id, Request $request, EntityManagerInterface $em): Response
    {
        $student = $em->getRepository(Student::class)->find($id);
        if (!$student instanceof Student) {
            throw $this->createNotFoundException();
        }

        if (!$this->isCsrfTokenValid('advance_settle_' . $student->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid token.');
        }

        $payments = $this->advances->applyToOutstanding($student);
        $em->flush();

        if ($payments === []) {
            $this->addFlash('error', 'Nothing was settled — there is no advance credit, or no outstanding bill.');

            return $this->redirectToRoute('app_tenant_advance_index', ['student' => $student->getId()]);
        }

        $total = 0.0;
        foreach ($payments as $payment) {
            $total += (float) $payment->getAmount();
        }

        $this->addFlash('success', sprintf(
            '%d bill%s settled for %s — ₦%s drawn from advance.',
            count($payments),
            count($payments) === 1 ? '' : 's',
            $student->getFullName(),
            number_format($total, 2)
        ));

        return $this->redirectToRoute('app_tenant_advance_index', ['student' => $student->getId()]);
    }

    /** Stop an advance drawing on new invoices (refunded, or the family has left). */
    #[Route('/{id}/close', name: 'app_tenant_advance_close', methods: ['POST'])]
    public function close(StudentAdvance $advance, Request $request, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('advance_close_' . $advance->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid token.');
        }

        $advance->setIsClosed(!$advance->isClosed());
        $em->flush();

        $this->addFlash('success', $advance->isClosed()
            ? sprintf('Advance %s closed. Its remaining credit will no longer pay new invoices.', $advance->getReference())
            : sprintf('Advance %s reopened.', $advance->getReference()));

        return $this->redirectToRoute('app_tenant_advance_index');
    }

    /** Everything drawn against one advance — the paper trail. */
    #[Route('/{id}', name: 'app_tenant_advance_show', methods: ['GET'])]
    public function show(StudentAdvance $advance, EntityManagerInterface $em): Response
    {
        $draws = $em->getRepository(Payment::class)->findBy(
            ['advance' => $advance],
            ['id' => 'ASC']
        );

        $student = $advance->getStudent();
        $outstanding = $student instanceof Student ? $this->advances->outstandingInvoices($student) : [];
        $outstandingTotal = 0.0;
        foreach ($outstanding as $invoice) {
            $outstandingTotal += $invoice->getBalanceDue();
        }

        return $this->render('tenant/finance/advance/show.html.twig', [
            'advance' => $advance,
            'draws' => $draws,
            'left' => $this->advances->balance($advance),
            'outstanding' => $outstanding,
            'outstandingTotal' => $outstandingTotal,
        ]);
    }

    /** @return Student[] */
    private function searchStudents(EntityManagerInterface $em, string $q): array
    {
        $q = trim($q);
        if ($q === '') {
            return [];
        }

        return $em->getRepository(Student::class)->createQueryBuilder('s')
            ->andWhere('LOWER(s.firstName) LIKE :q OR LOWER(s.lastName) LIKE :q OR LOWER(s.admissionNumber) LIKE :q')
            ->setParameter('q', '%' . mb_strtolower($q) . '%')
            ->orderBy('s.lastName', 'ASC')
            ->setMaxResults(10)
            ->getQuery()
            ->getResult();
    }

    private function clean(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
