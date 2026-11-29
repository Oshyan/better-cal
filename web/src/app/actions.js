// Mutations with optimistic apply + rollback, and view/navigation actions.

import {
  state, set, toast, patchOccurrence, restoreOccurrence, localSaved,
  removeOccurrence, removeOccurrencesOfEvent, invalidateRecords,
} from './store.js';
import { api, entriesOf, refreshWindow, loadCalendars, loadPeople, loadReviewCount, writeCalendars, writeCalendarVisibility } from './api.js';
import { adoptSettings } from './settings.js';
import { discardEditorWithUndo, clearQuickAddText } from './drafts.js';
import { localTz, todayKey, addDaysKey, occDayKey, pad, parseISO, toISOWithOffset, addDaysDate, dateOfDayKey } from '../lib/dates.js';
import { hereKeyOf } from '../lib/viewpos.js';
import { glideActive } from '../lib/glide.js';
import { repeatSentence } from '../lib/repeat.js';
import { shiftOccurrenceDays } from '../ui/monthmath.js';
import { extendTripSpan } from '../ui/trips.js';
import { dayStepList } from '../ui/daysteps.js';
import { REL_KINDS, showRelFromConfig } from '../lib/relfilter.js';
import { VIEW_LABELS } from './commanddefs.js';
import { timeChange, listWords } from '../lib/changeline.js';
import { openSeriesChange, seriesPlans, planOfError } from './serieschange.js';
import { seriesScopes } from './scopes.js';
import { sendEventChange, CANCELLED, keptOf, failWords, sameItem } from './googlechange.js';
import { stoppedWords, whereWords, useSeriesWords, stillOwnWords } from '../lib/planwords.js';

// Split sits last so the number keys of the older views stay where they were.
export const VIEWS = ['month', 'weeks3', 'weeks2', 'week', 'day', 'agenda', 'split'];

// The roster the toolbar actually shows: narrow viewports drop the multiweek
// views ([Overview] [Week] [Day] [Agenda]). v-cycle and the 1-6 keys follow
// this list, not the full VIEWS constant.
export function rosterViews() {
  return state.viewportNarrow ? VIEWS.filter((v) => v !== 'weeks3' && v !== 'weeks2') : VIEWS;
}

// Overview mode for the month slot: full month grid or the 3-day ribbon.
// Desktop (wide viewport) always renders the full month; the persisted
// overviewMode setting is mobile-only. The single desktop exception is the
// pure responsive fallback: when the calendar area itself is too narrow for
// 7 columns (viewAreaNarrow, fed by a ResizeObserver in App), the ribbon
// takes over automatically. Narrow viewports (<= 800px) honor the setting,
// defaulting to the 3-day ribbon when unset.
export function effectiveOverviewMode() {
  if (!state.viewportNarrow) {
    return state.viewAreaNarrow ? '3day' : 'month';
  }
  return state.settings.overviewMode === 'month' ? 'month' : '3day';
}

// Pick an overview mode from the mobile Overview dropdown: optimistic local
// apply, persisted through the settings endpoint (overviewMode).
export function setOverviewMode(mode) {
  // From where you are, as a view switch does (#184).
  const anchor = hereKey();
  set({
    settings: { ...state.settings, overviewMode: mode },
    view: 'month',
    anchor,
    visibleMonth: { year: Number(anchor.slice(0, 4)), month: Number(anchor.slice(5, 7)) },
    visibleDays: null,
    scrollSeq: state.scrollSeq + 1,
  });
  api('/settings', { method: 'PATCH', body: { overviewMode: mode } })
    .catch((e) => toast('Could not save view choice: ' + e.message, { error: true }));
}

// --- navigation -------------------------------------------------------------

// Whether the view has arrived where the last move (Today, an arrow, a jump,
// a view switch) sent it. Views report the days they show (visibleDays), and
// anchorSeen records the move (scrollSeq) after which they first showed the
// anchor; a report from before the latest move, or from the view you left,
// never counts. The month grid glides to a near target (lib/glide.js), and
// the anchor comes on screen a little before the glide ends, so until the
// grid says it has stopped, it is still on its way. This is the one reading
// of "on the way": where you are, and what a step starts from, follow it.
export function arrived() {
  return state.anchorSeen === state.scrollSeq && !glideActive();
}

// Where you are (lib/viewpos.js): the anchor until the view has arrived
// there, and while it is on screen; the middle of the screen once you've
// scrolled it off.
export function hereKey() {
  return hereKeyOf(state.anchor, state.visibleDays, arrived());
}

const monthOf = (dayKey) => ({ year: Number(dayKey.slice(0, 4)), month: Number(dayKey.slice(5, 7)) });

export function setView(view) {
  const anchor = hereKey();
  // The month too: until the new view reports what it shows, the mini-month
  // and the label otherwise stayed on the old view's month (#183).
  set({ view, anchor, visibleMonth: monthOf(anchor), visibleDays: null, scrollSeq: state.scrollSeq + 1 });
}

export function cycleView() {
  const roster = rosterViews();
  const i = roster.indexOf(state.view);
  setView(roster[(i + 1) % roster.length]);
}

// Today and the arrows glide the month grid to where they land when it is
// near (MonthGrid); anything else (jump to date, search) moves at once.
function glideTo(anchor) {
  const seq = state.scrollSeq + 1;
  set({ anchor, scrollSeq: seq, glideSeq: seq });
}

export function goToday() {
  glideTo(todayKey());
}

export function navigate(days) {
  const anchor = addDaysKey(hereKey(), days);
  // The month-grid views glide, as Today and the month arrows do: the 2- and
  // 3-week arrows and the arrow keys cut straight to the new rows (#184).
  if (state.view === 'month' || state.view === 'weeks2' || state.view === 'weeks3') { glideTo(anchor); return; }
  set({ anchor, scrollSeq: state.scrollSeq + 1 });
}

// Toolbar chevron step, sized to the current view: month and agenda step by
// month, multiweek by its week count, week by week, day by day.
export function stepAnchor(dir) {
  const v = state.view;
  if (v === 'day') return navigate(dir);
  if (v === 'week') return navigate(7 * dir);
  if (v === 'weeks2') return navigate(14 * dir);
  if (v === 'weeks3') return navigate(21 * dir);
  const from = stepMonth();
  const k = from.year * 12 + (from.month - 1) + dir;
  const y = Math.floor(k / 12);
  const m = ((k % 12) + 12) % 12 + 1;
  // Mid-month in the month grid (jumpAnchorFor): landing on the 1st left the
  // outgoing month dominant in a tall window, so the label, and the next
  // step computed from it, stayed put and Next did nothing.
  glideTo(jumpAnchorFor(y + '-' + pad(m) + '-01', 'month'));
}

// The month a Next or Prev steps from: the one the view names
// (visibleMonth), once it has arrived there; until then the anchor's, where
// it is going, so a second press mid-glide steps on from the first (#185).
// A view whose window can't frame a month names another month than the one
// gone to even then: the phone's 3-day ribbon shows about two weeks, so a
// 1st landed on still read as the month before, and the next press aimed at
// the same 1st; the agenda's list shows the next month's events for a month
// with nothing in it, so Prev into it and Prev again went to the same month
// (#184). There the anchor's month stands while the anchor is on screen.
function stepMonth() {
  const anchorMonth = monthOf(state.anchor);
  if (!arrived()) return anchorMonth;
  const framesMonth = state.view === 'month' && effectiveOverviewMode() !== '3day';
  if (!framesMonth && hereKey() === state.anchor) return anchorMonth;
  return state.visibleMonth || anchorMonth;
}

// Where a jump should actually land, given how much of a date was asked for.
//
// Asking for a whole month and landing on its 1st frames the month badly: the
// grid centres the anchor's ROW, so the 1st sitting mid-view means most of
// what you see is the month before, and the toolbar label — which reports the
// dominant month across the visible rows — can legitimately name that earlier
// month. Anchoring mid-month instead frames the requested month and makes the
// label agree, because now it genuinely is the dominant one.
//
// Only for the grid views. In day/week/agenda "June" means the start of June,
// not the middle of it.
export function jumpAnchorFor(dayKey, granularity) {
  if (granularity !== 'month' && granularity !== 'year') return dayKey;
  if (!['month', 'weeks3', 'weeks2'].includes(state.view)) return dayKey;
  // The phone's 3-day ribbon shows a few days, not a month: mid-month hid
  // the 1st through about the 8th (#183).
  if (state.view === 'month' && effectiveOverviewMode() === '3day') return dayKey;
  return dayKey.slice(0, 8) + '15';
}

// A typed jump (parseJumpTarget): switch to the view it names, if this screen
// has that view, then go to the day, framed for the view it lands in. On a
// phone "month" and "3 day" pick the overview mode, as the view menu does.
export function jumpToTarget({ dayKey, granularity, view }) {
  if (jumpViewApplies(view)) {
    if (state.viewportNarrow && (view === 'month' || view === '3day')) setOverviewMode(view);
    else set({ view });
  }
  jumpToDate(jumpAnchorFor(dayKey, granularity));
}

// Whether a view a jump names exists on this screen (3 weeks isn't on a
// phone, 3 day is only on a phone); one that doesn't is ignored.
export function jumpViewApplies(view) {
  if (!view) return false;
  if (view === '3day') return !!state.viewportNarrow;
  return rosterViews().includes(view);
}

// " in day view", for a jump's preview, or '' when it stays in this view.
export function jumpViewPhrase(view) {
  if (!jumpViewApplies(view)) return '';
  const label = view === '3day' ? '3 day' : (VIEW_LABELS[view] || view).toLowerCase();
  return ' in ' + label + ' view';
}

export function jumpToDate(dayKey, flashId) {
  set({
    anchor: dayKey,
    scrollSeq: state.scrollSeq + 1,
    searchOpen: false,
    flashId: flashId || null,
  });
  if (flashId) {
    // Give the view a moment to render the target, then flash it.
    setTimeout(() => {
      const el = document.querySelector(`[data-instance="${CSS.escape(flashId)}"]`);
      if (el) {
        el.classList.add('bc-flash');
        setTimeout(() => el.classList.remove('bc-flash'), 2100);
      }
      set({ flashId: null });
    }, 220);
  }
}

