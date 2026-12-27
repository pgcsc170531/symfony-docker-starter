# Edus advert — design & production

A short vertical advert for school proprietors: what Edus does for a school,
from the first pupil uploaded to the report card in a parent's hand.

| Deliverable | File |
|---|---|
| The words | [`NARRATION.md`](NARRATION.md) |
| The scenes | [`SCREEN-PLAY.md`](SCREEN-PLAY.md) |
| This design | `DESIGN.md` |
| The video | `var/advert/advert-complete.mp4` (+ `.webm`, `.srt`) — **gitignored** |

---

## 1. Why a fictional school

The advert is public, so it must not show one real school's pupils, phones or
bills — the school whose records were used to shape the demo never gave
permission for an advert. The demo school is therefore **Beacon Model Academy,
Kaduna**, built by cloning a real school's database shape and then replacing
every human in it:

```
school_beacon  ←  school_gakprimary   (structure, bills, payments, marks)
                 then tools/demo/anonymise_advert_school.py
```

The script rewrites pupil names, family names, phone numbers, staff names and
email addresses, applicant records, and the school's own identity (name, address,
motto, principal, bank details, logo, subdomain), and clears free text that had
quoted a person. It is deterministic: re-running it produces the same school.

**Result:** 762 pupils, 677 families, 46 staff, 19 classes, 1,492 bills, 758
payments, 41,880 marks — and not one real name.

### The cast shown on screen

| Role | Login | Password |
|---|---|---|
| Proprietor (super admin) | `proprietor@beaconmodel.ng` — Alhaji Sani Bello | `12345678` |
| Principal / HOD | `principal@beaconmodel.ng` — Mrs. Hauwa Okonkwo | `12345678` |
| Bursar | `bursar@beaconmodel.ng` — Mr. Emeka Adeyemi | `12345678` |
| Subject teacher | `teacher@beaconmodel.ng` — Mr. Umar Abubakar | `12345678` |
| Form teacher, Primary 2 BAOBAB | `ahmed.adeyemi@beaconmodel.ng` — Mr. Ahmed Adeyemi | `12345678` |
| Parent (hero family) | `08031000002` — Mrs. Amina Bello, child Aisha Bello (P25/007) | `12345678` |

### The story the data tells

- **First Term** is the running term (moved back to active; it holds 41,880
  marks and is approved end to end, so report cards are released).
- **Second Term** exists and is billed (732 bills) — the "new term billed
  automatically" story, and Aisha's unpaid second-term bill with a pending
  transfer for the verification scene.
- 709 bills paid, 36 part-paid, 747 unpaid — a realistic, mid-collection school.

### Logo

`beacon-crest.png` is **original artwork** drawn with GD by
`var/make-crest.php` (navy shield, gold rim, beacon flame) — no downloaded asset,
no licence to argue about.

---

## 2. How the school was made

```bash
# 1. clone the shape
docker exec edus-recording-db sh -lc \
  "mysqldump -uroot -proot school_gakprimary | mysql -uroot -proot school_beacon"

# 2. register the tenant in landlord_db (id 23, active subscription)
#    name 'Beacon Model Academy', subdomain 'beacon', db 'school_beacon'

# 3. replace every human + the identity
DOCKER_BIN="/mnt/c/Program Files/Docker/Docker/resources/bin/docker.exe" \
  python3 tools/demo/anonymise_advert_school.py \
    --tenant school_beacon --landlord-school-id 23 \
    --school-name "Beacon Model Academy" --subdomain beacon --domain beaconmodel.ng
```

Then the demo story (term, approvals) and the cast passwords, per §1.

---

## 3. Recording

Same rig as the parent tutorial (`docs/tutorials/parent/DESIGN.md` §7): a wrapper
page with the app in a 360 × 640 iframe scaled 3×, a visible cursor injected into
the frame, `recordVideo` at 1080 × 1920, one clip per scene into `var/advert/`:

```
A-01-title.webm … A-21-end-card.webm
```

Each scene logs in as the cast member whose screen it shows (the capture script
keeps one session per role).

---

## 4. Voice & sync

The voice is the local **Kokoro** service — the only narrator this project uses
(see `.github/copilot-instructions.md`):

```bash
VIDEO_DIR=var/advert VIDEO_PREFIX=advert \
NARRATION_FILE=docs/advert/NARRATION.md \
  node tools/tts/build-voiceover.js --webm

VIDEO_DIR=var/advert VIDEO_PREFIX=advert node tools/tts/check-sync.js
```

`build-voiceover.js` synthesises every scene in one batch, trims the dead lead
so each scene opens on the action, starts the voice 0.4 s in, holds the last
frame while the sentence finishes, and writes `timeline.json`. `check-sync.js`
re-measures the clips and **fails** if the voice runs ahead of the picture, a
scene opens on a blank screen, or the join is shorter than the timeline.

---

## 5. Scene map

| Act | Scenes | The point |
|---|---|---|
| Open | A-01 – A-03 | one screen for the whole school; results move through a chain |
| Day one | A-04 – A-08 | upload the roll → pupil, admission number, bills and parent login are made for you; the phone number **is** the parent's account; a seat for every worker; fees set once per class |
| Money | A-09 – A-13 | bring a cash book in by CSV; the counter and its receipt; transfers verified; the reports a proprietor asks for |
| Results | A-14 – A-17 | the teacher's sheet, the form teacher's confirm, the whole class printed at once, the same card on the parent's phone |
| Day to day | A-18 – A-19 | My Class: attendance, remarks, behaviour |
| Close | A-20 – A-21 | what the parent sees; the Edus wordmark |

---

## 6. Rules that must hold

- **Never** show a real pupil, a real phone number or a real school's name. The
  anonymiser is the only thing standing between a school's records and a public
  video — run it, then grep the database for the original name.
- **Kokoro only** for the voice; the service is started for the batch and stopped
  straight after (`tts` profile — never on the server).
- **`check-sync.js` must pass** before a cut is published.
- The video files stay in `var/advert/` (gitignored) — the repository ships the
  script and the design, not the megabytes.
