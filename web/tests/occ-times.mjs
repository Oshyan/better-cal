// An occurrence's instants and day span are worked out once per object
// (#293): the same object read again gives the same answer object, a
// changed start or end is read afresh, and a timed span is worked out again
// in another zone, so a zone change never serves the old zone's days.
// Expectations come from the instants themselves, written out by hand.
// Run: node web/tests/occ-times.mjs (smoke.mjs imports it). Invented events.

import assert from 'node:assert/strict';

let checks = 0;
const ok = (cond, msg) => { assert.ok(cond, msg); checks++; };
const eq = (a, b, msg) => { assert.deepEqual(a, b, msg); checks++; };
const nextTurn = () => new Promise((r) => setImmediate(r));

const { startMs, endMs, byStart } = await import('../src/lib/dates.js');
const { occurrenceDaySpan } = await import('../src/ui/monthmath.js');

const savedTz = process.env.TZ;
try {
  // 22:00 to 23:00 UTC on 10 March 2027: the 10th in UTC, the 11th in Tokyo
  // (UTC+9, 07:00 to 08:00), the 10th in Los Angeles (UTC-8, 14:00 to 15:00).
  const late = { instanceId: 'a@1', allDay: false, start: '2027-03-10T22:00:00Z', end: '2027-03-10T23:00:00Z' };
  // An all-day event is its literal dates in any zone.
  const allDay = { instanceId: 'b@1', allDay: true, start: '2027-03-10', end: '2027-03-12' };

  process.env.TZ = 'UTC';
  await nextTurn();
  const utc = occurrenceDaySpan(late);
  eq(utc, { startKey: '2027-03-10', endKey: '2027-03-10' }, 'in UTC the evening hour is on the 10th');
  ok(occurrenceDaySpan(late) === utc, 'read again in the same zone, the same answer is served, not worked out again');
  const whole = occurrenceDaySpan(allDay);
  eq(whole, { startKey: '2027-03-10', endKey: '2027-03-11' }, 'an all-day event covers its dates, the end exclusive');

  process.env.TZ = 'Asia/Tokyo';
  await nextTurn();
  const tokyo = occurrenceDaySpan(late);
  eq(tokyo, { startKey: '2027-03-11', endKey: '2027-03-11' }, 'the same object read in Tokyo is on the 11th: a zone change is not served the old span');
  ok(tokyo !== utc, 'two zones, two spans');
  ok(occurrenceDaySpan(allDay) === whole, 'an all-day span keeps across the zone change');

  process.env.TZ = 'America/Los_Angeles';
  await nextTurn();
  eq(occurrenceDaySpan(late), { startKey: '2027-03-10', endKey: '2027-03-10' }, 'and read in Los Angeles, back on the 10th');

  // Instants do not depend on the zone, and follow the text they were read from.
  const a = { allDay: false, start: '2027-03-10T09:00:00-08:00', end: '2027-03-10T10:00:00-08:00' };
  const b = { allDay: false, start: '2027-03-10T16:30:00Z', end: '2027-03-10T17:00:00Z' };
  eq([startMs(a), endMs(a)], [Date.UTC(2027, 2, 10, 17, 0), Date.UTC(2027, 2, 10, 18, 0)], 'start and end are the instants written');
  eq([a, b].sort(byStart), [b, a], 'ordered by instant, not by text: 16:30 UTC comes before 9:00 at UTC-8');
  a.start = '2027-03-10T08:00:00-08:00';
  eq(startMs(a), Date.UTC(2027, 2, 10, 16, 0), 'a start changed on the object is read afresh');
  const spanBefore = occurrenceDaySpan(b);
  b.end = '2027-03-11T17:00:00Z';
  eq(occurrenceDaySpan(b), { startKey: '2027-03-10', endKey: '2027-03-11' }, 'an end changed on the object gives the new span');
  ok(spanBefore.endKey === '2027-03-10', 'the earlier answer was the earlier end');
  ok(Object.isFrozen(spanBefore), 'a shared answer cannot be changed by one reader under the others');
} finally {
  if (savedTz === undefined) delete process.env.TZ; else process.env.TZ = savedTz;
  await nextTurn();
}

console.log(`Occurrence times: ${checks} checks (instants and day spans worked out once per object, again for another zone)`);