export function closeOverlays() {
  // An event (or group) opened from a day's list closes on its own, back to
  // the list it came from, one layer at a time (#183).
  if ((state.popover || state.groupPopover) && state.expandedDay && !state.editor) {
    set({ popover: null, groupPopover: null, deletePrompt: null, attendPrompt: null });
    return true;
  }
  if (state.popover || state.groupPopover || state.editor || state.expandedDay ||
      state.searchOpen || state.quickAddOpen || state.jumpOpen || state.shortcutsOpen ||
      state.createDrawer || state.moveDialog) {
    // An editor with entered data closes like anything else; the draft is
    // durable and the toast's Undo puts it back. No dialog to read.
    if (state.editor && state.editorDirty) {
      discardEditorWithUndo();
    }
    // Quick add says "Esc to cancel" and means it: a dismissed line must not
    // come back at the next boot (drafts.js restores whatever is still saved).
    if (state.quickAddOpen) clearQuickAddText();
    set({
      popover: null, groupPopover: null, editor: null, expandedDay: null, deletePrompt: null, attendPrompt: null,
      searchOpen: false, quickAddOpen: false, jumpOpen: false, shortcutsOpen: false,
      editorDirty: false, createDrawer: null, moveDialog: null,
    });
    return true;
  }
  return false;
}

// Open the full detail view for one occurrence, replacing lighter overlays.
export function openDetail(instanceId) {
  // An event's full view is the side panel on a desktop (0.5.5) and the
  // sheet on a phone (0.6.9), for trips too (0.7.0). The old full-page view
  // is gone (0.7.2).
  const occ = state.occ.get(instanceId);
  set({ popover: { instanceId, anchorRect: null, dayKey: occ ? occDayKey(occ) : undefined }, groupPopover: null, expandedDay: null });
}

// Step the open event (sheet or panel) to the previous or next event of the
// day being browsed ([ and ] on desktop).
// Edit from an open event (0.7.3): the editor remembers that event so that
// leaving without saving (Back, the close button, Cancel) returns to it.
export function editFromView(occ) {
  const pop = state.popover;
  set({ popover: null, editor: { mode: 'edit', occ, returnTo: pop ? { ...pop, anchorRect: null } : null } });
}

// What closing the editor without saving opens again: the event it was
// opened from, if any.
export function editorReturn(editor) {
  return editor && editor.returnTo ? { popover: editor.returnTo } : {};
}

// "‹ Trip" / "‹ Search" on an event opened from one (0.7.0, 0.7.3), and the
// phone's Back from it: return to that trip, or to the search results.
export function goBackTo(back) {
  if (back.search) set({ popover: null, searchOpen: true, searchRestore: true });
  else set({ popover: { instanceId: back.instanceId, anchorRect: null } });
}

export function stepPopoverSameDay(dir) {
  const pop = state.popover;
  if (!pop) return false;
  const occ = state.occ.get(pop.instanceId);
  if (!occ) return false;
  const dayKey = pop.dayKey || occDayKey(occ);
  const pin = pop.pin || pop.instanceId;
  const list = sameDayList(occ, dayKey, pin);
  const i = list.findIndex((o) => o.instanceId === occ.instanceId);
  const target = i >= 0 ? list[i + dir] : null;
  if (!target) return false;
  set({ popover: { ...pop, pin, instanceId: target.instanceId, dayKey } });
  return true;
}

// One day's occurrences to step through (ui/daysteps.js): what the views
// show that day, plus the open event and the one the sheet was opened on.
// `anchorDay` pins the day being browsed: without it, stepping onto a
// multi-day event would re-derive the day from THAT event's start and walk
// off to another day mid-navigation.
export function sameDayList(occ, anchorDay, pin = null) {
  return dayStepList(state.occ.values(), {
    dayKey: anchorDay || occDayKey(occ),
    calendars: state.calendars,
    showRel: state.showRel || {},
    keep: [occ.instanceId, pin],
  });
}


// --- reschedule mode (PRD 5.9) -----------------------------------------------

// Enter the dedicated reschedule mode for one occurrence: the event is
// immediately grabbed into a pointer-following ghost and the popover closes.
// Feed events are read-only upstream, so the mode only opens for local events.
// Recurring events are rescheduled as this occurrence only (scope "this",
// applied by moveEvent on confirm).
export function enterReschedule(instanceId) {
  const occ = state.occ.get(instanceId);
  if (!occ) return;
  const cal = state.calendars.find((c) => c.id === occ.calendarId);
  if (cal && !cal.editable && !cal.reschedulable) return;
  set({
    reschedule: { instanceId, grabbed: true },
    popover: null,
    groupPopover: null,
    expandedDay: null,
    editor: null,
  });
}

export function exitReschedule() {
  if (state.reschedule) set({ reschedule: null });
}

// --- event mutations --------------------------------------------------------

// A write to an event on a Google calendar goes to Google and lands back
// from Google's answer, so those toasts say where the change went. Its Undo
// is a second write to Google; a change made here alone (a trip link,
// Planned, tags) undoes here as on a local calendar (server: GoogleUndo,
// Undo::heldHereAlone).
export function googleBacked(occ) {
  const cal = state.calendars.find((c) => c.id === occ.calendarId);
  return !!(cal && cal.provider === 'google');
}
// A plugin calendar whose times go back to their source (Fibery, say): the
// plugin's name for the toast, or null for any other calendar.
export function pluginBacked(occ) {
  const cal = state.calendars.find((c) => c.id === occ.calendarId);
  return cal && cal.reschedulable ? (cal.pluginName || 'its source') : null;
}
// At Google every change undoes like any other: one event or occurrence by
// its inverse, a whole series by sending it back as it was. A scope chooser
// for a Google series says where the change goes.
export const GOOGLE_SERIES_NOTE = 'Goes to Google Calendar';
export const NO_UNDO = "Can't be undone";

// Undo toasts name the item on their first line and say what happened to it
// on the second, with the change itself when it's short ("Moved · Nov 6 →
// Nov 17"), so Undo never has to be taken on trust.
function itemName(occ) { return (occ && occ.title) || 'Untitled event'; }
function said(what, change) { return change ? what + ' · ' + change : what; }
// Which occurrences of a series a change took, said only when it isn't the
// one the action assumes (a drag takes this one; a calendar move, all).
function seriesWords(occ, scope, usual) {
  if (!occ || !occ.recurring || !scope || scope === usual) return '';
  return scope === 'all' ? ' (all events)' : scope === 'following' ? ' (this and following)' : ' (this occurrence)';
}
export function googleCalendar(calendarId) {
  const cal = state.calendars.find((c) => c.id === calendarId);
  return !!(cal && cal.provider === 'google');
}

function scopeFields(occ, scope) {
  // Recurring edits from direct manipulation target this occurrence unless a
  // scope chip chose otherwise. instanceStart is the occurrence's own start
  // value (never derived from the opaque instanceId).
  return occ.recurring ? { scope: scope || 'this', instanceStart: occ.start } : {};
}

// After a move/resize lands, an event that now sits entirely outside its
// trip's span deserves a nudge: it silently stays attached otherwise, and
// both readings ("the trip runs longer than I thought" and "this left the
// trip") are common enough that neither should be assumed.
function maybePromptTripExit(occ, newStart, newEnd) {
  const link = occ.containers && occ.containers[0];
  if (!link) return;
  const trip = [...state.occ.values()].find((o) => o.isContainer && o.eventId === link.eventId);
  if (!trip) return;
  const s = parseISO(newStart).getTime();
  const e = parseISO(newEnd).getTime();
  const ts = parseISO(trip.start).getTime();
  const te = parseISO(trip.end).getTime();
  if (e > ts && s < te) return; // still overlaps the trip
  toast('Now outside ' + (trip.title || 'its trip'), {
    title: itemName(occ),
    duration: 12000,
    actions: [
      {
        label: 'Extend trip',
        run: () => {
          const ext = extendTripSpan(trip, { ...occ, start: newStart, end: newEnd });
          if (!ext) return;
          sendEventChange(trip, '/events/' + trip.eventId, 'PATCH', { start: ext.start, end: ext.end })
            .then((saved) => {
              if (saved === CANCELLED) return;
              toast(said('Extended' + whereWords(googleBacked(trip)), timeChange(trip, { ...ext, allDay: trip.allDay })), { title: itemName(trip), undo: entriesOf(saved), kept: keptOf(saved) });
              refreshWindow();
            })
            .catch((err) => toast(failWords('Extend failed: ', err), { error: true }));
        },
      },
      { label: 'Remove from trip', run: () => detachFromTrip(trip.eventId, occ) },
    ],
    dismissLabel: 'Keep',
  });
}

// A drag's or a Maybe's own copy taken off once: by the question, which then
// shows what the server stored (googlechange.js), or by a failure, but not
// by both, or the failure would put back the copy from before the action.
function revertOnce(instanceId, before) {
  let done = false;
  return () => { if (!done) { done = true; restoreOccurrence(instanceId, before); } };
}

export async function moveEvent({ instanceId, newStart, newEnd, scope }) {
  const occ = state.occ.get(instanceId);
  if (!occ) return false;
  const before = patchOccurrence(instanceId, { start: newStart, end: newEnd });
  const revert = revertOnce(instanceId, before);
  try {
    const saved = await sendEventChange(occ, '/events/' + occ.eventId, 'PATCH',
      { start: newStart, end: newEnd, ...scopeFields(occ, scope) }, { revert });
    if (saved === CANCELLED) return false;
    localSaved([before]);
    const viaPlugin = pluginBacked(occ);
    const verb = (viaPlugin ? 'Moved in ' + viaPlugin : 'Moved') + seriesWords(occ, scope || 'this', 'this') + whereWords(!viaPlugin && googleBacked(occ));
    toast(said(verb, timeChange(before, { start: newStart, end: newEnd, allDay: before.allDay })), { title: itemName(occ), undo: entriesOf(saved), note: NO_UNDO, kept: keptOf(saved) });
    refreshWindow();
    maybePromptTripExit(occ, newStart, newEnd);
    return true;
  } catch (e) {
    revert();
    toast(failWords('Move failed: ', e), { error: true });
    return false;
  }
}

export async function resizeEvent({ instanceId, newStart, newEnd, scope }) {
  const occ = state.occ.get(instanceId);
  if (!occ) return false;
  const before = patchOccurrence(instanceId, { start: newStart, end: newEnd });
  const revert = revertOnce(instanceId, before);
  try {
    const saved = await sendEventChange(occ, '/events/' + occ.eventId, 'PATCH',
      { start: newStart, end: newEnd, ...scopeFields(occ, scope) }, { revert });
    if (saved === CANCELLED) return false;
    localSaved([before]);
    const viaPlugin = pluginBacked(occ);
    const verb = (viaPlugin ? 'Changed in ' + viaPlugin : 'Resized') + seriesWords(occ, scope || 'this', 'this') + whereWords(!viaPlugin && googleBacked(occ));
    toast(said(verb, timeChange(before, { start: newStart, end: newEnd, allDay: before.allDay })), { title: itemName(occ), undo: entriesOf(saved), note: NO_UNDO, kept: keptOf(saved) });
    refreshWindow();
    maybePromptTripExit(occ, newStart, newEnd);
    return true;
  } catch (e) {
    revert();
    toast(failWords('Resize failed: ', e), { error: true });
    return false;
  }
}

