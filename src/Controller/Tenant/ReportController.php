<?php

namespace App\Controller\Tenant;

use App\Entity\Tenant\Term;
use App\Service\Finance\IncomeExpenditureService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Income & Expenditure — the school's statement, on three clocks.
 *
 *   Earned   bills raised in the period
 *   Settled  money applied to bills, by any method (advance draws included)
 *   Received money that actually arrived (the bank's number)
 *
 * Every figure comes from {@see IncomeExpenditureService}; nothing is added up
 * here or in Twig. Definitions: docs/finance/INCOME-REPORTS-REVIEW.md §3.
 */
#[Route('/finance/report')]
#[IsGranted('ROLE_BURSAR')]
class ReportController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly IncomeExpenditureService $statement,
    ) {
    }

    #[Route('/profit-loss', name: 'app_tenant_report_profit_loss', methods: ['GET'])]
    public function profitLoss(Request $request): Response
    {
        [$from, $to] = $this->period($request);

        return $this->render('tenant/report/income_expenditure.html.twig', [
            'from'      => $from,
            'to'        => $to,
            'statement' => $this->statement->forPeriod($from, $to),
        ]);
    }

    #[Route('/profit-loss.csv', name: 'app_tenant_report_profit_loss_csv', methods: ['GET'])]
    public function profitLossCsv(Request $request): StreamedResponse
    {
        [$from, $to] = $this->period($request);
        $statement = $this->statement->forPeriod($from, $to);

        $rows = [];
        foreach ($statement['lines'] as $line) {
            $rows[] = [
                $line['label'],
                number_format($line['earned'], 2, '.', ''),
                number_format($line['settled'], 2, '.', ''),
                number_format($line['received'], 2, '.', ''),
            ];
        }
        $rows[] = [
            'Total income',
            number_format($statement['totals']['earned'], 2, '.', ''),
            number_format($statement['totals']['settled'], 2, '.', ''),
            number_format($statement['totals']['received'], 2, '.', ''),
        ];
        $rows[] = ['Advances received', '', '', number_format($statement['advancesReceived'], 2, '.', '')];
        foreach ($statement['expenses']['byCategory'] as $category => $amount) {
            $rows[] = ['Expense: ' . $category, '', '', number_format(-$amount, 2, '.', '')];
        }
        $rows[] = ['Total expenses', '', '', number_format(-$statement['expenses']['total'], 2, '.', '')];
        $rows[] = ['Cash surplus', '', '', number_format($statement['cashSurplus'], 2, '.', '')];
        $rows[] = ['Memo: advance credit still held', '', '', number_format($statement['advancesHeld'], 2, '.', '')];
        $rows[] = ['Memo: outstanding on bills raised', '', '', number_format($statement['outstanding'], 2, '.', '')];

        $filename = 'income-expenditure-' . $from->format('Y-m-d') . '_' . $to->format('Y-m-d') . '.csv';

        $response = new StreamedResponse(static function () use ($rows): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Line', 'Earned', 'Settled', 'Received']);
            foreach ($rows as $row) {
                fputcsv($handle, $row);
            }
            fclose($handle);
        });

        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');

        return $response;
    }

    /**
     * The period being reported: the dates asked for, else the active term, else
     * this month. A bursar should never open an empty statement.
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    private function period(Request $request): array
    {
        $term = $this->em->getRepository(Term::class)->findOneBy(['isActive' => true]);

        $from = $this->parseDate((string) $request->query->get('from', ''))
            ?? $term?->getStartDate()?->setTime(0, 0, 0)
            ?? new \DateTimeImmutable('first day of this month 00:00:00');

        $to = $this->parseDate((string) $request->query->get('to', ''))
            ?? $term?->getEndDate()?->setTime(23, 59, 59)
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
}
