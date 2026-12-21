# Upgrade plan — Dec 2026 (discussion only)

> **Status: IMPLEMENTED (all as recommended).** Built and tested: PHPUnit suite
> green (204 tests), Twig/YAML/container lint clean, new routes registered.
> The original decision list is kept in §8 for the record.
>
> **Live server cleanup (workstream B1):** still a manual step — follow the table
> map in §B.1 (only the wrong term's `invoice` rows, after confirming no
> `CONFIRMED` payment exists). After this code is deployed, press **Bill the roll**
> on that term and the pupils are flipped to returning automatically.

| # | Workstream | Short version |
|---|---|---|
| **A** | New intake → Returning on term rollover | A pupil already on the roll must be billed as **Returning** in the next term, never as a new intake again. |
| **B** | Cleaning the live server + guarded **Delete term** | Exact tables to inspect/remove by hand today (no SQL from me), plus a safe in-app "Delete term" action for the future. |
| **C** | Carry over teachers & leaders | Subject teachers, form teachers, HODs and Year Group Masters follow into the new term/session automatically. |
| **D** | Expenses page as tabs | "Record" | "Transactions" tabs, with totals, mobile-first. |
| **E** | Daily **Income statement** (day book) | Day-by-day money received (pupil · admission no. · class) vs expenditure (sub-head · description), with daily and period totals. |
| **F** | Landing pages | Bump the "Edus 2.0" version and put **every shipped feature** on the home page and the features/pricing pages. |

---

## A. New intake → Returning on term rollover (the live bug)

### A.1 What happens today (verified in code)

| Place | File | Behaviour |
|---|---|---|
| Bulk billing for a term | `App\Service\Finance\TermRolloverService::billAll()` | Calls `TuitionInvoiceBuilder::build(..., $student->getStudentType())`. The pupil's **stored** type is `NEW` from admission and nothing ever changes it on rollover. |
| Pricing rule | `App\Service\Finance\TuitionInvoiceBuilder::quote()` | `ONETIME` items (uniform, books, ID card, admission form) are skipped **only** when the type is `RETURNING`. Wrong type ⇒ they are billed again in Second Term. |
| Changing a type by hand | `App\Service\Students\StudentTypeService::change()` | Re-prices **every** academic invoice the pupil has — including First Term. Using it during rollover would strip the uniform off the *first* bill, which is also wrong. |
| Promotion (new session) | `App\Controller\Tenant\EnrollmentController::autoGenerateInvoice()` | Has its **own** invoice loop and never looks at `frequency` or `studentType` at all, so promotion ignores both `ONETIME` and `SESSION` rules. |

**Conclusion:** the type field is doing two jobs — "was this pupil new when they joined?" and "is this pupil new **this term**?" — and nothing flips it between terms.

### A.2 The rule I propose

> **A pupil with any prior bill or enrolment is `RETURNING` for every later term.
> "Prior" means: any ACADEMIC invoice, or any enrolment, attached to a term
> other than the term being billed.**

Implementation shape:

1. New method on `TermRolloverService` (e.g. `markReturningFor(Term $target): array`)
   — iterates the same roll that `billAll()` bills and, for each pupil whose
   stored type is `NEW` and who has **prior** history, sets `studentType = RETURNING`.
   - **No re-pricing of old invoices.** It writes the field only.
   - Idempotent; never flips `RETURNING → NEW`.
   - Pupils whose first and only invoice is for the target term stay `NEW`.
2. `billAll($term)` calls it **before** building invoices, so `build()` receives
   `RETURNING` and the `ONETIME` items are skipped by the existing, tested rule.
3. Rollover wizard + result screen report it: *"N pupils moved from New intake
   to Returning. M pupils remain new intake this term."*
4. Same rule applied during promotion (new session) — see A.4.

### A.3 Edge cases

| Case | Result |
|---|---|
| Pupil admitted in First Term, billed then | `RETURNING` in Second Term. First Term bill keeps its uniform line. |
| Pupil admitted mid-session (Second Term) with a Second Term bill | `RETURNING` in Third Term. |
| Pupil admitted **in** Second Term, no prior term | stays `NEW`; Second Term bill keeps one-time items. |
| Term is re-billed (billAll run twice) | second run finds invoices already exist; type flip is a no-op. |
| First Term invoice was deleted by mistake | they still have an Enrolment in First Term, so they still count as prior. |
| A pupil had a store invoice only | does **not** count as prior (store is not an academic term). |
| Rollover into a new session | Promotion's enrolment in the new session is *not* prior; the old session's enrolment/invoice is. |

