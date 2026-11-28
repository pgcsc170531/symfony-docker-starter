<?php

namespace App\Controller\Tenant;

use App\Entity\Tenant\FeeStructure;
use App\Entity\Tenant\Session;
use App\Entity\Tenant\Term;
use App\Form\SessionType;
use App\Form\TermType;
use App\Service\Finance\TermRolloverService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/academic')]
#[IsGranted('ROLE_ADMIN')]
class AcademicController extends AbstractController
{
    #[Route('/', name: 'app_tenant_academic_index', methods: ['GET'])]
    public function index(EntityManagerInterface $entityManager, TermRolloverService $rollover): Response
    {
        $sessions = $entityManager->getRepository(Session::class)->findAll();
        $activeTerm = $entityManager->getRepository(Term::class)->findOneBy(['isActive' => true]);

        return $this->render('tenant/academic/index.html.twig', [
            'sessions' => $sessions,
            'activeTerm' => $activeTerm,
            'rolloverNotice' => $rollover->notice($activeTerm),
        ]);
    }

    #[Route('/session/new', name: 'app_tenant_session_new', methods: ['GET', 'POST'])]
    public function newSession(Request $request, EntityManagerInterface $em): Response
    {
        $session = new Session();
        $form = $this->createForm(SessionType::class, $session);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // If this new session is active, turn off all others
            if ($session->isActive()) {
                $this->deactivateAll($em, Session::class);
            }

            $em->persist($session);
            $em->flush();

            $this->addFlash('success', 'Session created successfully!');
            return $this->redirectToRoute('app_tenant_academic_index');
        }

