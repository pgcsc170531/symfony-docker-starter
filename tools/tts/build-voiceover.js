#!/usr/bin/env node
'use strict';

/**
 * Build the parent-tutorial voice-over with Kokoro.
 *
 *   1. read the narration  (docs/tutorials/parent/NARRATION.md)
 *   2. synthesise the batch through the local kokoro-tts container
 *      — one start / health-check / generate / stop cycle for the whole run
 *   3. clean each take (pause squeeze + high-pass + loudness)
 *   4. hold each recorded scene until its narration ends, and join the scenes
 *   5. write the mp4 + .srt + MANIFEST (and a VP9 .webm when asked)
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
 *   DOCKER_BIN   docker CLI (default `docker`; on WSL the docker.exe path)
 *   FFMPEG_BIN   full ffmpeg with the concat demuxer (default: ffmpeg-static)
 *   KOKORO_VOICE default voice (af_heart)
 */

const fs = require('fs');
const path = require('path');
const { spawnSync } = require('child_process');

const kokoro = require('./kokoro-tts');
const { cues, parseNarration, toSrt } = require('./narration');

const REPO_ROOT = path.resolve(__dirname, '..', '..');
const OUT_DIR = process.env.VIDEO_DIR || path.join(REPO_ROOT, 'var/parent-video');
const VOICE_DIR = path.join(OUT_DIR, 'voice');
const WORK_DIR = process.env.VOICE_WORK_DIR || '/tmp/edus-voice';
const NARRATION = path.join(REPO_ROOT, 'docs/tutorials/parent/NARRATION.md');

const LEAD_MS = 400;      // silence before the voice starts in a scene
const TAIL_MS = 700;      // silence after it ends, minimum
const GAP = 0.45;         // longest pause kept inside a take (seconds)
const MAX_CUE = 100;      // characters per subtitle cue

/** Full ffmpeg — the Playwright-shipped one has no concat demuxer. */
function ffmpegPath() {
  if (process.env.FFMPEG_BIN) return process.env.FFMPEG_BIN;

  const candidates = [
    path.join(REPO_ROOT, 'node_modules/ffmpeg-static/ffmpeg'),
    '/tmp/edus-pw/node_modules/ffmpeg-static/ffmpeg',
  ];
  for (const candidate of candidates) {
    if (fs.existsSync(candidate)) return candidate;
  }

  return 'ffmpeg';
}

const FF = ffmpegPath();

function duration(file) {
  const result = spawnSync(FF, ['-hide_banner', '-i', file], { encoding: 'utf8' });
  const match = (result.stderr || '').match(/Duration: (\d+):(\d+):(\d+\.\d+)/);
  if (!match) throw new Error(`could not read the duration of ${file}`);

  return Number(match[1]) * 3600 + Number(match[2]) * 60 + Number(match[3]);
}

function run(args, what) {
  const result = spawnSync(FF, args, { encoding: 'utf8' });
  if (result.status !== 0) {
    throw new Error(`ffmpeg failed (${what}):\n${(result.stderr || '').trim()}`);
  }
}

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

