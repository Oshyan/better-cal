// The phone's Back over surfaces a person comes back to (#331): search, the
// event sheet and the editor. One rule: the one opened over keeps its entry
// and the opener stacks its own above it, so Back always lands on an entry
// that is still there, and nothing adds an entry while a Back is landing.
// Chrome on Android skips an entry a page added without a tap or swipe, so
// one pushed during a Back sent the next Back out of the app.
//
// The stand-in history here is a real stack: a step lands later, with a
// popstate, and an entry pushed between a person's Back and their next tap
// is one Chrome would skip, which the next Back here skips too. The real
// sheet, editor and search are drawn in the stand-in DOM at phone width.
// Each path: open, Edit, Back, Back (and on, until the calendar), with no
// entry pushed during any Back and the app never left. Run: node
// web/tests/back-stack.mjs (smoke.mjs imports it). Invented events only.

import assert from 'node:assert/strict';
import { fakeDom } from './fakedom.mjs';

const dom = fakeDom({ width: 400 });
dom.install();
globalThis.CSS ??= { escape: (s) => String(s) };
class Watcher { observe() {} unobserve() {} disconnect() {} }
globalThis.MutationObserver ??= Watcher;
globalThis.ResizeObserver ??= Watcher;
const hadHistory = 'history' in globalThis, savedHistory = globalThis.history;
const hadMatchMedia = 'matchMedia' in globalThis, savedMatchMedia = globalThis.matchMedia;
const phoneMedia = () => ({ matches: true, addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {} });
const savedWinMatch = dom.win.matchMedia;
dom.win.matchMedia = phoneMedia;
globalThis.matchMedia = phoneMedia;

// A history stack. `landing` is true from a person's Back until their next
// tap: an entry pushed then is one the browser would skip.
const hist = {
  entries: [{ state: null }], index: 0, left: false, landing: false, pushedDuringBack: [],
  get state() { return this.entries[this.index].state; },
  pushState(st) {
    this.entries.splice(this.index + 1);
    this.entries.push({ state: st, skip: this.landing });
    this.index++;
    if (this.landing) this.pushedDuringBack.push(st);
  },
  replaceState(st) { this.entries[this.index] = { ...this.entries[this.index], state: st }; },
  go(n) { setImmediate(() => this.land(n, false)); },
  back() { this.go(-1); },
  land(n, person) {
    let i = this.index + n;
    // The browser's Back passes over entries added without a gesture.
    if (person) while (i > 0 && this.entries[i].skip) i--;
    if (i < 0) { this.left = true; return; }
    this.index = i;
    dom.win.dispatch('popstate', { state: this.state });
  },
  // A person's Back.
  personBack() { this.landing = true; setImmediate(() => this.land(-1, true)); },
};
globalThis.history = hist;

const { options } = await import('../vendor/preact.module.js');
const savedRaf = options.requestAnimationFrame;
const savedDebounce = options.debounceRendering;
options.requestAnimationFrame = (cb) => setImmediate(cb);
options.debounceRendering = (cb) => Promise.resolve().then(cb);
const settle = async () => { for (let i = 0; i < 40; i++) await new Promise((r) => setImmediate(r)); };
const realError = console.error;
console.error = (...a) => { if (!String(a[0]).startsWith('Rich text editor failed')) realError(...a); };
const { render, html } = await import('../vendor/index.js');
const { state, set } = await import('../src/app/store.js');
const { EventPopover } = await import('../src/app/EventPopover.js');
const { EditorDrawer } = await import('../src/app/EditorDrawer.js');
const { SearchOverlay } = await import('../src/app/SearchOverlay.js');
const { editFromView, openDetail, goBackTo } = await import('../src/app/actions.js');

const realFetch = globalThis.fetch;
const json = (body) => new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } });
globalThis.fetch = async (url) => {
  const p = new URL(String(url), 'http://app.test').pathname;
  if (p.endsWith('/search')) return json({ results: [] });
  return new Promise(() => {}); // a record or a day stays on its way: the copies held are what show
};

let checks = 0;
const ok = (cond, msg) => { assert.ok(cond, msg); checks++; };

const cal = { id: 1, name: 'Sample home', color: '#3a7bd5', visible: true, editable: true, kind: 'local', folderIds: [] };
const at = (n, more = {}) => ({
  instanceId: n + '@1', eventId: n, calendarId: 1, title: 'Sample event ' + n,
  start: '2027-05-03T09:00:00Z', end: '2027-05-03T10:00:00Z', allDay: false, full: true, description: '', ...more,
});
const plain = at(90);
const trip = at(91, { allDay: true, start: '2027-05-03', end: '2027-05-06', isContainer: true, title: 'Sample trip' });
const member = at(92, { title: 'Sample ferry' });
set({ calendars: [cal], folders: [], tags: [], people: [], route: 'calendar', popover: null, editor: null, searchOpen: false });
for (const o of [plain, trip, member]) state.occ.set(o.instanceId, o);
set({ occVersion: state.occVersion + 1 });

const host = dom.doc.createElement('div');
dom.doc.body.appendChild(host);
render(html`<div><${EventPopover} /><${EditorDrawer} /><${SearchOverlay} /></div>`, host);
await settle();

// A tap: the person's next action, so whatever it adds is kept.
const tap = async (fn) => { hist.landing = false; fn(); await settle(); };
const back = async () => { hist.personBack(); await settle(); };
const where = () => (state.editor ? 'editor' : state.popover ? 'sheet:' + state.popover.instanceId : state.searchOpen ? 'search' : 'calendar');