### A.4 Related fix (small, worth doing in the same change)

`EnrollmentController::autoGenerateInvoice()` is a second copy of the billing
loop and ignores frequency/type entirely. It should call the one builder,
`TuitionInvoiceBuilder::build($student, $classroom, $term, $studentType)`, like
every other path. That is what makes promotion bill returning pupils correctly.

### A.5 Tests

Extend `tests/Service/Finance/TermRolloverServiceTest.php`: returning flip,
new pupil untouched, old bill not repriced, idempotent second run.

---

## B. Cleaning the live server + a guarded "Delete term"

### B.1 Immediate live cleanup — which tables, in which order

You asked not to be given any DELETE statement, only the tables to go to
yourself. Here is the map.

```
term (the wrongly activated term — id)
  ├─ invoice                         ← the bills to remove (ONE ROW PER PUPIL)
  │    ├─ invoice_item               ← the lines; FK invoice_id ON DELETE CASCADE
  │    ├─ payment                    ← money received; FK invoice_id ON DELETE SET NULL  ⚠️
  │    ├─ payment_intent             ← online attempts; FK invoice_id ON DELETE SET NULL
  │    └─ account_credit             ← unmatched transfer applied; FK invoice_id ON DELETE SET NULL
  ├─ fee_structure                   ← the fee schedule for this term (KEEP if re-billing the same term)
  ├─ subject_teacher / form_teacher  ← only if the term was activated and staff assigned
  └─ student.student_type            ← the field that caused the wrong bill
```

**Step 1 — find the term id**

In phpMyAdmin, open the school's database → `term` table → note the `id` of the
term you wrongly billed (e.g. Second Term). Also note its `session_id`.

**Step 2 — check the invoices are unpaid**

Open `invoice`, filter/browse to rows where `term_id` = that id. For **every**
row: `paid_amount` must be `0.00` and `status` should read `UNPAID` (a fully
discounted zero-value bill may read `PAID` with `total_amount = 0.00` — check
the amount, not just the word).

**Step 3 — check no money is attached (the critical check)**

Open the `payment` table and look for rows whose `invoice_id` is one of the ids
you noted. Search the `invoice_id` column. There must be **none** with
`status = CONFIRMED`.

- If a CONFIRMED payment exists — including an **advance draw** — do **not**
  delete the invoice. Reverse that payment in the app first:
  **Finance → Payment Terminal / Payment Register → Reverse** (an advance
  reversal automatically returns the credit to the advance).
- A reversed row stays in `payment` with `status = CANCELLED`. Reports ignore
  it (they count `CONFIRMED` only). If you then delete the invoice, its
  `invoice_id` is set to NULL by the database — harmless but an orphan. Leave
  it, or remove that CANCELLED row (never a CONFIRMED one).

Also glance at `payment_intent` and `account_credit` for those invoice ids
(`invoice_id` column). They are attempts/unmatched transfers, not fees, and are
safe to leave.

**Step 4 — remove the invoices**

In `invoice`, select the rows with that `term_id` and delete them.
`invoice_item` rows go automatically (`ON DELETE CASCADE`). If the live
database's foreign key was created without cascade, the delete fails with an FK
error; in that case delete the matching `invoice_item` rows first (their
`invoice_id` is in your list).

**Step 5 — do NOT touch**

- `student_advance` (the credit stays — reversing the draw returned it).
- `payment` rows with `status = CONFIRMED` (there should be none for these bills).
- The `term` and `fee_structure` rows if you intend to **re-bill the same
  term** — keeping them means "Bill the roll" can regenerate right away.

**Step 6 — re-bill (after the code fix ships)**

Deploy workstream A, then open **Sessions & Terms** (`/academic`) and press
**Bill the roll** for that term. The fixed code flips the pupils to `RETURNING`
before building, so the new bills contain no one-time items. You do **not**
need to edit `student.student_type` by hand.

**If you would rather delete the whole term instead** (and recreate it from
scratch), the same checks apply, and additionally: `fee_structure`,
`subject_teacher`, `form_teacher` rows for that term must go too, and the term
cannot be the active one. This is exactly what the feature in B.2 does — I
recommend using that rather than hand-deleting a term.

