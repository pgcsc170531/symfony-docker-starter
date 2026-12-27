#!/usr/bin/env node
'use strict';

/**
 * Kokoro TTS — the local, on-demand narrator for tutorial videos.
 *
 * One rule shapes this whole module: the model must never sit in RAM when
 * nobody is narrating. So the lifecycle is always
 *
 *     start  →  wait for /health  →  generate the batch  →  stop  (in `finally`)
 *
 * `stop` — never `down` — parks the container: the process exits and the RAM
 * comes back, but the container and its baked-in model stay, so the next build
 * is a warm start of a few seconds instead of a cold model load.
 *
 * ⚠️ Microsoft Reader / Windows SAPI / edge-tts are NOT used anywhere in this
 * project for video narration. See `.github/copilot-instructions.md`.
 *
 * Usage as a module
 * -----------------
 *   const tts = require('./tools/tts/kokoro-tts');
 *   await tts.generateBatch([
 *     { id: 'P-01', text: 'Hello, and welcome…', file: '/path/P-01.mp3' },
 *   ]);
 *
 * Usage as a CLI
 * --------------
 *   node tools/tts/kokoro-tts.js normalize "It costs ₦35,204,237 — see the PDF."
 *   node tools/tts/kokoro-tts.js say "Hello and welcome." /tmp/test.mp3
 *   node tools/tts/kokoro-tts.js status
 */

const fs = require('fs');
const path = require('path');
const { spawnSync } = require('child_process');

const REPO_ROOT = path.resolve(__dirname, '..', '..');
const SERVICE = 'kokoro-tts';
const CONTAINER = 'kokoro-tts';

/**
 * The compose file that declares the service.
 *
 * `compose.tts.yaml` is tracked and carries no secrets, so a fresh clone can
 * narrate; `compose.yaml` is gitignored (database credentials) but also
 * declares the same service for local convenience. Prefer the tracked one.
 */
const COMPOSE_FILE = [path.join(REPO_ROOT, 'compose.tts.yaml'), path.join(REPO_ROOT, 'compose.yaml')]
  .find((candidate) => fs.existsSync(candidate));

const HOST = process.env.KOKORO_HOST || '127.0.0.1';
const PORT = Number(process.env.KOKORO_PORT || 8880);
const BASE_URL = process.env.KOKORO_URL || `http://${HOST}:${PORT}`;

/** Docker CLI to drive compose with (auto-detected; override with DOCKER_BIN). */
const DOCKER_BIN = process.env.DOCKER_BIN || '';

const MODEL = 'kokoro';
const DEFAULT_VOICE = process.env.KOKORO_VOICE || 'af_heart';
const DEFAULT_SPEED = Number(process.env.KOKORO_SPEED || 1.0);
const RESPONSE_FORMAT = 'mp3';

const HEALTH_TIMEOUT_MS = Number(process.env.KOKORO_HEALTH_TIMEOUT_MS || 240000);
const HEALTH_INTERVAL_MS = 500;
const SYNTH_TIMEOUT_MS = Number(process.env.KOKORO_SYNTH_TIMEOUT_MS || 180000);

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

// ───────────────────────────────────────────────────────────────────────────
//  Docker Compose lifecycle
// ───────────────────────────────────────────────────────────────────────────

/**
 * Docker CLI that can actually reach a daemon.
 *
 * On WSL there is often a `docker` shim with no socket and a Windows docker.exe
 * that works — this picks the one that answers and remembers it.
 */
let resolvedDocker = null;
function dockerCli() {
  if (resolvedDocker) return resolvedDocker;
  if (process.env.DOCKER_BIN) {
    resolvedDocker = process.env.DOCKER_BIN;
    return resolvedDocker;
  }

  const candidates = [
    'docker',
    '/mnt/c/Program Files/Docker/Docker/resources/bin/docker.exe',
  ];
  for (const candidate of candidates) {
    const probe = spawnSync(candidate, ['info', '--format', '{{.ServerVersion}}'], {
      encoding: 'utf8',
      timeout: 30000,
    });
    if (!probe.error && probe.status === 0) {
      resolvedDocker = candidate;
      return resolvedDocker;
    }
  }

  resolvedDocker = 'docker';
  return resolvedDocker;
}

