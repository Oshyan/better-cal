// Minimal date helpers. No external date library.
// Day keys are 'YYYY-MM-DD' strings in the user's local timezone.
// Epoch days are integer day counts since 1970-01-01 (local calendar days).
// Week indexes are integers over weeks starting on the configured first day
// (setWeekStart, default Monday); week 0 contains the start-of-week nearest
// before 1970-01-01.

const DAY_MS = 86400000;

export function pad(n, w = 2) {
  return String(n).padStart(w, '0');
}

// The last day of a repeat rule's UNTIL, as a local YYYY-MM-DD. A date-only
// UNTIL is that date; a UTC one ("…T065900Z", what the editor wrote for "ends
// Oct 20" on a device in Los Angeles) is the local date it falls on. Read as
// its UTC date, it came back a day later on every save west of UTC (0.9.14).
// `tz`: the clock the series keeps, when it isn't this device's (0.9.15).
export function untilDayKey(until, tz = null) {
  const v = String(until || '');
  const m = /^(\d{4})(\d{2})(\d{2})(?:T(\d{2})(\d{2})(\d{2})(Z?))?/.exec(v);
  if (!m) return '';
  if (!m[4]) return m[1] + '-' + m[2] + '-' + m[3];
  const d = m[7] === 'Z'
    ? new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +m[6]))
    : new Date(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +m[6]);
  if (tz && m[7] === 'Z') {
    const wall = wallTimeInZone(d, tz);
    if (wall) return wall.slice(0, 10);
  }
  return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
}

// Parse ISO8601 (with or without offset) into a Date. Date() handles offsets.
export function parseISO(s) {
  return new Date(s);
}

// --- an occurrence's instants and days, worked out once ----------------------
// Every view reads an occurrence's start and end instants and its day span
// many times a pass (sorting, bucketing by day, the agenda's cutoff), and each
// read parsed the text again: thousands of parses per scroll frame (#293).
// The answers are kept beside the object, in a WeakMap so a dropped
// occurrence takes its entry with it. An entry is good only for the text it
// was read from: an object whose start, end or all-day flag differs from its
// entry's is read afresh. A timed span also depends on this device's zone
// (which local day an instant falls on), so it is kept with the zone it was
// worked out in and worked out again in any other.
const occTimes = new WeakMap();

function timesOf(occ) {
  let t = occTimes.get(occ);
  if (!t || t.start !== occ.start || t.end !== occ.end || t.allDay !== occ.allDay) {
    t = { start: occ.start, end: occ.end, allDay: occ.allDay, s: null, e: null, span: null, zone: null };
    occTimes.set(occ, t);
  }
  return t;
}

// This device's zone, read once per turn of the event loop: reading it costs
// tens of microseconds, too much for every span read, and a zone can't
// change in the middle of one synchronous pass the app would notice. The
// next turn reads it again, so a zone change (a trip, the clock settings)
// is seen at once, with nothing waiting on a timer.
let zoneSeen = null;
let zoneFresh = false;
export function deviceZone() {
  if (!zoneFresh) {
    zoneSeen = localTz();
    zoneFresh = true;
    queueMicrotask(() => { zoneFresh = false; });
  }
  return zoneSeen;
}

// The [startKey, endKey] span of an occurrence, from `compute` (monthmath.js
// occurrenceDaySpan, the one rule) the first time it is asked for in this
// zone. All-day spans are literal dates and keep in any zone. Frozen: every
// reader shares one answer.
export function cachedDaySpan(occ, compute) {
  const t = timesOf(occ);
  const zone = occ.allDay ? '' : deviceZone();
  if (!t.span || t.zone !== zone) {
    t.span = Object.freeze(compute(occ));
    t.zone = zone;
  }
  return t.span;
}

// Chronological comparator for occurrences. Start strings carry each event's
// OWN timezone offset (an imported UTC-tzid event serializes "+00:00" while
// a local one serializes "-07:00"), so comparing them as strings orders
// 10 AM after 12:30 PM. Always compare instants.
export function startMs(occ) {
  const t = timesOf(occ);
  if (t.s === null) {
    const v = new Date(occ.start).getTime();
    t.s = Number.isNaN(v) ? 0 : v;
  }
  return t.s;
}

