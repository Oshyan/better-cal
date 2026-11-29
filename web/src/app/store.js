// Tiny reactive store: single state object, shallow-merge set, subscribers.
// Components use useStore(selector, equals) to re-render only when their
// selected slice changes.

import { COMPACT_QUERY, COARSE_QUERY, PHONE_WIDE_QUERY } from '../lib/breakpoints.js';
import { useState, useEffect, useRef } from '../../vendor/index.js';
import { todayKey } from '../lib/dates.js';
import { keptWords } from '../lib/planwords.js';

const listeners = new Set();

// Which sidebar groups are folded (calendar folders, All calendars, People),
// kept per device across reloads (0.6.4): a phone and a desktop are set up
// differently, the way the Manage section already is ('bc-manage-collapsed').
const COLLAPSE_KEY = 'bc-sidebar-collapse';
function savedCollapse() {
  try {
    const v = JSON.parse(localStorage.getItem(COLLAPSE_KEY) || 'null');
    return v && typeof v === 'object' ? v : {};
  } catch { return {}; }
}
const collapse0 = savedCollapse();

export const state = {
  booted: false,
  serverState: null, // 'database_update' | 'maintenance': the server said so (503), see ServerNotice
  pendingHandoff: null, // a deep link or share that arrived signed out; run after sign-in
  authed: false,
  user: null,
  csrf: null,
  offlineReadOnly: false,

  calendars: [],
  folders: [],
  tags: [],
  collapsedFolders: collapse0.folders && typeof collapse0.folders === 'object' ? collapse0.folders : {},
  editorDirty: false, // editor drawer has unsaved entered data (confirm on close)
  collapsedAllCals: !!collapse0.allCals,
  collapsedPeople: !!collapse0.people,

  // People directory (sidebar folder, editor autocomplete, People page).
  people: [],         // [{id, name, notes, showOnCalendar, eventCount, currentSpan, nextSpan, ...}]
  peopleFocus: null,  // person name to auto-expand when the People page opens
  organizeFocus: null, // calendar id whose settings open on Calendars & folders
  // Generalized "New <thing>" slide-in (CreateDrawer):
  // {kind: 'calendar'|'subscribe'|'import'|'folder'|'person', folderId?, url?}
  createDrawer: null,
  quickAddSeed: null,      // text to prefill quick add with on next open (share target)
  pendingImportFile: null, // File handed over by the OS (PWA file_handlers)
  peopleSolo: null,   // {personId, saved: {id: bool}} while "only this person" is active
  peopleVisCustom: null, // remembered per-person selection for the Custom visibility mode
  availSpans: [],
  plugins: [],        // ops listing from GET /plugins
  pluginRanges: {},   // plugin id -> {truncated, ranges: [...]} for the loaded window
  pluginSeq: 0,       // bump to force a plugin ranges/list refetch
  pluginFocus: null,  // plugin id whose settings the Plugins page opens on arrival
  pluginCalendarFocus: null, // one of its calendars to open there instead
  confirmAsk: null,   // the open "are you sure?" (ConfirmDialog.js), or null
  activitySeq: 0,     // bumped by the change poll; an open Activity page adds new entries
  reviewCount: 0,     // everything awaiting a decision, including paused calendar updates (sidebar badge)
  undoSeq: 0,         // bumped by an undo: pages that keep their own list reload it (lists.js)
  systemHealth: null, // GET /system/health: {rows, emailAlerts}; Settings panel, boot notices, device banner
  updates: null,      // checked release metadata and this user's banner decision
  appUpdateReady: false, // a new version is active behind this page: the reload banner (updates.js)
  availSeq: 0,        // visible people's availability spans refetch trigger        // bumped on span/visibility changes to refetch availSpans

  // User settings (contract defaults until /me or /settings answers).
  // overviewMode null = unset: the device default applies (3day when the
  // viewport is narrow or the pointer is coarse, month otherwise).
  settings: {
    defaultView: 'month', weekStart: 'sun', timeFormat: '12',
    defaultCalendarId: null, duplicateShows: 'own', theme: 'system', nlParseMode: 'smart',
    updateNotifications: 'all',
    sidebarActiveOnly: false,
    pluginHidden: {},
    overviewMode: null,
    reminderTimed: [{ minutes: 10 }], reminderAllDay: [{ daysBefore: 1, time: '18:00' }],
    homeLat: null, homeLng: null, homeLabel: null,
    mapStyle: 'streets-v2',
    // Desktop: tuck the sidebar away while an event's panel is open.
    panelTucksSidebar: true,
    // Month, 3-week and 2-week views: the day they go to sits a row or two
    // below the top ('context') or at the top ('top', #91).
    gridAnchor: 'context',
    monthRows: 'fixed',
  },
  // Public-safe server config (GET /config), fetched once at boot.
  // seriesPlans: the server answers `preview: true` with a series plan (1.5.0);
  // until it says so, series changes take the path from before.
  config: { maptilerKey: null, placeSearch: null, seriesPlans: false },
  // Folder visibility modes: {folderId: {mode: 'all'|'none'|'custom', custom: [calId]}}.
  // Mirrored server-side in settings under the folderVisibility key.
  folderVisibility: {},

  // Occurrence cache: instanceId -> occurrence. occVersion bumps on change
  // so memos can key off it cheaply.
  occ: new Map(),
  occVersion: 0,
  // [{start, end, gen}] ms epochs: each stretch held and the generation it
  // was asked for at (dataGeneration); fresh when that's the current one
  // (docs/design/loading-model.md).
  loadedRanges: [],
  // Event window loading as the view needs to show it: null (nothing to say),
  // {kind:'loading'} on a cold load, {kind:'failed', offline} when the view's
  // window failed and is owed a reload (reloads.js), or {kind:'limited',
  // message} when the requested range exceeded a server work budget and must
  // be narrowed rather than retried unchanged (api.js).
  windowStatus: null,

  view: 'month', // month | weeks3 | weeks2 | week | day | agenda | split
  // Responsive roster inputs (kept in sync by App via matchMedia listeners).
  viewportNarrow: typeof window !== 'undefined' && window.matchMedia
    ? window.matchMedia(COMPACT_QUERY).matches : false,
  coarsePointer: typeof window !== 'undefined' && window.matchMedia
    ? window.matchMedia(COARSE_QUERY).matches : false,
  // A phone turned sideways (lib/breakpoints.js PHONE_WIDE_QUERY).
  phoneWide: typeof window !== 'undefined' && window.matchMedia
    ? window.matchMedia(PHONE_WIDE_QUERY).matches : false,
  // What is actually showing, light or dark: the theme setting when pinned,
  // else the OS. settings.js keeps it current; the parts that pick colours
  // outside CSS (map tiles, calendar colour used as ink) read it.
  darkMode: typeof document !== 'undefined' && (document.documentElement.dataset.theme === 'dark'
    || (document.documentElement.dataset.theme !== 'light' && !!window.matchMedia
      && window.matchMedia('(prefers-color-scheme: dark)').matches)),
  // Responsive fallback flag: true when the calendar view area itself (not
  // the window) is too narrow for the 7-column month grid. Fed by a
  // ResizeObserver in App; on desktop it flips the month slot to the 3-day
  // ribbon with no user setting involved.
  viewAreaNarrow: false,
  anchor: todayKey(),
  scrollSeq: 0,
  // The scrollSeq whose navigation glides (actions.js glideTo); others jump.
  glideSeq: 0,
  // Current epoch minute (Date.now() / 60000, floored), bumped by the single
  // global tick installed in App. Views read it so time-relative styling
  // (past dim, active gold ring) and the now-line advance as time passes.
  nowMinute: Math.floor(Date.now() / 60000),
  visibleMonth: null, // {year, month}
  visibleDays: null, // {start, end} day keys on screen in the month grid (MiniMonth keeps the selected day in view)
  anchorSeen: -1, // the scrollSeq after which the view showed the anchor (actions.js hereKey)
  filterText: '',
  agendaShowPast: false,
  agendaSort: 'time', // 'time' | 'match' (rank score, PRD 5.8)
  // Which phone bottom-bar sheet is open: 'view' | 'filter' | 'new' | null.
  phoneSheet: null,

  savedViews: [],     // [{id, name, config, position}]
  activeViewId: null, // saved view currently applied, if any

  // Bumped after every trip link change (attach/detach/trip delete) so open
  // trip detail views refetch their member list.
  tripLinksSeq: 0,

  route: 'calendar', // calendar | organize | outfeeds | filters | views | settings
  // Settings is one page with tabs. It opens on General unless something
  // sent you to a particular tab (a boot notice, the OAuth callback, a
  // /settings/<tab> link, handoff.js), and the page resets it on leaving.
  settingsTab: null, // Settings section; null = General on a desktop, the section list on a phone (0.8.0)
  settingsFocus: null, // a part of the section to scroll to on arrival ('cron', from the stopped-worker banner)

  quickAddOpen: false,
  quickAddWindow: false, // quick add on its own, the extension's key (/new#window, QuickAddWindow.js)
  lastCreated: null, // {occ, message} for the newest event this page created (createEvent)
  paletteOpen: false, // command palette (Cmd/Ctrl-K)
  dropChoice: null,  // {x, y, title, options: [{label, value}], note?, cb} — chip at a drop point
  // The series change dialog (SeriesDialog.js, serieschange.js): {kind, occ,
  // body, at, scope, plan, choices, status, changed, ...} while a change to a
  // repeating event waits for its plan and the person's confirm.
  seriesChange: null,
  pluginCard: null,  // {occ, anchorRect} — plugin band info card
  searchOpen: false,
  searchRestore: false,
  welcomeOpen: false, // the first-run welcome, reopened from Settings (0.9.2)
  welcomeLater: false, // put aside with Back on a phone until the next launch // reopen search with the results an event was opened from (0.7.3)
  jumpOpen: false,   // jump-to-date popover (toolbar date label / g)
  shortcutsOpen: false, // keyboard shortcuts cheat sheet (?)
  moveDialog: null, // {calendarId}: the Move to Google dialog (MoveToGoogle.js)
  popover: null,     // {instanceId, anchorRect}
  // Which relationships the views show (Relationship.js): a quick filter that
  // applies to every view, remembered per browser. Off = that kind is hidden.
  showRel: (() => {
    const all = { planned: true, maybe: true, available: true, context: true };
    try { return { ...all, ...(JSON.parse(localStorage.getItem('bc-show-rel') || '{}')) }; } catch { return all; }
  })(),
  deletePrompt: null, // instanceId of a recurring occurrence whose delete is asking which scope (DeleteScope)
  attendPrompt: null, // {instanceId, attendance} for a recurring occurrence whose triage is asking which scope
  groupPopover: null, // {group, anchorRect} near-duplicate group list
  editor: null,      // {mode, occ?, draft}
  expandedDay: null, // {dayKey, anchorRect}
  flashId: null,
  reschedule: null,  // {instanceId, grabbed} dedicated reschedule mode (PRD 5.9)

  toasts: [], // {id, text, undoable}
};