// A drop on an occurrence of a repeating event (App.js): the series dialog
// (SeriesDialog.js) at once, its block drawn pending where it was dropped,
// with the scope as a switch in the dialog and "This event" chosen. One
// question in one place: it was a chip at the drop point and then the
// dialog elsewhere, each with its own confirming button. "This event"
// confirmed acts as it always did; another scope shows its plan first.
// With `scope` (a server without series plans, where App.js still asks at
// the drop point) the change is made at once, as before 1.5.0.
export function seriesDrop(kind, occ, p, scope = null) {
  const act = kind === 'resize' ? resizeEvent : moveEvent;
  if (scope || !seriesPlans()) return act({ ...p, scope: scope || 'this' });
  const { scopes, why } = seriesScopes(occ);
  openSeriesChange({
    kind, occ, scope: 'this', scopes, why,
    body: { start: p.newStart, end: p.newEnd },
    pending: { start: p.newStart, end: p.newEnd },
    apply: (s) => act({ ...p, scope: s }),
    onDone: (res) => followSplitLater(occ, res),
  });
  return null;
}

// After a split, the open panel follows the occurrence to its new series
// once the window has its rows (refreshWindow, which the commit started).
function followSplitLater(occ, res) {
  if (res && res.splitEventId) refreshWindow().then(() => followSplit(occ, res));
}

// One rule for a change to a series for more than this one occurrence
// (scope 'all' or 'following'): it goes through the series dialog
// (serieschange.js), previewed with the change's own body and route, its
// plan shown, committed with the hash. A plan that needs no one commits at
// once with no panel (quiet). Returns true when the dialog opened (the
// change waits for it). apply(scope): the change for this one day, for a
// refused plan's "Only this one". rescope(): the dialog's "Change scope",
// back to the chooser that asked; without one, the panel or the editor that
// was open is opened again, where the scope is chosen.
function throughPlan({ occ, scope, kind = 'change', route = null, body, done = null, apply = null, rescope = null }) {
  if (!occ || !occ.recurring || (scope !== 'all' && scope !== 'following') || !seriesPlans()) return false;
  const back = { popover: state.popover, editor: state.editor };
  openSeriesChange({
    kind, occ, scope, route, body, done, apply, quiet: true,
    rescope: rescope || (() => set(back)),
    onDone: (res) => followSplitLater(occ, res),
  });
  return true;
}

// "This and following" for a delete or an answer: the series dialog with
// that change's own route, its plan saying what the events before the day
// become. Their "all events" is no plan (a delete all, an answer for all).
function followingThroughPlan(occ, scope, kind, route, body, done, rescope = null) {
  return scope === 'following' && throughPlan({ occ, scope, kind, route, body, done, rescope });
}

// Every request that changes a series with a scope: sent as it is, and when
// the server answers that it needs its plan confirmed (a change to all
// events that turned out not direct), the same change goes to the series
// dialog instead of failing. Resolves to the answer, or PLANNED. `send`:
// sendEventChange's options (revert, back, base).
const PLANNED = Symbol('planned');
async function sendSeries(occ, path, method, body, dialog = {}, send = {}) {
  try {
    return await sendEventChange(occ, path, method, body, send);
  } catch (e) {
    if (e && e.code === 'series_plan_required' && planOfError(e)) {
      const { scope, instanceStart: _i, ...fields } = body;
      if (throughPlan({ ...dialog, occ, scope, body: fields, route: { method, path } })) return PLANNED;
    }
    throw e;
  }
}

// The calendar a new event lands on when nothing else says otherwise: the
// default the server resolves and sends with the settings
// (Settings::resolved). Only when the list is newer than the settings (it
// was just deleted, say) is it missing here: then the oldest local
// calendar, until the settings catch up. Never a plugin's or a
// subscription's, which don't take new events.
export function defaultTargetCalendarId() {
  const local = state.calendars.filter((c) => c.kind === 'local');
  const wanted = state.settings.defaultCalendarId;
  const byId = wanted != null && local.find((c) => c.id === wanted);
  if (byId) return byId.id;
  return local.reduce((o, c) => (o == null || c.id < o.id ? c : o), null)?.id;
}

export async function createEvent(fields) {
  const body = { tzid: localTz(), ...fields };
  try {
    const occ = await api('/events', { method: 'POST', body });
    if (occ && occ.instanceId) {
      state.occ.set(occ.instanceId, occ);
      set({ occVersion: state.occVersion + 1 });
    }
    // Never let a create disappear silently. Picking a hidden calendar is a
    // legitimate choice, so don't override it — just say where the event went
    // and offer the one click that makes it visible.
    const cal = occ && state.calendars.find((c) => c.id === occ.calendarId);
    // A series says so: "Event created, repeats weekly on Tuesday" (#165).
    const repeats = fields.rrule
      ? ', r' + repeatSentence(fields.rrule, { start: occ && occ.start ? dateOfDayKey(occDayKey(occ)) : null, ends: false }).slice(1)
      : '';
    if (occ) {
      const message = cal && !cal.visible ? `Created in ${cal.name}, which is hidden${repeats}`
        : cal && cal.provider === 'google' ? 'Event created in Google Calendar' + repeats : 'Event created' + repeats;
      set({ lastCreated: { occ, message } });
    }
    if (state.quickAddWindow && occ) {
      // Quick add's own window shows this itself, then closes (QuickAddWindow.js).
    } else if (cal && !cal.visible) {
      toast(`Created in ${cal.name}, which is hidden${repeats}`, {
        title: itemName(occ),
        actionLabel: 'Show it',
        onAction: () => toggleCalendarVisible(cal),
      });
    } else if (cal && cal.provider === 'google') {
      // Created at Google through the connector: undone by deleting it there,
      // a series as a whole.
      toast('Created in Google Calendar' + repeats, { title: itemName(occ), undo: entriesOf(occ), note: NO_UNDO });
    } else {
      toast((cal ? 'Created in ' + cal.name : 'Created') + repeats, { title: itemName(occ), undo: entriesOf(occ) });
    }
    if (!state.quickAddWindow) refreshWindow(); // no calendar behind quick add's own window
    return occ;
  } catch (e) {
    toast('Create failed: ' + e.message, { error: true });
    return null;
  }
}

// A "this and following" change splits the series: the occurrence that was
// open now belongs to the new event (splitEventId), under a new instanceId.
// Once the window has refreshed, point the open panel (and the event the
// editor returns to) at it, so it stays open and shows the change instead of
// going blank. Call after refreshWindow() has settled.
function followSplit(occ, res) {
  if (!res || !res.splitEventId) return;
  const atOld = (p) => p && p.instanceId === occ.instanceId;
  if (!atOld(state.popover) && !(state.editor && atOld(state.editor.returnTo))) return;
  const t = new Date(occ.start).getTime();
  const mine = [...state.occ.values()].filter((o) => o.eventId === res.splitEventId)
    .sort((a, b) => new Date(a.start) - new Date(b.start));
  const next = mine.find((o) => new Date(o.start).getTime() === t) || mine[0];
  if (!next) return;
  const patch = {};
  if (atOld(state.popover)) patch.popover = { ...state.popover, instanceId: next.instanceId };
  if (state.editor && atOld(state.editor.returnTo)) patch.editor = { ...state.editor, returnTo: { ...state.editor.returnTo, instanceId: next.instanceId } };
  set(patch);
}

// The second line of an update's toast. words is what the editor says it
// changed (lib/changeline.js editedWords); a bare start/end edit is a new time.
function updateLine(occ, fields, scope, words, google) {
  const timeOnly = Object.keys(fields).every((k) => ['start', 'end', 'allDay', 'tzid'].includes(k));
  const list = words || (timeOnly ? ['time'] : null);
  const where = seriesWords(occ, scope, 'this') + whereWords(google);
  if (list && list.length === 1 && list[0] === 'time' && fields.start) {
    return said('New time' + where, timeChange(occ, { start: fields.start, end: fields.end, allDay: fields.allDay != null ? fields.allDay : occ.allDay }));
  }
  if (list && list.length > 0 && list.length <= 3) { const w = listWords(list); return w.charAt(0).toUpperCase() + w.slice(1) + ' changed' + where; }
  return 'Updated' + where;
}

// `occ` is what is being changed, its identity (the event, and for a
// repeating event the day: the id the request goes to and instanceStart);
// `base`, what the person was shown of it (the editor's base after a
// question, editorBase), else `occ`: `over` and the toast's words come
// from it (googlechange.js sendEventChange).
export async function updateEvent(occ, fields, scope, words = null, rescope = null, base = null) {
  const seen = base || occ;
  const done = updateLine(seen, fields, scope, words, googleBacked(occ));
  const dialog = { done, rescope, apply: (s) => updateEvent(occ, fields, s, words, null, base) };
  if (throughPlan({ ...dialog, occ, scope, body: fields })) return null;
  const body = { ...fields };
  if (occ.recurring) {
    body.scope = scope || 'this';
    body.instanceStart = occ.start;
  }
  try {
    // An editor open on the event holds the change until it saves
    // (EditorDrawer.js): Cancel goes back there. The panel's time fields
    // close as they send (EventPopover.js), so from them Cancel leaves the
    // event as Google Calendar has it, and the question says so.
    const held = !!state.editor && sameItem(state.editor.occ, occ);
    const res = await sendSeries(occ, '/events/' + occ.eventId, 'PATCH', body, dialog, { back: held, base });
    if (res === PLANNED) return null;
    // The person chose Cancel at the question: nothing was saved, and an
    // open editor stays open with their change.
    if (res === CANCELLED) return false;
    // What the person sees after the answer is one state at one moment: the
    // toast, the editor closing (on this returning true) and the grid
    // showing the result, together. An answer that carries the event as
    // saved (one in no series) is already in every view (googlechange.js),
    // so all three follow it and the refetch only confirms. Otherwise (a
    // series) the views hold the result once the window is fetched again,
    // and all three wait for that.
    const savedShown = !!(res && res.occurrence);
    if (!savedShown) invalidateRecords(occ.eventId); // its description/reminders/rule may be what changed
    const refreshed = refreshWindow();
    if (!savedShown) { await refreshed; followSplit(occ, res); }
    // Tags, people, reminders and attendance are local even on a Google event; only content edits go to Google.
    const wentToGoogle = googleBacked(occ) && Object.keys(fields).some((k) => !['tagNames', 'personIds', 'personNames', 'reminders'].includes(k));
    toast(updateLine(seen, fields, occ.recurring ? (scope || 'this') : null, words, wentToGoogle), {
      title: fields.title || itemName(seen), undo: entriesOf(res), note: NO_UNDO, kept: keptOf(res),
    });
    return true;
  } catch (e) {
    // Clearing the trip flag while events are still attached: the server
    // refuses (trip_has_members); explain the fix instead of echoing a code.
    const msg = e.code === 'trip_has_members'
      ? "This trip still has events attached. Remove the trip's events first"
      : failWords('Update failed: ', e);
    toast(msg, { error: true });
    return false;
  }
}

