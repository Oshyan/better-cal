// Delete or Backspace with a trip open takes the path its menu's Delete
// takes: a trip with events asks "Remove trip only" or "Delete trip and its
// N events", and deletes nothing before the answer; a trip with none is
// deleted at once. The real keyboard handler (keyboard.js, the one the key
// and the palette both run) against the open trip drawn in the stand-in DOM,
// with a stand-in server that records what is sent. Run:
// node web/tests/trip-delete-key.mjs (smoke.mjs imports it). Invented trips
// only.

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
const { TripSheetBody } = await import('../src/app/Trips.js');
const { handlers } = await import('../src/app/keyboard.js');

const cal = { id: 3, name: 'Sample outings', color: '#5a8f3c', visible: true, editable: true, kind: 'local', folderIds: [] };
const trip = { instanceId: '70@3', eventId: 70, calendarId: 3, title: 'Sample lake weekend', start: '2028-08-04', end: '2028-08-07', allDay: true, isContainer: true };
const member = (n) => ({ instanceId: n + '@3', eventId: n, calendarId: 3, title: 'Sample stop ' + n, start: '2028-08-05T15:00:00Z', end: '2028-08-05T16:00:00Z', allDay: false });
const saved = { calendars: state.calendars, occ: state.occ, popover: state.popover, deletePrompt: state.deletePrompt };

let members = [];
let sent = [];
const realFetch = globalThis.fetch;
const json = (body, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
globalThis.fetch = async (url, init = {}) => {
  const u = new URL(String(url), 'http://app.test');
  const method = (init.method || 'GET').toUpperCase();
  if (u.pathname.endsWith('/events/70/links')) return json({ events: members });
  if (method !== 'GET') { sent.push(method + ' ' + u.pathname.replace(/^.*?(\/events\/)/, '$1')); return json({ id: 70, undo: [] }); }
  return json({});
};

const host = dom.doc.createElement('div');
dom.doc.body.appendChild(host);
const byText = (t) => host.querySelectorAll('button').find((b) => b.textContent.trim() === t);

try {
  for (const [name, list, plain] of [
    ['three events', [member(71), member(72), member(73)], false],
    ['one event', [member(74)], false],
    ['no events', [], true],
  ]) {
    members = list; sent = [];
    set({ calendars: [cal], occ: new Map([[trip.instanceId, trip]]), popover: { instanceId: trip.instanceId, anchorRect: null }, deletePrompt: null });
    render(html`<${TripSheetBody} key=${name} occ=${trip} cal=${cal} panel=${true} />`, host);
    await settle();
    ok(handlers.deleteEvent() === true, `${name}: the key acts with the trip open`);
    await settle();
    if (plain) {
      ok(!byText('Remove trip only'), `${name}: no question about its events`);
      ok(sent.length === 1 && sent[0] === 'DELETE /events/70', `${name}: the trip is deleted at once, as the menu's Delete trip does`);
    } else {
      const n = list.length;
      ok(byText('Remove trip only') && byText(`Delete trip and its ${n} ${n === 1 ? 'event' : 'events'}`), `${name}: the key asks whether its events go too, as the menu does`);
      ok(sent.length === 0, `${name}: nothing deleted before the answer`);
      byText('Cancel').click();
      await settle();
      ok(!byText('Remove trip only') && sent.length === 0, `${name}: Cancel leaves the trip and its events`);
    }
    ok(state.deletePrompt === null, `${name}: the key's request is answered once, not left standing`);
    render(null, host);
    await settle();
  }
} finally {
  globalThis.fetch = realFetch;
  set(saved);
  if (savedRaf === undefined) delete options.requestAnimationFrame; else options.requestAnimationFrame = savedRaf;
  if (savedDebounce === undefined) delete options.debounceRendering; else options.debounceRendering = savedDebounce;
  dom.restore();
}
console.log(`Trip delete key: ${checks} checks (a trip with events asks, as its menu does; one with none goes at once)`);