export function byStart(a, b) {
  return startMs(a) - startMs(b);
}

// Same rule for the far edge: an occurrence's end carries its own offset too.
export function endMs(occ) {
  const t = timesOf(occ);
  if (t.e === null) {
    const v = new Date(occ.end).getTime();
    t.e = Number.isNaN(v) ? 0 : v;
  }
  return t.e;
}

// Format a Date as ISO8601 with the local timezone offset:
// 2026-07-30T14:30:00-07:00
export function toISOWithOffset(d) {
  const off = -d.getTimezoneOffset();
  const sign = off < 0 ? '-' : '+';
  const abs = Math.abs(off);
  return (
    d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) +
    'T' + pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds()) +
    sign + pad(Math.floor(abs / 60)) + ':' + pad(abs % 60)
  );
}

// --- day keys -------------------------------------------------------------

export function dayKeyOf(d) {
  return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
}

export function dayKeyOfISO(iso) {
  return dayKeyOf(parseISO(iso));
}

// Day key for an occurrence. All-day events are calendar dates (the server
// serializes them as literal dates at +00:00); read the date portion verbatim,
// never through local-timezone conversion, or the date shifts west of UTC.
export function occDayKey(occ) {
  return occ.allDay ? occ.start.slice(0, 10) : dayKeyOfISO(occ.start);
}

export function todayKey() {
  return dayKeyOf(new Date());
}

// 'past' | 'now' | 'future' for an occurrence at the instant nowMs.
// Timed events compare real instants: past once end <= now, active while
// start <= now < end. All-day events are calendar dates (literal date
// serialization, see occDayKey): read the date portions verbatim — never
// timezone-convert — and compare against the local day of nowMs. The all-day
// end date is exclusive, so an event whose end date is today ended yesterday.
export function timeState(occ, nowMs) {
  if (occ.allDay) {
    const today = dayKeyOf(new Date(nowMs));
    const startKey = occ.start.slice(0, 10);
    const endKey = occ.end ? occ.end.slice(0, 10) : addDaysKey(startKey, 1);
    if (endKey <= today) return 'past';
    if (startKey > today) return 'future';
    return 'now';
  }
  const s = parseISO(occ.start).getTime();
  const e = occ.end ? parseISO(occ.end).getTime() : s;
  if (e <= nowMs) return 'past';
  if (s <= nowMs) return 'now';
  return 'future';
}

// Local midnight Date for a day key.
export function dateOfDayKey(key) {
  const [y, m, d] = key.split('-').map(Number);
  return new Date(y, m - 1, d);
}

// The instant of a wall time on a day (minutes past midnight). In the time
// a clock change repeats, a wall time is two instants and new Date takes
// the first: given after (ms), the first at or past it; given before, the
// last at or before it; and if neither fits, after or before itself. A
// resized end at 01:45 landed before its start at 01:30 in the second
// 1 o'clock, and the resize was refused (#185). The second pass is as far
// on as the clock goes back, whatever that is (an hour, half of one, two).
export function wallInstant(dayKey, minutes, { after = null, before = null } = {}) {
  const base = dateOfDayKey(dayKey);
  const t = new Date(base.getFullYear(), base.getMonth(), base.getDate(), 0, minutes).getTime();
  const wall = (ms) => { const d = new Date(ms); return dayKeyOf(d) + ' ' + (d.getHours() * 60 + d.getMinutes()); };
  const back = new Date(t + 4 * 3600000).getTimezoneOffset() - new Date(t).getTimezoneOffset();
  const all = [t, t + back * 60000].filter((ms, i) => (i === 0 || back > 0) && wall(ms) === wall(t));
  if (after != null) return all.find((ms) => ms >= after) ?? Math.max(t, after);
  if (before != null) return [...all].reverse().find((ms) => ms <= before) ?? Math.min(t, before);
  return t;
}

// Absolute wall minutes: a day's epoch day times 1440 plus a minute of that
// day. The time grid's coordinate, and what a typed clock names: a place on
// the clock, not an instant, so across a clock change a difference of them
// is not elapsed time.
export const MINUTES_DAY = 1440;
export function wallMinutes(dayKey, minutes) {
  return epochDayOfKey(dayKey) * MINUTES_DAY + minutes;
}
export function wallMinutesOf(d) {
  return epochDayOfKey(dayKeyOf(d)) * MINUTES_DAY + d.getHours() * 60 + d.getMinutes();
}