### B.2 Proposed feature: "Delete term" (guarded)

In **Sessions & Terms** (`/academic`), each term card gets a **Delete term**
action (admin only), opening a confirmation screen that states exactly what
will be removed and what blocks it.

**It refuses when:**

1. the term is **active** — *"Make another term active first."*
2. **any CONFIRMED payment** exists against any of its invoices (including
   advance draws) — *"N payments worth ₦X are recorded. Reverse them first."*
3. it carries **pupil records**: any results (`result_component_score`,
   `result_approval`, `assessment_scheme`), attendance
   (`attendance_register`, `student_term_attendance`), behaviour ratings,
   term remarks, report archive/verification/share tokens/result prints, or a
   fees-import batch. Those are history, not a billing mistake.

**When allowed, it deletes (in one transaction):**

- non-confirmed payment rows (CANCELLED / PENDING / DECLINED) linked to the
  term's invoices
- the term's invoices (`invoice_item` follows) and `fee_structure` rows
- the term's `subject_teacher` and `form_teacher` assignments
- the term itself

**It logs** the actor, the term, and the counts removed. The confirmation
screen says plainly: *"Every invoice and fee row for this term will be deleted.
Pupils are not deleted."*

Then the admin creates the term again via the rollover wizard (copy schedule →
carry staff → renew bill) — or uses "Bill the roll" on the existing term.

---

## C. Carry over teachers & leaders to the new term

### C.1 What is per-term and what is per-session (verified)

| Assignment | Entity / table | Scope |
|---|---|---|
| Subject teachers | `SubjectTeacher` / `subject_teacher` | **per term** (staff + subject + classroom + term) |
| Form teachers | `FormTeacher` / `form_teacher` | **per term** (staff + classroom + term) |
| HOD (department head) | `DepartmentHead` / `department_head` | **per session** (staff + department + session) |
| Year Group Master | `YearGroupMaster` / `year_group_master` | **per session** (staff + year group + session) |

So HODs and Year Group Masters already survive a First → Second rollover (same
session). They are only lost when the school rolls into a **new session** —
which is exactly when their dashboard persona and approval rights disappear.

### C.2 Proposed carry-over

`TermRolloverService::carryStaff(Term $source, Term $target): array`

| From | To | Rule |
|---|---|---|
| `subject_teacher` rows of `source` term | `target` term | copy each (staff, subject, classroom); skip if the same row exists |
| `form_teacher` rows of `source` term | `target` term | copy each (staff, classroom); skip existing |
| `department_head` rows of `source` **session** | `target` session | **only when the session changes**; copy (staff, department), skip existing |
| `year_group_master` rows of `source` **session** | `target` session | **only when the session changes**; copy (staff, year group), skip existing |

Never deletes or edits the source rows; idempotent; one flush; returns counts.

### C.3 Where it runs

- **Rollover wizard** (`/academic/term/{id}/rollover`): a checkbox on by
  default — *"Carry over teachers and leaders"* — with a line naming the counts
  (`42 subject assignments · 12 form teachers`, and on session roll `3 HODs ·
  2 year-group masters`). The result screen reports what was copied.
- **"Add term"** form in `/academic`: when *Set as Active* is ticked, offer the
  same checkbox, copying from the previously active term (best effort if none).
- Both go through the one service method so they cannot drift.

---

## D. Expenses page — tabs

Today `/finance/expenses` is one long page: entry form on the left, recent
transactions on the right, a total-spent figure at the top. It works, but on a
phone it is form-then-list and the total is the only summary.

Proposal — same pattern as the Scholarship Board (`/finance/discounts/assign?tab=`)
and the Advance register (`/finance/advance?tab=`):

```
┌───────────────────────────────────────────────┐
│ Expense Manager               Manage categories│
│ Record costs for the school                   │
├───────────────────────┬───────────────────────┤
│ Record expense        │ Transactions (N)      │
├───────────────────────┴───────────────────────┤
│ Totals strip: Total spent · This month · This term │
└───────────────────────────────────────────────┘
```

- **Tab 1 — Record expense**: the existing form (date, category, title, amount,
  payee, method, note, receipt) — full width on a phone, one column.
