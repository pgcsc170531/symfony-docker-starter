#!/usr/bin/env node
'use strict';

/**
 * What actually happens inside a recorded scene?
 *
 * A screen recording is mostly one still picture: the page is already there,
 * the cursor travels, the tap happens, then it is still again. Narration that
 * starts at a fixed offset from the top of the file therefore talks about the
 * tap seconds before the viewer sees it — and, on a scene that begins with a
 * white loading screen, talks over the blank.
 *
 * This probe measures the two moments that matter, per clip:
 *
 *   blankLeadEnd  the loading screen is gone and the page is on screen
 *   motionStart   the first visible change (the cursor starts moving / the tap)
 *   motionEnd     the last visible change (the result is on screen)
 *
 * `build-voiceover.js` uses them to trim the dead lead and to place the
 * narration, and `check-sync.js` re-measures them to prove the placement held.
 */

const path = require('path');
const { duration, exec } = require('./ffmpeg');

/**
 * A page that is still loading is a flat near-white field (YAVG ≈ 235).
 * The threshold sits well below white on purpose: a page that has only just
 * started to paint measures ~231, which is still a blank screen to the viewer.
 */
const BLANK_LUMA = 228;
const LUMA_FPS = 5;
const LUMA_WINDOW_SECONDS = 8;
const FREEZE_NOISE = '-55dB';
const FREEZE_MIN = 0.4;          // s of stillness that counts as "stopped moving"

/** Times (seconds) when the picture is pure white from the very first frame. */
function blankLeadEnd(file) {
  const result = exec(['-hide_banner', '-i', file,
    '-t', String(LUMA_WINDOW_SECONDS),
    '-vf', `fps=${LUMA_FPS},signalstats,metadata=print:key=lavfi.signalstats.YAVG`,
    '-f', 'null', '-']);

  const samples = [];
  let time = null;
  for (const line of (result.stderr || '').split('\n')) {
    const t = line.match(/pts_time:([\d.]+)/);
    if (t) { time = Number(t[1]); continue; }
    const v = line.match(/YAVG=([\d.]+)/);
    if (v && time !== null) samples.push([time, Number(v[1])]);
  }

  if (samples.length === 0 || samples[0][1] < BLANK_LUMA) return 0;

  const firstContent = samples.find(([, luma]) => luma < BLANK_LUMA);
  return firstContent ? firstContent[0] : 0;
}

/** The stretch of the clip where the picture is actually changing. */
function motionWindow(file, clipDuration) {
  const result = exec(['-hide_banner', '-i', file,
    '-vf', `freezedetect=n=${FREEZE_NOISE}:d=${FREEZE_MIN}`, '-f', 'null', '-']);

  const text = result.stderr || '';
  const starts = [...text.matchAll(/freeze_start: ([\d.]+)/g)].map((m) => Number(m[1]));
  const ends = [...text.matchAll(/freeze_end: ([\d.]+)/g)].map((m) => Number(m[1]));

  const frozen = starts.map((start, index) => ({
    start,
    end: index < ends.length ? ends[index] : clipDuration,
  }));

  // Everything that is not frozen is motion.
  const moving = [];
  let cursor = 0;
  for (const gap of frozen) {
    if (gap.start > cursor + 0.05) moving.push([cursor, gap.start]);
    cursor = Math.max(cursor, gap.end);
  }
  if (cursor < clipDuration - 0.05) moving.push([cursor, clipDuration]);

  if (moving.length === 0) {
    return { motionStart: 0, motionEnd: clipDuration, movedSeconds: 0, moved: false };
  }

  const movedSeconds = moving.reduce((total, [from, to]) => total + (to - from), 0);

  return {
    motionStart: moving[0][0],
    motionEnd: moving[moving.length - 1][1],
    movedSeconds,
    moved: true,
  };
}

/**
 * @returns {{duration:number, blankLeadEnd:number, motionStart:number, motionEnd:number, movedSeconds:number, moved:boolean}}
 */
function probeClip(file) {
  const clipDuration = duration(file);
  const { motionStart, motionEnd, movedSeconds, moved } = motionWindow(file, clipDuration);

  return {
    duration: clipDuration,
    blankLeadEnd: blankLeadEnd(file),
    motionStart,
    motionEnd,
    movedSeconds,
    moved,
  };
}

module.exports = { BLANK_LUMA, FREEZE_MIN, probeClip };

// CLI: node tools/tts/clip-probe.js var/parent-video/*.webm
if (require.main === module) {
  const files = process.argv.slice(2);
  if (files.length === 0) {
    console.error('usage: clip-probe.js <clip.webm> [more clips…]');
    process.exit(1);
  }

  console.log('scene   dur   blankEnd  motionStart  motionEnd');
  for (const file of files) {
    const p = probeClip(file);
    console.log(
      path.basename(file).split('-').slice(0, 2).join('-').padEnd(7),
      p.duration.toFixed(2).padStart(5),
      p.blankLeadEnd.toFixed(2).padStart(9),
      p.motionStart.toFixed(2).padStart(12),
      p.motionEnd.toFixed(2).padStart(10)
    );
  }
}