function compose(args, { quiet = false } = {}) {
  const cli = dockerCli();
  const fileArgs = COMPOSE_FILE ? ['-f', COMPOSE_FILE] : [];
  const result = spawnSync(cli, ['compose', ...fileArgs, ...args], {
    cwd: REPO_ROOT,
    encoding: 'utf8',
  });

  if (result.error) {
    throw new Error(
      `could not run "${cli} compose ${args.join(' ')}": ${result.error.message}. ` +
        `Set DOCKER_BIN to your docker CLI if it is not on PATH.`
    );
  }
  if (result.status !== 0) {
    throw new Error(
      `${cli} compose ${args.join(' ')} failed (exit ${result.status}):\n` +
        `${(result.stderr || result.stdout || '').trim()}`
    );
  }

  if (!quiet && (result.stdout || '').trim()) {
    console.log(result.stdout.trim());
  }

  return (result.stdout || '').trim();
}

/** Start the TTS container (no-op if it is already up). */
function start() {
  compose(['up', '-d', SERVICE]);
}

/**
 * Stop the container and give the RAM back.
 *
 * Deliberately `stop`, not `down`: the container and the model baked into the
 * image survive, so the next build is warm.
 */
function stop() {
  compose(['stop', SERVICE]);
}

/** Is the container actually running right now? (Verification, not lifecycle.) */
function isRunning() {
  const result = spawnSync(
    dockerCli(),
    ['ps', '--filter', `name=^/${CONTAINER}$`, '--format', '{{.Names}}'],
    { encoding: 'utf8' }
  );
  if (result.error || result.status !== 0) {
    return false;
  }

  return (result.stdout || '').trim().split('\n').includes(CONTAINER);
}

/** Poll `/health` until the server answers 200, or fail with what we last saw. */
async function waitForHealth(timeoutMs = HEALTH_TIMEOUT_MS) {
  const started = Date.now();
  let last = 'no response yet';

  while (Date.now() - started < timeoutMs) {
    try {
      const response = await fetch(`${BASE_URL}/health`, {
        signal: AbortSignal.timeout(3000),
      });
      if (response.ok) {
        return { waitedMs: Date.now() - started };
      }
      last = `HTTP ${response.status}`;
    } catch (error) {
      last = error.message;
    }
    await sleep(HEALTH_INTERVAL_MS);
  }

  throw new Error(
    `kokoro-tts was not healthy at ${BASE_URL}/health within ${timeoutMs} ms (last: ${last})`
  );
}

// ───────────────────────────────────────────────────────────────────────────
//  Text → speech: the pronunciation pass
// ───────────────────────────────────────────────────────────────────────────
//
// The subtitles keep the text exactly as written in NARRATION.md; only the text
// handed to the voice is rewritten here. Add a pair to PRONUNCIATIONS whenever
// a name, a place or a brand comes out wrong.

/** Domain labels and product words the model would otherwise swallow whole. */
const LABEL_WORDS = {
  gak: 'gak',
  gaknursery: 'gak nursery',
  gakprimary: 'gak primary',
  gakjss: 'gak j s s',
  gaksss: 'gak s s s',
  edus: 'edus',
};

