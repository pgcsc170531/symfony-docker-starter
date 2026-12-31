---
title: Payments (Terminal & Verification)
route: app_tenant_payment, app_tenant_refund
scope: tenant
roles: ROLE_ADMIN, ROLE_BURSAR
summary: Take money at the terminal, verify parent transfers, reverse a mistake and issue receipts.
---

# Payments — Terminal & Verification

Taking money and proving money arrived are two different jobs. The **Payment Terminal** is where you search a pupil and record money; the **verification queue** is where parent proofs wait for a bursar.

## The Payment Terminal

Open **Finance → Payment Terminal**.

1. Search by name, admission number or guardian phone.
2. Pick the pupil. Their unpaid invoices are listed with the balance due.
3. Choose a method:
   - **Cash** — enter the amount handed over and confirm. You can also set the date the money was received (today by default).
   - **POS** — same flow, recorded under the POS channel.
   - **Bank transfer** — show the school's bank details on screen; the parent transfers and you confirm the credit.
4. If the family has an **advance** on file, use **Use ₦X from advance** to draw against the bill (see [Advance payments](help/advance-payments)).
5. The receipt can be printed on the spot or emailed.

**Payment date** sets the day the money is filed under in the cash book. A date in the future is refused. The `recorded` date stays the day the entry was typed.

## Verify parent transfers

Parents who pay by transfer upload a proof of payment. Until a bursar confirms it, the payment is **PENDING** — not income.

1. Open **Finance → Verify Payments**. The queue lists pending slips, oldest first.
2. Search by pupil, guardian, reference, amount or invoice number.
3. Check the school's bank statement or alert.
4. **Confirm** the payment — enter the actual amount; if it differs from the slip, tick **amount differs** and give the reason.
5. **Reject** a slip with a reason when the money never arrived. The parent sees the reason on their portal.

> The parent's portal shows *Verifying…* until you confirm. Confirming updates the pupil's balance and sends the receipt.

## Reversals and refunds

- **Reverse a payment** — on any confirmed payment (owner login only). The row stays, the amount is marked reversed, and the invoice balance is recomputed. A reason is required. Appending text to the note is not allowed — the reversal fields hold it.
- **Refund requests** — open **Finance → Refunds** to approve or reject a refund request and mark it paid when the money has actually been handed back.

No refund is issued automatically: card/online refunds go via Paystack; cash/POS refunds are handed over at the desk.