- **Tab 2 — Transactions**: the register/list. Search + category + date-range
  filters (same query-param rules as the other registers — empty values cast to
  int, never `getInt`). Each row: date, category badge (the sub-head), title,
  payee, method, receipt link, amount. Totals for the filtered set.
- Totals strip on both tabs: **Total spent (all time)**, **this month**,
  **this term**. Money sums live in a service, not in Twig.
- "Manage categories" stays one tap away (header link; optionally a third tab).
- Server picks the opening tab (`?tab=form|list`, default `form`); saving lands
  on `?tab=list` so the new row is visible.
- Mobile-first: tab strip is a 2-column grid of 44px targets; cards up to `lg`;
  the desktop table inside `overflow-x-auto` with `min-w-[640px]`.

---

## E. Daily Income statement (the "day book")

### E.1 What it is

A new report page — **Income statement** — that reads like a cash book:

```
SATURDAY 21 DEC 2026            Received ₦212,500.00 · Spent ₦48,000.00 · Net ₦164,500.00
  IN   Musa Oyelaran · ADM/2026/0001 · JSS 1A
       INV-2026-0042 · Cash                                     +₦52,500.00
  IN   Safiya Yakubu · ADM/2026/0007 · SS 1B
       INV-2026-0045 · Bank transfer                           +₦160,000.00
  OUT  Maintenance · Repair of JSS 1B roof (paid to Adamu)      -₦30,000.00
  OUT  Transport · Diesel for the bus                            -₦18,000.00
```

### E.2 The rows

**Money in** — each row is a real receipt, ordered by when the money arrived
(`confirmedAt ?? createdAt`):

- **Description**: `Full name · admission number · class` (for a store sale /
  walk-in: `Walk-in customer · Store sale`); second line: invoice number and
  channel (Cash / Bank transfer / POS / Online / Cheque).
- **Amount**: positive.
- Advance draws (`method = ADVANCE`) are **not** rows — a draw is bookkeeping,
  the cash came in when the advance was recorded (this is the rule already
  applied by the Income Stream report).
- Pending, declined and reversed payments are **not** rows.

**Money out** — each row is an `expense` row by `expense_date`:

- **Sub-head (account)**: the expense category (e.g. *Maintenance*, *Utilities*,
  *Salary*).
- **Description**: the expense title (e.g. *Repair of JSS 1B roof*) and payee
  when set.
- **Amount**: negative.

### E.3 Totals

- Per day: **Received**, **Spent**, **Net** in the day header.
- For the period (top cards): **Total received**, **Total expenditure**, **Net**,
  and **number of receipts / expenses**.
- Nothing is summed in Twig — a new `App\Service\Finance\IncomeStatementService`
  returns the days, rows and totals.

### E.4 Filters, export, navigation

- **From / To** date inputs, defaulting to the active term's dates (same as
  Income & Expenditure), plus quick chips: **Today · This week · This month · This term**.
- CSV export of the same rows; a Print button (plain print CSS, no PDF needed
  unless you want one later).
- New route `GET /finance/report/income-statement` (`ROLE_BURSAR`) in
  `ReportController`, nav **Reports → Income statement** (next to Income &
  Expenditure). Mobile layout: one card per row grouped under day headers, no
  sideways scroll.

### E.5 What counts as "money received" — needs your call (§8 D10)

You said "any incoming payment through invoices". The strictest reading is
academic + store invoice receipts only. My recommendation is to include **all
money that actually arrived** so the day's total equals the bank/cash position:
invoice payments (academic + store), application fees, advances received, less
refunds paid out. Pending slips are never included.

---

## F. Landing pages — version bump + complete feature coverage

### F.1 Version label

The site currently says **Edus 2.0** in the home page (title, announcement bar,
hero badge, "journey" card, the "upgrade" section, closing CTA, footer link)
and in the features page ("what's new in the Edus 2.0 upgrade").

- I suggest writing the version **once** — a `%app.version%` parameter surfaced
  as a Twig global — so the next bump is one edit.
