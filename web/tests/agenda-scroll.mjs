// The agenda while it scrolls (#293). The real AgendaList drawn into the
// stand-in DOM over 300 days of invented events: only the days within two
// screens of what is showing are drawn, every day near the screen has its
// heading and its rows, a burst of scroll events is handled once a frame,
// the end of the list still asks for more, and the empty days of a fold
// still read as one line. And the list App hands it stays the same array
// while nothing it is made from changes, so the groups are not rebuilt.
// Run: node web/tests/agenda-scroll.mjs (smoke.mjs imports it).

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
let frames = 0;
const fakeRaf = globalThis.requestAnimationFrame;
globalThis.requestAnimationFrame = (cb) => { frames++; return fakeRaf(cb); };

const { render, html } = await import('../vendor/index.js');
const { AgendaList, agendaOccurrences } = await import('../src/ui/AgendaList.js');

// Day keys by hand from a fixed first day.
const key = (n) => { const d = new Date(2027, 0, 4 + n); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); };
const at = (n, h) => new Date(2027, 0, 4 + n, h).toISOString();
const ev = (id, n, h = 9) => ({ instanceId: 'e' + id, eventId: id, calendarId: 1, title: 'Sample ' + id, allDay: false, start: at(n, h), end: at(n, h + 1) });
const DAYS = 300;
const occs = [];
for (let n = 0; n < DAYS; n++) occs.push(ev(n, n));
const calendars = { 1: { id: 1, name: 'Sample', color: '#3366cc', visible: true } };

const VIEW_H = 800;
const box = dom.doc.createElement('div');
dom.doc.body.appendChild(box);
let nearEnd = 0;
const reported = [];
const draw = (list, more = {}) => render(html`<${AgendaList} occurrences=${list} calendars=${calendars} nowMs=${0}
  onNearEnd=${() => { nearEnd++; }} onVisibleMonthChange=${(m, days) => reported.push(days.start)} ...${more} />`, box);
draw(occs);
await settle();
const el = box.querySelector('.bc-agenda');
el.scrollTop = 0;
Object.defineProperty(el, 'clientHeight', { value: VIEW_H });
const spacer = box.querySelector('.bc-agenda-spacer');
const px = (node, prop) => Number(new RegExp(prop + ':(-?[\\d.]+)px').exec(node.style.cssText || '')[1]);
Object.defineProperty(el, 'scrollHeight', { get: () => px(spacer, 'height') });

const scrollTo = async (top, events = 1) => {
  el.scrollTop = top;
  for (let i = 0; i < events; i++) el.dispatch('scroll');
  await settle();
};
const drawn = () => box.querySelectorAll('.bc-agenda-group').map((s) => ({
  day: s.getAttribute('data-day'), top: px(s, 'top'), height: px(s, 'height'),
  head: !!s.querySelector('.bc-agenda-day'), rows: s.querySelectorAll('.bc-agenda-row').length,
}));
// What the screen at `top` needs: every day within 600 px of it, heading and rows.
const check = (top, label) => {
  const list = drawn();
  ok(list.length > 0 && list.length < DAYS / 4, `${label}: ${list.length} of ${DAYS} days drawn, not all of them`);
  ok(list.every((g) => g.top + g.height >= top - 2 * VIEW_H && g.top <= top + 3 * VIEW_H), `${label}: every day drawn is within two screens`);
  const near = list.filter((g) => g.top + g.height >= top - 600 && g.top <= top + VIEW_H + 600);
  ok(near.length >= 6 && near.every((g) => g.head && g.rows === 1), `${label}: each day near the screen has its heading and its event`);
  // No day missing in the drawn run: consecutive days, nothing skipped.
  const days = list.map((g) => g.day);
  const first = days[0];
  const n0 = Array.from({ length: DAYS }, (_, n) => key(n)).indexOf(first);
  eq(days, Array.from({ length: days.length }, (_, i) => key(n0 + i)), `${label}: the days drawn run on without a gap`);
  return list;
};

await scrollTo(0);
const topDrawn = check(0, 'at the top').length;
ok(nearEnd === 0, 'at the top of 300 days, no more is asked for');

