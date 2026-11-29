// Toolbar: sidebar toggle, brand, today + stable prev/next chevrons ahead of
// the date label (their position never shifts with the label's width, so
// rapid month-stepping works), saved views menu, on-page filter, a
// right-aligned current-view dropdown (GCal-style), search, quick add, New.
//
// The view dropdown lists every view on desktop; on viewports <= 800px the
// month slot splits into "Full month" and "3 day" (persisted as the
// mobile-only overviewMode setting) and the multiweek options drop out.

import { html, useState, useRef, useEffect, useMemo } from '../../vendor/index.js';
import { useStore, set, shallowEq, state, calendarMeta } from './store.js';
import { ContextStrip, DayLabel } from '../ui/ContextStrip.js';
import { contextByDay, dayLabelsByDay } from '../lib/context.js';
import { hidesCancelled } from '../ui/daysteps.js';
import { setView, goToday, stepAnchor, setOverviewMode, effectiveOverviewMode, toggleRel, showOnlyRel, showAllRel } from './actions.js';
import { fmtMonthYear, fmtDayLong, dateOfDayKey } from '../lib/dates.js';
import { ViewSwitcher } from './ViewSwitcher.js';
import { REL_LABEL, REL_ORDER } from './Relationship.js';
import { Icon } from '../ui/icons.js';
import { primeKeyboard } from '../lib/ioskeyboard.js';
import { JumpPopover } from './JumpPopover.js';
import { onOutsidePress, insideAny } from '../ui/outside.js';
import { withKeys, keysText } from './keycaps.js';

const DESKTOP_VIEWS = [
  ['month', 'Month'],
  ['weeks3', '3 weeks'],
  ['weeks2', '2 weeks'],
  ['week', 'Week'],
  ['day', 'Day'],
  ['agenda', 'Agenda'],
  ['split', 'Split'],
];
const MOBILE_VIEWS = [
  ['month:month', 'Full month'],
  ['month:3day', '3 day'],
  ['week', 'Week'],
  ['day', 'Day'],
  ['agenda', 'Agenda'],
  ['split', 'Split'],
];

const STEP_UNITS = {
  month: 'month', weeks3: '3 weeks', weeks2: '2 weeks',
  week: 'week', day: 'day', agenda: 'month', split: 'month',
};

// Current-view dropdown, right-aligned so the label's width never moves it.
// A toolbar menu closes on a click outside it or Escape.
function useDismiss(open, setOpen, rootRef) {
  useEffect(() => {
    if (!open) return undefined;
    const onKey = (e) => {
      if (e.key === 'Escape') { e.stopPropagation(); setOpen(false); }
    };
    const stop = onOutsidePress(insideAny(rootRef), () => setOpen(false));
    document.addEventListener('keydown', onKey, true);
    return () => {
      stop();
      document.removeEventListener('keydown', onKey, true);
    };
  }, [open]);
}

function ViewMenu({ view, narrow }) {
  const [open, setOpen] = useState(false);
  const rootRef = useRef(null);
  const mode = effectiveOverviewMode();
  useDismiss(open, setOpen, rootRef);

  const items = narrow ? MOBILE_VIEWS : DESKTOP_VIEWS;
  const currentKey = narrow && view === 'month' ? 'month:' + mode : view;
  const current = items.find(([k]) => k === currentKey);
  const label = current ? current[1] : 'Month';

  const pick = (k) => {
    setOpen(false);
    if (k === currentKey) return;
    if (k.startsWith('month:')) setOverviewMode(k.slice(6));
    else setView(k);
  };

  return html`<div class="bc-ov bc-viewmenu" ref=${rootRef}>
    <button
      type="button" class="bc-btn bc-viewmenu-btn"
      aria-haspopup="menu" aria-expanded=${open}
      title=${'Change view (' + keysText('cycleView') + ' cycles, ' + keysText('setView') + ' direct)'}
      onClick=${() => setOpen(!open)}
    >${label}<span class="bc-viewmenu-caret" aria-hidden="true"><${Icon} name="chevronDown" size=${11} /></span></button>
    ${open && html`<div class="bc-ov-menu bc-viewmenu-drop" data-layer="" role="menu" aria-label="Calendar view">
      ${items.map(([k, l]) => html`<button
        key=${k} type="button" role="menuitemradio"
        aria-checked=${currentKey === k}
        class="bc-ov-item${currentKey === k ? ' is-sel' : ''}"
        onClick=${() => pick(k)}
      ><span class="bc-ov-check" aria-hidden="true">${currentKey === k ? html`<${Icon} name="check" size=${12} />` : ''}</span>${l}</button>`)}
    </div>`}
  </div>`;
}

