// EditorDrawer: full event editor with duration lock, all-day, tags, and an
// RRULE builder (daily / weekly-on-days / monthly / yearly / custom interval,
// ends: until date (default 12 weeks out) / count / never).
// Create mode adds an NL assist input at the top: typing there debounce-parses
// via /quickadd (400ms) and live-fills title/start/end/allDay/location below,
// with a brief flash on the fields it touched. Fields stay fully editable.

import { html, useState, useEffect, useRef, useMemo } from '../../vendor/index.js';
import { useStore, set, state, toast } from './store.js';
import { createEvent, updateEvent, deleteEvent, quickAddParse, attachToTrip, defaultTargetCalendarId, googleCalendar, editorReturn, useSeriesValue } from './actions.js';
import { api, loadPeople, ensureFullOccurrence } from './api.js';
import { saveEditorDraft, clearEditorDraft, discardEditorWithUndo } from './drafts.js';
import { TripRow } from './Trips.js';
import { trapFocus } from '../ui/DayExpand.js';
import { primeKeyboard } from '../lib/ioskeyboard.js';
import { PlaceInput, pickFillText, calendarPlaceNear } from './PlaceInput.js';
import { PeopleInput } from './PeopleInput.js';
import { ZonePicker } from './ZonePicker.js';
import { RichText } from './RichText.js';
import { Icon } from '../ui/icons.js';
import {
  DAY_CODES, ruleParts, ruleBase, joinRule, weekOfMonth, describeRepeat, repeatEnd, withRepeatEnd,
  monthDayRule, monthlyOptions, MAX_INTERVAL, REPEAT_UNITS, repeatChoiceLabels, intervalProblem,
} from '../lib/repeat.js';
import { isEmptyHtml } from '../lib/richtext.js';
import {
  parseISO, toInputValue, fromInputValue, toISOWithOffset, addDaysDate, pad, localTz,
  dateOfDayKey, eventDuration, wallTimeInZone, sameClock, tzCity, tzOffsetLabel, fmtRange,
  allDayFields, allDayInputs, addDaysKey, diffDaysKey, fmtTime, fmtWeekdayShort, todayKey, typedInstants,
} from '../lib/dates.js';
import {
  TIMED_CHOICES, ALLDAY_CHOICES, REMINDER_UNITS, fmtOffsetMinutes, fmtReminder,
  entryToMinutes, normalizeMinutesList, effectiveReminders, toMinutes,
} from '../lib/reminders.js';
import { CalendarSelect } from '../ui/CalendarSelect.js';
import { PHONE_QUERY } from '../lib/breakpoints.js';
import { DateField, TimeField } from './WhenFields.js';
import { useMarkerSuggest } from './MarkerSuggest.js';
import { newUnwritableTags, TAG_NAME_HINT } from '../lib/markersuggest.js';
import { parseClockText, resolveClock, minsToHHMM, hhmmToMins, durationLabel } from '../lib/whenparse.js';
import { editedWords, timeChange } from '../lib/changeline.js';
import { changedFields, fieldLines, sameOpening, editorBase, newShowAsOf } from '../lib/editfields.js';
import { openSeriesChange, cancelSeriesChange, seriesPlans } from './serieschange.js';
import { SeriesDialog } from './SeriesDialog.js';
import { creationLine } from '../lib/seriesplan.js';
import { seriesScopes } from './scopes.js';
import { timeOf, comparedOne } from './googlechange.js';
import { fieldNoun, useSeriesLabel } from '../lib/planwords.js';
import { stepBack, afterHistorySettles, holdEntry, stackDepth } from './historysteps.js';

const BYDAY = [['MO', 'Mon'], ['TU', 'Tue'], ['WE', 'Wed'], ['TH', 'Thu'], ['FR', 'Fri'], ['SA', 'Sat'], ['SU', 'Sun']];

// Occurrence payloads and NL drafts carry people as plain names; the editor
// works in {id, name} chips so it can save by id. Resolve each name against the
// directory (loaded before first paint, so this is reliable). A name that
// matches nobody becomes a proposal with a null id — PeopleInput asks before
// anything is created, and submit refuses to guess.
function toPeopleChips(names) {
  return (names || [])
    .map((n) => String(n == null ? '' : n).trim())
    .filter((name) => name !== '')
    .map((name) => {
      const hit = state.people.find((p) => p.name.toLowerCase() === name.toLowerCase());
      return hit ? { id: hit.id, name: hit.name } : { id: null, name };
    });
}

// The repeat controls -> RRULE text. Monthly follows the start the way
// Google's does: day N, or the Nth (or last) weekday of the start. A rule the
// controls can't say (r.custom) is kept as it came, with only its end taken
// from the Ends controls. `start` is the start as a Date of wall fields.
function buildRrule(r, allDay = false, tz = null, start = null) {
  if (!r) return null;
  const end = { kind: r.ends, until: r.until, count: r.count };
  if (r.custom) return withRepeatEnd(r.custom, end, allDay, tz);
  if (r.freq === 'none') return null;
  const parts = ['FREQ=' + r.freq];
  if (r.interval > 1) parts.push('INTERVAL=' + r.interval);
  if (r.freq === 'WEEKLY' && r.byday && r.byday.length) parts.push('BYDAY=' + r.byday.join(','));
  // Only an explicit weekday choice; anything else (a draft saved before
  // the choice existed) is day of the month, what a bare monthly rule means.
  if (r.freq === 'MONTHLY' && start && (r.monthly === 'nth' || r.monthly === 'last')) {
    const { nth, last } = weekOfMonth(start);
    const n = (r.monthly === 'last' && last) || nth === 5 ? -1 : nth;
    parts.push('BYDAY=' + n + DAY_CODES[start.getDay()]);
  } else if (r.freq === 'MONTHLY' && start) {
    const day = monthDayRule(r.monthly, start);
    if (day) parts.push(day);
  }
  return withRepeatEnd(parts.join(';'), end, allDay, tz);
}

// A rule without its end, compared loosely: INTERVAL=1 and a monthly
// BYMONTHDAY on the start's own day say nothing a bare rule doesn't.
function looseBase(rrule, start) {
  const p = ruleParts(ruleBase(rrule));
  if (p.INTERVAL === '1') delete p.INTERVAL;
  if (p.FREQ === 'MONTHLY' && start && p.BYMONTHDAY === String(start.getDate()) && !p.BYDAY && !p.BYSETPOS) delete p.BYMONTHDAY;
  return joinRule(p);
}

// The clock a timed series' end date is read and written on: the zone the
// event keeps, when that isn't this device's; null means this device.
function untilZone(occ) {
  return occ && !occ.allDay && !occ.floating && occ.tzid && occ.tzid !== 'UTC' && !sameClock(occ.tzid, localTz()) ? occ.tzid : null;
}

// RRULE text -> the repeat controls. A rule they can't rebuild exactly
// ("every 2nd and 4th Tuesday", a rule from another app) is kept whole as
// r.custom rather than flattened into something else on the next save.
function parseRrule(rrule, tz = null, start = null) {
  const r = { freq: 'none', interval: 1, byday: [], monthly: 'day', ends: 'never', until: '', count: 10, custom: null };
  if (!rrule) return r;
  const p = ruleParts(rrule);
  if (['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'].includes(p.FREQ)) r.freq = p.FREQ;
  r.interval = Number(p.INTERVAL) || 1;
  if (p.FREQ === 'WEEKLY' && p.BYDAY) r.byday = p.BYDAY.split(',');
  if (p.FREQ === 'MONTHLY' && p.BYDAY) r.monthly = /^-1/.test(p.BYDAY) ? 'last' : 'nth';
  else if (p.FREQ === 'MONTHLY' && p.BYMONTHDAY) {
    r.monthly = p.BYSETPOS === '-1' ? 'clamp' : p.BYMONTHDAY === '-1' ? 'lastday' : /^-[2-7]$/.test(p.BYMONTHDAY) ? 'fromend' : 'day';
  }
  Object.assign(r, (({ kind, until, count }) => ({ ends: kind, until, count }))(repeatEnd(rrule, tz)));
  if (r.freq === 'none' || looseBase(buildRrule({ ...r, ends: 'never' }, false, null, start), start) !== looseBase(rrule, start)) {
    r.custom = rrule;
  }
  return r;
}

// Start and End as instants. The fields are wall-clock readings; they are read
// on this device's clock unless the owner picked a zone (form.tzTouched), in
// which case "3:00 PM" means 3:00 PM there. Untouched stays on the exact old
// path, so drafts saved before the zone picker existed behave as they did.
// Both read the end by the server's rule for typed clocks (typedInstants): a
// start in a spring-forward gap carries its push to the end, so 02:30 to
// 03:30 that day is an hour, never an end on the start's instant (#222).
function formInstants(form) {
  if (form.allDay) {
    // Whole days at local midnight, end exclusive, whatever times the fields
    // held before All day was ticked.
    const f = allDayFields(form.start, form.end);
    const v = allDayInputs(f.start, f.end);
    return [fromInputValue(v.start), fromInputValue(v.end)];
  }
  return typedInstants(form.start, form.end, form.tzTouched && form.tz && !form.floating ? form.tz : null);
}

// A calendar's "New timed events keep their clock time in any zone" (#167): what a new event's toggle starts at.
const calFloats = (calendarId) => !!(state.calendars.find((c) => c.id === Number(calendarId)) || {}).floatTimed;
// Free or busy as a save will store it (#303): the person's choice, else, on a
// new event, its calendar's rule for a new event of its kind, which follows the
// calendar and the all-day setting until the person picks.
const showAsOf = (fm) => (fm.showAsTouched ? fm.showAs : newShowAsOf(state.calendars.find((c) => c.id === Number(fm.calendarId)), !!fm.allDay));

