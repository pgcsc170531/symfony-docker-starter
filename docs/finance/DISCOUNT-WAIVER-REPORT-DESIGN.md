# Discount & Waiver Report — design discussion

**Status:** implemented 6 Dec 2026 — phases 1–2 live on `/finance/reports/discounts`
**Owner:** bursary / finance
**Date:** 2026-12-06
**Supersedes:** nothing (extends R7 in `docs/payments/FEES-REPORTING-DESIGN.md`)

> Goal in one line: **one screen that answers "who is on this discount, what did it
> actually save them this term, and is the money on the bill the same as the rule we
> think they are on?"** — with the rule as the primary filter.

---

## 1. What exists today

| Piece | Where | What it does |
|---|---|---|
| Discount **rule** | `src/Entity/Tenant/DiscountType.php` | `name`, `mode` (`PERCENTAGE` \| `FIXED`), `value`, `appliesToAll` (tuition-only vs whole bill) |
| Award to a pupil | `src/Entity/Tenant/StudentDiscount.php` | **one** rule per pupil (`student → discountType`) |
| Pricing engine | `src/Service/Finance/DiscountCalculator.php` | tuition-only base unless the rule says `appliesToAll`; produces the invoice label text |
| Re-pricer | `src/Service/Finance/DiscountRepricer.php` | applies/removes a rule on still-open bills; `summary()` gives gross/discount/net/in-sync per open invoice |
| Rule + board screens | `src/Controller/Tenant/DiscountController.php` | `/finance/discounts/types` (CRUD rules), `/finance/discounts/assign` (Scholarship Board) |
| Money snapshot | `Invoice.discount_applied`, `Invoice.discount_label` | what the bill **actually** took off, and the rule name **as it was at pricing time** |
| Existing report | `/finance/reports/discounts` → `FeeReportService::discountReport()` + `templates/tenant/report/fees/discounts.html.twig` | term-scoped list of every assignment: pupil, class, rule, value, ₦ applied, invoice link. **No rule filter, no per-rule totals, no state filter, no export.** |

So the raw material is all there. This is a **reporting gap**, not a data-model gap —
except where §5 says otherwise.

---

## 2. What is being asked for

1. A **detailed report** on discounts/waivers.
2. The **list of pupils on a discount**.
3. **Filter by discount rule** (and, implicitly, everything that follows from it:
   how many pupils, how much in total, which classes, which terms).

---

## 3. The three truths a discount report must keep separate

This is the crux of the design. A discount exists in **three different places**, and a
report that blurs them will lie to the bursar:

| Truth | Lives in | Answers |
|---|---|---|
| **Entitlement now** | `student_discount` → `discount_type` | "Is this child entitled to a discount today, and which one?" |
| **Money on the bill** | `invoice.discount_applied` | "How much was actually taken off this term's bill?" |
| **Wording on the bill** | `invoice.discount_label` | "What were the parents told?" (snapshot of the rule name at pricing time) |

These diverge in real life, and the divergences are exactly what a detail report is
for:

| State | How it happens | What the report must show |
|---|---|---|
| **Applied** | rule assigned, invoice priced, `discount_applied > 0` | normal row |
| **Assigned — not billed** | rule assigned, no academic invoice for the term | amber row, counted in "no invoice yet" |
| **Assigned — zero waiver** | billed, but every line is a levy/uniform and the rule is tuition-only → base is ₦0 | amber row, "rule scope matches no line" — *this is the silent failure that looks identical to a working award* |
| **Orphan on invoice** | award removed after billing; the invoice still carries money off | row flagged "applied on invoice", rule unknown |
| **Renamed after billing** | rule renamed/edited; invoice label still says the old name | row shows *current* rule + "billed as: …" drift note |

A good report is essentially a **reconciliation between the first truth and the
second**, with the third as evidence. That framing is the main design proposal here.

---

## 4. Proposed shape of the screen

### 4.1 Entry point

Extend the **existing** page (`/finance/reports/discounts`, R7) rather than build a
second one. The Scholarship Board (`/finance/discounts/assign`) remains the place to
**act**; this page is the place to **read the money**. Two screens, two jobs, no
duplication of state.

