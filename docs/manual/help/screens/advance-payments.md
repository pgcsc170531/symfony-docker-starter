---
title: Advance Payments
route: app_tenant_advance
scope: tenant
roles: ROLE_ADMIN, ROLE_BURSAR
summary: Money a family has paid ahead of a bill, the proof kept with it, and how it is drawn against one invoice.
---

# Advance Payments

An **advance** is money a family has already handed the school before a bill exists. It is held as credit and drawn against **one bill at a time** from the Payment Terminal.

## Recording an advance

Open **Finance → Advance Payments** → **Record advance**.

1. Find the pupil.
2. Enter the amount, the method (cash, transfer, POS, cheque), the date received and a remark.
3. **Upload the proof of payment** — required on every advance.
4. Save. A reference (`ADV-2026-0001`) is issued automatically.

The register lists every advance with its balance and a **Proof** link. A closed advance has no remaining credit; reopening it puts the credit back.

## Drawing it against a bill

Money is applied **only at the Payment Terminal**:

1. Open **Finance → Payment Terminal** for the pupil.
2. The **Advance available** card shows the open credit and offers **Use ₦X from advance** — the amount is the smaller of the credit and the bill's balance due.
3. Confirm. The bill is settled (in full or partially) and the receipt prints *Paid from advance ADV-…*.

> One draw = one bill = one receipt naming the term. There is no "apply to all bills" button — use the terminal once per bill.

## Deleting vs reversing

- **Delete** an advance that never arrived (soft delete; the row stays in an audit panel). Refused if confirmed draws exist — reverse those on their invoices first.
- **Reverse** an advance whose money *was* received and handed back. A reversal posts a contra movement, so it lands in the cashbook.

Both live on the advance's own page. Owner login only.
