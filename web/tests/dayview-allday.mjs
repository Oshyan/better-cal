// Day view's all-day lane, built in one pass over the occurrence list (#293).
// The real TimeGrid in day view, drawn into the stand-in DOM with a list that
// counts every read of an element: each of the stack's 29 days used to
// filter the whole list twice and walk the copy (61 counted reads per
// occurrence, 24,827 for this list, and as many again uncounted); now
// the list is read by the one pass that sorts it into the window and by the
// day's context and holiday labels, three reads per occurrence whatever the
// number of days. What each day's lane shows is written out by hand.
// Run: node web/tests/dayview-allday.mjs (smoke.mjs imports it). Invented events.

import assert from 'node:assert/strict';
import { fakeDom } from './fakedom.mjs';

let checks = 0;
const ok = (cond, msg) => { assert.ok(cond, msg); checks++; };
const eq = (a, b, msg) => { assert.deepEqual(a, b, msg); checks++; };

const dom = fakeDom();
dom.install();
const { options } = await import('../vendor/preact.module.js');
const savedRaf = options.requestAnimationFrame;
const savedDebounce = options.debounceRendering;
options.requestAnimationFrame = (cb) => setImmediate(cb);
options.debounceRendering = (cb) => Promise.resolve().then(cb);
const settle = async () => { for (let i = 0; i < 12; i++) await new Promise((r) => setImmediate(r)); };
const { render, html } = await import('../vendor/index.js');
const { TimeGrid } = await import('../src/ui/TimeGrid.js');

// Day keys around a fixed day, by hand: the stack is the day before a week
// back to three weeks on (29 days), whatever day it is drawn around.
const A = '2027-04-14';
const plus = (n) => { const d = new Date(2027, 3, 14 + n); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); };
const allDay = (id, from, to, more = {}) => ({ instanceId: id, eventId: id, calendarId: 1, title: 'Sample ' + id, allDay: true, start: plus(from), end: plus(to + 1), ...more });
const timed = (id, day, h) => {
  const d = new Date(2027, 3, 14 + day, h);
  const e = new Date(2027, 3, 14 + day, h + 1);
  return { instanceId: id, eventId: id, calendarId: 1, title: 'Sample ' + id, allDay: false, start: d.toISOString(), end: e.toISOString() };
};

const list = [
  // A trip over the day before, the day and the day after.
  allDay('trip', -1, 1),
  // An away time over the day: it comes after the events.
  allDay('away', 0, 0, { availKind: 'away', instanceId: 'avail:1' }),
  // Four more on the day after: with the trip, five for three places.
  allDay('one', 1, 1), allDay('two', 1, 1), allDay('three', 1, 1), allDay('four', 1, 1),
  // Far outside the stack: never in a lane.
  allDay('far', 60, 62),
];
// Timed events filling the stack, and beyond it, for the count to mean something.
for (let i = 0; i < 400; i++) list.push(timed('t' + i, (i % 80) - 20, 8 + (i % 10)));

let reads = 0;
const counted = new Proxy(list, {
  get(t, k, r) {
    if (typeof k === 'string' && /^\d+$/.test(k)) reads++;
    return Reflect.get(t, k, r);
  },
});

const box = dom.doc.createElement('div');
dom.doc.body.appendChild(box);
render(html`<${TimeGrid} vstack=${true} days=${[A]} scrollKey=${A} occurrences=${counted}
  calendars=${{ 1: { id: 1, name: 'Sample', color: '#3366cc', provider: 'local', editable: true } }} nowMs=${0} />`, box);
await settle();

const lane = (k) => {
  const sec = box.querySelectorAll('.bc-tg-vday').find((s) => s.getAttribute('data-vday') === k);
  const el = sec && sec.querySelector('.bc-tg-vday-allday');
  if (!el) return null;
  return el.children.map((c) => (c.classList.contains('bc-vday-more') ? c.textContent.trim()
    : c.classList.contains('bc-vday-band') ? 'band' : c.textContent.includes('Sample') ? c.textContent.match(/Sample (\w+)/)[1] : '?'));
};

eq(box.querySelectorAll('.bc-tg-vday').length, 29, 'the stack is 29 days: a week back, three weeks on');
eq(lane(plus(-1)), ['trip'], 'the day before: the trip');
eq(lane(A), ['trip', 'band'], 'the day: the trip, then the away time after it');
eq(lane(plus(1)), ['trip', 'one', 'two', '+2 more'], 'the day after: three places, the trip first, then "+2 more" for the other two');
eq(lane(plus(2)), [], 'two days on: nothing all-day');
ok(!box.textContent.includes('Sample far'), 'an event outside the stack is in no lane');

// Three reads of each occurrence for the first draw: the window pass, the
// day's context and its holiday labels. Not once more per day of the stack.
ok(reads <= 3 * list.length, `the list is read ${reads} times for ${list.length} occurrences, at most three each (was 61 each)`);

render(null, box);
await settle();
box.remove();
options.requestAnimationFrame = savedRaf;
options.debounceRendering = savedDebounce;
dom.restore();

console.log(`Day view all-day lane: ${checks} checks (one pass over the occurrence list, ${reads} reads for ${list.length} occurrences over 29 days)`);