```
Finance › Reports › Discounts & waivers
                                        Term [2025/2026 · First ▾]   Rule [All rules ▾]   [Export CSV]
┌──────────────────────────────────────────────────────────────────────────────────────┐
│ ₦1,240,000 waived │ 63 pupils │ 4 not billed │ 2 zero-waiver │ 1 orphan │            │
└──────────────────────────────────────────────────────────────────────────────────────┘
Rule breakdown  (click a row to filter the list below)
┌────────────────────────┬─────────┬────────┬──────────┬─────────┬───────────────┐
│ Rule                   │ Scope   │ Pupils │ Billed   │ Waived  │ % of waived   │
├────────────────────────┼─────────┼────────┼──────────┼─────────┼───────────────┤
│ Staff Child 50%        │ Tuition │  18    │ 18       │ ₦612,000│ 49%           │
│ Sibling Rebate ₦5,000  │ Tuition │  31    │ 30       │ ₦150,000│ 12%           │
│ Full Scholarship 100%  │ All     │   4    │  4       │ ₦478,000│ 39%           │
│ Legacy (invoice only)  │ —       │   1    │  1       │ ₦ 12,000│  1%           │
└────────────────────────┴─────────┴────────┴──────────┴─────────┴───────────────┘

Pupils  [search…]  Class [All ▾]  State [All ▾]
┌─────────────────────┬────────┬──────────────┬────────┬──────────┬──────────┬──────────┬────────┐
│ Pupil               │ Class  │ Rule         │ Value  │ Applied  │ Bill     │ Bill net │ State  │
├─────────────────────┼────────┼──────────────┼────────┼──────────┼──────────┼──────────┼────────┤
│ Ada Obi  APP/26/001 │ JSS 1A │ Staff Child  │ 50%    │ ₦34,000  │ ₦42,000  │ ₦8,000   │ ●      │
│ …                   │        │              │        │          │          │          │        │
└─────────────────────┴────────┴──────────────┴────────┴──────────┴──────────┴──────────┴────────┘
```

### 4.2 Filters (all GET, bookmarkable, same pattern as `_term_filter.html.twig`)

| Filter | Values | Default |
|---|---|---|
| **Term** | all terms | active term (existing behaviour) |
| **Rule** | every `DiscountType` + *All rules* + *Invoice-only (no active award)* | All |
| **Class** | all classrooms | All |
| **State** | All / Applied / Not billed / Zero waiver / Orphan / Renamed | All |
| **Search** | name or admission number | — |

Rule stays a query parameter (`?rule=3`), so the rule-breakdown table rows are just
links and the back button works.

### 4.3 Row columns

Pupil (name, admission no., guardian phone), Class, Rule, Value (`50%` / `₦5,000`),
Scope (Tuition / All fees), **Applied ₦**, gross of the discountable base, net bill,
invoice number + status (links to the invoice), **State** badge.

Two money numbers matter and they are not the same: *what was waived* (`applied`) and
*what it was waived from* (the tuition base / gross). Without the second, a "₦0
waived" row is unreadable — you cannot tell whether the rule failed or the child
simply had nothing to discount.

### 4.4 Totals

When a rule is selected the top strip becomes that rule's totals (pupils, billed,
waived, average per pupil, effective % of the discountable base). That is the
"detail report on one discount rule" view — same screen, filtered.

---

## 5. Decisions to settle before code

| # | Question | Options | Recommendation |
|---|---|---|---|
| **D1** | Where does the rule filter read the rule from — the **award** or the **invoice label**? | (a) award only (b) label only (c) both, with drift flagged | **(c)** — filter and group by the *current award*; show invoice-only rows as their own "Legacy (invoice only)" bucket so real money is never dropped |
| **D2** | Scope of the report: one term, or lifetime per pupil? | (a) term only (b) term + "all terms" toggle | **(b)** — a rule is assigned once and billed every term; the bursar will ask "what has this scholarship cost us this session?" Add *All terms* / *Session* to the term select |
| **D3** | Multiple invoices per pupil per term (re-issues) — show one row per invoice, or aggregate? | (a) per invoice (b) per pupil, summed | **(b)** per pupil with summed `discount_applied`, plus an invoice count so a re-issue is visible |
| **D4** | Should a pupil be able to hold **two** rules (e.g. staff child + sibling)? | (a) keep one-per-pupil (b) allow stacking | **Keep (a) for now** — the whole engine assumes one assignment (`describe()`, `assignmentFor()`, duplicate check). Stacking is a model change, out of scope for a report. Flag it as a known limitation on the page. |
| **D5** | Is "State" a first-class filter, or just a badge? | (a) badge only (b) filter too | **(b)** — "show me everyone assigned but not billed" is the most useful question a bursar has |
| **D6** | Is this the same screen as R7, or a new one? | (a) extend R7 (b) new page | **(a)** — one screen; adding filters is additive and cannot drift from the existing numbers |
| **D7** | Exports? | CSV / PDF / none | **CSV in phase 2** (reuse the existing `csv()` helper, columns identical to the screen). PDF only if asked — it must then follow `.github/skills/pdf-documents` (A4, QR verification footer), not a printed web page. |
| **D8** | Who may see it? | bursar only / bursar + admin / + head | Same as today: `ROLE_BURSAR` + `ROLE_ADMIN` via `FeeReportController` |