// The Show filter (docs/relationships.md): which relationships the views
// show. One menu of checkboxes, any combination, applies to every view,
// remembered. The button reads as the current state ("Show: all", "Show: no
// context", "Show: planned only", "Show: planned + maybe") and tints when a
// filter is on, so what is hidden is never a mystery. Hotkeys p / m / a / x
// toggle each; the palette has each plus "planned only" and "show all".
const REL_KEY = { planned: 'p', maybe: 'm', available: 'a', context: 'x' };
export function relFilterLabel(showRel) {
  const on = REL_ORDER.filter((k) => showRel[k] !== false);
  const off = REL_ORDER.filter((k) => showRel[k] === false);
  if (off.length === 0) return 'Show: all';
  if (on.length === 0) return 'Show: nothing';
  if (off.length === 1) return 'Show: no ' + REL_LABEL[off[0]].toLowerCase();
  if (on.length === 1) return 'Show: ' + REL_LABEL[on[0]].toLowerCase() + ' only';
  return 'Show: ' + on.map((k) => REL_LABEL[k].toLowerCase()).join(' + ');
}
function RelFilter() {
  const showRel = useStore((s) => s.showRel);
  const [open, setOpen] = useState(false);
  const rootRef = useRef(null);
  useDismiss(open, setOpen, rootRef);
  const all = REL_ORDER.every((k) => showRel[k] !== false);
  return html`<div class="bc-ov bc-relfilter" ref=${rootRef}>
    <button
      type="button" class=${'bc-btn bc-viewmenu-btn bc-relfilter-btn' + (all ? '' : ' is-active')}
      aria-haspopup="menu" aria-expanded=${open}
      title=${'What to show (' + ['relPlanned', 'relMaybe', 'relAvailable', 'relContext'].map((id) => keysText(id)).join(', ') + ' toggle each)'}
      onClick=${() => setOpen(!open)}
    >${relFilterLabel(showRel)}<span class="bc-viewmenu-caret" aria-hidden="true"><${Icon} name="chevronDown" size=${11} /></span></button>
    ${open && html`<${RelMenu} showRel=${showRel} all=${all} />`}
  </div>`;
}

function RelMenu({ showRel, all }) {
  return html`<div class="bc-ov-menu bc-relfilter-drop" data-layer="" role="menu" aria-label="What to show">
      ${REL_ORDER.map((k) => html`<button
        key=${k} type="button" role="menuitemcheckbox"
        aria-checked=${showRel[k] !== false}
        class=${'bc-ov-item' + (showRel[k] !== false ? ' is-sel' : '')}
        onClick=${() => toggleRel(k)}
      ><span class="bc-ov-check" aria-hidden="true">${showRel[k] !== false ? html`<${Icon} name="check" size=${12} />` : ''}</span>${REL_LABEL[k]}<kbd class="bc-ov-key">${REL_KEY[k]}</kbd></button>`)}
      <div class="bc-ov-sep" role="separator"></div>
      <button type="button" role="menuitem" class="bc-ov-item" onClick=${() => showOnlyRel('planned')}><span class="bc-ov-check"></span>Planned only</button>
      <button type="button" role="menuitem" class="bc-ov-item" disabled=${all} onClick=${() => showAllRel()}><span class="bc-ov-check"></span>Show all</button>
    </div>`;
}