function expectAfterBack(path, step, want) {
  ok(!hist.left, `${path}, ${step}: still in the app`);
  ok(hist.pushedDuringBack.length === 0, `${path}, ${step}: nothing pushed while the Back landed (${JSON.stringify(hist.pushedDuringBack)})`);
  ok(where() === want, `${path}, ${step}: ${want} shows (${where()})`);
}
function expectCalendar(path) {
  ok(where() === 'calendar', `${path}: the calendar shows`);
  ok(hist.index === 0, `${path}: every entry the surfaces added is gone (at ${hist.index} of ${hist.entries.length})`);
}
const reset = () => { hist.entries = [{ state: null }]; hist.index = 0; hist.left = false; hist.landing = false; hist.pushedDuringBack = []; };

// --- an event: open, Edit, Back, Back ------------------------------------------
reset();
await tap(() => openDetail(plain.instanceId));
ok(where() === 'sheet:90@1' && hist.index === 1, 'event: the sheet holds one entry');
await tap(() => editFromView(state.occ.get(plain.instanceId)));
ok(where() === 'editor' && hist.index === 2, 'event: the editor stacks its entry above the sheet\'s');
await back();
expectAfterBack('event', 'Back from the editor', 'sheet:90@1');
await back();
expectAfterBack('event', 'Back from the sheet', 'calendar');
expectCalendar('event');

// --- an event from search: open search, pick, Edit, Back, Back, Back ------------
reset();
await tap(() => set({ searchOpen: true }));
ok(where() === 'search' && hist.index === 1, 'search: one entry');
await tap(() => { openDetail(plain.instanceId); set({ popover: { ...state.popover, backTo: { search: true, title: 'Search' } }, searchOpen: false }); });
ok(where() === 'sheet:90@1' && hist.index === 2, 'from search: the sheet stacks its entry above search\'s');
await tap(() => editFromView(state.occ.get(plain.instanceId)));
ok(where() === 'editor' && hist.index === 3, 'from search: the editor above both');
await back();
expectAfterBack('from search', 'Back from the editor', 'sheet:90@1');
await back();
expectAfterBack('from search', 'Back from the sheet', 'search');
await back();
expectAfterBack('from search', 'Back from search', 'calendar');
expectCalendar('from search');

// --- an event from its trip: open the trip, its event, Edit, Back, Back, Back ----
reset();
await tap(() => openDetail(trip.instanceId));
await tap(() => set({ popover: { instanceId: member.instanceId, anchorRect: null, backTo: { instanceId: trip.instanceId, title: trip.title } } }));
ok(where() === 'sheet:92@1' && hist.index === 2, 'from a trip: the event is a step above the trip\'s entry');
await tap(() => editFromView(state.occ.get(member.instanceId)));
ok(where() === 'editor' && hist.index === 3, 'from a trip: the editor above them');
await back();
expectAfterBack('from a trip', 'Back from the editor', 'sheet:92@1');
await back();
expectAfterBack('from a trip', 'Back from the event', 'sheet:91@1');
await back();
expectAfterBack('from a trip', 'Back from the trip', 'calendar');
expectCalendar('from a trip');

// --- closed other ways: every entry they stacked comes off ----------------------
reset();
await tap(() => openDetail(plain.instanceId));
await tap(() => editFromView(state.occ.get(plain.instanceId)));
await tap(() => set({ editor: null, editorDirty: false })); // Save: the editor closes, nothing comes back
expectCalendar('saved from the editor');
reset();
await tap(() => openDetail(plain.instanceId));
await tap(() => editFromView(state.occ.get(plain.instanceId)));
await tap(() => set({ editor: null, editorDirty: false, popover: state.editor.returnTo })); // Cancel: back to the event
ok(where() === 'sheet:90@1' && hist.index === 1, 'cancelled in the editor: the sheet on its own entry');
await back();
expectAfterBack('cancelled in the editor', 'Back from the sheet', 'calendar');
expectCalendar('cancelled in the editor');
reset();
await tap(() => set({ searchOpen: true }));
await tap(() => { openDetail(plain.instanceId); set({ popover: { ...state.popover, backTo: { search: true, title: 'Search' } }, searchOpen: false }); });
await tap(() => goBackTo(state.popover.backTo)); // "‹ Search"
ok(where() === 'search' && hist.index === 1, '‹ Search: search on its own entry');
await back();
expectAfterBack('‹ Search', 'Back from search', 'calendar');
expectCalendar('‹ Search');
reset();
await tap(() => set({ searchOpen: true }));
await tap(() => { openDetail(plain.instanceId); set({ popover: { ...state.popover, backTo: { search: true, title: 'Search' } }, searchOpen: false }); });
await tap(() => set({ popover: null })); // the sheet's close button
expectCalendar('closed from search');

render(null, host);
await settle();
set({ popover: null, editor: null, searchOpen: false });
state.occ.clear();
globalThis.fetch = realFetch;
console.error = realError;
options.requestAnimationFrame = savedRaf;
options.debounceRendering = savedDebounce;
dom.win.matchMedia = savedWinMatch;
if (hadHistory) globalThis.history = savedHistory; else delete globalThis.history;
if (hadMatchMedia) globalThis.matchMedia = savedMatchMedia; else delete globalThis.matchMedia;
console.log('back-stack: ' + checks + ' passed (an event, one from search and one from its trip: open, Edit, Back to the calendar)');