        return $this->render('tenant/academic/new_session.html.twig', [
            'form' => $form,
        ]);
    }

    #[Route('/session/{id}/term/new', name: 'app_tenant_term_new', methods: ['GET', 'POST'])]
    public function newTerm(Request $request, Session $session, EntityManagerInterface $em): Response
    {
        $term = new Term();
        $term->setSession($session);
        
        $form = $this->createForm(TermType::class, $term);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($term->isActive()) {
                // Deactivate other terms
                $this->deactivateAll($em, Term::class);
                
                // Ensure parent session is active too
                $session->setIsActive(true);
                // We need to deactivate other SESSIONS manually here if we switch session
                $this->deactivateAll($em, Session::class, $session->getId());
            }

            $em->persist($term);
            $em->flush();

            $this->addFlash('success', 'Term added successfully!');
            return $this->redirectToRoute('app_tenant_academic_index');
        }

        return $this->render('tenant/academic/new_term.html.twig', [
            'form' => $form,
            'session' => $session
        ]);
    }

    /**
     * Edit a term.
     *
     * Exists because the dates on a term are not always known when it is created:
     * the resumption day in particular is usually decided late in the holidays, and
     * the report card prints it. Without this, a school could only ever print
     * "to be announced".
     */
    #[Route('/term/{id}/edit', name: 'app_tenant_term_edit', methods: ['GET', 'POST'])]
    public function editTerm(Request $request, Term $term, EntityManagerInterface $em): Response
    {
        $form = $this->createForm(TermType::class, $term);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($term->isActive()) {
                $this->deactivateAll($em, Term::class, $term->getId());
                $term->getSession()?->setIsActive(true);
                $this->deactivateAll($em, Session::class, $term->getSession()?->getId());
            }

            $em->flush();

            $this->addFlash('success', 'Term updated.');

            return $this->redirectToRoute('app_tenant_academic_index');
        }

        return $this->render('tenant/academic/new_term.html.twig', [
            'form' => $form,
            'session' => $term->getSession(),
            'term' => $term,
        ]);
    }

    /**
     * Start the next term.
     *
     * A new term has an EMPTY fee schedule and no invoices, so the wizard does
     * the three things the bursary would otherwise do by hand: create/choose the
     * term, copy the previous term's schedule, and bill the roll. Every step is
     * a tick on the same screen, and the schedule copy is previewed first.
     */
    #[Route('/term/{id}/rollover', name: 'app_tenant_academic_rollover', methods: ['GET', 'POST'])]
    public function rollover(
        Term $source,
        Request $request,
        EntityManagerInterface $em,
        TermRolloverService $rollover,
    ): Response {
        if ($request->isMethod('POST')) {
            return $this->startNextTerm($source, $request, $em, $rollover);
        }

        // The preview is server-rendered so what you see is what will be
        // written. The percentage is re-applied live in the browser as the
        // bursar types, using the same rounding the service uses.
        $increase = max(0.0, min(100.0, (float) $request->query->get('increase', 0)));

        return $this->render('tenant/academic/rollover.html.twig', [
            'source' => $source,
            'candidates' => $rollover->candidateTerms($source),
            'preview' => $rollover->preview($source, $increase),
            'increase' => $increase,
            'suggestedTermName' => $rollover->suggestNextTermName($source),
            'suggestedSessionName' => $rollover->suggestedSessionName($source),
        ]);
    }

    private function startNextTerm(
        Term $source,
        Request $request,
        EntityManagerInterface $em,
        TermRolloverService $rollover,
    ): Response {
        $rolloverUrl = $this->generateUrl('app_tenant_academic_rollover', ['id' => $source->getId()]);

        if (!$this->isCsrfTokenValid('term_rollover_' . $source->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'That form expired. Reload the page and try again.');

            return $this->redirect($rolloverUrl);
        }

        try {
            $target = $this->resolveTargetTerm($source, $request, $em);
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirect($rolloverUrl);
        }

        $activate = $request->request->getBoolean('activate');
        $copy = $request->request->getBoolean('copy_schedule');
        $replace = $request->request->getBoolean('replace_schedule');
        $bill = $request->request->getBoolean('generate_invoices');
        $increase = max(0.0, min(100.0, (float) $request->request->get('increase', 0)));

        $copied = null;
        if ($copy) {
            $copied = $rollover->copySchedule($source, $target, $increase, $replace);
            $em->flush();
        }

        // Billing needs a schedule ON the target term. Checked after the copy,
        // so a source term with no fees is reported here instead of every pupil
        // coming back as "no fees" and the button looking broken.
        if ($bill && $em->getRepository(FeeStructure::class)->findBy(['term' => $target], [], 1) === []) {
            $this->addFlash('error', sprintf(
                'Set or copy the fee schedule first — %s has no fees yet.',
                $target->getName()
            ));

            return $this->redirect($rolloverUrl);
        }

        if ($activate) {
            $rollover->activate($target);
        }

        $billed = $bill ? $rollover->billAll($target) : null;

        $parts = [sprintf('%s is ready.', $target->getName())];

        if ($activate) {
            $parts[] = 'It is now the active term.';
        }

        if ($copied !== null) {
            if ($copied['existing'] > 0) {
                $parts[] = sprintf(
                    '%d fee line%s already existed there — nothing was copied (tick "Replace" to overwrite).',
                    $copied['existing'],
                    $copied['existing'] === 1 ? '' : 's'
                );
            } else {
                $parts[] = sprintf(
                    '%d fee line%s copied%s.',
                    $copied['created'],
                    $copied['created'] === 1 ? '' : 's',
                    $increase > 0 ? sprintf(' with a %s%% increase', rtrim(rtrim(number_format($increase, 2, '.', ''), '0'), '.')) : ''
                );
            }
        }

        if ($billed !== null) {
            $parts[] = sprintf(
                '%d invoice%s generated (₦%s).',
                $billed['generated'],
                $billed['generated'] === 1 ? '' : 's',
                number_format($billed['total'], 2)
            );

            if ($billed['existing'] > 0) {
                $parts[] = sprintf('%d already had a bill.', $billed['existing']);
            }
            if ($billed['noFees'] > 0) {
                $parts[] = sprintf('%d had no fees for their class.', $billed['noFees']);
            }
            if ($billed['noClass'] > 0) {
                $parts[] = sprintf('%d had no class for the session.', $billed['noClass']);
            }
        }

        $this->addFlash(
            ($copied !== null && $copied['existing'] > 0) ? 'warning' : 'success',
            implode(' ', $parts)
        );

        return $this->redirectToRoute('app_tenant_academic_index');
    }

    /** Resolve the term to move into — an existing one, or one created here. */
    private function resolveTargetTerm(Term $source, Request $request, EntityManagerInterface $em): Term
    {
        if ($request->request->get('target_mode') === 'new') {
            $termName = trim((string) $request->request->get('new_term_name'));
            if ($termName === '') {
                throw new \InvalidArgumentException('Give the new term a name, e.g. Second Term.');
            }

            $sessionName = trim((string) $request->request->get('new_session_name'));
            $session = $sessionName !== ''
                ? $em->getRepository(Session::class)->findOneBy(['name' => $sessionName])
                : null;

            if (!$session instanceof Session) {
                $session = (new Session())
                    ->setName($sessionName !== '' ? $sessionName : 'New Session')
                    ->setIsActive(false);
                $em->persist($session);
            }

            $start = $this->parseDate((string) $request->request->get('new_start_date'));
            $end = $this->parseDate((string) $request->request->get('new_end_date'));

            if ($start === null || $end === null) {
                throw new \InvalidArgumentException('The new term needs a valid start and end date.');
            }

            if ($end < $start) {
                throw new \InvalidArgumentException('The new term cannot end before it starts.');
            }

            $term = (new Term())
                ->setName($termName)
                ->setSession($session)
                ->setStartDate($start)
                ->setEndDate($end);

            $resumption = $this->parseDate((string) $request->request->get('new_resumption_date'));
            if ($resumption !== null) {
                $term->setResumptionDate($resumption);
            }

            $em->persist($term);
            $em->flush();

            return $term;
        }

        $id = (int) $request->request->get('target_term_id');
        $target = $id > 0 ? $em->getRepository(Term::class)->find($id) : null;

        if (!$target instanceof Term) {
            throw new \InvalidArgumentException('Choose the term that comes next, or create it.');
        }

        if ($target->getId() === $source->getId()) {
            throw new \InvalidArgumentException('That is the term you are leaving. Choose the next one.');
        }

        return $target;
    }

    /** A strict `Y-m-d` parse — createFromFormat rolls 2026-02-30 into March. */
    private function parseDate(string $value): ?\DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date instanceof \DateTimeImmutable && $date->format('Y-m-d') === $value ? $date : null;
    }

    // UPDATED: Using SQL UPDATE is safer than looping through PHP objects
    private function deactivateAll(EntityManagerInterface $em, string $entityClass, ?int $excludeId = null): void
    {
        $qb = $em->createQueryBuilder();
        $query = $qb->update($entityClass, 'e')
            ->set('e.isActive', 'false'); // Set all to false

        if ($excludeId) {
            $query->where('e.id != :excludeId')
                  ->setParameter('excludeId', $excludeId);
        }

        $query->getQuery()->execute();
    }
}