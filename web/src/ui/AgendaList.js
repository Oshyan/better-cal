// AgendaList: day-grouped agenda with windowed rendering.
// Windowing is by day group: only groups intersecting the scroll viewport
// (plus buffer) render their rows; others render fixed-height placeholders,
// which is enough for a few thousand items.
//
// Multi-day treatment (rail concept): buildAgendaGroups synthesizes groups
// for every multi-day occurrence's start and end day, railRanges yields one
// continuous colored bar per span running from the start row's center to the
// end row's center, with its right edge tucked 2px under the flush-left
// boundary pills so bar and pills physically connect (overlapping spans
// shift further left by lane and give up pill contact), and covered day
// headers gain quiet colored title suffixes. All the math lives in agendarails.js; this file
// only renders it. Match-sort flat mode keeps the historical
// single-row-per-occurrence behavior (no rails, no markers).

import { html, useState, useRef, useMemo, useEffect, useLayoutEffect, useCallback } from '../../vendor/index.js';
import {
  parseISO, fmtTime, dateOfDayKey, fmtDayLong, occDayKey, todayKey,
  timeState, addDaysKey, fmtDateShort, dayKeyOf, epochDayOfKey, startMs, endMs, deviceZone,
} from '../lib/dates.js';
import { sortByMatch } from '../lib/rank.js';
import { EventChip, HiddenMark, bandColor } from './EventChip.js';
import { isBand } from '../lib/bands.js';
import { ContextStrip, DayLabel } from './ContextStrip.js';
import { foldedMarks } from '../lib/filtermarks.js';
import { contextByDay, dayLabelsByDay, withoutContext, compactTime } from '../lib/context.js';
import { PHONE_QUERY } from '../lib/breakpoints.js';
import { onOutsidePress } from './outside.js';
import { ThumbIcon, TripBadge, PinIcon, Icon } from './icons.js';
import { EmptyState } from '../app/PageShell.js';
import { gmapsUrl, locationKind } from '../lib/maps.js';
import {
  buildAgendaGroups, railRanges, washRects, spanPixelRanges, dayOfSpanLabel,
  AGENDA_ROW_H as ROW_H, AGENDA_HEAD_H as HEAD_H,
} from './agendarails.js';
import { withAlpha, ink } from '../lib/color.js';

// One compact segmented group per feed row: triage (interested / going /
// hide) plus, past a thin divider, thumbs feedback for the trainable
// ranking (PRD 5.8). Quiet by design: revealed on row hover/focus on
// desktop (space is reserved so rows never shift), always visible on touch,
// and kept visible when a triage state is active.
const TRIAGE_BUTTONS = [
  ['maybe', 'star', 'Maybe'],
  ['planned', 'check', 'Planned'],
  ['hidden', 'close', 'Hide'],
];
const FEEDBACK_BUTTONS = [
  ['up', 'More like this'],
  ['down', 'Less like this'],
];
// Width of one swipe action (compact rows), and the extra gap that sets the
// feedback thumbs apart from the triage actions.
const SWIPE_ACT_W = 52;
const SWIPE_GROUP_GAP = 6;
const AGENDA_ROWS_PER_DAY = 250;
const AGENDA_FLAT_CHUNK = 250;
const AGENDA_WASHES_MAX = 100;

function TriageCluster({ occ, onSetAttendance, onFeedback }) {
  // A triage state or a thumb already given keeps the cluster showing.
  const hasOn = TRIAGE_BUTTONS.some(([value]) => occ.relationship === value) || !!(onFeedback && occ.feedback);
  return html`<span
    class="bc-triage bc-agenda-triage${hasOn ? ' has-on' : ''}"
    role="group" aria-label="Triage and feedback"
  >
    ${TRIAGE_BUTTONS.map(([value, iconName, label]) => html`<button
      key=${value} type="button"
      class="bc-triage-btn${occ.relationship === value ? ' is-on' : ''}"
      title=${label} aria-label=${label} aria-pressed=${occ.relationship === value}
      onClick=${(e) => { e.stopPropagation(); onSetAttendance(occ, value); }}
    ><${Icon} name=${iconName} size=${12} /></button>`)}
    ${onFeedback && html`<span class="bc-triage-sep" aria-hidden="true"></span>`}
    ${onFeedback && FEEDBACK_BUTTONS.map(([value, label]) => html`<button
      key=${value} type="button" class=${'bc-triage-btn bc-triage-thumb' + (occ.feedback === value ? ' is-on' : '')}
      title=${label} aria-label=${label} aria-pressed=${occ.feedback === value} disabled=${occ.feedback === value}
      onClick=${(e) => { e.stopPropagation(); onFeedback(occ, value); }}
    ><${ThumbIcon} dir=${value} size=${12} /></button>`)}
  </span>`;
}

function fmtDayShort(occ) {
  return dateOfDayKey(occDayKey(occ)).toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
}

