#!/usr/bin/env node
'use strict';

/**
 * Build the parent-tutorial voice-over with Kokoro — in sync with the picture.
 *
 *   1. read the narration  (docs/tutorials/parent/NARRATION.md)
 *   2. synthesise the batch through the local kokoro-tts container
 *      — one start / health-check / generate / stop cycle for the whole run
 *   3. probe every clip: how long the loading screen lasts, when the picture
 *      first moves, when the last thing happens
 *   4. trim the dead lead so the scene OPENS on the action, and start the
 *      narration 0.4 s in — the voice never runs ahead of the screen
 *   5. clean each take (pause squeeze + high-pass + loudness), hold the last
 *      frame while the rest of the sentence plays, and join the scenes
 *   6. write the mp4 + .srt + MANIFEST + the timeline check-sync.js verifies
 *
 * Usage
 * -----
 *   node tools/tts/build-voiceover.js            # reuse takes that already exist
 *   node tools/tts/build-voiceover.js --force    # re-synthesise every scene
 *   node tools/tts/build-voiceover.js --webm     # also transcode the .webm
 *   node tools/tts/build-voiceover.js --scenes P-12,P-14   # only these scenes
 *
 * Env
 * ---
 *   DOCKER_BIN   docker CLI (auto-detected; on WSL it finds docker.exe)
 *   FFMPEG_BIN   full ffmpeg with the concat demuxer (default: ffmpeg-static)
 *   KOKORO_VOICE default voice (af_heart)
 */

const fs = require('fs');
const path = require('path');

const kokoro = require('./kokoro-tts');
const { cues, parseNarration, toSrt } = require('./narration');
const { duration, run } = require('./ffmpeg');
const { probeClip } = require('./clip-probe');

const REPO_ROOT = path.resolve(__dirname, '..', '..');
const OUT_DIR = process.env.VIDEO_DIR || path.join(REPO_ROOT, 'var/parent-video');
const VOICE_DIR = path.join(OUT_DIR, 'voice');
const WORK_DIR = process.env.VOICE_WORK_DIR || '/tmp/edus-voice';
const NARRATION = process.env.NARRATION_FILE || path.join(REPO_ROOT, 'docs/tutorials/parent/NARRATION.md');
const PREFIX = process.env.VIDEO_PREFIX || 'parent-tutorial';
const META_FILE = process.env.VIDEO_META || '';

// ── Placement rules (check-sync.js enforces the same numbers) ──────────────
const LEAD_MS = 400;      // narration starts this long after the scene opens
const TAIL_MS = 700;      // silence after the voice ends, minimum
const PRE_ROLL = 0.8;     // seconds of page shown before the first action
const SETTLE = 1.0;       // seconds the result is shown before the hold
const GAP = 0.45;         // longest pause kept inside a take (seconds)
const MAX_CUE = 100;      // characters per subtitle cue

/** Squeeze the long TTS pauses and level the voice into a clean 48 kHz wav. */
function cleanTake(mp3, wav) {
  const filter = [
    `silenceremove=stop_periods=-1:stop_duration=${GAP}:stop_threshold=-40dB:detection=peak`,
    'highpass=f=90',
    'loudnorm=I=-16:TP=-1.5:LRA=11',
  ].join(',');

  run(['-hide_banner', '-loglevel', 'error', '-y', '-i', mp3, '-af', filter,
    '-ar', '48000', '-ac', '2', wav], `clean ${path.basename(mp3)}`);
}

function sceneId(file) {
  return file.split('-').slice(0, 2).join('-');
}

function parseArgs(argv) {
  const options = { force: false, webm: false, scenes: null };
  for (let i = 0; i < argv.length; i++) {
    const arg = argv[i];
    if (arg === '--force') options.force = true;
    else if (arg === '--webm') options.webm = true;
    else if (arg === '--scenes') options.scenes = new Set((argv[++i] || '').split(',').map((s) => s.trim()));
  }

  return options;
}

