# Term rollover & clearing advance payments — design discussion

> **Status: DISCUSSION ONLY. No code has been written.**
> Owner decisions needed are collected in §6. Nothing here is built yet.

Two things are being decided in this document:

- **A.** What happens when a term's closing date passes and the school moves from
  First Term to Second Term — is there an automation, and what should it do?
- **B.** How a pupil who holds an **advance payment** settles a bill that already
  existed before the advance was recorded — at the payment terminal.

---

## 0. Short answers first

**"When the closing date passes, does it show a form to activate the next term
and set up the fee schedule?"**

**No — not today.** There is no term-rollover prompt anywhere in the app. The
only thing that reacts to `term.end_date` is an email command
(`app:fees:send-term-summaries`), and it only sends the Term Fee Summary PDF. It
does not activate anything, does not copy fees, does not bill anybody.

Today the admin must, by hand:

1. `/academic` → open the session → **Add Term** → type Second Term, its dates,
   tick **"Set as Active Term?"**.
2. `/finance/structure` → re-enter **every fee row again** for the new term,
   class by class, item by item.
3. Then bill pupils one at a time from the terminal, or through promotion.

So the flow you described is the flow we *want*, not the flow we *have*. Part A
is the proposal.

**"We have two automatic calls when a new fee schedule is made for the new
term."**

Slight correction: **creating a fee schedule row triggers nothing at all.**
`FeeStructureController::index()` just persists a row. No invoice is made, no
advance is drawn, no mail is sent.

The automatic advance draw happens at **invoice creation**, not at schedule
creation. Every invoice-creation path calls
`AdvancePaymentService::applyTo($invoice)`:

| Path | File | When it runs |
|---|---|---|
| Admissions / quick admission / terminal "Generate Invoice" / fees import | `TuitionInvoiceBuilder::build()` | an invoice is built from the schedule |
| Promotion | `EnrollmentController::autoGenerateInvoice()` | promoting a class into the next session |
| Legacy per-pupil generate | `InvoiceController::generate()` | the "Generate" button on a pupil |
| Fees import (post time) | `FeeImportService` | rows are posted and the bill is settled |

That is why the order matters: **schedule → invoice → advance drawn**. If the
invoice already exists before the advance is recorded, nothing draws it. That is
exactly the gap in Part B.

## Implementation status (28 Nov 2026)

| Phase | State | What landed |
|---|---|---|
| 1 — advance at the terminal | ✅ **built** | Terminal shows the open advance and its balance; `POST /finance/payment/{invoiceId}/advance` draws it; full cover redirects to the receipt; the paid card says "Settled from advance ADV-…"; the receipt prints the advance reference. |
| 2 — applying credit | ✅ **built (revised 28 Nov)** | Credit is applied **only at the payment terminal**, where the receipt is issued. The Advance Payments page is a register: record + proof + balances, with a pointer to the terminal and no settle button. |
| 3 — rollover wizard | ✅ **built** | `TermRolloverService` + `/academic/term/{id}/rollover`; 14-day notice on the dashboard (admin) and the academic page; create/pick the next term; activate; copy the schedule with a live % preview; optional bulk billing with a skip report. Tests in `tests/Service/Finance/TermRolloverServiceTest.php`. |
| 4 — polish | ✅ **D7** | Parents see their credit read-only on `/parent/student/{id}/finance`. Playbook text still to update. |
| 5 — reversal & refunds | ✅ **built 28 Nov** | Reversing a payment requires a reason (`reversal_reason`, `reversed_at`, `reversed_by`). Advance reversal returns the credit to the advance; an **online** reversal also queues a `RefundRequest` at `/finance/refunds` (approve → mark paid with a bank transfer reference). Terminal money is refunded by hand and only recorded. **Nothing is refunded automatically.** |
| 6 — cash vs advance | ✅ **built 28 Nov** | Reports separate money in from advance draws — see §3.9. |

Tests: `tests/Service/Finance/AdvancePaymentServiceTest.php` (7 tests) — full cover,
partial cover, no advance, already paid, closed advance, spent advance, and the
guard that several bills in one request cannot spend the same credit twice.

⚠️ The double-spend guard matters: `balance()` reads the database, and a draw
persisted a moment earlier is not flushed yet. `pendingDraws()` counts those rows
so a multi-invoice settlement is capped by the real credit, not by what the DB
has caught up with.

