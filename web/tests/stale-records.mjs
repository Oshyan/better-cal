// Out-of-date fetched fields are marked one way (#300): whatever marks an
// event's record out of date, for one event or for all of them, every field
// held stays, and the copy is marked stale until the next read replaces it.
// The open panel asks for the record again when its copy turns stale, and
// the editor fetches before seeding from a stale copy. Each caller that
// marks one event is run for real against a stand-in server, with the panel
// open on the event: a series save, use-series-value, an RSVP, a series
// commit and "Not the same". Run: node web/tests/stale-records.mjs
// (smoke.mjs imports it). Invented events only.

import assert from 'node:assert/strict';
import { fakeDom } from './fakedom.mjs';

const dom = fakeDom();
dom.install();
globalThis.CSS ??= { escape: (s) => String(s) };
class Watcher { observe() {} unobserve() {} disconnect() {} }
globalThis.MutationObserver ??= Watcher;
globalThis.ResizeObserver ??= Watcher;
const hadHistory = 'history' in globalThis, savedHistory = globalThis.history;
globalThis.history = { state: null, pushState(st) { this.state = st; }, replaceState(st) { this.state = st; }, back() {}, go() {} };
const { options } = await import('../vendor/preact.module.js');
const savedRaf = options.requestAnimationFrame;
const savedDebounce = options.debounceRendering;
options.requestAnimationFrame = (cb) => setImmediate(cb);
options.debounceRendering = (cb) => Promise.resolve().then(cb);
const settle = async () => { for (let i = 0; i < 30; i++) await new Promise((r) => setImmediate(r)); };
const realError = console.error;
console.error = (...a) => { if (!String(a[0]).startsWith('Rich text editor failed')) realError(...a); };
const { render, html } = await import('../vendor/index.js');
const { state, set, invalidateRecords } = await import('../src/app/store.js');
const { updateEvent, useSeriesValue, rsvpEvent } = await import('../src/app/actions.js');
const { EventPopover } = await import('../src/app/EventPopover.js');
const { EditorDrawer } = await import('../src/app/EditorDrawer.js');

let checks = 0;
const ok = (cond, msg) => { assert.ok(cond, msg); checks++; };

// The record's own fields, as a fetched copy holds them: none of them rides
// the list shape alone, and some do (a place, a link, the zone).
const RECORD = {
  description: 'Sample notes', rrule: 'FREQ=WEEKLY', reminders: [{ minutes: 10 }], reminderSource: 'own',
  createdAt: '2027-01-02T03:04:05Z', updatedAt: '2027-01-03T03:04:05Z', tzid: 'Europe/Lisbon', uid: 'sample-uid@example.test',
  url: 'https://example.test/sample', location: 'Sample hall', locationLat: 38.7, locationLng: -9.1, styleJson: null,
};
const listShape = (n, more = {}) => ({
  instanceId: n + '@2027-04-05', eventId: n, calendarId: 1, title: 'Sample class ' + n,
  start: '2027-04-05T18:00:00+01:00', end: '2027-04-05T19:00:00+01:00', allDay: false, recurring: true, ...more,
});
const fetched = (n, more = {}) => ({ ...listShape(n, more), ...RECORD, full: true });

// The stand-in server. A record asked for is counted and left unanswered
// unless the case lets it through: the copy stays as the caller left it.
const json = (body) => new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } });
const realFetch = globalThis.fetch;
let recordAsks = 0;
let recordAnswers = 0;
let recordBody = null;
let serverEvents = []; // what a window load answers: the list shape
globalThis.fetch = async (url, opts = {}) => {
  const u = new URL(String(url), 'http://app.test');
  const p = u.pathname.replace('/api/v1', '');
  const method = opts.method || 'GET';
  const body = opts.body ? JSON.parse(opts.body) : {};
  if (/^\/events\/\d+\/occurrence$/.test(p)) {
    recordAsks++;
    if (recordAnswers > 0) { recordAnswers--; return json({ occurrence: recordBody }); }
    return new Promise(() => {});
  }
  if (p === '/changes/cursor') return json({ cursor: 'c1' });
  if (p === '/events' && method === 'GET') return json({ events: serverEvents.filter((o) => Date.parse(o.start) < Date.parse(u.searchParams.get('end')) && Date.parse(o.end) > Date.parse(u.searchParams.get('start'))) });
  if (/^\/events\/\d+$/.test(p) && method === 'PATCH' && body.preview) return json({ plan: { direct: true, hash: 'h1', groups: [], refusals: [] } });
  if (/^\/events\/\d+\/rsvp$/.test(p)) return json({ myPartstat: 'ACCEPTED', sent: true });
  return json({});
};

const cal = { id: 1, name: 'Sample home', color: '#3a7bd5', visible: true, editable: true, kind: 'local', folderIds: [] };
set({ calendars: [cal, { ...cal, id: 2, name: 'Sample work' }], folders: [], tags: [], people: [], route: 'calendar', config: { ...state.config, seriesPlans: true } });
const panelHost = dom.doc.createElement('div');
dom.doc.body.appendChild(panelHost);
render(html`<${EventPopover} />`, panelHost);

