// SearchOverlay: `/` opens; instant results grouped past/future; Enter or
// click jumps the calendar to the event's date and flashes it. The user's
// tags render as clickable chips beneath the input; clicking one runs a
// tag-only search ("#tag", server-side), and result rows show their tags.
//
// 0.7.3 (#60): Upcoming, All or Past, and a calendar, chosen under the
// input and filtered on the server before its result limit. Search opens on
// All with every calendar, every time (#304): a choice belongs to the one
// search it was made in, never to the next. An Upcoming search ends with
// "N past matches". An event opened from here offers "‹ Search" (and Back
// on a phone) to return to these results as they were, choice included.

import { html, useState, useRef, useEffect } from '../../vendor/index.js';
import { CalDot, Icon } from '../ui/icons.js';
import { useStore, set, state } from './store.js';
import { search } from './api.js';
import { jumpToDate, openDetail } from './actions.js';
import { trapFocus } from '../ui/DayExpand.js';
import { isPendingLocation } from '../lib/maps.js';
import { parseISO, dateOfDayKey, fmtDateFull, fmtDayMedium, fmtTime, occDayKey, todayKey } from '../lib/dates.js';
import { PHONE_QUERY } from '../lib/breakpoints.js';
import { collapseDuplicates } from '../ui/duplicates.js';
import { EmptyState } from './PageShell.js';
import { quickAddFallback } from './commands.js';
import { occurrenceDaySpan, isOvernight } from '../ui/monthmath.js';
import { stepBack, afterHistorySettles, holdEntry, stackDepth } from './historysteps.js';

// "Fri, Oct 9 · 3:00 AM"; the year only when it isn't this one (0.6.9).
// All-day says so, and something longer than a day says when it ends: a
// week-long conference read as just its first day (#184).
export function whenText(occ) {
  const d = occ.allDay ? dateOfDayKey(occ.start.slice(0, 10)) : parseISO(occ.start);
  const thisYear = todayKey().slice(0, 4);
  const dayOf = (x) => (String(x.getFullYear()) === thisYear ? fmtDayMedium(x) : fmtDateFull(x));
  const { startKey, endKey } = occurrenceDaySpan(occ);
  const multi = startKey !== endKey;
  if (occ.allDay) return multi ? dayOf(d) + ' to ' + dayOf(dateOfDayKey(endKey)) : dayOf(d) + ' · all day';
  const head = dayOf(d) + ' · ' + fmtTime(d);
  if (!multi) return head;
  const e = parseISO(occ.end);
  return isOvernight(occ) ? head + ' to ' + fmtTime(e) : head + ' to ' + dayOf(e) + ' ' + fmtTime(e);
}

const WHENS = [['upcoming', 'Upcoming'], ['all', 'All'], ['past', 'Past']];

// What a search is narrowed to. Every search starts here (#304); a scope
// named by whoever opens it (a restored search, "‹ Search") is read through
// this, so only a known choice is taken.
export function searchScope(o = null) {
  const when = o && WHENS.some(([w]) => w === o.when) ? o.when : 'all';
  return { when, calendar: o && o.calendar ? String(o.calendar) : '' };
}

// The results an event was opened from, for "‹ Search" to bring back.
let last = null;
// What the open search holds, for a reload to bring back (0.9.1, resume.js).
let live = { q: '', scope: searchScope() };

export function searchSnapshot() {
  return { open: !!state.searchOpen, q: live.q, scope: live.scope, last: last ? { q: last.q, scope: last.scope } : null };
}

// After a reload: "‹ Search" on a restored event comes back to this query.
export function primeSearchBack(q, scope = null) {
  last = { q, results: null, pastCount: 0, scope: searchScope(scope), sel: -1, scrollTop: 0 };
}

// After a reload: search open again on the same query, results refreshed.
export function reopenSearch(q, scope = null) {
  primeSearchBack(q, scope);
  set({ searchOpen: true, searchRestore: true });
}

