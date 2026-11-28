<?php

namespace App\Controller\Tenant;

use App\Entity\Tenant\RefundRequest;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Refunds owed to families after an ONLINE payment was reversed.
 *
 * The money is already in the school's account, and a gateway refund can take
 * days to reach a parent. For now the school pays by bank transfer: this list is
 * the queue — admin approves, management transfers, the bursar records the
 * reference. Cash/POS reversals at the desk never appear here.
 */
#[Route('/finance/refunds')]
#[IsGranted('ROLE_BURSAR')]
final class RefundController extends AbstractController
{
    #[Route('', name: 'app_tenant_refund_index', methods: ['GET'])]
    public function index(Request $request, EntityManagerInterface $em): Response
    {
        $status = strtoupper(trim((string) $request->query->get('status', '')));

        $qb = $em->getRepository(RefundRequest::class)->createQueryBuilder('r')
            ->leftJoin('r.payment', 'p')->addSelect('p')
            ->leftJoin('p.invoice', 'i')->addSelect('i')
            ->leftJoin('i.student', 's')->addSelect('s')
            ->orderBy('r.id', 'DESC');

        if (in_array($status, array_keys(RefundRequest::STATUSES), true)) {
            $qb->andWhere('r.status = :status')->setParameter('status', $status);
        } else {
            // Default: what still needs work (approve or pay).
            $qb->andWhere('r.status IN (:open)')->setParameter('open', [
                RefundRequest::STATUS_PENDING,
                RefundRequest::STATUS_APPROVED,
            ]);
        }

        $openTotal = (float) $em->getRepository(RefundRequest::class)->createQueryBuilder('r')
            ->select('COALESCE(SUM(r.amount), 0)')
            ->andWhere('r.status IN (:open)')
            ->setParameter('open', [RefundRequest::STATUS_PENDING, RefundRequest::STATUS_APPROVED])
            ->getQuery()
            ->getSingleScalarResult();

        return $this->render('tenant/finance/refund/index.html.twig', [
            'refunds' => $qb->getQuery()->getResult(),
            'status' => in_array($status, array_keys(RefundRequest::STATUSES), true) ? $status : '',
            'statuses' => RefundRequest::STATUSES,
            'openTotal' => $openTotal,
        ]);
    }

    /** The principal/admin says yes; the payout is still to be made by hand. */
    #[Route('/{id}/approve', name: 'app_tenant_refund_approve', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function approve(RefundRequest $refund, Request $request, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('refund_approve_' . $refund->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid security token.');
        }

        if (!$refund->approve($this->actor())) {
            $this->addFlash('error', 'Only a refund awaiting approval can be approved.');
        } else {
            $em->flush();
            $this->addFlash('success', sprintf('Refund of ₦%s approved — pay the parent, then record the transfer.', number_format((float) $refund->getAmount(), 2)));
        }

        return $this->redirectToRoute('app_tenant_refund_index');
    }

    /** Management transferred the money; record the bank reference. */
    #[Route('/{id}/paid', name: 'app_tenant_refund_paid', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function paid(RefundRequest $refund, Request $request, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('refund_paid_' . $refund->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid security token.');
        }

        $reference = (string) $request->request->get('transfer_reference', '');

        if (!$refund->markPaid($this->actor(), $reference)) {
            $this->addFlash('error', 'Approve the refund first, and give the bank transfer reference.');
        } else {
            $em->flush();
            $this->addFlash('success', sprintf('Refund of ₦%s marked paid (ref %s).', number_format((float) $refund->getAmount(), 2), $refund->getTransferReference()));
        }

        return $this->redirectToRoute('app_tenant_refund_index');
    }

    #[Route('/{id}/reject', name: 'app_tenant_refund_reject', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function reject(RefundRequest $refund, Request $request, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('refund_reject_' . $refund->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid security token.');
        }

        if (!$refund->reject($this->actor(), (string) $request->request->get('reason', ''))) {
            $this->addFlash('error', 'Give the reason for rejecting this refund.');
        } else {
            $em->flush();
            $this->addFlash('success', 'Refund rejected. The reason is kept on the record.');
        }

        return $this->redirectToRoute('app_tenant_refund_index');
    }

    private function actor(): string
    {
        return $this->getUser()?->getUserIdentifier() ?? 'system';
    }
}