export function get() {
  return state;
}

export function set(patch) {
  Object.assign(state, typeof patch === 'function' ? patch(state) : patch);
  for (const fn of listeners) fn(state);
}

// Write the fold state when it changes (any path: the sidebar, a saved view).
let lastCollapse = JSON.stringify({ folders: state.collapsedFolders, allCals: state.collapsedAllCals, people: state.collapsedPeople });
let lastRefs = [state.collapsedFolders, state.collapsedAllCals, state.collapsedPeople];
listeners.add((st) => {
  if (st.collapsedFolders === lastRefs[0] && st.collapsedAllCals === lastRefs[1] && st.collapsedPeople === lastRefs[2]) return;
  lastRefs = [st.collapsedFolders, st.collapsedAllCals, st.collapsedPeople];
  const now = JSON.stringify({ folders: st.collapsedFolders, allCals: st.collapsedAllCals, people: st.collapsedPeople });
  if (now === lastCollapse) return;
  lastCollapse = now;
  try { localStorage.setItem(COLLAPSE_KEY, now); } catch { /* private mode: folds last for this visit */ }
});

export function subscribe(fn) {
  listeners.add(fn);
  return () => listeners.delete(fn);
}

export function useStore(selector, equals) {
  const sel = selector || ((s) => s);
  const eq = equals || ((a, b) => a === b);
  const [, force] = useState(0);
  const valRef = useRef(sel(state));
  valRef.current = sel(state);
  useEffect(() => {
    const check = (s) => {
      const next = sel(s);
      if (!eq(valRef.current, next)) {
        valRef.current = next;
        force((n) => n + 1);
      }
    };
    const unsub = subscribe(check);
    // State may have changed between render and effect flush (fast fetches
    // resolve before preact schedules effects); catch up immediately.
    check(state);
    return unsub;
  }, []); // eslint-disable-line
  return valRef.current;
}