// Phone only: a row under the top bar, present only while something narrows
// what the calendar shows, naming each thing. A chip's label opens its
// control (the Show menu right there, the Filter sheet, the View sheet); its
// x clears it. The saved view has no x: leaving one can mean saving or
// discarding changes, which the View sheet asks about.
function PhoneChips() {
  const { showRel, filterText, activeView } = useStore((s) => ({
    showRel: s.showRel, filterText: s.filterText,
    activeView: s.savedViews.find((v) => v.id === s.activeViewId) || null,
  }), shallowEq);
  const [relOpen, setRelOpen] = useState(false);
  const relRef = useRef(null);
  useDismiss(relOpen, setRelOpen, relRef);
  const all = REL_ORDER.every((k) => showRel[k] !== false);
  const text = (filterText || '').trim();
  if (all && !text && !activeView) return null;
  const openFilter = () => {
    primeKeyboard();
    set({ phoneSheet: 'filter' });
    // After the sheet has taken focus for itself (BottomBar Sheet).
    setTimeout(() => { const el = document.getElementById('bc-phone-filter'); if (el) el.focus(); }, 60);
  };
  const relLabel = relFilterLabel(showRel).replace(/^Show: /, '');
  return html`<div class="bc-fchips" role="toolbar" aria-label="What the calendar is narrowed to">
    ${activeView && html`<span class="bc-fchip is-view">
      <button type="button" class="bc-fchip-body" title="Saved view in use" onClick=${() => set({ phoneSheet: 'view' })}>${activeView.name}</button>
    </span>`}
    ${!all && html`<span class="bc-fchip bc-ov" ref=${relRef}>
      <button type="button" class="bc-fchip-body" aria-haspopup="menu" aria-expanded=${relOpen} onClick=${() => setRelOpen(!relOpen)}>${relLabel.charAt(0).toUpperCase() + relLabel.slice(1)}</button>
      <button type="button" class="bc-fchip-x" aria-label="Show all" onClick=${() => { setRelOpen(false); showAllRel(); }}><${Icon} name="close" size=${12} /></button>
      ${relOpen && html`<${RelMenu} showRel=${showRel} all=${all} />`}
    </span>`}
    ${text && html`<span class="bc-fchip">
      <button type="button" class="bc-fchip-body" title="Edit the filter" onClick=${openFilter}>“${text}”</button>
      <button type="button" class="bc-fchip-x" aria-label="Clear the filter" onClick=${() => set({ filterText: '' })}><${Icon} name="close" size=${12} /></button>
    </span>`}
  </div>`;
}

// "25th": the day of the month as a date, not a count, so the button reads
// as today's date.
const ORDINAL = new Intl.PluralRules('en', { type: 'ordinal' });
const ORDINAL_SUFFIX = { one: 'st', two: 'nd', few: 'rd', other: 'th' };
function ordinalSuffix(n) { return ORDINAL_SUFFIX[ORDINAL.select(n)] || 'th'; }

// The pages beside the sidebar (Settings, Review and the rest) keep the
// toolbar's hamburger and name where they are, without the calendar's
// controls: those act on a calendar that isn't showing.
export function PageToolbar({ onToggleSidebar }) {
  return html`<header class="bc-toolbar is-page">
    <button type="button" class="bc-icon-btn bc-menu-btn" aria-label="Toggle sidebar" title="Show or hide the sidebar" onClick=${onToggleSidebar}><${Icon} name="menu" size=${17} /></button>
    <span class="bc-brand"><span class="bc-brand-icon"><${Icon} name="brand" size=${21} /></span><span class="bc-brand-name">Better-Cal</span></span>
    <span class="bc-toolbar-spacer"></span>
    <button type="button" class="bc-icon-btn bc-kbd-btn" aria-label="Keyboard shortcuts" title=${withKeys('Keyboard shortcuts', 'shortcuts')} onClick=${() => set({ shortcutsOpen: true })}><${Icon} name="keyboard" size=${16} /></button>
  </header>`;
}

