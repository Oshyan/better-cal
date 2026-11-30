// An answer the service worker gives from its cache (#297): after five
// seconds without the network it answers a window load from what it cached
// and marks it offline. That answer may be from before a change made here,
// so it is older than anything held: it fills only what nothing holds and
// never replaces a newer copy, and the stretch stays owed. And the session
// re-read before the next write, after such an answer, is not a first load:
// the view stays where the person put it. The real api.js and store.js
// against a stand-in server. Run: node web/tests/cached-answer.mjs
// (smoke.mjs imports it). Invented events only.

import assert from 'node:assert/strict';
import { fakeDom } from './fakedom.mjs';

const dom = fakeDom();
dom.install();

const { state, set, freshRanges } = await import('../src/app/store.js');
const { loadWindow, api } = await import('../src/app/api.js');
const { updateEvent } = await import('../src/app/actions.js');
const { toISOWithOffset } = await import('../src/lib/dates.js');
// Whole local months: the loader asks for whole local months in any zone.
const month = (m) => toISOWithOffset(new Date(2027, m - 1, 1));

let checks = 0;
const ok = (cond, msg) => { assert.ok(cond, msg); checks++; };
const turns = async (n = 30) => { for (let i = 0; i < n; i++) await new Promise((r) => setImmediate(r)); };

const json = (body, cached = false) => new Response(JSON.stringify(body), {
  status: 200,
  headers: { 'Content-Type': 'application/json', ...(cached ? { 'X-BetterCal-Offline': '1' } : {}) },
});
const realFetch = globalThis.fetch;
const saved = { calendars: state.calendars, view: state.view, settings: state.settings, visibleDays: state.visibleDays };

const ev = (n, day, title) => ({
  instanceId: String(n), eventId: n, calendarId: 1, title, allDay: false, recurring: false,
  start: day + 'T09:00:00Z', end: day + 'T10:00:00Z',
});
// What the server holds, and what the worker cached of it before the save.
const before = ev(801, '2027-04-11', 'Sample review');
const after = { ...before, title: 'Sample review, moved on' };
const onlyCached = ev(802, '2027-05-15', 'Sample talk'); // in May: nothing here holds May
const inRange = (o, u) => Date.parse(o.start) < Date.parse(u.searchParams.get('end')) && Date.parse(o.end) > Date.parse(u.searchParams.get('start'));

let server = [before]; // the server's events; the cache keeps [before, onlyCached]
let cacheList = null; // what the cache holds, when not the two above
let dense = null; // a cached answer that cut a series short: { first, rest, from }
let slow = false; // the network slower than the worker's wait: the cache answers
let me = null;
globalThis.fetch = async (url, opts = {}) => {
  const u = new URL(String(url), 'http://app.test');
  const p = u.pathname.replace('/api/v1', '');
  const method = opts.method || 'GET';
  if (p === '/events' && method === 'GET') {
    if (slow && dense) return json(Date.parse(u.searchParams.get('start')) === dense.from ? { events: dense.first, capped: [900] } : { events: dense.rest.filter((o) => inRange(o, u)) }, true);
    if (slow) return json({ events: (cacheList || [before, onlyCached]).filter((o) => inRange(o, u)) }, true);
    return json({ events: server.filter((o) => inRange(o, u)) });
  }
  if (p === '/changes/cursor') return json({ cursor: 'c2' });
  if (p === '/events/801' && method === 'PATCH') { server = [after]; return json({ occurrence: after }); }
  if (p === '/me') return json(me);
  return json({});
};

set({ calendars: [{ id: 1, name: 'Sample home', visible: true, editable: true, kind: 'local' }], visibleDays: null, popover: null, editor: null, toasts: [] });
state.occ.clear();
state.loadedRanges = [];