// A location that is really a link (Zoom, Meet, any URL) becomes one; a real
// place gets a maps link. Either way it is clickable from the agenda instead
// of a string you have to copy out by hand.
// compact: a link shows only its site ("zoom.us"): a meeting path is noise
// in a narrow column, and the full link is on the event card.
// What the location is comes from the one reading every surface uses
// (locationKind): text that names no place is shown as words, no pin.
function AgendaLocation({ occ, compact = false }) {
  const location = occ.location;
  const kind = locationKind(occ);
  if (kind === 'later') {
    return html`<span class="bc-agenda-loc is-pending" title=${location}><${Icon} name="lock" size=${11} />${compact ? 'RSVP' : 'After RSVP'}</span>`;
  }
  if (kind === 'text') {
    return html`<span class="bc-agenda-loc" title=${location}>${location}</span>`;
  }
  const url = kind === 'link' ? (/^https?:\/\//i.test(location.trim()) ? location.trim() : 'https://' + location.trim()) : null;
  const lat = occ.locationLat;
  const lng = occ.locationLng;
  const stop = (e) => e.stopPropagation();
  if (url) {
    let label = url;
    try {
      const u = new URL(url);
      const host = u.hostname.replace(/^www\./, '');
      label = compact ? host.split('.').slice(-2).join('.') : host + (u.pathname !== '/' ? u.pathname : '');
    } catch { /* keep the raw string */ }
    return html`<a
      class="bc-agenda-loc bc-agenda-loclink" href=${url}
      target="_blank" rel="noopener noreferrer" title=${url} onClick=${stop}
    ><${Icon} name="video" size=${11} />${label}</a>`;
  }
  return html`<a
    class="bc-agenda-loc bc-agenda-loclink" href=${gmapsUrl(location, lat, lng)}
    target="_blank" rel="noopener noreferrer" title=${'Open in Google Maps: ' + location} onClick=${stop}
  ><${PinIcon} size=${11} />${location}</a>`;
}

// Month boundaries in the scroll: "August 2026" as a full-width rule.
function monthLabelOf(dayKey) {
  return dateOfDayKey(dayKey).toLocaleDateString(undefined, { month: 'long', year: 'numeric' });
}

// A folded run's dates: "Thu, Oct 22", with the weekday so the skipped days
// read as days of the week, not only numbers.
const gapDayFmt = new Intl.DateTimeFormat(undefined, { weekday: 'short', month: 'short', day: 'numeric' });
// A stretch not loaded can run for years, so it names them.
const gapYearFmt = new Intl.DateTimeFormat(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
function gapRange(g) {
  const fmt = g.unloaded ? gapYearFmt : gapDayFmt;
  const a = fmt.format(dateOfDayKey(g.dayKey));
  return g.gapTo === g.dayKey ? a : a + ' to ' + fmt.format(dateOfDayKey(g.gapTo));
}

function calColorOf(calendars, occ) {
  // Away times and plugin bands have their own colors (EventChip bandColor).
  // Through ink(): rails and outlines are thin, and a dark calendar color
  // faded into the dark theme's ground (#184).
  if (isBand(occ)) return ink(bandColor(occ, calendars[occ.calendarId]));
  return ink((calendars[occ.calendarId] && calendars[occ.calendarId].color) || '#888');
}

// The agenda's occurrences: those in the loaded stretch it reads (held,
// {start, end} ms, or null while none is), without the ones ended before
// `cutoff` unless past events are shown, in match order when sorted by
// match. App asks for it on every render, and it renders for every day the
// list's top moves; rebuilt there each time, it gave the list a new array
// and the list rebuilt every day group, rail and wash under the scroll
// (#293). So it is worked out again only when what it is made from changes,
// and when it comes out with the same occurrences in the same order (the
// minute tick moving the cutoff past nothing) the earlier array is kept.
// The device's zone is one of the things it is made from: which day an
// event falls under is read in it, so in another zone the list is a new
// array and everything grouped by day is built again.
let agendaLast = null;
export function agendaOccurrences(all, { held, cutoff, showPast, sort }) {
  const hs = held ? held.start : null;
  const he = held ? held.end : null;
  const zone = deviceZone();
  const last = agendaLast && agendaLast.zone === zone ? agendaLast : null;
  if (last && last.all === all && last.hs === hs && last.he === he && last.showPast === showPast
    && last.sort === sort && (showPast || last.cutoff === cutoff)) return last.out;
  let out = held
    ? all.filter((o) => endMs(o) > hs && startMs(o) < he && (showPast || endMs(o) >= cutoff))
    : [];
  if (sort === 'match') out = sortByMatch(out);
  if (last && last.out.length === out.length && last.out.every((o, i) => o === out[i])) out = last.out;
  agendaLast = { all, hs, he, cutoff, showPast, sort, zone, out };
  return out;
}

// props: sortMode 'time' (default: day-grouped) | 'match' (flat, caller-ordered
// by score); onFeedback(occ, 'up'|'down') optional thumbs intent;
// scrollKey/scrollSeq: anchor day key + a monotonically bumped sequence — each
// new seq scrolls the list to the anchor's day group (nearest following group
// when the exact day has no events).
// gaps: every day appears, runs of empty days folded to one line each (the
// Split view); loaded: the held windows ([{start, end}] ms), so a run never
// fetched reads "not loaded yet" rather than "nothing on". apiRef: receives
// {el, groups, ...} for a caller that links another scroller to this one.
export function AgendaList({ occurrences, calendars, dimSet, nowMs, sortMode, scrollKey, scrollSeq, onOpenEvent, onSetAttendance, onFeedback, onCreateDay, onExpandDay, onRequestWindow, onVisibleMonthChange, emptyLabel, emptyActions = null, gapFrom, hiddenDays, onShowHidden, gaps = false, loaded = null, apiRef, onNearEnd = null, endNote = null }) {
  const scrollRef = useRef(null);
  const [win, setWin] = useState({ top: 0, height: 800 });
  const flat = sortMode === 'match';

  // Phones get a compact layout: one-line rows (start time, then the title at
  // full width, then the place), a one-line day heading, and triage on a
  // swipe instead of a row of buttons. The heights feed the layout math, so
  // the rails and tints line up with the smaller rows.
  const [compact, setCompact] = useState(() => typeof window !== 'undefined' && !!window.matchMedia && window.matchMedia(PHONE_QUERY).matches);
  useEffect(() => {
    const mq = window.matchMedia(PHONE_QUERY);
    const onChange = () => setCompact(mq.matches);
    mq.addEventListener('change', onChange);
    return () => mq.removeEventListener('change', onChange);
  }, []);
  const metrics = useMemo(() => (compact ? { rowH: 30, headH: 32, sepH: 26, gapH: 28 } : {}), [compact]);
  const rowH = metrics.rowH || ROW_H;

  // A span's rail, wash and boundary rows highlight together, whichever one
  // the pointer is over. Done by toggling classes on the matching nodes, NOT
  // through state: hover on a list of this size must not re-render every
  // group (that was visible as scroll jank).
  const linkedRef = useRef([]);
  const setLinked = useCallback((instanceId) => {
    for (const el of linkedRef.current) el.classList.remove('is-linked');
    linkedRef.current = [];
    const root = scrollRef.current;
    if (!root || !instanceId) return;
    const els = root.querySelectorAll(`[data-span="${CSS.escape(instanceId)}"]`);
    for (const el of els) el.classList.add('is-linked');
    linkedRef.current = [...els];
  }, []);

  // The day's context (weather, sunset, tides) rides on its heading: the
  // first thing to read for a day, and never a row in the list.
  const ctxByDay = useMemo(() => contextByDay(occurrences, calendars), [occurrences, calendars]);
  const labelsByDay = useMemo(() => dayLabelsByDay(occurrences, calendars), [occurrences, calendars]);
  const groups = useMemo(() => {
    if (flat) {
      // Match order: bounded virtualized chunks preserve the caller's ranked
      // order without mounting every result merely because one giant group
      // intersects the viewport.
      const rows = occurrences
        .filter((occ) => occ.attendance !== 'hidden')
        .map((occ) => ({ kind: 'normal', occ }));
      const chunks = [];
      for (let i = 0; i < rows.length; i += AGENDA_FLAT_CHUNK) {
        const chunk = rows.slice(i, i + AGENDA_FLAT_CHUNK);
        chunks.push({ dayKey: null, groupKey: `match:${i}`, rows: chunk, top: i * rowH, height: chunk.length * rowH });
      }
      return chunks;
    }
    if (!gaps) return buildAgendaGroups(withoutContext(occurrences), { ...metrics, maxRowsPerDay: AGENDA_ROWS_PER_DAY });
    const heldDays = loaded
      ? loaded.map((r) => [epochDayOfKey(dayKeyOf(new Date(r.start))), epochDayOfKey(dayKeyOf(new Date(r.end - 1)))])
      : null;
    return buildAgendaGroups(withoutContext(occurrences), {
      ...metrics,
      gaps: true,
      loaded: heldDays,
      maxRowsPerDay: AGENDA_ROWS_PER_DAY,
    });
  }, [occurrences, flat, gaps, loaded, metrics, rowH]);

  // Rails and header suffixes only exist in day-grouped mode; match mode
  // reorders rows, so a vertical span would connect unrelated positions.
  const spans = useMemo(() => (flat ? [] : spanPixelRanges(groups, metrics)), [groups, flat, metrics]);
  const rails = useMemo(
    () => (flat ? [] : railRanges(groups, { ...metrics, spans, colorOf: (occ) => calColorOf(calendars, occ) })),
    [groups, spans, flat, calendars, metrics],
  );
  const washes = useMemo(
    () => (flat ? [] : washRects(groups, {
      ...metrics,
      spans,
      maxRects: AGENDA_WASHES_MAX,
      colorOf: (occ) => calColorOf(calendars, occ),
    })),
    [groups, spans, flat, calendars, metrics],
  );

  const totalH = groups.length ? groups[groups.length - 1].top + groups[groups.length - 1].height : 0;

  // Applied navigation sequence; declared here because the restore effect
  // below must not fight a pending explicit navigation.
  const appliedSeqRef = useRef(null);
  // anchored: the list has landed on a navigation target at least once, so
  // its position means something (before that it sits at its very top).
  if (apiRef) {
    apiRef.current = {
      get el() { return scrollRef.current; },
      groups,
      get anchored() { return appliedSeqRef.current != null; },
      // A navigation this list has not landed on yet (its day still loading).
      get pending() { return !!scrollSeq && appliedSeqRef.current !== scrollSeq; },
      // You scrolled the list yourself: that outranks a navigation still
      // waiting for its day, which is then dropped where it stands.
      cancelPending() { appliedSeqRef.current = scrollSeq; },
    };
  }

  // Where the user is IN TIME, not in pixels: the day at the top of the
  // viewport plus how far into it they are. Toggling "show past" rebuilds the
  // group list with a year of earlier days prepended (or removed), so every
  // group's top moves by thousands of pixels — holding scrollTop across that
  // landed the reader in August 2025 one way and November 2026 the other.
  const topPosRef = useRef(null);
  const groupsRef = useRef(groups);
  groupsRef.current = groups;
  const noteTopPos = useCallback(() => {
    const el = scrollRef.current;
    const gs = groupsRef.current;
    if (!el || !gs.length || gs[0].dayKey === null) return;
    let g = gs[0];
    for (const cur of gs) { if (cur.top <= el.scrollTop) g = cur; else break; }
    topPosRef.current = { dayKey: g.dayKey, within: el.scrollTop - g.top };
  }, []);

  // Swipe triage (compact): the row whose actions are showing, if any.
  const [swiped, setSwiped] = useState(null);
  const swipedRef = useRef(null);
  swipedRef.current = swiped;
  const swipe = useRef(null);
  useEffect(() => {
    if (!swiped) return undefined;
    return onOutsidePress(
      (t) => !!(t.closest && t.closest(`[data-swipe="${CSS.escape(swiped)}"]`)),
      () => setSwiped(null),
    );
  }, [swiped]);

  // Drag a row left to uncover its actions; let go past half of them and
  // they stay open, otherwise the row slides back. Only a mostly-sideways
  // drag counts: a vertical one is the list scrolling.
  const swipeHandlers = (key, width) => ({
    onTouchStart: (e) => {
      const t = e.touches[0];
      const row = e.currentTarget;
      swipe.current = {
        key, x: t.clientX, y: t.clientY, dx: 0, on: false,
        inner: row.querySelector('.bc-agenda-rowin'), acts: row.querySelector('.bc-agenda-acts'),
        w: width, open: swipedRef.current === key,
      };
    },
    onTouchMove: (e) => {
      const s = swipe.current;
      if (!s || s.key !== key || !s.inner) return;
      const t = e.touches[0];
      const dx = t.clientX - s.x;
      const dy = t.clientY - s.y;
      if (!s.on) {
        if (Math.abs(dx) < 8 && Math.abs(dy) < 8) return;
        if (Math.abs(dx) < Math.abs(dy) * 1.3) { swipe.current = null; return; }
        s.on = true;
        s.inner.style.transition = 'none';
        if (s.acts) s.acts.style.transition = 'none';
      }
      if (e.cancelable) e.preventDefault();
      s.dx = Math.max(-s.w, Math.min(0, (s.open ? -s.w : 0) + dx));
      s.inner.style.transform = `translateX(${s.dx}px)`;
      if (s.acts) { s.acts.style.width = `${-s.dx}px`; s.acts.style.visibility = 'visible'; }
    },
    onTouchEnd: () => {
      const s = swipe.current;
      swipe.current = null;
      if (!s || !s.on) return;
      s.inner.style.transition = '';
      s.inner.style.transform = '';
      if (s.acts) { s.acts.style.transition = ''; s.acts.style.width = ''; s.acts.style.visibility = ''; }
      setSwiped(s.dx < -s.w / 2 ? key : null);
    },
  });

  // What a scroll changes: the window drawn, the day reported up, the end
  // asked for. Run at once where the list itself moves (a navigation, a new
  // set of groups), and from a scroll event at most once a frame: a fling
  // fires several scroll events a frame on some phones, and each one
  // re-rendered the list (#293).
  const onScroll = useCallback(() => {
    const el = scrollRef.current;
    if (!el) return;
    if (swipedRef.current) setSwiped(null);
    noteTopPos();
    reportTopRef.current();
    setWin((prev) => {
      const next = { top: el.scrollTop, height: el.clientHeight };
      return Math.abs(prev.top - next.top) > 200 || prev.height !== next.height ? next : prev;
    });
    // Within two screens of the end: ask for more (App loads the next stretch).
    if (onNearEndRef.current && el.scrollTop + el.clientHeight * 3 > el.scrollHeight) onNearEndRef.current();
  }, [noteTopPos]);
  const frameRef = useRef(0);
  const onScrollEvent = useCallback(() => {
    // Where you are in time is noted with every event, not a frame later: a
    // set of groups landing in between restores to it.
    noteTopPos();
    if (frameRef.current) return;
    frameRef.current = requestAnimationFrame(() => { frameRef.current = 0; onScroll(); });
  }, [noteTopPos, onScroll]);
  useEffect(() => () => { if (frameRef.current) cancelAnimationFrame(frameRef.current); }, []);
  const reportTopRef = useRef(() => {});
  const onNearEndRef = useRef(onNearEnd);
  onNearEndRef.current = onNearEnd;
  // A list too short to scroll asks again whenever a load lands (the end
  // note changes), until it fills the screen or App's two-year limit.
  useEffect(() => {
    const el = scrollRef.current;
    if (el && onNearEndRef.current && el.scrollTop + el.clientHeight * 3 > el.scrollHeight) onNearEndRef.current();
  }, [endNote, groups.length]);

  useEffect(() => { onScroll(); }, [groups.length, onScroll]);

  // Restore that day after the group set changes. When nothing shifted, the
  // recomputed offset equals the current scrollTop, so the common case (the
  // minute tick rebuilding groups) moves nothing at all.
  useLayoutEffect(() => {
    const el = scrollRef.current;
    const pos = topPosRef.current;
    if (!el || flat || !pos || groups.length === 0) return;
    if (appliedSeqRef.current !== scrollSeq) return; // an explicit navigation owns this pass
    const g = groups.find((x) => (x.gapTo || x.dayKey) >= pos.dayKey) || groups[groups.length - 1];
    const want = Math.max(0, g.top + (g.dayKey === pos.dayKey ? pos.within : 0));
    if (Math.abs(el.scrollTop - want) > 1) el.scrollTop = want;
  }, [groups]); // eslint-disable-line

  // Anchor-aware scroll: apply each scrollSeq once, retrying as groups fill in
  // (the window load is async) but never re-yanking after it has applied.
  // With gaps (Split) the list covers every loaded day, so it lands exactly
  // when the target day's window has arrived, and not before: landing on the
  // nearest loaded day instead would leave the list, and the weeks that
  // follow it, somewhere else entirely. No timer: if the load fails, the
  // failure note shows and the retry that follows brings the day in.
  useEffect(() => {
    if (flat || !scrollSeq || !scrollKey) return;
    if (appliedSeqRef.current === scrollSeq) return;
    const el = scrollRef.current;
    if (!el || groups.length === 0) return;
    const holds = (g) => !g.unloaded && g.dayKey <= scrollKey && scrollKey <= (g.gapTo || g.dayKey);
    if (gaps && !groups.some(holds)) return;
    // A day inside a folded run lands on its own place along that run's line,
    // so the day read off the list (and outlined in Split's weeks) is that
    // day, not the run's first.
    const target = groups.find((g) => (g.gapTo || g.dayKey) >= scrollKey) || groups[groups.length - 1];
    let into = 0;
    if (target.gap && target.gapTo !== target.dayKey && scrollKey > target.dayKey) {
      const days = epochDayOfKey(target.gapTo) - epochDayOfKey(target.dayKey) + 1;
      into = Math.round(((epochDayOfKey(scrollKey) - epochDayOfKey(target.dayKey)) / days) * target.height);
    }
    el.scrollTop = target.top + into;
    appliedSeqRef.current = scrollSeq;
    // Reported again even where it didn't move: the move's anchor may be
    // among the days already on screen (App.js keeps the label then).
    reportedRef.current = null;
    onScroll();
  }, [scrollSeq, scrollKey, groups, flat, onScroll, gaps]);

  const openDetail = useCallback((instanceId) => (e) => {
    e.stopPropagation();
    if (onOpenEvent) onOpenEvent(instanceId, e.currentTarget.getBoundingClientRect(), { detail: true });
  }, [onOpenEvent]);

  const tKey = todayKey();
  const buffer = 600;
  const visStart = win.top - buffer;
  const visEnd = win.top + win.height + buffer;
  // A day's section (its heading, a month's band) is drawn two screens
  // either side, wider than its rows: a fling faster than the rows' buffer
  // still shows the days going by, and the stretch's other days, hundreds
  // of them, are not drawn at all (#293). The spacer keeps the full height.
  const headBuffer = Math.max(1200, 2 * win.height);
  const headStart = win.top - headBuffer;
  const headEnd = win.top + win.height + headBuffer;

  // The month at the top of the viewport: drives the sticky header (the only
  // place the YEAR appears in this view) and is reported upward so the
  // mini-month follows an agenda scroll like it does every other view.
  //
  // Reported from the scroll itself (not the 200px-coarse window), with the
  // days it stands for: the top group's, and any empty days just above it,
  // which have no rows of their own. A jump to an empty day lands on the
  // next day with events, and still counts as there (actions.js hereKey);
  // reported as only that next day, Next started from where you'd last
  // navigated (#183). A folded run (Split) stands for all its days.
  const reportTop = useCallback(() => {
    const el = scrollRef.current;
    const gs = groupsRef.current;
    const report = onVisibleMonthChangeRef.current;
    if (!el || flat || !report || gs.length === 0) return;
    let i = 0;
    for (let k = 0; k < gs.length; k++) { if (gs[k].top <= el.scrollTop + 8) i = k; else break; }
    const g = gs[i];
    if (!g.dayKey) return;
    const prev = i > 0 ? gs[i - 1] : null;
    // At the very top, the empty days the lead-in note names count too.
    const start = prev && prev.dayKey ? addDaysKey(prev.gapTo || prev.dayKey, 1)
      : (gapFrom && gapFrom < g.dayKey ? gapFrom : g.dayKey);
    const end = g.gapTo || g.dayKey;
    const key = start + '|' + end;
    if (reportedRef.current === key) return;
    reportedRef.current = key;
    const [y, m] = g.dayKey.split('-').map(Number);
    report({ year: y, month: m }, { start: start <= end ? start : end, end });
  }, [flat, gapFrom]);
  const onVisibleMonthChangeRef = useRef(onVisibleMonthChange);
  onVisibleMonthChangeRef.current = onVisibleMonthChange;
  const reportedRef = useRef(null);
  useEffect(() => { reportTop(); }, [groups, reportTop]);
  reportTopRef.current = reportTop;

  // The list starts at the first day that HAS events, which silently skips
  // empty days at the front — opening on "Saturday, August 8" when today is
  // the 5th reads at a glance like the 5th through 7th are missing rather
  // than empty. Name the gap so the jump is obviously deliberate.
  const leadGap = (() => {
    if (flat || !gapFrom || groups.length === 0) return null;
    const first = groups[0].dayKey;
    if (!first || first <= gapFrom) return null;
    const lastEmpty = addDaysKey(first, -1);
    const f = (k) => fmtDateShort(dateOfDayKey(k));
    return gapFrom === lastEmpty
      ? `No events ${f(gapFrom)}`
      : `No events ${f(gapFrom)} – ${f(lastEmpty)}`;
  })();

  return html`<div class="bc-agenda" ref=${scrollRef} onScroll=${onScrollEvent}>
    ${groups.length === 0 && html`<div class="bc-agenda-empty"><${EmptyState} text=${emptyLabel || 'No events in this range'} actions=${emptyActions || []} /></div>`}
    ${leadGap && html`<div class="bc-agenda-leadgap">${leadGap}</div>`}
    <div class="bc-agenda-spacer" style=${`height:${totalH}px`}>
      ${washes.map((r) => {
        if (r.topPx > visEnd || r.topPx + r.heightPx < visStart) return null;
        if (dimSet && dimSet.has(r.instanceId)) return null;
        // Fades out to the right so a wide window does not read as a heavy
        // block of colour; overlapping bands blend where they cross.
        const strong = withAlpha(r.color, 0.16);
        const mid = withAlpha(r.color, 0.05);
        return html`<div
          key=${'wash:' + r.instanceId}
          class="bc-agenda-wash"
          data-span=${r.instanceId}
          style=${`top:${r.topPx}px;height:${r.heightPx}px;`
            + `background:linear-gradient(90deg, ${strong} 0%, ${mid} 55%, transparent 100%)`}
          aria-hidden="true"
        ></div>`;
      })}
      ${rails.map((r) => {
        if (r.topPx > visEnd || r.topPx + r.heightPx < visStart) return null;
        // Type-to-filter: a filtered-out trip's boundary rows hide via their
        // chips, so its rail must not linger either.
        if (dimSet && dimSet.has(r.instanceId)) return null;
        return html`<div
          key=${'rail:' + r.instanceId}
          class="bc-agenda-rail${r.isTrip ? ' is-trip' : ''}"
          data-span=${r.instanceId} data-opens-event=""
          style=${`top:${r.topPx}px;height:${r.heightPx}px;left:${-14 - r.lane * 6}px`}
          aria-hidden="true" title=${r.title}
          onPointerEnter=${() => setLinked(r.instanceId)}
          onPointerLeave=${() => setLinked(null)}
          onClick=${openDetail(r.instanceId)}
        ><span class="bc-agenda-rail-line" style=${`background:${r.color}`}></span></div>`;
      })}
      ${groups.map((g) => {
        if (g.top + g.height < headStart || g.top > headEnd) return null;
        const visible = g.top + g.height >= visStart && g.top <= visEnd;
        return html`<section
          key=${g.groupKey || g.dayKey}
          class="bc-agenda-group${g.dayKey === tKey ? ' is-today' : ''}${g.gap ? ' is-gap' : ''}"
          data-day=${g.dayKey && !g.gap ? g.dayKey : undefined}
          style=${`top:${g.top}px;height:${g.height}px`}
        >
          ${g.monthStart && html`<div class="bc-agenda-monthsep"><span>${monthLabelOf(g.dayKey)}</span></div>`}
          ${visible && g.gap && html`<p class="bc-agenda-gap${g.covered ? ' is-covered' : ''}${g.unloaded ? ' is-unloaded' : ''}">
            ${!g.unloaded && html`<${Icon} name="gapDays" size=${14} />`}
            <span class="bc-agenda-gap-when">${gapRange(g)}</span>
            <span class="bc-agenda-gap-what">${g.unloaded ? 'not loaded yet' : g.covered ? 'nothing else on' : 'nothing on'}</span>
          </p>`}
          ${g.dayKey !== null && !g.gap && html`<h3 class="bc-agenda-day">
            ${compact ? gapDayFmt.format(dateOfDayKey(g.dayKey)) : fmtDayLong(dateOfDayKey(g.dayKey))}
            ${hiddenDays && hiddenDays.get(g.dayKey) && html`<${HiddenMark} count=${hiddenDays.get(g.dayKey)} onShow=${onShowHidden} />`}
            <${DayLabel} occs=${labelsByDay.get(g.dayKey)} onOpen=${onOpenEvent} sep=${true} />
            ${ctxByDay.get(g.dayKey) && html`<${ContextStrip} occs=${ctxByDay.get(g.dayKey)} calendars=${calendars} onOpen=${onOpenEvent} />`}
            ${onCreateDay && !compact && html`<button
              type="button" class="bc-agenda-dayadd"
              title=${'New event on ' + fmtDayLong(dateOfDayKey(g.dayKey))}
              aria-label=${'New event on ' + fmtDayLong(dateOfDayKey(g.dayKey))}
              onClick=${() => onCreateDay(g.dayKey)}
            >+</button>`}
          </h3>`}
          ${visible && g.rows.map((row) => {
            const occ = row.occ;
            // Row-level time state so the time and location columns dim with
            // the chip; the chip carries the same class itself via nowMs.
            const ts = nowMs ? timeState(occ, nowMs) : null;
            const trip = !!occ.isContainer && !isBand(occ);
            const start = row.kind === 'start';
            const end = row.kind === 'end';
            const span = (start || end) && !flat;
            // ONE column layout for every row: the gutter is always a label
            // and the chip always sits in the body beside every other event.
            // Multi-day boundaries put "Day i/N" in the gutter (where all-day
            // rows say "all day"), tinted with the calendar colour so the
            // label reads as part of the rail running down the left edge.
            // A timed span keeps its clock time beside the day counter: the
            // start row shows when it begins, the end row when it finishes.
            // A timed span says WHICH end of itself each row is: "from" on the
            // start day, "until" on the last. Bare times read as if the event
            // ran those hours on both days, which is not what a span means.
            const spanTime = span && !occ.allDay
              ? (start ? 'from ' : 'until ') + fmtTime(parseISO(start ? occ.start : occ.end))
              : null;
            // Compact: the start alone ("8:30p"), and "1/4" for a span; the
            // event card has the rest, one tap away.
            const gutter = flat
              ? fmtDayShort(occ) + ' · ' + (occ.allDay ? 'all day' : fmtTime(parseISO(occ.start)))
              : compact
                // A timed span's start row keeps its time ("10p · 1/2"): the
                // phone agenda gave spans none (#184).
                ? (span ? (start && !occ.allDay ? compactTime(parseISO(occ.start)) + ' · ' : '') + dayOfSpanLabel(occ, g.dayKey).replace(/^Day /, '') : occ.allDay ? 'all day' : compactTime(parseISO(occ.start)))
              : span ? dayOfSpanLabel(occ, g.dayKey) + (spanTime ? ' · ' + spanTime : '')
              : occ.allDay ? 'all day'
              // A moment (no length) shows one time, as everywhere else.
              : fmtTime(parseISO(occ.start)) + (occ.end && fmtTime(parseISO(occ.end)) !== fmtTime(parseISO(occ.start)) ? ' to ' + fmtTime(parseISO(occ.end)) : '');
            const color = calColorOf(calendars, occ);
            const triage = !end && occ.source === 'feed' && onSetAttendance;
            const rowClass = `bc-agenda-row${ts === 'past' ? ' is-past' : ts === 'now' ? ' is-now' : ''}${trip ? ' is-trip' : ''}`;
            if (compact) {
              const key = row.kind + ':' + occ.instanceId;
              const acts = triage
                ? (TRIAGE_BUTTONS.length + (onFeedback ? FEEDBACK_BUTTONS.length : 0)) * SWIPE_ACT_W + (onFeedback ? SWIPE_GROUP_GAP : 0)
                : 0;
              return html`<div
                key=${key}
                class=${rowClass + ' is-compact' + (swiped === key ? ' is-swiped' : '')}
                data-span=${span ? occ.instanceId : undefined}
                data-swipe=${triage ? key : undefined}
                style=${`height:${rowH}px;--act-w:${acts}px`}
                ...${triage ? swipeHandlers(key, acts) : {}}
              >
                ${triage && html`<span class="bc-agenda-acts" aria-label="Triage and feedback">
                  ${TRIAGE_BUTTONS.map(([value, iconName, label]) => html`<button
                    key=${value} type="button" class=${'bc-agenda-act is-' + value + (occ.relationship === value ? ' is-on' : '')}
                    aria-label=${label} aria-pressed=${occ.relationship === value}
                    onClick=${(e) => { e.stopPropagation(); setSwiped(null); onSetAttendance(occ, value); }}
                  ><${Icon} name=${iconName} size=${16} /><span>${label}</span></button>`)}
                  ${onFeedback && FEEDBACK_BUTTONS.map(([value, label]) => html`<button
                    key=${value} type="button" class=${'bc-agenda-act is-' + value + (occ.feedback === value ? ' is-on' : '')}
                    aria-label=${label} aria-pressed=${occ.feedback === value} disabled=${occ.feedback === value}
                    onClick=${(e) => { e.stopPropagation(); setSwiped(null); onFeedback(occ, value); }}
                  ><${ThumbIcon} dir=${value} size=${16} /></button>`)}
                </span>`}
                <div class="bc-agenda-rowin">
                  ${trip && !start && !end && html`<span class="bc-agenda-tripedge" aria-hidden="true" style=${`background:${color}`}></span>`}
                  <span class="bc-agenda-time${span ? ' is-span' : ''}" style=${span ? `--span-color:${color}` : undefined}>${gutter}</span>
                  <${EventChip}
                    occ=${occ} cal=${calendars[occ.calendarId]} showTime=${false}
                    dimmed=${dimSet && dimSet.has(occ.instanceId)} nowMs=${nowMs}
                    onOpen=${onOpenEvent}
                  />
                  ${trip && html`<${TripBadge} />`}
                  ${occ.location && html`<${AgendaLocation} occ=${occ} compact=${true} />`}
                  ${triage && html`<button
                    type="button" class="bc-agenda-grip" aria-label="Triage and feedback"
                    title="Swipe left, or tap, for Maybe, Planned, Hide and feedback"
                    onPointerDown=${(e) => e.stopPropagation()}
                    onClick=${(e) => { e.stopPropagation(); setSwiped(swiped === key ? null : key); }}
                  ><span></span><span></span><span></span></button>`}
                </div>
              </div>`;
            }
            return html`<div
              key=${row.kind + ':' + occ.instanceId}
              class=${rowClass}
              data-span=${span ? occ.instanceId : undefined}
              style=${`height:${rowH}px`}
              onPointerEnter=${span ? () => setLinked(occ.instanceId) : undefined}
              onPointerLeave=${span ? () => setLinked(null) : undefined}
            >
            ${trip && !start && !end && html`<span
              class="bc-agenda-tripedge" aria-hidden="true"
              style=${`background:${color}`}
            ></span>`}
            <span
              class="bc-agenda-time${span ? ' is-span' : ''}"
              style=${span ? `--span-color:${color}` : undefined}
            >${gutter}</span>
            <${EventChip}
              occ=${occ} cal=${calendars[occ.calendarId]} showTime=${false}
              dimmed=${dimSet && dimSet.has(occ.instanceId)} nowMs=${nowMs}
              onOpen=${onOpenEvent}
            />
            ${trip && html`<${TripBadge} />`}
            ${!end && occ.source === 'feed' && onSetAttendance && html`<${TriageCluster} occ=${occ} onSetAttendance=${onSetAttendance} onFeedback=${onFeedback} />`}
            ${occ.location && html`<${AgendaLocation} occ=${occ} />`}
          </div>`;
          })}
          ${visible && g.overflow > 0 && ((fold) => html`<button
            type="button"
            class=${'bc-agenda-overflow' + fold.cls}
            style=${`height:${rowH}px` + (fold.style ? ';' + fold.style : '')}
            onClick=${() => onExpandDay && onExpandDay(g.dayKey)}
          >+${g.overflow} more on this day</button>`)(foldedMarks(g.folded))}
        </section>`;
      })}
    </div>
    ${endNote && groups.length > 0 && html`<div class="bc-agenda-endnote">${endNote}</div>`}
  </div>`;
}