export function shallowEq(a, b) {
  if (a === b) return true;
  if (!a || !b || typeof a !== 'object' || typeof b !== 'object') return false;
  const ka = Object.keys(a), kb = Object.keys(b);
  if (ka.length !== kb.length) return false;
  for (const k of ka) if (a[k] !== b[k]) return false;
  return true;
}

// --- occurrence cache helpers ----------------------------------------------

// The fields the single-event record adds to a list occurrence, kept across
// window refreshes so an event you opened five minutes ago opens instantly
// again. Same list as api.js DETAIL_FIELDS; `full` marks the merge.
const RECORD_FIELDS = ['description', 'rrule', 'reminders', 'reminderSource', 'createdAt', 'updatedAt', 'tzid', 'uid', 'url', 'location', 'locationLat', 'locationLng', 'invite', 'styleJson'];

// Mark fetched record fields out of date: for one event (after editing it),
// or for all of them (undo, or the change cursor moved: something changed
// and it could be any of them). One behaviour for both (#300): the fields
// stay and are only marked stale; the next ensureFullOccurrence refetches
// and replaces them, an open event view refetches at once (EventPopover),
// and the editor fetches before seeding from a stale copy (EditorDrawer).
// Stripping them meant a description or the event's own time zone vanished
// from an open view until something happened to refetch it.
// Bumped whenever fetched records are marked out of date: a record asked
// for before then may hold what the change replaced (api.js).
let recordGen = 0;
export const recordGeneration = () => recordGen;

