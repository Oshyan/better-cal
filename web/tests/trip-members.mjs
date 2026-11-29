// A question about a trip "and its events" is asked only when the trip
// holds events (#337). A trip with none moves at once when dropped, and its
// delete is a plain delete; with events, or when the events cannot be read,
// the question is asked as before. Drawn in the stand-in DOM with a stand-in
// server that records what is sent. Run: node web/tests/trip-members.mjs
// (smoke.mjs imports it). Invented trips only.

import assert from 'node:assert/strict';
import { fakeDom } from './fakedom.mjs';

let checks = 0;
const ok = (cond, msg) => { assert.ok(cond, msg); checks++; };

const dom = fakeDom();
dom.install();
globalThis.CSS ??= { escape: (s) => String(s) };
class Watcher { observe() {} unobserve() {} disconnect() {} }
globalThis.MutationObserver ??= Watcher;
globalThis.ResizeObserver ??= Watcher;
const { options } = await import('../vendor/preact.module.js');
const savedRaf = options.requestAnimationFrame;
const savedDebounce = options.debounceRendering;
options.requestAnimationFrame = (cb) => setImmediate(cb);
options.debounceRendering = (cb) => Promise.resolve().then(cb);
const settle = async () => { for (let i = 0; i < 12; i++) await new Promise((r) => setImmediate(r)); };
const { render, html } = await import('../vendor/index.js');
const { state, set } = await import('../src/app/store.js');
const { moveTripAsking, TripSheetBody } = await import('../src/app/Trips.js');

const cal = { id: 1, name: 'Sample trips', color: '#3a7bd5', visible: true, editable: true, kind: 'local', folderIds: [] };
const trip = { instanceId: '40@1', eventId: 40, calendarId: 1, title: 'Sample coast trip', start: '2027-06-10', end: '2027-06-14', allDay: true, isContainer: true };
const member = (n) => ({ instanceId: n + '@1', eventId: n, calendarId: 1, title: 'Sample stop ' + n, start: '2027-06-11T10:00:00Z', end: '2027-06-11T11:00:00Z', allDay: false });
const saved = { calendars: state.calendars, occ: state.occ, dropChoice: state.dropChoice, popover: state.popover };
set({ calendars: [cal], occ: new Map([[trip.instanceId, trip]]) });

let members = [];
let linksFail = false;
let sent = [];
const realFetch = globalThis.fetch;
const json = (body, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
globalThis.fetch = async (url, init = {}) => {
  const u = new URL(String(url), 'http://app.test');
  const method = (init.method || 'GET').toUpperCase();
  if (u.pathname.endsWith('/events/40/links')) return linksFail ? json({ error: 'unavailable' }, 503) : json({ events: members });
  if (method !== 'GET') { sent.push(method + ' ' + u.pathname.replace(/^.*?(\/events\/)/, '$1')); return json({ id: 40, undo: [] }); }
  return json({});
};

// --- the move at the drop ---------------------------------------------------
const drop = { occ: trip, deltaDays: 2, at: { x: 10, y: 10 } };
for (const [name, list, fail, asks] of [
  ['no events', [], false, false],
  ['one event', [member(41)], false, true],
  ['events not readable', [], true, true],
]) {
  members = list; linksFail = fail; sent = []; set({ dropChoice: null });
  await moveTripAsking(drop);
  await settle();
  if (asks) {
    ok(state.dropChoice && state.dropChoice.options.map((o) => o.label).join('|') === 'Trip only|Trip + events|Cancel', `${name}: the drop asks which events move with it`);
    ok(sent.length === 0, `${name}: nothing moves before the answer`);
  } else {
    ok(!state.dropChoice, `${name}: the drop asks nothing`);
    ok(sent.length === 1 && sent[0] === 'PATCH /events/40', `${name}: the trip moves at once, alone`);
  }
}
set({ dropChoice: null });

// --- the delete in the open trip -------------------------------------------
const host = dom.doc.createElement('div');
dom.doc.body.appendChild(host);
const buttons = () => host.querySelectorAll('button');
const byText = (t) => buttons().find((b) => b.textContent.trim() === t);
for (const [name, list, plain] of [
  ['no events', [], true],
  ['two events', [member(41), member(42)], false],
]) {
  members = list; linksFail = false; sent = [];
  render(html`<${TripSheetBody} key=${name} occ=${trip} cal=${cal} panel=${true} />`, host);
  await settle();
  buttons().find((b) => b.getAttribute('aria-label') === 'More').click();
  await settle();
  if (plain) {
    ok(byText('Delete trip') && !byText('Delete trip…'), `${name}: the menu offers a plain Delete trip`);
    byText('Delete trip').click();
    await settle();
    ok(!byText('Remove trip only'), `${name}: no question about its events`);
    ok(sent.length === 1 && sent[0] === 'DELETE /events/40', `${name}: the trip is deleted at once`);
  } else {
    ok(byText('Delete trip…'), `${name}: the menu says it asks`);
    byText('Delete trip…').click();
    await settle();
    ok(byText('Remove trip only') && byText('Delete trip and its 2 events'), `${name}: asked whether its events go too`);
    ok(sent.length === 0, `${name}: nothing deleted before the answer`);
  }
  render(null, host);
  await settle();
}

globalThis.fetch = realFetch;
set(saved);
if (savedRaf === undefined) delete options.requestAnimationFrame; else options.requestAnimationFrame = savedRaf;
if (savedDebounce === undefined) delete options.debounceRendering; else options.debounceRendering = savedDebounce;
dom.restore();
console.log(`Trip questions about its events: ${checks} checks`);
