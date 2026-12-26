# Parent tutorial — architecture, design & production plan

> **Last updated:** 26 Dec 2026
> **Recording school:** Gobarau Academy Katsina — JSS (`gakjss.edus.ng`)
> **Status:** documents complete; recording is blocked until the recording school
> has demo data (see §3.3).

---

## 1. What this produces

One subject — *the parent portal* — rendered three ways:

| Deliverable | File | Reader | Answers |
|---|---|---|---|
| Parent handbook | [`PARENT-HANDBOOK.md`](PARENT-HANDBOOK.md) | a parent or guardian | "How do I sign in? Pay fees? See results? Apply for another child?" |
| Screen play | [`SCREEN-PLAY.md`](SCREEN-PLAY.md) | whoever records and edits | "Which screen, what do I tap, what text goes on it, how long is it on screen?" |
| This design | `DESIGN.md` | whoever maintains the tutorial | "How is it shaped, why, and how is a recording pass done?" |

The screen play is written so that **the caption text is the script**: burning the
captions into a screen recording yields a finished tutorial video that works with
the sound off. A voice-over, if made, reads the same lines.

### 1.1 How the pieces relate

```
code (routes, templates/tenant/parent/, base.html.twig)
   → playbook run: docs/playbooks/08-parent.md (Part A, dated)
      → SCREEN-PLAY.md (what the camera sees + the captions)
         → PARENT-HANDBOOK.md (the same journey, in the parent's words)
            → the videos (re-record only the scenes whose IDs changed)
```

Nothing flows the other way. The handbook never invents a screen the playbook has
not walked, and a video never shows a feature that has not run
(`docs/playbooks/USER-GUIDE-TEMPLATE.md`, rule 8).

---

## 2. Design rules

1. **Phone first — recorded on a 360 CSS px viewport, portrait, not shrunk to one.**
   360 px is the common Nigerian Android width; a screen that is true at 360 is
   true at 390–428. Master format **1080 × 1920 (9:16)**.
   A desktop view is never shown: the parent's four destinations are identical on
   a laptop (the rail lists *My Dashboard · Admission Applications · My Results ·
   Fees & Payments* — the same four as the bottom tab bar, with long labels).
2. **Real screens, flat capture.** No mock-ups, no zoom-pan. One tap per scene;
   cut on the result.
3. **The caption is the script.** One line per scene, ≤ 70 characters, second
   person, present tense. No internal words — *tenant*, *ledger*, *entity*,
   *token*, *webhook*, *endpoint* never appear on screen (the same rule as
   `USER-GUIDE-TEMPLATE.md`).
4. **Only what has run.** A scene exists only if the step passes the parent
   playbook (`docs/playbooks/08-parent.md` Part A). An unbuilt feature is not a
   video.
5. **Demo only.** A fictional family, fictional amounts, the demo phone number.
   No real pupil, no real parent, no real bank account.
6. **No debug chrome.** Append `?_profiler=0` to every URL, or record on a
   production-mode instance. No bookmarks bar, other tabs or notifications.
7. **Privacy is part of the lesson.** "You only see your own children" is stated
   and shown as the refusal page, never by displaying another family's record.
8. **The school first, Edus second.** Title cards carry the school (Gobarau
   Academy Katsina · JSS) as the heading; the Edus wordmark sits in the footer
   with the maker's credit — never a second "Edus", never the retired letter-mark
   (see `docs/architecture/UI-SPEC.md` and `.github/copilot-instructions.md`).

---

## 3. The demo group — Gobarau Academy Katsina

### 3.1 Four schools, four links

| School | Link (production) | Local (dry run / recording) | Report card calls it |
|---|---|---|---|
| Gobarau Academy Katsina — Nursery | <https://gaknursery.edus.ng> | `http://gaknursery.localhost:8082` | Nursery Section |
| Gobarau Academy Katsina — Primary | <https://gakprimary.edus.ng> | `http://gakprimary.localhost:8082` | Primary Section |
| Gobarau Academy Katsina — JSS | <https://gakjss.edus.ng> | `http://gakjss.localhost:8082` | Junior Secondary Section |
| Gobarau Academy Katsina — SSS | <https://gaksss.edus.ng> | `http://gaksss.localhost:8082` | Senior Secondary Section |

**Why four links and not one portal.** Each school is **one Edus tenant**: its
own database, its own logins, its own fees, results and report card. A parent
signs in **on the link of the school their child attends** — a JSS parent uses
`gakjss.edus.ng`. The same phone number can exist independently in the other
three schools; a login at one school cannot open another.

The report card names the section, and the wording follows the school type:
nursery and primary call children **pupils**; JSS and SSS call them **students**.