// "Use series value" on an edited day of a series (docs/design/series-model.md,
// Own Fields): the day gives these fields back to the series and takes its
// values. A change to this day only: no dialog, one Undo. Its words, and
// each own field's name, are planwords.js's (useSeriesWords, fieldNoun).
// The request goes to the series with the day's key (seriesId, seriesKey:
// the series' own date and time for that day, not where the day now
// shows); a server that doesn't send them takes the edited day's own id.
// What it did is read back, not assumed: the day's record says which
// fields are still its own, and a day left with none is an occurrence
// again, its row gone. The toast names only what went back. On a Google
// calendar it is a change to this day like any other (googlechange.js):
// compared with the day as shown for the fields the names mean, so a change
// in Google Calendar to one of them asks; Cancel saves nothing.
export async function useSeriesValue(occ, names) {
  if (!occ || !names || !names.length || !seriesPlans()) return false;
  const viaSeries = occ.seriesId != null && !!occ.seriesKey;
  let res;
  try {
    res = await sendEventChange(occ, '/events/' + (viaSeries ? occ.seriesId : occ.eventId), 'PATCH',
      { scope: 'this', instanceStart: viaSeries ? occ.seriesKey : occ.start, useSeries: names });
  } catch (e) {
    toast(failWords('Update failed: ', e), { error: true });
    return false;
  }
  if (res === CANCELLED) return false;
  let after = null;
  let gone = false;
  try {
    const d = await api('/events/' + occ.eventId + '/occurrence');
    after = (d && d.occurrence) || null;
  } catch (e) {
    if (e.status === 404) gone = true;
    else { toast("Couldn't check the change: " + e.message, { error: true }); }
  }
  invalidateRecords(occ.eventId);
  if (occ.seriesId != null) invalidateRecords(occ.seriesId);
  const stillOwn = gone ? [] : after && Array.isArray(after.ownFields) ? after.ownFields : null;
  const given = stillOwn ? names.filter((n) => !stillOwn.includes(n)) : [];
  if (after) {
    const { instanceId: _i, eventId: _e, ...fields } = after;
    patchOccurrence(occ.instanceId, fields, { edit: false });
  }
  await refreshWindow();
  if (!given.length) {
    if (gone || after) {
      toast(stillOwnWords(names), { title: itemName(occ), error: true });
    }
    return false;
  }
  const title = (after && after.title) || occ.seriesTitle || itemName(occ);
  toast(useSeriesWords(given), { title, undo: entriesOf(res), note: NO_UNDO, kept: keptOf(res) });
  return true;
}

// A delete is shown once the server has answered: the event leaves the
// grid, and a panel or editor open on it closes, only when it is deleted.
// A question (googlechange.js) opens over the screen as it was, and Cancel
// leaves the person exactly there. A second press while one is on its way
// sends nothing.
const deleting = new Set();
function closeOn(eventId) {
  const on = (id) => { const o = id != null && state.occ.get(id); return !!o && o.eventId === eventId; };
  const patch = {};
  if (state.popover && on(state.popover.instanceId)) patch.popover = null;
  if (state.editor && state.editor.occ && state.editor.occ.eventId === eventId) patch.editor = null;
  if (Object.keys(patch).length) set(patch);
}

export async function deleteEvent(occ, scope, rescope = null) {
  if (followingThroughPlan(occ, scope, 'delete', { method: 'DELETE', path: '/events/' + occ.eventId }, {}, 'Deleted this and following', rescope)) {
    set({ popover: null, editor: null });
    return;
  }
  if (deleting.has(occ.eventId)) return;
  deleting.add(occ.eventId);
  try {
    const body = occ.recurring ? { scope: scope || 'this', instanceStart: occ.start } : {};
    const saved = await sendEventChange(occ, '/events/' + occ.eventId, 'DELETE', body, { remove: true });
    if (saved === CANCELLED) return;
    closeOn(occ.eventId);
    localSaved(occ.recurring && (scope || 'this') === 'this'
      ? [removeOccurrence(occ.instanceId)].filter(Boolean)
      : removeOccurrencesOfEvent(occ.eventId));
    toast('Deleted' + seriesWords(occ, scope || 'this', 'this') + whereWords(googleBacked(occ)), { title: itemName(occ), undo: entriesOf(saved), note: NO_UNDO });
    refreshWindow();
  } catch (e) {
    toast(failWords('Delete failed: ', e), { error: true });
  } finally {
    deleting.delete(occ.eventId);
  }
}

// Copy an event (or one occurrence of a series) onto another calendar as a
// new event; the original stays. Returns true when it worked.
export async function copyEventTo(occ, calendarId, scope) {
  const cal = state.calendars.find((c) => c.id === calendarId);
  if (!cal || !cal.editable) return false;
  try {
    const body = { calendarId, scope: occ.recurring ? (scope || 'all') : 'all' };
    if (occ.recurring && body.scope === 'this') body.instanceStart = occ.start;
    const created = await api('/events/' + occ.eventId + '/copy', { method: 'POST', body });
    toast('Copied to ' + cal.name + (cal.provider === 'google' ? ' in Google Calendar' : ''), { title: created.title || itemName(occ), duration: 4000, undo: entriesOf(created), note: NO_UNDO });
    refreshWindow();
    return true;
  } catch (e) {
    toast('Copy failed: ' + e.message, { error: true });
    return false;
  }
}

// Duplicate (#96): a copy on the same calendar, opened in the editor with
// its date ready to change. One occurrence of a series becomes a plain event.
export async function duplicateEvent(occ) {
  const cal = state.calendars.find((c) => c.id === occ.calendarId);
  if (!cal || !cal.editable) { toast("This calendar can't take new events. Use Copy to another calendar instead.", { error: true }); return null; }
  try {
    const body = { duplicate: true, scope: occ.recurring ? 'this' : 'all' };
    if (occ.recurring) body.instanceStart = occ.start;
    const created = await api('/events/' + occ.eventId + '/copy', { method: 'POST', body });
    refreshWindow();
    set({ popover: null, editor: { mode: 'edit', occ: created, focus: 'date' } });
    toast('Duplicated. Set its new date.', { title: created.title || itemName(occ), duration: 4000, undo: entriesOf(created), note: NO_UNDO });
    return created;
  } catch (e) {
    toast('Duplicate failed: ' + e.message, { error: true });
    return null;
  }
}

// Option- or Alt-drag: a copy where the event was dropped; the original
// stays. One occurrence of a series is copied as a plain event.
export async function copyEventAt({ instanceId, newStart, newEnd }) {
  const occ = state.occ.get(instanceId);
  if (!occ) return false;
  const cal = state.calendars.find((c) => c.id === occ.calendarId);
  if (!cal || !cal.editable) { toast("This calendar can't take new events, so the copy wasn't made.", { error: true }); return false; }
  try {
    const body = { duplicate: true, scope: occ.recurring ? 'this' : 'all', start: newStart, end: newEnd };
    if (occ.recurring) body.instanceStart = occ.start;
    const created = await api('/events/' + occ.eventId + '/copy', { method: 'POST', body });
    toast(said('Copied' + whereWords(cal.provider === 'google'), timeChange(occ, { start: newStart, end: newEnd, allDay: occ.allDay })), { title: created.title || itemName(occ), undo: entriesOf(created), note: NO_UNDO });
    refreshWindow();
    return true;
  } catch (e) {
    toast('Copy failed: ' + e.message, { error: true });
    return false;
  }
}

const ATTENDANCE_CYCLE = ['none', 'interested', 'going', 'hidden'];
const ATTENDANCE_TOASTS = {
  none: 'Attendance cleared',
  interested: 'Marked interested',
  going: 'Marked going',
  hidden: 'Hidden',
};

export async function cycleAttendance(occ) {
  const next = ATTENDANCE_CYCLE[(ATTENDANCE_CYCLE.indexOf(occ.attendance || 'none') + 1) % ATTENDANCE_CYCLE.length];
  return setAttendance(occ, next);
}

// Triage toggle: clicking the active state resets to none.
// What an event is to me: planned, maybe, available, hidden. On my own
// calendars this is the event's status (tentative/confirmed), so it goes
// wherever the event goes (CalDAV, Google); on an opportunities calendar it
// is the private attendance mark. Returns the relationship set, or null.
export async function setRelationship(occ, relationship, scope, rescope = null) {
  const cal = state.calendars.find((c) => c.id === occ.calendarId);
  const mine = cal ? cal.role === 'mine' : occ.source !== 'feed';
  const label0 = { planned: 'Planned', maybe: 'Maybe', available: 'Available', hidden: 'Hidden' }[relationship] || relationship;
  if (followingThroughPlan(occ, scope, 'answer', { method: 'POST', path: '/events/' + occ.eventId + '/relationship' }, { relationship }, label0 + ' (this and following)', rescope)) return relationship;
  const before = patchOccurrence(occ.instanceId, { relationship, attendance: relationship === 'hidden' ? 'hidden' : occ.attendance });
  const revert = revertOnce(occ.instanceId, before);
  try {
    const body = { relationship };
    if (occ.recurring) { body.scope = scope || 'all'; body.instanceStart = occ.start; }
    const res = await sendSeries(occ, '/events/' + occ.eventId + '/relationship', 'POST', body, { kind: 'answer', done: label0 + seriesWords(occ, body.scope, 'all'), rescope }, { revert });
    if (res === PLANNED) { revert(); return relationship; }
    if (res === CANCELLED) return null;
    localSaved([before]);
    const label = { planned: 'Planned', maybe: 'Maybe', available: 'Available', hidden: 'Hidden' }[relationship] || relationship;
    const google = mine && googleBacked(occ);
    toast((relationship === 'hidden' ? 'Hidden' : label) + seriesWords(occ, body.scope, 'all') + whereWords(relationship !== 'hidden' && google), { title: itemName(occ), undo: entriesOf(res), note: NO_UNDO, kept: keptOf(res) });
    if (res && res.splitEventId) refreshWindow().then(() => followSplit(occ, res));
    else if (relationship === 'hidden' || occ.recurring || mine) refreshWindow();
    return relationship;
  } catch (e) {
    revert();
    toast(failWords('Failed: ', e), { error: true });
    return null;
  }
}