// A range of wall clocks in this device's zone, as absolute wall minutes,
// read to instants by the one rule for a typed range (typedInstants calls
// this for this device's zone; decisions.md, "An end typed after a start in
// the skipped hour" and "A clock time the fall change repeats"): the start
// is its clock's instant, a skipped clock the clock plus the gap, a
// repeated clock the pass beside `near` (a move: at or after the instant it
// left when it went forward, at or before when it went back; nothing, as
// typed or drawn: the first); the end is its clock moved by the push the
// gap gave the start, at the first instant at or after the start. A resize
// holds one end (`hold.start` or `hold.end`, an instant in ms): it stays
// exactly that instant and only the other is read, beside it (rebuilt from
// its clock, an end in a repeated hour moved by an hour, #185). An end at
// or before the start on the clocks, or a start pushed onto or past a held
// end, is the start's instant, so every check reads it as backwards.
export function wallRangeInstants(sAbs, eAbs, { near = null, hold = {} } = {}) {
  const at = (abs, hint) => {
    const d = Math.floor(abs / MINUTES_DAY);
    return wallInstant(keyOfEpochDay(d), abs - d * MINUTES_DAY, hint || {});
  };
  if (hold.end != null) return [new Date(at(sAbs, { before: hold.end })), new Date(hold.end)];
  const s = hold.start != null ? hold.start : at(sAbs, near);
  if (eAbs <= sAbs) return [new Date(s), new Date(s)];
  const push = hold.start != null ? 0 : wallMinutesOf(new Date(s)) - sAbs;
  return [new Date(s), new Date(at(eAbs + push, { after: s }))];
}

// Integer calendar-day count since 1970-01-01 for a day key.
// Uses UTC arithmetic on the key parts so DST cannot skew the count.
export function epochDayOfKey(key) {
  const [y, m, d] = key.split('-').map(Number);
  return Math.round(Date.UTC(y, m - 1, d) / DAY_MS);
}

export function keyOfEpochDay(n) {
  const d = new Date(n * DAY_MS);
  return d.getUTCFullYear() + '-' + pad(d.getUTCMonth() + 1) + '-' + pad(d.getUTCDate());
}

export function addDaysKey(key, n) {
  return keyOfEpochDay(epochDayOfKey(key) + n);
}

export function diffDaysKey(a, b) {
  return epochDayOfKey(a) - epochDayOfKey(b);
}

// Total duration of one occurrence, never of a clipped grid segment or a
// recurrence series. All-day dates have an exclusive end and ignore offsets;
// timed events measure elapsed time, including DST and timezone changes.
// Short events and synthetic groups have no multi-day duration decoration.
export function eventDuration(occ) {
  if (!occ || occ.isGroup || !occ.start || !occ.end) return null;
  let seconds;
  if (occ.allDay) {
    const startKey = occ.start.slice(0, 10);
    const endKey = occ.end.slice(0, 10);
    const validKey = (key) => /^\d{4}-\d{2}-\d{2}$/.test(key)
      && Number.isFinite(epochDayOfKey(key))
      && keyOfEpochDay(epochDayOfKey(key)) === key;
    if (!validKey(startKey) || !validKey(endKey)) return null;
    const days = diffDaysKey(endKey, startKey);
    if (days < 2) return null;
    seconds = days * 86400;
  } else {
    seconds = (parseISO(occ.end) - parseISO(occ.start)) / 1000;
    if (!Number.isFinite(seconds) || seconds < 86400) return null;
  }

  const days = Math.floor(seconds / 86400);
  let rest = seconds % 86400;
  const parts = [[days, 'd', 'day']];
  for (const [size, short, word] of [[3600, 'h', 'hour'], [60, 'm', 'minute'], [1, 's', 'second']]) {
    const n = size === 1 ? Number(rest.toFixed(3)) : Math.floor(rest / size);
    if (n) parts.push([n, short, word]);
    rest %= size;
  }
  // Month shorthand deliberately wins over 4w at 28 days. Other spans only
  // use weeks when exact; no rounding, decimals, or mixed weeks and days.
  const compact = seconds % 86400 === 0
    ? (days >= 28 && days <= 31 ? '1mo' : days % 7 === 0 ? `${days / 7}w` : `${days}d`)
    : parts.map(([n, short]) => `${n}${short}`).join(' ');
  const exact = parts.map(([n, , word]) => `${n} ${word}${n === 1 ? '' : 's'}`).join(', ');
  return { compact, exact };
}