---

## 1. What exists today (verified in code)

### 1.1 Term & session model

`src/Entity/Tenant/Term.php`

- `name`, `session`, `startDate`, `endDate`, `resumptionDate`, `isActive`,
  `summarySentAt`.
- `resumptionDate` is already "next term begins" and is printed on the report
  card when the next term has not been created yet.

`src/Entity/Tenant/Session.php`

- `name`, `isActive`, `terms` (cascade persist/remove).
- `getEndDate()` = the latest term end date in the session.

### 1.2 Exactly one active term

`AcademicController::deactivateAll()` is a bulk `UPDATE … SET is_active = false`.
Activating a term deactivates every other term **and** every other session.

Everything reads the current term with
`findOneBy(['isActive' => true])` — terminal, invoice generate, `/my-class`,
term remarks, dashboard. There is no DB constraint enforcing one active term;
the controller is the only thing keeping it single.

### 1.3 What reacts to `end_date`

`src/Command/SendTermSummariesCommand.php` — `app:fees:send-term-summaries`:

- finds terms with `end_date <= today` **and** `summary_sent_at IS NULL`
  (default look-back 60 days),
- emails the Term Fee Summary PDF to the school's admin users,
- stamps `summary_sent_at` (idempotent), `--force` re-sends, `--dry-run` lists.

**That is all.** No banner, no wizard, no activation, no fee copy, no billing.

### 1.4 Fee schedule is per class **and per term**

`fee_structure` rows are keyed by `(classroom, term)`. A second term starts with
an **empty schedule**. `TuitionInvoiceBuilder::quote()` returns no lines → the
terminal says "No fees are set for this class this term."

`FeeItem.frequency` drives what is billed:

- `TERM` — every term,
- `SESSION` — first term of the session only,
- `ONETIME` — new intake only (returning pupils skip it).

Discounts are tuition-only unless the rule says **"Apply to grand total"**.

### 1.5 Advance payment model

`student_advance` (`StudentAdvance`): amount, reference `ADV-2026-0001`, method,
`received_on`, `remark`, `covers_note`, `is_closed`, `created_by`.

`AdvancePaymentService`:

- `balance(advance)` = amount − SUM(CONFIRMED payments with that `advance_id`),
- `openAdvanceFor(student)` = oldest open advance with credit > ₦0.005,
- `applyTo(invoice)` = draws `min(credit, balance due)`; writes a **real**
  `Payment` with `method = ADVANCE`, status `CONFIRMED`, and a full audit
  remark; sets invoice `PARTIAL` or `PAID`. Partial cover is allowed.

Because `balance()` only counts `CONFIRMED` rows, **reversing a draw-down
automatically returns the credit** to the advance. That behaviour is free and
must be preserved.

### 1.6 Payment terminal

`PaymentController::terminal()` shows the current term's ACADEMIC invoice
(or a preview + "Generate Invoice Now" when none exists).

The record-payment form offers **Cash · POS · Bank transfer** only, and
`payCash()` rejects any other method. There is **no way to pay an existing
invoice from the advance** today, and the terminal never shows that a pupil is
holding credit.

---

## 2. Part A — term rollover

### 2.1 Principle: prompt, never act silently

Activating a term changes which bill every screen shows and deactivates the
previous term. That must stay a human action. The system may **nag**, but it must
not flip the term on its own.

### 2.2 Trigger

On the dashboard and on `/academic`:

```
active term ends in ≤ 14 days   → amber notice
active term ended               → red notice, "Start the next term"
```

Condition: `activeTerm.endDate < today` (or `<= today + 14 days`). If there is no
active term at all, show the same CTA (that is already a dead end for the
terminal).

