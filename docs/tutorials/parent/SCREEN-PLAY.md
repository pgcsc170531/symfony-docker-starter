# Parent tutorial — screen play

> For whoever records and edits the parent tutorial videos.
> **Last updated:** 26 Dec 2026 · **Recording school:** Gobarau Academy Katsina — JSS (`https://gakjss.edus.ng`)
> **Companion docs:** [`DESIGN.md`](DESIGN.md) (demo data, capture, QA) · [`PARENT-HANDBOOK.md`](PARENT-HANDBOOK.md) (the same journey in the parent's words)

---

## How to read a scene

Each scene is **one screen state**. These fields are the whole script:

| Field | Meaning |
|---|---|
| **SCREEN · URL** | the page that is open (route; every URL is on the school's own subdomain) |
| **DO** | the taps, in order — one action per scene |
| **SHOW** | what the viewer must see at the end of the scene |
| **CAPTION** | the exact on-screen text (≤ 70 characters) — also the voice-over script |
| **TIME** | seconds the scene is held (start before the tap, cut on the result, hold ≥ 1.5 s) |

**Rules for every take**

- Scene IDs `P-##` never change. Re-record a chapter = re-record its scenes.
- Viewport **360 × 800 CSS px**, portrait, DPR 3 → 1080 × 1920 master.
- Append `?_profiler=0` to every URL; no bookmarks bar, extensions or other tabs.
- Sign in as the **demo parent only** (below). Never show another family, the debug
  toolbar, a real password, or a live school's bank account.
- All timings are captured from the **hold** after the result, not the tap.

### Recording identity (demo school only)

| | |
|---|---|
| Parent | **Mrs. Hauwa Bello** |
| Sign-in | `7058813998` |
| Password | `12345678` |
| Child | **Arraghibun Bello**, JSS 1A |
| School | Gobarau Academy Katsina — JSS, `gakjss.edus.ng` |
| Local dry run | `http://gakjss.localhost:8082` |

### Before the first take

- [ ] recording school seeded — Bello family, bills, JSS 1 results **released**
      (DESIGN.md §3.3)
- [ ] scene props ready: a pending family notice (P-10), a payment slip on a bill
      (P-19), one unassigned credit (P-22) — or mark those scenes skipped
- [ ] `docs/playbooks/08-parent.md` Part A passed at 288 CSS px after the last code change
- [ ] Paystack in **test mode** (no real money moves)
- [ ] signed out of every other account; fresh browser profile

---

## Chapter 0 — Title (4 s)

### P-01 · Title card — 4 s

**SCREEN** title card (no browser).
**SHOW** **Gobarau Academy Katsina — JSS** as the heading; subtitle *Parent Portal ·
a guide for parents and guardians*; footer: Edus wordmark + *Powered by Mu'ammil
Web Services Limited*.
**CAPTION** `Your child's school, on your phone.`
**NOTE** School is the heading, Edus is the footer — never the wordmark inside a
filled tile.

---

## Chapter 1 — Your school's link (14 s)

### P-02 · Four schools, four links — 8 s

**SCREEN** static card (no browser).
**SHOW** the four links, the JSS one highlighted:

| Nursery | `gaknursery.edus.ng` |
| Primary | `gakprimary.edus.ng` |
| **JSS** | **`gakjss.edus.ng`** |
| SSS | `gaksss.edus.ng` |

**CAPTION** `Each school has its own link. JSS is gakjss.edus.ng.`
**NOTE** This scene is the whole reason the four links are documented together.

### P-03 · The school's home page — 8 s

**SCREEN · URL** `/` — `https://gakprimary.edus.ng/`
**DO** open the school home page; point at the school crest and name; tap the
menu button (☰) at the top right so the menu opens.
**SHOW** the school's public home page, then the opened menu with **Parent / Staff portal**.
**CAPTION** `Open the ☰ menu — Parent / Staff portal is in there.`
**NOTE** On a phone the portal link lives inside the ☰ menu (the header shows
only Apply + ☰). The desktop header shows *Portal* directly.

---

## Chapter 2 — Sign in (19 s)

### P-04 · Sign-in screen — 5 s

**SCREEN · URL** `/` → `/login`
**DO** with the ☰ menu open, tap **Parent / Staff portal**.
**SHOW** **Sign In**, *Please sign in to access your dashboard.*, the username and
password fields.
**CAPTION** `Sign in with the phone number the school has for you.`

### P-05 · Enter phone and password — 8 s

**SCREEN · URL** `/login`
**DO** type `7058813998` in the first field; type the password (masked) in the
second; tap **Sign In**.
**SHOW** the home screen — **Overview**, *Welcome back*, and the Bello child card.
**CAPTION** `Any form of your number works — with or without the 0.`

### P-06 · Forgot password — 6 s

**SCREEN · URL** `/login` → `/forgot-password`
**DO** tap **Forgot password?**; show the reset form (do not submit a real email).
**SHOW** the reset form.
**CAPTION** `Forgot your password? Reset it from the sign-in page.`

---

## Chapter 3 — Home (31 s)

### P-07 · The four places — 5 s

**SCREEN · URL** `/parent/dashboard`
**DO** point at (do not tap) the bottom tab bar.
**SHOW** the tabs **Home · Applications · Results · Fees**.
**CAPTION** `Four places: Home, Applications, Results, Fees.`

### P-08 · A child's card — 8 s

**SCREEN · URL** `/parent/dashboard`
**DO** scroll to **Arraghibun Bello**'s card; point at the balance, **School fees
details**, **History**, and (when shown) **Pay ₦… online** and the last-payment
receipt.
**SHOW** the child card: name, admission number, *Outstanding* (or *✓ All fees
cleared*) and its buttons.
**CAPTION** `Each child shows what is owed and what to do next.`

### P-09 · Urgent notice — 5 s

**SCREEN · URL** `/parent/dashboard`
**DO** point at the red **URGENT NOTICE** card.
**SHOW** the notice with its title, description and event date.
**CAPTION** `Urgent school notices appear at the top.`
**NOTE** Seed a flash-notice event for the school first if none is showing.

### P-10 · Family update — 6 s

**SCREEN · URL** `/parent/dashboard`
**DO** point at the **Family update** card; tap **This is correct** (never send a
mistake note on camera).
**SHOW** the card with **This is correct** and the *This is a mistake — write a
note* disclosure.
**CAPTION** `When the school links a child to you, confirm it here.`
**NOTE** Seed the notice from the staff side first — Parents → **Manage family** →
**Add a pupil to this family** (DESIGN.md §3.3 step 5). If it was not seeded, skip
this scene.

### P-11 · Applications and calendar — 7 s

**SCREEN · URL** `/parent/dashboard`
**DO** scroll to the **Applications** card, then the **School Calendar** panel.
**SHOW** the applications card (count, `+ Apply for a child`) and the calendar
list.
**CAPTION** `Your applications and the school calendar, on one screen.`

---

## Chapter 4 — Fees & payments (73 s)

### P-12 · Tap Fees — 5 s

**SCREEN · URL** `/parent/fees` → `/parent/student/{id}/finance`
**DO** from the dashboard, tap **Fees**.
**SHOW** **Financial History** for Arraghibun, with the admission number button.
**CAPTION** `Tap Fees to see your child's bills and receipts.`

### P-13 · Documents at the top — 6 s

**SCREEN · URL** `/parent/student/{id}/finance`
**DO** point at **Download statement (PDF)** and **Admission letter (PDF)**.
**SHOW** both buttons, full width on the phone.
**CAPTION** `Download the statement or the admission letter any time.`

### P-14 · Bills — 6 s

**SCREEN · URL** `/parent/student/{id}/finance`
**DO** scroll to **Invoices (Bills)**; point at a bill's reference, term, status
pill and amount (and the `−₦… scholarship` line if one applies).
**SHOW** the invoice rows with their statuses.
**CAPTION** `Each bill shows its status, the amount and any scholarship.`

### P-15 · Open one bill — 5 s

**SCREEN · URL** `/finance/invoice/{id}`
**DO** tap **View** on the unpaid bill.
**SHOW** the bill page: invoice details and the payment choices.
**CAPTION** `Open a bill to pay it.`

### P-16 · Pay online — 7 s

**SCREEN · URL** `/finance/invoice/{id}` → `/parent/payments/{reference}`
**DO** tap **Pay online** (or **Pay ₦… online** on the fees screen); on the test
provider page pay with a test card; wait for the status page to read paid.
**SHOW** the payment status page → **Paid**, and the bill marked **Paid**.
**CAPTION** `Pay online by card — the bill clears straight away.`
**NOTE** Paystack **test** keys only. Cut away from the provider's page as soon as
the result is visible.

### P-17 · Pay by transfer — 8 s

**SCREEN · URL** `/finance/invoice/{id}` → `/parent/payments/transfer/{reference}`
**DO** tap **Pay by transfer**; point at the total rows, then the account number
and the **Copy** button.
**SHOW** **Pay by transfer**: School fees, Transfer charge, **Total to transfer**,
and the **Transfer to your account** card (account number, bank, Copy).
**CAPTION** `Or copy your account number and transfer exactly the total.`

### P-18 · Transfer confirmed — 5 s

**SCREEN · URL** `/parent/payments/{reference}`
**DO** after the (test) transfer lands, refresh the status page; show **Paid** and
the receipt link.
**SHOW** the payment status page reading paid, with the receipt.
**CAPTION** `The bill clears as soon as the money lands.`
**NOTE** If test mode cannot receive a real transfer, record a simulated
confirmation from the provider's test tools — never film real money.

### P-19 · Bank slip and proof upload — 8 s

**SCREEN · URL** `/finance/payment/slip/{id}`
**DO** open the bill → tap **Get payment slip** → on the slip page tap **Slip /
Upload Proof** → choose a receipt image → upload.
**SHOW** the flash *"Proof of payment uploaded! The bursar will verify it against
the bank."* and the payment showing **Pending**.
**CAPTION** `Paid at the bank? Upload the proof — it stays Pending.`
**NOTE** Uses the slip generated in DESIGN.md §3.3 step 5.

### P-20 · Receipts — 5 s

**SCREEN · URL** `/parent/student/{id}/finance`
**DO** open **Payment Receipts**; tap one receipt link.
**SHOW** a receipt page.
**CAPTION** `Receipts stay on your account — open any one.`

### P-21 · Statement PDF and its QR — 7 s

**SCREEN · URL** `/parent/student/{id}/statement.pdf` → `/verify/statement/{code}`
**DO** tap **Download statement (PDF)**; show the A4 statement with the QR code;
open the QR link.
**SHOW** the statement's first page, then the verification page confirming the
issuer and period (no amounts).
**CAPTION** `The QR on the statement proves the school issued it.`

### P-22 · Money we are holding — 6 s

**SCREEN · URL** `/parent/credits`
**DO** open **Money we are holding**; choose the bill in **Apply to**; tap **Apply
this payment**.
**SHOW** the credit card with its **Unassigned** pill and the Apply form (or the
empty state if none was seeded).
**CAPTION** `A transfer that does not match a bill is held — assign it.`
**NOTE** Requires a seeded unassigned credit (DESIGN.md §3.3 step 5); skip if
none was seeded.

### P-23 · You only see your own children — 5 s

**SCREEN · URL** `/parent/student/{other-id}/finance`
**DO** in the address bar, change Arraghibun's id to another pupil's id and press
Enter.
**SHOW** the refusal page: **"You are not authorized to view this student."**
**CAPTION** `Change the link to another family and the system says no.`

---

## Chapter 5 — Results (17 s)

### P-24 · Open Results — 6 s

**SCREEN · URL** `/reports/student`
**DO** tap the **Results** tab; choose the term if shown; view the report card.
**SHOW** the report card: subjects, marks, grade, position, attendance.
**CAPTION** `Tap Results to see the term's report card.`

### P-25 · Download the report card — 5 s

**SCREEN · URL** `/reports/student/pdf`
**DO** tap **Download PDF**; show the A4 report card.
**SHOW** the report card PDF.
**CAPTION** `Download or print the same report card.`

### P-26 · When there is no report yet — 6 s

**SCREEN · URL** `/reports/student`
**DO** two quick cuts: the unreleased state (**"… results are not released
yet"**), then the fees-held state (**"Report available when fees are cleared"**).
**SHOW** each state's page.
**CAPTION** `Not released yet, or fees still open — the page tells you which.`
**NOTE** Both are honest states; if they cannot be produced on the demo school
without undoing the P-24 release, use the playbook's screenshots (or skip and
state it in the QA sheet).

---

## Chapter 6 — Applications (37 s)

### P-27 · The applications list — 5 s

**SCREEN · URL** `/parent/applications`
**DO** tap the **Applications** tab.
**SHOW** **Admission Applications**, the list (if any), and the **+ Apply for
another child** button.
**CAPTION** `Apply for another child from the same account.`

### P-28 · The wizard, step 1 — 6 s

**SCREEN · URL** `/parent/applications` → `/parent/applications/new` →
`/parent/applications/{id}/edit` (the app creates the shell and redirects there,
so the wizard's address carries the new application's number)
**DO** tap **+ Apply for another child** (or **Start an application**); show
step 1 **The child** with the 1–5 progress.
**SHOW** the step-1 form and the **Save & finish later** control.
**CAPTION** `Five short steps — your answers save as you go.`
**NOTE** Leave the demo family's data in place; do not create a new child on
camera unless cleaned up afterwards. Each take leaves an empty `draft` row —
delete it before the next take.

### P-29 · Steps 2 to 5 — 8 s

**SCREEN · URL** `/parent/applications/{id}/edit`
**DO** tap Next through **Origin & health**, **Previous school**, **Guardian**,
**Review & submit** (do not fill every field on camera).
**SHOW** each step heading and the progress changing.
**CAPTION** `Child, origin, previous school, guardian — then review.`

### P-30 · Submitted — 5 s

**SCREEN · URL** `/parent/applications/{id}`
**DO** on the review step tap **Submit application** (paying the application fee
first if the school asks — the page says so).
**SHOW** the application page with its reference number and status.
**CAPTION** `You get a reference number the moment you submit.`

### P-31 · The school asks a question — 5 s

**SCREEN · URL** `/parent/applications/{id}/edit`
**DO** show the **"The school asked for more information"** box and its Edit
flow.
**SHOW** the info-request box on the application.
**CAPTION** `If the school asks a question, answer on the same application.`
**NOTE** Seed a `needs_info` application first or skip this scene.

### P-32 · New to the school — 8 s

**SCREEN · URL** `/apply`
**DO** open the public **Apply** page; show **Register**, the email-verification
message, then the parent dashboard after verifying.
**SHOW** the /apply entry page and the registration form.
**CAPTION** `No account yet? Start from the school's Apply page.`

---

## Chapter 7 — Extras (14 s)

### P-33 · Calendar — 5 s

**SCREEN · URL** `/parent/calendar/{year}/{month}`
**DO** from Home tap **View Full**; show the month grid and one event.
**SHOW** the month view with events and month navigation.
**CAPTION** `The school calendar shows the month's events.`

### P-34 · My Account — 6 s

**SCREEN · URL** `/account`
**DO** open your name in the header → **My Account**; show the profile form and
the change-password form.
**SHOW** *My Account* — *Your details and your password.*
**CAPTION** `Update your details and password under Account.`

### P-35 · Sign out — 3 s

**SCREEN · URL** any parent screen
**DO** tap the power icon in the header (**Sign out**); land on the sign-in page.
**SHOW** the sign-in page.
**CAPTION** `Sign out on a shared phone.`

---

## Chapter 8 — Outro (10 s)

### P-36 · Your school's link, again — 6 s

**SCREEN** static card.
**SHOW** the four links again — JSS highlighted — and *Help: the school office*.
**CAPTION** `Save your school's own link — and call the office for help.`

### P-37 · End card — 4 s

**SCREEN** end card.
**SHOW** **Gobarau Academy Katsina — JSS**; *Parent Portal*; Edus wordmark +
*Powered by Mu'ammil Web Services Limited* in the footer.
**CAPTION** `Gobarau Academy Katsina · gakjss.edus.ng`
**NOTE** No call to action beyond the school's own address and the office.

---

## Scene index (for the edit)

| ID | Ch. | Scene | Time |
|---|---|---|---|
| P-01 | 0 | Title card | 4 s |
| P-02 | 1 | Four schools, four links | 8 s |
| P-03 | 1 | The school's home page | 6 s |
| P-04 | 2 | Sign-in screen | 5 s |
| P-05 | 2 | Enter phone and password | 8 s |
| P-06 | 2 | Forgot password | 6 s |
| P-07 | 3 | The four places | 5 s |
| P-08 | 3 | A child's card | 8 s |
| P-09 | 3 | Urgent notice | 5 s |
| P-10 | 3 | Family update | 6 s |
| P-11 | 3 | Applications and calendar | 7 s |
| P-12 | 4 | Tap Fees | 5 s |
| P-13 | 4 | Documents at the top | 6 s |
| P-14 | 4 | Bills | 6 s |
| P-15 | 4 | Open one bill | 5 s |
| P-16 | 4 | Pay online | 7 s |
| P-17 | 4 | Pay by transfer | 8 s |
| P-18 | 4 | Transfer confirmed | 5 s |
| P-19 | 4 | Bank slip and proof upload | 8 s |
| P-20 | 4 | Receipts | 5 s |
| P-21 | 4 | Statement PDF and its QR | 7 s |
| P-22 | 4 | Money we are holding | 6 s |
| P-23 | 4 | You only see your own children | 5 s |
| P-24 | 5 | Open Results | 6 s |
| P-25 | 5 | Download the report card | 5 s |
| P-26 | 5 | When there is no report yet | 6 s |
| P-27 | 6 | The applications list | 5 s |
| P-28 | 6 | The wizard, step 1 | 6 s |
| P-29 | 6 | Steps 2 to 5 | 8 s |
| P-30 | 6 | Submitted | 5 s |
| P-31 | 6 | The school asks a question | 5 s |
| P-32 | 6 | New to the school | 8 s |
| P-33 | 7 | Calendar | 5 s |
| P-34 | 7 | My Account | 6 s |
| P-35 | 7 | Sign out | 3 s |
| P-36 | 8 | Your school's link, again | 6 s |
| P-37 | 8 | End card | 4 s |

**Total: 219 s ≈ 3 min 39 s** of scenes; with holds and chapter cards the cut
lands around **4–5 minutes**.

---

## Sample caption file (SRT)

The first three scenes, as an `.srt` — one block per scene at its timecode:

```srt
1
00:00:00,000 --> 00:00:04,000
Your child's school, on your phone.

2
00:00:04,000 --> 00:00:12,000
Each school has its own link. JSS is gakjss.edus.ng.

3
00:00:12,000 --> 00:00:18,000
This is your school's own website and portal.
```

---

## Before you publish (short list)

- [ ] every scene appears once, in ID order; total length close to 3:39 + holds
- [ ] captions match this file word for word — readable with the sound off
- [ ] no debug toolbar, no other tab, no real name / phone / account beyond the
      demo family
- [ ] the school's own link is correct in P-02, P-03, P-36
- [ ] no horizontal scrolling on any screen
- [ ] files named per DESIGN.md §5 (`edus-parent-gakjss-ch04-fees-v1.mp4`, …)

Full QA and publishing steps: [`DESIGN.md`](DESIGN.md) §7.
