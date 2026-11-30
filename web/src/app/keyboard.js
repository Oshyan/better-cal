// Global keyboard map. The bindings themselves live in hotkeys.js (one
// source of truth shared with the shortcuts cheat sheet); this file wires
// each entry id to its handler. A handler returning false means "not
// applicable right now" (wrong context): the key falls through untouched.
// Esc inside reschedule mode is handled by RescheduleOverlay (capture phase).

import { state, set } from './store.js';
import {
  rosterViews, setView, cycleView, goToday, navigate, closeOverlays,
  enterReschedule, deleteEvent, stepPopoverSameDay, toggleRel, applyDefaultView, editFromView,
  toggleFitRows,
} from './actions.js';
import { HOTKEYS, MODIFIERS } from './hotkeys.js';
import { isMobile } from '../ui/DayExpand.js';
import { openLayers } from '../ui/outside.js';

// Whether focus is in something that reads typed keys: a text box, a list
// (its letters pick an option), a slider or radio (its arrows), an editor.
// A checkbox or a button reads only Space and Enter, which no shortcut uses,
// so focus left on one (a calendar's checkbox in the sidebar, after showing
// it) does not stop the shortcuts (#341).
const KEYLESS_INPUTS = ['checkbox', 'button', 'submit', 'reset', 'image', 'color', 'file'];
function isTyping() {
  const el = document.activeElement;
  if (!el) return false;
  const tag = el.tagName;
  if (tag === 'INPUT') return !KEYLESS_INPUTS.includes(String(el.type || el.getAttribute('type') || 'text').toLowerCase());
  return tag === 'TEXTAREA' || tag === 'SELECT' || !!el.isContentEditable;
}

// The occurrence the open panel or sheet is showing, if any.
function focusedOcc() {
  const src = state.popover;
  if (!src) return null;
  return state.occ.get(src.instanceId) || null;
}

function isFeedOcc(occ) {
  // Feed AND plugin calendars are read-only content: no edit/delete hotkeys.
  const cal = state.calendars.find((c) => c.id === occ.calendarId);
  return cal ? !cal.editable : occ.source === 'feed';
}

// Exported so the command palette runs these exact functions rather than a
// parallel copy of them — a palette entry and its keyboard shortcut can then
// never disagree about what the action does.
export const handlers = {
  today: goToday,
  jump: () => set({ jumpOpen: true }),
  prevDay: () => navigate(-1),
  nextDay: () => navigate(1),
  prevWeek: () => navigate(-7),
  nextWeek: () => navigate(7),
  cycleView,
  // Number keys map onto the visible roster (1-5 on mobile, 1-7 on desktop);
  // keys past the roster fall through untouched.
  setView: (e) => {
    const v = rosterViews()[Number(e.key) - 1];
    if (!v) return false;
    setView(v);
    return true;
  },
  quickAdd: () => set({ quickAddOpen: true }),
  newEvent: () => set({ editor: { mode: 'create', draft: {} }, popover: null }),
  editEvent: () => {
    const occ = focusedOcc();
    if (!occ || isFeedOcc(occ)) return false;
    editFromView(occ);
    return true;
  },
  // The phone sheet grows to full height (EventPopover reads the request);
  // the desktop panel already shows everything, so the key falls through.
  fullDetails: () => {
    const pop = state.popover;
    if (!pop || !focusedOcc() || !isMobile()) return false;
    set({ popover: { ...pop, grow: (pop.grow || 0) + 1 } });
    return true;
  },
  reschedule: () => {
    if (!state.popover) return false;
    enterReschedule(state.popover.instanceId);
    return true;
  },
  deleteEvent: () => {
    const occ = focusedOcc();
    if (!occ || isFeedOcc(occ)) return false;
    if (occ.recurring || occ.isContainer) {
      // A delete that may ask is the open surface's to ask, as its own
      // Delete does: which occurrences (DeleteScope), or for a trip what of
      // its events goes with it (TripSheetBody, deleteAsked).
      set({ deletePrompt: occ.instanceId });
      return true;
    }
    // Like Delete in the event's panel: no question, Undo in the notice;
    // the panel closes when it is deleted (actions.js deleteEvent).
    deleteEvent(occ);
    return true;
  },
  detailPrev: () => (state.popover ? (stepPopoverSameDay(-1), true) : false),
  detailNext: () => (state.popover ? (stepPopoverSameDay(1), true) : false),
  defaultView: () => { applyDefaultView(); return true; },
  relPlanned: () => { toggleRel('planned'); return true; },
  relMaybe: () => { toggleRel('maybe'); return true; },
  relAvailable: () => { toggleRel('available'); return true; },
  relContext: () => { toggleRel('context'); return true; },
  // Month view only: elsewhere the key falls through.
  fitRows: () => { if (state.view !== 'month') return false; toggleFitRows(); return true; },
  search: () => set({ searchOpen: true }),
  filter: () => {
    const el = document.querySelector('.bc-filter-input');
    if (!el) return false;
    el.focus();
    return true;
  },
  shortcuts: () => set({ shortcutsOpen: true }),
  palette: () => set({ paletteOpen: !state.paletteOpen }),
  escape: () => closeOverlays(), // dispatched before the typing guard below
};