// Every field the copy held before is there after, as it was, and the copy
// is marked stale; the panel open on it asked for the record again.
const held = (before, after, name) => {
  ok(after, name + ': the copy is still held');
  for (const k of Object.keys(RECORD)) ok(k in after && JSON.stringify(after[k]) === JSON.stringify(before[k]), `${name}: ${k} is still there`);
  ok(after.full === true && after.stale === true, name + ': marked stale, not stripped');
};

const cases = [
  ['a series save of one day', (occ) => updateEvent(occ, { title: 'Sample class, renamed' }, 'this')],
  ['use the series value', (occ) => { recordAnswers = 1; recordBody = { ...occ, ...RECORD, ownFields: [] }; return useSeriesValue({ ...occ, isException: true, ownFields: ['title'], seriesId: occ.eventId, seriesKey: occ.start }, ['title']); }],
  ['an RSVP', (occ) => rsvpEvent(occ, 'accepted'), { invite: { kind: 'invite', via: 'mail', myPartstat: 'NEEDS-ACTION', canReply: true } }],
  ['a series commit', async (occ) => { await updateEvent(occ, { title: 'Sample class, every week' }, 'all'); await settle(); }],
  ['not the same as a copy', async (occ) => {
    const btn = [...panelHost.querySelectorAll('button')].find((b) => (b.getAttribute('aria-label') || '').startsWith('Not the same'));
    ok(btn, 'not the same: the panel offers it');
    btn.click();
  }, { dupes: [{ pairId: 9, eventId: 901, calendarId: 2, groupId: null }] }],
];

let n = 300;
for (const [name, run, more = {}] of cases) {
  n++;
  const occ = fetched(n, more);
  state.occ.clear();
  state.occ.set(occ.instanceId, occ);
  serverEvents = [listShape(n, more)];
  if (more.dupes) state.occ.set('901@2027-04-05', { ...listShape(901), calendarId: 2, dupes: [{ pairId: 9, eventId: n, calendarId: 1, groupId: null }] });
  set({ occVersion: state.occVersion + 1, popover: { instanceId: occ.instanceId, anchorRect: null }, editor: null, seriesChange: null, toasts: [] });
  await settle();
  recordAsks = 0;
  await run(state.occ.get(occ.instanceId));
  await settle();
  held(occ, state.occ.get(occ.instanceId), name);
  ok(recordAsks >= 1, name + ': the open panel asked for the record again');
  set({ popover: null });
  await settle();
}

// For all of them (an undo, a change elsewhere): the same.
{
  const a = fetched(401), b = fetched(402);
  state.occ.clear();
  state.occ.set(a.instanceId, a);
  state.occ.set(b.instanceId, b);
  invalidateRecords();
  held(a, state.occ.get(a.instanceId), 'everything marked, the first');
  held(b, state.occ.get(b.instanceId), 'everything marked, the second');
  // One event marked: only its copies.
  const c = fetched(403);
  state.occ.set(c.instanceId, c);
  invalidateRecords(403);
  held(c, state.occ.get(c.instanceId), 'one marked');
  state.occ.set(a.instanceId, a);
  invalidateRecords(403);
  ok(!state.occ.get(a.instanceId).stale, 'one marked: another event is left as it was');
}

// The editor opened on a stale copy fetches the record before it seeds: the
// form shows what the record says now, not what the stale copy held.
{
  const host = dom.doc.createElement('div');
  dom.doc.body.appendChild(host);
  render(html`<${EditorDrawer} />`, host);
  const occ = { ...fetched(501, { recurring: false }), stale: true };
  state.occ.clear();
  state.occ.set(occ.instanceId, occ);
  recordAsks = 0;
  recordAnswers = 1;
  recordBody = { ...occ, full: undefined, stale: undefined, location: 'Sample annex' };
  set({ editor: { occ } });
  await settle();
  ok(recordAsks === 1, 'editor on a stale copy: the record is asked for before seeding');
  const field = [...host.querySelectorAll('input')].find((i) => i.value === 'Sample annex');
  ok(field, 'editor on a stale copy: the form seeds from the record, not the stale copy');
  ok(state.editor.occ.stale === false, 'editor on a stale copy: it holds the fresh copy');
  set({ editor: null });
  await settle();
  render(null, host);
}

render(null, panelHost);
await settle();
set({ popover: null, editor: null, seriesChange: null, toasts: [] });
state.occ.clear();
globalThis.fetch = realFetch;
console.error = realError;
options.requestAnimationFrame = savedRaf;
options.debounceRendering = savedDebounce;
if (hadHistory) globalThis.history = savedHistory; else delete globalThis.history;
dom.uninstall?.();
console.log('stale-records: ' + checks + ' passed');
