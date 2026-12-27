# Parent tutorial — architecture, design & production plan

> **Last updated:** 26 Dec 2026
> **Recording school:** Gobarau Academy Katsina — Primary (`gakprimary.edus.ng`)
> **Status:** recorded. All 29 scenes captured at 1080 × 1920 with a visible cursor,
> voiced from [`NARRATION.md`](NARRATION.md) and joined into
> `var/parent-video/parent-tutorial-complete.mp4` (see §5).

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
   Academy Katsina · Primary) as the heading; the Edus wordmark sits in the footer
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

**Which school the story uses:** `gakprimary` — the school whose real data was
supplied for the recording (`school_gakprimary.sql`), so the fees, bills,
receipts, statement and released report card on camera are genuine Primary
records. The other three links appear only in the "pick your school" scene
(P-02). A Nursery/JSS/SSS cut, if ever requested, differs only in that scene and
the "pupils"/"students" wording.

### 3.2 The demo family (fictional; recording only)

| | |
|---|---|
| Parent | **DAUDA** (guardian record 2 of the Primary dump) |
| Sign-in | `8069692814` — also accepted: any spacing/`+234` form of the same number |
| Password | `12345678` (reset for the recording session only) |
| Child | **MARYAM**, Primary 2 BAOBAB |
| Admission no. | `P25/007` (`P` + `{YY}/{SEQ:3}` pattern) |
| School | Gobarau Academy Katsina — Primary (`gakprimary.edus.ng`) |

Any password shown on camera belongs to the recording copy only — the password
was reset on the local clone `edus-recording-db`, and a live parent's password
is never filmed.

### 3.3 Preparing the recording school (done — kept as the recipe)

The recording school was rebuilt from the school's own SQL dump
(`school_gakprimary.sql`) into a local clone (`edus-recording-db`, root/root, plus
`landlord_db`, `school_gaknursery`, `school_gakjss`, `school_gaksss`). The steps
below are how a school is prepared from empty.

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
| Chapter file | `edus-parent-gakprimary-ch04-fees-v1.mp4` | |
| Caption file | `edus-parent-gakprimary-ch04-fees-v1.srt` | |
| Version | bump only the chapter re-recorded | `…-v2.mp4` |

All lowercase, hyphenated, no spaces; keep takes in one folder per chapter so
the edit is a sort by name.

---

## 6. Video design

- **Master:** 1080 × 1920 (9:16), 25 fps, H.264 + AAC 48 kHz stereo. A silent
  copy is kept (`parent-tutorial-silent.*`) and the voiced cut is the deliverable.
- **A visible cursor.** The parent is watching on a phone, so a scene that just
  changes state is a puzzle. Every tap moves a pointer to the target, then
  fires a ripple ring — the viewer always knows *where* the tap landed.
  (Recorded by injecting `#__cur` / `#__rip` into the page before each click.)
- **Narration, not caption-reading.** The voice track reads
  [`NARRATION.md`](NARRATION.md) — 2–4 connected sentences per scene, coaching
  the parent through *why* before *what*. The CAPTION line still ships as the
  `.srt` for sound-off viewing, so the caption and the voice say the same thing
  in different depths.
- **Voice:** the local **Kokoro** service — `kokoro-tts` in `compose.tts.yaml`
  (`ghcr.io/remsky/kokoro-fastapi-cpu`), `POST http://127.0.0.1:8880/v1/audio/speech`,
  voice `af_heart`, speed 1.0. Never Microsoft Reader, Windows SAPI or edge-tts.
  One synthesis call **per scene**, so the delivery runs on instead of
  restarting in clipped little bursts — the whole reason the first pass sounded
  chopped. The container is started for the batch and stopped straight after,
  so it holds no RAM when idle (see `.github/copilot-instructions.md`).
- **Pacing:** the scene **opens on the action**. A screen recording is mostly one still
  picture — the page is already there, the cursor travels, the tap lands, then it
  is still again — so the dead lead is cut and the narration starts 0.4 s in. The
  voice **never runs ahead of the picture**: if it did, the viewer would hear
  *“tap the Fees tab”* while the screen was still showing the dashboard (or a
  white loading screen). Where the narration is longer than the clip, the video
  **holds the last frame** (`tpad=stop_mode=clone`) until the sentence finishes —
  the video is allowed to get longer. Checked by `tools/tts/check-sync.js`, see
  §7 Step 4b.
- **Sound:** voice only; a bed at −24 dB if one is ever added. Each take is
  cleaned once — `silenceremove` squeezes the long TTS pauses between sentences
  down to 0.45 s, `highpass=f=90`, `loudnorm=I=-16:TP=-1.5:LRA=11` — so the
  delivery runs on like speech and stays level across the whole 8½ minutes.