// Add days to a Date preserving wall-clock time (DST-safe for calendar moves).
export function addDaysDate(d, n) {
  const r = new Date(d);
  r.setDate(r.getDate() + n);
  return r;
}

export function addMinutesDate(d, n) {
  return new Date(d.getTime() + n * 60000);
}

// --- weeks (configurable start day) ---------------------------------------

// 1970-01-01 was a Thursday; the Monday of that week is 1969-12-29 (epoch
// day -3) and the Sunday is 1969-12-28 (epoch day -4). weekAnchor is that
// negated offset, so all week math pivots on one number. Settings thread it
// in at boot via setWeekStart; the default matches the historical behavior.
let weekAnchor = 3; // 3 = Monday start, 4 = Sunday start

export function setWeekStart(ws) {
  weekAnchor = ws === 'sun' ? 4 : 3;
}

export function getWeekStart() {
  return weekAnchor === 4 ? 'sun' : 'mon';
}

export function weekIndexOfEpochDay(ed) {
  return Math.floor((ed + weekAnchor) / 7);
}

export function weekIndexOfKey(key) {
  return weekIndexOfEpochDay(epochDayOfKey(key));
}

// First epoch day (configured start day) of a week index.
export function firstEpochDayOfWeek(wi) {
  return wi * 7 - weekAnchor;
}

export function dayKeysOfWeek(wi) {
  const first = firstEpochDayOfWeek(wi);
  const out = [];
  for (let i = 0; i < 7; i++) out.push(keyOfEpochDay(first + i));
  return out;
}

export function startOfWeekKey(key) {
  return keyOfEpochDay(firstEpochDayOfWeek(weekIndexOfKey(key)));
}

// --- formatting via Intl --------------------------------------------------

// Time formatters honor the 12/24-hour setting (setTimeFormat, from user
// settings at boot); everything else follows the locale.
let timeFmt = new Intl.DateTimeFormat(undefined, { hour: 'numeric', minute: '2-digit' });
let timeShortFmt = new Intl.DateTimeFormat(undefined, { hour: 'numeric' });

let timeFmtSetting = '';
const zoneTimeFmts = new Map();
function tfOpts(tf) {
  return tf === '24' ? { hour12: false } : tf === '12' ? { hour12: true } : {};
}

export function setTimeFormat(tf) {
  timeFmtSetting = tf;
  zoneTimeFmts.clear();
  const opts = tfOpts(tf);
  timeFmt = new Intl.DateTimeFormat(undefined, { hour: 'numeric', minute: '2-digit', ...opts });
  timeShortFmt = new Intl.DateTimeFormat(undefined, { hour: 'numeric', ...opts });
}

