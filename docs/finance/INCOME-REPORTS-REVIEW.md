# Income reports — review & proposal

**Status:** for the owner's review. **Nothing implemented.**
Reviewed 29 Nov 2026 on the `familytest` tenant (Third Term 2026/2027 active, 29 Nov).

| Page | Route | Template | Service |
|---|---|---|---|
| Income stream | `/finance/reports/income-stream` | `tenant/report/fees/income_stream.html.twig` | `IncomeStreamService` |
| Income statement | `/finance/reports/income` | `tenant/report/fees/income.html.twig` | `FeeReportService::incomeStatement()` |
| Income & Expenditure | `/finance/report/profit-loss` | `tenant/report/profit_loss.html.twig` | `ReportController::profitLoss()` (query built in the controller) |

---

## 1. The problem in one table

The same school, the same day, three "income" numbers:

| Page | Figure it calls income | How it is counted |
|---|---|---|
| Income stream | **₦212,500.00** | money that arrived: payments (not draws) by `confirmedAt`, advances by `received_on`, less refunds |
| Income statement | **₦100,000.00** | bills settled this term: `invoice.paid_amount` for the term's invoices, including draws |
| Income & Expenditure | **₦195,000.00** | payments *created* this calendar month, **including every advance draw** |

₦195,000 = ₦157,500 of advance draws + ₦5,000 cash + ₦32,500 online. The ₦212,500 that actually reached the bank does not appear on that page at all, because advances are not `Payment` rows.

None of the three can be reconciled to another by a bursar, and two of them are wrong on the two-clock rule we settled yesterday: **a draw is not income; it is money banked earlier being applied.**

---

## 2. Findings

### Income & Expenditure (`/finance/report/profit-loss`)