// The relationship quick filters (toolbar chips, hotkeys, palette).
export function toggleRel(key) {
  const next = { ...state.showRel, [key]: !state.showRel[key] };
  set({ showRel: next });
  try { localStorage.setItem('bc-show-rel', JSON.stringify(next)); } catch { /* per-browser convenience */ }
}
export function showOnlyRel(key) {
  const next = { planned: false, maybe: false, available: false, context: false, [key]: true };
  set({ showRel: next });
  try { localStorage.setItem('bc-show-rel', JSON.stringify(next)); } catch { /* per-browser convenience */ }
}
export function showAllRel() {
  const next = { planned: true, maybe: true, available: true, context: true };
  set({ showRel: next });
  try { localStorage.removeItem('bc-show-rel'); } catch { /* per-browser convenience */ }
}

// scope applies to a series: 'this' gives the occurrence its own row,
// 'following' splits the series, 'all' (default) is the whole series.
export async function setAttendance(occ, attendance, scope, rescope = null) {
  if (followingThroughPlan(occ, scope, 'answer', { method: 'POST', path: '/events/' + occ.eventId + '/attendance' }, { attendance }, (ATTENDANCE_TOASTS[attendance] || 'Attendance updated') + ' (this and following)', rescope)) return attendance;
  const before = patchOccurrence(occ.instanceId, { attendance });
  try {
    const body = { attendance };
    if (occ.recurring) { body.scope = scope || 'all'; body.instanceStart = occ.start; }
    const res = await api('/events/' + occ.eventId + '/attendance', { method: 'POST', body });
    localSaved([before]);
    toast((ATTENDANCE_TOASTS[attendance] || 'Attendance updated') + seriesWords(occ, body.scope, 'all'), { title: itemName(occ), undo: entriesOf(res) });
    // Hidden events leave the window payload on the next fetch, and a series
    // answer changes more than this one occurrence; refresh so the cache
    // agrees with the server (undo refreshes again to restore).
    if (res && res.splitEventId) refreshWindow().then(() => followSplit(occ, res));
    else if (attendance === 'hidden' || occ.recurring) refreshWindow();
    return attendance;
  } catch (e) {
    restoreOccurrence(occ.instanceId, before);
    toast('Failed: ' + e.message, { error: true });
    return null;
  }
}

// Thumbs feedback on feed events: pure training signal for ranking (PRD 5.8).
// Optimistic: toast immediately, fire-and-forget the write; no undo needed.
// Thumbs are a state, not a counter (#107): the chosen one shows pressed on
// every occurrence of the event, pressing it again does nothing, and the
// other one switches the choice.
function markFeedback(eventId, feedback) {
  for (const [id, o] of state.occ) {
    if (o.eventId === eventId) state.occ.set(id, { ...o, feedback });
  }
  set({ occVersion: state.occVersion + 1 });
}
export function sendFeedback(occ, signal) {
  const current = state.occ.get(occ.instanceId) || occ;
  if (current.feedback === signal) return;
  const before = current.feedback || null;
  markFeedback(occ.eventId, signal);
  toast(signal === 'up' ? 'Noted: more like this' : 'Noted: less like this', { duration: 2500 });
  api('/events/' + occ.eventId + '/feedback', { method: 'POST', body: { signal } })
    .catch((e) => {
      markFeedback(occ.eventId, before);
      toast('Feedback failed: ' + e.message, { error: true });
    });
}

export { refreshWindow };

// --- trips (container events, docs/api-contract.md, Trips) -------------------
// Attach/detach are relationships, not edits: members keep their own
// calendar, colors and lifecycle. Every link change bumps tripLinksSeq (open
// trip detail views refetch their member list) and refreshes the window so
// occurrence containers/isContainer stay current.

function bumpTripLinks() {
  set({ tripLinksSeq: state.tripLinksSeq + 1 });
}

export async function attachToTrip(tripOcc, memberOcc, { silent } = {}) {
  try {
    const saved = await api('/events/' + tripOcc.eventId + '/links', {
      method: 'POST',
      body: { eventId: memberOcc.eventId },
    });
    if (!silent) toast('Added to ' + (tripOcc.title || 'the trip'), { title: itemName(memberOcc), undo: entriesOf(saved) });
    bumpTripLinks();
    refreshWindow();
    maybePromptExtendTrip(tripOcc, memberOcc);
    return entriesOf(saved);
  } catch (e) {
    toast('Could not add to trip: ' + e.message, { error: true });
    return false;
  }
}

export async function detachFromTrip(tripEventId, memberOcc, { silent } = {}) {
  try {
    const saved = await api('/events/' + tripEventId + '/links/' + memberOcc.eventId, { method: 'DELETE' });
    const trip = [...state.occ.values()].find((o) => o.isContainer && o.eventId === tripEventId);
    if (!silent) toast('Removed from ' + ((trip && trip.title) || 'its trip'), { title: itemName(memberOcc), undo: entriesOf(saved) });
    bumpTripLinks();
    refreshWindow();
    return true;
  } catch (e) {
    toast('Could not remove from trip: ' + e.message, { error: true });
    return false;
  }
}

// Span growth prompt (design decision #4): attaching an event outside the
// trip's dates asks before the span grows, never silently.
export function maybePromptExtendTrip(tripOcc, memberOcc) {
  const ext = extendTripSpan(tripOcc, memberOcc);
  if (!ext) return;
  toast('Extend trip to include this event?', {
    duration: 12000,
    actionLabel: 'Extend',
    dismissLabel: 'Keep',
    onAction: async () => {
      try {
        const saved = await sendEventChange(tripOcc, '/events/' + tripOcc.eventId, 'PATCH',
          { start: ext.start, end: ext.end, ...(tripOcc.recurring ? { scope: 'all' } : {}) });
        if (saved === CANCELLED) return;
        toast(said('Extended' + whereWords(googleBacked(tripOcc)), timeChange(tripOcc, { ...ext, allDay: tripOcc.allDay })), { title: itemName(tripOcc), undo: entriesOf(saved), kept: keptOf(saved) });
        refreshWindow();
      } catch (e) {
        toast(failWords('Extend failed: ', e), { error: true });
      }
    },
  });
}

// Open the trip detail for a container by its eventId (member "Part of" links
// carry {eventId, title}, not an instanceId). Trips overlap their members'
// dates, so the trip occurrence is normally already in the loaded window.
export function openTripByEventId(eventId) {
  for (const o of state.occ.values()) {
    if (o.eventId === eventId && o.isContainer) {
      openDetail(o.instanceId);
      return true;
    }
  }
  toast('That trip is outside the loaded date range');
  return false;
}

// "Remove trip only": deleting a trip detaches its members server-side; they
// survive on their own calendars.
export async function deleteTripOnly(occ) {
  try {
    const saved = await sendEventChange(occ, '/events/' + occ.eventId, 'DELETE', {}, { remove: true });
    if (saved === CANCELLED) return;
    closeOn(occ.eventId);
    localSaved(removeOccurrencesOfEvent(occ.eventId));
    toast('Trip removed, its events kept', { title: itemName(occ), undo: entriesOf(saved) });
    bumpTripLinks();
    refreshWindow();
  } catch (e) {
    toast(failWords('Delete failed: ', e), { error: true });
  }
}

// "Delete trip and its N events": members first, then the trip (api-contract
// order), so repeated undo restores the trip first and then its events.
export async function deleteTripAndMembers(occ, members) {
  try {
    // One Undo for all of it: the trip, then its events.
    const entries = [];
    const deleted = [];
    // A question the person cancels stops the run there: the trip and the
    // events not yet reached stay, and the toast names those already gone.
    const stopped = () => {
      bumpTripLinks();
      if (deleted.length) toast(stoppedWords(deleted), { title: itemName(occ), undo: entries });
    };
    for (const m of members) {
      const saved = await sendEventChange(m, '/events/' + m.eventId, 'DELETE', m.recurring ? { scope: 'all' } : {}, { remove: true });
      if (saved === CANCELLED) { stopped(); return; }
      entries.push(...entriesOf(saved));
      deleted.push(m.title);
      localSaved(removeOccurrencesOfEvent(m.eventId));
    }
    const saved = await sendEventChange(occ, '/events/' + occ.eventId, 'DELETE', {}, { remove: true });
    if (saved === CANCELLED) { stopped(); return; }
    entries.push(...entriesOf(saved));
    closeOn(occ.eventId);
    localSaved(removeOccurrencesOfEvent(occ.eventId));
    toast('Deleted, with its ' + members.length + (members.length === 1 ? ' event' : ' events'), { title: itemName(occ), undo: entries });
    bumpTripLinks();
    refreshWindow();
  } catch (e) {
    toast(failWords('Delete failed: ', e), { error: true });
    refreshWindow();
  }
}

// --- quick add ---------------------------------------------------------------

export async function quickAddParse(text) {
  const data = await api('/quickadd', { method: 'POST', body: { text, tz: localTz() } });
  return data.draft || null;
}

// Create from the quick-add card's structured strip (the strip is the source
// of truth, so edits always win over the parse). Jumps to and flashes the
// new event on success.
export async function quickAddCreate(fields) {
  const occ = await createEvent(fields);
  if (occ) {
    clearQuickAddText();
    set({ quickAddOpen: false });
    if (occ.instanceId) jumpToDate(occDayKey(occ), occ.instanceId);
  }
  return occ;
}

// --- drag-and-drop targets ----------------------------------------------------

