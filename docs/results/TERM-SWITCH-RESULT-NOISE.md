# After activating the next term, the results screens still talk about the old one

> **Date:** 27 Dec 2026
> **Reported on:** one live tenant (Gobarau Academy Katsina — Primary) that rolled
> First Term over to Second Term with **“carry staff assignments”** ticked.
> **Status:** **A, B, C and D are built** (27 Dec 2026). **E was deliberately
> parked** at the owner's request — the explicit CA / Exam entry switch stays a
> separate decision.

---

## 1. What was reported

1. Second Term was activated and First Term was released to parents (cards went out).
2. The dashboard still shows **“272 subjects without marks”**, and the term
   readiness bar reads **0 of 272 subjects approved**.
3. Clicking it always lands on **First Term**.
4. Expectation: a finished term should be out of the way — only the running term
   should be in front of a teacher, and marks should only be asked for when CA
   and exams are actually being taken.
5. Only **one** tenant shows this.

Nothing here is lost data: First Term's marks and approvals are intact. Three
different counters and two screens are each answering a slightly different
question, and all of them look like a First-Term backlog after a rollover.

---

## 2. The three counters — what each one actually counts

| What you see | Where it comes from | What it counts | Why it reads wrong right after a rollover |
|---|---|---|---|
| **“0 of 272 subjects approved”** | `_overview.html.twig` ← `DashboardDataProvider::resultReadiness()` | **numerator:** `result_approval` rows for the **active term** with `year_group_status = approved`. **denominator:** every `class_subject` of the **session** | Numerator resets with the new term, denominator does not move. A brand-new term is *by definition* 0 of 272 on day one — that is the bar at 0 %, not 272 unmarked subjects |
| **“272 subjects without marks”** / **“Awaiting marks”** | `DashboardController::buildActions()` + `_teaching.html.twig` ← `DashboardDataProvider::teacherWork()` (line 345) | this teacher's `subject_teacher` rows **for the active term** that have no submitted `result_component_score` (`status` = `not_started`, line 398) | the rollover's *carry staff* step copied **all 1,332 assignments** of First Term into Second Term. Day one, none of them has a mark — so every sheet the teacher owns is "awaiting marks" |
| **“not submitted” badges** | `approval/hub.html.twig` (HOD / year-group blocks) | `class_subject` of the department / year group for the active term with no submitted scores | same as above, and this panel *is* term-correct — the rows are Second Term, they are simply all empty |

The **272** is the session's class-subject count (`262` in the dump we hold, so
live has a few classes more). Assignment rows are much bigger (`1,332`), so 272
is the class-subject tally, not a count of teachers' sheets.

---

## 3. Why it always lands on First Term

Two screens list a staff member's work **across all terms** and sort by term id,
so First Term is always on top:

| Screen | Code | Query |
|---|---|---|
| `/tenant/results/entry` (Result Entry index) | `ResultEntryController::index()` — **line 56** | `SubjectTeacher::findBy(['staff' => $staff], ['term' => 'ASC'])` — every term the teacher has ever been assigned |
| Approval hub → *Form Teacher — Confirm Classes* | `ApprovalController::formTeacherGroups()` — **line 473**, query on **476** | `FormTeacher::findBy(['staff' => $staff], ['term' => 'ASC'])` |

The HOD and year-group blocks of the hub are already correct: they call
`getActiveTerm($session)` and show the running term only.

Because a First-Term sheet is locked as soon as it has a submitted score
(`ResultEntryController::isLocked()`), opening one from that list gives a
read-only screen of last term's marks — which is exactly the "I always see First
Term" impression.

---

## 4. Evidence from the school's own data (local clone of the dump)

`school_gakprimary` on the recording clone, 27 Dec 2026:

| Term | Active | `subject_teacher` rows | `result_approval` rows | `result_component_score` rows |
|---|---|---|---|---|
| First Term (id 1) | no | 1,332 | 244 (230 pending, 14 approved) | 41,112 submitted + 768 draft |
| Second Term (id 6) | **yes** | **1,332** | **0** | **0** |

`class_subject` in the active session: **262**.

So the Second Term row set is a straight copy of First Term's assignments with
nothing in it — which is what the counters are reporting.

**Why only one tenant shows it.** The nag needs both halves of the condition:

- the new term is the **active** term (so the dashboard reads Second Term), and
- the rollover ran with **carry staff** ticked (so Second Term has assignments to
  count).

A school that has not rolled over, or rolled over without carrying staff, has no
Second-Term assignments → `waiting = 0` → nothing to nag about and nothing to
click into. Only the tenant that did both looks like this.

