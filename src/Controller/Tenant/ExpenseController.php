<?php

namespace App\Controller\Tenant;

use App\Entity\Tenant\Expense;
use App\Entity\Tenant\ExpenseCategory;
use App\Entity\Tenant\Term;
use App\Form\ExpenseCategoryType;
use App\Form\ExpenseType;
use App\Repository\Tenant\ExpenseRepository;
use App\Service\Fees\FeeReportService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/finance/expenses')]
#[IsGranted('ROLE_BURSAR')]
class ExpenseController extends AbstractController
{
    private const PER_PAGE = 50;

    #[Route('/', name: 'app_tenant_expense_index', methods: ['GET', 'POST'])]
    public function index(
        Request $request,
        EntityManagerInterface $em,
        ExpenseRepository $expenses,
        FeeReportService $reports,
    ): Response {
        // Three jobs, three tabs — the same pattern as the Scholarship Board and
        // the Advance register: record a cost, read the register, or manage the
        // categories (the sub-heads the income statement groups expenditure by).
        $tab = (string) $request->query->get('tab', 'form');
        if (!in_array($tab, ['form', 'list', 'categories'], true)) {
            $tab = 'form';
        }

        // ── Tab 1 — record an expense ──────────────────────────────────────
        $expense = new Expense();
        $form = $this->createForm(ExpenseType::class, $expense);

        // ── Tab 3 — add a category ─────────────────────────────────────────
        $category = new ExpenseCategory();
        $categoryForm = $this->createForm(ExpenseCategoryType::class, $category);

        if ($tab === 'categories') {
            $categoryForm->handleRequest($request);

            if ($categoryForm->isSubmitted() && $categoryForm->isValid()) {
                $em->persist($category);
                $em->flush();
                $this->addFlash('success', 'Category added!');

                return $this->redirectToRoute('app_tenant_expense_index', ['tab' => 'categories']);
            }
        } else {
            $form->handleRequest($request);

            if ($form->isSubmitted() && $form->isValid()) {
                $expense->setRecordedBy($this->getUser()?->getUserIdentifier());

                /** @var \Symfony\Component\HttpFoundation\File\File|null $receipt */
                $receipt = $form->get('receipt')->getData();
                if ($receipt) {
                    $allowed = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];
                    $ext = strtolower($receipt->guessExtension() ?? $receipt->getClientOriginalExtension());

                    if (!in_array($ext, $allowed, true)) {
                        $this->addFlash('error', 'Receipt must be a JPG, PNG, WEBP or PDF file.');

                        return $this->redirectToRoute('app_tenant_expense_index', ['tab' => 'form']);
                    }

                    $filename = 'expense-' . uniqid() . '.' . $ext;
                    try {
                        $receipt->move($this->getParameter('receipts_directory'), $filename);
                        $expense->setReceiptFilename($filename);
                    } catch (\Exception) {
                        $this->addFlash('error', 'Could not save the receipt. The expense was not recorded.');

                        return $this->redirectToRoute('app_tenant_expense_index', ['tab' => 'form']);
                    }
                }

                $em->persist($expense);
                $em->flush();
                $this->addFlash('success', 'Expense recorded successfully!');

                // Land on the register so the new row is visible in place.
                return $this->redirectToRoute('app_tenant_expense_index', ['tab' => 'list']);
            }

            if ($form->isSubmitted()) {
                // A failed save never lands on the list: the errors belong to the form.
                $tab = 'form';
            }
        }

        // ── Totals strip — all time / this month / this term ───────────────
        $today = new \DateTimeImmutable('today');
        $monthStart = $today->modify('first day of this month');
        $term = $em->getRepository(Term::class)->findOneBy(['isActive' => true]);
        $termFrom = $term?->getStartDate() ?? $monthStart;
        $termTo = $term?->getEndDate() ?? $today;

        $allTime = $reports->expenseRegisterTotals([]);
        $thisMonth = $reports->expenseRegisterTotals(['from' => $monthStart, 'to' => $today]);
        $thisTerm = $reports->expenseRegisterTotals(['from' => $termFrom, 'to' => $termTo]);

        // ── Tab 2 — the register, filtered ─────────────────────────────────
        $filters = [
            'q'        => mb_substr(trim((string) $request->query->get('q', '')), 0, 80),
            'category' => null,
            'from'     => $this->parseDate((string) $request->query->get('from', '')),
            'to'       => $this->parseDate((string) $request->query->get('to', '')),
        ];

        $categoryId = (int) $request->query->get('category', 0);
        if ($categoryId > 0) {
            $filters['category'] = $em->getRepository(ExpenseCategory::class)->find($categoryId);
        }

        $register = ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'perPage' => self::PER_PAGE];
        $listTotals = ['total' => 0.0, 'entries' => 0, 'byCategory' => []];

        if ($tab === 'list') {
            $page = max(1, (int) $request->query->get('page', 1));
            $register = $expenses->register($filters, $page, self::PER_PAGE);
            $listTotals = $expenses->totals($filters);
        }

        $categories = $em->getRepository(ExpenseCategory::class)->findBy([], ['name' => 'ASC']);

        return $this->render('tenant/expense/index.html.twig', [
            'tab'           => $tab,
            'form'          => $form->createView(),
            'categoryForm'  => $categoryForm->createView(),
            'filters'       => $filters,
            'categories'    => $categories,
            'categoryUsage' => $tab === 'categories' ? $expenses->usageByCategory() : [],
            'register'      => $register,
            'listTotals'    => $listTotals,
            'totals'        => [
                'allTime'  => $allTime,
                'month'    => $thisMonth,
                'term'     => $thisTerm,
                'termName' => $term?->getName(),
            ],
        ]);
    }

    /** A strict Y-m-d parse — createFromFormat rolls 2026-02-30 into March. */
    private function parseDate(string $value): ?\DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date instanceof \DateTimeImmutable && $date->format('Y-m-d') === $value ? $date : null;
    }

    /**
     * Delete a category that no expense uses.
     *
     * A category in use is kept: its expenses are the record, and deleting the
     * sub-head would orphan them. Re-assign first, then delete.
     */
    #[Route('/categories/{id}/delete', name: 'app_tenant_expense_category_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function deleteCategory(ExpenseCategory $category, Request $request, EntityManagerInterface $em, ExpenseRepository $expenses): Response
    {
        if (!$this->isCsrfTokenValid('expense_category_delete_' . $category->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'That form expired. Please try again.');

            return $this->redirectToRoute('app_tenant_expense_index', ['tab' => 'categories']);
        }

        $usage = $expenses->usageByCategory()[$category->getId() ?? 0] ?? ['expenses' => 0, 'total' => 0.0];
        $count = (int) $usage['expenses'];

        if ($count > 0) {
            $this->addFlash('error', sprintf(
                'Category "%s" is used by %d expense%s (₦%s). Reassign them before deleting it.',
                $category->getName(),
                $count,
                $count === 1 ? '' : 's',
                number_format((float) $usage['total'], 2)
            ));

            return $this->redirectToRoute('app_tenant_expense_index', ['tab' => 'categories']);
        }

        $name = (string) $category->getName();
        $em->remove($category);
        $em->flush();
        $this->addFlash('success', sprintf('Category "%s" deleted.', $name));

        return $this->redirectToRoute('app_tenant_expense_index', ['tab' => 'categories']);
    }

    /** The old standalone page is now the Categories tab. */
    #[Route('/categories', name: 'app_tenant_expense_category', methods: ['GET'])]
    public function categories(): Response
    {
        return $this->redirectToRoute('app_tenant_expense_index', ['tab' => 'categories']);
    }
}