export function invalidateRecords(eventId = null) {
  recordGen++;
  let marked = false;
  for (const [id, occ] of state.occ) {
    if (occ.full && !occ.stale && (eventId === null || occ.eventId === eventId)) {
      state.occ.set(id, { ...occ, stale: true });
      marked = true;
    }
  }
  // Drawn again, so an open view sees the mark and refetches.
  if (marked) set({ occVersion: state.occVersion + 1 });
}
const OCCURRENCE_CACHE_MAX = 25000;

// The generation (docs/design/loading-model.md): this tab's name for the
// newest state of the user's events it knows the server has. A request is
// asked at the generation current then; what it brings is fresh only while
// that's still the current one. Moved by a save's refresh (api.js
// refreshWindow) and by the change check seeing the events part move
// (changecheck.js); everything held then stays held but is asked for again
// when next needed.
let generation = 0;
export const dataGeneration = () => generation;
export function newGeneration() { generation++; }

// Local changes not yet in a fetched answer (a drag, a resize, a Maybe, a
// delete), one mark per occurrence: {saves, known, until, landedUntil,
// instanceId, start, end, allDay}. saves are this occurrence's saves in the
// order made, each {before, copy, landed}: what it replaced and what it
// showed (null for a removal). known is what was held before the first of
// them. start and end are where the occurrence sits now (or sat, for a
// removal). until is PENDING while any save is on its way, then the
// generation an answer must be asked at to carry the last one that landed
// (localSaved). An answer asked earlier leaves the local copy, or its
// absence, alone: it would put the old version back, or bring a deleted one
// back to life (#183).
//
// Keyed by the event for a single event or an edited day of a series: its
// instanceId carries its start, which a move changes, so an answer carrying
// the move names it differently and was drawn beside the local copy. A
// series' own occurrence keeps its instanceId (series and day).
const PENDING = Infinity;
const local = new Map();
export function localKey(occ) {
  return (!occ.recurring || occ.isException) && occ.eventId != null ? 'e:' + occ.eventId : 'i:' + occ.instanceId;
}
function place(m, occ) {
  m.instanceId = occ.instanceId;
  m.start = occ.start;
  m.end = occ.end;
  m.allDay = occ.allDay;
}
function markLocal(before, copy) {
  const key = localKey(before);
  let m = local.get(key);
  if (!m) {
    m = { saves: [], known: before, until: PENDING, landedUntil: 0 };
    local.set(key, m);
  }
  m.saves.push({ before, copy, landed: false });
  m.until = PENDING;
  place(m, copy || before);
  recordGen++; // a record asked before this edit may hold what it replaced
}

// The mark and save an item names: what patchOccurrence or a removal
// returned for that save, or else (an instanceId, or another copy) the
// oldest save still on its way, or for a failure the newest.
function findSave(item, newest = false) {
  let m = null;
  if (typeof item === 'object') {
    m = local.get(localKey(item));
    const own = m && m.saves.find((x) => x.before === item);
    if (own) return [m, own];
  } else {
    for (const x of local.values()) if (x.instanceId === item || x.saves.some((v) => v.before.instanceId === item)) { m = x; break; }
  }
  if (!m) return null;
  const pending = m.saves.filter((x) => !x.landed);
  const save = newest ? pending[pending.length - 1] : pending[0];
  return save ? [m, save] : null;
}

/**
 * These local changes' saves landed: an answer asked from the next
 * generation carries them, once no later save of the same occurrence is
 * still on its way. Each item is what patchOccurrence or a removal returned
 * for the save (or its instanceId).
 */
export function localSaved(items) {
  for (const item of items) {
    const found = item && findSave(item);
    if (!found) continue;
    const [m, save] = found;
    save.landed = true;
    m.landedUntil = generation + 1;
    if (!m.saves.some((x) => !x.landed)) m.until = m.landedUntil;
  }
}

// Overlap as the server judges it, by instants (Events.php window): an
// all-day date is stored and sent as UTC midnight (0.9.16), so its "+00:00"
// start and end are exactly the instants the server compares. Anything
// wider (by local days, say) drops events the answer never carried, for any
// window not on local midnights (#184).
function overlaps(occ, s, e) {
  const t = new Date(occ.start).getTime();
  const end = occ.end ? new Date(occ.end).getTime() : occ.allDay ? t + 86400000 : t;
  return t < e && end > s;
}