export function Toolbar({ onToggleSidebar }) {
  const { view, anchor, visibleMonth, filterText, jumpOpen, narrow, todayDate, occVersion, showCtx, calendars } = useStore(
    (s) => ({
      view: s.view, anchor: s.anchor, visibleMonth: s.visibleMonth,
      filterText: s.filterText, jumpOpen: s.jumpOpen,
      narrow: s.viewportNarrow,
      // The phone's Today badge shows the date; from the minute tick, so it
      // turns over at midnight but re-renders nothing in between.
      todayDate: new Date(s.nowMinute * 60000).getDate(),
      // Subscribed so the dropdown checkmark tracks the persisted setting.
      overviewMode: s.settings.overviewMode,
      // Day view on phones: the day's weather and such under the title.
      occVersion: s.view === 'day' ? s.occVersion : 0,
      showCtx: s.showRel.context !== false,
      calendars: s.calendars,
    }),
    shallowEq,
  );
  const calMeta = useMemo(() => calendarMeta(), [calendars]);
  const { dayCtx, dayLabels } = useMemo(() => {
    if (view !== 'day' || !showCtx) return { dayCtx: [], dayLabels: [] };
    // Only shown calendars, and not what a calendar hides as cancelled: a
    // hidden weather or holiday calendar still labelled the phone's day
    // title (#183). The Show filter's context switch is checked above.
    const hideCancelled = hidesCancelled(calendars);
    const all = [...state.occ.values()].filter((o) => calMeta[o.calendarId] && calMeta[o.calendarId].visible
      && !(o.status === 'cancelled' && hideCancelled.has(o.calendarId)));
    return {
      dayCtx: (contextByDay(all, calMeta).get(anchor) || []).filter((o) => o.allDay),
      dayLabels: dayLabelsByDay(all, calMeta).get(anchor) || [],
    };
  }, [view, anchor, occVersion, showCtx, calMeta, calendars]);
  const openCtx = (instanceId, anchorRect) => set({ popover: { instanceId, anchorRect } });

  // Day view shows the full date ("Friday, August 8"); everything else the
  // visible month.
  // Narrow screens shorten the date ("Thu, Sep 24") so the day's weather
  // fits beside it on the title's line.
  const label = view === 'day'
    ? (narrow ? dateOfDayKey(anchor).toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric' }) : fmtDayLong(dateOfDayKey(anchor)))
    : (visibleMonth ? fmtMonthYear(new Date(visibleMonth.year, visibleMonth.month - 1, 1)) : '');
  const unit = STEP_UNITS[view] || 'month';

  return html`<header class="bc-toolbar">
    <button type="button" class="bc-icon-btn bc-menu-btn" aria-label="Toggle sidebar" title="Show or hide the sidebar" onClick=${onToggleSidebar}><${Icon} name="menu" size=${17} /></button>
    <span class="bc-brand"><span class="bc-brand-icon"><${Icon} name="brand" size=${21} /></span><span class="bc-brand-name">Better-Cal</span></span>
    <button type="button" class="bc-btn bc-tb-today" title=${withKeys('Go to today', 'today')} onClick=${goToday}>Today</button>
    <div class="bc-toolbar-nav">
      <button type="button" class="bc-icon-btn bc-nav-btn" aria-label=${'Previous ' + unit} title=${'Previous ' + unit} onClick=${() => stepAnchor(-1)}><${Icon} name="chevronLeft" size=${15} /></button>
      <button type="button" class="bc-icon-btn bc-nav-btn" aria-label=${'Next ' + unit} title=${'Next ' + unit} onClick=${() => stepAnchor(1)}><${Icon} name="chevronRight" size=${15} /></button>
      <span class="bc-toolbar-titlewrap">
        <button
          type="button" class="bc-toolbar-month bc-toolbar-date"
          aria-haspopup="dialog" aria-expanded=${jumpOpen}
          title=${withKeys('Jump to date', 'jump')} aria-live="polite"
          onClick=${() => { if (!jumpOpen) primeKeyboard(); set({ jumpOpen: !jumpOpen }); }}
        ><span class="bc-toolbar-label">${label}</span><span class="bc-toolbar-jump" aria-hidden="true"><${Icon} name="jumpDate" size=${15} /></span></button>
        ${dayCtx.length > 0 && html`<span class="bc-toolbar-ctx"><${ContextStrip}
          occs=${dayCtx} calendars=${calMeta} max=${3} more=${false} onOpen=${openCtx}
        /></span>`}
        ${dayLabels.length > 0 && html`<span class="bc-toolbar-daylabel"><${DayLabel} occs=${dayLabels} onOpen=${openCtx} /></span>`}
      </span>
      <${JumpPopover} />
    </div>
    <${ViewSwitcher} />
    <span class="bc-toolbar-spacer"></span>
    <input
      class="bc-filter-input"
      type="search"
      placeholder="Filter visible events"
      aria-label="Filter visible events"
      title=${withKeys('Filter visible events', 'filter')}
      value=${filterText}
      onInput=${(e) => set({ filterText: e.target.value })}
    />
    <${RelFilter} />
    <${ViewMenu} view=${view} narrow=${narrow} />
    <button type="button" class="bc-icon-btn bc-kbd-btn" aria-label="Keyboard shortcuts" title=${withKeys('Keyboard shortcuts', 'shortcuts')} onClick=${() => set({ shortcutsOpen: true })}><${Icon} name="keyboard" size=${16} /></button>
    <button type="button" class="bc-icon-btn bc-tb-search" aria-label="Search" title=${withKeys('Search', 'search')} onClick=${() => { primeKeyboard(); set({ searchOpen: true }); }}><${Icon} name="search" size=${16} /></button>
    <button type="button" class="bc-icon-btn bc-qa-btn" aria-label="Quick add" title=${withKeys('Quick add: type it in plain language', 'quickAdd')} onClick=${() => { primeKeyboard(); set({ quickAddOpen: true }); }}><${Icon} name="quickadd" size=${16} /></button>
    <${NewMenu} />
    <button type="button" class="bc-tb-todaybadge" aria-label=${'Go to today, the ' + todayDate + ordinalSuffix(todayDate)} title=${withKeys('Go to today', 'today')} onClick=${goToday}><span>${todayDate}<small>${ordinalSuffix(todayDate)}</small></span></button>
  </header>
  <${PhoneChips} />`;
}

// "+ New" split menu: Event is the headline action; the caret reveals Trip,
// Person, and Calendar.
function NewMenu() {
  const [open, setOpen] = useState(false);
  const wrapRef = useRef(null);

  useEffect(() => {
    if (!open) return undefined;
    return onOutsidePress(insideAny(wrapRef), () => setOpen(false));
  }, [open]);

  const go = (fn) => () => { setOpen(false); fn(); };
  const items = [
    // A new event or trip opens on its typing box (iPad's toolbar, a phone
    // turned sideways): the keyboard comes up with the tap.
    ['Event', () => { primeKeyboard(); set({ editor: { mode: 'create', draft: {} } }); }],
    ['Trip', () => { primeKeyboard(); set({ editor: { mode: 'create', draft: { isContainer: true, allDay: true } } }); }],
    ['Person', () => set({ createDrawer: { kind: 'person' } })],
    ['Calendar', () => set({ createDrawer: { kind: 'calendar' } })],
  ];

  return html`<span class="bc-newmenu" ref=${wrapRef}>
    <button type="button" class="bc-btn bc-btn-primary bc-newmenu-main" title=${withKeys('New event', 'newEvent')} onClick=${() => { primeKeyboard(); set({ editor: { mode: 'create', draft: {} } }); }}>+ New</button>
    <button
      type="button" class="bc-btn bc-btn-primary bc-newmenu-caret"
      aria-label="More things to create" aria-expanded=${open} aria-haspopup="menu"
      onClick=${() => setOpen(!open)}
    ><${Icon} name="chevronDown" size=${11} /></button>
    ${open && html`<div class="bc-newmenu-drop" data-layer="" role="menu">
      ${items.map(([label, fn]) => html`<button key=${label} type="button" role="menuitem" class="bc-newmenu-item" onClick=${go(fn)}>${label}</button>`)}
    </div>`}
  </span>`;
}
