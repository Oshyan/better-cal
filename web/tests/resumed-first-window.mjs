// A start that comes back where you were (a reload, the phone ending the
// app in the background) asks for its first events window as soon as /me
// has answered, as a start on today does: for the day it comes back to, not
// after the app has drawn. A start coming back to a page with no calendar
// (Settings) asks for none; an old snapshot is no coming back, and the
// start opens on today. main.js's boot with its requests stubbed and
// recorded, and the real resume.js reading a snapshot in storage. Invented
// days only. Run: node web/tests/resumed-first-window.mjs (smoke.mjs
// imports it).

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import { fakeDom } from './fakedom.mjs';

let checks = 0;
const eq = (a, b, msg) => { assert.deepEqual(a, b, msg); checks++; };

const dom = fakeDom();
dom.install();
const savedSession = globalThis.sessionStorage;
const stored = new Map();
globalThis.sessionStorage = { getItem: (k) => (stored.has(k) ? stored.get(k) : null), setItem: (k, v) => stored.set(k, String(v)), removeItem: (k) => stored.delete(k) };

try {
  const resume = await import('../src/app/resume.js');
  const { RESUME_KEY } = await import('../src/app/resume-storage.js');

  // boot() and every helper main.js declares before it, whatever they are
  // called: what decides whether and where the first window goes is theirs.
  const main = readFileSync(new URL('../src/app/main.js', import.meta.url), 'utf8');
  const from = main.indexOf('\nfunction ');
  const bootAt = main.indexOf('async function boot(');
  assert.ok(from >= 0 && bootAt > from, 'main.js declares its helpers, then boot');
  const source = main.slice(from, main.indexOf('\n}\n', bootAt) + 2) + '\nboot';

  const boot = async () => {
    const log = [];
    await runInNewContext(source, {
      URLSearchParams, location: { search: '' },
      takeHandoff: async () => null,
      set: () => {},
      sessionStorage: globalThis.sessionStorage,
      QA_WINDOW_KEY: 'qa',
      fetchMe: async () => { log.push('me'); },
      // The real readers of the snapshot, whichever the code calls.
      hasFreshResume: resume.hasFreshResume,
      resumeStart: resume.resumeStart,
      state: { anchor: '2041-05-14' }, // today
      loadFirstWindow: (day) => log.push('first window ' + day),
      loadSession: async () => { log.push('session'); },
      recordStart: () => {}, restoreResume: () => {}, history: { state: null, replaceState: () => {} },
      handleEventLink: async () => {}, startSession: () => {}, reportStalledStart: () => {},
    })();
    return log;
  };
  const snapshot = (fields) => stored.set(RESUME_KEY, JSON.stringify({ at: Date.now(), view: 'week', ...fields }));

  stored.clear();
  eq(await boot(), ['me', 'first window 2041-05-14', 'session'], 'a fresh open: the window around today, before the rest of the session');

  snapshot({ day: '2041-09-03', route: 'calendar' });
  eq(await boot(), ['me', 'first window 2041-09-03', 'session'], 'back where you were: the window around the day it comes back to, as early');

  snapshot({ day: '2041-09-03' });
  eq(await boot(), ['me', 'first window 2041-09-03', 'session'], 'a snapshot with no page named comes back to the calendar too');

  snapshot({ day: '2041-09-03', route: 'settings', settingsTab: 'system' });
  eq(await boot(), ['me', 'session'], 'back to Settings: no calendar on screen, so no window asked for');

  stored.set(RESUME_KEY, JSON.stringify({ at: Date.now() - 31 * 60000, view: 'week', day: '2041-09-03', route: 'calendar' }));
  eq(await boot(), ['me', 'first window 2041-05-14', 'session'], 'a snapshot older than half an hour is no coming back: today');
} finally {
  if (savedSession === undefined) delete globalThis.sessionStorage; else globalThis.sessionStorage = savedSession;
  dom.restore();
}

console.log(`Resumed first window: ${checks} checks (a start coming back asks for its day's window as early as one on today)`);