**Which school the story uses:** `gakjss` — the demo child (Arraghibun Bello) is
in JSS 1A, and JSS carries the full story: bills → payment → released report
card. The other three links appear only in the "pick your school" scene (P-02).
A Nursery/Primary cut, if ever requested, differs only in that scene and the
"pupils" wording.

### 3.2 The demo family (fictional; recording only)

| | |
|---|---|
| Parent | **Mrs. Hauwa Bello** |
| Sign-in | `7058813998` — also accepted: `7058813998@edus.ng`, `07058813998`, `+2347058813998` |
| Password | `12345678` (the playbook demo default) |
| Child | **Arraghibun Bello**, JSS 1A |
| School | Gobarau Academy Katsina — JSS (`gakjss.edus.ng`) |

The Bello family is the "golden thread" pinned as row 1 of
`demo_students_360.csv` / `demo_students_1200.csv`
(see `docs/playbooks/DEMO-DATA-1200.md`), so the login keeps working after an
import. Any password shown on camera belongs to the demo school only; a live
parent's password is never filmed.

### 3.3 Preparing the recording school (one-time; currently blocking)

The four schools were provisioned on 21 Oct 2026 and are **empty**. Nothing can
be recorded until `gakjss` looks like a school with a family in it.

1. **Confirm the tenant and schema** — Landlord → Schools → `gakjss` →
   **Repair schema** (`/admin/school/{id}`). To create it from scratch:

   ```bash
   docker compose exec php php bin/console app:landlord:create-school \
     "GOBARAU ACADEMY KATSINA JSS" gakjss \
     --principal-name "Administrator" \
     --principal-email admin@gakjss.edus.ng \
     --principal-password '<a-strong-one>'
   ```

2. **Seed structure, staff and fees:**

   ```bash
   docker compose exec php php bin/console app:demo:seed-school gakjss
   ```

   Creates 3 departments, 10 subjects, 3 year groups, 9 classes (JSS 1A – JSS 3C),
   distinct staff for the approval chain, and 4 fee items priced per class for
   the active term. It deliberately creates **no pupils**.

3. **Import the demo roll** — sign in as the school administrator, open
   **Quick Enrolment**, choose the term, tick **Generate bills**, and upload
   `demo_students_360.csv` (small; use `demo_students_1200.csv` for a realistic
   roll). Row 1 is the Bello family (`7058813998`); the import creates the parent
   login `7058813998@edus.ng`.

4. **Results for the Report Card scenes:**

   ```bash
   docker compose exec php php bin/console app:demo:populate-results
   ```

   Then, as the year group master, **Release JSS 1** in `/tenant/approvals`
   (all-or-nothing; a parent sees the card only after `TermRelease`).

5. **Optional scene props** (only if those scenes are recorded):
   - *P-10 family update:* as staff, Parents → **Manage family** → **Add a pupil
     to this family** on the Bello family — the parent now has a notice to
     confirm.
   - *P-22 money we are holding:* record one unassigned transfer against the
     family (bursar flow) so the "Money we are holding" page has a credit.
   - *P-19 slip:* generate a payment slip on the unpaid bill so the upload form
     is reachable.

6. **Dry-run the login** — open `http://gakjss.localhost:8082/login`, sign in with
   `7058813998` / `12345678`, confirm Arraghibun appears with a balance.

**Local host note.** `compose.yaml` has `BASE_DOMAIN: localhost`, so the four
schools answer at `<sub>.localhost:8082`. If the machine resolves the real names
through `/etc/hosts`, use `http://gakjss.edus.ng:8082`
(`docs/presentation/CREDENTIALS.md` §6).

**Payment scenes.** Record on the Paystack **test keys** (the repo default) so
no real money moves. The "Pay by transfer" screen prints an account number —
use the demo school's test account only; never display a live school's real bank
details.

---

## 4. Screen catalogue

A **chapter** is a video chapter; a **scene** is one screen state. Scene IDs
(`P-##`) are permanent: re-recording a chapter means re-recording its scenes and
nothing else.