const monthYearFmt = new Intl.DateTimeFormat(undefined, { month: 'long', year: 'numeric' });
const monthShortFmt = new Intl.DateTimeFormat(undefined, { month: 'short' });
const weekdayShortFmt = new Intl.DateTimeFormat(undefined, { weekday: 'short' });
const dayLongFmt = new Intl.DateTimeFormat(undefined, { weekday: 'long', month: 'long', day: 'numeric' });
const dayMedFmt = new Intl.DateTimeFormat(undefined, { weekday: 'short', month: 'short', day: 'numeric' });
const dateShortFmt = new Intl.DateTimeFormat(undefined, { month: 'short', day: 'numeric' });
const dateFullFmt = new Intl.DateTimeFormat(undefined, { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' });
const dayMedYearFmt = new Intl.DateTimeFormat(undefined, { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' });
const dateShortYearFmt = new Intl.DateTimeFormat(undefined, { month: 'short', day: 'numeric', year: 'numeric' });

export function fmtTime(d) { return timeFmt.format(d).replace(/\s/g, ' '); }
// A clock formatter for a zone, in the user's time format, or null when the
// browser can't read the zone's name.
function zoneTimeFmt(tz) {
  let f = zoneTimeFmts.get(tz);
  if (!f) {
    try {
      f = new Intl.DateTimeFormat(undefined, { hour: 'numeric', minute: '2-digit', timeZone: tz, ...tfOpts(timeFmtSetting) });
    } catch {
      return null;
    }
    zoneTimeFmts.set(tz, f);
  }
  return f;
}
/** The clock time in a given zone (the user's time format), or the local time when the zone is unknown. */
export function fmtTimeIn(d, tz) {
  const f = tz ? zoneTimeFmt(tz) : null;
  return f ? f.format(d).replace(/\s/g, ' ') : fmtTime(d);
}
/**
 * The clock time in a given zone, or null when there is no zone or the
 * browser can't read it: never another zone's clock in its place. For a
 * clock said with its zone's name, where the device's clock would be wrong.
 */
export function fmtTimeInZone(d, tz) {
  const f = tz ? zoneTimeFmt(tz) : null;
  return f ? f.format(d).replace(/\s/g, ' ') : null;
}

/** "PDT", "BST", "CET"; "UTC-7" where the browser has no name for the zone at that instant. */
export function tzAbbrev(tz, at = new Date()) {
  try {
    const p = new Intl.DateTimeFormat('en-US', { timeZone: tz, timeZoneName: 'short' }).formatToParts(at).find((x) => x.type === 'timeZoneName');
    return p ? p.value.replace(/^GMT([+-])/, 'UTC$1') : '';
  } catch {
    return '';
  }
}
export function fmtHour(d) { return timeShortFmt.format(d); }
export function fmtMonthYear(d) { return monthYearFmt.format(d); }
export function fmtMonthShort(d) { return monthShortFmt.format(d); }
export function fmtWeekdayShort(d) { return weekdayShortFmt.format(d); }
export function fmtDayLong(d) { return dayLongFmt.format(d); }
export function fmtDayMedium(d) { return dayMedFmt.format(d); }
export function fmtDateShort(d) { return dateShortFmt.format(d); }
export function fmtDateFull(d) { return dateFullFmt.format(d); }
export function fmtDateShortYear(d) { return dateShortYearFmt.format(d); }

export function localTz() {
  return Intl.DateTimeFormat().resolvedOptions().timeZone;
}

// --- Home zone vs this device's zone ----------------------------------------
// The screen always follows the device. settings.tz is the owner's HOME zone,
// which the server uses where there is no device to ask: the clock all-day
// reminders fire on, and the zone of events created for them by email ingest,
// plugins and API calls. The two differ whenever the owner travels.

// Minutes east of UTC for an IANA zone at an instant; null for an unknown zone.
export function tzOffsetMinutes(tz, at = new Date()) {
  try {
    const name = new Intl.DateTimeFormat('en-US', { timeZone: tz, timeZoneName: 'longOffset' })
      .formatToParts(at).find((p) => p.type === 'timeZoneName').value; // "GMT-07:00", or "GMT" for UTC
    const m = /GMT([+-])(\d{1,2})(?::?(\d{2}))?/.exec(name);
    if (!m) return 0;
    return (m[1] === '-' ? -1 : 1) * (Number(m[2]) * 60 + Number(m[3] || 0));
  } catch {
    return null;
  }
}

// "UTC-7", "UTC+5:30", "UTC".
export function tzOffsetLabel(tz, at = new Date()) {
  const off = tzOffsetMinutes(tz, at);
  if (off == null) return '';
  if (off === 0) return 'UTC';
  const abs = Math.abs(off);
  return 'UTC' + (off < 0 ? '-' : '+') + Math.floor(abs / 60) + (abs % 60 ? ':' + pad(abs % 60) : '');
}

// "America/Los_Angeles" -> "Los Angeles". The city is what people recognize.
export function tzCity(tz) {
  return String(tz || '').split('/').pop().replace(/_/g, ' ');
}

// [[zone, "America/Los Angeles (UTC-7)"], ...] for a zone <select>: every zone
// the browser knows plus any passed in (a stored zone an older browser lacks).
// Built once per session: each label costs an Intl formatter and there are
// about 420 zones, so callers should not build this per render.
let zoneOptionCache = null;
export function zoneOptions(extra = []) {
  if (!zoneOptionCache) {
    let all = [];
    try { all = Intl.supportedValuesOf('timeZone'); } catch { /* older browser: only the extras */ }
    const now = new Date();
    zoneOptionCache = new Map([...new Set(['UTC', ...all])].map((z) => [z, z.replace(/_/g, ' ') + ' (' + tzOffsetLabel(z, now) + ')']));
  }
  for (const z of extra) {
    if (z && !zoneOptionCache.has(z)) zoneOptionCache.set(z, z.replace(/_/g, ' ') + ' (' + tzOffsetLabel(z) + ')');
  }
  return [...zoneOptionCache.entries()].sort((a, b) => a[0].localeCompare(b[0]));
}

// --- wall-clock time in a named zone -----------------------------------------
// A datetime-local value ("2026-06-02T15:00") is a wall-clock reading with no
// zone. These two say which instant it is when read in a given IANA zone, and
// the reverse, so the editor can take "3 PM New York" on a laptop in London.

// The instant at which the clock in `tz` reads the given wall time.
export function instantFromWallTime(value, tz) {
  const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(String(value || ''));
  if (!m) return new Date(NaN);
  const asUtc = Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]);
  if (tzOffsetMinutes(tz, new Date(asUtc)) == null) return new Date(NaN);
  // Every offset the zone has within half a day either side gives a
  // candidate; the ones whose clock really reads this wall time are valid.
  // Two are valid in the hour repeated when clocks go back: the earlier one,
  // as RFC 5545 and Temporal take it (0.9.15; this used to depend on which
  // was found first). None is valid in a DST gap: then the offset from before
  // the gap applies, which lands an hour later, as every calendar does
  // (2:30 AM on spring-forward night becomes 3:30).
  const before = tzOffsetMinutes(tz, new Date(asUtc - 43200000));
  const offsets = new Set([before, tzOffsetMinutes(tz, new Date(asUtc)), tzOffsetMinutes(tz, new Date(asUtc + 43200000))]);
  const valid = [...offsets].filter((o) => o != null)
    .map((o) => asUtc - o * 60000)
    .filter((c) => tzOffsetMinutes(tz, new Date(c)) === (asUtc - c) / 60000);
  return new Date(valid.length ? Math.min(...valid) : asUtc - before * 60000);
}

// The same clock time `days` days later (or earlier) in `tz`: a 9:00 event in
// London moved a week stays 9:00 in London whatever this device's zone and
// whichever DST changes fall between (0.9.15).
export function addDaysInZone(date, days, tz) {
  const wall = wallTimeInZone(date, tz);
  const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}:\d{2})/.exec(wall);
  if (!m) return addDaysDate(date, days);
  const d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3] + days));
  return instantFromWallTime(d.getUTCFullYear() + '-' + pad(d.getUTCMonth() + 1) + '-' + pad(d.getUTCDate()) + 'T' + m[4], tz);
}

