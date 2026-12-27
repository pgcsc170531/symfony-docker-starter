# Edus advert — screen play

One scene per screen. `A-##` ids match [`NARRATION.md`](NARRATION.md) and the
clip names in `var/advert/` (`A-01-title.webm`, …).

**Tenant:** `http://beacon.localhost:8082` (Beacon Model Academy, fictional)
**Format:** two cuts of the same play — **desktop** 1920 × 1080 (1440 × 810
viewport, scale 1.3333) and **mobile** 1080 × 1920 (360 CSS px viewport, scale
3), 25 fps, visible cursor, **zoom-and-centre on every click** (1.4 on a click,
1.25 on a guided screen). See [`DESIGN.md`](DESIGN.md) §3.
**Cast:** proprietor `proprietor@beaconmodel.ng` · teacher `teacher@beaconmodel.ng`
· form teacher `ahmed.adeyemi@beaconmodel.ng` · parent `08031000002` — password
`12345678` for all.

| # | Scene | Who | Screen · URL | What is on screen | Caption |
|---|---|---|---|---|---|
| A-01 | Title card | — | static card | crest, **Beacon Model Academy**, *run on Edus* | `One school. One place.` |
| A-02 | The whole school on one screen | proprietor | `/dashboard` | overview KPIs, term readiness, finance | `Every figure in one place` |
| A-03 | Results move through a chain | proprietor | `/tenant/approvals` | the approval chain | `Form teacher → HOD → year group` |
| A-04 | Day one: your pupils, in bulk | proprietor | `/quick-enroll/` | bulk import card + template | `Upload your pupil list` |
| A-05 | Every pupil on one list | proprietor | `/students/` | the roll, 762 pupils | `Every pupil, one list` |
| A-06 | The parent's phone is the account | proprietor | `/parents/` | parents with phone numbers | `The phone number is the login` |
| A-07 | A seat for every worker | proprietor | `/staff/` | staff with their roles | `A seat for every worker` |
| A-08 | Fees set once, per class | proprietor | `/finance/structure/` | the term's fee schedule | `Fees set once, billed to all` |
| A-09 | Money collected before Edus | proprietor | `/finance/fees/import` | opening-balance CSV import | `Bring your cash book into Edus` |
| A-10 | At the counter | bursar | `/finance/payment/terminal/13` | a pupil's bill, pay cash | `Take the payment at the counter` |
| A-11 | The receipt | bursar | `/finance/payment/receipt/118` | printed receipt, crest, QR | `A receipt the parent can keep` |
| A-12 | Payments from the phone | bursar | `/finance/payment/verify` | transfers waiting to confirm | `Parents pay from the phone` |
| A-13 | The reports the proprietor asks for | proprietor | `/finance/reports` | fee reports index | `The reports a proprietor asks for` |
| A-14 | Results: the teacher's screen | teacher | `/tenant/results/entry` → `286` | one subject's mark sheet | `CA, test, exam — in one sheet` |
| A-15 | One click to confirm | form teacher | `/tenant/approvals` | the form teacher's confirm list | `The form teacher confirms` |
| A-16 | The whole class, printed at once | proprietor | `/reports/printing` | class print desk | `A whole class in one print run` |
| A-17 | The same report card, on the phone | parent | `/reports/student` | the report card | `The parent sees it at once` |
| A-18 | The teacher's day | form teacher | `/my-class` | My Class duties | `The teacher's day, simplified` |
| A-19 | Attendance, one tap a pupil | form teacher | `/my-class/attendance` | the register | `Attendance in one tap` |
| A-20 | What the parent sees | parent | `/parent/dashboard` | the parent portal | `Everything a parent needs` |
| A-21 | End card | — | static card | **Edus.** wordmark + CTA | `Edus — the school operating system` |