// April, loaded live, then a change saved here.
const april = [month(4), month(5)];
const wide = [month(4), month(6)];
ok(await loadWindow(...april), 'live: April loads');
ok(state.occ.get('801').title === 'Sample review', 'live: the event as the server has it');
// The refresh after the save is slow: the worker answers with April as it
// cached it before the save. The change stays on screen.
slow = true;
await updateEvent(state.occ.get('801'), { title: after.title }, null);
await turns();
ok(state.occ.get('801').title === after.title, 'cached: an answer from before the save does not put the old copy back');
ok(!freshRanges().some((r) => r.start < Date.parse(april[1]) && r.end > Date.parse(april[0])), 'cached: April is still owed, not fresh');
ok((await loadWindow(...april)) === false, 'cached: the window is not taken as loaded');

// April and May: May is held by nothing, so the cached answer fills it;
// April's copy still stands.
await loadWindow(...wide);
ok(state.occ.has('802') && state.occ.get('802').title === 'Sample talk', 'cached: a stretch nothing holds is filled from it');
ok(state.occ.get('801').title === after.title, 'cached: what was held stays as it was');
ok(!freshRanges().some((r) => r.start < Date.parse(wide[1]) && r.end > Date.parse(april[1])), 'cached: what it filled is not fresh');
ok(!state.windowStatus || state.windowStatus.kind !== 'failed', 'cached: no failure note over days that show');

// The network answers again: the server's answer replaces what the cache filled.
slow = false;
ok(await loadWindow(...wide), 'live again: the window loads');
ok(!state.occ.has('802'), 'live again: what only the cache had is gone, as the server has it');
ok(state.occ.get('801').title === after.title, 'live again: the change as the server has it');

// The session re-read before a write, after a cached answer, keeps the view.
set({ view: 'week', settings: { ...state.settings, defaultView: 'month' }, offlineReadOnly: true, csrf: null });
me = { user: { email: 'owner@example.test', settings: { defaultView: 'month', weekStart: 1 } }, csrf: 'LIVE-CSRF' };
await api('/events/801', { method: 'PATCH', body: { title: after.title } });
ok(state.offlineReadOnly === false && state.csrf === 'LIVE-CSRF', 're-read: the live session is back');
ok(state.view === 'week', 're-read: the view stays where it was, not the saved default');
ok(state.settings.weekStart === 1, 're-read: the settings are adopted');

// A month loaded live with saved months either side of it: the cache fills
// both, not only the first one asked for, and the window is still owed.
state.occ.clear();
state.loadedRanges = [];
set({ offlineReadOnly: false, windowStatus: null });
slow = false;
server = [ev(811, '2027-04-11', 'Sample April')];
ok(await loadWindow(month(4), month(5)), 'either side: April loads live');
slow = true;
cacheList = [ev(810, '2027-03-10', 'Sample March'), ev(812, '2027-05-15', 'Sample May')];
ok((await loadWindow(month(3), month(6))) === false, 'either side: the window is still owed');
ok(state.occ.has('810'), 'either side: the saved month before is shown');
ok(state.occ.has('812'), 'either side: the saved month after is shown too');
ok(state.occ.has('811'), 'either side: the live month stays');

// A saved answer that cut a series short is followed up like a live one.
const rep = (n, day) => ({ ...ev(900, day, 'Sample daily'), instanceId: '900@' + n, recurring: true });
dense = { from: Date.parse(month(7)), first: [rep(1, '2027-07-05'), rep(2, '2027-07-06'), rep(3, '2027-07-07')], rest: [rep(3, '2027-07-07'), rep(4, '2027-07-08'), rep(5, '2027-07-09')] };
ok((await loadWindow(month(7), month(8))) === false, 'cut short: the window is still owed');
ok([1, 2, 3, 4, 5].every((n) => state.occ.has('900@' + n)), 'cut short: the rest of the saved series is read too');
dense = null;
cacheList = null;

globalThis.fetch = realFetch;
state.occ.clear();
state.loadedRanges = [];
set({ ...saved, offlineReadOnly: false, toasts: [], windowStatus: null });
dom.restore();
console.log('cached-answer: ' + checks + ' passed');