---

## 6. Implementation sketch (for sizing only, not agreed)

1. **`InvoiceRepository`** — one aggregate query, not `findAll()` + PHP loops:
   - `discountTotalsForTerm(Term)` → per-rule `{ruleId, pupils, billed, waived, base}`
   - `discountRowsForTerm(Term, filters)` → pupil-level rows with `SUM(discount_applied)`,
     gross, class, guardian, invoice ids
   - keep the existing `discountRowsForTerm()` name free of filters or migrate it —
     decide in review.
2. **`FeeReportService::discountReport(Term $term, array $filters)`** — keep all
   money arithmetic here (the controller and Twig never add naira, per the
   file-header rule in `FeeReportController`). It owns the **state classification**
   from §3.
3. **`FeeReportController::discounts()`** — read `rule`, `class`, `state`, `q`, `term`
   from the query string, pass through to the service. No logic.
4. **Template** — mobile-first: cards under `sm`, `overflow-x-auto` table at `sm+`
   with `min-w-[820px]`, rule-breakdown as a stacked list on phones. Filters as a
   `<details>` panel on phones, inline on desktop. Every tap target ≥ 44px, no
   horizontal scroll at 320px.
5. **Tests** — `tests/Service/` covers: zero-waiver classification, orphan row, renamed
   label drift, pupils with no invoice, and totals equalling the sum of rows.

---

## 7. Things this report deliberately will **not** do

- **Not** change pricing. Reading a report must never re-price or re-label an invoice.
- **Not** replace the Scholarship Board. Assigning/removing stays there.
- **Not** add stacked discounts (D4) — that is a separate design.
- **Not** treat `discount_label` as the rule — it is a historical string, not a key.

---

## 8. Open questions for the school

1. Do you want the report as **one term at a time**, or a **session/all-time** view as
   well? (D2)
2. Is the number that matters to you **waived amount**, or **waived amount as a % of
   what the pupil would otherwise have paid**? (i.e. do we show the effective rate?)
3. Should "assigned but not billed" and "zero waiver" pupils appear **in the same list**
   (flagged) or behind a separate tab?
4. Does anyone besides the bursar need this — head teacher, proprietor? (D8)
5. Do you want **CSV** now and PDF later, or CSV only?

---

## 9. Status

| Phase | Item | State |
|---|---|---|
| 0 | This design doc | done |
| 1 | Rule filter + rule breakdown + state badges on R7 | **done (6 Dec 2026)** |
| 2 | Search + class filter + CSV export | **done (6 Dec 2026)** |
| 3 | Session/all-term toggle (D2), PDF (D7) | all-term toggle done; PDF not started |

### What was built

| File | Change |
|---|---|
| `src/Repository/Tenant/StudentDiscountRepository.php` | new; `findAllDetailed()` hydrates pupil + guardian + rule in one query |
| `src/Entity/Tenant/StudentDiscount.php` | `repositoryClass` added (no column change) |
| `src/Repository/Tenant/InvoiceRepository.php` | `discountReportRows(?Term)` replaces the two R7 queries and returns **every** academic bill, not just discounted ones |
| `src/Service/Fees/FeeReportService.php` | `discountReport(?Term, array $filters)` — state classification, per-rule breakdown, totals; `discountStates()` labels |
| `src/Controller/Tenant/FeeReportController.php` | `discounts()` reads `term` (incl. `all`), `rule`, `classroom`, `state`, `q`; `?format=csv` |
| `templates/tenant/report/fees/discounts.html.twig` | filters, totals, rule breakdown, pupil list, CSV link; phone cards + desktop table |
| `tests/Service/Fees/DiscountReportTest.php` | five states, rule filter, breakdown totals, unbilled filter, search |

Decisions taken at implementation time: **D1 (c)** current award + an invoice-only bucket;
**D2 (b)** term *and* "All terms"; **D3 (b)** one row per pupil with invoices summed;
**D5 (b)** state is a filter as well as a badge; **D6 (a)** extended R7 in place.
D4 (stacked discounts) and the PDF export remain out of scope.

Verified: 178 tests pass; page renders with no horizontal overflow at 320/360 and
1024 px; filters and CSV exercised against `bursarydemo`.
