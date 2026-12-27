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

## 3. Recording — two cuts, one play

The advert ships in two cuts from the same screen play and the same voice:

| Cut | Recorder | Output | What it is |
|---|---|---|---|
| **desktop** (16:9) | `/tmp/edus-pw/record-advert-desktop.js` | `var/advert/desktop/`, 1920 × 1080 | the full desktop screen — the cut a proprietor watches on a laptop |
| **mobile** (9:16) | `/tmp/edus-pw/record-advert.js` | `var/advert/mobile/`, 1080 × 1920 | the phone cut for social feeds |

Both use the parent tutorial's rig (`docs/tutorials/parent/DESIGN.md` §7): a
wrapper page holding the app in an iframe, a visible cursor injected into the
frame, `recordVideo` at the target size, one clip per scene —
`A-01-title.webm … A-21-end-card.webm` — with `process.argv[2]` taking a
comma-separated scene list for re-recording a single scene.

| | desktop wrapper | mobile wrapper |
|---|---|---|
| iframe CSS size | 1440 × 810 | 360 × 640 |
| scale | 1.3333 | 3 |
| background | `#F8FAFC` (light — no dark flash while zooming) | same |

### Zoom on click

A click **zooms and centres** on the point being touched, so the viewer reads the
field the cursor is on without the picture sliding off an edge:

```js
window.__zoom = (cx, cy, scale) => {          // cx,cy = frame coordinates of the click
  const s = BASE * scale;
  let tx = innerWidth / 2 - cx * s, ty = innerHeight / 2 - cy * s;
  // clamp so the wrapper never shows empty space at an edge
  app.style.transform = `translate(${tx}px,${ty}px) scale(${s})`;
};
window.__unzoom = () => { app.style.transform = 'translate(0px,0px) scale(' + BASE + ')'; };
```

- `cursorClick` zooms to **1.4**, clicks, unzooms. `cursorTour` zooms to **1.25**
  on the first stop of a guided screen.
- Transform origin is the wrapper's centre and the translation is clamped, which
  is why the left edge is never cropped. 1.75 / 1.55 were tried first and cut
  too much of the sidebar away.
- `moveCursorTo` re-injects the cursor at the start of every move — a navigation
  inside the iframe wipes `window.__cursor` and the cursor silently vanished.

Each scene logs in as the cast member whose screen it shows (the recorder keeps
one session per role).

---

## 3b. Building a cut

```bash
# desktop
VIDEO_DIR=$PWD/var/advert/desktop VIDEO_PREFIX=advert \
NARRATION_FILE=$PWD/docs/advert/NARRATION.md \
VOICE_WORK_DIR=/tmp/edus-voice-ad-desk node tools/tts/build-voiceover.js

# mobile — same command, mobile dir
VIDEO_DIR=$PWD/var/advert/mobile VIDEO_PREFIX=advert \
NARRATION_FILE=$PWD/docs/advert/NARRATION.md \
VOICE_WORK_DIR=/tmp/edus-voice-ad-mob node tools/tts/build-voiceover.js
```

⚠️ **A scene's picture must be held with `tpad`, and the trim must use input
seeking.** `trim`/`-t` on the *filter* chain emits no padding frames, so a scene
whose recording is shorter than its narration froze instead of holding (one
scene came out 85 frames / 3.4 s against 12.25 s of audio). `build-voiceover.js`
now passes `-ss`/`-t` **before** `-i` and keeps only `tpad=stop_mode=clone` in
the filter graph. If hold frames go missing again, `check-sync.js` reports the
scene as short and the frame count (`-map 0:v:0 -f null -`) no longer matches
duration × 25.

---

## 4. Voice & sync

The voice is the local **Kokoro** service — the only narrator this project uses
(see `.github/copilot-instructions.md`):

```bash
# verify a finished cut (exit 1 = the voice runs ahead of the picture)
VIDEO_DIR=$PWD/var/advert/desktop VIDEO_PREFIX=advert node tools/tts/check-sync.js
VIDEO_DIR=$PWD/var/advert/mobile  VIDEO_PREFIX=advert node tools/tts/check-sync.js
```

Both cuts share the voice — the narration is identical, only the wrapper differs.
Add `--webm` to the build for a VP9/Opus web copy (slow, ~10 min per cut).

`build-voiceover.js` synthesises every scene in one batch, trims the dead lead
so each scene opens on the action, starts the voice 0.4 s in, holds the last
frame while the sentence finishes, and writes `timeline.json`. `check-sync.js`
re-measures the clips and **fails** if the voice runs ahead of the picture, a
scene opens on a blank screen, or the join is shorter than the timeline.

A *long hold* warning is not a failure: it means the recording is shorter than
its narration and the last frame is frozen to cover it. Fix it by recording the
scene longer or shortening the sentence.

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
