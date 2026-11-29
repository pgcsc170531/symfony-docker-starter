# Income & Expenditure — implementation

Built 29 Nov 2026 from `INCOME-REPORTS-REVIEW.md` (Option A, all six decisions
taken as recommended). This note records what shipped, so the review doc can
stay a review.

## What replaced what

| Before | Now |
|---|---|
| `/finance/report/profit-loss` — controller-built queries, payment `createdAt`, advance draws counted as income, raw grey/emerald/rose palette | `/finance/report/profit-loss` — `IncomeExpenditureService`, three columns, `ink`/`accent`/`paid`/`failed`, CSV export |
| `/finance/reports/income` (term income statement page) | **redirects** to the statement, carrying the term's dates |
| `tenant/report/fees/income.html.twig` | deleted |
| `tenant/report/profit_loss.html.twig` | deleted (replaced by `tenant/report/income_expenditure.html.twig`) |
| `src/Form/ReportDateRangeType.php` | deleted (plain date inputs, as on the income stream) |
| Nav: *Income Statement* under **Reports** + *Income & Expenditure* under **Finance** | one row, **Reports → Income & Expenditure** |

`FeeReportService::incomeStatement()` stays: the term summary PDF and its email
still use it. Only the HTML page was retired.

## The four figures (all in `IncomeExpenditureService`)

| Figure | Definition | Date basis |
|---|---|---|
| **Earned** | `SUM(invoice.total_amount)` | `invoice.createdAt` in period |
| **Settled** | `SUM(payment.amount)`, confirmed, **any method incl. `ADVANCE`** | `confirmedAt ?? createdAt` in period |
| **Received** | same but `method != ADVANCE`, **plus** `student_advance` by `received_on`; refunds subtracted by `settled_at` (income stream) | money-moved dates |
| **Outstanding** | `SUM(total − paid)` of the invoices raised in the period | invoice date |

Plus two memos that are **not** income: *advance credit still held* (open
advances − draws) and *application fees waived*. Application fees count once, at
`paid`.

Deliberately **not** `outstanding = earned − settled`: this period's money can
pay an older bill, which would make this period's bills look settled.

## Verified on the demo tenant (third term, 28 Nov → 26 Feb)

```
EARNED     ₦210,000.00
SETTLED    ₦195,000.00     (₦157,500 of it advance draws)
RECEIVED   ₦212,500.00     (₦37,500 invoices + ₦175,000 advances)
CASH SURPLUS ₦212,500.00   (no expenditure recorded)
NOT INCOME  credit held ₦17,500.00 · outstanding ₦110,000.00
```

Cross-checks, all three pages agreeing without being derived from each other:

- **Received ₦212,500** = income stream's net banked. ✔
- **Outstanding ₦110,000** = fee report's Outstanding for the term. ✔
- **Credit held ₦17,500** = advance register (Halima ₦15,000 + Sadiq ₦2,500). ✔

Also checked: the retired `/finance/reports/income` 302s to the statement with
`from`/`to`; CSV returns the three columns plus memos; 288/360px shows four line
cards with no overflow and no tap target under 44px.

## Still open

- The gateway-failure screen (a parent sees raw `Invalid Subaccount` when Paystack
  initialize fails) — unrelated to this work, still unfixed.
- `FeeReportNotifier` still emails a link to `app_tenant_report_income`; it works
  through the redirect, but pointing it straight at the statement would save a hop.