export function SearchOverlay() {
  const open = useStore((s) => s.searchOpen);
  const userTags = useStore((s) => s.tags);
  const calendars = useStore((s) => s.calendars);
  const [q, setQ] = useState('');
  const [results, setResults] = useState(null);
  const [pastCount, setPastCount] = useState(0);
  const [scope, setScope] = useState(searchScope);
  // Nothing is selected until the keyboard or the pointer picks a row, so
  // the first row never looks chosen by default (0.7.3).
  const [sel, setSel] = useState(-1);
  const inputRef = useRef(null);
  const panelRef = useRef(null);
  const listRef = useRef(null);
  const timerRef = useRef(0);
  const restoreRef = useRef(null);

  const phone = (() => { try { return matchMedia(PHONE_QUERY).matches; } catch { return false; } })();
  const { when, calendar } = scope;
  live = { q, scope };

  useEffect(() => {
    if (!open) return;
    const back = state.searchRestore && last;
    if (state.searchRestore) set({ searchRestore: false });
    if (back) {
      setQ(back.q);
      setResults(back.results);
      setPastCount(back.pastCount);
      setScope(back.scope);
      setSel(phone ? -1 : back.sel);
      restoreRef.current = back.scrollTop;
      runSearch(back.q, back.scope); // quietly bring them up to date
      if (!phone && inputRef.current) inputRef.current.focus();
      return;
    }
    setQ('');
    setResults(null);
    setPastCount(0);
    setScope(searchScope());
    setSel(-1);
    if (inputRef.current) inputRef.current.focus();
  }, [open]); // eslint-disable-line

  // Back to the results: the list where it was left.
  useEffect(() => {
    if (restoreRef.current == null || !listRef.current) return;
    listRef.current.scrollTop = restoreRef.current;
    restoreRef.current = null;
  });

  useEffect(() => {
    const onKey = (e) => { if (e.key === 'Tab') trapFocus(panelRef.current, e); };
    if (open) document.addEventListener('keydown', onKey, true);
    return () => document.removeEventListener('keydown', onKey, true);
  }, [open]);

  useEffect(() => () => clearTimeout(timerRef.current), []);

  // Phone: search is a full screen, so Back closes it like the sheet and
  // the editor (0.6.9). Picking a result keeps search's entry under the
  // event sheet's, which stacks above it, so coming back from that event
  // (0.7.3) Back lands on search's entry and search adopts it (#331,
  // historysteps.js holdEntry).
  useEffect(() => {
    if (!open || !phone) return undefined;
    let held = false;
    let popped = false;
    const onPop = () => { popped = true; set({ searchOpen: false }); };
    const cancel = afterHistorySettles(() => {
      holdEntry({ bcSearch: 1 }, (st) => !!st.bcSearch);
      held = true;
      window.addEventListener('popstate', onPop);
    });
    return () => {
      cancel();
      window.removeEventListener('popstate', onPop);
      if (held && !popped && history.state && history.state.bcSearch) {
        if (state.popover) { /* the event sheet stacks its entry above this one */ }
        // Quick add from an empty search takes the entry over (backclose.js): it never comes back here.
        else if (state.quickAddOpen) history.replaceState({ bcSheet: 1, bcHandoff: 1 }, '');
        else stepBack(stackDepth());
      }
    };
  }, [open, phone]);

  if (!open) return null;

  async function runSearch(query, sc = scope) {
    try {
      const r = await search(query, sc);
      if (r !== null) { setResults(r.results); setPastCount(r.pastCount); } // null = superseded by newer request
    } catch { setResults([]); setPastCount(0); }
  }

  // A choice narrows this search only.
  const narrow = (change) => {
    const next = { ...scope, ...change };
    setScope(next);
    clearTimeout(timerRef.current);
    setSel(-1);
    if (q.trim()) runSearch(q.trim(), next);
  };

  const onInput = (e) => {
    const v = e.target.value;
    setQ(v);
    setSel(-1);
    clearTimeout(timerRef.current);
    if (!v.trim()) { setResults(null); setPastCount(0); return; }
    timerRef.current = setTimeout(() => runSearch(v.trim()), 250);
  };

  // Tag chip click: tag-only search ("#name" matches tags, not text).
  const searchTag = (name) => {
    const query = '#' + name;
    setQ(query);
    setSel(-1);
    clearTimeout(timerRef.current);
    runSearch(query);
    if (inputRef.current) inputRef.current.focus();
  };

  // The same event on two calendars is one result (#9): search finds hidden
  // calendars too, and a copy on a shown calendar is the one listed. The
  // result names where else it is ("also on"), each name opening that copy.
  const flat = collapseDuplicates(results || [], new Map(state.calendars.map((c) => [c.id, c])));
  const now = Date.now();
  // The server says which results are still to come (a running series is,
  // whatever its first date); the end decides for anything without the flag.
  const isUpcoming = (o) => (o.upcoming !== undefined ? o.upcoming : parseISO(o.end || o.start).getTime() >= now);
  // The server's order stands within each group: best match first, then
  // the soonest upcoming or the latest past (docs/design/search-ranking.md).
  const future = flat.filter(isUpcoming);
  const past = flat.filter((o) => !isUpcoming(o));
  const ordered = [...future, ...past];

  const go = (occ) => {
    last = {
      q, results, pastCount, scope,
      sel: ordered.findIndex((o) => o.instanceId === occ.instanceId),
      scrollTop: listRef.current ? listRef.current.scrollTop : 0,
    };
    if (!state.occ.has(occ.instanceId)) {
      state.occ.set(occ.instanceId, occ);
      set({ occVersion: state.occVersion + 1 });
    }
    jumpToDate(occDayKey(occ), occ.instanceId);
    openDetail(occ.instanceId); // land on the event's full view after the jump
    set({ popover: { ...state.popover, backTo: { search: true, title: 'Search' } }, searchOpen: false });
  };

  const onKeyDown = (e) => {
    if (e.key === 'ArrowDown') { e.preventDefault(); setSel((s) => Math.min(s + 1, ordered.length - 1)); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); setSel((s) => Math.max(s - 1, 0)); }
    else if (e.key === 'Enter' && ordered.length) { e.preventDefault(); go(ordered[Math.max(sel, 0)]); }
  };

  const renderGroup = (label, items, offset, isPast = false) => items.length > 0 && html`<div class=${'bc-search-group' + (isPast ? ' is-past' : '')}>
    <div class="bc-search-group-label">${label}</div>
    ${items.map((occ, i) => {
      const cal = state.calendars.find((c) => c.id === occ.calendarId);
      const idx = offset + i;
      return html`<button
        key=${occ.instanceId} type="button" data-opens-event=""
        class="bc-search-row${idx === sel ? ' is-selected' : ''}${occ.status === 'cancelled' ? ' is-cancelled' : ''}"
        onClick=${() => go(occ)}
        onMouseEnter=${() => setSel(idx)}
      >
        <${CalDot} cal=${cal} />
        <span class="bc-search-title">${occ.title || '(untitled)'}</span>
        ${occ.tags && occ.tags.length > 0 && html`<span class="bc-search-rowtags">
          ${occ.tags.map((t) => html`<span key=${t} class="bc-tag-chip">#${t}</span>`)}
        </span>`}
        ${occ.location && html`<span class="bc-search-loc" title=${occ.location}>${isPendingLocation(occ.location) ? 'After RSVP' : occ.location}</span>`}
        ${occ.alsoOn && occ.alsoOn.length > 0 && html`<span class="bc-search-also">also on ${occ.alsoOn.map((x, n) => {
          const other = (results || []).find((r) => r.instanceId === x.instanceId);
          const name = state.calendars.find((c) => c.id === x.calendarId)?.name || 'another calendar';
          // Inside the row's button: a click here opens that copy, not the row's.
          return html`${n > 0 ? ', ' : ''}<span key=${x.instanceId} class="bc-search-also-cal" title=${'Open the copy on ' + name}
            onClick=${(e) => { e.stopPropagation(); if (other) go(other); }}>${name}</span>`;
        })}</span>`}
        <span class="bc-search-date">${whenText(occ)}</span>
      </button>`;
    })}
  </div>`;

  const calOptions = [...(calendars || [])].sort((a, b) => (a.name || '').localeCompare(b.name || ''));
  const scopeWord = when === 'upcoming' ? 'upcoming ' : when === 'past' ? 'past ' : '';

  return html`<div class="bc-overlay bc-search-overlay" data-layer="" onClick=${(e) => { if (e.target === e.currentTarget) set({ searchOpen: false }); }}>
    <div class="bc-search" ref=${panelRef} role="dialog" aria-modal="true" aria-label="Search events">
      <div class="bc-search-top">
        <input
          ref=${inputRef}
          class="bc-search-input"
          placeholder="Search events"
          value=${q}
          onInput=${onInput}
          onKeyDown=${onKeyDown}
          aria-label="Search events"
        />
        <button type="button" class="bc-icon-btn bc-search-close" aria-label="Close" onClick=${() => set({ searchOpen: false })}><${Icon} name="close" size=${15} /></button>
      </div>
      <div class="bc-search-opts">
        <div class="bc-seg" role="group" aria-label="When">
          ${WHENS.map(([w, label]) => html`<button key=${w} type="button" class=${'bc-seg-btn' + (when === w ? ' is-active' : '')} aria-pressed=${when === w} onClick=${() => narrow({ when: w })}>${label}</button>`)}
        </div>
        <select class="bc-search-cal" aria-label="Calendar" value=${calendar} onChange=${(e) => narrow({ calendar: e.target.value })}>
          <option value="">All calendars</option>
          ${calOptions.map((c) => html`<option key=${c.id} value=${String(c.id)}>${c.name}</option>`)}
        </select>
      </div>
      ${userTags && userTags.length > 0 && html`<div class="bc-search-tags" role="group" aria-label="Search by tag">
        ${userTags.map((t) => html`<button
          key=${t.id} type="button" class="bc-tag-chip bc-tag-chip-btn"
          onClick=${() => searchTag(t.name)}
        >#${t.name}</button>`)}
      </div>`}
      <div class="bc-search-results" ref=${listRef}>
        ${results === null && !q.trim() && html`<${EmptyState} text="Finds events by the words in their title or description. Start with # for a tag, @ for a person." />`}
        ${results !== null && ordered.length === 0 && html`<${EmptyState} text=${`No ${scopeWord}matches for "${q.trim()}".`} actions=${[
          ...(when !== 'all' ? [['Search all', () => narrow({ when: 'all' })]] : []),
          ...(calendar ? [['Every calendar', () => narrow({ calendar: '' })]] : []),
          [`Quick add "${q.trim()}"`, () => quickAddFallback(q.trim())],
        ]} />`}
        ${renderGroup('Upcoming', future, 0)}
        ${renderGroup('Past', past, future.length, true)}
        ${results !== null && when === 'upcoming' && pastCount > 0 && html`<button type="button" class="bc-search-more" onClick=${() => narrow({ when: 'all' })}>
          ${pastCount} past ${pastCount === 1 ? 'match' : 'matches'}<span class="bc-search-more-act">Show them</span>
        </button>`}
      </div>
    </div>
  </div>`;
}