// Drop an event on a sidebar calendar row: recategorize. Calendar membership
// is a series-level fact, so recurring events always move whole ('all').
// scope on a series: 'this' detaches the occurrence as its own event on the
// target, 'following' splits the series there, 'all' moves the series.
export async function moveEventToCalendar(occ, calendarId, scope, rescope = null) {
  const cal = state.calendars.find((c) => c.id === calendarId);
  const from = state.calendars.find((c) => c.id === occ.calendarId);
  // Not onto a feed, and not across the Google boundary in either direction
  // (a Google event stays Google's; a local one is not copied up).
  if (!cal || !cal.editable || cal.provider === 'google' || (from && from.provider === 'google') || occ.calendarId === calendarId) return;
  const which = occ.recurring ? scope || 'all' : undefined;
  const dialog = { done: 'Moved to ' + cal.name + seriesWords(occ, which, 'this'), rescope, apply: (s) => moveEventToCalendar(occ, calendarId, s) };
  if (throughPlan({ ...dialog, occ, scope: which, body: { calendarId } })) return;
  try {
    const body = { calendarId };
    if (occ.recurring) { body.scope = which; body.instanceStart = occ.start; }
    const saved = await sendSeries(occ, '/events/' + occ.eventId, 'PATCH', body, dialog);
    if (saved === PLANNED || saved === CANCELLED) return;
    toast('Moved to ' + cal.name + seriesWords(occ, body.scope, 'all'), { title: itemName(occ), undo: entriesOf(saved) });
    refreshWindow();
  } catch (e) {
    toast('Move failed: ' + e.message, { error: true });
  }
}

// Link a person to an event (drop either onto the other). personNames is a
// full-replace field, so append to what the occurrence already carries.
export async function linkPersonToEvent(occ, person, scope, rescope = null) {
  const names = Array.isArray(occ.people) ? occ.people : [];
  const personName = typeof person === 'string' ? person : person.name;
  if (names.includes(personName)) {
    toast(personName + ' is already on this event');
    return;
  }
  // Send ids, not names: setting people by name would recreate any of this
  // event's existing names that have since been renamed, as a duplicate person.
  // occ.people is display text, so map it back through the directory.
  const byName = new Map(state.people.map((p) => [p.name.toLowerCase(), p.id]));
  const ids = names.map((n) => byName.get(n.toLowerCase())).filter((id) => id != null);
  const addId = typeof person === 'string' ? byName.get(personName.toLowerCase()) : person.id;
  if (addId == null) {
    toast('Could not find ' + personName + ' in your people', { error: true });
    return;
  }
  const which = occ.recurring ? scope || 'all' : undefined;
  const personIds = [...ids, addId];
  const dialog = { done: 'Added ' + personName + seriesWords(occ, which, 'this'), rescope, apply: (s) => linkPersonToEvent(occ, person, s) };
  if (throughPlan({ ...dialog, occ, scope: which, body: { personIds } })) return;
  try {
    const body = { personIds };
    if (occ.recurring) { body.scope = which; body.instanceStart = occ.start; }
    const saved = await sendSeries(occ, '/events/' + occ.eventId, 'PATCH', body, dialog);
    if (saved === PLANNED || saved === CANCELLED) return;
    toast('Added ' + personName, { title: itemName(occ), undo: entriesOf(saved) });
    refreshWindow();
  } catch (e) {
    toast('Link failed: ' + e.message, { error: true });
  }
}

function spanKind(sp) { return sp.kind ? sp.kind.charAt(0).toUpperCase() + sp.kind.slice(1) : 'Away'; }

// Resize an availability band from either end: shift just that edge of the
// underlying span by whole days, preserving its time of day.
export async function resizeAvailabilitySpanDays(spanId, startDeltaDays, endDeltaDays) {
  const sp = state.availSpans.find((x) => x.id === spanId);
  if (!sp || (!startDeltaDays && !endDeltaDays)) return;
  const shift = (iso, d) => toISOWithOffset(addDaysDate(parseISO(iso), d));
  try {
    const saved = await api('/people/' + sp.personId + '/availability/' + spanId, {
      method: 'PATCH',
      body: { start: shift(sp.start, startDeltaDays || 0), end: shift(sp.end, endDeltaDays || 0) },
    });
    const next = { start: shift(sp.start, startDeltaDays || 0), end: shift(sp.end, endDeltaDays || 0) };
    toast(said(spanKind(sp) + ' time changed', timeChange(sp, next)), { title: sp.name, undo: entriesOf(saved) });
    set({ availSeq: state.availSeq + 1 });
  } catch (e) {
    toast('Resize failed: ' + e.message, { error: true });
  }
}

// Drag an availability band to another day: shift the underlying span by
// whole days, keeping its times and length.
export async function moveAvailabilitySpan(spanId, deltaDays) {
  const sp = state.availSpans.find((x) => x.id === spanId);
  if (!sp || !deltaDays) return;
  const shift = (iso) => toISOWithOffset(addDaysDate(parseISO(iso), deltaDays));
  try {
    const saved = await api('/people/' + sp.personId + '/availability/' + spanId, {
      method: 'PATCH',
      body: { start: shift(sp.start), end: shift(sp.end) },
    });
    toast(said(spanKind(sp) + ' time moved', timeChange(sp, { start: shift(sp.start), end: shift(sp.end) })), { title: sp.name, undo: entriesOf(saved) });
    set({ availSeq: state.availSeq + 1 });
  } catch (e) {
    toast('Move failed: ' + e.message, { error: true });
  }
}

// Drag a trip band: shift the container, optionally carrying every linked
// member with it (server-side, atomic, one undo entry — the client only sees
// members inside its loaded window, so it must not do the loop itself).
export async function moveTrip(occ, deltaDays, withMembers) {
  if (!deltaDays) return;
  // Trips are usually all-day, where a move is date arithmetic, never a Date.
  const { newStart, newEnd } = shiftOccurrenceDays(occ, deltaDays);
  try {
    const body = { start: newStart, end: newEnd };
    if (withMembers) body.moveMembers = true;
    const saved = await sendEventChange(occ, '/events/' + occ.eventId, 'PATCH', body);
    if (saved === CANCELLED) return;
    toast(said((withMembers ? 'Moved with its events' : 'Moved') + whereWords(googleBacked(occ)), timeChange(occ, { start: newStart, end: newEnd, allDay: occ.allDay })), { title: itemName(occ), undo: entriesOf(saved), kept: keptOf(saved) });
    refreshWindow();
  } catch (e) {
    toast(failWords('Move failed: ', e), { error: true });
  }
}

// --- saved views --------------------------------------------------------------

// Snapshot the current mode. anchor collapses to "today" when the user is on
// today so applying the view later follows the calendar, not a stale date.
export function captureViewConfig() {
  return {
    viewType: state.view,
    visibleCalendarIds: state.calendars.filter((c) => c.visible).map((c) => c.id),
    folderCollapse: { ...state.collapsedFolders },
    filterText: state.filterText,
    // The Show filter (docs/relationships.md): only the kinds switched off,
    // so a view saved before the filter existed, or with everything on,
    // stores nothing and applies as "show all".
    hideRel: REL_KINDS.filter((k) => state.showRel[k] === false),
    // No date: a view is calendars, filters and a layout. Saved with the
    // date it happened to be on, it jumped there every time after (#184).
  };
}

// Modified check for the active view. anchor is deliberately excluded:
// navigating around inside a mode is not a change to the mode.
export function viewConfigMatches(config) {
  if (!config) return false;
  const cur = captureViewConfig();
  const ids = (a) => [...(a || [])].sort((x, y) => x - y).join(',');
  const collapse = (o) => Object.keys(o || {}).filter((k) => o[k]).sort().join(',');
  return cur.viewType === (config.viewType || 'month') &&
    ids(cur.visibleCalendarIds) === ids(config.visibleCalendarIds) &&
    collapse(cur.folderCollapse) === collapse(config.folderCollapse) &&
    (cur.filterText || '') === (config.filterText || '') &&
    [...cur.hideRel].sort().join(',') === [...(config.hideRel || [])].sort().join(',');
}

// Apply a saved view to the store: view type, calendar visibility (client
// state only), folder collapse, filter text, the Show filter, anchor.
export function applySavedView(view) {
  const config = view.config || {};
  let calendars = state.calendars;
  if (Array.isArray(config.visibleCalendarIds)) {
    const idSet = new Set(config.visibleCalendarIds);
    calendars = calendars.map((c) => (c.visible === idSet.has(c.id) ? c : { ...c, visible: idSet.has(c.id) }));
  }
  let viewType = VIEWS.includes(config.viewType) ? config.viewType : state.view;
  // Multiweek views are not in the mobile roster: fall back to Overview.
  if ((viewType === 'weeks2' || viewType === 'weeks3') && !rosterViews().includes(viewType)) {
    toast((viewType === 'weeks2' ? '2-week' : '3-week') + ' view is desktop-only');
    viewType = 'month';
  }
  // Where you are stays where you are; only the built-in reset (the default
  // view with none chosen) goes to today. Switching views threw you to
  // today, or to a date stored when the view was saved (#184).
  const anchor = view.id == null && config.anchor === 'today' ? todayKey() : hereKey();
  set({
    view: viewType,
    calendars,
    collapsedFolders: { ...(config.folderCollapse || {}) },
    filterText: config.filterText || '',
    showRel: showRelFromConfig(config),
    anchor,
    visibleMonth: { year: Number(anchor.slice(0, 4)), month: Number(anchor.slice(5, 7)) },
    visibleDays: null,
    activeViewId: view.id,
    scrollSeq: state.scrollSeq + 1,
  });
  try { localStorage.setItem('bc-show-rel', JSON.stringify(showRelFromConfig(config))); } catch { /* per-browser convenience */ }
}

// "Default view" (hotkey 0, first item of the Saved views menu): the saved
// view marked as default in Saved views, or, with none marked, the built-in
// reset: month, today, no text filter, every kind shown. Calendar
// visibility is left alone (it is the sidebar's state, not a filter).
export function applyDefaultView() {
  const id = state.settings && state.settings.defaultViewId;
  const view = id ? state.savedViews.find((v) => v.id === id) : null;
  if (view) { applySavedView(view); return; }
  applySavedView({ id: null, config: { viewType: 'month', filterText: '', hideRel: [], anchor: 'today' } });
}

export async function saveViewAs(name) {
  try {
    const view = await api('/views', { method: 'POST', body: { name, config: captureViewConfig() } });
    set({ savedViews: [...state.savedViews, view], activeViewId: view.id });
    toast('View saved', { title: name, undo: entriesOf(view) });
    return view;
  } catch (e) {
    toast('Save failed: ' + e.message, { error: true });
    return null;
  }
}

export async function updateSavedView(view, fields) {
  try {
    const updated = await api('/views/' + view.id, { method: 'PATCH', body: fields });
    set({ savedViews: state.savedViews.map((v) => (v.id === view.id ? updated : v)) });
    toast('View updated', { title: updated.name || view.name, undo: entriesOf(updated) });
    return updated;
  } catch (e) {
    toast('Update failed: ' + e.message, { error: true });
    return null;
  }
}