async function main() {
  const options = parseArgs(process.argv.slice(2));
  fs.mkdirSync(VOICE_DIR, { recursive: true });
  fs.mkdirSync(WORK_DIR, { recursive: true });

  const narration = parseNarration(NARRATION);
  const clips = fs.readdirSync(OUT_DIR)
    .filter((file) => /^P-\d+-.*\.webm$/.test(file))
    .filter((file) => !options.scenes || options.scenes.has(sceneId(file)))
    .sort();

  if (clips.length === 0) {
    throw new Error(`no scene clips found in ${OUT_DIR} (expected P-XX-slug.webm)`);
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

  // ── 3. Compose each scene ────────────────────────────────────────────
  console.log('3) composing each scene with its voice…');
  const listLines = [];
  const allCues = [];
  const rows = [];
  let cursor = 0;

  for (const clip of clips) {
    const id = sceneId(clip);
    const wav = path.join(VOICE_DIR, `${id}.wav`);
    const clipSeconds = duration(path.join(OUT_DIR, clip));
    const voiceSeconds = duration(wav);
    const sceneSeconds = Math.max(clipSeconds, voiceSeconds + (LEAD_MS + TAIL_MS) / 1000);
    const hold = Math.max(0, sceneSeconds - clipSeconds);
    const outScene = path.join(WORK_DIR, `${id}.mp4`);

    const videoFilter = hold > 0.001 ? `tpad=stop_mode=clone:stop_duration=${hold.toFixed(3)}` : 'null';
    const audioFilter = `adelay=${LEAD_MS}:all=1,apad=whole_dur=${sceneSeconds.toFixed(3)}`;

    run([
      '-hide_banner', '-loglevel', 'error', '-y',
      '-i', path.join(OUT_DIR, clip), '-i', wav,
      '-filter_complex', `[0:v]${videoFilter}[v];[1:a]${audioFilter}[a]`,
      '-map', '[v]', '-map', '[a]',
      '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '20', '-pix_fmt', 'yuv420p', '-r', '25',
      '-c:a', 'aac', '-b:a', '160k', '-ar', '48000', '-ac', '2',
      '-t', sceneSeconds.toFixed(3), '-movflags', '+faststart', outScene,
    ], `scene ${id}`);

    listLines.push(`file '${outScene}'`);
    allCues.push(...cues(narration[id], cursor + LEAD_MS / 1000, voiceSeconds, { maxChars: MAX_CUE }));
    cursor += sceneSeconds;
    rows.push({ id, clip: clipSeconds, voice: voiceSeconds, scene: sceneSeconds });
    console.log(`  ${id}: clip ${clipSeconds.toFixed(2)} s, voice ${voiceSeconds.toFixed(2)} s → ${sceneSeconds.toFixed(2)} s`);
  }

  if (options.scenes) {
    console.log('\npartial build (--scenes): skipping the join');
    return;
  }

  // ── 4. Join + subtitles ──────────────────────────────────────────────
  console.log('4) concatenating + subtitles…');
  fs.writeFileSync(path.join(WORK_DIR, 'list.txt'), listLines.join('\n') + '\n');

  const mp4 = path.join(OUT_DIR, 'parent-tutorial-complete.mp4');
  run([
    '-hide_banner', '-loglevel', 'error', '-y',
    '-f', 'concat', '-safe', '0', '-i', path.join(WORK_DIR, 'list.txt'),
    '-c', 'copy', '-movflags', '+faststart', mp4,
  ], 'concat');

  fs.writeFileSync(path.join(OUT_DIR, 'parent-tutorial-complete.srt'), toSrt(allCues));

  const total = cursor;
  const minutes = Math.floor(total / 60);
  const seconds = Math.round(total % 60);
  const stamp = `${minutes}m ${String(seconds).padStart(2, '0')}s`;

  fs.writeFileSync(path.join(OUT_DIR, 'MANIFEST.md'), [
    '# Parent tutorial — captured scenes (Primary demo)',
    '',
    '- School: GOBARAU ACADEMY KATSINA — PRIMARY (`gakprimary.edus.ng`)',
    '- Format: 1080×1920 (9:16), 25 fps, one clip per screen-play scene, visible cursor.',
    '- Demo parent: `8069692814`; child MARYAM, `P25/007`, Primary 2 BAOBAB.',
    '',
    '## Complete video (voiced)',
    '',
    '| File | What it is |',
    '|---|---|',
    `| \`parent-tutorial-complete.mp4\` | H.264 + AAC, ${stamp} |`,
    '| `parent-tutorial-complete.webm` | VP9 + Opus copy of the same cut |',
    '| `parent-tutorial-complete.srt` | narration subtitles, one cue per sentence |',
    '| `voice/P-XX.mp3` / `.wav` | the Kokoro take and its cleaned version |',
    '',
    '**Voice:** local `kokoro-tts` service (Kokoro-FastAPI on 127.0.0.1:8880),',
    `voice \`${kokoro.DEFAULT_VOICE}\`, speed ${kokoro.DEFAULT_SPEED}, read from`,
    '`docs/tutorials/parent/NARRATION.md` through the pronunciation pass in',
    '`tools/tts/kokoro-tts.js`. The container is started for the batch and stopped',
    'straight after (`docker compose stop kokoro-tts`) — it holds no RAM when idle.',
    '',
    '## Scenes',
    '',
    '| Scene | Clip | Voice | Scene length |',
    '|---|---|---|---|',
    ...rows.map((r) => `| ${r.id} | ${r.clip.toFixed(2)} s | ${r.voice.toFixed(2)} s | ${r.scene.toFixed(2)} s |`),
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
      path.join(OUT_DIR, 'parent-tutorial-complete.webm'),
    ], 'webm');
  }

  console.log(`\nDONE: ${mp4} — ${duration(mp4).toFixed(2)} s`);
}

main().catch((error) => {
  console.error('FAILED:', error.message);
  process.exit(1);
});
