<?php

namespace App\Controller\Tenant;

use App\Entity\Tenant\Application;
use App\Entity\Tenant\Classroom;
use App\Entity\Tenant\DiscountType;
use App\Entity\Tenant\Expense;
use App\Entity\Tenant\ExpenseCategory;
use App\Entity\Tenant\Invoice;
use App\Entity\Tenant\Payment;
use App\Entity\Tenant\School;
use App\Entity\Tenant\Student;
use App\Entity\Tenant\Term;
use App\Service\Fees\FeeReportPdfRenderer;
use App\Service\Fees\FeeReportService;
use App\Service\Fees\StudentStatementPdfRenderer;
use App\Service\Finance\IncomeStreamService;
use App\Service\Wording\LearnerWording;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The fee reporting section — Phase 1 of
 * docs/payments/FEES-REPORTING-DESIGN.md.
 *
 *   /finance/reports                 overview
 *   /finance/reports/collections     R1 daily cash book
 *   /finance/reports/income-stream   every receipt in a period (the bank's view)
 *   /finance/reports/classes         R2 billed vs collected per class
 *   /finance/reports/debtors         R3 families that still owe
 *   /finance/reports/statement/{id}  R4 one pupil's ledger
 *
 * Every figure comes from FeeReportService. Do not add money up in Twig.
 */
#[Route('/finance/reports')]
#[IsGranted(new Expression("is_granted('ROLE_BURSAR') or is_granted('ROLE_ADMIN')"))]
final class FeeReportController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly FeeReportService $reports,
        private readonly IncomeStreamService $stream,
        // A spreadsheet is read by the school, so its headings use the school's
        // own word: "Pupil" in a primary, "Student" in a secondary.
        private readonly LearnerWording $wording,
    ) {
    }

    #[Route('', name: 'app_tenant_report_fees', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $term = $this->currentTerm($request);

        return $this->render('tenant/report/fees/index.html.twig', [
            'term'   => $term,
            'terms'  => $this->terms(),
            'totals' => $term ? $this->reports->termTotals($term) : null,
        ]);
    }

    #[Route('/collections', name: 'app_tenant_report_collections', methods: ['GET'])]
    public function collections(Request $request): Response
    {
        $raw = trim((string) $request->query->get('date', ''));
        $date = $raw !== ''
            ? (\DateTimeImmutable::createFromFormat('!Y-m-d', $raw) ?: new \DateTimeImmutable('today'))
            : new \DateTimeImmutable('today');

        return $this->render('tenant/report/fees/collections.html.twig', [
            'date'     => $date,
            'totals'   => $this->reports->dailyCollections($date),
            'payments' => $this->reports->dailyPayments($date),
        ]);
    }

    #[Route('/classes', name: 'app_tenant_report_classes', methods: ['GET'])]
    public function classes(Request $request): Response
    {
        $term = $this->currentTerm($request);

        $unbilled = $term !== null
            ? $this->em->getRepository(Invoice::class)->pupilsWithoutInvoice($term)
            : [];

        return $this->render('tenant/report/fees/classes.html.twig', [
            'term'      => $term,
            'terms'     => $this->terms(),
            'rows'      => $term ? $this->reports->classCollection($term) : [],
            'totals'    => $term ? $this->reports->termTotals($term) : null,
            'unbilled'  => $unbilled,
        ]);
    }

    #[Route('/debtors', name: 'app_tenant_report_debtors', methods: ['GET'])]
    public function debtors(Request $request): Response
    {
        // "All terms" is its own mode, not an absent filter: an absent `term`
        // still means the active term everywhere else in this controller.
        $allTerms = $request->query->get('term') === 'all';
        $term = $allTerms ? null : $this->currentTerm($request);
        $classroom = $this->selectedClassroom($request);

        $families = ($allTerms || $term === null)
            ? $this->reports->guardianDebtorsAllTerms($classroom)
            : $this->reports->guardianDebtors($term, $classroom);

        return $this->render('tenant/report/fees/debtors.html.twig', [
            'term'       => $term,
            'allTerms'   => $allTerms,
            'terms'      => $this->terms(),
            'families'   => $families,
            'classrooms' => $this->em->getRepository(Classroom::class)->findBy([], ['name' => 'ASC']),
            'classroom'  => $classroom,
            'totalOwed'  => array_sum(array_column($families, 'outstanding')),
        ]);
    }

    /**
     * The reminder list as CSV — the bursar sends the messages, never the system.
     */
    #[Route('/debtors.csv', name: 'app_tenant_report_debtors_csv', methods: ['GET'])]
    public function debtorsCsv(Request $request): StreamedResponse
    {
        $allTerms = $request->query->get('term') === 'all';
        $term = $allTerms ? null : $this->currentTerm($request);
        $classroom = $this->selectedClassroom($request);
        $families = ($allTerms || $term === null)
            ? $this->reports->guardianDebtorsAllTerms($classroom)
            : $this->reports->guardianDebtors($term, $classroom);
        $period = $allTerms
            ? 'all outstanding terms'
            : ($term ? (($term->getSession()?->getName() ?? '') . ' · ' . $term->getName()) : '');

        $rows = array_map(static function (array $family) use ($period): array {
            $children = implode(', ', array_map(
                static fn (array $child): string => $child['pupil'] . ($child['class'] ? ' (' . $child['class'] . ')' : ''),
                $family['children']
            ));

            $message = sprintf(
                'Dear %s, our records show N%s outstanding for %s. Kindly settle with the school office.',
                $family['guardian'] ?? 'Guardian',
                number_format($family['outstanding'], 2),
                $period
            );

            return [
                $family['guardian'] ?? 'No guardian assigned',
                $family['phone'] ?? '',
                $family['pupils'],
                $children,
                number_format($family['outstanding'], 2, '.', ''),
                $message,
            ];
        }, $families);

        return $this->csv('outstanding-' . ($term?->getId() ?? 'term') . '.csv', [
            'Guardian', 'Phone', $this->wording->pluralCapital(), 'Children', 'Outstanding', 'Message',
        ], $rows);
    }

    #[Route('/statement/{id}', name: 'app_tenant_report_statement', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function statement(Student $student, Request $request): Response
    {
        $term = null;
        $termId = (string) $request->query->get('term', '');

        if ($termId !== 'all') {
            $term = $termId !== ''
                ? $this->em->getRepository(Term::class)->find((int) $termId)
                : $this->em->getRepository(Term::class)->findOneBy(['isActive' => true]);
        }

        return $this->render('tenant/report/fees/statement.html.twig', [
            'school'       => $this->em->getRepository(School::class)->findOneBy([]),
            'data'         => $this->reports->statement($student, $term, $request->query->getBoolean('store')),
            'term'         => $term,
            'terms'        => $this->terms(),
            'includeStore' => $request->query->getBoolean('store'),
        ]);
    }

    /**
     * The same statement as an issued A4 document — masthead, QR and verification
     * code — for a bursar to print or email. Shares its renderer with the parent
     * download in ParentController, so the two can never drift apart.
     */
    #[Route('/statement/{id}.pdf', name: 'app_tenant_report_statement_pdf', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function statementPdf(Student $student, Request $request, StudentStatementPdfRenderer $renderer): Response
    {
        $term = null;
        $termId = (string) $request->query->get('term', 'all');

        if ($termId !== '' && $termId !== 'all') {
            $term = $this->em->getRepository(Term::class)->find((int) $termId);
            if ($term === null) {
                throw $this->createNotFoundException('That term does not exist.');
            }
        }

        $school = $this->em->getRepository(School::class)->findOneBy([]);
        if ($school === null) {
            throw $this->createNotFoundException('This school has not been configured yet.');
        }

        $includeStore = $request->query->getBoolean('store');
        $context = $renderer->context(
            $student,
            $school,
            $this->reports->statement($student, $term, $includeStore),
            $term,
            $student->getGuardian(),
            (string) ($request->attributes->get('subdomain') ?: explode('.', $request->getHost())[0])
        );

        if ($request->query->get('format') === 'html') {
            return $this->render('tenant/report/fees/statement.pdf.twig', $context);
        }

        $pdf = $renderer->render($context);
        $reference = preg_replace('/[^A-Za-z0-9-]+/', '-', (string) ($student->getAdmissionNumber() ?? $student->getId())) ?? 'statement';
        $filename = sprintf('statement-%s-%s.pdf', trim($reference, '-'), (new \DateTimeImmutable())->format('Y-m-d'));

        return new Response($pdf, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Length'      => (string) strlen($pdf),
            'Content-Disposition' => sprintf(
                '%s; filename="%s"',
                $request->query->getBoolean('download') ? 'attachment' : 'inline',
                $filename
            ),
            'Cache-Control'       => 'private, no-cache, must-revalidate',
        ]);
    }

    // ──────────────────────────────────────────────────────────────────
    //  Phase 2 — register, reconciliation, matrix, expenses
    // ──────────────────────────────────────────────────────────────────

    #[Route('/payments', name: 'app_tenant_report_payments', methods: ['GET'])]
    public function payments(Request $request): Response
    {
        [$from, $to] = $this->dateRange($request);
        $filters = $this->paymentFilters($request, $from, $to);

        $register = $this->reports->paymentRegister($filters, max(1, (int) $request->query->get('page', 1)));

        return $this->render('tenant/report/fees/payments.html.twig', [
            'filters'     => $filters,
            'from'        => $from,
            'to'          => $to,
            'register'    => $register,
            'totals'      => $this->reports->paymentRegisterTotals($filters),
            'classrooms'  => $this->em->getRepository(Classroom::class)->findBy([], ['name' => 'ASC']),
            'methods'     => [Payment::METHOD_CASH, Payment::METHOD_TRANSFER, Payment::METHOD_POS, Payment::METHOD_CHEQUE],
            'statuses'    => [Payment::STATUS_CONFIRMED, Payment::STATUS_PENDING, Payment::STATUS_DECLINED, Payment::STATUS_CANCELLED],
            // One more "status" the bursar asks for: not the state of the
            // receipt, but of the bill it settled (see PaymentRepository).
            'billStatuses' => [
                \App\Repository\Tenant\PaymentRepository::FILTER_PART_PAYMENT => 'Part payment',
            ],
        ]);
    }

    #[Route('/payments.csv', name: 'app_tenant_report_payments_csv', methods: ['GET'])]
    public function paymentsCsv(Request $request): StreamedResponse
    {
        [$from, $to] = $this->dateRange($request);
        $filters = $this->paymentFilters($request, $from, $to);
        $rows = $this->reports->paymentRegister($filters, 1, 100000)['rows'];

        return $this->csv('payments-' . $from->format('Y-m-d') . '_' . $to->format('Y-m-d') . '.csv', [
            'Date', 'Time', $this->wording->capital() . ' / buyer', 'Admission no.', 'Class', 'Invoice', 'Type',
            'Method', 'Reference', 'Amount', 'Status', 'Confirmed by',
        ], array_map(static function (Payment $p): array {
            $invoice = $p->getInvoice();
            $student = $invoice?->getStudent();

            return [
                ($p->getPaidAt() ?? $p->getCreatedAt())?->format('Y-m-d'),
                ($p->getPaidAt() ?? $p->getCreatedAt())?->format('H:i'),
                $student?->getFullName() ?? $invoice?->getBuyerName() ?? 'Walk-in customer',
                $student?->getAdmissionNumber() ?? '',
                $invoice?->getClassroom()?->getName() ?? '',
                $invoice?->getInvoiceNumber() ?? '',
                $invoice?->getType() ?? '',
                $p->getMethod() ?? '',
                $p->getReferenceCode() ?? '',
                number_format((float) $p->getAmount(), 2, '.', ''),
                $p->getStatus() ?? '',
                $p->getConfirmedBy() ?? '',
            ];
        }, $rows));
    }

    /**
     * Every naira received in a period — the bank's view, advances included.
     *
     * Not a fee report: money is counted by the date it moved, never by the bill
     * it settled. An advance draw appears as a memo, because it moved nothing.
     */
    #[Route('/income-stream', name: 'app_tenant_report_income_stream', methods: ['GET'])]
    public function incomeStream(Request $request): Response
    {
        [$from, $to] = $this->dateRange($request);

        return $this->render('tenant/report/fees/income_stream.html.twig', [
            'from'   => $from,
            'to'     => $to,
            'stream' => $this->stream->forPeriod($from, $to),
        ]);
    }

    #[Route('/income-stream.csv', name: 'app_tenant_report_income_stream_csv', methods: ['GET'])]
    public function incomeStreamCsv(Request $request): StreamedResponse
    {
        [$from, $to] = $this->dateRange($request);
        $stream = $this->stream->forPeriod($from, $to, PHP_INT_MAX);

        return $this->csv(
            'income-stream-' . $from->format('Y-m-d') . '_' . $to->format('Y-m-d') . '.csv',
            ['Date', 'Time', 'Received from', 'What for', 'Channel', 'Reference', 'Amount', 'Kind'],
            array_map(static fn (array $row): array => [
                $row['at']->format('Y-m-d'),
                $row['at']->format('H:i'),
                $row['payer'],
                $row['what'],
                $row['channel'],
                $row['reference'] ?? '',
                number_format($row['amount'], 2, '.', ''),
                ucfirst($row['kind']),
            ], $stream['rows'])
        );
    }

    #[Route('/reconciliation', name: 'app_tenant_report_reconciliation', methods: ['GET'])]
    public function reconciliation(Request $request): Response    {
        $term = $this->currentTerm($request);
        $data = $term ? $this->reports->reconciliation($term) : ['rows' => [], 'stale' => []];

        $confirmed = 0.0;
        $pending = 0.0;
        foreach ($data['rows'] as $row) {
            if ($row['status'] === Payment::STATUS_CONFIRMED) {
                $confirmed += $row['total'];
            } elseif ($row['status'] === Payment::STATUS_PENDING) {
                $pending += $row['total'];
            }
        }

        return $this->render('tenant/report/fees/reconciliation.html.twig', [
            'term'      => $term,
            'terms'     => $this->terms(),
            'rows'      => $data['rows'],
            'stale'     => $data['stale'],
            'confirmed' => $confirmed,
            'pending'   => $pending,
        ]);
    }

    #[Route('/matrix', name: 'app_tenant_report_matrix', methods: ['GET'])]
    public function matrix(Request $request): Response
    {
        $term = $this->currentTerm($request);
        $classrooms = $this->em->getRepository(Classroom::class)->findBy([], ['name' => 'ASC']);
        $classroom = $this->selectedClassroom($request);

        // No class chosen? Land on a class that actually has invoices rather
        // than the first alphabetically, which may be empty.
        if ($classroom === null && $term !== null) {
            $sample = $this->em->getRepository(Invoice::class)->findOneBy([
                'term' => $term,
                'type' => Invoice::TYPE_ACADEMIC,
            ]);
            $classroom = $sample?->getClassroom();
        }
        $classroom ??= $classrooms[0] ?? null;

        $data = ($term !== null && $classroom !== null)
            ? $this->reports->classMatrix($term, $classroom)
            : ['rows' => [], 'summary' => ['paid' => 0, 'partial' => 0, 'unpaid' => 0, 'notBilled' => 0, 'total' => 0]];

        return $this->render('tenant/report/fees/matrix.html.twig', [
            'term'      => $term,
            'terms'     => $this->terms(),
            'classroom' => $classroom,
            'classrooms' => $classrooms,
            'data'      => $data,
        ]);
    }

    #[Route('/expenses', name: 'app_tenant_report_expenses', methods: ['GET'])]
    public function expenses(Request $request): Response
    {
        [$from, $to] = $this->dateRange($request);
        $filters = $this->expenseFilters($request, $from, $to);

        return $this->render('tenant/report/fees/expenses.html.twig', [
            'filters'    => $filters,
            'from'       => $from,
            'to'         => $to,
            'register'   => $this->reports->expenseRegister($filters, max(1, (int) $request->query->get('page', 1))),
            'totals'     => $this->reports->expenseRegisterTotals($filters),
            'categories' => $this->em->getRepository(ExpenseCategory::class)->findBy([], ['name' => 'ASC']),
        ]);
    }

    #[Route('/expenses.csv', name: 'app_tenant_report_expenses_csv', methods: ['GET'])]
    public function expensesCsv(Request $request): StreamedResponse
    {
        [$from, $to] = $this->dateRange($request);
        $filters = $this->expenseFilters($request, $from, $to);
        $rows = $this->reports->expenseRegister($filters, 1, 100000)['rows'];

        return $this->csv('expenses-' . $from->format('Y-m-d') . '_' . $to->format('Y-m-d') . '.csv', [
            'Date', 'Category', 'Title', 'Payee', 'Method', 'Note', 'Amount', 'Receipt', 'Recorded by',
        ], array_map(static fn (Expense $e): array => [
            $e->getExpenseDate()?->format('Y-m-d'),
            $e->getCategory()?->getName() ?? '',
            $e->getTitle() ?? '',
            $e->getPayee() ?? '',
            $e->getMethod() ?? '',
            $e->getNote() ?? '',
            number_format((float) $e->getAmount(), 2, '.', ''),
            $e->getReceiptFilename() ?? '',
            $e->getRecordedBy() ?? '',
        ], $rows));
    }

    // ──────────────────────────────────────────────────────────────────
    //  Phase 3 — income statement, discounts, application fees, summary PDF
    // ──────────────────────────────────────────────────────────────────

    /**
     * Retired: income now lives in one statement.
     *
     * The term income statement showed a "cash" column that was really
     * settlement, which contradicted the bank figure on the same screen. The
     * statement at /finance/report/profit-loss carries earned / settled /
     * received side by side, so this page only forwards to it — carrying the
     * term's dates when a term is known. The term summary PDF still uses
     * {@see FeeReportService::incomeStatement()}.
     */
    #[Route('/income', name: 'app_tenant_report_income', methods: ['GET'])]
    public function income(Request $request): Response
    {
        $params = [];
        $term = $this->currentTerm($request);

        if ($term?->getStartDate() !== null) {
            $params['from'] = $term->getStartDate()->format('Y-m-d');
        }
        if ($term?->getEndDate() !== null) {
            $params['to'] = $term->getEndDate()->format('Y-m-d');
        }

        return $this->redirectToRoute('app_tenant_report_profit_loss', $params);
    }

    /**
     * R7 — discounts & waivers, filterable by rule.
     *
     * "All terms" is a scope, not a term: the select submits the literal `all`,
     * and `currentTerm()` would otherwise quietly fall back to the active term.
     * A rule is assigned once but billed every term, so the lifetime view is a
     * question the bursar actually asks.
     */
    #[Route('/discounts', name: 'app_tenant_report_discounts', methods: ['GET'])]
    public function discounts(Request $request): Response
    {
        $allTerms = (string) $request->query->get('term', '') === 'all';
        $term = $allTerms ? null : $this->currentTerm($request);

        $rawRule = (string) $request->query->get('rule', '');
        $filters = [
            // `none` is the invoice-only bucket: real money with no award behind it.
            'rule'      => $rawRule === 'none'
                ? 'none'
                : ((int) $rawRule > 0 ? (int) $rawRule : null),
            'classroom' => $this->selectedClassroom($request)?->getId(),
            'state'     => (string) $request->query->get('state', ''),
            'q'         => trim((string) $request->query->get('q', '')),
        ];

        $data = $this->reports->discountReport($term, $filters);

        if ($request->query->get('format') === 'csv') {
            return $this->discountCsv($term, $data);
        }

        return $this->render('tenant/report/fees/discounts.html.twig', [
            'term'     => $term,
            'allTerms' => $allTerms,
            'terms'    => $this->terms(),
            'data'     => $data,
            'rules'    => $this->em->getRepository(DiscountType::class)->findBy([], ['name' => 'ASC']),
            'classes'  => $this->em->getRepository(Classroom::class)->findBy([], ['name' => 'ASC']),
            'filters'  => $filters,
            'states'   => FeeReportService::discountStates(),
        ]);
    }

    /**
     * The discount report as a spreadsheet — same rows, same filters.
     *
     * @param array{rows: list<array<string, mixed>>} $data
     */
    private function discountCsv(?Term $term, array $data): StreamedResponse
    {
        $labels = FeeReportService::discountStates();
        $period = $term !== null
            ? trim(($term->getSession()?->getName() ?? '') . ' ' . $term->getName())
            : 'All terms';

        return $this->csv(
            sprintf(
                'discounts-%s-%s.csv',
                $term !== null ? 'term-' . $term->getId() : 'all-terms',
                (new \DateTimeImmutable())->format('Y-m-d')
            ),
            [
                'Pupil', 'Admission no.', 'Class', 'Guardian', 'Phone', 'Rule', 'Mode',
                'Value', 'Scope', 'Waived', 'Bill gross', 'Bill net', 'Invoice(s)',
                'State', 'Billed as', 'Period',
            ],
            array_map(static fn (array $row): array => [
                $row['pupil'],
                $row['admissionNumber'] ?? '',
                $row['class'] ?? '',
                $row['guardian'] ?? '',
                $row['phone'] ?? '',
                $row['rule'],
                $row['mode'],
                $row['value'],
                $row['scope'],
                number_format((float) $row['applied'], 2, '.', ''),
                number_format((float) $row['gross'], 2, '.', ''),
                number_format((float) $row['net'], 2, '.', ''),
                implode(' ', array_column($row['invoices'], 'number')),
                $labels[$row['state']] ?? $row['state'],
                $row['billedAs'] ?? '',
                $period,
            ], $data['rows']),
        );
    }

    #[Route('/application-fees', name: 'app_tenant_report_application_fees', methods: ['GET'])]
    public function applicationFees(Request $request): Response
    {
        [$from, $to] = $this->dateRange($request);
        $status = (string) $request->query->get('fee_status', '');
        $channel = (string) $request->query->get('channel', '');

        return $this->render('tenant/report/fees/application_fees.html.twig', [
            'from'         => $from,
            'to'           => $to,
            'status'       => $status,
            'channel'      => $channel,
            'totals'       => $this->reports->applicationFeeTotals($from, $to),
            'applications' => $this->reports->applicationFeeRegister($from, $to, $status, $channel),
            'statuses'     => [
                Application::FEE_UNPAID,
                Application::FEE_AWAITING_CONFIRMATION,
                Application::FEE_PAID,
                Application::FEE_WAIVED,
            ],
            'channels'     => [
                Application::CHANNEL_CASH,
                Application::CHANNEL_OFFLINE,
                Application::CHANNEL_ONLINE,
            ],
        ]);
    }

    /**
     * R9 — the Term Fee Summary PDF (and its `?format=html` proof).
     *
     * Context is built once, so the screen and the PDF share the verification
     * code, the QR and every figure.
     */
    #[Route('/summary.pdf', name: 'app_tenant_report_summary_pdf', methods: ['GET'])]
    public function summaryPdf(Request $request, FeeReportPdfRenderer $renderer): Response
    {
        $term = $this->currentTerm($request);
        if ($term === null) {
            throw $this->createNotFoundException('No term to summarise.');
        }

        $debtors = $this->reports->guardianDebtors($term);

        $context = $renderer->context([
            'term_id'      => $term->getId(),
            'subdomain'    => (string) ($request->attributes->get('subdomain') ?: explode('.', $request->getHost())[0]),
            'period'       => ($term->getSession()?->getName() ?? '—') . ' · ' . $term->getName(),
            'generated_at' => new \DateTimeImmutable(),
            'totals'       => $this->reports->termTotals($term),
            'statement'    => $this->reports->incomeStatement($term),
            'classes'      => $this->reports->classCollection($term),
            'debtors'      => array_slice($debtors, 0, 8),
        ], $this->em->getRepository(School::class)->findOneBy([]));

        if ($request->query->get('format') === 'html') {
            return $this->render('tenant/report/fees/summary.pdf.twig', $context);
        }

        $pdf = $renderer->render($context);
        $filename = sprintf('fee-summary-term-%s-%s.pdf', $term->getId(), (new \DateTimeImmutable())->format('Y-m-d'));

        return new Response($pdf, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Length'      => (string) strlen($pdf),
            'Content-Disposition' => sprintf(
                '%s; filename="%s"',
                $request->query->getBoolean('download') ? 'attachment' : 'inline',
                $filename
            ),
            'Cache-Control'       => 'private, no-cache, must-revalidate',
        ]);
    }

    // ──────────────────────────────────────────────────────────────────
    //  Filters
    // ──────────────────────────────────────────────────────────────────

    /** @return Term[] */
    private function terms(): array
    {
        return $this->em->getRepository(Term::class)->findBy([], ['id' => 'DESC']);
    }

    private function currentTerm(Request $request): ?Term
    {
        // Same trap as the class filter: an empty select is '', not absent.
        $id = (int) $request->query->get('term', 0);
        if ($id > 0) {
            $term = $this->em->getRepository(Term::class)->find($id);
            if ($term !== null) {
                return $term;
            }
        }

        return $this->em->getRepository(Term::class)->findOneBy(['isActive' => true])
            ?? $this->em->getRepository(Term::class)->findOneBy([], ['id' => 'DESC']);
    }

    private function selectedClassroom(Request $request): ?Classroom
    {
        // "All classes" is the default option and submits an EMPTY string.
        // `getInt()` rejects that with a 400, so the whole Payment Register
        // filter form used to fail the moment it was applied. Cast instead:
        // empty means every class.
        $id = (int) $request->query->get('classroom', 0);

        return $id > 0 ? $this->em->getRepository(Classroom::class)->find($id) : null;
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable} */
    private function dateRange(Request $request): array
    {
        // Default to the active term, not "this month": a bursar opening the
        // register on the first day of a month should not see an empty page.
        $term = $this->em->getRepository(Term::class)->findOneBy(['isActive' => true]);

        $from = $this->parseDate((string) $request->query->get('from', ''))
            ?? $term?->getStartDate()?->modify('-30 days')
            ?? new \DateTimeImmutable('first day of this month 00:00:00');

        $to = $this->parseDate((string) $request->query->get('to', ''))?->setTime(23, 59, 59)
            ?? new \DateTimeImmutable('now 23:59:59');

        return [$from, $to];
    }

    private function parseDate(string $value): ?\DateTimeImmutable
    {
        if (trim($value) === '') {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date instanceof \DateTimeImmutable ? $date : null;
    }

    /** @return array<string, mixed> */
    private function paymentFilters(Request $request, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        return [
            'from'      => $from,
            'to'        => $to,
            'classroom' => $this->selectedClassroom($request),
            'q'         => trim((string) $request->query->get('q', '')),
            'method'    => (string) $request->query->get('method', ''),
            'status'    => (string) $request->query->get('status', ''),
            'type'      => (string) $request->query->get('type', ''),
            'cashier'   => trim((string) $request->query->get('cashier', '')),
        ];
    }

    /** @return array<string, mixed> */
    private function expenseFilters(Request $request, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $categoryId = (int) $request->query->get('category', 0);
        $min = $request->query->get('min');

        return [
            'from'     => $from,
            'to'       => $to,
            'category' => $categoryId > 0 ? $this->em->getRepository(ExpenseCategory::class)->find($categoryId) : null,
            'q'        => trim((string) $request->query->get('q', '')),
            'min'      => ($min !== null && $min !== '') ? (float) $min : null,
        ];
    }

    /**
     * @param string[] $headers
     * @param array<int, array<int, mixed>> $rows
     */
    private function csv(string $filename, array $headers, array $rows): StreamedResponse
    {
        $response = new StreamedResponse(static function () use ($headers, $rows): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            // BOM so Excel opens the naira/UTF-8 text correctly.
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $headers);

            foreach ($rows as $row) {
                fputcsv($out, $row);
            }

            fclose($out);
        });

        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');

        return $response;
    }
}