Visible to **ROLE_ADMIN** (the only role that may touch `/academic` today).
The bursar may see a read-only line ("Waiting for the admin to start Second
Term") so the fee desk knows why nothing can be billed.

### 2.3 Proposed flow — a 4-step wizard, not one giant form

Route: `GET/POST /academic/term/{id}/rollover` (`ROLE_ADMIN`), linked from the
notice. One screen, four sections, mobile-first (single column, thumb-sized
buttons, no sideways scroll at 320px).

**Step 1 — Which term comes next? (pre-filled, editable)**

| Case | Default |
|---|---|
| There is an unused term already in this session | Select it (e.g. Second Term) |
| This is the last term of the session | Propose a new session + First Term |
| Nothing suitable exists | Offer "create it here" with name/dates |

Pre-fill `startDate` from the current term's `resumptionDate` when present.
Keep `resumptionDate` on the *old* term (it is what the report card printed).

**Step 2 — Activate it?**

A single tick, **on by default**, reusing `AcademicController`'s existing
deactivation query. Shown with a plain warning: *"First Term stops being the
active term. Nothing is deleted; its bills and payments stay where they are."*

**Step 3 — Copy the fee schedule**

Copy every `fee_structure` row from the previous term to the new term, with:

- **a live preview** (class × item × amount) before anything is written,
- a **percentage increase** box (e.g. `+7.5%`), rounded to the naira, default 0%,
  recalculated live in the browser with the same rounding the service uses,
- **every fee line is copied, including `SESSION` items.** They are ignored by
  `TuitionInvoiceBuilder::quote()` outside a first term, and they are *needed*
  when Third Term rolls into a new session's First Term. Skipping them would
  quietly under-bill the new session,
- `ONETIME` items are copied too (a new pupil joining in term 2 still needs the
  uniform and books; returning pupils are filtered out by `quote()`),
- a guard: if the new term already has rows, work is refused unless **Replace**
  is ticked (replace never touches an invoice, only the schedule).

**Step 4 — Bill the pupils? (optional)**

A separate, clearly-optional action: *"Generate this term's invoices for all
enrolled pupils."*

- Iterates the new term's enrolments, resolves the classroom, calls the **same**
  `TuitionInvoiceBuilder::build()` the terminal and admissions use (never a fourth
  copy of the fee loop).
- Skips pupils who already have an ACADEMIC invoice for that term (idempotent).
- Skips pupils with no schedule and **reports them by name** — "not billed" must
  never be mistaken for "owes nothing".
- Result card: `X bills · ₦Y billed · Z skipped (no class) · W skipped (no fees)`.
- Advance holders are settled automatically by `build()` — no extra work.

If the admin leaves Step 4 unticked, nothing is billed; the bursar can still use
the terminal per pupil, or run the wizard again (it is idempotent).

### 2.4 What happens to the old term

Proposal for now: **nothing new.** The old term keeps `isActive = false`, its
invoices, payments and summary email. End-of-term summary already keys off
`end_date`, not `isActive`.

Optional later (not proposed for this build): a `closed_at` flag that blocks new
payments on a closed term. Ask before adding — schools often take arrears weeks
into the next term, and blocking would be wrong.

### 2.5 Explicitly NOT automated

- Term activation on a date — never. A school closes early for Eid, or extends.
- Invoice generation at midnight — never. A wrong schedule would bill 600 pupils.
- Fee copy without review — never. Money.
- Emailing parents on rollover — out of scope for this build.

---

## 3. Part B — advance payments at the payment terminal

### 3.1 The two real-world orders

```
ORDER 1  (works today)
  advance recorded  →  invoice generated  →  build() draws it  →  PAID

ORDER 2  (broken today)
  invoice generated  →  advance recorded  →  nothing happens  →  invoice stays UNPAID
```

The bursar sees an "unpaid" pupil who has ₦200,000 sitting in credit. That is
the bug to fix.

### 3.2 What the terminal should show

Where the balance is displayed, add a credit line **only when the pupil holds
credit**:

```
Balance to Pay:  ₦84,600.00
┌────────────────────────────────────────────┐
│ Advance available          ₦150,000.00     │
│ ADV-2026-0007 · received 12 Sep 2026 (POS) │
│ Covers: 2 sessions                          │
│ [ Use ₦84,600 from advance ]   ← full width│
└────────────────────────────────────────────┘
```

- If the credit is **less** than the balance, the button reads
  **"Use ₦50,000 from advance"** and the balance is re-rendered after the draw,
  leaving the shortfall for cash/POS/transfer on the same screen.
- If there is **no invoice yet** (preview state), show:
  *"This family holds ₦150,000 in advance. Generating the bill will settle it
  automatically."* — because `build()` already does that.
- If the only advance is **closed** and still holds credit, show
  *"Advance ADV-… is closed (₦X unused) — reopen it to use it"* with a link.
- When the invoice is fully paid **by advance**, the green "Fully Paid" card says
  **"Settled from advance ADV-…"** instead of the generic message.

### 3.3 The action

New route: `POST /finance/payment/{invoiceId}/advance`
(`app_tenant_payment_advance`, `ROLE_BURSAR`, CSRF `payment_advance_{id}`).

It does exactly one thing: `AdvancePaymentService::applyTo($invoice)`, flush,
then

- if a `Payment` was created and the invoice is now `PAID` → redirect to the
  **receipt** (the bursar prints or hands it over; it already prints method
  "Advance" and the audit remark);
- if it was a **partial** draw → redirect back to the terminal with a flash
  naming the credit used and the balance left;
- if nothing was drawn → flash "No advance credit available" and stay put.

**Why a separate endpoint and not a new option in the method dropdown:** the
amount is not free text — it is `min(credit, due)`. Letting it into the same
form invites a typed amount larger than the credit, which `applyTo()` would
silently cap, and it would record the wrong method in the ledger.

### 3.4 When the advance is recorded *after* the invoices exist

**Final decision (28 Nov 2026): one place records money, one place applies it.**

- `/finance/advance` records money received and keeps the proof. It shows the
  outstanding figure as information and links to the payment terminal. It has
  **no** settle button and no "settle on save" tick — the first version had
  both, and they were the friction.
- The **payment terminal** applies credit: each of the pupil's bills can be
  drawn down there, with the same Cash/POS/Transfer screen and a receipt that
  names the advance.
- **Per bill only — decided 28 Nov 2026.** There is deliberately no "use ₦X on
  all unpaid bills" shortcut. One draw = one bill = one receipt, and the receipt
  states which term was settled. A bulk action would either print one receipt
  covering several terms (unnumberable in the ledger) or silently choose an
  order the bursar did not see.
- The automatic draw still runs when an invoice is **created** (Order 1). That
  is the only settlement that happens outside the terminal.
- The two screens use the same `InvoiceRepository::unpaidAcademicForStudent()`
  query, so they cannot disagree about what is owed.

**Proof of payment is mandatory on every advance.** A teller slip, POS printout
or a photo of the signed cash acknowledgement is required before saving — the
form marks it required, and the controller refuses the write without it. The
file is stored under `%proofs_directory%` and listed on the register with a
**📎 Proof** link.

### 3.5 Which invoices may be settled

Proposed default: **ACADEMIC invoices with `balance_due > 0`**, all terms, oldest
first (by term `start_date`, then invoice id). **Store invoices are excluded** —
a store sale is a counter transaction, not school fees.

Alternative to decide: current term only, or one session at a time.

### 3.6 Safety & audit

- The draw-down is already a real `Payment` (`method = ADVANCE`) with a remark
  naming the advance, the date, the method received, the covers note, the
  invoice and the amounts. Nothing about the ledger changes.
- CSRF + `ROLE_BURSAR` + the same pupil access check the terminal uses.
- Double-submit: `applyTo()` recalculates the balance and returns `null` when
  nothing is due, so a second click is a no-op. For true parallel requests the
  apply loop should run inside one transaction; a `SELECT … FOR UPDATE` on the
  advance row is optional hardening (low volume, decide later).
- Reversal: a reversed draw returns the credit automatically (§1.5). The
  reversal reason still has to be typed by the super-admin.
- The remark on a partial draw already states the shortfall — keep that wording
  so an auditor can see why a bill is still owing.

### 3.6b Reversals depend on where the money is (decided 28 Nov 2026)

| Payment method | What a reversal means | What the system does |
|---|---|---|
| **ADVANCE** | The school already holds the cash. Undoing the draw returns the **credit**, it does not send money out. | Reason is **mandatory**. The reversal is stored in `reversal_reason` / `reversed_at` / `reversed_by` — the original note is **not rewritten** (appending made one sentence say “paid from advance … returned to advance”, with a stale “left to pay” figure). `balance()` only counts CONFIRMED rows, so the credit is restored automatically and the invoice reopens. The advance page shows the cancelled draw as **Returned to credit** plus a single line: `Reversed <date> by <actor> — <reason>`. |
| **ONLINE** | The money is with the school via Paystack. A reversal without a gateway refund is a silent reversal — the parent is out of pocket. | Refund through Paystack and store the refund reference; the reversal is refused if the refund cannot be made. (Pending the decision below.) |
| **CASH / POS / TRANSFER** | The money was physically handed back at the desk. | Reverse + optional reason; **no refund record**. Anything about the cash is handled there and then. |

### 3.7 Arrears when the term changes — the rule

Outstanding fees survive a rollover untouched. That is deliberate, and it is the
answer to "what happens to the defaulters?": **nothing moves**.

- A bill belongs to the term it was raised for. Rollover never edits, merges or
  re-dates an invoice.
- The new term always gets its **own** invoice. Never add a "balance b/f" line —
  the same naira would be counted in two terms and every term report would be
  wrong.
- The dashboard's `Outstanding` / debtor count already sums **all** academic
  invoices, so arrears stay counted. Its "Highest debts" list now includes
  `PARTIAL` bills — part-payers are the classic defaulter and used to be hidden.
- The payment terminal shows the active term's bill **and** an *"Older bills
  still owing"* card with one **Collect** link per earlier invoice, because the
  desk is exactly where the confusion was.
- The rollover result prints the school-wide earlier-term arrears (pupils and
  amount) with a link to the debtors report. It **never blocks** the rollover: a
  school must be able to start a term with debt.
- `/finance/reports/debtors?term=all` answers "who owes us money, full stop";
  the term-scoped view stays the default.

### 3.8 Calendar, classes and wording — three facts the code must respect

1. **A new term never changes a pupil's class.** Rollover only moves the active
   term, copies the schedule and (optionally) bills. Promotion is a separate
   action, run when the **session** changes, and it is approved on merit
   (passes). `TuitionInvoiceBuilder` bills the class the pupil is in now, which
   is the whole point: Second Term is the same class, new bill.
2. **Two semesters or three terms — per school.** `school_settings.terms_per_session`
   (2 or 3, default 3), set under **Settings → General → Academic calendar**.
   The rollover reads it to name the next period ("Second Term" / "First
   Semester") and to decide when the session rolls over. A term whose name
   already says "Semester" keeps that word even if the setting changes later.
3. **Pupil or student comes from the school type.** `LearnerWording` says
   *pupil* for Nursery and Primary, *student* for Junior/Senior Secondary,
   Secondary, Combined and College. Every screen should use the `learner` Twig
   global, never a hard-coded word — the rollover screens already do.

### 3.9 Cash received ≠ advance used (decided 28 Nov 2026)

An advance is banked **once**, when it is recorded. Every later draw is a
bookkeeping move against a bill — **no new money**. Both are real, but they must
never be added together, or the cash book will not match the bank statement.

| Figure | What it is | Counts as cash? |
|---|---|---|
| Cash / bank receipts | Confirmed payments with a real channel (cash, transfer, POS, cheque) | **Yes** |
| Advances received | `student_advance` recorded on that day (`received_on`) | **Yes** |
| Advance draws | Confirmed payments with method `ADVANCE` | **No** — banked earlier |
| Claimed, not verified | Pending payments | **No** — not confirmed yet |

- **Daily collections** (`/finance/reports/collections`) shows all four and
  states the cash-in total explicitly: cash/bank + advances received.
- **Payments register** (`/finance/reports/payments`) replaces "Confirmed" with
  *Cash / bank* and *Paid from advance*, so a busier day cannot inflate the bank
  balance.
- **Income statement** keeps `collected` (settlement of this term's bills) but
  adds a memo: how much of the cash column came from advance credit, and the
  cash actually received this term (`income.cashReceived`).
- **Fee reports** (`/finance/reports`, `/finance/reports/classes`) keep advance
  draws inside *Collected* — a bill they settled **is** settled, and
  `outstanding = billed − collected` must not grow — and break the figure down
  by what actually paid it, one row per channel, `Paid from advance` last:

  ```
  COLLECTED — HOW IT CAME IN
  Cash                    ₦0.00
  Bank transfer           ₦0.00
  Paid from advance   ₦67,500.00
  ```

  Zero rows are dropped, so a term paid entirely from credit shows one line.
  `Paid from advance` is not a channel, which is why it is not labelled
  "Advance": the money was banked when the family paid ahead. Advances have
  their own report (`/finance/advance`), linked as **R4** on the fee report.
  Cash-flow figures (money received, for bank reconciliation) do **not** belong
  on this page — they live in the income stream below (29 Nov 2026).

- **Income stream** (`/finance/reports/income-stream`) is the bank's view: every
  naira received in a period, by the date it moved, never by the bill it paid.
  It is the report a bank statement is reconciled against.

  | Source | Date basis | Counts as money in |
  |---|---|---|
  | Payments, method ≠ `ADVANCE`, confirmed | `confirmedAt ?? createdAt` | yes |
  | Advances (`student_advance`) | `received_on` | yes |
  | Refunds paid to a family | `settled_at` | minus |
  | Advance draws (`Paid from advance`) | — | **no** — not on this page at all |

  The rows are **Cash · Bank transfer · POS · Online · Cheque · Advances
  received**, and they add up to the total — so advances are *not* also folded
  into the cash channels, or the same naira would be listed twice.
  `Net banked = received − refunds`. Advance draws are a **fee-report** figure
  (`Paid from advance` in Collected) and are deliberately absent here: that
  money was banked when the advance was received, and applying it to a bill
  moves nothing. Pending slips are excluded — a claim is not money. Screen shows
  the newest 300 receipts; the CSV exports the period.
- **Dashboard** *Collected today / this term* is now **money in only**; advance
  draws appear in the subtitle ("₦X also settled from advance").
- `outstanding = billed − paid` is unchanged: a bill settled from an advance is
  settled, whichever column the money arrived in.

---

## 4. The First Term → Second Term run, end to end (target state)

```
1. 1st term ends
      └─ cron: app:fees:send-term-summaries emails the term summary
      └─ dashboard: red notice "First Term ended — start Second Term"
2. Admin opens the rollover wizard
      ├─ Second Term selected, dates prefilled from resumption_date
      ├─ activate  (First Term deactivated, nothing deleted)
      ├─ copy fee schedule from First Term (+0% or +7.5%), every line
      └─ result screen offers: bill every enrolled pupil
3. Bursar opens the terminal for a pupil
      ├─ invoice already exists and was auto-settled → "Settled from advance"
      ├─ invoice existed before an advance was recorded → "Use ₦X from advance"
      └─ earlier-term bill still owing → "Older bills still owing" + Collect
4. Parent portal shows the bill as PAID / PARTIAL, receipt names the advance
```

---

## 5. Edge cases to handle

| # | Case | Expected |
|---|---|---|
| E1 | Rollover run twice | Second run finds the term active and the schedule present; nothing duplicates |
| E2 | New term has no fee schedule, Step 4 ticked | Refuse with "set the fee schedule first"; bill nobody |
| E3 | Pupil enrolled in the old session only | Reported as skipped (no class for the new term), not billed |
| E4 | Pupil already has an ACADEMIC invoice for the new term | Skipped silently, counted |
| E5 | Advance smaller than the bill | Draw the credit, invoice `PARTIAL`, terminal shows the shortfall |
| E6 | Advance larger than all bills | Draw what is due; the remainder stays in credit |
| E7 | Two advances for one pupil | Oldest open with credit is used first (`openAdvanceFor` already does this) |
| E8 | Advance closed with credit | Not drawn; terminal says closed + "reopen" |
| E9 | Store invoice exists | Never settled by the "outstanding bills" action |
| E10 | Discounted bill | The draw is capped by `getBalanceDue()` (net of discount) — already correct |
| E11 | Draw-down reversed | Credit returns to the advance; invoice recomputes from remaining CONFIRMED rows |
| E12 | No active term at all | Terminal already blocks; rollover CTA creates one |
| E13 | Percentage increase produces kobo | Round to the naira, show the rounded figure in the preview before writing |
| E14 | Fee copy to a term that already has rows | Explicit "skip" or "replace" choice; never a silent merge |

---

## 6. Decisions — ACCEPTED by the owner, 28 Nov 2026

All recommendations below were approved as written. They are the build contract;
this section is no longer a question list.

| ID | Decision | Adopted |
|---|---|---|
| **D1** | Trigger for the rollover notice | End date passed **plus** a 14-day warning before it |
| **D2** | Who may run the wizard | **ROLE_ADMIN** only; bursar sees a read-only note |
| **D3** | Fee copy on rollover | Inside the wizard, with a live preview and a manual "copy" step |
| **D4** | Advance recorded after invoices exist | **Terminal applies it.** The advance page only records, with proof. No settle button, no settle-on-save tick |
| **D5** | Invoices an advance may settle | **ACADEMIC only**, all terms, oldest term first; store excluded |
| **D6** | Bulk invoice generation | Optional step 4 of the wizard, idempotent, with a skip report |
| **D7** | Parents see their advance balance | **Yes**, read-only on their finance page |
| **D8** | Block payments on an old term | **No** — no `closed_at` in this build |
| **D9** | Percentage increase on fee copy | **Yes**, default 0%, naira-rounded, previewed |
| **D10** | Receipt for an advance draw | Redirect to the receipt after a draw |

---

## 7. Suggested build order

**Phase 1 — advance at the terminal (smallest, fixes a live bug)**

1. Terminal: compute and pass the pupil's open advance + balance.
2. Credit card block + "Use ₦X from advance" (full / partial / closed states).
3. `POST /finance/payment/{invoiceId}/advance` + CSRF + receipt redirect.
4. "Settled from advance ADV-…" on the fully-paid card.
5. Tests: full cover, partial cover, no credit, closed credit, double click.

**Phase 2 — applying credit at the terminal**

6. Count + total outstanding ACADEMIC invoices (oldest first) on the advance screens.
7. The settle action (loop `applyTo`), result card, audit trail.
8. Optional tick on the record form (D4).

**Phase 3 — term rollover wizard**

9. Term-end detection + notice (dashboard and `/academic`).
10. Wizard step 1–2: pick/create next term, activate (reuse `deactivateAll`).
11. Wizard step 3: fee-schedule copy with preview, % increase, skip/replace.
12. Wizard step 4: bulk `TuitionInvoiceBuilder::build()` with a skip report.

**Phase 4 — polish**

13. End-of-term summary + rollover notice ordering (summary first, then rollover).
14. Parent read-only advance balance (D7).
15. Playbook/manual updates.

---

## 8. Files that will change (for sizing only, not started)

| Area | File |
|---|---|
| Terminal controller | `src/Controller/Tenant/PaymentController.php` (`terminal()`, new `advance()` action) |
| Terminal view | `templates/tenant/payment/terminal.html.twig` |
| Advance controller | `src/Controller/Tenant/AdvancePaymentController.php` (outstanding totals + settle action) |
| Advance service | `src/Service/Finance/AdvancePaymentService.php` (`applyTo()`, `outstandingInvoices()`) |
| Academic controller | `src/Controller/Tenant/AcademicController.php` (rollover routes) |
| New rollover service | `src/Service/Finance/TermRolloverService.php` (copy schedule, bulk bill) |
| Fee structure | `src/Entity/Tenant/FeeStructure.php` (copy helper, or service-side) |
| Academic views | `templates/tenant/academic/rollover.html.twig`, `index.html.twig` |
| Dashboard | `src/Service/Dashboard/DashboardDataProvider.php` + `templates/tenant/dashboard/*` |
| Docs | `docs/manual/BURSAR-PLAYBOOK.md`, this file |

No entity change is required for Phase 1–2. Phase 3 may need `Term.closed_at`
only if D8 says yes. No new columns → no `app:tenant:update-schema` for Phase 1.

---

## 9. Testing plan

- **Unit:** `AdvancePaymentService` — full cover, partial cover, closed advance,
  spent advance, double apply, reversal returns credit.
- **Unit:** fee copy — percentage rounding, skip `SESSION`, replace vs skip,
  copy twice does not duplicate.
- **Functional:** terminal as bursar on an invoice that predates the advance;
  as admin → 403 on the advance action; CSRF missing → flash, no payment.
- **Mobile:** 320px and 360px on the terminal credit card and the rollover
  wizard — no horizontal scroll, every button ≥ 44px, primary actions full
  width.
- **Regression:** Order 1 (advance before invoice) still auto-settles; no
  duplicate draw when the wizard bills a pupil who already has a bill.
