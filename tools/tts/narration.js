#!/usr/bin/env node
'use strict';

/**
 * The narration script, read straight from `docs/tutorials/parent/NARRATION.md`.
 *
 * One block per scene id (`## P-01 — Title card`), the paragraph under it is
 * what the voice says. Subtitles are cut from the same text — the on-screen
 * words never change, only the voice's pronunciation pass (see
 * `kokoro-tts.js → normalize()`).
 */

const fs = require('fs');

/** @returns {Record<string, string>} scene id → narration text */
function parseNarration(markdownFile) {
  const lines = fs.readFileSync(markdownFile, 'utf8').split('\n');
  const blocks = {};
  let current = null;
  let buffer = [];

  const flush = () => {
    if (current && buffer.length) {
      blocks[current] = buffer.join(' ').replace(/\s+/g, ' ').trim();
    }
  };

  for (const line of lines) {
    const heading = line.match(/^##\s+([A-Z]{1,2}-\d+)\s/);
    if (heading) {
      flush();
      current = heading[1];
      buffer = [];
      continue;
    }
    if (!current) continue;                  // the file header, before P-01
    if (/^---/.test(line)) continue;
    if (line.trim()) buffer.push(line.trim());
  }
  flush();

  return blocks;
}

/** `3725.5` → `01:02:05,500` */
function srtTime(seconds) {
  const ms = Math.round(seconds * 1000);
  const pad = (value, width) => String(value).padStart(width, '0');
  const h = Math.floor(ms / 3600000);
  const m = Math.floor((ms % 3600000) / 60000);
  const s = Math.floor((ms % 60000) / 1000);
  const r = ms % 1000;

  return `${pad(h, 2)}:${pad(m, 2)}:${pad(s, 2)},${pad(r, 3)}`;
}

/**
 * Sentence-boundary cues. A sentence longer than `maxChars` is cut at the clause
 * break nearest its middle, punctuation kept, so a cue still reads as a phrase.
 */
function splitLong(sentence, maxChars) {
  if (sentence.length <= maxChars) return [sentence];

  const cuts = [];
  const pattern = /[,;:]\s|\s—\s/g;
  let match;
  while ((match = pattern.exec(sentence))) cuts.push(match.index + match[0].length);
  if (cuts.length === 0) return [sentence];

  const middle = sentence.length / 2;
  const at = cuts.reduce((a, b) => (Math.abs(b - middle) < Math.abs(a - middle) ? b : a));

  return [
    ...splitLong(sentence.slice(0, at).trim(), maxChars),
    ...splitLong(sentence.slice(at).trim(), maxChars),
  ];
}

/**
 * Subtitle cues for one scene, timed in proportion to their length inside the
 * scene's spoken span.
 *
 * @returns {Array<{start: number, end: number, text: string}>} seconds
 */
function cues(text, start, span, { maxChars = 100 } = {}) {
  const groups = [];
  for (const sentence of text.split(/(?<=[.!?])\s+/)) {
    groups.push(...splitLong(sentence.trim(), maxChars));
  }
  const total = groups.reduce((n, group) => n + group.length, 0) || 1;

  let at = start;
  return groups.filter(Boolean).map((group) => {
    const duration = span * (group.length / total);
    const cue = { start: at, end: at + duration, text: group };
    at += duration;
    return cue;
  });
}

/** Format cues as an `.srt` file body. */
function toSrt(cuesList) {
  return cuesList
    .map((cue, index) => `${index + 1}\n${srtTime(cue.start)} --> ${srtTime(cue.end)}\n${cue.text}\n`)
    .join('\n');
}

module.exports = { cues, parseNarration, srtTime, toSrt };