| # | Severity | Finding |
|---|---|---|
| F1 | **High** | **Records advance draws as income.** No `method != ADVANCE` filter. Money received in a previous term is booked as this month's income, and the receipt itself never appears. In the demo, ₦157,500 of the ₦195,000 is draws. |
| F2 | **High** | **Dates income by `createdAt`, not by when the money was confirmed** (`confirmedAt`). A slip recorded 28 Nov and verified 2 Dec lands in November; a backdated payment lands on its entry date. The code comment calls this a fix ("changed `paidAt` to `createdAt`") — it reverses the correct rule (`Payment::paidAt` = `confirmedAt ?? createdAt`). |
| F3 | **High** | **No term awareness.** Defaults to *first of this month → today*, while every fee report defaults to the active term. Two pages, two periods, one school. |
| F4 | Medium | **Design system bypassed.** Uses the raw Tailwind palette — `gray-*`, `emerald-*`, `rose-*` — instead of `ink-*`, `accent-*`, `paid`/`failed`. It renders (Tailwind's defaults exist), so it looks "fine" while being the only screen in the app on a second design language. |
| F5 | Medium | **No breakdown, no export.** Expense categories are behind a link; no CSV, no PDF; figures formatted to 0 decimals; submit button says "Filter Report". |
| F6 | Low | Computed entirely in the controller (queries + sums in `ReportController`), the one place the repo's own rule forbids ("controllers and Twig must never add up money"). |

### Income statement (`/finance/reports/income`)

| # | Severity | Finding |
|---|---|---|
| F7 | **High** | **The "cash" column is not cash.** It is settlement (`invoice.paid_amount`), so it includes draws. The screen then contradicts itself: card says **Net (cash) ₦100,000** while the note under it says *"cash actually received this term is ₦32,500"*. |
| F8 | Medium | **Prose instead of rows.** The advance explanation is a two-sentence paragraph — the exact pattern rejected twice on other screens. |
| F9 | Medium | **No advances row.** A bursar cannot walk from this page to the bank, because advances received (₦175,000 this period) are absent and draws are inside "Collected". |
| F10 | Medium | **Expenses silently vanish when a term has no dates.** The demo term's expenses are ₦0 and the page reports a **₦210,000 surplus** on ₦100,000 collected, with only a footnote at the bottom. |
| F11 | Low | **Waived application fees counted as accrual income** (`paid + waived`). A waived fee is not revenue. |
| F12 | Low | Previous-term comparison has accrual only — no cash column, so the two halves of the table cannot be compared over time. |

### Cross-cutting

| # | Severity | Finding |
|---|---|---|
| F13 | Medium | **Two homes in the navigation.** *Income Statement* sits under **Reports**, *Income & Expenditure* under **Finance**. Both are statements; a bursar should not have to remember which is where. |
| F14 | Low | **Gateway charge is invisible everywhere.** The parent is charged ₦33,250 for a ₦32,500 bill; the school receives ₦32,500. No report shows the ₦750, which is correct for the school's books but should be stated once, where the payment is explained. |

---

## 3. The model I propose (one clock per column)

Every money figure is one of four things. A report may show several, but each **column** is one of them and says so in its heading:

| Clock | Meaning | Source |
|---|---|---|
| **Earned** (accrual) | bills raised for the period, net of discounts | `invoice.total_amount` by `invoice.term` |
| **Settled** | bills paid, by any means — *includes draws* | `invoice.paid_amount` by `invoice.term` |
| **Received** (cash) | money that actually arrived — payments ≠ `ADVANCE` by `confirmedAt`, advances by `received_on`, less refunds | payments + `student_advance` |
| **Held** (liability) | advance money not yet applied | open advances − draws |

`Earned − Settled = Outstanding`. `Received` is the bank's number. `Held` is never income.

**A draw is a movement from Held to Settled. It is never Received.**

---

## 4. Options

### Option A — one statement, three columns *(my recommendation)*

Merge into a single **Income & Expenditure** screen, period-based (term or custom range), with three income columns — **Earned · Settled · Received** — expenses in the period, and a closing block:

```
Net surplus            Earned ₦210,000 · Settled ₦100,000 · Received ₦212,500
of which
  Advances received                              ₦175,000   (inside Received)
  Advance credit still held                       ₦17,500   (not income)
  Outstanding from families                      ₦110,000   (Earned − Settled)
```

- One page, one period, one home in the nav.
- Every column is a clean clock; the three numbers stop competing.
- The existing fee-report income statement is retired (its PDF summary keeps the term view).
- Cost: rewrite one page + move the maths into a service; the fee-report *Income statement* link is replaced by this page.

### Option B — keep two pages, one clock each

- **Income statement** — terms only: Earned vs Settled vs Outstanding. Delete its cash column and the advance prose; advances live elsewhere.
- **Income & Expenditure** — cash only: Received (channels + advances received) vs expenses for a period, literally the income-stream totals plus expenses.
- Two simple pages, each honest. Cost: the bursar switches pages to compare earnings with cash, and the nav duplication (F13) stays.

### Option C — minimum repair

Only fix what is wrong, keep both pages as they are:

1. Add `method != ADVANCE` to I&E and date by `confirmedAt` (F1, F2).
2. Rename the income-statement cash column to **Settled** and its card to **Net (settled)**; replace the prose with two rows (F7, F8).
3. Add "Advances received" rows to both, and state "credit still held" (F9).
4. Term dates: when missing, say expenses are not included *at the top*, not in a footnote (F10).
5. Stop counting waived application fees as income (F11).
6. Restyle I&E with `ink`/`accent`/`paid`/`failed` tokens (F4).

Cheapest, but leaves two overlapping statements and three numbers on the screens.

---

## 5. Decisions I need from you

| # | Question | My recommendation |
|---|---|---|
| D1 | One merged statement (A), two single-clock pages (B), or keep both and repair (C)? | **A** |
| D2 | Should the school see three columns at once (Earned/Settled/Received), or one view with a toggle? | Three columns; a toggle hides a number a bursar needs beside the others |
| D3 | Expenses: keep them in the same statement (cash basis, by `expenseDate`), or move to the Expense Register only? | Keep — a surplus means nothing without them |
| D4 | Do we keep the fee-report *Income statement* as the term summary (and its PDF), or redirect it to the merged page? | Keep the **PDF summary**, retire the HTML page |
| D5 | Should "Advance credit still held" be shown on the statement, or only on the Advance register? | On the statement — it is the one line that explains why Received > Settled |
| D6 | Application fees: accrual at `paid` only, or `paid + waived` with waived shown as a contra? | `paid` only, waived shown separately as a memo |

---

## 6. Not in scope

- Changing how invoices, payments, advances or refunds are *recorded* — this is reporting only.
- A full double-entry ledger. If the school ever needs one, this model (four clocks) is the shape it would grow from.
- Retrospective rewriting of past terms. Reports read current data; nothing is back-filled.

---

## 7. How I would verify it

After building (whichever option):

1. **The three figures tie by rule, not by luck:** on the demo data, `Received ₦212,500` = Cash ₦5,000 + Online ₦32,500 + Advances received ₦175,000; `Settled ₦100,000` = Online ₦32,500 + draws on this term's bills ₦67,500; `Earned ₦210,000` − Settled = Outstanding ₦110,000.
2. **A draw never changes Received.** Reverse one draw: Settled falls by its amount, Received does not move.
3. **An advance received today and drawn tomorrow** appears once in Received (today) and once in Settled (tomorrow) — and in no other figure.
4. **Backdated payment:** record a payment dated last month, confirm it today → it lands in Received for *last* month, not today.
5. 320/360px: no overflow, columns stack, figures never wrap mid-number.

---

## 8. If you approve Option A, the build order

1. `IncomeExpenditureService` — the four figures for a period/term (no controller sums).
2. New statement template: three columns, advances block, expenses, design tokens.
3. Retire the fee-report income HTML page → redirect to the statement; keep `summary.pdf`.
4. Remove `incomeStatement()`'s cash column and prose; keep `advancesHeld` for the statement.
5. Nav: one entry, under **Reports**.
6. Tests: the five checks in §7, plus a unit test for each clock.