/**
 * Merge a window answer asked at generation `gen`. Dropped, returning
 * false, when any of its stretch is held at a newer generation: it's older
 * than what's there. Otherwise everything held overlapping the stretch is
 * replaced by the answer (or gone, deleted elsewhere), except local changes
 * it can't carry and occurrences running into a stretch held from a newer
 * answer, and the stretch is held at `gen`.
 */
export function mergeWindow(startISO, endISO, events, gen = generation, tag = null) {
  const s = new Date(startISO).getTime();
  const e = new Date(endISO).getTime();
  if (state.loadedRanges.some((r) => r.gen > gen && r.start < e && r.end > s)) return false;
  // By occurrence, too: an event running from this stretch into one held
  // from a newer answer is as that answer had it, there or gone (deleted
  // elsewhere). This older answer neither replaces nor removes it, and
  // doesn't bring back its own copy.
  const newer = state.loadedRanges.filter((r) => r.gen > gen);
  const newerHas = (occ) => newer.some((r) => overlaps(occ, r.start, r.end));
  // A local change this answer carries ends here; one it can't stays. It
  // carries it where it covers the local place, or names the event
  // anywhere (moved since, elsewhere): then its copy stands, not the local one.
  const named = new Set(events.map(localKey));
  for (const [key, m] of local) {
    if (m.until > gen) continue;
    if (named.has(key)) {
      if (!overlaps(m, s, e)) state.occ.delete(m.instanceId);
      local.delete(key);
    } else if (overlaps(m, s, e)) local.delete(key);
  }
  // Drop cached occurrences overlapping the window, then reinsert, carrying
  // fetched record fields over from the previous copy (invalidate first
  // when the refresh follows an edit of that event, see actions.js).
  // An event opened from outside the window (Activity, a notification, a
  // trip) can be on a hidden calendar, which the window never returns:
  // dropping it here left its open panel blank. It stays while it is open.
  const open = state.popover && state.popover.instanceId;
  const kept = open && state.occ.get(open)?._held && !events.some((ev) => ev.instanceId === open) ? open : null;
  const prior = new Map();
  for (const [id, occ] of state.occ) {
    if (id === kept || local.has(localKey(occ))) continue;
    if (overlaps(occ, s, e) && !newerHas(occ)) {
      if (occ.full) prior.set(id, occ);
      state.occ.delete(id);
    }
  }
  for (const ev of events) {
    if (local.has(localKey(ev)) || newerHas(ev)) continue;
    const p = prior.get(ev.instanceId);
    if (p) {
      const merged = { ...ev, full: true };
      if (p.stale) merged.stale = true; // carried fields still need their refetch
      for (const k of RECORD_FIELDS) if (k in p && !(k in ev)) merged[k] = p[k];
      state.occ.set(ev.instanceId, merged);
    } else {
      state.occ.set(ev.instanceId, ev);
    }
  }
  holdRange(s, e, gen, tag);
  set({ occVersion: state.occVersion + 1 });
  return true;
}

// Older than any generation: what a cached answer is held at, so it is
// never fresh and every answer from the server replaces it.
const CACHED_GEN = -1;

/**
 * A window answer the service worker gave from its cache (#297): it may be
 * from before a change made here or anything fetched since, so it is older
 * than everything held. It only fills: the stretches nothing holds are held
 * from it, and of its events only those nothing here knows of are added.
 * One held already (in a held stretch, there or gone; opened on its own;
 * a local change) stays as it is. What it fills is never fresh, so it is
 * asked for again when next needed.
 */
export function fillWindow(startISO, endISO, events) {
  const s = new Date(startISO).getTime();
  const e = new Date(endISO).getTime();
  const held = [...state.loadedRanges];
  const gaps = missingRanges(s, e, held);
  for (const ev of events) {
    if (!gaps.some((g) => overlaps(ev, g.start, g.end))) continue;
    if (state.occ.has(ev.instanceId) || local.has(localKey(ev)) || held.some((r) => overlaps(ev, r.start, r.end))) continue;
    state.occ.set(ev.instanceId, ev);
  }
  for (const g of gaps) holdRange(g.start, g.end, CACHED_GEN);
  if (gaps.length) set({ occVersion: state.occVersion + 1 });
}

/**
 * The server said [s, e) is unchanged (a 304 to the tag it was held
 * under, #16): what's held there is what the server would send now, so it
 * stays as it is and is held at `gen`, as an answer merged at `gen` would
 * be. Dropped, returning false, when any of the stretch is held at a newer
 * generation, as mergeWindow drops an answer older than what's there.
 */
export function keepWindow(startISO, endISO, gen = generation, tag = null) {
  const s = new Date(startISO).getTime();
  const e = new Date(endISO).getTime();
  if (state.loadedRanges.some((r) => r.gen > gen && r.start < e && r.end > s)) return false;
  holdRange(s, e, gen, tag);
  return true;
}

