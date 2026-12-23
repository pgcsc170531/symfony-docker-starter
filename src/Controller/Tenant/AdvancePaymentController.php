<?php

namespace App\Controller\Tenant;

use App\Entity\Tenant\Payment;
use App\Entity\Tenant\Student;
use App\Entity\Tenant\StudentAdvance;
use App\Service\Finance\AdvancePaymentService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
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

        $search = trim((string) $request->query->get('q', ''));
        $filter = trim((string) $request->query->get('f', ''));
        $studentId = (int) $request->query->get('student', 0);
        $student = $studentId > 0 ? $em->getRepository(Student::class)->find($studentId) : null;

        /** @var list<StudentAdvance> $advances */
        $advances = $this->registerQuery($em, $filter)->getQuery()->getResult();

        /*
         * One row per pupil, never one per receipt. A family that paid three
         * times has three advances and ONE balance — two rows for the same
         * child read like two separate families.
         */
        $groups = [];
        $totalPaid = 0.0;
        $totalLeft = 0.0;

        foreach ($advances as $advance) {
            $pupil = $advance->getStudent();
            if (!$pupil instanceof Student) {
                continue;
            }

            $sid = (int) $pupil->getId();
            if (!isset($groups[$sid])) {
                $groups[$sid] = [
                    'student' => $pupil,
                    'advances' => [],
                    'received' => 0.0,
                    'used' => 0.0,
                    'left' => 0.0,
                ];
            }

            $left = $this->advances->balance($advance);
            $received = $advance->isReversed() ? 0.0 : (float) $advance->getAmount();
            $used = $advance->isReversed() ? 0.0 : round($received - $left, 2);

            // Spendable only: a closed advance still holds money but no longer
            // pays a bill on its own, so it must not read like available credit.
            $spendable = !$advance->isClosed() && !$advance->isReversed() ? $left : 0.0;

            $groups[$sid]['advances'][] = [
                'advance' => $advance,
                'left' => $left,
                'used' => $used,
            ];
            $groups[$sid]['received'] += $received;
            $groups[$sid]['used'] += $used;
            $groups[$sid]['left'] += $spendable;

            $totalPaid += $received;
            $totalLeft += $spendable;
        }

        usort($groups, static fn (array $a, array $b): int => strcasecmp(
            $a['student']->getFullName() ?? '',
            $b['student']->getFullName() ?? ''
        ));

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
            'groups' => $groups,
            'advanceCount' => count($advances),
            'deleted' => $this->deletedAdvances($em),
            'totalPaid' => $totalPaid,
            'totalLeft' => $totalLeft,
            'methods' => StudentAdvance::METHODS,
            'search' => $search,
            'filter' => $filter,
            'found' => $this->searchStudents($em, $search),
            'student' => $student,
            'outstanding' => $outstanding,
            'outstandingTotal' => $outstandingTotal,
            'initialTab' => $this->initialTab($request, $student, $groups, $search, $filter),
        ]);
    }

    /** Advances that were deleted, newest deletion first — the audit log. */
    private function deletedAdvances(EntityManagerInterface $em): array
    {
        return $em->createQueryBuilder()
            ->select('a', 's')
            ->from(StudentAdvance::class, 'a')
            ->join('a.student', 's')
            ->andWhere('a.deletedAt IS NOT NULL')
            ->orderBy('a.deletedAt', 'DESC')
            ->setMaxResults(50)
            ->getQuery()
            ->getResult();
    }

    /**
     * The advances on file, narrowed by one box: pupil, admission number,
     * advance code, payment code, invoice number, or how it was paid.
     */
    private function registerQuery(EntityManagerInterface $em, string $filter): QueryBuilder
    {
        $qb = $em->createQueryBuilder()
            ->select('DISTINCT a')
            ->from(StudentAdvance::class, 'a')
            ->join('a.student', 's')
            ->leftJoin(Payment::class, 'p', 'WITH', 'p.advance = a')
            ->leftJoin('p.invoice', 'i')
            // A deleted advance was entered by mistake: it is not an advance on
            // file any more. It lives in the deletion log instead.
            ->andWhere('a.deletedAt IS NULL')
            ->orderBy('a.id', 'DESC');

        $fields = [
            'LOWER(s.firstName)',
            'LOWER(s.lastName)',
            "LOWER(COALESCE(s.admissionNumber, ''))",
            "LOWER(COALESCE(a.reference, ''))",
            "LOWER(COALESCE(a.method, ''))",
            "LOWER(COALESCE(p.referenceCode, ''))",
            "LOWER(COALESCE(i.invoiceNumber, ''))",
            "LOWER(COALESCE(a.remark, ''))",
            "LOWER(COALESCE(a.coversNote, ''))",
        ];

        // Every word must match somewhere, so "aisha bello" works even though
        // the names live in two columns.
        $terms = preg_split('/\s+/', mb_strtolower(trim($filter)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($terms as $index => $term) {
            $param = 'f' . $index;
            $clauses = array_map(
                static fn (string $field): string => $field . ' LIKE :' . $param,
                $fields
            );

            $qb->andWhere('(' . implode(' OR ', $clauses) . ')')
                ->setParameter($param, '%' . $term . '%');
        }

        return $qb;
    }

    /**
     * Which tab opens.
     *
     * A pupil is selected → the form (they came here to record). A search term
     * only exists on the form, so a search never drops the bursar on the
     * register. A register filter or an empty register opens the register.
     *
     * @param array<int, array<string, mixed>> $groups
     */
    private function initialTab(Request $request, ?Student $student, array $groups, string $search = '', string $filter = ''): string
    {
        $tab = (string) $request->query->get('tab', '');

        if (in_array($tab, ['form', 'list'], true)) {
            return $tab;
        }

        if ($filter !== '' || $search !== '' || $student instanceof Student) {
            return $filter !== '' ? 'list' : 'form';
        }

        return $groups === [] ? 'form' : 'list';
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

        /*
         * An advance is cash the school has already banked, so it carries the
         * same evidence as any payment. Required here in the controller, not
         * only in the form: a file input is trivially removed.
         */
        $proof = $request->files->get('proof');
        if ($proof === null) {
            $this->addFlash('error', 'Attach proof of payment — a teller slip, POS printout or the signed cash acknowledgement.');

            return $this->redirectToRoute('app_tenant_advance_index', ['student' => $student->getId()]);
        }

        $allowed = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];
        $extension = strtolower($proof->guessExtension() ?? $proof->getClientOriginalExtension());

        if (!in_array($extension, $allowed, true)) {
            $this->addFlash('error', 'Proof must be a JPG, PNG, WEBP or PDF file.');

            return $this->redirectToRoute('app_tenant_advance_index', ['student' => $student->getId()]);
        }

        $proofFilename = 'advance-' . uniqid() . '.' . $extension;

        try {
            $proof->move($this->getParameter('proofs_directory'), $proofFilename);
        } catch (\Exception) {
            $this->addFlash('error', 'Could not save the proof file. Please try again.');

            return $this->redirectToRoute('app_tenant_advance_index', ['student' => $student->getId()]);
        }

        $advance = (new StudentAdvance())
            ->setStudent($student)
            ->setAmount(number_format($amount, 2, '.', ''))
            ->setReference($this->advances->nextReference())
            ->setMethod((string) $request->request->get('method', StudentAdvance::METHOD_CASH))
            ->setReceivedOn($received)
            ->setCoversNote($this->clean($request->request->get('covers_note')))
            ->setRemark($this->clean($request->request->get('remark')))
            ->setCreatedBy($this->getUser()?->getUserIdentifier())
            ->setProofFilename($proofFilename)
            ->setProofUploadedAt(new \DateTimeImmutable())
            ->setProofUploadedBy($this->getUser()?->getUserIdentifier());

        $em->persist($advance);
        $em->flush();

        /*
         * Point the bursar at the place the credit is actually applied. This
         * screen records money; the payment terminal draws it and issues the
         * receipt. One action, one receipt, one audit trail.
         */
        $existing = $this->advances->outstandingInvoices($student);
        $existingTotal = 0.0;
        foreach ($existing as $invoice) {
            $existingTotal += $invoice->getBalanceDue();
        }

        $this->addFlash('success', sprintf(
            $existingTotal > 0.005
                ? 'Advance %s recorded for %s — ₦%s. ₦%s is outstanding: apply it at the payment terminal, where the receipt is issued.'
                : 'Advance %s recorded for %s — ₦%s. Anything billed later will be paid from it automatically.',
            $advance->getReference(),
            $student->getFullName(),
            number_format($amount, 2),
            number_format($existingTotal, 2)
        ));

        return $this->redirectToRoute('app_tenant_advance_index', [
            'student' => $student->getId(),
            'tab' => 'list',
        ]);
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

    /** A pupil's advance ledger: every credit in and debit out, with the balance. */
    #[Route('/student/{id}', name: 'app_tenant_advance_ledger', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function ledger(Student $student): Response
    {
        $ledger = $this->advances->ledger($student);

        return $this->render('tenant/finance/advance/ledger.html.twig', [
            'student' => $student,
            'entries' => $ledger['entries'],
            'credits' => $ledger['credits'],
            'debits' => $ledger['debits'],
            'balance' => $ledger['balance'],
        ]);
    }

    /**
     * Remove an advance that was entered by mistake.
     *
     * Unlike a reversal — which keeps the entry and posts a contra movement that
     * lands in the cashbook — deleting takes the row out of every balance and
     * out of the day book, and logs who deleted it, when and why.
     */
    #[Route('/{id}/delete', name: 'app_tenant_advance_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_TENANT_SUPER_ADMIN')]
    public function delete(StudentAdvance $advance, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('advance_delete_' . $advance->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid token.');
        }

        $result = $this->advances->delete(
            $advance,
            (string) $request->request->get('reason', ''),
            $this->getUser()?->getUserIdentifier() ?? 'system'
        );

        if (!$result['ok']) {
            $this->addFlash('error', (string) $result['error']);
        } else {
            $this->addFlash('success', sprintf(
                'Advance %s deleted — it is out of the balances and the cashbook. The deletion is logged with your reason.',
                $advance->getReference()
            ));
        }

        return $this->redirectToRoute('app_tenant_advance_show', ['id' => $advance->getId()]);
    }

    /** Undo an advance receipt whose money never should have been recorded. */
    #[Route('/{id}/reverse', name: 'app_tenant_advance_reverse', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_TENANT_SUPER_ADMIN')]
    public function reverse(StudentAdvance $advance, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('advance_reverse_' . $advance->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid token.');
        }

        $result = $this->advances->reverse(
            $advance,
            (string) $request->request->get('reason', ''),
            $this->getUser()?->getUserIdentifier() ?? 'system'
        );

        if (!$result['ok']) {
            $this->addFlash('error', (string) $result['error']);
        } else {
            $this->addFlash('success', sprintf(
                'Advance %s reversed — the credit it created can no longer be spent, and the record stays on file with your reason.',
                $advance->getReference()
            ));
        }

        return $this->redirectToRoute('app_tenant_advance_show', ['id' => $advance->getId()]);
    }

    /** Everything drawn against one advance — the paper trail. */
    #[Route('/{id}', name: 'app_tenant_advance_show', methods: ['GET'])]
    public function show(StudentAdvance $advance, EntityManagerInterface $em): Response
    {
        $draws = $em->getRepository(Payment::class)->findBy(
            ['advance' => $advance],
            ['id' => 'ASC']
        );

        $drawnConfirmed = 0.0;
        foreach ($draws as $draw) {
            if ($draw->getStatus() === Payment::STATUS_CONFIRMED) {
                $drawnConfirmed += (float) $draw->getAmount();
            }
        }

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
            'drawnConfirmed' => $drawnConfirmed,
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