// While a layer is open above the page (ui/outside.js, data-layer: a
// drawer, a dialog, search, the palette, quick add, a menu, the day sheet),
// the keyboard is that layer's: no global shortcut acts, whether it would
// open or replace a layer (n over an edited draft started a fresh one and
// lost it) or move the calendar the layer covers, where the change happens
// out of sight. Escape still closes what is on top, and the palette's own
// key closes the palette. A top layer (a toast) holds no input and takes
// nothing. The event panel is not a layer: its keys (e, r, Delete, [ ])
// work while it is open.
// A shortcut may act with these layers open: only the palette's key, to
// close the palette when it is the one open.
export function shortcutActs(id, layers = openLayers()) {
  if (layers.length === 0) return true;
  return id === 'palette' && layers.every((el) => el.classList.contains('bc-palette-overlay'));
}

function selectOpen() {
  try { return !!document.querySelector('select:open'); } catch { return false; } // :open unknown: no open lists to protect
}

// Whether a key press is one of a table entry's combinations (#341): the key
// itself, a letter whatever its case (Caps Lock), and exactly the modifiers
// the combination holds. Shift is compared for a letter only, where it is
// what makes H not h; a symbol (?, /, [) already says which character came,
// with or without the Shift a keyboard layout needed to type it. A
// combination of modifiers alone (Alt held while dragging) binds nothing here.
const isLetter = (k) => k.length === 1 && k.toLowerCase() !== k.toUpperCase();
export function pressMatches(combo, e) {
  const key = combo.find((k) => !MODIFIERS.includes(k));
  if (!key || typeof e.key !== 'string') return false;
  const letter = isLetter(key);
  if (letter ? e.key.toLowerCase() !== key.toLowerCase() : e.key !== key) return false;
  if (combo.includes('Mod') !== !!(e.metaKey || e.ctrlKey)) return false;
  if (combo.includes('Alt') !== !!e.altKey) return false;
  return !letter || combo.includes('Shift') === !!e.shiftKey;
}

// The entry and the combination a press is, if any.
export function pressedEntry(e) {
  for (const entry of HOTKEYS) {
    const combo = entry.combos.find((c) => pressMatches(c, e));
    if (combo) return { entry, combo };
  }
  return null;
}

export function installKeyboard() {
  const onKey = (e) => {
    if (e.key === 'Escape') {
      // An open dropdown list (a customizable select) takes its own Escape;
      // the editor it sits in stays open.
      if (selectOpen()) return;
      if (handlers.escape()) e.preventDefault();
      return;
    }
    // A control that already used the key (the sidebar's resize edge takes
    // the arrows) keeps it: no shortcut runs on top.
    if (e.defaultPrevented) return;
    const hit = pressedEntry(e);
    if (!hit) return;
    // Cmd/Ctrl combinations, unlike every other one, work while typing: that
    // is the point of a palette.
    if (!hit.combo.includes('Mod') && isTyping()) return;
    if (!shortcutActs(hit.entry.id)) return;
    const run = handlers[hit.entry.id];
    if (!run) return; // shown in the sheet, handled where it applies (the editor, a drag)
    if (run(e) !== false) e.preventDefault();
  };
  window.addEventListener('keydown', onKey);
  return () => window.removeEventListener('keydown', onKey);
}