// The reverse: a datetime-local value for what the clock in `tz` reads at `date`.
export function wallTimeInZone(date, tz) {
  const off = tzOffsetMinutes(tz, date);
  if (off == null || isNaN(date)) return '';
  const d = new Date(date.getTime() + off * 60000);
  return d.getUTCFullYear() + '-' + pad(d.getUTCMonth() + 1) + '-' + pad(d.getUTCDate()) +
    'T' + pad(d.getUTCHours()) + ':' + pad(d.getUTCMinutes());
}

// A typed range's two instants, by the server's one rule (api-contract.md,
// `typed`; decisions.md, "An end typed after a start in the skipped hour"):
// the start is its clock's instant (a skipped clock the clock plus the gap),
// and the end is its clock's instant after the push the gap gave the start,
// so 02:30 to 03:30 on a spring change day is 03:30 to 04:30, an hour, where
// reading the end alone would put both on one instant. A start that exists
// has no push. An end at or before the start on the clocks is the start's
// own instant, so every check reads it as backwards. `tz` null is this
// device's zone; the values are 'YYYY-MM-DDTHH:MM' wall clocks. In this
// device's zone the reading is wallRangeInstants, the time grid's, so a
// typed range and a drawn one are read alike.
export function typedInstants(startWall, endWall, tz) {
  const parts = (w) => /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(String(w || ''));
  if (!tz) {
    const abs = (w) => { const m = parts(w); return m ? wallMinutes(m[1] + '-' + m[2] + '-' + m[3], +m[4] * 60 + +m[5]) : NaN; };
    const sa = abs(startWall);
    const ea = abs(endWall);
    if (isNaN(sa) || isNaN(ea)) return [fromInputValue(startWall), new Date(NaN)];
    return wallRangeInstants(sa, ea);
  }
  const at = (w) => instantFromWallTime(w, tz);
  const asUtc = (w) => { const m = parts(w); return m ? Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]) : NaN; };
  const s = at(startWall);
  const ts = asUtc(startWall);
  const te = asUtc(endWall);
  if (isNaN(s) || isNaN(ts) || isNaN(te)) return [s, new Date(NaN)];
  if (te <= ts) return [s, new Date(s.getTime())];
  const push = asUtc(wallTimeInZone(s, tz)) - ts;
  const e = new Date(te + push);
  return [s, at(e.getUTCFullYear() + '-' + pad(e.getUTCMonth() + 1) + '-' + pad(e.getUTCDate()) + 'T' + pad(e.getUTCHours()) + ':' + pad(e.getUTCMinutes()))];
}