/**
 * The ETag every answer holding [s, e) carried, when the stretch is held
 * whole (at any generation) and all of it under one tag; null otherwise.
 * fetchRange sends it as If-None-Match, so a 304 means exactly that what's
 * held is what the server would send now. A stretch held in part, or from
 * answers with different tags, is asked for plainly: a 304 to it could
 * only say some of it is current.
 */
export function heldTag(s, e) {
  if (missingRanges(s, e, state.loadedRanges).length) return null;
  let tag = null;
  for (const r of state.loadedRanges) {
    if (r.start >= e || r.end <= s) continue;
    if (!r.tag || (tag !== null && r.tag !== tag)) return null;
    tag = r.tag;
  }
  return tag;
}

// [s, e) is now held at gen, in place of whatever covered it before, under
// the tag its answer carried (null when it carried none).
function holdRange(s, e, gen, tag = null) {
  const out = [];
  for (const r of state.loadedRanges) {
    for (const piece of missingRanges(r.start, r.end, [{ start: s, end: e }])) out.push(heldRange(piece.start, piece.end, r.gen, r.tag));
  }
  out.push(heldRange(s, e, gen, tag));
  state.loadedRanges = mergeRanges(out);
}

// One entry of loadedRanges: the tag only when the answer carried one.
const heldRange = (start, end, gen, tag) => (tag ? { start, end, gen, tag } : { start, end, gen });

// The view cache used to grow for the lifetime of the tab as someone scrolled
// through time. Every top-level render then mapped and sorted that complete
// history. Once the hard ceiling is crossed, keep the just-completed window
// (plus local changes not yet in an answer) and make older dates fetchable
// again. The server admits fewer rows than this for one window, so normal
// navigation retains its nearby cache and never reaches the fallback
// trimming loop. What stays marked loaded is what was held of the window.
export function pruneOccurrenceCache(startISO, endISO, {
  max = OCCURRENCE_CACHE_MAX,
  activeWindow = null,
} = {}) {
  if (activeWindow && (activeWindow.start !== startISO || activeWindow.end !== endISO)) return 'stale';
  if (state.occ.size <= max) return false;
  const s = new Date(startISO).getTime();
  const e = new Date(endISO).getTime();
  let active = 0;
  for (const occ of state.occ.values()) {
    if (local.has(localKey(occ))) { active++; continue; }
    const a = new Date(occ.start).getTime();
    const b = new Date(occ.end).getTime();
    if (a < e && b > s) active++;
  }
  // Never silently evict part of a range and then call that range complete.
  // This is defensive against a stale/newer server with a looser response
  // cap; current servers admit far fewer than this in one client window.
  if (active > max) {
    for (const [id, occ] of [...state.occ]) if (!local.has(localKey(occ))) state.occ.delete(id);
    state.loadedRanges = [];
    set({ occVersion: state.occVersion + 1 });
    return 'limited';
  }
  for (const [id, occ] of state.occ) {
    if (local.has(localKey(occ))) continue;
    const a = new Date(occ.start).getTime();
    const b = new Date(occ.end).getTime();
    if (!(a < e && b > s)) state.occ.delete(id);
  }
  state.loadedRanges = state.loadedRanges
    .map((range) => heldRange(Math.max(s, range.start), Math.min(e, range.end), range.gen, range.tag))
    .filter((range) => range.end > range.start);
  set({ occVersion: state.occVersion + 1 });
  return 'pruned';
}

/** The stretch held around this instant, however recently each part of it was fetched; null when it isn't held. */
export function heldStretch(t) {
  const sorted = [...state.loadedRanges].sort((a, b) => a.start - b.start);
  let cur = null;
  for (const r of sorted) {
    if (cur && r.start <= cur.end) cur.end = Math.max(cur.end, r.end);
    else if (cur && cur.start <= t && cur.end > t) break;
    else cur = { start: r.start, end: r.end };
  }
  return cur && cur.start <= t && cur.end > t ? cur : null;
}

/** What's held and current: the loaded stretches asked for at this generation. Fetching asks for the rest. */
export function freshRanges() {
  return state.loadedRanges.filter((r) => r.gen === generation).map((r) => ({ start: r.start, end: r.end }));
}

/**
 * The parts of [s, e) not already covered by `have` (ms epochs).
 *
 * Scrolling asks for a fresh window centred on wherever the viewport landed,
 * so consecutive demands overlap almost completely — a five-month window
 * shifted by one month is 80% of what we just fetched. Asking only for the
 * gap turns each of those into roughly a single month, which is what keeps a
 * fling from queueing a dozen multi-thousand-occurrence responses and
 * starving the frame loop (GH #14).
 *
 * Pure and exported for tests: `have` is any list of {start, end}, and the
 * result is the ascending, non-overlapping remainder.
 */
