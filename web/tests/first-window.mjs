// The first events request goes out as soon as /me has answered, beside the
// rest of the start-up requests, not after the app has drawn (#286, item 4).
// It asks for the whole months around the day the app opens on (that month
// and one either side), says "Loading" from the start, and the view's own
// first request, coming later, asks only for what lies beyond them and
// keeps "Loading" until its own window is all here. Boot makes it only after
// /me succeeds and only for a start that opens on today. Invented data.
// Run: node web/tests/first-window.mjs (smoke.mjs imports it).

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import { fakeDom } from './fakedom.mjs';

let checks = 0;
const ok = (cond, msg) => { assert.ok(cond, msg); checks++; };
const eq = (a, b, msg) => { assert.deepEqual(a, b, msg); checks++; };

const dom = fakeDom();
dom.install();
const realFetch = globalThis.fetch;
const { loadFirstWindow, loadWindow } = await import('../src/app/api.js');
const { state, set } = await import('../src/app/store.js');
const { toISOWithOffset } = await import('../src/lib/dates.js');

const local = (y, m, d) => new Date(y, m - 1, d).getTime();
const iso = (y, m, d) => toISOWithOffset(new Date(y, m - 1, d));
const turn = () => new Promise((r) => setTimeout(r, 0));
const asked = [];
let release = null;
let held = null;
globalThis.fetch = async (url) => {
  const u = new URL(String(url), 'http://app.test');
  asked.push([Date.parse(u.searchParams.get('start')), Date.parse(u.searchParams.get('end'))]);
  if (held) await held;
  return new Response(JSON.stringify({ events: [] }), { status: 200, headers: { 'Content-Type': 'application/json' } });
};
const hold = () => { held = new Promise((r) => { release = r; }); };
const letGo = () => { held = null; release(); };
const fresh = () => { set({ loadedRanges: [], windowStatus: null, visibleDays: null }); asked.length = 0; };

try {
  // The app opens on 14 May 2041, in a month view whose window runs a few
  // weeks either side: all of it inside April to June.
  fresh();
  hold();
  const early = loadFirstWindow('2041-05-14');
  await turn();
  eq(asked, [[local(2041, 4, 1), local(2041, 7, 1)]], 'asked at once: April, May and June, whole months in the device\'s zone');
  eq(state.windowStatus && state.windowStatus.kind, 'loading', 'and "Loading" from the start, before anything is held');
  // The view draws, says what is on screen, and asks for its own window.
  set({ visibleDays: { start: '2041-05-10', end: '2041-05-23' } });
  const view = loadWindow(iso(2041, 4, 20), iso(2041, 6, 12));
  await turn();
  eq(asked.length, 1, 'the view\'s own window, all of it on its way: no second request');
  eq(state.windowStatus && state.windowStatus.kind, 'loading', 'still "Loading" while it is on its way: the screen never reads as empty');
  letGo();
  await early;
  await view;
  eq(state.windowStatus, null, 'and the note goes when it lands');
  ok(state.loadedRanges.some((r) => r.start <= local(2041, 4, 20) && r.end >= local(2041, 6, 12)), 'the view\'s window is held');

  // An agenda's window reaches further: the view asks only for the months
  // beyond the first three, and "Loading" stays until they land too.
  fresh();
  hold();
  const early2 = loadFirstWindow('2042-03-31');
  await turn();
  eq(asked, [[local(2042, 2, 1), local(2042, 5, 1)]], 'opening on 31 March: February to April');
  set({ visibleDays: { start: '2042-03-31', end: '2042-04-06' } });
  const view2 = loadWindow(iso(2042, 1, 30), iso(2042, 8, 28));
  await turn();
  eq(asked.slice(1).map(([s]) => s), [local(2042, 1, 1)], 'the view asks first for January, which the first request left out');
  eq(state.windowStatus && state.windowStatus.kind, 'loading', 'and "Loading" stays');
  letGo();
  await early2;
  await view2;
  eq(asked.slice(1), [[local(2042, 1, 1), local(2042, 2, 1)], [local(2042, 5, 1), local(2042, 9, 1)]], 'then May to August: nothing asked for twice');
  eq(state.windowStatus, null, 'and the note goes once all of the view\'s window is here');
} finally {
  globalThis.fetch = realFetch;
  dom.restore();
}

// Boot, from main.js, with what it calls stubbed and recorded: the first
// window is asked for once /me has answered and before the rest of the
// session has (side by side with it, not after), for the day the start
// opens the calendar on. A signed-out page fails /me (401) and never asks.
{
  const main = readFileSync(new URL('../src/app/main.js', import.meta.url), 'utf8');
  const fn = (name) => {
    const at = main.indexOf((name === 'boot' ? 'async ' : '') + 'function ' + name + '(');
    assert.ok(at >= 0, 'main.js has ' + name);
    return main.slice(at, main.indexOf('\n}\n', at) + 2);
  };
  const source = fn('startDay') + fn('boot') + '\nboot';
  const boot = async ({ signedIn = true, handoff = null, search = '', resume = false } = {}) => {
    const log = [];
    let sessionDone;
    const run = runInNewContext(source, {
      URLSearchParams, location: { search },
      takeHandoff: async () => handoff,
      set: () => {},
      sessionStorage: { getItem: () => null, setItem: () => {} },
      QA_WINDOW_KEY: 'qa',
      fetchMe: async () => { log.push('me'); if (!signedIn) throw new Error('401'); },
      resumeStart: () => (resume ? { day: '2041-08-20' } : null),
      state: { anchor: '2041-05-14' },
      loadFirstWindow: (day) => log.push('first window ' + day),
      loadSession: () => { log.push('session asked'); return new Promise((r) => { sessionDone = () => { log.push('session here'); r(); }; }); },
      recordStart: () => {}, restoreResume: () => {}, history: { state: null, replaceState: () => {} },
      handleEventLink: async () => {}, startSession: () => log.push('start'), reportStalledStart: () => {},
    })();
    for (let i = 0; i < 10; i++) await new Promise((r) => setImmediate(r));
    if (sessionDone) sessionDone();
    await run;
    return log;
  };
  eq(await boot(), ['me', 'first window 2041-05-14', 'session asked', 'session here', 'start'],
    'boot: /me, then the first window and the rest of the session together, the window not waiting for the session');
  eq(await boot({ signedIn: false }), ['me'], 'boot, signed out: /me fails and no window is asked for');
  ok(!(await boot({ search: '?event=42' })).some((l) => l.startsWith('first')), 'boot: a notification\'s event in the address: the view asks where it opens');
  ok((await boot({ resume: true })).includes('first window 2041-08-20'), 'boot: back where you were after a reload: the first window is the day it comes back to (resumed-first-window.mjs)');
  ok(!(await boot({ handoff: { path: '/new', hash: '#window' } })).some((l) => l.startsWith('first')), 'boot: quick add\'s own window loads no calendar');
}

console.log(`First window: ${checks} checks (asked for beside the start-up requests, "Loading" until the view's window is here, nothing asked for twice)`);
