---
title: Fee Schedule, Invoices & Discounts
route: app_tenant_fee, app_tenant_invoice, app_tenant_academic_bill, app_tenant_discount
scope: tenant
roles: ROLE_ADMIN, ROLE_BURSAR
summary: What the school charges, the bills it raises and the discounts applied to them.
---

# Fee Schedule, Invoices & Discounts

## Fee items and the fee schedule

Open **Finance → Fee Schedule**.

- A **fee item** is what you charge (tuition, PTA levy, exam fee, uniform). Each has a frequency (every term, per session, once) and a target (all pupils / new intake).
- The **fee schedule** is the price per class per fee item. Every pupil in a class is billed the same schedule.
- Change a price in the schedule for the *next* term; already-issued invoices keep the price they were issued at.

## Invoices

Open **Finance → Invoices**.

- The **academic ledger** shows school bills only. Store purchases live under **Store → Sales**.
- **Generate** creates the bill from the active term's fee schedule for a class or the whole school. Running it twice does not double-bill — invoices that already exist are skipped.
- A bill can be **partially paid**: the balance remains outstanding and the status shows *Partially paid*.
- Click **View** for the itemised breakdown and transaction history.
- `invoice.total_amount` is already **net of discount**.

## Discounts and scholarships

Open **Finance → Discounts**.

- Create a **discount rule** first (a percentage or a fixed amount, and whether it applies to tuition only or to the grand total).
- Then assign the rule to a pupil on the **Scholarship Board** — one rule per pupil.
- Assigning or revoking updates the pupil's unpaid bill(s) and leaves a record of who did it.
- A discount is applied to **tuition** unless the rule's *Apply to grand total* box is ticked.

> A bill raised before a discount was assigned keeps the old amount until the pupil's bill is repriced from the board. Check the discounts report before the term closes.

## Checking a balance

Each invoice shows billed, paid and balance. The authoritative position is on the pupil's **Finance** page and in **Fee reports** (see [Fee reports](help/fee-reports)).