/**
 * Where the scene actually begins and ends inside the recording.
 *
 * The capture sits on a page for a while before it touches anything (and a
 * fresh navigation shows a white loading screen first). Cutting that lead is
 * what keeps the narration level with the picture: the scene opens on the page,
 * the action lands ~PRE_ROLL later, and the result is held while the sentence
 * finishes.
 */
function planScene(clip) {
  const probe = probeClip(clip);

  const latestStart = Math.max(0, probe.duration - 0.4);
  const wantedStart = Math.max(probe.motionStart - PRE_ROLL, probe.blankLeadEnd);
  const trimStart = Math.min(Math.max(0, wantedStart), latestStart);

  const rawEnd = probe.moved ? probe.motionEnd + SETTLE : probe.duration;
  const trimEnd = Math.min(probe.duration, Math.max(rawEnd, trimStart + 0.4));

  return {
    probe,
    trimStart,
    trimEnd,
    clipLength: trimEnd - trimStart,
    actionAt: Math.max(0, probe.motionStart - trimStart),
    actionEndsAt: Math.max(0, Math.min(probe.motionEnd, trimEnd) - trimStart),
  };
}

async function main() {
  const options = parseArgs(process.argv.slice(2));
  fs.mkdirSync(VOICE_DIR, { recursive: true });
  fs.mkdirSync(WORK_DIR, { recursive: true });

  const narration = parseNarration(NARRATION);
  const clips = fs.readdirSync(OUT_DIR)
    .filter((file) => /^[A-Z]{1,2}-\d+-.*\.webm$/.test(file))
    .filter((file) => !options.scenes || options.scenes.has(sceneId(file)))
    .sort();

  if (clips.length === 0) {
    throw new Error(`no scene clips found in ${OUT_DIR} (expected <ID>-slug.webm, e.g. P-01-title.webm)`);
  }

  // ── 1. Voice: one batch, one start/stop cycle ────────────────────────
  const jobs = [];
  for (const clip of clips) {
    const id = sceneId(clip);
    const text = narration[id];
    if (!text) throw new Error(`no narration for ${id} in ${path.basename(NARRATION)}`);

    const mp3 = path.join(VOICE_DIR, `${id}.mp3`);
    if (options.force || !fs.existsSync(mp3) || fs.statSync(mp3).size < 1000) {
      jobs.push({ id, text, file: mp3 });
    }
  }

  if (jobs.length > 0) {
    console.log(`1) synthesising ${jobs.length} scene${jobs.length === 1 ? '' : 's'} with Kokoro (${kokoro.DEFAULT_VOICE})…`);
    const { waitedMs } = await kokoro.generateBatch(jobs);
    console.log(`   kokoro-tts ready after ${(waitedMs / 1000).toFixed(1)} s, stopped.`);
  } else {
    console.log('1) voice: every scene already has a take (use --force to redo).');
  }

  // ── 2. Clean the takes ───────────────────────────────────────────────
  console.log('2) cleaning takes (pause squeeze + loudness)…');
  for (const clip of clips) {
    const id = sceneId(clip);
    const mp3 = path.join(VOICE_DIR, `${id}.mp3`);
    const wav = path.join(VOICE_DIR, `${id}.wav`);
    if (
      options.force ||
      !fs.existsSync(wav) ||
      fs.statSync(wav).mtimeMs < fs.statSync(mp3).mtimeMs
    ) {
      cleanTake(mp3, wav);
    }
  }

  // ── 3. Compose each scene, in sync ───────────────────────────────────
  console.log('3) probing each clip, trimming the dead lead, placing the voice…');
  const listLines = [];
  const allCues = [];
  const rows = [];
  const timeline = [];
  let cursor = 0;

  for (const clip of clips) {
    const id = sceneId(clip);
    const wav = path.join(VOICE_DIR, `${id}.wav`);
    const plan = planScene(path.join(OUT_DIR, clip));
    const voiceLength = duration(wav);

    const sceneLength = Math.max(plan.clipLength, voiceLength + (LEAD_MS + TAIL_MS) / 1000);
    const hold = Math.max(0, sceneLength - plan.clipLength);
    const outScene = path.join(WORK_DIR, `${id}.mp4`);

    // The clip is cut with INPUT seeking, not with the `trim` filter: `tpad`
    // placed after `trim` in this ffmpeg build emits no padding frames, so the
    // held picture never became real video — the audio carried it and players
    // stopped on the last frame. -ss/-t on the input gives tpad the frames.
    const videoFilter = hold > 0.001
      ? `tpad=stop_mode=clone:stop_duration=${hold.toFixed(3)}`
      : 'null';
    const audioFilter = `adelay=${LEAD_MS}:all=1,apad=whole_dur=${sceneLength.toFixed(3)}`;

    run([
      '-hide_banner', '-loglevel', 'error', '-y',
      '-ss', plan.trimStart.toFixed(3), '-t', plan.clipLength.toFixed(3),
      '-i', path.join(OUT_DIR, clip), '-i', wav,
      '-filter_complex', `[0:v]${videoFilter},setpts=PTS-STARTPTS[v];[1:a]${audioFilter}[a]`,
      '-map', '[v]', '-map', '[a]',
      '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '20', '-pix_fmt', 'yuv420p', '-r', '25',
      '-c:a', 'aac', '-b:a', '160k', '-ar', '48000', '-ac', '2',
      '-t', sceneLength.toFixed(3), '-movflags', '+faststart', outScene,
    ], `scene ${id}`);

    listLines.push(`file '${outScene}'`);
    allCues.push(...cues(narration[id], cursor + LEAD_MS / 1000, voiceLength, { maxChars: MAX_CUE }));

    rows.push({
      id,
      clip: plan.clipLength,
      voice: voiceLength,
      scene: sceneLength,
      actionAt: plan.actionAt,
      hold,
    });
    timeline.push({
      id,
      clip,
      recorded: plan.probe,
      trimStart: plan.trimStart,
      trimEnd: plan.trimEnd,
      clipLength: plan.clipLength,
      actionAt: plan.actionAt,
      actionEndsAt: plan.actionEndsAt,
      voiceStart: LEAD_MS / 1000,
      voiceLength,
      sceneStart: cursor,
      sceneLength,
      hold,
    });
    cursor += sceneLength;

    console.log(
      `  ${id}: recorded ${plan.probe.duration.toFixed(2)} s → keep ${plan.trimStart.toFixed(2)}–${plan.trimEnd.toFixed(2)} s` +
      ` · action at ${plan.actionAt.toFixed(2)} s · voice ${LEAD_MS / 1000}–${(LEAD_MS / 1000 + voiceLength).toFixed(2)} s` +
      ` · scene ${sceneLength.toFixed(2)} s (hold ${hold.toFixed(2)} s)`
    );
  }

  fs.writeFileSync(
    path.join(WORK_DIR, 'timeline.json'),
    JSON.stringify({ lead: LEAD_MS / 1000, preRoll: PRE_ROLL, settle: SETTLE, scenes: timeline }, null, 2)
  );

  if (options.scenes) {
    console.log('\npartial build (--scenes): skipping the join');
    return;
  }

  // ── 4. Join + subtitles ──────────────────────────────────────────────
  console.log('4) concatenating + subtitles…');
  fs.writeFileSync(path.join(WORK_DIR, 'list.txt'), listLines.join('\n') + '\n');
  fs.writeFileSync(path.join(OUT_DIR, 'timeline.json'), JSON.stringify(
    { lead: LEAD_MS / 1000, preRoll: PRE_ROLL, settle: SETTLE, scenes: timeline }, null, 2
  ) + '\n');

  const mp4 = path.join(OUT_DIR, `${PREFIX}-complete.mp4`);
  run([
    '-hide_banner', '-loglevel', 'error', '-y',
    '-f', 'concat', '-safe', '0', '-i', path.join(WORK_DIR, 'list.txt'),
    '-c', 'copy', '-movflags', '+faststart', mp4,
  ], 'concat');

  fs.writeFileSync(path.join(OUT_DIR, `${PREFIX}-complete.srt`), toSrt(allCues));

  const total = cursor;
  const minutes = Math.floor(total / 60);
  const seconds = Math.round(total % 60);
  const stamp = `${minutes}m ${String(seconds).padStart(2, '0')}s`;

  // Optional project metadata: {title, lines:[…]}
  const meta = META_FILE && fs.existsSync(META_FILE)
    ? JSON.parse(fs.readFileSync(META_FILE, 'utf8'))
    : {};
  const title = meta.title || 'Parent tutorial — captured scenes';
  const metaLines = meta.lines || [
    '- Format: 1080×1920 (9:16), 25 fps, one clip per screen-play scene, visible cursor.',
  ];
  const narrationRef = path.relative(REPO_ROOT, NARRATION);

  fs.writeFileSync(path.join(OUT_DIR, 'MANIFEST.md'), [
    `# ${title}`,
    '',
    ...metaLines,
    '',
    '## Complete video (voiced)',
    '',
    '| File | What it is |',
    '|---|---|',
    `| \`${PREFIX}-complete.mp4\` | H.264 + AAC, ${stamp} |`,
    `| \`${PREFIX}-complete.webm\` | VP9 + Opus copy of the same cut |`,
    `| \`${PREFIX}-complete.srt\` | narration subtitles, one cue per sentence |`,
    '| `timeline.json` | where every scene, action and first word sits — verified by `check-sync.js` |',
    '| `voice/<ID>.mp3` / `.wav` | the Kokoro take and its cleaned version |',
    '',
    '**Voice:** local `kokoro-tts` service (Kokoro-FastAPI on 127.0.0.1:8880),',
    `voice \`${kokoro.DEFAULT_VOICE}\`, speed ${kokoro.DEFAULT_SPEED}, read from`,
    `\`${narrationRef}\` through the pronunciation pass in`,
    '`tools/tts/kokoro-tts.js`. The container is started for the batch and stopped',
    'straight after (`docker compose stop kokoro-tts`) — it holds no RAM when idle.',
    '',
    '**Sync:** each clip is probed for its loading screen and its first movement; the',
    `dead lead is trimmed so the scene opens on the action, and the narration starts`,
    `${(LEAD_MS / 1000).toFixed(2)} s into the scene — never before the picture moves.`,
    '`node tools/tts/check-sync.js` re-measures and fails the build on any scene where',
    'the voice runs ahead of the screen.',
    '',
    '## Scenes',
    '',
    '| Scene | Kept | Action at | Voice at | Voice length | Scene | Hold |',
    '|---|---|---|---|---|---|---|',
    ...rows.map((r) => `| ${r.id} | ${r.clip.toFixed(2)} s | ${r.actionAt.toFixed(2)} s | ` +
      `${(LEAD_MS / 1000).toFixed(2)} s | ${r.voice.toFixed(2)} s | ${r.scene.toFixed(2)} s | ${r.hold.toFixed(2)} s |`),
    '',
    `Total: **${stamp}** across ${rows.length} scenes.`,
    '',
  ].join('\n'));

  // ── 5. Optional VP9 copy ─────────────────────────────────────────────
  if (options.webm) {
    console.log('5) webm (VP9/Opus)…');
    run([
      '-hide_banner', '-loglevel', 'error', '-y', '-i', mp4,
      '-c:v', 'libvpx-vp9', '-b:v', '0', '-crf', '34', '-row-mt', '1',
      '-deadline', 'realtime', '-cpu-used', '4',
      '-c:a', 'libopus', '-b:a', '96k',
      path.join(OUT_DIR, `${PREFIX}-complete.webm`),
    ], 'webm');
  }

  console.log(`\nDONE: ${mp4} — ${duration(mp4).toFixed(2)} s`);
}

main().catch((error) => {
  console.error('FAILED:', error.message);
  process.exit(1);
});