export async function deleteSavedView(view) {
  try {
    const saved = await api('/views/' + view.id, { method: 'DELETE' });
    set({
      savedViews: state.savedViews.filter((v) => v.id !== view.id),
      activeViewId: state.activeViewId === view.id ? null : state.activeViewId,
    });
    toast('View deleted', { title: view.name, undo: entriesOf(saved) });
  } catch (e) {
    toast('Delete failed: ' + e.message, { error: true });
  }
}

// --- settings -----------------------------------------------------------------

// Save one setting immediately (per-control, no debounce) and apply it
// client-side on success. scrollSeq bumps so grids re-anchor if week math
// changed while the calendar stayed mounted.
/**
 * Month rows: each as tall as its busiest day, or all the same height
 * (#171). A view switch, not a settings change: it applies at once and in
 * place (saveSetting would go back to the day you last went to, and say
 * "Setting saved"), and is remembered in the background. Only a failed save
 * says anything, and puts it back.
 */
export async function toggleFitRows() {
  const prev = state.settings.monthRows === 'fit' ? 'fit' : 'fixed';
  const next = prev === 'fit' ? 'fixed' : 'fit';
  adoptSettings({ monthRows: next });
  try {
    await api('/settings', { method: 'PATCH', body: { monthRows: next } });
  } catch (e) {
    adoptSettings({ monthRows: prev });
    toast('Could not switch month rows: ' + e.message, { error: true });
  }
}

// The sidebar's group order (lib/sidebarorder.js): shown at once, saved in
// the background, put back with a note if the save fails.
export async function setSidebarOrder(order) {
  const prev = state.settings.sidebarOrder || [];
  adoptSettings({ sidebarOrder: order });
  try {
    await api('/settings', { method: 'PATCH', body: { sidebarOrder: order } });
  } catch (e) {
    adoptSettings({ sidebarOrder: prev });
    toast('Could not save the order: ' + e.message, { error: true });
  }
}

export async function saveSetting(key, value) {
  try {
    const data = await api('/settings', { method: 'PATCH', body: { [key]: value } });
    adoptSettings(data.settings || { [key]: value });
    set({ scrollSeq: state.scrollSeq + 1 });
    toast('Setting saved', { duration: 2000 });
    return true;
  } catch (e) {
    toast('Save failed: ' + e.message, { error: true });
    return false;
  }
}

// --- calendar mutations -------------------------------------------------------

// A calendar's checkbox (and Only, and a folder's All or None): shown at
// once, and back as it was if the save fails (writeCalendars).
export function setCalendarVisible(cal, visible) {
  const put = (v) => set({ calendars: state.calendars.map((c) => (c.id === cal.id ? { ...c, visible: v } : c)) });
  return writeCalendars({
    key: 'calendar:' + cal.id + ':visible',
    show: () => put(visible),
    send: () => api('/calendars/' + cal.id, { method: 'PATCH', body: { visible } }),
    revert: () => put(!visible),
  });
}

export async function toggleCalendarVisible(cal) {
  noteFolderCustomToggle(cal);
  try {
    await setCalendarVisible(cal, !cal.visible);
  } catch (e) {
    toast('Failed: ' + e.message, { error: true });
  }
}

// A calendar's settings: shown at once and put back if the save fails
// (writeCalendars). The answer isn't laid over the list: it's from before
// any write still queued, and put back what those showed. What the server
// made of it (a colour tidied, say) comes with the reload after.
export async function updateCalendar(cal, fields) {
  const now = state.calendars.find((c) => c.id === cal.id) || cal;
  const was = Object.fromEntries(Object.keys(fields).map((k) => [k, now[k]]));
  const put = (values) => set({ calendars: state.calendars.map((c) => (c.id === cal.id ? { ...c, ...values } : c)) });
  try {
    const updated = await writeCalendars({
      key: 'calendar:' + cal.id + ':' + Object.keys(fields).sort().join(','),
      show: () => put(fields),
      send: () => api('/calendars/' + cal.id, { method: 'PATCH', body: fields }),
      revert: () => put(was),
    });
    toast('Calendar updated', { duration: 2500, undo: entriesOf(updated) });
    // What a calendar is comes with each of its events (a context event
    // moves to the day's header): asked for again now, not at the next
    // change check up to half a minute on (#186).
    if ('role' in fields) refreshWindow();
    return updated;
  } catch (e) {
    toast('Failed: ' + e.message, { error: true });
    return null;
  }
}

export async function refreshCalendar(cal) {
  try {
    const res = await api('/calendars/' + cal.id + '/refresh', { method: 'POST' });
    toast('Feed refreshed: ' + ((res && res.imported) || 0) + ' events imported');
    await loadCalendars();
    refreshWindow();
    return true;
  } catch (e) {
    toast('Refresh failed: ' + e.message, { error: true });
    return false;
  }
}

export async function deleteCalendar(cal) {
  try {
    const res = await api('/calendars/' + cal.id, { method: 'DELETE' });
    // It was where new events go: that's moved to another (Settings).
    const next = res && res.defaultCalendarId != null ? state.calendars.find((c) => c.id === res.defaultCalendarId) : null;
    if (res && res.defaultCalendarId != null) set({ settings: { ...state.settings, defaultCalendarId: res.defaultCalendarId } });
    toast('Calendar deleted' + (next ? '. New events now go to ' + next.name : ''), { title: cal.name, undo: entriesOf(res) });
    await Promise.allSettled([loadCalendars(), loadReviewCount()]);
    refreshWindow();
    return true;
  } catch (e) {
    toast('Delete failed: ' + e.message, { error: true });
    return false;
  }
}

// --- folders ------------------------------------------------------------------

// A folder's order (#187): 'az' (A to Z) or 'manual' (your own).
export async function setFolderSort(folder, sort) {
  const was = folder.sort;
  const put = (v) => set({ folders: state.folders.map((f) => (f.id === folder.id ? { ...f, sort: v } : f)) });
  try {
    await writeCalendars({
      key: 'folder:' + folder.id + ':sort',
      show: () => put(sort),
      send: () => api('/folders/' + folder.id, { method: 'PATCH', body: { sort } }),
      revert: () => put(was),
    });
  } catch (e) {
    toast('Failed: ' + e.message, { error: true });
  }
}

// A calendar dragged into a folder, at a place in its own order, and out
// of folder `from` when given (#187). Shown at once; one that fails is
// put right by the reload after the last write.
export async function fileCalendar(cal, folder, at, from = null) {
  const was = (cal.folderIds || []).includes(folder.id);
  const withoutCal = (ids) => (ids || []).filter((id) => id !== cal.id);
  // Folder ids for the calendar, calendar ids for the folders: the two
  // are numbered apart.
  const folderIds = [...new Set([...(cal.folderIds || []).filter((id) => !from || id !== from.id), folder.id])];
  try {
    const saved = await writeCalendars({
      show: () => set({
        folders: state.folders.map((f) => {
          if (f.id === folder.id) { const ids = withoutCal(f.calendarIds); ids.splice(at, 0, cal.id); return { ...f, calendarIds: ids }; }
          if (from && f.id === from.id) return { ...f, calendarIds: withoutCal(f.calendarIds) };
          return f;
        }),
        calendars: state.calendars.map((c) => (c.id === cal.id ? { ...c, folderIds } : c)),
      }),
      send: () => api('/folders/' + folder.id + '/calendars/' + cal.id, { method: 'POST', body: from ? { at, from: from.id } : { at } }),
    });
    if (!was) toast((from ? 'Moved to ' : 'Added to ') + folder.name, { title: cal.name, undo: entriesOf(saved) });
  } catch (e) {
    toast('Failed: ' + e.message, { error: true });
  }
}

// Out of a folder, dragged back to the main list (#187).
export async function unfileCalendar(cal, folder) {
  try {
    const saved = await writeCalendars({
      show: () => set({
        folders: state.folders.map((f) => (f.id === folder.id ? { ...f, calendarIds: (f.calendarIds || []).filter((id) => id !== cal.id) } : f)),
        calendars: state.calendars.map((c) => (c.id === cal.id ? { ...c, folderIds: (c.folderIds || []).filter((id) => id !== folder.id) } : c)),
      }),
      send: () => api('/folders/' + folder.id + '/calendars/' + cal.id, { method: 'DELETE' }),
    });
    toast('Taken out of ' + folder.name, { title: cal.name, undo: entriesOf(saved) });
  } catch (e) {
    toast('Failed: ' + e.message, { error: true });
  }
}

// A new place in the main calendar list's own order (#187).
export async function placeCalendarInList(cal, at) {
  try {
    await writeCalendars({
      show: () => {
        const ids = state.calendars.map((c) => c.id).filter((id) => id !== cal.id);
        ids.splice(at, 0, cal.id);
        const byId = new Map(state.calendars.map((c) => [c.id, c]));
        set({ calendars: ids.map((id) => byId.get(id)) });
      },
      send: () => api('/calendars/' + cal.id + '/position', { method: 'POST', body: { at } }),
    });
  } catch (e) {
    toast('Failed: ' + e.message, { error: true });
  }
}

export async function createFolder(name) {
  try {
    const made = await writeCalendars({ send: () => api('/folders', { method: 'POST', body: { name } }) });
    toast('Folder created', { undo: entriesOf(made) });
    return true;
  } catch (e) {
    toast('Failed: ' + e.message, { error: true });
    return false;
  }
}

export async function renameFolder(folder, name) {
  const was = folder.name;
  const put = (v) => set({ folders: state.folders.map((f) => (f.id === folder.id ? { ...f, name: v } : f)) });
  try {
    const saved = await writeCalendars({
      key: 'folder:' + folder.id + ':name',
      show: () => put(name),
      send: () => api('/folders/' + folder.id, { method: 'PATCH', body: { name } }),
      revert: () => put(was),
    });
    toast('Folder renamed', { undo: entriesOf(saved) });
    return true;
  } catch (e) {
    toast('Failed: ' + e.message, { error: true });
    return false;
  }
}

// Delete only applies to empty folders; the caller checks and explains.
export async function deleteFolder(folder) {
  try {
    const saved = await writeCalendars({ send: () => api('/folders/' + folder.id, { method: 'DELETE' }) });
    toast('Folder deleted', { title: folder.name, undo: entriesOf(saved) });
    return true;
  } catch (e) {
    toast('Failed: ' + e.message, { error: true });
    return false;
  }
}