// The quiet zone control on the duration line. A link until clicked, because
// almost every event is in the zone you are sitting in and a 420-entry select
// on every editor open would be noise (and costs a formatter per entry).
// Picking a zone keeps the typed clock time and changes the instant, the way
// Google Calendar does: you type "3:00 PM", pick New York, and mean 3 PM there.
// The line then says what that is on this device, so the consequence is never
// a surprise.
function ZoneControl({ form, occ, onPick }) {
  const [open, setOpen] = useState(false);
  const device = localTz();
  const tz = form.tz || device;
  const elsewhere = form.tzTouched && !sameClock(tz, device);
  let here = '';
  if (elsewhere) {
    const [s, en] = formInstants(form);
    if (!isNaN(s) && !isNaN(en)) here = fmtRange(s, en, false) + ' on this device (' + tzCity(device) + ')';
  }
  // A stored zone that keeps a different clock from this device, e.g. an event
  // made at home, opened while travelling. UTC is what imports write when the
  // zone is unknown, so it is not worth announcing.
  const stored = occ && occ.tzid && occ.tzid !== 'UTC' && !form.tzTouched && !sameClock(occ.tzid, device) ? occ.tzid : null;
  const title = stored
    ? 'Times are shown on this device\'s clock. This event is stored in ' + tzCity(stored) + ' time (' + tzOffsetLabel(stored) + '), which is the clock it repeats on. Pick a zone to enter the time as it reads there.'
    : 'Pick a zone to enter the time as it reads there, for example a flight or a call in another city.';
  return html`<span class="bc-zone">
    ${open
      ? html`<${ZonePicker} className="bc-zone-select" ariaLabel="Time zone" value=${tz} extra=${[device, occ && occ.tzid].filter(Boolean)} autoFocus=${true} onChange=${onPick} />`
      : html`<button type="button" class="bc-ed-chip bc-zone-btn" title=${title} aria-label=${'Time zone: ' + tzCity(tz) + '. Change'} onClick=${() => { primeKeyboard(); setOpen(true); }}><${Icon} name="globe" size=${12} />${tzCity(tz)} time<${Icon} name="chevronDown" size=${10} /></button>
          ${stored && html`<button
            type="button" class="bc-link-btn bc-zone-btn"
            title=${'This event is stored in ' + tzCity(stored) + ' time (' + tzOffsetLabel(stored) + '). Switch the fields to that clock; the event does not move.'}
            onClick=${() => { setOpen(true); onPick(stored); }}
          >edit in ${tzCity(stored)} time</button>`}`}
    ${here && html`<span class="bc-zone-here">= ${here}</span>`}
  </span>`;
}

// Smart default: bounded 12 weeks out rather than never-ending.
function defaultUntil(startDate) {
  const d = addDaysDate(startDate, 12 * 7);
  return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
}

// A datetime-local value in parts, and back.
const dateOf = (v) => String(v || '').slice(0, 10);
const minsOf = (v) => hhmmToMins(String(v || '').slice(11, 16));
const joinWhen = (key, mins) => key + 'T' + minsToHHMM(mins);
const shiftWhen = (v, minutes) => toInputValue(new Date(fromInputValue(v).getTime() + minutes * 60000));

// Whether this user reads a 24-hour clock, from how their time format prints 1 PM.
const reads24h = () => /13/.test(fmtTime(new Date(2000, 0, 1, 13, 0)));

// A calendar whose events are mine: there "Maybe" is the event's own status
// (tentative), which other calendar apps and Google see too.
const isMineCal = (cal) => !cal || (cal.role || 'mine') === 'mine';

// All-day occurrences carry literal dates at +00:00; parsing them as
// instants would land a day early west of UTC (saving then actually moved
// the event back a day). Anchor them to local midnight instead.
const anchor = (iso, allDay) => (allDay ? dateOfDayKey(iso.slice(0, 10)) : parseISO(iso));

/**
 * The form an event opens as, or a new event's from its draft: the one
 * reading of an event as form fields. The editor seeds its form with it
 * once per opening, and reads the base of a save with it (baseOf), so the
 * form and the base it is compared with are the same kind of thing.
 */
function seedForm(occ, draft = {}, seriesRule = '') {
  // A blank new event starts at the next quarter hour, not at 5:39.
  const start = occ ? anchor(occ.start, occ.allDay) : (draft.start ? anchor(draft.start, !!draft.allDay) : new Date(Math.ceil(Date.now() / 900000) * 900000));
  const end = occ ? anchor(occ.end, occ.allDay) : (draft.end ? anchor(draft.end, !!draft.allDay) : new Date(start.getTime() + 3600000));
  // A draft that names its own zone (a Google Calendar link's ctz) opens
  // in that zone, so saving keeps it: a repeating 9:00 London meeting
  // stays 9:00 in London (audit, 0.9.14).
  const draftZone = !occ && draft.tzid && draft.tzid !== 'UTC' && !draft.allDay && !sameClock(draft.tzid, localTz()) ? draft.tzid : null;
  return {
    title: occ ? occ.title : (draft.title || ''),
    // New events land on the draft's calendar, else the user's default
    // calendar (settings), else the first local calendar.
    calendarId: occ ? occ.calendarId : (draft.calendarId || defaultTargetCalendarId()),
    start: draftZone ? wallTimeInZone(start, draftZone) : toInputValue(start),
    end: draftZone ? wallTimeInZone(end, draftZone) : toInputValue(end),
    allDay: occ ? !!occ.allDay : !!draft.allDay,
    // The zone Start and End are read in. It opens as this device's zone,
    // which is how the fields above are filled, so nothing changes unless
    // the owner picks another; only then (tzTouched) is it also saved as the
    // event's zone. An untouched edit never rewrites a stored zone.
    tz: draftZone || localTz(),
    tzTouched: !!draftZone,
    // Floating (#167): the same clock time in any zone. A new event starts
    // from quick add's words, else its calendar's setting, until the toggle
    // is used (floatTouched).
    floating: occ ? !!occ.floating : !!(draft.floating || (!draft.allDay && calFloats(draft.calendarId || defaultTargetCalendarId()))),
    floatTouched: false,
    isContainer: occ ? !!occ.isContainer : !!draft.isContainer,
    // Planned or Maybe, on my own calendars (status confirmed / tentative).
    rel: (occ ? occ.relationship : draft.relationship) === 'maybe' ? 'maybe' : 'planned',
    // Whether it takes up time (#303): an event's own value; a new event's
    // follows its calendar's rule (showAsOf) until the person picks one.
    showAs: occ ? (occ.showAs === 'free' ? 'free' : 'busy') : (draft.showAs === 'free' ? 'free' : 'busy'),
    showAsTouched: !!occ || draft.showAs === 'free' || draft.showAs === 'busy',
    location: occ ? (occ.location || '') : (draft.location || ''),
    locationLat: occ ? (occ.locationLat != null ? occ.locationLat : null)
      : (draft.locationLat != null ? draft.locationLat : null),
    locationLng: occ ? (occ.locationLng != null ? occ.locationLng : null)
      : (draft.locationLng != null ? draft.locationLng : null),
    // Only a place picked in this session (or carried from quick add) sends
    // its provider; an existing event's coordinates go back unchanged.
    locationProvider: occ ? null : (draft.locationProvider || null),
    url: occ ? (occ.url || '') : '',
    description: occ ? (occ.description || '') : (draft.description || ''),
    tags: occ ? (occ.tags ? occ.tags.join(', ') : '') : (Array.isArray(draft.tags) ? draft.tags.join(', ') : ''),
    people: toPeopleChips(occ ? (occ.people || []) : (draft.personNames || [])),
    rrule: parseRrule(occ
      ? (occ.recurring ? (occ.rrule || seriesRule || '') : '')
      : (draft.rrule || ''), untilZone(occ), start),
    // null = inherit calendar/global defaults; a list = explicit override
    // (minutes before start; [] = no reminders). A new event brought from
    // quick add may carry an alert from its text.
    reminders: occ && occ.reminderSource === 'event'
      ? (occ.reminders || []).map((r) => Number(r.minutes) || 0)
      : (!occ && Array.isArray(draft.reminders) && draft.reminders.length ? draft.reminders.map((m) => Number(m) || 0) : null),
  };
}

/**
 * A form as the request fields a save can send, every one: the time with the
 * clocks typed, the place, the reminders as a list or null (inherit), the
 * trip and floating flags, and Planned or Maybe as the status where it is
 * one (`mine`: the form's calendar is one of mine). `occ`: the event the
 * editor is open on, for the zone a repeat's end is read in. `shown`: the
 * event as the person has been shown it (baseOf), whose own zone the time
 * keeps unless one is picked: the zone is the event's, not a field the
 * form holds, so the form and its base read it from the same event.
 */
function formFields(fm, occ, mine, shown = occ) {
  const [fs, fe] = formInstants(fm);
  const out = {
    title: fm.title,
    calendarId: Number(fm.calendarId),
    start: toISOWithOffset(fs),
    end: toISOWithOffset(fe),
    // The clocks typed, in the zone they were typed in (api-contract.md,
    // `typed`): 02:30 typed on a spring change day is a clock its
    // instant can't hold, and a typed time is a value, not a delta.
    ...(fm.allDay ? {} : { typed: { start: fm.start, end: fm.end, tz: fm.tzTouched && fm.tz ? fm.tz : localTz() } }),
    allDay: fm.allDay,
    location: fm.location || null,
    // Picked coordinates persist directly; free-typed text sends null so
    // stale coordinates clear and the lazy geocode re-resolves later.
    locationLat: fm.location ? fm.locationLat : null,
    locationLng: fm.location ? fm.locationLng : null,
    // Which geocoder found a picked place; the server records provenance
    // only when the coordinates changed.
    ...(fm.locationProvider ? { locationProvider: fm.locationProvider } : {}),
    url: fm.url || null,
    description: isEmptyHtml(fm.description) ? null : fm.description,
    tagNames: fm.tags.split(',').map((t) => t.trim()).filter(Boolean),
    // Ids, never names: a name-keyed save can't tell a new person from a
    // stale copy of a renamed one, and resolves that ambiguity by creating a
    // duplicate. Proposed chips (id null) are blocked before a save, so
    // every chip here is a directory person the user confirmed.
    personIds: fm.people.map((c) => c.id),
    rrule: buildRrule(fm.rrule, fm.allDay, fm.tzTouched ? fm.tz : untilZone(occ), fromInputValue(fm.start)),
    // null inherits the calendar's or the person's defaults; a list is the
    // event's own.
    reminders: fm.reminders === null ? null : normalizeMinutesList(fm.reminders),
    // A trip clearing on a trip that still has attached events gets the
    // server's trip_has_members refusal, which updateEvent words.
    isContainer: !!fm.isContainer,
    // Floating (#167): never on an all-day event.
    floating: !!fm.floating && !fm.allDay,
    // Planned or Maybe is the event's status on my own calendars.
    ...(mine ? { status: fm.rel === 'maybe' ? 'tentative' : 'confirmed' } : {}),
    showAs: showAsOf(fm),
  };
  // A zone the owner picked becomes the event's own zone: it is what a
  // repeating event keeps its clock time in across DST changes. All-day
  // events are dates and have no use for one.
  const picked = fm.tzTouched && !fm.allDay && !fm.floating ? fm.tz : null;
  // An event in no series (and a new one): the time is one value, sent
  // whole, its zone the one picked, else the timed event's own as shown,
  // else this device's, the clock the fields were filled on
  // (googlechange.js timeOf). Changed as one (lib/editfields.js, the Time
  // row): any part of it differing from the base sends all of it. A series
  // keeps its own request shape: the zone only when picked.
  const own = shown && !shown.allDay ? shown.tzid : null;
  if (!(occ && occ.recurring)) Object.assign(out, timeOf(null, { start: out.start, end: out.end, allDay: fm.allDay, tzid: picked || own || localTz() }));
  else if (picked) out.tzid = picked;
  return out;
}

