<?php

namespace App\Controller\Tenant;

use App\Entity\Tenant\ClassSubject;
use App\Entity\Tenant\Student;
use App\Service\Subjects\PupilSubjects;
use App\Service\Wording\LearnerWording;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Who takes this subject in this arm.
 *
 * The class says the arm offers IRS; this screen says the pupil who takes CRK
 * does not. One row per pupil, ticked by default, unticked by the form teacher —
 * no groups, no "choose one of", just the tick the school asked for.
 *
 * The same screen also feeds the older elective mechanism: an elective class
 * subject is opt-in, so ticking a pupil there is what puts them on the sheet.
 */
#[Route('/class-subjects/{id}/pupils', name: 'app_tenant_class_subject_', requirements: ['id' => '\d+'])]
#[IsGranted('ROLE_ADMIN')]
final class ClassSubjectPupilsController extends AbstractController
{
    #[Route('', name: 'pupils', methods: ['GET', 'POST'])]
    public function pupils(
        ClassSubject $classSubject,
        Request $request,
        PupilSubjects $pupils,
        EntityManagerInterface $em,
        LearnerWording $wording,
    ): Response {
        $classroom = $classSubject->getClassroom();
        if ($classroom === null) {
            throw $this->createNotFoundException('That class subject has no class.');
        }

        /** @var list<Student> $roster */
        $roster = $pupils->roster($classroom);

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('subject_pupils_' . $classSubject->getId(), (string) $request->request->get('_token'))) {
                $this->addFlash('error', 'That form expired. Please try again.');

                return $this->redirectToRoute('app_tenant_class_subject_pupils', ['id' => $classSubject->getId()]);
            }

            $ticked = [];
            foreach ((array) $request->request->all()['takes'] as $id) {
                $ticked[(int) $id] = true;
            }

            $staff = $this->getUser()?->getStaff();
            $added = 0;
            $removed = 0;

            foreach ($roster as $student) {
                $wants = isset($ticked[(int) $student->getId()]);
                $has = $pupils->takes($student, $classSubject);

                if ($wants === $has) {
                    continue;
                }

                if ($wants) {
                    if ($classSubject->isElective()) {
                        $pupils->optIn($student, $classSubject);
                    }
                    $pupils->include($student, $classSubject);
                    ++$added;
                } else {
                    if ($classSubject->isElective()) {
                        $pupils->optOut($student, $classSubject);
                    } else {
                        $pupils->exempt($student, $classSubject, $staff);
                    }
                    ++$removed;
                }
            }

            $em->flush();

            // A nursery or primary school calls them pupils; everyone else calls
            // them students. One word, from LearnerWording, everywhere.
            $noun = $wording->singular();
            $nouns = $wording->plural();
            $subjectName = (string) $classSubject->getSubject()?->getName();

            $this->addFlash($added + $removed > 0 ? 'success' : 'info', match (true) {
                $added > 0 && $removed > 0 => sprintf(
                    '%d %s added and %d removed from %s.',
                    $added, $added === 1 ? $noun : $nouns, $removed, $subjectName
                ),
                $added > 0 => sprintf('%d %s added to %s.', $added, $added === 1 ? $noun : $nouns, $subjectName),
                $removed > 0 => sprintf(
                    '%d %s no longer %s %s.',
                    $removed, $removed === 1 ? $noun : $nouns, $removed === 1 ? 'takes' : 'take', $subjectName
                ),
                default => 'Nothing changed.',
            });

            return $this->redirectToRoute('app_tenant_class_subject_pupils', ['id' => $classSubject->getId()]);
        }

        $state = [];
        foreach ($roster as $student) {
            $state[(int) $student->getId()] = $pupils->takes($student, $classSubject);
        }

        // How many subjects each pupil takes in this class this session — the
        // denominator their average and report card use. Seeing the count beside
        // each name makes an exemption visible before it silently changes a result.
        $classSubjects = $em->getRepository(ClassSubject::class)->findBy([
            'classroom' => $classroom,
            'session' => $classSubject->getSession(),
        ]);
        $subjectCounts = [];
        foreach ($roster as $student) {
            $subjectCounts[(int) $student->getId()] = 0;
        }
        foreach ($classSubjects as $cs) {
            foreach (array_keys($pupils->takerIds($cs, $roster)) as $sid) {
                $subjectCounts[(int) $sid] = ($subjectCounts[(int) $sid] ?? 0) + 1;
            }
        }

        return $this->render('tenant/class_subject/pupils.html.twig', [
            'classSubject' => $classSubject,
            'classroom' => $classroom,
            'roster' => $roster,
            'state' => $state,
            'subjectCounts' => $subjectCounts,
            'classSubjectCount' => count($classSubjects),
            'takers' => count(array_filter($state)),
        ]);
    }

    /**
     * Convert a registered class subject between core and elective.
     *
     * A core subject is every pupil unless exempt; an elective is opt-in. When a
     * core subject becomes elective, every current taker is opted in first so
     * nobody silently disappears from the sheet. Elective → core needs nothing
     * more: the category wins and the old opt-in rows are ignored.
     */
    #[Route('/category', name: 'category', methods: ['POST'])]
    public function category(
        ClassSubject $classSubject,
        Request $request,
        PupilSubjects $pupils,
        EntityManagerInterface $em,
    ): Response {
        if (!$this->isCsrfTokenValid('subject_category_' . $classSubject->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'That form expired. Please try again.');

            return $this->redirectToRoute('app_tenant_class_subject_pupils', ['id' => $classSubject->getId()]);
        }

        $category = $request->request->get('category') === ClassSubject::CATEGORY_ELECTIVE
            ? ClassSubject::CATEGORY_ELECTIVE
            : ClassSubject::CATEGORY_CORE;

        if ($category === $classSubject->getCategory()) {
            $this->addFlash('info', 'That subject already has this category.');

            return $this->redirectToRoute('app_tenant_class_subject_pupils', ['id' => $classSubject->getId()]);
        }

        if ($category === ClassSubject::CATEGORY_ELECTIVE) {
            $classroom = $classSubject->getClassroom();
            $exempt = $pupils->exemptIdsFor($classSubject);
            foreach ($classroom ? $pupils->roster($classroom) : [] as $student) {
                if (!isset($exempt[(int) $student->getId()])) {
                    $pupils->optIn($student, $classSubject);
                }
            }
        }

        $classSubject->setCategory($category);
        $em->flush();

        $label = sprintf(
            '%s in %s is now %s.',
            $classSubject->getSubject()?->getName() ?? 'That subject',
            $classSubject->getClassroom()?->getName() ?? 'that class',
            $category
        );
        $this->addFlash('success', $label);

        return $this->redirectToRoute('app_tenant_class_subject_pupils', ['id' => $classSubject->getId()]);
    }
}