// --- folder visibility modes (issue #6) ---------------------------------------
// Each folder has a visibility mode: all (every calendar shown), none (all
// hidden, folder stays present), custom (the user's own per-calendar set).
// All/none act by batch-setting the calendars' real visible flags, so every
// downstream consumer (event filtering, saved views) is untouched. The last
// custom selection is remembered per folder and restored on switching back.
// State shape, mirrored to the server under the folderVisibility settings key:
// {"<folderId>": {"mode": "all"|"none"|"custom", "custom": [calendarId,...]}}

export function folderMode(folderId) {
  const entry = state.folderVisibility[folderId];
  return (entry && entry.mode) || 'custom';
}

// The "All calendars" group behaves like a folder for visibility purposes but
// has no row in the folders table, so it gets a reserved key of its own in
// folderVisibility. It covers EVERY calendar, matching what that section
// lists — including the ones also filed in a folder.
export const ALL_GROUP_ID = 'loose'; // stored key kept for saved preferences

function folderCalendars(folderId) {
  return folderId === ALL_GROUP_ID
    ? state.calendars.slice()
    : state.calendars.filter((c) => (c.folderIds || []).includes(folderId));
}

// Fire-and-forget server mirror. The backend allowlist may not accept the
// key yet; in that case the mode still works for the session, silently.
function persistFolderVisibility(next) {
  set({ folderVisibility: next });
  api('/settings', { method: 'PATCH', body: { folderVisibility: next } })
    .catch(() => { /* unknown_setting until the backend allowlists the key */ });
}

// An individual calendar toggle while a containing folder is in all/none mode
// flips that folder to custom; toggles in custom mode update the remembered
// set. Called with the calendar's pre-toggle object, after the store flip.
function noteFolderCustomToggle(cal) {
  // Every calendar belongs to the All group, plus any folders it is filed in.
  const ids = [ALL_GROUP_ID, ...(cal.folderIds || [])];
  const next = { ...state.folderVisibility };
  for (const fid of ids) {
    const visibleIds = folderCalendars(fid).filter((c) => c.visible).map((c) => c.id);
    next[fid] = { mode: 'custom', custom: visibleIds };
  }
  persistFolderVisibility(next);
}

// List density only: which rows the sidebar draws, never which calendars are
// on. Kept in settings so it survives a reload like the other list prefs.
export function setSidebarActiveOnly(on) {
  set({ settings: { ...state.settings, sidebarActiveOnly: !!on } });
  api('/settings', { method: 'PATCH', body: { sidebarActiveOnly: !!on } })
    .catch(() => { /* the preference still holds for this session */ });
}

export function setFolderVisibilityMode(folderId, mode) {
  const cals = folderCalendars(folderId);
  const entry = state.folderVisibility[folderId] || { mode: 'custom', custom: null };
  const currentVisibleIds = cals.filter((c) => c.visible).map((c) => c.id);
  const nextEntry = { ...entry, mode };

  let wantVisible;
  if (mode === 'all' || mode === 'none') {
    // Leaving custom (or a never-recorded state): remember today's selection.
    if (entry.mode === 'custom' || entry.custom == null) nextEntry.custom = currentVisibleIds;
    wantVisible = () => mode === 'all';
  } else {
    const remembered = new Set(entry.custom == null ? currentVisibleIds : entry.custom);
    wantVisible = (c) => remembered.has(c.id);
  }

  const changed = cals.filter((c) => c.visible !== wantVisible(c));
  const nextVis = { ...state.folderVisibility, [folderId]: nextEntry };
  // The All group covers calendars that also live in folders, so a change
  // here moves rows those folders' own buttons are reporting on. Carry the
  // mode down rather than leaving a folder button claiming "All" over
  // calendars this just switched off.
  if (folderId === ALL_GROUP_ID) {
    for (const f of state.folders) {
      const inF = folderCalendars(f.id);
      if (inF.length === 0) continue;
      nextVis[f.id] = { mode, custom: inF.filter((c) => wantVisible(c)).map((c) => c.id) };
    }
  }
  persistFolderVisibility(nextVis);

  // Every flag in one write (#190): shown at once, one request, and all
  // put back if the save fails.
  writeCalendarVisibility(changed.map((c) => [c.id, !c.visible]))
    .catch((e) => toast('Failed: ' + e.message, { error: true }));
}

// What happened to an answer, in words: where it went, or why it didn't.
export function rsvpOutcome(result, via) {
  const verb = { ACCEPTED: 'Accepted', TENTATIVE: 'Maybe', DECLINED: 'Declined' }[result.myPartstat] || 'Answered';
  if (result.unchanged) return { text: verb + ' already; nothing new was sent.' };
  if (result.sent) {
    return { text: via === 'google' ? verb + '. Google Calendar passes your answer to the organizer.' : verb + '. The reply went to the organizer.' };
  }
  if (['sending', 'uncertain'].includes(result.reason)) return { text: result.message, error: true };
  return { text: verb + " here; the reply wasn't sent: " + (result.message || 'unknown reason'), error: true };
}

// Answer an invitation (#70): by email for one read from mail, at Google for
// one on a Google calendar. The server says whether it went.
export async function rsvpEvent(occ, answer, retryUncertain = false) {
  try {
    // An answer is never asked about (the click is the choice), and sends
    // no `over`; what else changed in Google Calendar comes back as `kept`.
    const result = await sendEventChange(occ, '/events/' + occ.eventId + '/rsvp', 'POST', { answer, retryUncertain });
    const via = occ.invite && occ.invite.via;
    const reply = via === 'google' ? null
      : { partstat: result.myPartstat, sent: result.sent, reason: result.reason, message: result.message };
    localSaved([patchOccurrence(occ.instanceId, { invite: { ...occ.invite, myPartstat: result.myPartstat, reply } })]);
    invalidateRecords(occ.eventId);
    if (via !== 'google') refreshWindow(); // Accept makes it Planned, Maybe a Maybe
    loadReviewCount(); // an answered invitation leaves the Review queue
    const out = rsvpOutcome(result, via);
    // An answer set at Google (or kept here) undoes; one mailed can't.
    toast(out.text, { error: !!out.error, undo: out.error ? [] : entriesOf(result), kept: keptOf(result) });
    return result;
  } catch (e) {
    toast("Couldn't answer: " + e.message, { error: true });
    return null;
  }
}

// --- people availability (docs/api-contract.md, People and Availability) -----

// Toggle whether a person's away/busy spans render as calendar bands.
// Persisted server-side (round-trips to the People page).
export function togglePersonVisible(person) {
  const next = !person.showOnCalendar;
  set({
    people: state.people.map((p) => (p.id === person.id ? { ...p, showOnCalendar: next } : p)),
    availSeq: state.availSeq + 1,
  });
  api('/people/' + person.id, { method: 'PATCH', body: { showOnCalendar: next } })
    .catch((e) => { toast('Failed: ' + e.message, { error: true }); loadPeople(); });
}

// "Only this person": capture everyone's showOnCalendar, leave just the
// target on. Mirrors the calendar solo: real persisted PATCHes, original
// set restored on exit.
export function enterPeopleSolo(person) {
  const saved = Object.fromEntries(state.people.map((p) => [p.id, p.showOnCalendar]));
  set({
    peopleSolo: { personId: person.id, saved },
    people: state.people.map((p) => ({ ...p, showOnCalendar: p.id === person.id })),
    availSeq: state.availSeq + 1,
  });
  for (const p of state.people) {
    const want = p.id === person.id;
    if (saved[p.id] !== want) {
      api('/people/' + p.id, { method: 'PATCH', body: { showOnCalendar: want } }).catch(() => {});
    }
  }
}

export function exitPeopleSolo() {
  const solo = state.peopleSolo;
  if (!solo) return;
  set({
    peopleSolo: null,
    people: state.people.map((p) => ({ ...p, showOnCalendar: !!solo.saved[p.id] })),
    availSeq: state.availSeq + 1,
  });
  for (const p of state.people) {
    if (p.showOnCalendar !== !!solo.saved[p.id]) {
      api('/people/' + p.id, { method: 'PATCH', body: { showOnCalendar: !!solo.saved[p.id] } }).catch(() => {});
    }
  }
}

export async function addAvailabilitySpan(personId, fields) {
  const span = await api('/people/' + personId + '/availability', { method: 'POST', body: fields });
  set({ availSeq: state.availSeq + 1 });
  loadPeople().catch(() => {});
  return span;
}

// Change an away or busy time in place (#159): dates, kind or note.
export async function updateAvailabilitySpan(personId, spanId, fields) {
  const span = await api('/people/' + personId + '/availability/' + spanId, { method: 'PATCH', body: fields });
  set({ availSeq: state.availSeq + 1 });
  loadPeople().catch(() => {});
  return span;
}

export async function deleteAvailabilitySpan(personId, spanId) {
  await api('/people/' + personId + '/availability/' + spanId, { method: 'DELETE' });
  set({ availSeq: state.availSeq + 1 });
  loadPeople().catch(() => {});
}

// People folder visibility mode: All / None / Custom, mirroring the calendar
// folders' cycle. "None" is the important one — one click silences every
// availability indicator. Custom remembers the per-person selection made
// while in custom (session-scoped memory; the flags themselves persist).
export function peopleVisibilityMode() {
  const people = state.people;
  if (people.length === 0 || people.every((p) => !p.showOnCalendar)) return 'none';
  if (people.every((p) => p.showOnCalendar)) return 'all';
  return 'custom';
}

export function setPeopleVisibilityMode(next) {
  const current = peopleVisibilityMode();
  if (current === 'custom') {
    set({ peopleVisCustom: state.people.filter((p) => p.showOnCalendar).map((p) => p.id) });
  }
  let wantVisible;
  if (next === 'all') wantVisible = () => true;
  else if (next === 'none') wantVisible = () => false;
  else {
    const remembered = new Set(state.peopleVisCustom || []);
    if (remembered.size === 0) return; // nothing to restore
    wantVisible = (p) => remembered.has(p.id);
  }
  const changed = state.people.filter((p) => p.showOnCalendar !== wantVisible(p));
  if (changed.length === 0) return;
  set({
    people: state.people.map((p) => (wantVisible(p) === p.showOnCalendar ? p : { ...p, showOnCalendar: wantVisible(p) })),
    availSeq: state.availSeq + 1,
  });
  for (const p of changed) {
    api('/people/' + p.id, { method: 'PATCH', body: { showOnCalendar: !p.showOnCalendar } })
      .catch(() => { loadPeople(); });
  }
}
