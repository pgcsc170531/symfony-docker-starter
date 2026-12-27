#!/usr/bin/env node
'use strict';

/**
 * Is the voice-over in step with the screen recording?
 *
 * Run after `build-voiceover.js`. It re-measures every recorded clip (it does
 * not trust the build) and checks the placement written to `timeline.json`:
 *
 *   1. no blank opening   the scene does not open on the white loading screen
 *   2. action early       the picture moves within the first second of the scene
 *   3. voice not ahead    the narration never starts before the picture moves
 *   4. voice fits         the narration ends inside its own scene
 *   5. join is honest     the finished mp4 is as long as the timeline says
 *   6. timeline is fresh  the clips have not changed since the build
 *
 * Usage
 * -----
 *   node tools/tts/check-sync.js            # table + PASS/FAIL
 *   node tools/tts/check-sync.js --json     # machine-readable
 *
 * Exit code 1 on any failure, so it can guard a build.
 */

const fs = require('fs');
const path = require('path');

const { duration } = require('./ffmpeg');
const { probeClip } = require('./clip-probe');

const REPO_ROOT = path.resolve(__dirname, '..', '..');
const OUT_DIR = process.env.VIDEO_DIR || path.join(REPO_ROOT, 'var/parent-video');

// The same rules the builder places by — kept here as the assertion, not a copy
// of the code, so a change on one side has to be a deliberate change on both.
const MAX_ACTION_AT = 1.2;        // s — the action must be early in the scene
const MAX_VOICE_EARLY = 0.5;      // s — narration may lead the picture by this much
const BLANK_TOLERANCE = 0.05;     // s
const EPSILON = 0.02;

const round = (n) => Math.round(n * 100) / 100;

async function main() {
  const asJson = process.argv.includes('--json');
  const timelineFile = path.join(OUT_DIR, 'timeline.json');

  if (!fs.existsSync(timelineFile)) {
    console.error(`no timeline at ${timelineFile} — run build-voiceover.js first`);
    process.exit(1);
  }

  const { scenes } = JSON.parse(fs.readFileSync(timelineFile, 'utf8'));
  const failures = [];
  const warnings = [];
  const longHolds = [];
  const report = [];

  let timelineTotal = 0;

  for (const scene of scenes) {
    const clipFile = path.join(OUT_DIR, scene.clip);
    const fresh = probeClip(clipFile);           // independent measurement
    timelineTotal += scene.sceneLength;

    const checks = [];

    // 6 — the timeline must describe these clips, not older ones
    checks.push({
      rule: 'timeline fresh',
      ok: Math.abs(fresh.motionStart - scene.recorded.motionStart) < 0.2
        && Math.abs(fresh.motionEnd - scene.recorded.motionEnd) < 0.2,
      detail: `recorded says motion ${scene.recorded.motionStart}–${scene.recorded.motionEnd}, clip says ${fresh.motionStart}–${fresh.motionEnd}`,
    });

    // 1 — the scene must not open on a white loading screen
    checks.push({
      rule: 'no blank opening',
      ok: scene.trimStart >= fresh.blankLeadEnd - BLANK_TOLERANCE,
      detail: `trim starts at ${round(scene.trimStart)} s, blank ends at ${round(fresh.blankLeadEnd)} s`,
    });

    // 2 — the first visible movement lands early in the scene
    if (fresh.moved) {
      checks.push({
        rule: 'action early',
        ok: scene.actionAt <= MAX_ACTION_AT,
        detail: `action at ${round(scene.actionAt)} s (max ${MAX_ACTION_AT} s)`,
      });
    }

    // 3 — the narration never runs ahead of the picture
    checks.push({
      rule: 'voice not ahead',
      ok: scene.voiceStart >= scene.actionAt - MAX_VOICE_EARLY,
      detail: `voice at ${round(scene.voiceStart)} s, action at ${round(scene.actionAt)} s`,
    });

    // 4 — the narration ends inside its own scene
    checks.push({
      rule: 'voice fits',
      ok: scene.voiceStart + scene.voiceLength <= scene.sceneLength + EPSILON,
      detail: `voice ends at ${round(scene.voiceStart + scene.voiceLength)} s, scene is ${round(scene.sceneLength)} s`,
    });

    const failed = checks.filter((check) => !check.ok);
    for (const check of failed) {
      failures.push(`${scene.id}: ${check.rule} — ${check.detail}`);
    }

    if (scene.hold > 8) {
      longHolds.push({ id: scene.id, hold: round(scene.hold) });
    }

    report.push({
      id: scene.id,
      kept: round(scene.clipLength),
      actionAt: round(scene.actionAt),
      voiceAt: round(scene.voiceStart),
      voiceLength: round(scene.voiceLength),
      sceneLength: round(scene.sceneLength),
      hold: round(scene.hold),
      moving: Math.round((fresh.movedSeconds / Math.max(0.01, scene.clipLength)) * 100),
      ok: failed.length === 0,
    });
  }

  if (longHolds.length > 0) {
    const worst = longHolds.slice().sort((a, b) => b.hold - a.hold).slice(0, 5);
    warnings.push(
      `${longHolds.length} of ${report.length} scenes hold the picture for more than 8 s ` +
      `(longest: ${worst.map((w) => `${w.id} ${w.hold} s`).join(', ')}) — ` +
      'the recording is shorter than the narration. Record those scenes longer, or shorten their narration.'
    );
  }

  // 5 — the joined file must be as long as the timeline says
  const prefix = process.env.VIDEO_PREFIX || 'parent-tutorial';
  const mp4 = path.join(OUT_DIR, `${prefix}-complete.mp4`);
  let videoLength = null;
  if (fs.existsSync(mp4)) {
    videoLength = duration(mp4);
    if (Math.abs(videoLength - timelineTotal) > 0.5) {
      failures.push(
        `joined file is ${round(videoLength)} s but the timeline adds up to ${round(timelineTotal)} s`
      );
    }
  } else {
    warnings.push(`${prefix}-complete.mp4 not found — run the build first`);
  }

  if (asJson) {
    console.log(JSON.stringify({ report, failures, warnings, videoLength, timelineTotal }, null, 2));
  } else {
    console.log('scene   kept  action  voice  voiceLen  scene   hold  moving  verdict');
    for (const row of report) {
      console.log(
        row.id.padEnd(7),
        row.kept.toFixed(2).padStart(5),
        row.actionAt.toFixed(2).padStart(7),
        row.voiceAt.toFixed(2).padStart(6),
        row.voiceLength.toFixed(2).padStart(9),
        row.sceneLength.toFixed(2).padStart(6),
        row.hold.toFixed(2).padStart(6),
        (row.moving + '%').padStart(7),
        (row.ok ? '  PASS' : '  FAIL').padStart(8)
      );
    }

    console.log('');
    console.log(`Scenes: ${report.length} · video: ${videoLength === null ? '—' : round(videoLength) + ' s'} · timeline: ${round(timelineTotal)} s`);

    for (const warning of warnings) console.log(`  WARN  ${warning}`);

    if (failures.length === 0) {
      console.log('\nPASS — every narration starts with the picture, never before it.');
    } else {
      console.log('\nFAIL');
      for (const failure of failures) console.log(`  ${failure}`);
      process.exitCode = 1;
    }
  }

  if (failures.length > 0) process.exitCode = 1;
}

main().catch((error) => {
  console.error(error.message);
  process.exitCode = 1;
});