export function missingRanges(s, e, have) {
  if (!(e > s)) return [];
  const sorted = [...have].filter((r) => r.end > s && r.start < e).sort((a, b) => a.start - b.start);
  const gaps = [];
  let cursor = s;
  for (const r of sorted) {
    if (r.start > cursor) gaps.push({ start: cursor, end: Math.min(r.start, e) });
    cursor = Math.max(cursor, r.end);
    if (cursor >= e) break;
  }
  if (cursor < e) gaps.push({ start: cursor, end: e });
  return gaps;
}

// Loaded stretches touching or overlapping at the same generation become one.
function mergeRanges(ranges) {
  const sorted = [...ranges].sort((a, b) => a.start - b.start);
  const out = [];
  for (const r of sorted) {
    const last = out[out.length - 1];
    // One stretch only when held alike: at one generation and under one
    // tag, so heldTag can read the tag off the stretch (#16).
    if (last && r.start <= last.end && r.gen === last.gen && (r.tag || null) === (last.tag || null)) last.end = Math.max(last.end, r.end);
    else out.push({ ...r });
  }
  return out;
}

// An occurrence fetched on its own, to open (a notification's link): fields
// arriving, not a change, so it gets no local mark (patchOccurrence), and
// holds no stretch: it may come from a fetch that includes hidden ones, and
// its stretch is still loaded in full when a view needs it (mergeWindow).
export function insertOccurrence(occ) {
  // Already on the calendar from a window: refresh its fields and keep it
  // there. Only one the windows don't hold (another stretch, or hidden by a
  // filter) is "held", shown just while its panel is open (App.js).
  const cur = state.occ.get(occ.instanceId);
  state.occ.set(occ.instanceId, cur && !cur._held ? { ...cur, ...occ } : { ...occ, _held: true });
  set({ occVersion: state.occVersion + 1 });
}

// What counts as an edit of an event, decided here and nowhere else (the
// loading model's Local Changes): a patch is a change made here, shown at
// once and marked local until its save lands (localSaved) and an answer
// carries it, or it fails and restoreOccurrence puts back what was there.
// Fields that arrived or were found (an event's full record, map
// coordinates) are not a change: edit: false, no mark, since a mark holds
// the occurrence against the next refresh (#184: hovering an event froze it
// until the next change). Returns what it replaced: the save's own name for
// localSaved and restoreOccurrence.
export function patchOccurrence(instanceId, patch, { edit = true } = {}) {
  const occ = state.occ.get(instanceId);
  if (!occ) return null;
  const before = { ...occ };
  const next = { ...occ, ...patch };
  state.occ.set(instanceId, next);
  if (edit) markLocal(before, next);
  set({ occVersion: state.occVersion + 1 });
  return before;
}

/**
 * A save that failed (before: what patchOccurrence or the removal returned
 * for it). The occurrence shows what the saves still standing showed: a
 * later one's copy, one that landed, or else what was held before any of
 * them. With none of them landed, that's the server's own copy, not a
 * local change, so the next answer may replace it; one that landed holds
 * until an answer carries it.
 */
export function restoreOccurrence(instanceId, before) {
  const found = before ? findSave(before, true) : null;
  if (!found) {
    if (before) state.occ.set(instanceId, before);
    else state.occ.delete(instanceId);
    set({ occVersion: state.occVersion + 1 });
    return;
  }
  const [m, save] = found;
  const newest = m.saves[m.saves.length - 1] === save;
  m.saves.splice(m.saves.indexOf(save), 1);
  if (newest) {
    const last = m.saves[m.saves.length - 1];
    const shown = last ? last.copy : m.known;
    if (shown) state.occ.set(save.before.instanceId, shown);
    else state.occ.delete(save.before.instanceId);
    place(m, shown || save.before);
  }
  if (!m.saves.some((x) => !x.landed)) {
    if (m.saves.length) m.until = m.landedUntil;
    else local.delete(localKey(save.before));
  }
  set({ occVersion: state.occVersion + 1 });
}

/** One occurrence taken off here, before its save: a local change until an answer carries it. */
export function removeOccurrence(instanceId) {
  const occ = state.occ.get(instanceId);
  if (!occ) return null;
  state.occ.delete(instanceId);
  markLocal(occ, null);
  set({ occVersion: state.occVersion + 1 });
  return occ;
}

export function removeOccurrencesOfEvent(eventId) {
  const removed = [];
  for (const [id, occ] of state.occ) {
    if (occ.eventId === eventId) { removed.push(occ); state.occ.delete(id); markLocal(occ, null); }
  }
  set({ occVersion: state.occVersion + 1 });
  return removed;
}