/**
 * The zone an occurrence's served times keep their clock in, when that is
 * not this device's clock: its own zone. Null when its times are on this
 * device's clock: an event with the same clock time in any zone (#167; the
 * API's `floating`, whose times are served on the device's clock whatever
 * `tzid` it carries), an all-day event (dates), an unknown zone (UTC, what
 * imports write), or a zone that keeps this device's clock (around `at`,
 * the moment it is read for; now by default). The one reading
 * of which clock an event's times are on: what is shown (zoneNote) and how
 * a move by days keeps its time (shiftOccurrenceDays) both go by it.
 */
export function ownClock(occ, at = new Date()) {
  if (!occ || occ.allDay || occ.floating || !occ.tzid || occ.tzid === 'UTC' || sameClock(occ.tzid, localTz(), at)) return null;
  return occ.tzid;
}

// "Thu, Jun 4, 3:00 PM to 4:00 PM in New York" for a timed event whose own zone
// keeps a different clock from this device; '' otherwise. UTC is what imports
// write when the zone is unknown, so it is never announced as a place. A
// floating event (#167) has no zone: its times are already this device's
// clock, and where a zone would show it says "local" ("7:00 AM to 8:00 AM local").
export function zoneNote(occ) {
  if (occ && !occ.allDay && occ.floating) {
    const s = new Date(occ.start);
    const e = new Date(occ.end || occ.start);
    if (isNaN(s)) return '';
    // The day is on the line it sits beside; only the clock is said again.
    const times = isNaN(e) || e.getTime() === s.getTime() ? fmtTime(s)
      : dayKeyOf(s) === dayKeyOf(e) ? fmtTime(s) + ' to ' + fmtTime(e) : fmtRange(s, e, false);
    return times + ' local';
  }
  const tz = ownClock(occ);
  if (!tz) return '';
  // Reuse the local formatters (and the 12/24-hour setting they follow) by
  // shifting the instant so that the device's clock reads what the zone's does.
  const inZone = (iso) => {
    const d = new Date(iso);
    const off = tzOffsetMinutes(tz, d);
    return off == null || isNaN(d) ? null : new Date(d.getTime() + (off + d.getTimezoneOffset()) * 60000);
  };
  const s = inZone(occ.start);
  const e = inZone(occ.end);
  return s && e ? fmtRange(s, e, false) + ' in ' + tzCity(tz) : '';
}

// Do two zones keep the same clock? Names alone over-report: a browser in
// Tijuana says so, and is on Los Angeles time all year. (Vancouver was too,
// until British Columbia moved to permanent UTC-7 from November 2026.) Compared
// now and half a year on, so zones that agree only until a DST change differ.
export function sameClock(a, b, at = new Date()) {
  if (!a || !b || a === b) return true;
  const later = new Date(at.getTime() + 182 * 86400000);
  const oa = [tzOffsetMinutes(a, at), tzOffsetMinutes(a, later)];
  const ob = [tzOffsetMinutes(b, at), tzOffsetMinutes(b, later)];
  if (oa.includes(null) || ob.includes(null)) return true; // unknown zone: nothing useful to say
  return oa[0] === ob[0] && oa[1] === ob[1];
}