// A new event's base for the fields that have a default: one left at its
// default is not sent, and the server applies the same default.
const NEW_EVENT_BASE = { reminders: null, isContainer: false, floating: false, status: 'confirmed' };
const sameValue = (a, b) => JSON.stringify(a === undefined ? null : a) === JSON.stringify(b === undefined ? null : b);

/**
 * The one base of an opening of the editor: for each field, what the person
 * has most recently been shown. `opened` is the form as this opening seeded
 * it (with the rich-text box's own tidying of the notes); after a question
 * (googlechange.js editorShown), each field the question showed is Google's
 * value as it showed it, read through seedForm from the event as shown
 * (editorBase), and every other field keeps its value from `opened`.
 * Computed from the data: a form field is the question's when reading the
 * shown event gives it another value than reading the event as opened.
 * Returns { occ, form }: the event as shown, whose values sendEventChange
 * sends as `over`, and the base as a form.
 */
function baseOf(editor, opened) {
  const shown = editorBase(editor);
  if (!opened || !editor || !editor.occ || shown === editor.occ) return { occ: shown, form: opened };
  const was = seedForm(editor.occ, {}, editor.rrule);
  const now = seedForm(shown, {}, editor.rrule);
  const form = { ...opened };
  for (const k of Object.keys(now)) if (!sameValue(now[k], was[k])) form[k] = now[k];
  return { occ: shown, form };
}

/**
 * What a Save sends, from the one base (baseOf): the request fields of the
 * form that differ from the base's (changedFields; the repeat rule only
 * when the repeat controls differ from the base's), and `occ`, the event as
 * shown, whose values for exactly those fields go out as `over`
 * (googlechange.js overOf). A new event sends every field but the ones left
 * at their default. `base` is the base as a form, for the toast's words and
 * the series dialog's lines. The base is what was shown of what the Save
 * changes: a question about one day shows that day's values, so it moves
 * the base of a Save of that day (scope 'this', or an event in no series)
 * and not of one to all events or this and following, which is compared
 * with nothing (no `over`, googlechange.js comparedOne) and goes from the
 * day as the editor opened, as it would had no question been asked.
 */
function saveOf(editor, opened, form, scope) {
  const mine = isMineCal(state.calendars.find((c) => c.id === Number(form.calendarId)));
  if (!editor.occ) {
    const fields = formFields(form, null, mine);
    for (const [k, v] of Object.entries(NEW_EVENT_BASE)) if (sameValue(fields[k], v)) delete fields[k];
    // Free or busy goes only when the person picked it; else the server
    // applies the rule the control showed (GoogleWriter::newShowAs).
    if (!form.showAsTouched) delete fields.showAs;
    return { occ: null, fields, base: null, was: {} };
  }
  const base = comparedOne(editor.occ, { scope }) ? baseOf(editor, opened) : { occ: editor.occ, form: opened };
  const fields = formFields(form, editor.occ, mine, base.occ);
  // No base to compare with: everything goes.
  if (!base.form) return { occ: base.occ, fields, base: null, was: {} };
  const was = formFields(base.form, editor.occ, mine, base.occ);
  return {
    occ: base.occ,
    fields: changedFields(fields, was, { rruleTouched: JSON.stringify(form.rrule) !== JSON.stringify(base.form.rrule) }),
    base: base.form,
    was,
  };
}