/** Plain find-and-replace, applied in order before any pattern rule. */
const PRONUNCIATIONS = [
  [/\bEdus\b/g, 'Edus'],
  [/\bMu'ammil\b/g, "Moo ammil"],
  [/\bGobarau\b/g, 'Gobarau'],
];

/** Upper-case runs that are ordinary words, not acronyms. */
const NOT_ACRONYMS = new Set([
  'A', 'I', 'AM', 'AN', 'AS', 'AT', 'BE', 'BY', 'DO', 'GO', 'HE', 'IF', 'IN',
  'IS', 'IT', 'ME', 'MY', 'NO', 'OF', 'OK', 'ON', 'OR', 'SO', 'TO', 'TV', 'UP',
  'US', 'WE',
]);

const MONTHS = {
  jan: 'January', feb: 'February', mar: 'March', apr: 'April', may: 'May',
  jun: 'June', jul: 'July', aug: 'August', sep: 'September', sept: 'September',
  oct: 'October', nov: 'November', dec: 'December',
};

const ONES = [
  'zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight',
  'nine', 'ten', 'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen',
  'sixteen', 'seventeen', 'eighteen', 'nineteen',
];
const TENS = ['', '', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];
const ORDINALS = {
  1: 'first', 2: 'second', 3: 'third', 4: 'fourth', 5: 'fifth', 6: 'sixth',
  7: 'seventh', 8: 'eighth', 9: 'ninth', 10: 'tenth', 11: 'eleventh',
  12: 'twelfth', 20: 'twentieth', 30: 'thirtieth',
};

function below100(n) {
  if (n < 20) return ONES[n];
  const tens = Math.floor(n / 10);
  const ones = n % 10;

  return TENS[tens] + (ones ? '-' + ONES[ones] : '');
}

function below1000(n) {
  const hundreds = Math.floor(n / 100);
  const rest = n % 100;
  let out = '';
  if (hundreds) out += ONES[hundreds] + ' hundred';
  if (rest) out += (out ? ' and ' : '') + below100(rest);

  return out;
}

/** 35204237 → "thirty-five million two hundred and four thousand two hundred and thirty-seven" */
function numberToWords(value) {
  let n = Math.trunc(Number(value));
  if (!Number.isFinite(n) || n < 0) return String(value);
  if (n === 0) return 'zero';

  const parts = [];
  for (const [size, name] of [[1e9, 'billion'], [1e6, 'million'], [1e3, 'thousand']]) {
    if (n >= size) {
      parts.push(`${below1000(Math.floor(n / size))} ${name}`);
      n %= size;
    }
  }
  if (n) parts.push(below1000(n));

  return parts.join(' ');
}

/** "007" → "zero zero seven" (leading zeros are read digit by digit). */
function digitsToWords(digits) {
  return String(digits)
    .split('')
    .map((d) => ONES[Number(d)])
    .join(' ');
}

function speakHost(host) {
  return host
    .split('.')
    .map((label) => LABEL_WORDS[label.toLowerCase()] || label)
    .join(' dot ');
}

/**
 * Rewrite a line of narration into what the voice should actually say.
 * Pure function: same input, same output, no network, no Docker.
 */
function normalize(input) {
  if (input === null || input === undefined) return '';
  let text = String(input);

  // 1. Explicit pronunciations first, so later rules see the spoken words.
  for (const [pattern, replacement] of PRONUNCIATIONS) {
    text = text.replace(pattern, replacement);
  }

  // 2. URLs and hostnames: "https://gakprimary.edus.ng/login" → "gak primary dot edus dot ng dot slash login"
  text = text.replace(/\bhttps?:\/\//gi, '');
  text = text.replace(
    /\b((?:[a-z0-9-]+\.)+(?:ng|com|org|net|edu|io|app))((?:\/[^\s),.;:]*)*)/gi,
    (_match, host, rest) => {
      let spoken = speakHost(host);
      if (rest) {
        const tail = rest.replace(/^\//, '').replace(/\//g, ' slash ').replace(/\s+/g, ' ').trim();
        if (tail) spoken += ` dot slash ${tail}`;
      }

      return spoken;
    }
  );

  // 3. Money: "₦35,204,237" → "thirty-five million … naira"
  text = text.replace(/₦\s*([\d,]+)(?:\.(\d+))?/g, (_match, whole, fraction) => {
    const naira = numberToWords(Number(String(whole).replace(/,/g, '')));
    const kobo = fraction ? ` and ${numberToWords(Number(fraction))} kobo` : '';

    return `${naira} naira${kobo}`;
  });
  text = text.replace(/₦/g, 'naira');

  // 4. Dates: "22 Dec 2026" → "22 December 2026"
  text = text.replace(
    /\b(\d{1,2})\s+(jan|feb|mar|apr|may|jun|jul|aug|sept?|oct|nov|dec)\b\.?\s*(\d{4})?/gi,
    (_match, day, month, year) => `${day} ${MONTHS[month.toLowerCase()]}${year ? ' ' + year : ''}`
  );

  // 5. Ordinance / admission numbers: "P25/007" → "P twenty-five slash zero zero seven"
  text = text.replace(/\b([A-Z])(\d{1,4})\/(\d+)\b/g, (_match, letter, first, second) => {
    return `${letter} ${numberToWords(Number(first))} slash ${digitsToWords(second)}`;
  });

  // 6. Ordinals: "1st" → "first"
  text = text.replace(/\b(\d+)(st|nd|rd|th)\b/gi, (match, digits) => ORDINALS[Number(digits)] || match);

  // 7. Acronyms: "HOD" → "H O D", "PDF" → "P D F"
  text = text.replace(/\b([A-Z]{2,4})\b/g, (match) =>
    NOT_ACRONYMS.has(match) ? match : match.split('').join(' ')
  );

  // 8. Symbols the voice should not read as punctuation.
  text = text.replace(/&/g, ' and ');
  text = text.replace(/\+/g, ' plus ');
  text = text.replace(/%/g, ' percent');
  text = text.replace(/\s+[—–]\s+/g, ', ');
  text = text.replace(/[—–]/g, ', ');

  return text.replace(/\s+/g, ' ').replace(/\s+([,.;:!?])/g, '$1').trim();
}

// ───────────────────────────────────────────────────────────────────────────
//  Speech
// ───────────────────────────────────────────────────────────────────────────

/**
 * Generate one MP3. The server must already be healthy — `generateBatch()` is
 * the entry point that owns start/stop, so call that unless you know what you
 * are doing.
 *
 * @param {string} text       narration, as written in NARRATION.md
 * @param {string} outFile    where to write the mp3
 * @param {{voice?: string, speed?: number, padBefore?: number}} [options]
 */
async function speak(text, outFile, options = {}) {
  const voice = options.voice || DEFAULT_VOICE;
  const speed = options.speed || DEFAULT_SPEED;
  const spoken = normalize(text);

  const response = await fetch(`${BASE_URL}/v1/audio/speech`, {
    method: 'POST',
    headers: { 'content-type': 'application/json' },
    signal: AbortSignal.timeout(SYNTH_TIMEOUT_MS),
    body: JSON.stringify({
      model: MODEL,
      input: spoken,
      voice,
      response_format: RESPONSE_FORMAT,
      speed,
    }),
  });

  if (!response.ok) {
    throw new Error(`kokoro TTS ${response.status} for ${path.basename(outFile)}: ${await response.text()}`);
  }

  const audio = Buffer.from(await response.arrayBuffer());
  if (!audio.length) {
    throw new Error(`kokoro TTS returned no audio for ${path.basename(outFile)}`);
  }

  fs.mkdirSync(path.dirname(outFile), { recursive: true });
  fs.writeFileSync(outFile, audio);

  return { file: outFile, bytes: audio.length, spoken };
}

/**
 * Start the container, wait for it, generate every job, then ALWAYS stop it.
 *
 * The `try / finally` is the whole point of this function: if one scene throws,
 * the container is still stopped before the error reaches the caller — no build
 * may leave the model sitting in RAM.
 *
 * @param {Array<{id: string, text: string, file: string}>} jobs
 * @param {{voice?: string, speed?: number, timeoutMs?: number}} [options]
 */
async function generateBatch(jobs, options = {}) {
  const results = [];
  let health;

  start();
  try {
    health = await waitForHealth(options.timeoutMs);
    for (const job of jobs) {
      const result = await speak(job.text, job.file, options);
      results.push({ id: job.id, ...result });
      console.log(`  ${job.id}: ${(result.bytes / 1024).toFixed(0)} KB → ${job.file}`);
    }
  } finally {
    stop();
  }

  return { results, waitedMs: health ? health.waitedMs : 0 };
}

module.exports = {
  BASE_URL,
  CONTAINER,
  DEFAULT_SPEED,
  DEFAULT_VOICE,
  SERVICE,
  generateBatch,
  isRunning,
  normalize,
  speak,
  start,
  stop,
  waitForHealth,
};

// ───────────────────────────────────────────────────────────────────────────
//  CLI
// ───────────────────────────────────────────────────────────────────────────

if (require.main === module) {
  const [command, ...rest] = process.argv.slice(2);

  (async () => {
    switch (command) {
      case 'normalize': {
        console.log(normalize(rest.join(' ')));
        break;
      }
      case 'say': {
        const [text, outFile] = rest;
        if (!text || !outFile) {
          throw new Error('usage: kokoro-tts.js say "<text>" <out.mp3> [voice]');
        }
        const { results, waitedMs } = await generateBatch(
          [{ id: path.basename(outFile), text, file: path.resolve(outFile) }],
          { voice: rest[2] || DEFAULT_VOICE }
        );
        console.log(`ready after ${(waitedMs / 1000).toFixed(1)} s; wrote ${results[0].file}`);
        break;
      }
      case 'status': {
        console.log(
          `${CONTAINER}: ${isRunning() ? 'running' : 'stopped'} · ${BASE_URL} · ` +
            `voice ${DEFAULT_VOICE}`
        );
        break;
      }
      default: {
        console.log(
          'usage:\n' +
            '  kokoro-tts.js normalize "<text>"\n' +
            '  kokoro-tts.js say "<text>" <out.mp3> [voice]\n' +
            '  kokoro-tts.js status'
        );
        process.exitCode = command ? 1 : 0;
      }
    }
  })().catch((error) => {
    console.error(error.message);
    process.exitCode = 1;
  });
}