- **Title card (P-01):** school name as the heading (`Gobarau Academy Katsina —
  Primary`), the school crest, subtitle *Parent Portal · a guide for parents and
  guardians*, Edus wordmark + "Powered by Mu'ammil Web Services Limited" in the
  footer.
- **End card (P-37):** the school name, the four links, "Help: the school
  office", and the same footer.
- **Address bar:** crop to the page viewport except where the school's own link
  is the point (P-02, P-03). A4 documents (statement, receipt, admission letter)
  are scaled with `document.documentElement.style.zoom` to the largest value that
  keeps every element inside the viewport, so nothing is clipped.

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

#### 3a. What the automated pass actually does

Playwright records the **browser viewport**, so the page needs to *fill* a
1080 × 1920 frame. A wrapper document is served for `**/__rec__/wrapper*` and the
app is loaded inside a 360 × 640 iframe scaled 3× (`transform:scale(3)`,
origin 0 0, `overflow:hidden`); the context record video at an explicit
`size: {width: 1080, height: 1920}` — without that, Playwright writes 450 × 800
and the scene lands in one corner.

```js
await ctx.route('**/__rec__/wrapper*', (route) => route.fulfill({
  contentType: 'text/html',
  body: `<style>html,body{margin:0;height:100%;overflow:hidden}iframe{width:360px;height:640px;border:0;transform:scale(3);transform-origin:0 0}</style><iframe id="app" src="about:blank"></iframe>`,
}));
const page = await ctx.newPage();
await page.goto(BASE + '/__rec__/wrapper');
const fr = page.frames().find((f) => f !== page.mainFrame());   // the app frame
```

Then, per scene: `injectCursor(fr)` → `cursorClick(fr, locator)` (move the
pointer, wait 450 ms, ripple, click) → `waitForUrl` → hold → close.

**Traps that cost a re-record:**

- `*.localhost` needs
  `--host-resolver-rules=MAP *.localhost 127.0.0.1 --no-sandbox`.
- `/parent/applications/new` **redirects** to `/parent/applications/{id}/edit` when
  the fee is waived — wait for `/edit`, not `/new`, or the take burns 30 s on a
  timeout and the clip is unusable.
- Signing out (P-35) invalidates the session: record it **last**, or in its own
  context.
- Each take that starts an application leaves an empty `draft` row; delete
  `application WHERE guardian_id = 2 AND status='draft'` between passes.

### Step 4 — Captions & voice-over

The `.srt` is generated from `NARRATION.md` (one block per scene id), split at
sentence boundaries — a sentence longer than 100 characters is cut at its middle
clause break, punctuation intact — and timed in proportion to its length inside
that scene's audio span.

The voice track is built by `tools/tts/build-voiceover.js`:

1. `tools/tts/kokoro-tts.js` starts the `kokoro-tts` container, waits for
   `/health` (HTTP 200), synthesises every scene in one batch into
   `var/parent-video/voice/P-XX.mp3`, and **always** stops the container in a
   `finally` (`docker compose stop kokoro-tts` — never `down`, so the next build
   is a warm start). Text goes through the pronunciation pass
   (`normalize()`): URLs → *gak primary dot edus dot ng*, `₦35,204,237` →
   *thirty-five million … naira*, `HOD` → *H O D*, `22 Dec 2026` → *22 December
   2026*, `P25/007` → *P twenty-five slash zero zero seven*. Subtitles keep the
   original wording;
2. each take is cleaned once into `voice/P-XX.wav` (pause squeeze + high-pass +
   loudness), then composed: the clip is held with `tpad=stop_mode=clone` until
   the voice ends, the audio gets `adelay 400 ms → apad`;
3. the scenes are concatenated with `-c copy` into
   `parent-tutorial-complete.mp4`, then transcoded once to VP9/Opus `.webm`.

Runtime for a full pass: Kokoro batch ~2 min after the first pull, clean +
compose ~3 min, webm ~15 min (the VP9 pass is the slow one;
`-deadline realtime -cpu-used 4` keeps it bearable).

### Step 4b — Sync: the voice must not get ahead of the screen

A scene is recorded as a *file*, not as an *action*. The capture sits on the page
for a while before it touches anything, and a fresh navigation opens on a white
loading screen — so narration placed at a fixed offset from the top of the file
talks about a tap seconds before the viewer sees it, and on a cold page it talks
over the blank. That is what went wrong in the first voiced cut: the Family update
scene (P-10) began with 2 s of white page and the *“is this your child?”* card
only appeared afterwards, under narration that had already moved on.

The fix is measured, not eyeballed. `tools/tts/clip-probe.js` reads two moments
out of every clip:

