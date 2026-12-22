<?php

namespace App\Controller\Tenant;

use App\Entity\Tenant\FeeStructure;
use App\Entity\Tenant\SchoolEvent;
use App\Entity\Tenant\Session;
use App\Entity\Tenant\Term;
use App\Form\SessionType;
use App\Form\TermType;
use App\Service\Finance\TermRolloverService;
use App\Service\SchoolLife\SchoolCalendar;
use App\Service\Tenant\TermDeletionService;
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
    public function index(EntityManagerInterface $entityManager, TermRolloverService $rollover, SchoolCalendar $calendar, TermDeletionService $deletion): Response
    {
        $sessions = $entityManager->getRepository(Session::class)->findAll();
        $activeTerm = $entityManager->getRepository(Term::class)->findOneBy(['isActive' => true]);

        $holidaysByTerm = [];
        $deletableTerms = [];

        foreach ($sessions as $session) {
            foreach ($session->getTerms() as $term) {
                $holidaysByTerm[(int) $term->getId()] = $calendar->holidaysInTerm($term);

                // Offer Delete only where the term can actually be deleted: a term
                // with a confirmed payment or school records keeps the button
                // hidden, rather than showing it and refusing the click.
                $deletableTerms[(int) $term->getId()] = !$term->isActive() && $deletion->blockers($term) === [];
            }
        }

        return $this->render('tenant/academic/index.html.twig', [
            'sessions' => $sessions,
            'activeTerm' => $activeTerm,
            'holidaysByTerm' => $holidaysByTerm,
            'deletableTerms' => $deletableTerms,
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
    public function newTerm(Request $request, Session $session, EntityManagerInterface $em, TermRolloverService $rollover): Response
    {
        $term = new Term();
        $term->setSession($session);
        
        $form = $this->createForm(TermType::class, $term);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $previousActive = $em->getRepository(Term::class)->findOneBy(['isActive' => true]);
            $carryStaff = $term->isActive() && $request->request->getBoolean('carry_staff');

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

            if ($carryStaff && $previousActive instanceof Term) {
                $copied = $rollover->carryStaff($previousActive, $term);
                $em->flush();

                $this->addFlash('info', sprintf(
                    'Carried over from %s: %d subject assignment%s and %d form teacher%s.',
                    $previousActive->getName(),
                    $copied['subject'],
                    $copied['subject'] === 1 ? '' : 's',
                    $copied['form'],
                    $copied['form'] === 1 ? '' : 's'
                ));
            }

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
    public function editTerm(Request $request, Term $term, EntityManagerInterface $em, TermDeletionService $deletion): Response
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

        // The edit screen explains whether — and how — this term can be deleted.
        // Only the first three blocking payments are loaded here; the rest live
        // on the term's payments page so a busy term cannot slow the edit form.
        $blockers = $deletion->blockers($term);
        $blockingPayments = [];
        $blockingPaymentCount = 0;

        foreach ($blockers as $blocker) {
            if ($blocker['code'] === 'payments') {
                $blockingPayments = $deletion->blockingPayments($term, 3);
                $blockingPaymentCount = $deletion->confirmedPaymentCount($term);
                break;
            }
        }

        return $this->render('tenant/academic/new_term.html.twig', [
            'form' => $form,
            'session' => $term->getSession(),
            'term' => $term,
            'blockers' => $blockers,
            'blockingPayments' => $blockingPayments,
            'blockingPaymentCount' => $blockingPaymentCount,
            'canDelete' => $blockers === [],
        ]);
    }

    /**
     * Every confirmed payment on this term's bills, paginated.
     *
     * Linked from the “More” button on the term edit screen: reversing these
     * payments is what makes the term deletable, and a busy term can have
     * hundreds — they are paged here rather than loaded into the form.
     */
    #[Route('/term/{id}/payments', name: 'app_tenant_term_payments', methods: ['GET'])]
    public function termPayments(Term $term, Request $request, TermDeletionService $deletion): Response
    {
        $perPage = 25;
        $total = $deletion->confirmedPaymentCount($term);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min((int) $request->query->get('page', 1), $pages));

        return $this->render('tenant/academic/term_payments.html.twig', [
            'term' => $term,
            'payments' => $deletion->blockingPayments($term, $perPage, ($page - 1) * $perPage),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ]);
    }

    /** Add a custom holiday/closure range to the school calendar for a term. */
    #[Route('/term/{id}/holiday', name: 'app_tenant_term_holiday_add', methods: ['POST'])]
    public function addHoliday(Term $term, Request $request, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('term_holiday_' . $term->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'That form expired. Please try again.');

            return $this->redirectToRoute('app_tenant_academic_index');
        }

        $start = $this->parseDate((string) $request->request->get('start_date'));
        $end = $this->parseDate((string) $request->request->get('end_date')) ?? $start;

        if ($start === null || $end === null || $end < $start) {
            $this->addFlash('error', 'Give a valid holiday start and end date (end cannot be before start).');

            return $this->redirectToRoute('app_tenant_academic_index');
        }

        $title = trim((string) $request->request->get('title')) ?: 'Holiday';
        $event = (new SchoolEvent())
            ->setTitle($title)
            ->setType('Holiday')
            ->setStartDate(\DateTime::createFromImmutable($start))
            ->setEndDate(\DateTime::createFromImmutable($end));

        $em->persist($event);
        $em->flush();

        $this->addFlash('success', sprintf('%s added as a holiday (%s to %s).', $title, $start->format('j M Y'), $end->format('j M Y')));

        return $this->redirectToRoute('app_tenant_academic_index');
    }

    /** Remove a custom holiday/closure from the school calendar. */
    #[Route('/holiday/{id}/delete', name: 'app_tenant_term_holiday_delete', methods: ['POST'])]
    public function deleteHoliday(SchoolEvent $event, Request $request, EntityManagerInterface $em): Response
    {
        if ($this->isCsrfTokenValid('term_holiday_delete_' . $event->getId(), (string) $request->request->get('_token'))) {
            $haystack = ($event->getType() ?? '') . ' ' . ($event->getTitle() ?? '');
            if (preg_match('/holiday|break|vacation|mid[- ]?term|public\s+holiday/i', $haystack)) {
                $em->remove($event);
                $em->flush();
                $this->addFlash('success', 'Holiday removed.');
            }
        }

        return $this->redirectToRoute('app_tenant_academic_index');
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
        $candidates = $rollover->candidateTerms($source);

        // The page leads with the decision, so it needs the term that is
        // already selected and whether that term has fees of its own.
        $selected = null;
        $wanted = (int) $request->query->get('target', 0);
        foreach ($candidates as $candidate) {
            if ($candidate->getId() === $wanted) {
                $selected = $candidate;
                break;
            }
        }
        $selected ??= $candidates[0] ?? null;

        $targetHasFees = $selected !== null
            && $em->getRepository(FeeStructure::class)->findBy(['term' => $selected], [], 1) !== [];

        // A term is usually about three months. Pre-fill both dates so the
        // happy path needs no typing; the bursar can still change either one.
        $suggestedStart = $source->getResumptionDate() ?? new \DateTimeImmutable('today');

        return $this->render('tenant/academic/rollover.html.twig', [
            'source' => $source,
            'candidates' => $candidates,
            'selected' => $selected,
            'targetHasFees' => $targetHasFees,
            'preview' => $rollover->preview($source, $increase),
            'increase' => $increase,
            'staffCounts' => $rollover->staffCounts($source),
            'suggestedTermName' => $rollover->suggestNextTermName($source),
            'suggestedSessionName' => $rollover->suggestedSessionName($source),
            'suggestedStart' => $suggestedStart->format('Y-m-d'),
            'suggestedEnd' => $suggestedStart->modify('+90 days')->format('Y-m-d'),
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
        $carryStaff = $request->request->getBoolean('carry_staff');
        $increase = max(0.0, min(100.0, (float) $request->request->get('increase', 0)));

        $copied = null;
        if ($copy) {
            $copied = $rollover->copySchedule($source, $target, $increase, $replace);
            $em->flush();
        }

        $staffCopied = null;
        if ($carryStaff) {
            $staffCopied = $rollover->carryStaff($source, $target);
            $em->flush();
        }

        if ($activate) {
            $rollover->activate($target);
        }

        // Billing is a separate money decision and now happens on the next
        // screen. As checkbox #4 among calendar settings it looked optional in
        // a way that it is not.
        $request->getSession()->set('rollover_result', [
            'targetId' => $target->getId(),
            'targetName' => $target->getName(),
            'sourceName' => $source->getName(),
            'activate' => $activate,
            'increase' => $increase,
            'copied' => $copied,
            'staff' => $staffCopied,
        ]);

        return $this->redirectToRoute('app_tenant_academic_rollover_done', ['id' => $target->getId()]);
    }

    /**
     * The result screen: what changed, then the one optional next step.
     */
    #[Route('/term/{id}/rollover/done', name: 'app_tenant_academic_rollover_done', methods: ['GET'])]
    public function rolloverDone(Term $term, Request $request, EntityManagerInterface $em, TermRolloverService $rollover): Response
    {
        $session = $request->getSession();
        $result = $session->get('rollover_result');

        if (!is_array($result) || ($result['targetId'] ?? null) !== $term->getId()) {
            $this->addFlash('error', 'That rollover has already been completed.');

            return $this->redirectToRoute('app_tenant_academic_index');
        }

        $session->remove('rollover_result');

        $enrolled = $rollover->billableCount($term);
        $targetHasFees = $em->getRepository(FeeStructure::class)->findBy(['term' => $term], [], 1) !== [];

        return $this->render('tenant/academic/rollover_done.html.twig', [
            'term' => $term,
            'result' => $result,
            'enrolled' => $enrolled,
            'targetHasFees' => $targetHasFees,
            'arrears' => $rollover->arrearsBefore($term),
        ]);
    }

    /** Bill the roll for a term whose schedule is ready. */
    #[Route('/term/{id}/bill', name: 'app_tenant_academic_bill', methods: ['POST'])]
    public function bill(Term $term, Request $request, EntityManagerInterface $em, TermRolloverService $rollover): Response
    {
        if (!$this->isCsrfTokenValid('term_bill_' . $term->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'That form expired. Reload the page and try again.');

            return $this->redirectToRoute('app_tenant_academic_index');
        }

        if ($em->getRepository(FeeStructure::class)->findBy(['term' => $term], [], 1) === []) {
            $this->addFlash('error', sprintf('%s has no fees yet — set the schedule first.', $term->getName()));

            return $this->redirectToRoute('app_tenant_academic_index');
        }

        $billed = $rollover->billAll($term);

        $parts = [sprintf(
            '%d invoice%s generated (₦%s) for %s.',
            $billed['generated'],
            $billed['generated'] === 1 ? '' : 's',
            number_format($billed['total'], 2),
            $term->getName()
        )];

        if ($billed['existing'] > 0) {
            $parts[] = sprintf('%d already had a bill.', $billed['existing']);
        }
        if ($billed['noFees'] > 0) {
            $parts[] = sprintf('%d had no fees for their class.', $billed['noFees']);
        }
        if ($billed['noClass'] > 0) {
            $parts[] = sprintf('%d had no class for the session.', $billed['noClass']);
        }
        if (($billed['markedReturning'] ?? 0) > 0) {
            $parts[] = sprintf(
                '%d %s moved from New intake to Returning.',
                $billed['markedReturning'],
                $billed['markedReturning'] === 1 ? 'pupil' : 'pupils'
            );
        }

        $this->addFlash('success', implode(' ', $parts));

        return $this->redirectToRoute('app_tenant_academic_index');
    }

    /**
     * Delete a term created in error.
     *
     * Refused when the term is active, has a confirmed payment, or carries
     * pupil records. Otherwise its invoices, fee schedule and teacher
     * assignments are removed with it. See TermDeletionService.
     */
    #[Route('/term/{id}/delete', name: 'app_tenant_term_delete', methods: ['GET', 'POST'])]
    public function deleteTerm(Term $term, Request $request, TermDeletionService $deletion): Response
    {
        $blockers = $deletion->blockers($term);
        $summary = $deletion->summary($term);

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('term_delete_' . $term->getId(), (string) $request->request->get('_token'))) {
                $this->addFlash('error', 'That form expired. Please try again.');

                return $this->redirectToRoute('app_tenant_term_delete', ['id' => $term->getId()]);
            }

            if ($blockers !== []) {
                $this->addFlash('error', $blockers[0]['message']);

                return $this->redirectToRoute('app_tenant_term_delete', ['id' => $term->getId()]);
            }

            $name = (string) $term->getName();

            try {
                $deleted = $deletion->delete($term, $this->getUser()?->getUserIdentifier() ?? 'unknown');
            } catch (\DomainException $e) {
                $this->addFlash('error', $e->getMessage());

                return $this->redirectToRoute('app_tenant_academic_index');
            }

            $this->addFlash('success', sprintf(
                '%s deleted — %d invoice%s, %d fee row%s and its teacher assignments were removed. Pupils and their records are untouched.',
                $name,
                $deleted['invoices'],
                $deleted['invoices'] === 1 ? '' : 's',
                $deleted['feeRows'],
                $deleted['feeRows'] === 1 ? '' : 's'
            ));

            return $this->redirectToRoute('app_tenant_academic_index');
        }

        return $this->render('tenant/academic/term_delete.html.twig', [
            'term' => $term,
            'blockers' => $blockers,
            'summary' => $summary,
        ]);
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

        if (!$rollover->isLaterTerm($target, $source)) {
            throw new \InvalidArgumentException(sprintf(
                '%s is not after %s — choose the term that comes next, not an earlier one.',
                $target->getName(),
                $source->getName()
            ));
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