| Chapter | Scenes | Route(s) — all on the school's own subdomain | Time |
|---|---|---|---|
| 0 Title | P-01 | — | 4 s |
| 1 Your school's link | P-02 – P-03 | `/` on the four links | 14 s |
| 2 Sign in | P-04 – P-06 | `/login`, `/forgot-password` | 19 s |
| 3 Home | P-07 – P-11 | `/parent/dashboard` | 31 s |
| 4 Fees & payments | P-12 – P-23 | `/parent/fees` → `/parent/student/{id}/finance` → `/finance/invoice/{id}` → `/finance/payment/slip/{id}` → `/parent/payments/transfer/{ref}` → `/parent/payments/{ref}` → `/parent/student/{id}/statement.pdf` → `/verify/statement/{code}` → `/parent/credits` | 73 s |
| 5 Results | P-24 – P-26 | `/reports/student`, `/reports/student/pdf` | 17 s |
| 6 Applications | P-27 – P-32 | `/parent/applications`, `/parent/applications/new`, `/apply` | 37 s |
| 7 Extras | P-33 – P-35 | `/parent/calendar/{year}/{month}`, `/account` | 14 s |
| 8 Outro | P-36 – P-37 | — | 10 s |

**Total: 219 s ≈ 3 min 39 s** of scenes; with holds and chapter cards the cut
lands around **4–5 minutes**.

### 4.1 Route notes (why the scenes look the way they do)

| Screen | Route | Note |
|---|---|---|
| Dashboard | `/parent/dashboard` | Heading *Overview*; "Welcome back, {name}"; bottom tabs Home · Applications · Results · Fees |
| Fees tab | `/parent/fees` | One child → opens that child's **Financial History** directly; several children → back to the dashboard, which lists each child |
| Child finance | `/parent/student/{id}/finance` | *Invoices (Bills)*, *Payment Receipts*, *Credit on account*; **Download statement (PDF)** and **Admission letter (PDF)** |
| Statement | `/parent/student/{id}/statement.pdf` | A4, QR in the footer; `?download=1` downloads |
| Admission letter | `/parent/student/{id}/admission-letter` | Printable offer letter, at any time |
| Bill | `/finance/invoice/{id}` | **Pay online**, **Pay by transfer**, **Get payment slip** |
| Payment slip | `/finance/payment/slip/{id}` | **Slip / Upload Proof** (JPG, PNG, WEBP, PDF) |
| Pay online | `POST /parent/payments/start/{id}` → provider → `/parent/payments/{reference}` | Status page: verifying → paid |
| Pay by transfer | `POST /parent/payments/transfer-start/{id}` → `/parent/payments/transfer/{reference}` | Virtual account, total to transfer, `Copy` |
| Results | `/reports/student` | Report card; gated on `TermRelease` (all-or-nothing) and the fees gate |
| Applications | `/parent/applications`, `/new`, `/{id}` | Five steps: The child · Origin & health · Previous school · Guardian · Review & submit |
| Public apply | `/apply`, `/apply/register`, `/apply/verify/{id}` | Register + verify email; available even when the window is closed (it explains the closed state) |
| Calendar | `/parent/calendar/{year}/{month}` | Month view |
| Account | `/account` | Profile + password |
| Credits | `/parent/credits` | *Money we are holding* — assign an unassigned transfer to a bill |
| Statement verify | `/verify/statement/{code}` | Confirms issuer and period; shows no amounts |

---

## 5. Scene IDs and file names

| What | Rule | Example |
|---|---|---|
| Scene ID | `P-` + two digits; never reused or renumbered | `P-17` |
| Scene take | `P-##-slug.mp4` | `P-17-pay-by-transfer.mp4` |
| Chapter file | `edus-parent-gakjss-ch04-fees-v1.mp4` | |
| Caption file | `edus-parent-gakjss-ch04-fees-v1.srt` | |
| Version | bump only the chapter re-recorded | `…-v2.mp4` |

All lowercase, hyphenated, no spaces; keep takes in one folder per chapter so
the edit is a sort by name.

---

## 6. Video design

- **Master:** 1080 × 1920 (9:16), 30 fps, H.264. Silent, or with a voice track
  (AAC) reading the caption text.
- **Captions:** one line, bottom third, above the home-indicator safe area; white
  on 80 % black; ~48 px in the 1080 master. The caption text is the CAPTION
  column of the screen play — never rewritten in the editor.
- **Pacing:** start before the tap, cut on the result, hold the result ≥ 1.5 s.
  Scene lengths are in the screen play.
- **Sound:** none, or a quiet instrumental bed at −24 dB. No notifications.
- **Title card (P-01):** school name as the heading (`Gobarau Academy Katsina —
  JSS`), subtitle *Parent Portal · a guide for parents and guardians*, Edus
  wordmark + "Powered by Mu'ammil Web Services Limited" in the footer.
- **End card (P-37):** the school name, the four links, "Help: the school
  office", and the same footer.
- **Address bar:** crop to the page viewport except where the school's own link
  is the point (P-02, P-03).

---

## 7. Production pipeline — how a recording pass is done

### Step 1 — Prepare

§3.3 done; Paystack in test mode; browser in a fresh profile (no extensions, no
bookmarks bar); `?_profiler=0` on every URL.