// Down the middle, fast: five scroll events in one frame are handled once.
const mid = px(spacer, 'height') / 2;
frames = 0;
await scrollTo(mid, 5);
eq(frames, 1, 'five scroll events before a frame: one frame of work');
const middle = check(mid, 'down the middle');
const atTop = middle.filter((g) => g.top <= mid + 8).pop();
eq(reported[reported.length - 1], atTop.day, 'the day reported up is the day at the top of the screen');

// And back up, as fast.
await scrollTo(mid / 4, 3);
check(mid / 4, 'back up');

// Near the end: more is asked for.
await scrollTo(px(spacer, 'height') - VIEW_H);
ok(nearEnd > 0, 'within two screens of the end, more is asked for');

// The fold of empty days (Split's list): a week with nothing in it is one
// line, and a day after it is a day again.
const sparse = [ev(1, 0), ev(2, 8)];
draw(sparse, { gaps: true, loaded: [{ start: new Date(2027, 0, 4).getTime(), end: new Date(2027, 0, 13).getTime() }] });
await settle();
await scrollTo(0);
const gap = box.querySelectorAll('.bc-agenda-gap');
eq(gap.length, 1, 'the empty days between are one line');
ok(/nothing on/.test(gap[0].textContent), 'and it says nothing is on');
eq(drawn().filter((g) => g.day).map((g) => g.day), [key(0), key(8)], 'the days with events are days, either side of the fold');

render(null, box);
await settle();
box.remove();

// The list App hands the agenda: the same array while what it is made from
// is unchanged, and while the minute moves past nothing.
const held = { start: new Date(2027, 0, 4).getTime(), end: new Date(2027, 2, 1).getTime() };
const cut = new Date(2027, 0, 10).getTime();
const a1 = agendaOccurrences(occs, { held, cutoff: cut, showPast: false, sort: 'time' });
eq(a1[0].instanceId, 'e6', 'it starts at the first event not over by the cutoff (the 10th, the seventh day)');
eq(a1[a1.length - 1].instanceId, 'e55', 'and ends with the last event in the stretch (February 28, day 55)');
ok(agendaOccurrences(occs, { held: { ...held }, cutoff: cut, showPast: false, sort: 'time' }) === a1, 'asked again with the same stretch: the same array');
ok(agendaOccurrences(occs, { held, cutoff: cut + 60000, showPast: false, sort: 'time' }) === a1, 'the minute moves past nothing: the same array');
const a2 = agendaOccurrences(occs, { held, cutoff: new Date(2027, 0, 10, 10, 30).getTime(), showPast: false, sort: 'time' });
ok(a2 !== a1 && a2[0].instanceId === 'e7', 'the cutoff passes an event: a new list without it');
const a3 = agendaOccurrences(occs, { held: null, cutoff: cut, showPast: false, sort: 'time' });
eq(a3, [], 'no stretch held yet: nothing listed');

// The device changes zone with the list open (a trip): the same events fall
// under other days, so the list is a new array and its day groups are rebuilt.
{
  const turn = () => new Promise((r) => setImmediate(r));
  const zoneWas = process.env.TZ;
  const b1 = agendaOccurrences(occs, { held, cutoff: cut, showPast: true, sort: 'time' });
  ok(agendaOccurrences(occs, { held, cutoff: cut, showPast: true, sort: 'time' }) === b1, 'same zone: the same array');
  process.env.TZ = (zoneWas || Intl.DateTimeFormat().resolvedOptions().timeZone) === 'Asia/Tokyo' ? 'America/Chicago' : 'Asia/Tokyo';
  await turn();
  const b2 = agendaOccurrences(occs, { held, cutoff: cut, showPast: true, sort: 'time' });
  ok(b2 !== b1, 'another zone: a new array, so the day groups are built again');
  eq(b2.map((o) => o.instanceId), b1.map((o) => o.instanceId), 'with the same events in it');
  if (zoneWas === undefined) delete process.env.TZ; else process.env.TZ = zoneWas;
  await turn();
}

globalThis.requestAnimationFrame = fakeRaf;
options.requestAnimationFrame = savedRaf;
options.debounceRendering = savedDebounce;
dom.restore();

console.log(`Agenda scroll: ${checks} checks (${topDrawn} of ${DAYS} days drawn at the top; days drawn only near the screen, one frame of work per burst of scroll events, the list kept while unchanged)`);
