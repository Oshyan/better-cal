// A delete of a repeating event must name its scope, or the server refuses
// it. A trip's two deletes ("Remove trip only", "Delete trip and its events")
// remove the whole trip, so for a trip that repeats they send scope "all",
// and for one that does not they send no scope. A stand-in server records
// what is sent. Run: node web/tests/trip-delete-scope.mjs (smoke.mjs imports
// it). Invented trips only.

import assert from 'node:assert/strict';
import { fakeDom } from './fakedom.mjs';

let checks = 0;
const eq = (msg, got, want) => { assert.deepEqual(got, want, msg); checks++; };

const dom = fakeDom();
dom.install();
globalThis.CSS ??= { escape: (s) => String(s) };
class Watcher { observe() {} unobserve() {} disconnect() {} }
globalThis.MutationObserver ??= Watcher;
globalThis.ResizeObserver ??= Watcher;
const settle = async () => { for (let i = 0; i < 12; i++) await new Promise((r) => setImmediate(r)); };
const { state, set } = await import('../src/app/store.js');
const { deleteTripOnly, deleteTripAndMembers } = await import('../src/app/actions.js');

const cal = { id: 1, name: 'Sample trips', color: '#3a7bd5', visible: true, editable: true, kind: 'local', folderIds: [] };
const trip = (recurring) => ({ instanceId: '40@1', eventId: 40, calendarId: 1, title: 'Sample coast trip', start: '2027-06-10', end: '2027-06-14', allDay: true, isContainer: true, recurring });
const member = (n, recurring) => ({ instanceId: n + '@1', eventId: n, calendarId: 1, title: 'Sample stop ' + n, start: '2027-06-11T10:00:00Z', end: '2027-06-11T11:00:00Z', allDay: false, tzid: 'UTC', recurring });
const saved = { calendars: state.calendars, occ: state.occ, popover: state.popover, toasts: state.toasts };

let sent = [];
const realFetch = globalThis.fetch;
const json = (body, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
globalThis.fetch = async (url, init = {}) => {
  const u = new URL(String(url), 'http://app.test');
  const method = (init.method || 'GET').toUpperCase();
  if (method === 'DELETE') {
    const b = init.body ? JSON.parse(init.body) : {};
    sent.push([u.pathname.replace(/^.*?(\/events\/)/, '$1'), b.scope, ...(b.instanceStart ? [b.instanceStart] : [])]);
    return json({ id: 40, undo: [] });
  }
  return json({});
};

for (const [name, recurring, scope] of [
  ['a trip that repeats', true, 'all'],
  ['a trip that does not repeat', false, undefined],
]) {
  const t = trip(recurring);
  set({ calendars: [cal], occ: new Map([[t.instanceId, t]]) });
  sent = [];
  await deleteTripOnly(t);
  await settle();
  eq(`${name}: Remove trip only sends the trip's delete with its scope`, sent, [['/events/40', scope]]);

  set({ calendars: [cal], occ: new Map([[t.instanceId, t]]) });
  sent = [];
  await deleteTripAndMembers(t, [member(41, false), member(42, true)]);
  await settle();
  eq(`${name}: Delete trip and its events sends each event's delete, then the trip's, each with its scope`, sent,
    [['/events/41', undefined], ['/events/42', 'all'], ['/events/40', scope]]);
}

// An edited day of a repeating trip, or of a repeating event in a trip, has a
// row of its own: its delete is that day only, never the whole series.
{
  const day = { ...trip(true), instanceId: '50@1', eventId: 50, seriesId: 40 };
  set({ calendars: [cal], occ: new Map([[day.instanceId, day]]) });
  sent = [];
  await deleteTripOnly(day);
  await settle();
  eq('an edited day of a repeating trip: Remove trip only removes that day, not the series', sent, [['/events/50', 'this', day.start]]);

  const editedMember = { ...member(43, true), seriesId: 42 };
  set({ calendars: [cal], occ: new Map([[day.instanceId, day]]) });
  sent = [];
  await deleteTripAndMembers(day, [editedMember]);
  await settle();
  eq('an edited day among a trip\'s events: its delete is that day only', sent, [['/events/43', 'this', editedMember.start], ['/events/50', 'this', day.start]]);
}

globalThis.fetch = realFetch;
set(saved);
dom.restore();
console.log(`Trip deletes name their scope: ${checks} checks`);