export function EditorDrawer() {
  const editor = useStore((s) => s.editor);
  const knownTags = useStore((s) => s.tags);
  // The opening this editor is: the state it was opened as, kept while the
  // store only moves what may change under an open editor (lib/editfields.js
  // sameOpening: where Back returns, what the person has been shown). The
  // form is the person's from the moment it opens until it closes, so every
  // effect that seeds or sets the editor up runs per opening, never because
  // the event was refreshed underneath (a poll, a question's read-back, a
  // split followed).
  const openingRef = useRef(null);
  const opening = sameOpening(openingRef.current, editor) ? openingRef.current : editor;
  openingRef.current = opening;
  // A save for all events asking for its plan, or waiting in the dialog.
  const seriesAsk = useStore((s) => (s.seriesChange && s.seriesChange.kind === 'editor' ? (s.seriesChange.hidden ? 'asking' : 'open') : null));
  // The drawer closing (Back, Esc elsewhere) takes its dialog with it.
  useEffect(() => () => {
    if (state.seriesChange && state.seriesChange.kind === 'editor') cancelSeriesChange();
  }, [opening]);
  const panelRef = useRef(null);

  const [form, setForm] = useState(null);
  const [durationLock, setDurationLock] = useState(true);
  const [scope, setScope] = useState('this');
  // Set to the whole series by a calendar change, not by hand (below).
  const autoScope = useRef(false);
  const scopeRef = useRef(null); // the Apply to select, where the series dialog's "Change scope" returns
  // Custom reminder entry (number + unit) revealed by the Custom option.
  const [remCustom, setRemCustom] = useState(null); // {n, unit} | null

  // The form as this opening seeded it, as JSON: what the base of a save
  // and the dirty mark start from (baseOf; NL text counts too).
  const initialSnapRef = useRef(null);
  const openedForm = () => {
    try { return initialSnapRef.current == null ? null : JSON.parse(initialSnapRef.current); } catch { return null; }
  };

  // NL assist (create mode): debounce-parse, race-guard, flash filled fields.
  const [nlText, setNlText] = useState('');
  const [nlFlash, setNlFlash] = useState(null); // Set of field names, or null
  const nlTimer = useRef(0);
  const nlReq = useRef(0);
  const flashTimer = useRef(0);

  // A place the quick fill found opens the Location candidates (0.6.2):
  // typed text alone lands wherever a later lookup guesses (the Corner Bistro
  // in another city), so the choice is offered right away. Nothing is picked for you.
  // While typing it only opens; on Enter or Fill the cursor moves there too.
  const [placeAsk, setPlaceAsk] = useState(null);
  // What the quick fill falls back to: the form as the editor opened it (a
  // dragged range, a clicked day, a person or calendar it started from) plus
  // anything changed by hand since. The quick fill sets a field only when the
  // text says something about it, so "stay at the lake" typed over a
  // four-day selection keeps the four days (it used to become today at 2 PM),
  // and deleting a date from the text puts the editor's dates back.
  const nlBase = useRef(null);
  const applyNlDraft = (d, fromEnter = false) => {
    if (!d) return;
    if (d.location) setPlaceAsk((p) => ({ seq: ((p && p.seq) || 0) + 1, focus: fromEnter }));
    const touched = [];
    setForm((f) => {
      if (!f) return f;
      const base = nlBase.current || f;
      const nf = { ...f };
      nf.title = d.title || base.title;
      // A server without these flags: the parse decides, as before.
      const when = d.when || { date: true, time: true };
      if (d.start && d.end && when.date) {
        nf.start = toInputValue(parseISO(d.start));
        nf.end = toInputValue(parseISO(d.end));
        nf.allDay = !!d.allDay;
      } else if (d.start && d.end && when.time && !d.allDay) {
        // A time and no date ("dinner at 7pm"): that time, on the day the
        // editor opened with, for the parsed length.
        const day = fromInputValue(base.start);
        const ps = parseISO(d.start);
        const s = new Date(day.getFullYear(), day.getMonth(), day.getDate(), ps.getHours(), ps.getMinutes());
        nf.start = toInputValue(s);
        nf.end = toInputValue(new Date(s.getTime() + (parseISO(d.end) - ps)));
        nf.allDay = false;
      } else {
        nf.start = base.start;
        nf.end = base.end;
        nf.allDay = base.allDay;
      }
      if (d.location) {
        nf.location = d.location;
        // Parsed free text: stale picked coordinates no longer apply.
        nf.locationLat = null;
        nf.locationLng = null;
        nf.locationProvider = null;
      } else {
        nf.location = base.location;
        nf.locationLat = base.locationLat;
        nf.locationLng = base.locationLng;
        nf.locationProvider = base.locationProvider;
      }
      // A repeat the text names (#165); otherwise the editor's own stays.
      nf.rrule = d.rrule ? parseRrule(d.rrule, null, fromInputValue(nf.start)) : base.rrule;
      // An alert the text names ("alert 30 minutes"); otherwise the editor's own.
      nf.reminders = Array.isArray(d.reminders) && d.reminders.length ? d.reminders.map((m) => Number(m) || 0) : base.reminders;
      // "#food" adds to the tags the editor opened with, and "/friends" picks
      // the calendar (#86); text without them leaves both as they are. From
      // the opening tags, not the current ones, so typing "#f", "#fo",
      // "#food" ends with one tag.
      if (Array.isArray(d.tags) && d.tags.length) {
        const baseTags = String(base.tags || '').split(',').map((t) => t.trim()).filter(Boolean);
        const addTags = d.tags.filter((t) => !baseTags.some((b) => b.toLowerCase() === t.toLowerCase()));
        nf.tags = baseTags.concat(addTags).join(', ');
      }
      if (d.calendarFromText && d.calendarId) nf.calendarId = d.calendarId;
      // "7am floating" (#167); text without the word leaves the toggle as it was.
      if (d.floating && !nf.floating) { nf.floating = true; nf.floatTouched = true; touched.push('floating'); }
      // People the editor started with stay; the text adds to them.
      const named = toPeopleChips(d.personNames || []);
      nf.people = [...base.people, ...named.filter((p) => !base.people.some((b) => b.name.toLowerCase() === p.name.toLowerCase()))];
      for (const k of ['title', 'start', 'end', 'allDay', 'location', 'tags', 'calendarId']) if (nf[k] !== f[k]) touched.push(k);
      if (JSON.stringify(nf.people) !== JSON.stringify(f.people)) touched.push('people');
      if (JSON.stringify(nf.rrule) !== JSON.stringify(f.rrule)) touched.push('rrule');
      return nf;
    });
    if (touched.length) {
      setNlFlash(new Set(touched));
      clearTimeout(flashTimer.current);
      flashTimer.current = setTimeout(() => setNlFlash(null), 900);
    }
  };

  const runNlParse = async (v, fromEnter = false) => {
    if (!v.trim()) return;
    const id = ++nlReq.current;
    try {
      const d = await quickAddParse(v);
      if (id === nlReq.current) applyNlDraft(d, fromEnter);
    } catch { /* assist is best-effort */ }
  };

  const onNlInput = (e) => {
    const v = e.target.value;
    setNlText(v);
    clearTimeout(nlTimer.current);
    if (!v.trim()) return;
    nlTimer.current = setTimeout(() => runNlParse(v), 400);
  };

  // Enter parses immediately instead of submitting the half-filled form; the
  // debounce (and its possible LLM round-trip) shouldn't gate quick entry.
  const onNlKeyDown = (e) => {
    if (e.key === 'Enter') {
      e.preventDefault();
      clearTimeout(nlTimer.current);
      runNlParse(nlText, true);
    }
  };

  // `/`, `#` and `@` offer calendars, tags and people, as in quick add (#169).
  const nlInputRef = useRef(null);
  const nlMarkers = useMarkerSuggest(nlInputRef, nlText, (v) => onNlInput({ target: { value: v } }));

  // Cmd/Ctrl+Enter anywhere in the editor does what Create (or Save) does.
  // From the plain-language box its text is read first, so typing and saving
  // is one step. The submit waits for the render that has the read fields.
  const [submitSoon, setSubmitSoon] = useState(false);
  useEffect(() => {
    if (!submitSoon) return;
    setSubmitSoon(false);
    if (panelRef.current) panelRef.current.requestSubmit();
  }, [submitSoon]);
  const onFormKeyDown = async (e) => {
    if (e.key !== 'Enter' || !(e.metaKey || e.ctrlKey) || e.isComposing) return;
    e.preventDefault();
    e.stopPropagation();
    if (e.target.closest && e.target.closest('.bc-nl') && nlText.trim()) {
      clearTimeout(nlTimer.current);
      await runNlParse(nlText, true);
    }
    setSubmitSoon(true);
  };
  const saveKeys = /Mac|iPhone|iPad/.test(navigator.platform || '') ? '⌘ Enter' : 'Ctrl+Enter';

  useEffect(() => () => { clearTimeout(nlTimer.current); clearTimeout(flashTimer.current); }, []);

  // The rich-text editor rewrites the description into its own canonical
  // markup as it loads (an empty one becomes "<div><br></div>"). Take that
  // value AND move the dirty baseline with it: the editor tidying its own
  // seed is not something the user typed, and counting it as an edit made
  // opening an event and closing it ask to discard changes.
  const adoptSeededDescription = (htmlValue) => {
    if (initialSnapRef.current != null) {
      try {
        const snap = JSON.parse(initialSnapRef.current);
        snap.description = htmlValue;
        initialSnapRef.current = JSON.stringify(snap);
      } catch { /* malformed baseline: leave it, worst case is one prompt */ }
    }
    setForm((f) => (f && f.description !== htmlValue ? { ...f, description: htmlValue } : f));
  };

  // Keep state.editorDirty current, and keep a dirty form durable: written
  // to sessionStorage as it changes, cleared when it is not dirty, saved, or
  // deliberately dropped. That is what lets closing be undoable and a
  // version reload be safe (drafts.js).
  // Dirty means the form differs from the same base a Save compares with
  // (baseOf), so after a question a form holding only what Google holds now
  // is not dirty, and one holding anything else is, until it is saved.
  const shownNow = editor ? editor.shown : null;
  useEffect(() => {
    const opened = openedForm();
    if (!form || !opened) return;
    const dirty = JSON.stringify(form) !== JSON.stringify(baseOf(state.editor, opened).form)
      || (nlText || '').trim() !== ((editor && editor.nlText) || '').trim();
    if (dirty !== state.editorDirty) set({ editorDirty: dirty });
    if (dirty) saveEditorDraft({ editor: state.editor, form, nlText, initialSnap: initialSnapRef.current });
    else clearEditorDraft();
  }, [form, nlText, shownNow]); // eslint-disable-line

  // Scheduling assist (docs/api-contract.md, People and Availability): when the event's
  // people are away/busy during its time, warn inline under the People
  // field. Best-effort and debounced; never blocks saving.
  const [availWarn, setAvailWarn] = useState([]);
  const availTimer = useRef(0);
  const availReq = useRef(0);
  const warnPeople = form ? (form.people || []).map((c) => c.name) : [];
  const warnStart = form ? form.start : '';
  const warnEnd = form ? form.end : '';
  useEffect(() => {
    clearTimeout(availTimer.current);
    if (warnPeople.length === 0 || !warnStart || !warnEnd) { setAvailWarn([]); return undefined; }
    availTimer.current = setTimeout(async () => {
      const id = ++availReq.current;
      try {
        const s = fromInputValue(warnStart);
        const e = fromInputValue(warnEnd);
        if (isNaN(s) || isNaN(e)) return;
        const d = await api('/availability/check?' + new URLSearchParams({
          start: toISOWithOffset(s), end: toISOWithOffset(e), names: warnPeople.join(','),
        }));
        if (id === availReq.current) setAvailWarn((d && d.conflicts) || []);
      } catch { /* assist only */ }
    }, 300);
    return () => clearTimeout(availTimer.current);
  }, [warnPeople.join('|'), warnStart, warnEnd]); // eslint-disable-line

  useEffect(() => {
    if (!editor) { setForm(null); return; }
    const occ = editor.occ;
    // The window carries the grid's fields only; description, cadence,
    // reminders and zone seed from the single-event record (#15). Fetch it
    // BEFORE seeding rather than seeding partial and re-seeding when it
    // lands: that would flip fields under the user's cursor and move the
    // dirty baseline. Opened from the popover or detail view the record is
    // already merged and this is a no-op. A copy marked stale (something
    // changed since it was fetched, #300) is fetched again the same way.
    // If the fetch fails (offline), seed from what the copy had, once,
    // rather than never opening.
    if (occ && (!occ.full || occ.stale) && !occ._detailFailed) {
      setForm(null);
      let alive = true;
      ensureFullOccurrence(occ.instanceId).then((full) => {
        if (!alive || !sameOpening(state.editor, editor)) return;
        set({ editor: { ...state.editor, occ: full && full.full && !full.stale ? full : { ...occ, _detailFailed: true } } });
      });
      return () => { alive = false; };
    }
    const initial = seedForm(occ, editor.draft || {}, editor.rrule);
    setForm(initial);
    nlBase.current = initial;
    // A new event that arrives with a title (quick add's More options, a
    // pasted calendar link, a copy) is work already done: it is measured
    // against an untitled one, so closing it offers Undo instead of
    // silently dropping it.
    initialSnapRef.current = JSON.stringify(!occ && initial.title.trim() ? { ...initial, title: '' } : initial);
    set({ editorDirty: false });
    // Putting a draft back (Undo after a close, or after a reload): the form
    // as it was, against the ORIGINAL baseline so it is still dirty.
    if (editor.restore && editor.restore.form) {
      setForm(editor.restore.form);
      nlBase.current = editor.restore.form;
      if (editor.restore.initialSnap) initialSnapRef.current = editor.restore.initialSnap;
      set({ editorDirty: true });
    }
    setScope('this');
    autoScope.current = false;
    setDurationLock(true);
    setRemCustom(null);
    setNlText((editor.restore && editor.restore.nlText) || editor.nlText || '');
    setNlFlash(null);
    nlReq.current++; // void any in-flight parse from a previous open
    // Transferred from quick add: re-parse the carried text once so the form
    // reflects anything typed after the bar's last debounce fired.
    if (!editor.occ && editor.nlText && editor.nlText.trim()) {
      const id = ++nlReq.current;
      quickAddParse(editor.nlText)
        .then((d) => { if (id === nlReq.current) applyNlDraft(d); })
        .catch(() => { /* assist is best-effort */ });
    }
  }, [opening]);

  // Phone (0.6.0): the editor is a full screen, so Back closes it, the way
  // it closes the event sheet. Opened from that sheet (Edit), it stacks its
  // entry above the sheet's, which the sheet leaves in place, so Back lands
  // on the sheet's entry and the sheet comes back on it (#331,
  // historysteps.js holdEntry).
  const phoneOpen = !!editor && (() => { try { return matchMedia(PHONE_QUERY).matches; } catch { return false; } })();
  useEffect(() => {
    if (!phoneOpen) return undefined;
    let held = false;
    let popped = false;
    const onPop = () => {
      popped = true;
      // The event comes back only on its sheet's own entry, where this Back
      // landed: never one pushed during it (a reload that kept the editor's
      // entry and not the sheet's under it).
      if (state.editor && state.editor.returnTo && !(history.state && history.state.bcSheet)) set({ editor: { ...state.editor, returnTo: null } });
      if (state.editorDirty) discardEditorWithUndo();
      else set({ editor: null, editorDirty: false, ...editorReturn(state.editor) });
    };
    // Back from a reload (0.9.1) the editor's entry is already there.
    const cancel = afterHistorySettles(() => {
      holdEntry({ bcEditor: 1 }, (st) => !!st.bcEditor);
      held = true;
      window.addEventListener('popstate', onPop);
    });
    return () => {
      cancel();
      window.removeEventListener('popstate', onPop);
      // Back to the event it was opened from (0.7.3): this entry comes off
      // and the sheet adopts its own under it. Closed any other way (Save),
      // every entry stacked there comes off.
      if (held && !popped && history.state && history.state.bcEditor) {
        stepBack(state.popover ? 1 : stackDepth());
      }
    };
  }, [phoneOpen]);

  // Focus lands in the editor when it opens (the autofocus attribute does
  // nothing for an element added after the page loaded, so whatever had focus
  // before, the Filter box say, kept it). A new event starts in the quick
  // fill box (0.6.2), an edit in the title; the caret at the end, never
  // selecting. A
  // phone skips it when editing, where a keyboard nobody asked for would
  // cover the event.
  const focusedFor = useRef(null);
  useEffect(() => {
    if (!editor || !form || focusedFor.current === opening) return;
    focusedFor.current = opening;
    if (phoneOpen && editor.occ && editor.focus !== 'date') return;
    // A duplicate opens on its date, selected, so typing replaces it.
    if (editor.focus === 'date') {
      const d = panelRef.current && panelRef.current.querySelector('.bc-when-date input');
      if (d) { d.focus({ preventScroll: true }); try { d.select(); } catch { /* not a text box */ } return; }
    }
    const el = panelRef.current && panelRef.current.querySelector(!editor.occ && !editor.restore ? '.bc-nl-input' : '.bc-ed-title');
    if (!el) return;
    el.focus({ preventScroll: true });
    try { el.setSelectionRange(el.value.length, el.value.length); } catch { /* not a text box */ }
  }, [opening, form]); // eslint-disable-line

  useEffect(() => {
    const onKey = (e) => { if (e.key === 'Tab') trapFocus(panelRef.current, e); };
    if (editor) document.addEventListener('keydown', onKey, true);
    return () => document.removeEventListener('keydown', onKey, true);
  }, [opening]);

  // The Repeat row's line: the rule in words and its first dates, from a
  // preview. A new rule (a new event, or the repeat controls touched) asks
  // for a creation plan; a series' own rule, for a plan with no changes.
  // Each change asks again, and a newer answer replaces an older one; no
  // debounce timer.
  const [repeatLine, setRepeatLine] = useState(null);
  const repeatReq = useRef(0);
  let repeatAsk = '';
  if (editor && form && seriesPlans() && (form.rrule.custom || form.rrule.freq !== 'none')) {
    const base = baseOf(editor, openedForm()).form;
    const touched = !base || JSON.stringify(form.rrule) !== JSON.stringify(base.rrule);
    const [fs, fe] = formInstants(form);
    // No plan for an interval no rule can hold: the line under it says why.
    const intervalOk = form.rrule.custom || form.rrule.freq === 'none' || !intervalProblem(form.rrule.interval, form.rrule.freq);
    if (!isNaN(fs) && !isNaN(fe) && fe > fs && intervalOk) {
      repeatAsk = editor.occ && editor.occ.recurring && !touched
        ? 'series|' + editor.occ.instanceId
        : 'new|' + buildRrule(form.rrule, form.allDay, form.tzTouched ? form.tz : untilZone(editor.occ), fromInputValue(form.start)) + '|' + fs.getTime() + '|' + fe.getTime() + '|' + form.allDay + '|' + form.calendarId;
    }
  }
  useEffect(() => {
    const my = ++repeatReq.current;
    // The line for the rule before stays up only until it would mislead.
    setRepeatLine(null);
    if (!repeatAsk) return;
    const occNow = editor.occ;
    const [fs, fe] = formInstants(form);
    const start = toISOWithOffset(fs);
    const ask = repeatAsk.startsWith('series|')
      ? api('/events/' + occNow.eventId, { method: 'PATCH', body: { scope: 'all', instanceStart: occNow.start, preview: true } })
      : api('/events', { method: 'POST', body: {
        preview: true, start, end: toISOWithOffset(fe), allDay: form.allDay, calendarId: Number(form.calendarId),
        ...(form.allDay ? {} : { typed: { start: form.start, end: form.end, tz: form.tzTouched && form.tz ? form.tz : localTz() } }),
        tzid: form.tzTouched && !form.allDay ? form.tz : (occNow && occNow.tzid) || localTz(),
        rrule: repeatAsk.split('|')[1],
      } });
    ask.then((res) => {
      if (my === repeatReq.current) setRepeatLine(creationLine(res && res.plan, { typedStart: repeatAsk.startsWith('series|') ? null : start, tz: (occNow && occNow.tzid) || null }));
    }).catch(() => { if (my === repeatReq.current) setRepeatLine(null); });
  }, [repeatAsk]); // eslint-disable-line

  if (!editor || !form) return null;

  const occ = editor.occ;
  // A change by hand: applied, and kept as what the quick fill falls back to.
  const byHand = (fn) => setForm((f) => {
    const nf = fn(f);
    if (nlBase.current && nf !== f) {
      const changed = {};
      for (const k of Object.keys(nf)) if (nf[k] !== f[k]) changed[k] = nf[k];
      nlBase.current = { ...nlBase.current, ...changed };
    }
    return nf;
  });
  const upd = (patch) => byHand((f) => ({ ...f, ...patch }));

  // Picking a zone normally keeps the typed clock time ("3 PM", now in New
  // York). The exception is picking the zone this event is ALREADY stored in
  // while the fields still show this device's clock: that means "let me edit
  // it in its own zone", so the moment is kept and the fields switch to that
  // zone's reading. Otherwise reopening "6:44 PM New York" in London and
  // re-picking New York would turn 11:44 PM London into 11:44 PM New York.
  const pickZone = (z) => byHand((f) => {
    const own = occ && occ.tzid === z && !f.tzTouched && !f.allDay;
    if (!own) return { ...f, tz: z, tzTouched: true };
    const [s, en] = formInstants(f);
    if (isNaN(s) || isNaN(en)) return { ...f, tz: z, tzTouched: true };
    return { ...f, tz: z, tzTouched: true, start: wallTimeInZone(s, z), end: wallTimeInZone(en, z) };
  });

  // Dirty tracking: any change to the form (or typed NL text) arms a
  // discard-confirm on every close path, including the global Esc (which
  // reads state.editorDirty in closeOverlays).
  const requestClose = () => {
    if (state.editorDirty) { discardEditorWithUndo(); return; }
    set({ editor: null, editorDirty: false, ...editorReturn(state.editor) });
  };

  // All-day date fields: the end field is the last day (inclusive). With the
  // duration locked, moving the first day moves the last by the same amount.
  const onAllDayStart = (v) => {
    if (!v) return;
    const cur = allDayFields(form.start, form.end);
    const last = durationLock ? addDaysKey(v, diffDaysKey(cur.end, cur.start)) : (cur.end < v ? v : cur.end);
    upd(allDayInputs(v, last));
  };
  const onAllDayEnd = (v) => {
    if (!v) return;
    const cur = allDayFields(form.start, form.end);
    upd(allDayInputs(cur.start, v));
  };

  // Unticking All day: the times ticking it left behind are midnight to
  // midnight, which as a timed event is a day long. Those become an hour,
  // at the next quarter hour today or 9 AM on another day. Times the owner
  // had set before ticking it (on and straight off again) are kept.
  const onAllDayToggle = (checked) => byHand((f) => {
    if (checked) return { ...f, allDay: true };
    const s0 = fromInputValue(f.start);
    const e0 = fromInputValue(f.end);
    const dayLong = String(f.start).slice(11, 16) === '00:00' && !(e0 - s0 < 23 * 3600000);
    if (!dayLong) return { ...f, allDay: false };
    const day = allDayFields(f.start, f.end).start;
    const [y, m, d] = day.split('-').map(Number);
    const start = day === todayKey() ? new Date(Math.ceil(Date.now() / 900000) * 900000) : new Date(y, m - 1, d, 9, 0);
    return { ...f, allDay: false, start: toInputValue(start), end: toInputValue(new Date(start.getTime() + 3600000)) };
  });

  // Start moves the end with it: by the event's length while the length is
  // locked, and otherwise only when the end would no longer be after the
  // start, to an hour later (Google Calendar's rule). An end before its start
  // is never made silently.
  const setStart = (v) => byHand((f) => {
    const ns = fromInputValue(v);
    if (isNaN(ns)) return f;
    const oldS = fromInputValue(f.start);
    const oldE = fromInputValue(f.end);
    const dur = oldE - oldS;
    let end = f.end;
    if (durationLock && dur > 0) end = toInputValue(new Date(ns.getTime() + dur));
    else if (isNaN(oldE) || oldE <= ns) end = toInputValue(new Date(ns.getTime() + 3600000));
    return { ...f, start: v, end };
  });

  // A typed start time: an hour with no am/pm keeps the half of the day the
  // start was already in.
  const onStartText = (t) => {
    const mins = resolveClock(parseClockText(t), { role: 'start', current: minsOf(form.start), h24: reads24h() });
    if (mins == null) return false;
    setStart(joinWhen(dateOf(form.start), mins));
    return true;
  };

  // A typed end time on the start's day: an hour with no am/pm is the first
  // reading after the start, and a time earlier than the start is the next
  // morning when that makes an event of 12 hours or less (10 PM to 1). Past
  // that it stays put and the fields say the end is before the start.
  const onEndText = (t) => {
    const parsed = parseClockText(t);
    const sameDay = dateOf(form.end) === dateOf(form.start);
    const mins = sameDay
      ? resolveClock(parsed, { role: 'end', after: minsOf(form.start), h24: reads24h() })
      : resolveClock(parsed, { role: 'start', current: minsOf(form.end), h24: reads24h() });
    if (mins == null) return false;
    let v = joinWhen(dateOf(form.end), mins);
    if (sameDay && fromInputValue(v) <= fromInputValue(form.start)) {
      const next = shiftWhen(v, 1440);
      if (fromInputValue(next) - fromInputValue(form.start) <= 12 * 3600000) v = next;
    }
    upd({ end: v });
    return true;
  };

  // A hand edit, like the rest: a later parse of the quick fill text that
  // names no repeat keeps it instead of putting the old one back.
  const updRrule = (patch) => {
    byHand((f) => {
      const r = { ...f.rrule, ...patch };
      if (patch.freq && patch.freq !== 'none' && r.ends === 'until' && !r.until) {
        r.until = defaultUntil(fromInputValue(f.start) || new Date());
      }
      return { ...f, rrule: r };
    });
  };

  const submit = async (e) => {
    e.preventDefault();
    // The series dialog is up for this save: it answers, not a second Save.
    if (state.seriesChange) return;
    const [s, en] = formInstants(form);
    if (isNaN(s) || isNaN(en) || en <= s) return;
    if (intervalWrong) return; // said under the repeat
    if (badTags.length > 0) return; // said under the tags
    // A name nobody has confirmed as a person yet. Saving would have to either
    // invent the person or drop the name silently; ask instead. The People
    // field already shows the prompt, so just point at it.
    const unconfirmed = form.people.find((c) => c.id == null);
    if (unconfirmed) {
      toast(`Add ${unconfirmed.name} to your people, or remove the name, before saving`);
      setNlFlash(new Set(['people']));
      clearTimeout(flashTimer.current);
      flashTimer.current = setTimeout(() => setNlFlash(null), 1400);
      return;
    }
    // What the Save sends and what it is compared with, from the one base
    // (saveOf): for an edit, the fields that differ from what the person has
    // most recently been shown (#199; the rule only when the repeat
    // controls differ from the base's, so a rename isn't a new rule), and
    // the event as shown, whose values go out as `over` for those fields.
    const save = saveOf(state.editor, openedForm(), form, scope);
    const { fields } = save;
    let ok;
    const finish = () => {
      // New people linked via this save should appear in the sidebar folder
      // and autocomplete right away.
      if ((fields.personIds || []).length > 0) loadPeople().catch(() => {});
      clearEditorDraft();
      set({ editor: null, editorDirty: false });
    };
    if (occ) {
      // Nothing changed: nothing to send.
      if (Object.keys(fields).length === 0) { finish(); return; }
      // What the edit changed, for the toast ("Changed the title and time").
      const words = save.base ? editedWords(save.base, form) : null;
      // All events, or this and following, in a series: the plan first, in
      // the dialog over the footer (SeriesDialog.js), unless it says the
      // change is direct (a split never is: it ends the series before it).
      if (occ.recurring && (scope === 'all' || scope === 'following') && seriesPlans()) {
        openSeriesChange({
          kind: 'editor', occ, body: fields, quiet: true, scope,
          fields: fieldLines(fields, save.was, {
            calendarName: (id) => (state.calendars.find((c) => c.id === Number(id)) || {}).name || '',
            personName: (id) => (state.people.find((p) => p.id === id) || {}).name || '',
            timeWords: (a, b) => timeChange({ start: a.start, end: a.end, allDay: a.allDay }, { start: b.start, end: b.end, allDay: b.allDay }),
          }),
          apply: async (s) => { const done = await updateEvent(occ, fields, s, words); if (done) finish(); return done; },
          // "Change scope": back to the form, at its Apply to select.
          rescope: () => { if (scopeRef.current) scopeRef.current.focus(); },
          onDone: finish,
        });
        return;
      }
      // Compared at the server with what the person has been shown: the
      // event as this editor opened it, then what a question showed
      // (baseOf), the same base the fields above differ from. The request
      // names what this editor opened (its identity: the event, and for a
      // repeating event the day), whatever a question showed since.
      ok = await updateEvent(occ, fields, scope, words, null, save.occ);
    } else {
      const created = await createEvent(fields);
      ok = !!created;
      // "New event in this trip": auto-attach the fresh event to its trip.
      if (created && editor.attachTrip) await attachToTrip(editor.attachTrip, created);
    }
    if (ok) finish();
  };

  const r = form.rrule;
  // Monthly choices come from the start: "on day 24", "on day 30, or the
  // last day in shorter months", "on the last day", "on the second-last
  // day", "on the fourth Thursday", and "on the last Thursday" when it is
  // the month's last (monthlyOptions).
  const repeatStart = fromInputValue(form.start);
  const startWeek = repeatStart && !isNaN(repeatStart) ? weekOfMonth(repeatStart) : null;
  const monthlyChoices = startWeek ? monthlyOptions(repeatStart) : [];
  // What buildRrule will write for this start (a fifth weekday is "last";
  // a form this start doesn't offer is day N).
  const monthlyMode = !startWeek ? 'day'
    : r.monthly === 'nth' || r.monthly === 'last' ? ((r.monthly === 'last' && startWeek.last) || startWeek.nth === 5 ? 'last' : 'nth')
      : monthlyChoices.some((c) => c.value === r.monthly) ? r.monthly : 'day';
  const allDayView = form.allDay ? allDayFields(form.start, form.end) : null;
  const duration = allDayView ? eventDuration({ ...allDayInputs(allDayView.start, allDayView.end), allDay: true }) : eventDuration(form);

  // --- when ---------------------------------------------------------------------
  const [whenS, whenE] = formInstants(form);
  const backwards = !isNaN(whenS) && !isNaN(whenE) && whenE <= whenS;
  // A repeat interval no rule can hold (empty, not a whole number, over
  // MAX_INTERVAL): said under the repeat, and nothing is saved until it is fixed.
  const intervalWrong = !form.rrule.custom && form.rrule.freq !== 'none' ? intervalProblem(form.rrule.interval, form.rrule.freq) : null;
  // A new tag typed by hand follows the # marker's spelling rule (#310); a
  // tag the account has, or the event already carries, is kept as it is.
  const badTags = newUnwritableTags(form.tags, [...(knownTags || []).map((t) => t.name), ...((occ && occ.tags) || [])]);
  const unsaveable = backwards || !!intervalWrong || badTags.length > 0;
  // Apply to: the scopes this occurrence has (scopes.js); one left out
  // stays in the list, disabled, saying why.
  const editorScopes = occ && occ.recurring ? seriesScopes(occ) : null;
  const startMins = minsOf(form.start);
  const endMins = minsOf(form.end);
  const quarter = (key, i, curMins) => {
    const v = joinWhen(key, i * 15);
    return { value: v, label: fmtTime(fromInputValue(v)), current: curMins === i * 15 };
  };
  const startOptions = allDayView ? [] : Array.from({ length: 96 }, (_, i) => quarter(dateOf(form.start), i, startMins));
  // The end list runs from a quarter hour after the start through the next
  // 24 hours, each with its length, so overnight is one pick. An end days
  // later lists that day's quarter hours instead.
  const endSpan = (fromInputValue(form.end) - fromInputValue(form.start)) / 60000;
  const endFromStart = !allDayView && endSpan > 0 && endSpan <= 1440;
  const endOptions = allDayView ? [] : endFromStart || isNaN(endSpan) || endSpan <= 0
    ? Array.from({ length: 96 }, (_, i) => {
        const v = shiftWhen(form.start, (i + 1) * 15);
        const d = fromInputValue(v);
        const otherDay = dateOf(v) !== dateOf(form.start);
        return { value: v, label: fmtTime(d), note: (otherDay ? fmtWeekdayShort(d) + ' · ' : '') + durationLabel((i + 1) * 15), current: v === form.end };
      })
    : Array.from({ length: 96 }, (_, i) => quarter(dateOf(form.end), i, endMins));
  const startIdx = Math.min(95, Math.floor(startMins / 15));
  const endIdx = endFromStart ? Math.max(0, Math.min(95, Math.round(endSpan / 15) - 1)) : Math.min(95, Math.floor(endMins / 15));
  const flash = (k) => (nlFlash && nlFlash.has(k) ? ' bc-nl-applied' : '');
  // A repeating event's calendar belongs to the series: moving it moves the
  // series unless you pick otherwise under Apply to, which lights up to say
  // so. Left on This event only, a move split one date off the series onto
  // the other calendar, with nothing to say it had (#186). Back to its own
  // calendar, Apply to goes back too, unless you chose it yourself.
  const pickCalendar = (v) => {
    upd(!occ && !form.floatTouched ? { calendarId: v, floating: calFloats(v) } : { calendarId: v });
    if (!occ || !occ.recurring) return;
    const moved = Number(v) !== occ.calendarId;
    if (moved && scope === 'this') {
      setScope('all');
      autoScope.current = true;
      setNlFlash(new Set(['scope']));
      clearTimeout(flashTimer.current);
      flashTimer.current = setTimeout(() => setNlFlash(null), 1400);
    } else if (!moved && autoScope.current) {
      setScope('this');
      autoScope.current = false;
    }
  };
  // The event's length on the lock: days spelled out, shorter spans as the end list says them.
  const lengthText = backwards || isNaN(whenE - whenS) ? ''
    : duration ? duration.exact
    : allDayView ? '1 day' : durationLabel(Math.round((whenE - whenS) / 60000));
  const mineCal = isMineCal(state.calendars.find((c) => c.id === Number(form.calendarId)));

  // --- reminders row --------------------------------------------------------
  const selectedCal = state.calendars.find((c) => c.id === Number(form.calendarId));
  const remEff = form.reminders !== null
    ? { reminders: form.reminders.map((m) => ({ minutes: m })), source: 'event' }
    : effectiveReminders({
        override: null,
        calendarDefaults: selectedCal ? selectedCal.reminderDefaults : null,
        settings: state.settings,
        allDay: form.allDay,
        calendarRole: selectedCal ? (selectedCal.role || 'mine') : 'mine',
      });
  const remSrcHint = remEff.source === 'calendar' ? 'from calendar default'
    : remEff.source === 'default' ? 'from your defaults' : 'custom for this event';
  const remChoices = form.allDay
    ? ALLDAY_CHOICES
    : TIMED_CHOICES.map((m) => ({ label: fmtOffsetMinutes(m), minutes: m }));
  const remToOverride = () => (form.reminders !== null
    ? [...form.reminders]
    : remEff.reminders.map(entryToMinutes));
  const remAdd = (m) => upd({ reminders: [...new Set([...remToOverride(), m])].sort((a, b) => a - b) });
  const remRemove = (i) => {
    const list = remToOverride();
    list.splice(i, 1);
    upd({ reminders: list });
  };

  const lab = (text, cls = '') => html`<span class=${'bc-ed-lab' + cls}>${text}</span>`;

  // An edited day of a series says which of its fields are its own, each
  // with a way to give it back (Use series value: this day only, one Undo).
  // Its form would be stale after, so the editor closes; with changes
  // typed here, those come first.
  const own = occ && occ.isException && Array.isArray(occ.ownFields) && seriesPlans() ? occ.ownFields : [];
  const giveBack = async (names) => {
    if (state.editorDirty) { toast('Save or discard the changes here first'); return; }
    if (await useSeriesValue(occ, names)) set({ editor: null, editorDirty: false });
  };
  const seriesName = occ && occ.seriesTitle ? occ.seriesTitle : 'the repeating event';
  const seriesWords = occ ? describeRepeat(occ.rrule || '', { start: fromInputValue(form.start), ends: false }) : null;
  const ownLine = own.length > 0 && html`<div class="bc-ed-own" role="note">
    <span>Edited day of ${seriesName}${seriesWords ? ' (' + seriesWords.charAt(0).toLowerCase() + seriesWords.slice(1) + ')' : ''}. Its own:</span>
    ${own.map((f) => html`<button key=${f} type="button" class="bc-ed-ownfield" title=${useSeriesLabel([f]) + (occ.seriesTitle ? ' (' + occ.seriesTitle + ')' : '')} aria-label=${useSeriesLabel([f])} onClick=${() => giveBack([f])}>${fieldNoun(f)}<${Icon} name="close" size=${10} /></button>`)}
    ${own.length > 1 && html`<button type="button" class="bc-link-btn" onClick=${() => giveBack(own)}>${useSeriesLabel()}</button>`}
  </div>`;

  return html`<div class="bc-drawer-backdrop" data-layer="" onClick=${(e) => { if (e.target === e.currentTarget) requestClose(); }}>
    <form class="bc-drawer bc-editor" ref=${panelRef} onSubmit=${submit} onKeyDown=${onFormKeyDown} role="dialog" aria-modal="true" aria-label=${(occ ? 'Edit ' : 'New ') + (form.isContainer ? 'trip' : 'event')}>
      <div class="bc-drawer-head">
        <button type="button" class="bc-icon-btn bc-ed-x" aria-label="Close" onClick=${requestClose}><${Icon} name="close" size=${phoneOpen ? 20 : 15} /></button>
        <h2>${(occ ? 'Edit ' : 'New ') + (form.isContainer ? 'trip' : 'event')}</h2>
        ${phoneOpen && html`<button type="submit" class="bc-btn bc-btn-primary bc-ed-headsave" disabled=${unsaveable || !!seriesAsk}>${occ ? 'Save' : 'Create'}</button>`}
      </div>

      ${!occ && html`<div class="bc-nl" title="Fills the fields below as you type. Enter or Fill applies it now; everything stays editable.">
        <div class="bc-nl-row">
          <${Icon} name="quickadd" size=${15} />
          <div class="bc-msuggest-anchor">
            <input
              ref=${nlInputRef}
              class="bc-nl-input"
              placeholder=${phoneOpen ? 'Type it: Lunch with Ada Fri noon' : 'Type it naturally: Lunch with Ada Friday noon at Luna Trattoria'}
              value=${nlText}
              onInput=${onNlInput}
              onKeyDown=${(e) => { nlMarkers.onKeyDown(e); if (!e.defaultPrevented && !(e.metaKey || e.ctrlKey)) onNlKeyDown(e); }}
              aria-label="Describe the event in plain language"
            />
            ${nlMarkers.list}
          </div>
          <button type="button" class="bc-btn bc-nl-go" title="Fill the fields now" onClick=${() => { clearTimeout(nlTimer.current); runNlParse(nlText, true); }}>Fill</button>
        </div>
      </div>`}

      <div class=${'bc-ed-titlewrap' + flash('title')}>
        <input class="bc-ed-title" placeholder="Add a title" aria-label="Title" value=${form.title} onInput=${(e) => upd({ title: e.target.value })} required />
      </div>
      ${ownLine}

      <div class="bc-ed-grid">
        ${lab('Calendar')}
        <div class=${'bc-ed-ctl' + flash('calendarId')}>
          <${CalendarSelect}
            calendars=${state.calendars.filter((c) => c.editable)}
            value=${form.calendarId}
            onChange=${pickCalendar}
          />
        </div>

        ${lab('Start')}
        <div class=${'bc-ed-ctl bc-ed-when' + flash('start')}>
          ${allDayView
            ? html`<${DateField} value=${allDayView.start} ariaLabel="First day" onChange=${onAllDayStart} />`
            : html`<${DateField} value=${dateOf(form.start)} ariaLabel="Start date" onChange=${(k) => setStart(joinWhen(k, startMins))} />`}
          ${!allDayView && html`<${TimeField}
            display=${fmtTime(fromInputValue(form.start))} options=${startOptions} currentIdx=${startIdx}
            ariaLabel="Start time" onText=${onStartText} onOption=${setStart}
          />`}
        </div>
        ${lab(allDayView ? 'Last day' : 'End')}
        <div class=${'bc-ed-ctl bc-ed-when' + flash('end')}>
          ${allDayView
            ? html`<${DateField} value=${allDayView.end} ariaLabel="Last day" onChange=${onAllDayEnd} />`
            : html`<${DateField} value=${dateOf(form.end)} ariaLabel="End date" onChange=${(k) => upd({ end: joinWhen(k, endMins) })} />`}
          ${!allDayView && html`<${TimeField}
            display=${fmtTime(fromInputValue(form.end))} options=${endOptions} currentIdx=${endIdx}
            ariaLabel="End time" onText=${onEndText} onOption=${(v) => upd({ end: v })}
          />`}
        </div>
        <span></span>
        <div class="bc-ed-ctl bc-ed-meta" role="status">
          <label class=${'bc-check' + flash('allDay')}>
            <input type="checkbox" checked=${form.allDay} onChange=${(e) => onAllDayToggle(e.target.checked)} />
            <span>All day</span>
          </label>
          <button
            type="button"
            class=${'bc-ed-chip' + (durationLock ? ' is-on' : '')}
            aria-pressed=${durationLock}
            aria-label="Keep the length when the start moves"
            title=${durationLock ? 'Length kept: moving the start moves the end with it. Click to set them separately.' : 'Start and end set separately. Click to keep the length when the start moves.'}
            onClick=${() => setDurationLock(!durationLock)}
          ><${Icon} name=${durationLock ? 'lock' : 'unlock'} size=${12} />${lengthText || 'Length'}</button>
          ${!form.allDay && !(occ && occ.invite) && html`<label class=${'bc-check' + flash('floating')} title="Shown and reminded at this clock time in whatever zone the device is in (what iCalendar and Apple's Calendar call a floating time), for routines like a morning walk. Invitations keep their zone, since everyone invited sees them at the same moment.">
            <input type="checkbox" checked=${!!form.floating} onChange=${(e) => upd({ floating: e.target.checked, floatTouched: true })} />
            <span>Same clock time in any zone</span>
          </label>`}
          ${!form.allDay && !form.floating && html`<${ZoneControl} form=${form} occ=${occ} onPick=${pickZone} />`}
        </div>
        ${backwards && html`<span></span><div class="bc-ed-ctl bc-when-err" role="alert">
          <${Icon} name="warning" size=${13} /> The end is before the start.
          <button type="button" class="bc-link-btn" onClick=${() => upd(form.allDay
            ? allDayInputs(allDayView.start, allDayView.start)
            : { end: shiftWhen(form.start, 60) })}>${form.allDay ? 'Make it one day' : 'End an hour after the start'}</button>
        </div>`}

        <hr class="bc-ed-sep" />

        ${lab('Location')}
        <div class=${'bc-ed-ctl' + flash('location')}>
          <${PlaceInput}
            value=${form.location}
            ariaLabel="Location"
            tz=${occ ? occ.tzid : localTz()}
            near=${() => calendarPlaceNear(formInstants(form)[0].getTime(), occ ? occ.eventId : null)}
            ask=${placeAsk}
            placed=${form.locationLat != null}
            clearable
            onText=${(v) => upd({ location: v, locationLat: null, locationLng: null, locationProvider: null })}
            onPick=${(r) => upd({ location: pickFillText(r), locationLat: r.lat, locationLng: r.lng, locationProvider: r.provider || null })}
          />
        </div>
        ${lab('Link')}
        <div class="bc-ed-ctl">
          <input type="url" placeholder="https://" aria-label="Link" value=${form.url} onInput=${(e) => upd({ url: e.target.value })} />
        </div>
        ${lab('Description', ' is-top')}
        <div class="bc-ed-ctl">
          <${RichText}
            seed=${occ ? (occ.description || '') : (editor.draft && editor.draft.description) || ''}
            seedKey=${occ ? occ.instanceId : 'new'}
            ariaLabel="Description"
            onChange=${(htmlValue, meta) => (meta && meta.seeded
              ? adoptSeededDescription(htmlValue)
              : upd({ description: htmlValue }))}
          />
        </div>

        <hr class="bc-ed-sep" />

        ${lab('People', ' is-top')}
        <div class=${'bc-ed-ctl' + flash('people')}>
          <${PeopleInput}
            value=${form.people}
            ariaLabel="People at this event"
            onChange=${(list) => upd({ people: list })}
          />
          ${availWarn.length > 0 && html`<div class="bc-avail-warn" role="status">
            ${availWarn.map((c) => html`<span key=${c.id}><${Icon} name="warning" size=${12} /> ${c.name} is ${c.kind} then${c.note ? ' (' + c.note + ')' : ''}</span>`)}
          </div>`}
        </div>
        ${lab('Tags', ' is-top')}
        <div class=${'bc-ed-ctl' + flash('tags')}>
          <input placeholder="Comma separated" aria-label="Tags, comma separated" aria-invalid=${badTags.length > 0 ? 'true' : 'false'} value=${form.tags} onInput=${(e) => upd({ tags: e.target.value })} />
          ${badTags.length > 0 && html`<div class="bc-ed-sub bc-ed-err" role="alert">${badTags.map((n) => '"' + n + '"').join(', ')} can't be ${badTags.length === 1 ? 'a new tag' : 'new tags'}. ${TAG_NAME_HINT}</div>`}
        </div>
        ${lab(mineCal ? 'For me' : 'Trip', ' is-top')}
        <div class="bc-ed-ctl bc-ed-flags">
          ${mineCal && html`<span class="bc-ed-seg" role="group" aria-label="What this event is to you" title="What this event is to you. Maybe marks it tentative, which other calendar apps see too.">
            ${[['planned', 'Planned'], ['maybe', 'Maybe']].map(([v, label]) => html`<button
              key=${v} type="button" class=${'bc-ed-segbtn' + (form.rel === v ? ' is-on' : '')}
              aria-pressed=${form.rel === v} onClick=${() => upd({ rel: v })}
            >${v === 'planned' && html`<${Icon} name="star" size=${13} />`}${label}</button>`)}
          </span>`}
          <span class=${'bc-ed-showas' + flash('showAs')} title="Whether this event takes up time. Free leaves the time open in other calendar apps and in what you share of when you are free or busy.">
            Show as
            <span class="bc-ed-seg" role="group" aria-label="Show as">
              ${[['busy', 'Busy'], ['free', 'Free']].map(([v, label]) => html`<button
                key=${v} type="button" class=${'bc-ed-segbtn' + (showAsOf(form) === v ? ' is-on' : '')}
                aria-pressed=${showAsOf(form) === v} onClick=${() => upd({ showAs: v, showAsTouched: true })}
              >${label}</button>`)}
            </span>
          </span>
          <label class="bc-check" title="A trip is a span of days that other events happen inside">
            <input type="checkbox" checked=${form.isContainer} onChange=${(e) => upd({ isContainer: e.target.checked })} />
            <span>This is a trip (container)</span>
          </label>
        </div>
        ${occ && !occ.isContainer && !form.isContainer && html`${lab('Part of')}<div class="bc-ed-ctl bc-ed-trip"><${TripRow} occ=${occ} /></div>`}

        <hr class="bc-ed-sep" />

        ${lab('Reminders', ' is-top')}
        <div class="bc-ed-ctl bc-ed-rem">
          ${remEff.reminders.length === 0 && html`<span class="bc-rem-none">None</span>`}
          ${remEff.reminders.map((entry, i) => html`<span key=${i + ':' + fmtReminder(entry)} class="bc-rem-chip">
            <${Icon} name="bell" size=${11} /> ${fmtReminder(entry)}
            <button type="button" class="bc-rem-x" aria-label=${'Remove reminder: ' + fmtReminder(entry)} onClick=${() => remRemove(i)}><${Icon} name="close" size=${10} /></button>
          </span>`)}
          <select class="bc-rem-add" aria-label="Add reminder" value=""
            onChange=${(e) => {
              const v = e.target.value;
              e.target.value = '';
              if (v === 'custom') setRemCustom({ n: 1, unit: 'hours' });
              else if (v !== '') remAdd(Number(v));
            }}>
            <option value="">+ Add</option>
            ${remChoices.map((c) => html`<option key=${c.minutes} value=${String(c.minutes)}>${c.label}</option>`)}
            <option value="custom">Custom</option>
          </select>
          ${remCustom && html`<span class="bc-rem-custom">
            <input class="bc-num" type="number" min="0" max="40320" aria-label="Custom reminder amount"
              value=${remCustom.n}
              onInput=${(e) => setRemCustom({ ...remCustom, n: Number(e.target.value) || 0 })} />
            <select aria-label="Custom reminder unit" value=${remCustom.unit}
              onChange=${(e) => setRemCustom({ ...remCustom, unit: e.target.value })}>
              ${REMINDER_UNITS.map((u) => html`<option key=${u} value=${u}>${u}</option>`)}
            </select>
            <button type="button" class="bc-btn"
              onClick=${() => { remAdd(toMinutes(remCustom.n, remCustom.unit)); setRemCustom(null); }}>Add</button>
            <button type="button" class="bc-icon-btn" aria-label="Cancel custom reminder"
              onClick=${() => setRemCustom(null)}><${Icon} name="close" size=${10} /></button>
          </span>`}
          ${form.reminders !== null
            ? html`<button type="button" class="bc-link-btn bc-rem-reset" title="Use the calendar's or your default reminders again" onClick=${() => upd({ reminders: null })}>Reset to default</button>`
            : html`<span class="bc-rem-src">${remSrcHint}</span>`}
        </div>

        ${lab('Repeat', ' is-top')}
        <div class=${'bc-ed-ctl bc-ed-repeat' + flash('rrule')}>
          ${r.custom ? html`<div class="bc-ed-inline">
            <span class="bc-ed-custom-rule">${describeRepeat(r.custom, { start: repeatStart, ends: false }) || 'Custom repeat'}</span>
            <button type="button" class="bc-link-btn" title="Set the repeat with the usual choices; the rule above is replaced when you save" onClick=${() => updRrule({ custom: null })}>Change</button>
          </div>` : html`<div class="bc-ed-inline">
            ${r.freq !== 'none' && html`<span>Every</span>
              <input class="bc-num bc-ed-every" type="number" min="1" max=${MAX_INTERVAL} value=${r.interval}
                onInput=${(e) => updRrule({ interval: e.target.value === '' ? '' : Number(e.target.value) })}
                aria-label=${'Number of ' + REPEAT_UNITS[r.freq][1] + ' between repeats'} aria-invalid=${intervalWrong ? 'true' : null} />`}
            <select class="bc-ed-freq" value=${r.freq} onChange=${(e) => updRrule({ freq: e.target.value })} aria-label=${r.freq === 'none' ? 'Repeat' : 'Repeat every so many days, weeks, months or years'}>
              ${repeatChoiceLabels(r.freq, r.interval).map((c) => html`<option key=${c.value} value=${c.value}>${c.label}</option>`)}
            </select>
            ${r.freq === 'MONTHLY' && monthlyChoices.length > 0 && html`<select value=${monthlyMode} onChange=${(e) => updRrule({ monthly: e.target.value })} aria-label="Day of the month">
              ${monthlyChoices.map((c) => html`<option key=${c.value} value=${c.value}>${c.label}</option>`)}
            </select>`}
          </div>`}
          ${intervalWrong && html`<div class="bc-ed-sub bc-ed-err" role="alert">${intervalWrong}</div>`}
          ${!r.custom && r.freq === 'WEEKLY' && html`<div class="bc-byday">
            ${BYDAY.map(([code, label]) => html`<label key=${code} class="bc-byday-day${r.byday.includes(code) ? ' is-on' : ''}">
              <input
                type="checkbox"
                checked=${r.byday.includes(code)}
                onChange=${(e) => updRrule({ byday: e.target.checked ? [...r.byday, code] : r.byday.filter((d) => d !== code) })}
              />${label}
            </label>`)}
          </div>`}
          ${(r.custom || r.freq !== 'none') && html`<div class="bc-ed-inline">
            <span class="bc-ed-sub">Ends</span>
            <select value=${r.ends} onChange=${(e) => updRrule({ ends: e.target.value, until: e.target.value === 'until' && !r.until ? defaultUntil(fromInputValue(form.start) || new Date()) : r.until })} aria-label="Ends">
              <option value="never">Never</option>
              <option value="until">Until date</option>
              <option value="count">After N times</option>
            </select>
            ${r.ends === 'until' && html`<input type="date" value=${r.until} onInput=${(e) => updRrule({ until: e.target.value })} aria-label="Until date" />`}
            ${r.ends === 'count' && html`<input class="bc-num" type="number" min="1" max="999" value=${r.count} onInput=${(e) => updRrule({ count: Number(e.target.value) || 1 })} aria-label="Occurrence count" />`}
          </div>`}
          ${repeatAsk && repeatLine && repeatLine.line && html`<div class="bc-ed-sub" role="status">${repeatLine.line}</div>`}
          ${repeatAsk && repeatLine && repeatLine.moved && html`<div class="bc-ed-sub">${repeatLine.moved}</div>`}
          ${!seriesPlans() && !r.custom && r.freq !== 'none' && html`<div class="bc-ed-sub">${describeRepeat(buildRrule(r, form.allDay, null, repeatStart), { start: repeatStart, ends: false }) || ''}</div>`}
        </div>

        ${occ && occ.recurring && html`${lab('Apply to')}<div class=${'bc-ed-ctl' + flash('scope')}>
          <select ref=${scopeRef} value=${scope} onChange=${(e) => { setScope(e.target.value); autoScope.current = false; }} aria-label="Apply to">
            <option value="this">This event only</option>
            ${editorScopes.scopes.includes('following') ? html`<option value="following">This and following</option>`
              : editorScopes.why && html`<option value="following" disabled>${editorScopes.why}</option>`}
            <option value="all">All events</option>
          </select>
        </div>`}
      </div>

      <div class="bc-drawer-actions bc-ed-actions">
        <button type="submit" class="bc-btn bc-btn-primary" disabled=${unsaveable || !!seriesAsk} title=${backwards ? 'The end is before the start' : intervalWrong ? intervalWrong : badTags.length > 0 ? 'A new tag\'s name needs changing first (under Tags)' : (occ ? 'Save' : 'Create') + ' (' + saveKeys + ')'}>${seriesAsk === 'asking' ? 'Working out the plan…' : occ ? 'Save' : 'Create'}</button>
        <button type="button" class="bc-btn" onClick=${requestClose}>Cancel</button>
        ${googleCalendar(Number(form.calendarId)) && (occ ? occ.recurring && scope !== 'this' : (form.rrule.custom || form.rrule.freq !== 'none'))
          && html`<span class="bc-drawer-note" title="This calendar lives in Google Calendar: a change to a repeating event is sent there and read back, and the calendar here shows what is stored there.">${occ ? 'Saves' : 'Creates'} in Google Calendar</span>`}
        ${occ && html`<button type="button" class="bc-btn bc-btn-danger bc-ed-delete" onClick=${() => deleteEvent(occ, scope)}>Delete</button>`}
      </div>
      <${SeriesDialog} host="editor" />
    </form>
  </div>`;
}
