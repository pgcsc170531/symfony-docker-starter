#!/usr/bin/env node
'use strict';

/**
 * One place that knows which ffmpeg to use, and how to run it.
 *
 * The Playwright-shipped ffmpeg has no concat demuxer, and this machine has no
 * system ffmpeg, so the static build is the one that works. `FFMPEG_BIN`
 * overrides everything.
 */

const fs = require('fs');
const path = require('path');
const { spawnSync } = require('child_process');

const REPO_ROOT = path.resolve(__dirname, '..', '..');

function resolveFfmpeg() {
  if (process.env.FFMPEG_BIN) return process.env.FFMPEG_BIN;

  for (const candidate of [
    path.join(REPO_ROOT, 'node_modules/ffmpeg-static/ffmpeg'),
    '/tmp/edus-pw/node_modules/ffmpeg-static/ffmpeg',
  ]) {
    if (fs.existsSync(candidate)) return candidate;
  }

  return 'ffmpeg';
}

const FFMPEG = resolveFfmpeg();

/** Run ffmpeg and return `{ status, stdout, stderr }` without throwing. */
function exec(args) {
  return spawnSync(FFMPEG, args, { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
}

/** Run ffmpeg and throw with its stderr when it fails. */
function run(args, what) {
  const result = exec(args);
  if (result.error) throw new Error(`could not run ffmpeg (${what}): ${result.error.message}`);
  if (result.status !== 0) {
    throw new Error(`ffmpeg failed (${what}):\n${(result.stderr || '').trim()}`);
  }
  return result;
}

/** Length of a media file in seconds. */
function duration(file) {
  const result = exec(['-hide_banner', '-i', file]);
  const match = (result.stderr || '').match(/Duration: (\d+):(\d+):(\d+\.\d+)/);
  if (!match) throw new Error(`could not read the duration of ${file}`);

  return Number(match[1]) * 3600 + Number(match[2]) * 60 + Number(match[3]);
}

module.exports = { FFMPEG, REPO_ROOT, duration, exec, run };
