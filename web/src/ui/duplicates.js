// The same event on several calendars (#9), shown once. The server links the
// copies (occ.dupes: [{pairId, eventId, calendarId, groupId}]) while they
// still meet in time, and says where each copy stands in the one order of
// which to show (occ.dupOrder, Duplicates::order: the default calendar, then
// your own calendars or Google as Settings says, then feeds, then a booking
// read from mail). Among the occurrences given, each linked group draws one:
// a copy on a calendar that is shown before one on a hidden calendar (search
// returns hidden calendars too), then the higher dupOrder, then the lower
// event id. It carries `alsoOn` naming the others. Nothing is hidden whose
// copy isn't given: hide a calendar and its twin elsewhere shows.

import { startMs } from '../lib/dates.js';

/**
 * The event a link names. Links are held by the whole event (occ.dupes name
 * events, a repeating one by its series), and an edited day of a repeating
 * event is served with a row id of its own (eventId) beside its series'
 * (seriesId): it is a day of that copy, never another copy.
 */
export const copyId = (o) => o.seriesId ?? o.eventId;

/**
 * The other copies of one occurrence's event, for the "Also on" line: the
 * whole linked group, not only direct links (A and C may each be linked to
 * B, and a sparse group's hub may be outside what is loaded). One entry per
 * copy, each with the pair to answer "Not the same" on.
 *
 * @param {object} occ
 * @param {Iterable<object>} occs every occurrence loaded
 * @returns {Array<{pairId:number,eventId:number,calendarId:number,groupId:number}>}
 */
export function copiesOf(occ, occs) {
  const all = [...occs];
  const own = copyId(occ);
  const seen = new Map([[own, null]]);
  const groupId = occ.dupes.find((d) => d.groupId != null)?.groupId;
  if (groupId != null) {
    for (const x of all) {
      const id = copyId(x);
      if (seen.has(id) || !x.dupes?.some((d) => d.groupId === groupId)) continue;
      const unlink = occ.dupes.find((d) => d.eventId === id) || x.dupes.find((d) => d.groupId === groupId);
      if (unlink) seen.set(id, { ...unlink, eventId: id, calendarId: x.calendarId });
    }
  }
  const queue = [...occ.dupes];
  while (queue.length) {
    const d = queue.shift();
    if (seen.has(d.eventId)) continue;
    seen.set(d.eventId, d);
    for (const x of all) {
      if (copyId(x) === d.eventId && x.dupes) queue.push(...x.dupes);
    }
  }
  return [...seen.values()].filter(Boolean);
}

function better(a, b, calById) {
  const va = calById.get(a.calendarId)?.visible === false ? 0 : 1;
  const vb = calById.get(b.calendarId)?.visible === false ? 0 : 1;
  if (va !== vb) return va > vb;
  const oa = a.dupOrder ?? 0;
  const ob = b.dupOrder ?? 0;
  if (oa !== ob) return oa > ob;
  return copyId(a) < copyId(b);
}

/**
 * @param {Array} occs occurrences to draw (the views pass only shown calendars; search passes every result)
 * @param {Map<number, object>} calById
 * @returns {Array} the same list with each linked group drawn once
 */
export function collapseDuplicates(occs, calById) {
  if (!occs.some((o) => o.dupes && o.dupes.length)) return occs;
  // The server's graph is intentionally sparse. groupId names the complete
  // connected component, so two visible spokes still collapse when their
  // shared hub is hidden or outside this window.
  const groupOf = (o) => o.dupes && o.dupes.length
    ? (o.dupes.find((d) => d.groupId != null)?.groupId ?? o.eventId)
    : o.eventId;
  const size = new Map();
  for (const o of occs) {
    if (o.dupes && o.dupes.length) size.set(groupOf(o), (size.get(groupOf(o)) || 0) + 1);
  }
  // A series' copies meet at each instant; single events meet once (the
  // server unlinks two single copies once they no longer meet in time).
  const keyOf = (o) => groupOf(o) + '|' + (o.recurring ? startMs(o) : '');
  const best = new Map();
  const members = new Map();
  for (const o of occs) {
    if (!o.dupes || !o.dupes.length || (size.get(groupOf(o)) || 0) < 2) continue;
    const k = keyOf(o);
    (members.get(k) || members.set(k, []).get(k)).push(o);
    const cur = best.get(k);
    if (!cur || better(o, cur, calById)) best.set(k, o);
  }
  const out = [];
  for (const o of occs) {
    const k = o.dupes && o.dupes.length ? keyOf(o) : null;
    const group = k !== null ? members.get(k) : null;
    if (!group || group.length < 2) { out.push(o); continue; }
    if (best.get(k) !== o) continue;
    out.push({
      ...o,
      alsoOn: group.filter((x) => x !== o).map((x) => ({ instanceId: x.instanceId, eventId: x.eventId, calendarId: x.calendarId })),
    });
  }
  return out;
}