---

## 5. What can be done

| # | Change | Files | Schema | Risk | |
|---|---|---|---|---|---|
| **A** | **Result Entry lists the active term only** — past terms behind an “Archived terms” link and read-only | `ResultEntryController::index()`, `templates/tenant/result_entry/index.html.twig` | none | low | **built** |
| **B** | **Stop counting sheets nobody has started as a task** — a sheet counts as *awaiting marks* only once the term is running (`start_date <= today`) **and** marks entry has begun for that term (first saved score) | `DashboardDataProvider::teacherWork()`, `marksEntryStarted()`, `_teaching.html.twig` | none | low | **built** |
| **C** | **Approval hub: form-teacher block follows the active term**, like the HOD and year-group blocks already do | `ApprovalController::formTeacherGroups()` | none | low | **built** |
| **D** | **Say which term the readiness bar is about** — `Term readiness · Second Term`, and a sentence saying no marks are expected yet / none entered yet | `_overview.html.twig`, `resultReadiness()` + `overview()` | none | trivial | **built** |
| **E** | **A real marks-entry window**: a per-term “CA / Exam entry open” switch the admin turns on, which gates the nags and the entry screen | `Term` (new flag), term edit screen, `teacherWork()`, entry index | **one column on `term`** + `app:tenant:update-schema` on every tenant | medium | **parked — owner decision** |

### What B means in practice

`marksEntryStarted($term)` = the term's `start_date` has arrived (or is unset)
**and** at least one `result_component_score` row exists for that term.

- Day one of a new term → “Awaiting marks **0** · Marks entry has not started”,
  no “subjects without marks” action on the dashboard.
- The moment any teacher saves a mark → the count and the action come back for
  everyone, because the school is now collecting marks.
- The Term readiness bar still exists (it is a progress bar, not a to-do) but it
  now names the term and says why it is empty.

Verified on the Primary clone, 27 Dec 2026 — teacher `usmanabubakar@edus.ng`
(6 sheets in Second Term, marks in First Term):

| Check | Before | After |
|---|---|---|
| Dashboard action | `6 subjects without marks` | gone (KPI: *Awaiting marks 0 · Marks entry has not started*) |
| Entry index | 12 rows, First Term first (pre-filled, locked) | 6 Second Term rows, blank; First Term in the collapsed drawer |
| Approval hub (form teacher) | First Term + Second Term groups | Second Term only |
| Readiness | `0 of 262 subjects approved` | `Term readiness · Second Term — No marks have been entered for Second Term yet. 0 of 262 subjects approved · Second Term` |
| With one mark saved in the term | — | action and bar return; `AWAITING MARKS 6` |

**Built now:** A + B + C + D (all read-side, no schema, safe to deploy mid-term).

**Parked, by owner decision:** E. It is the feature that makes the term genuinely
"quiet" until the school says marks are being collected — but it needs a column
added to every tenant database and a control on the term screen, so it stays a
separate piece of work.

### How to check the fix

On a tenant with a newly active term and carried-over assignments:

1. Dashboard as a teacher with assignments → **Awaiting marks** is 0 and the
   action line is absent until marks entry starts.
2. `/tenant/results/entry` → only the running term's sheets; “Archived terms”
   reveals First Term, read-only.
3. Approval hub as a form teacher → the group is headed **Second Term**; First
   Term is behind the archive link.
4. Term readiness reads **“Second Term · 0 of 272 approved”**.
5. First Term's released cards for parents are unchanged (nothing in the write
   path is touched).

```sql
-- the figures used in §4, on any tenant
SELECT t.id, t.name, t.is_active,
       (SELECT COUNT(*) FROM subject_teacher st WHERE st.term_id = t.id)  AS assignments,
       (SELECT COUNT(*) FROM result_approval ra WHERE ra.term_id = t.id)  AS approvals,
       (SELECT COUNT(*) FROM result_component_score s WHERE s.term_id = t.id) AS scores
FROM term t ORDER BY t.id;
```

---

## 6. Related

| What | Where |
|---|---|
| Result entry roles and the approval chain | `docs/results/RESULT-ENTRY-ROLES.md` |
| Report card design and release gate | `docs/results/RESULT-CARD-DESIGN.md` |
| Rollover (carry schedule, carry staff, activate) | `src/Service/Finance/TermRolloverService.php`, `AcademicController::startNextTerm()` |
| Dashboard figures | `src/Service/Dashboard/DashboardDataProvider.php` |