- **Your exact wording was ambiguous in dictation** ("seven zero seven / two
  two zero point zero seven"): options are **`Edus 2.7`**, **`Edus 2.7.0`**,
  **`Edus 7.0.7`**, **`Edus 2026.07`**. My recommendation: **Edus 2.7** (reads
  as a natural successor to 2.0). See §8 D13.

### F.2 Features that are shipped but not yet sold on the landing pages

I compared the home page, features page and pricing page against the live nav /
routes. The gap list (all **shipped**, safe to claim once the new work in A–E
ships too):

| Area | Shipped feature not (or barely) on the landing pages |
|---|---|
| Term management | **Term rollover wizard** — copy the fee schedule with a live % preview, activate, bill the roll, see earlier arrears; *plus* teacher/leader carry-over and the returning-pupil fix (A & C) once shipped |
| Billing rules | **New intake vs Returning pricing** — one-time items only billed to new intakes; fee matrix priced separately for returning/new; re-pricing on type change |
| Payments | **Online payments (Paystack)** — parent pays from the dashboard or invoice, auto-confirmed, receipt; "pay online" per-invoice; bank-transfer slips still supported |
| Payments | **Advance payments / family credit** — record with proof, draw at the terminal per bill, reverse returns the credit |
| Payments | **Refunds** — online refund request → approve → paid with bank reference |
| Payments | **Unmatched transfers** inbox, **online payments ledger**, **payment register**, **reconciliation**, **daily collections**, **income stream** |
| Reporting | **Discount & waiver report** (rule/class/state filters, five states), **application-fee report**, **class fee status matrix**, **fee summary PDF** |
| Reporting | **Expenses** with categories, payee, method, receipt upload, tabs (D) and the **daily income statement** (E) once built |
| Finance setup | **Fees import** (opening balances CSV, batch history) — not the same thing as bulk enrolment |
| Documents | **Admission letter PDF** (QR-verified, fee breakdown + school documents appendix), **student statement PDF**, **term summary PDF**, **school documents** pages (rules & regulations on the school website), **share links** |
| Admissions | **Pay-before-form application fee**, email verification, document preview in the bursar's review, accept/send-back reasons, application status timeline |
| Parent portal | **Pay online**, **download statement PDF**, **admission letter**, **reset/forgot password**, **login by phone number** (parents forget emails) |
| Staff & security | **Staff CSV import**, forced password change on first sign-in, self-service account (own email/password), **staff-parent dual logins / portal switch**, password reset |
| Results | **Result printing** (blank score sheets, batch class print), transcripts, archive, **performance packs** (already partly on the docs section) |
| Store | **Class-targeted products**, store charge vs walk-in cash sale, stock deduction (partly there) |
| Attendance | **Manual attendance** for teachers/admin (the daily register is for form teachers) |

### F.3 How I would add them

1. **Home page (`landlord/home/index.html.twig`)**
   - Bump the version everywhere it appears (F.1).
   - Add the new features to the **"What's new"** grid (rollover, returning-pupil
     billing, teacher carry-over, daily income statement, online payments).
   - Extend the **10-suite catalogue**: finance gets Online payments, Advance
     credit, Refunds, Fees import, Reconciliation, Discount report, Income
     statement; admissions gets the admission letter; parent portal gets online
     pay + statement PDF; documents gets school documents; academic gets rollover
     + carry-over.
   - Extend the **module marquee** list with the new terms.
   - Add 2–4 extra tiles to the dark "and there's more" bento (e.g. Online
     payments, Advance credit, Mobile-first, Parent login by phone).
2. **Features page (`features.html.twig`)** — add deep-dive sections (currently
   13) for the missing suites: Term rollover & billing rules, Online payments &
   family credit, Reporting & day book, Admission letter & school documents.
   Update the "What's new" callout to the new version.
3. **Pricing page** — only if a claim changes (prices come from
   `PricingCatalog`; never type a price in a template). Check that the feature
   list there does not contradict the new copy.
4. **`FEATURES.md`** at the repo root — mirror the same additions (repo rule:
   product catalogue and landing page move together).
5. **Guardrails**
   - Do **not** claim A–E until they are actually deployed (marketing must not
     run ahead of the build).
   - Keep the published trust stats (`100+ schools / ₦500M+ / 10k+ parents`).
   - No "free trial" / "14 days" (it is **Try a Term**).
   - Screenshots: reuse existing captures; where a screen visibly changed,
     note it for a re-shoot (I cannot capture them from here).
   - Keep the footer/nav links and the manual link in step; the user manual is
     a separate versioned document (2.0) — decide in §8 D14 whether to bump it.

---

## G. Files this would touch (when approved)

| Workstream | Files |
|---|---|
| A | `src/Service/Finance/TermRolloverService.php`, `src/Service/Finance/TuitionInvoiceBuilder.php` (no change likely), `src/Controller/Tenant/EnrollmentController.php`, `templates/tenant/academic/rollover*.twig`, tests |
| B | `src/Controller/Tenant/AcademicController.php` (new delete action), `templates/tenant/academic/index.html.twig` (+ confirmation template), possibly a small `TermDeletionService` |
| C | `src/Service/Finance/TermRolloverService.php` (staff carry-over), `src/Controller/Tenant/AcademicController.php`, rollover + new-term templates |
| D | `src/Controller/Tenant/ExpenseController.php`, `templates/tenant/expense/index.html.twig` |
| E | new `src/Service/Finance/IncomeStatementService.php`, `src/Controller/Tenant/ReportController.php`, new `templates/tenant/report/income_statement.html.twig`, `templates/base.html.twig` (nav item) |
| F | `templates/landlord/home/{index,features,pricing,_nav,_footer}.html.twig`, `FEATURES.md`, `config/services.yaml` (version parameter, if approved) |

> No schema change is needed for A–E: every column already exists
> (`student.student_type`, the assignment tables, `expense`, `payment`,
> `invoice`). So no `app:tenant:update-schema` run is required for these.

---

## H. Decisions (all accepted as recommended — "PROCEED")

| # | Question | My recommendation |
|---|---|---|
| **D1** | When does NEW → RETURNING happen? Automatically on rollover/billing, or as a separate wizard step? | **Automatic** in `billAll()` (and on promotion) — with the count shown on the rollover screens. |
| **D2** | What counts as "prior history"? | Any **ACADEMIC invoice or enrolment for a different term**. Store invoices do not count. |
| **D3** | Live cleanup now: delete only the wrong term's invoices (keep term + fee schedule), or wait for the Delete-term feature? | **Delete only the invoices** now (table map in §B.1), keep the term and schedule; re-bill after the code ships. Use Delete-term afterwards for future mistakes. |
| **D4** | Delete-term guard: block on any payment row, or only on CONFIRMED payments? | Block on **CONFIRMED only**; remove CANCELLED/PENDING/DECLINED rows with the term and log it. |
| **D5** | Delete-term scope: block when results/attendance/remarks/reports exist? | **Yes, block** — those are pupil records. Delete only invoices, fee structure, teacher assignments and non-confirmed payments. |
| **D6** | Teacher carry-over: default on, and copy HOD/Year Group Master only when the session changes? | **Yes** to both. |
| **D7** | Also carry over when a term is added in "Add term" and set active? | **Yes**, with a ticked checkbox, from the previously active term. |
| **D8** | Expenses tabs: names and contents. | **Record expense** | **Transactions (N)**, with the totals strip above both; **Manage categories** as a header link. |
| **D9** | Income statement: which money-in rows? | **Everything that actually arrived** — invoice payments (academic + store), application fees, advances received, refunds as negatives; exclude advance draws. |
| **D10** | Income statement placement. | New page **`/finance/report/income-statement`**, **Reports → Income statement**; keep Income & Expenditure as the period summary. |
| **D11** | Income statement default period. | **Active term dates** (same as Income & Expenditure), with a **Today** quick chip. |
| **D12** | Exact version label. | **`Edus 2.7`**, written once as `%app.version%`. |
| **D13** | Landing copy: add all shipped features now, or only after A–E ship? | **After A–E ship**, in one marketing release. |

---

## I. Suggested build order

1. **A** (returning-pupil fix + promotion using the one builder) — removes the live billing error.
2. **B2** (guarded Delete term) — gives you a safe in-app cleanup tool; B1 is done by hand on live.
3. **C** (teacher/leader carry-over) — small, same service and wizard.
4. **D** (expenses tabs) — template + controller only.
5. **E** (income statement service + page + nav).
6. **F** (landing version + full feature coverage + `FEATURES.md`), after 1–5 are deployed.

**Verification for each:** PHPUnit service tests, `php -l` on touched PHP,
`lint:twig`, and the mobile checks from the repo instructions — no horizontal
scroll at 320px/360px, 44px tap targets, 16px inputs, tables wrapped in
`overflow-x-auto`.

---

*Tell me which decisions to change (or "all as recommended") and I will start
with workstream A.*