// Range like "7:00 - 8:30 PM" or "Jul 3 - Jul 5" for the popover.
export function fmtRange(start, end, allDay, now = new Date()) {
  return fmtRangeParts(start, end, allDay, now).map((p) => p.text).join('');
}

// An event in another year than this one says which, in every date it shows:
// a 2011 event read as this October's (one imported from an old calendar,
// opened from Activity, said "Sat, Oct 8" and nothing else).
export function otherYear(start, end, allDay, now = new Date()) {
  const last = allDay ? new Date(end.getTime() - 1) : end;
  const y = now.getFullYear();
  return start.getFullYear() !== y || last.getFullYear() !== y;
}

// fmtRange as pieces, the year marked, so a view can make it stand out.
// [{text, year?: true}]
export function fmtRangeParts(start, end, allDay, now = new Date()) {
  const withYear = otherYear(start, end, allDay, now);
  const out = [];
  const put = (fmt, d) => {
    for (const p of fmt.formatToParts(d)) {
      const last = out[out.length - 1];
      if (p.type === 'year') out.push({ text: p.value, year: true });
      else if (last && !last.year) last.text += p.value;
      else out.push({ text: p.value });
    }
  };
  const text = (t) => {
    const last = out[out.length - 1];
    if (last && !last.year) last.text += t; else out.push({ text: t });
  };
  const day = withYear ? dayMedYearFmt : dayMedFmt;
  const short = withYear ? dateShortYearFmt : dateShortFmt;
  const sk = dayKeyOf(start);
  const ek = dayKeyOf(end);
  if (allDay) {
    const lastKey = dayKeyOf(new Date(end.getTime() - 1));
    if (sk === lastKey) { put(dateFullFmt, start); return out; }
    put(short, start); text(' to '); put(short, dateOfDayKey(lastKey));
    return out;
  }
  // A moment (a tide, a sunset) has one time, not "3:35 PM to 3:35 PM".
  if (start.getTime() === end.getTime()) { put(day, start); text(', ' + fmtTime(start)); return out; }
  if (sk === ek) { put(day, start); text(', ' + fmtTime(start) + ' to ' + fmtTime(end)); return out; }
  put(day, start); text(' ' + fmtTime(start) + ' to '); put(day, end); text(' ' + fmtTime(end));
  return out;
}

// datetime-local input value (no offset), local time.
export function toInputValue(d) {
  return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) +
    'T' + pad(d.getHours()) + ':' + pad(d.getMinutes());
}

export function fromInputValue(v) {
  return new Date(v);
}

// All-day events are stored with an exclusive end: Sep 12 to Sep 27 is
// start 09-12, end 09-28. People mean the last day, so date fields show
// that (#34: the editors used to show "09/28/2026, 12:00 AM").
//
// From the editors' datetime-local values (exclusive end) to the two date
// fields (inclusive end, never before the start).
export function allDayFields(startInput, endInput) {
  const start = String(startInput || '').slice(0, 10);
  let end = String(endInput || '').slice(0, 10);
  if (/^\d{4}-\d{2}-\d{2}$/.test(end)) {
    // An end at midnight is exclusive: the last day is the one before. An end
    // later in a day (a timed event just switched to all-day) is its own day.
    const t = String(endInput).slice(11, 16);
    if (!t || t === '00:00') end = addDaysKey(end, -1);
  }
  if (!/^\d{4}-\d{2}-\d{2}$/.test(end) || end < start) end = start;
  return { start, end };
}

// And back: two date fields (inclusive end) to datetime-local values at local
// midnight with the exclusive end the server stores.
export function allDayInputs(startKey, lastKey) {
  const last = lastKey && lastKey >= startKey ? lastKey : startKey;
  return { start: startKey + 'T00:00', end: addDaysKey(last, 1) + 'T00:00' };
}

// Snap a Date to the nearest `mins` minutes.
export function snapDate(d, mins) {
  const ms = mins * 60000;
  return new Date(Math.round(d.getTime() / ms) * ms);
}