/**
 * The server's own copy of one event in no series, read after it stored
 * what Google Calendar holds (googlechange.js, at a question): every copy
 * of the event held here goes and this one stands, wherever it now falls,
 * so no window has to cover the day the event was shown on for the old
 * copy to go. Arrived, not a change: no local mark. An open panel, and an
 * editor's way back to it, follow the event to its instanceId now (its
 * start is in it); an open editor's form is not touched (sameOpening).
 *
 * `saved`: the copy is a save's answer (googlechange.js, on a 200 that
 * carries the event). It stands as a change that landed, so only a window
 * asked after the save replaces it, never one already on its way. While a
 * save of the event made here is still on its way (a second drag), that
 * save's copy is newer than this answer, and nothing changes.
 */
export function adoptEvent(occ, { saved = false } = {}) {
  if (!occ || occ.eventId == null) return;
  if (saved) {
    const m = local.get(localKey(occ));
    if (m && m.saves.some((x) => !x.landed)) return;
  }
  const old = new Set();
  let was = null;
  for (const [id, o] of state.occ) if (o.eventId === occ.eventId) { old.add(id); was = was || o; state.occ.delete(id); }
  const copy = { ...occ, full: true };
  state.occ.set(occ.instanceId, copy);
  if (saved) {
    const before = was || copy;
    markLocal(before, copy);
    localSaved([before]);
  }
  recordGen++; // a record asked before this holds what it replaced
  const patch = { occVersion: state.occVersion + 1 };
  const follow = (p) => (p && old.has(p.instanceId) ? { ...p, instanceId: occ.instanceId } : p);
  if (state.popover && old.has(state.popover.instanceId)) patch.popover = follow(state.popover);
  if (state.editor && state.editor.returnTo && old.has(state.editor.returnTo.instanceId)) patch.editor = { ...state.editor, returnTo: follow(state.editor.returnTo) };
  set(patch);
}

let toastSeq = 0;
// opts: title (the item's name, a first line above text), undo (the
// journal entries its Undo undoes), error, duration, and an optional action prompt
// (actionLabel + onAction, with dismissLabel replacing the ✕ dismiss).
// How long a toast stays (0.6.2): ten seconds when it offers Undo, so there
// is time to read it and reach the button; six for a plain notice. The toast
// draws its countdown and leaves when that animation ends (Toasts.js); the
// timer below is the backstop for a browser that runs no animation.
// opts.undo: the journal entries the toast's change made (entriesOf on its
// request's answer); its Undo undoes exactly those, and shows only when
// there are some.
export function toast(text, opts = {}) {
  const id = ++toastSeq;
  const undo = Array.isArray(opts.undo) ? opts.undo : [];
  const duration = opts.duration || (undo.length ? 10000 : 6000);
  set({
    toasts: [...state.toasts, {
      id, text, duration,
      title: opts.title || null,
      undo,
      undoable: undo.length > 0,
      // Shown where Undo would be, for a write that has no undo (Google).
      note: opts.note || null,
      error: !!opts.error,
      actionLabel: opts.actionLabel || null,
      onAction: opts.onAction || null,
      // Multiple choices in one toast: [{label, run}]. Rendered before the
      // dismiss control; each dismisses the toast, then runs.
      actions: Array.isArray(opts.actions) ? opts.actions : null,
      dismissLabel: opts.dismissLabel || null,
      // A line under the text: what else changed in Google Calendar and
      // stayed, from a 200's `kept` (googlechange.js keptOf). It names
      // Google Calendar itself unless the text above already does, so it
      // never says "there" about nothing. Null: the toast as always.
      kept: keptWords(opts.kept, { there: /Google Calendar/.test(String(text)) }),
    }],
  });
  setTimeout(() => {
    set({ toasts: state.toasts.filter((t) => t.id !== id) });
  }, duration + 1500);
  return id;
}

export function dismissToast(id) {
  set({ toasts: state.toasts.filter((t) => t.id !== id) });
}

// CalendarMeta map for bettercal-ui: {id: {color, name, visible}}.
export function calendarMeta() {
  const meta = {};
  // editable and provider are what the grids' drags check: whether an event
  // can be copied with Option/Alt or dropped onto a sidebar calendar or
  // person. Without them every event read as a feed's and those drops did
  // nothing (broken when Google write-through arrived). reschedulable says a
  // read-only calendar's events can still be moved (a plugin's). kind and pluginId
  // let an event from a calendar subscribed by web address wear its link.
  for (const c of state.calendars) {
    meta[c.id] = { color: c.color, name: c.name, visible: c.visible, editable: !!c.editable, reschedulable: !!c.reschedulable, provider: c.provider || null, kind: c.kind, pluginId: c.pluginId || null };
  }
  return meta;
}