| Moment | How it is measured |
|---|---|
| `blankLeadEnd` | average luma per frame (`signalstats`); the loading screen is a flat near-white field (YAVG ≈ 235) and ends the first time luma drops below 228 |
| `motionStart` / `motionEnd` | `freezedetect` — the first and last moment the picture actually changes |

`build-voiceover.js` then places every scene the same way:

1. **trim the dead lead** — the scene starts at `max(motionStart − 0.8 s, blankLeadEnd)`,
   so it opens on the page (never on the loading screen) and the action lands about
   0.8 s in;
2. **keep the result** — the clip is cut 1 s after the last movement, then held;
3. **place the voice** — narration starts **0.4 s** into the scene, i.e. just after
   the picture is already moving, and the scene is stretched to fit the whole sentence;
4. write `var/parent-video/timeline.json` — scene starts, action time, voice start
   and length — so the placement can be **verified** afterwards.

### The harness — `node tools/tts/check-sync.js`

Run it after every build (exit code 1 on a failure, so it can guard a build). It
re-probes the clips — it never trusts the numbers in `timeline.json` — and asserts:

| Rule | Meaning |
|---|---|
| **timeline fresh** | the clips have not changed since the build |
| **no blank opening** | `trimStart ≥ blankLeadEnd` — no white loading screen opens a scene |
| **action early** | the first visible movement is in the first 1.2 s of the scene |
| **voice not ahead** | the narration never starts more than 0.5 s before the picture moves |
| **voice fits** | the narration ends inside its own scene |
| **join is honest** | the finished mp4 is as long as the timeline adds up to |

It also prints a **`moving`** column (the share of the scene where the picture is
actually changing) and warns when a scene holds the picture for more than 8 s —
that is the recording being far shorter than its narration, and the quiet way a
tutorial turns into a slideshow. Fix that by recording the scene longer (hold on
the result for the narration), not by moving the voice.

```text
scene   kept  action  voice  voiceLen  scene   hold  moving  verdict
P-04     2.00    0.80   0.40     17.88  18.98  16.98     25%     PASS
P-10     2.16    0.00   0.40     21.65  22.75  20.59     31%     PASS
…
PASS — every narration starts with the picture, never before it.
```

**Rules for future videos:** re-record rather than re-place. If the harness fails
*voice not ahead* or *no blank opening*, the clip needs a re-record (let the page
finish loading before the first action); never “fix” it by delaying the voice —
the viewer then watches a silent screen. If it only warns about a long hold, the
narration is longer than the recording: record the scene for the narration, or
shorten the narration.

### Step 5 — Assemble

Concatenate in scene-ID order → chapter files per §5 → 0.2 s crossfade → add the
title and end cards (tokens from the UI spec, not the retired letter-mark).

### Step 6 — QA before publishing

- [ ] every scene appears once, in ID order
- [ ] `node tools/tts/check-sync.js` passes — no scene opens on a blank screen and
      no narration starts before the picture moves (see §7 Step 4b)
- [ ] captions match the screen play word for word, readable with sound off
- [ ] no debug toolbar, no other tab, no real name / phone / account beyond the
      demo family
- [ ] the school's own link is visible and correct in P-02, P-03, P-36
- [ ] no horizontal scrolling on any screen
- [ ] filenames and versions match §5
- [ ] total length close to the §4 catalogue

### Step 7 — Publish

File names `edus-parent-gakprimary-<chapter>-v1.mp4` (+ `.srt`). Publish to the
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
| 26 Dec 2026 | Recorded on **Primary** from `school_gakprimary.sql`; 29 scenes captured with a cursor overlay; `NARRATION.md` written and voiced; `parent-tutorial-complete.mp4` 8:26 + `.webm` + `.srt` | — |
| 27 Dec 2026 | Narration moved to the local **Kokoro** service (`kokoro-tts` in `compose.tts.yaml`, `tools/tts/kokoro-tts.js`, `tools/tts/build-voiceover.js`). edge-tts retired; the container runs on demand and is stopped after every build | — |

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
| D-01 | Voice-over or captions only | **Decided:** both. Captions ship as `.srt`; the voice reads `NARRATION.md`, a longer coaching script than the captions |
| D-02 | Where videos are published | School help page + unlisted YouTube playlist; send the link in the parents' WhatsApp group |
| D-03 | Language | English first; a Hausa version is a caption swap (the screens do not change) |
| D-04 | Nursery / Primary cut | Only the link scene and the "pupils" wording differ — one extra scene each if requested |
| D-05 | Demo data on the live schools | Recorded on a local clone of the school dump (`edus-recording-db`); do not load the 1,200 roll into every school |
| D-06 | Payments on camera | Record on Paystack test keys; never film a live bank account or a real parent's password |