### Step 2 — Dry run (do not skip)

Walk `docs/playbooks/08-parent.md` Part A at **288 CSS px** (the integrated
browser scales 1.25×, so a true 360 px viewport is requested as 288). Assert:

```js
const vw = window.innerWidth;
document.documentElement.scrollWidth - vw;          // must be <= 0
document.querySelectorAll('main button, main a').forEach(el => {
  const r = el.getBoundingClientRect();
  if (r.height < 44) console.warn('small tap target', el.innerText, r.height);
});
```

A failed step stops the recording. Fix it, log it in
`docs/playbooks/DEFECT-LOG.md`, re-run the step — never film around a bug.

### Step 3 — Capture

Viewport **360 × 800 CSS px**, device pixel ratio **3**, portrait. One take per
scene:

- **Manual:** OBS Studio or the OS recorder, window-cropped to the page viewport;
  start before the tap, stop 1.5 s after the result.
- **Automated (optional):** a local Playwright runner (not the integrated
  browser, whose sandbox cannot write video):

  ```js
  const context = await browser.newContext({
    viewport: { width: 360, height: 800 },
    deviceScaleFactor: 3,
    recordVideo: { dir: 'build/parent-video/P-17', size: { width: 1080, height: 1920 } },
  });
  ```

Name every take `P-##-slug.mp4` the moment it is saved.

### Step 4 — Captions

Copy the CAPTION column into an `.srt` at the scene's timecode; the screen play
ends with a sample block. If a voice is recorded, it reads the identical text.

### Step 5 — Assemble

Concatenate in scene-ID order → chapter files per §5 → 0.2 s crossfade → add the
title and end cards (tokens from the UI spec, not the retired letter-mark).

### Step 6 — QA before publishing

- [ ] every scene appears once, in ID order
- [ ] captions match the screen play word for word, readable with sound off
- [ ] no debug toolbar, no other tab, no real name / phone / account beyond the
      demo family
- [ ] the school's own link is visible and correct in P-02, P-03, P-36
- [ ] no horizontal scrolling on any screen
- [ ] filenames and versions match §5
- [ ] total length close to the §4 catalogue

### Step 7 — Publish

File names `edus-parent-gakjss-<chapter>-v1.mp4` (+ `.srt`). Publish to the
school's help page and/or an unlisted YouTube playlist (decision D-02); log the
date and the chapters re-recorded in the change log below.

---

## 8. Keeping it true (drift control)

- A change to any parent screen → re-run the playbook → edit the matching scene
  in the screen play → edit the handbook paragraph → re-record only that chapter.
- The handbook must not mention a screen the playbook has not walked.
- No defect IDs, route parameters or back-office words leak into the handbook or
  the captions.
- Stamp the header `Last updated` whenever any of the three files changes.

### Change log

| Date | Change | By |
|---|---|---|
| 26 Dec 2026 | First version — DESIGN, PARENT-HANDBOOK, SCREEN-PLAY; demo group Gobarau Academy Katsina (four links); 37 scenes in 9 chapters | — |

### Related documents

| What | Where |
|---|---|
| Parent playbook + run record | `docs/playbooks/08-parent.md` |
| One-page parent handout | `docs/playbooks/handouts/08-parent.md` |
| Manual, parent chapter | `docs/manual/USER-MANUAL-2.0.md` |
| Screenshot checklist (manual v2.0) | `docs/manual/SCREENSHOT-CHECKLIST.md` |
| Mobile standard | `docs/architecture/MOBILE-FIRST.md` |
| UI / brand standard | `docs/architecture/UI-SPEC.md` |
| Demo schools, logins, local hosts | `docs/presentation/CREDENTIALS.md` |
| Demo roll + golden-thread family | `docs/playbooks/DEMO-DATA-1200.md` |
| Seeding commands | `src/Command/SeedDemoSchoolCommand.php`, `src/Command/PopulateDemoResultsCommand.php` |

---

## 9. Open decisions

| # | Decision | Suggested |
|---|---|---|
| D-01 | Voice-over or captions only | Captions first; add a voice track later from the same SAY text |
| D-02 | Where videos are published | School help page + unlisted YouTube playlist; send the link in the parents' WhatsApp group |
| D-03 | Language | English first; a Hausa version is a caption swap (the screens do not change) |
| D-04 | Nursery / Primary cut | Only the link scene and the "pupils" wording differ — one extra scene each if requested |
| D-05 | Demo data on the live schools | Seed `gakjss` for recording; do not load the 1,200 roll into every school |
| D-06 | Payments on camera | Record on Paystack test keys; never film a live bank account or a real parent's password |
