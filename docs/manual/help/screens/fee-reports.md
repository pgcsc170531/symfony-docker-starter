---
title: Fee Reports
route: app_tenant_report_fees, app_tenant_report_collections, app_tenant_report_classes, app_tenant_report_debtors, app_tenant_report_statement, app_tenant_report_payments, app_tenant_report_income, app_tenant_report_profit_loss, app_tenant_report_reconciliation, app_tenant_report_matrix, app_tenant_report_expenses, app_tenant_report_discounts, app_tenant_report_application_fees, app_tenant_report_summary_pdf, app_tenant_ledger, app_finance_credit
scope: tenant
roles: ROLE_ADMIN, ROLE_BURSAR
summary: What every fee figure means, what each report answers, and how to close the term.
---

# Fee Reports

Open **Finance → Reports**. Every figure comes from one service, so a balance on the collection screen is the same balance on the invoice, the statement and the term summary.

## The figures

| Figure | Means | Common mistake |
|---|---|---|
| **Billed** | The invoice total *after* any discount | Reading gross as the bill. Gross = billed + discount |
| **Discount** | Value of scholarships and waivers applied | Adding it to billed instead of subtracting |
| **Collected** | Payments a bursar has **confirmed** | Counting an uploaded proof as money received |
| **Awaiting confirmation** | Proofs uploaded but not yet verified | Chasing a family who has already paid |
| **Outstanding** | Billed minus collected; never below zero | Netting one family's credit against another's debt |
| **Collection rate** | Collected ÷ billed, as a percentage | Comparing terms of different length |

Part payments are invoice-level. A half-paid invoice is *partially paid*; the system does not say "the money went to tuition first".

## What each report answers

| Report | Question | Use it |
|---|---|---|
| **Overview** | Where does the term stand now? | Every morning |
| **Daily collections** | What came in today, by method? | At close of business |
| **By class** | Which class is lagging? | Weekly |
| **Debtors by guardian** | Which families owe, and what is their phone number? | Weekly — one call per family |
| **Statement** | What has this pupil been charged and paid? | Disputed balances |
| **Payments** | Every confirmed payment, filtered | Audit, reprinting receipts |
| **Reconciliation** | Cash vs transfer vs POS; verified vs pending | Before banking |
| **Class matrix** | Pupil × fee item: paid, partial or unpaid | "Has this child paid?" |
| **Discounts** | What was waived, and to whom | Before term close |
| **Application fees** | Collected, waived, awaiting, unpaid | Admission season |
| **Expenses** | Every naira that left the school | "What did the term cost?" |
| **Income & expenditure / statement** | Income by source, expenses by category, surplus | Board pack, bank |
| **Term summary PDF** | The same numbers on one A4 sheet | Proprietor or bank |

Every list exports to **CSV** with the filters you applied — not the whole table.

## Debtors — one call per family

1. Open **Finance → Reports → Outstanding fees**.
2. Each row is a **guardian**, with the total owed across their children and a phone number. Expand for each child.
3. Work from the largest balance. Use **WhatsApp** for a prefilled reminder, or export the reminder CSV.

> Nothing is sent automatically. The system drafts the message; a member of staff reads it and presses send.

Rows under **No guardian assigned** are pupils with no guardian linked — fix the pupil record first.

## Closing the term

1. Confirm the final day's collections and verify every pending proof.
2. Check the discounts report.
3. Generate the **term summary PDF** and read it before sending: expected, collected, outstanding, unverified, income statement and largest balances.
4. The term summary is emailed to the proprietor at term end, once.

## Unassigned transfers

Open **Finance → Credits** for money that arrived on a family's dedicated account and could not be matched to a bill. Place it on the bill the bursar names — never guess across siblings.
