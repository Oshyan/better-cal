// Shortcuts: what each table entry's keys are, how they are drawn, and that
// pressing them reaches their action wherever focus is (#340, #339, #341).
//
// - Drawn: alternatives with a slash, keys held together with a plus, the
//   platform's modifier chosen at draw time; the sheet, the palette and the
//   tooltips all show the same thing. Expectations are written out here.
// - Tooltips: no title in web/src spells a key in brackets by hand; the
//   controls with a shortcut say it, read from the table.
// - Pressed: every combination of every entry, with focus on an event in the
//   grid, on a sidebar row (its checkbox and its buttons) and on a top bar
//   button, sent the way a browser sends it (from the focused element up,
//   then the window), and also as it arrives with Caps Lock on. It must reach
//   its entry's action and no other.
// Run: node web/tests/key-dispatch.mjs (smoke.mjs imports it). Invented data only.

import assert from 'node:assert/strict';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { fakeDom } from './fakedom.mjs';

let checks = 0;
const ok = (cond, msg) => { assert.ok(cond, msg); checks++; };
const same = (a, b, msg) => { assert.deepEqual(a, b, msg); checks++; };

const { HOTKEYS } = await import('../src/app/hotkeys.js');
const { keysText, withKeys } = await import('../src/app/keycaps.js');

// --- drawn ---------------------------------------------------------------------
const pc = (id) => keysText(id, false);
const mac = (id) => keysText(id, true);
same(['prevDay', 'nextDay', 'prevWeek', 'nextWeek'].map(pc), ['← / h', '→ / l', '↑ / k', '↓ / j'], 'the arrows and the vi keys are drawn as alternatives');
same(pc('fitRows'), 'Shift+H', 'Shift and H are drawn held together');
same([pc('editorSave'), mac('editorSave')], ['Ctrl+Enter', '⌘+Enter'], "save is the platform's modifier with Enter");
same([pc('palette'), mac('palette')], ['Ctrl+K', '⌘+K'], "the palette is the platform's modifier with K");
same(pc('deleteEvent'), 'Del / Backspace', 'Delete also takes Backspace, and says so');
same(pc('setView'), '1-7', 'a range stays as worded');
same(pc('dragCopy'), 'Option / Alt+drag', 'held while dragging stays as worded');
same([pc('escape'), pc('today'), pc('shortcuts')], ['Esc', 't', '?'], 'single keys');
same(withKeys('Go to today', 'today', false), 'Go to today (t)', 'a tooltip is the label and the shortcut');

// --- tooltips: none spells a key by hand --------------------------------------
const srcDir = new URL('../src/', import.meta.url).pathname;
const files = [];
const walk = (dir) => { for (const f of readdirSync(dir)) { const p = join(dir, f); if (statSync(p).isDirectory()) walk(p); else if (p.endsWith('.js')) files.push(p); } };
walk(srcDir);
// Every key as the table draws it on either platform, and every key named in
// it, less the ones that are also ordinary words in a sentence ("a", "drag").
const capsOf = (h) => [true, false].flatMap((m) => [keysText(h.id, m), ...keysText(h.id, m).split(/\s*\/\s*|\+/)]);
const WORDS = ['a', 'drag'];
const keyWords = new Set([...HOTKEYS.flatMap(capsOf), ...HOTKEYS.flatMap((h) => h.combos.flat()), 'Esc', 'Ctrl', 'Cmd', '⌘', 'Shift', 'Enter', 'Del']
  .map((k) => k.trim()).filter((k) => k && !WORDS.includes(k)));
// The text of a title: its quoted value, or the string literals of its expression.
const titleTexts = (code) => {
  const out = [];
  const re = /\btitle=(?:"([^"]*)"|\$\{)/g;
  let m;
  while ((m = re.exec(code))) {
    if (m[1] !== undefined) { out.push(m[1]); continue; }
    let depth = 1, i = re.lastIndex;
    for (; i < code.length && depth > 0; i++) { if (code[i] === '{') depth++; else if (code[i] === '}') depth--; }
    const expr = code.slice(re.lastIndex, i - 1);
    for (const lit of expr.matchAll(/'((?:[^'\\]|\\.)*)'|"((?:[^"\\]|\\.)*)"/g)) out.push(lit[1] ?? lit[2]);
  }
  return out;
};
const handTyped = [];
const usedIds = [];
for (const p of files) {
  const code = readFileSync(p, 'utf8');
  for (const t of titleTexts(code)) {
    for (const g of t.matchAll(/\(([^()]*)\)?/g)) {
      const words = g[1].split(/[\s,]+/).filter(Boolean);
      if (words.some((w) => keyWords.has(w))) handTyped.push(p.slice(srcDir.length) + ': ' + t);
    }
  }
  for (const m of code.matchAll(/\b(?:withKeys\([^)]*?,\s*|keysText\()'(\w+)'/g)) usedIds.push(p.slice(srcDir.length) + ' ' + m[1]);
}
same(handTyped, [], 'no title spells a key in brackets by hand');
const ids = new Set(HOTKEYS.map((h) => h.id));
same(usedIds.filter((u) => !ids.has(u.split(' ')[1])), [], 'every shortcut a tooltip names is in the table');
ok(usedIds.length >= 20, 'the tooltips read the table (' + usedIds.length + ' places)');

// --- drawn in the stand-in DOM -------------------------------------------------
const dom = fakeDom();
dom.install();
globalThis.CSS ??= { escape: (s) => String(s) };
class Watcher { observe() {} unobserve() {} disconnect() {} }
globalThis.MutationObserver ??= Watcher;
globalThis.ResizeObserver ??= Watcher;
const hadHistory = 'history' in globalThis, savedHistory = globalThis.history;
const hadMatchMedia = 'matchMedia' in globalThis, savedMatchMedia = globalThis.matchMedia;
globalThis.history = { state: null, pushState(st) { this.state = st; }, replaceState(st) { this.state = st; }, back() {}, go() {} };
globalThis.matchMedia = (q) => dom.win.matchMedia(q);
const { options } = await import('../vendor/preact.module.js');
const savedRaf = options.requestAnimationFrame;
const savedDebounce = options.debounceRendering;
options.requestAnimationFrame = (cb) => setImmediate(cb);
options.debounceRendering = (cb) => Promise.resolve().then(cb);
const settle = async () => { for (let i = 0; i < 12; i++) await new Promise((r) => setImmediate(r)); };
const realFetch = globalThis.fetch;
const json = (body) => new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } });
// The calendar list the sidebar loads as it mounts keeps the sample calendar.
globalThis.fetch = async () => json({ calendars: [{ id: 1, name: 'Sample home', color: '#3a7bd5', visible: true, editable: true, kind: 'local', folderIds: [] }], folders: [], tags: [], events: evs, people: [], plugins: [] });
const { render, html } = await import('../vendor/index.js');
const { state, set } = await import('../src/app/store.js');
const kb = await import('../src/app/keyboard.js');
const { Toolbar } = await import('../src/app/Toolbar.js');
const { Sidebar } = await import('../src/app/Sidebar.js');
const { EventChip } = await import('../src/ui/EventChip.js');
const { EventPopover } = await import('../src/app/EventPopover.js');
const { ShortcutsSheet } = await import('../src/app/ShortcutsSheet.js');
const { CommandPalette } = await import('../src/app/CommandPalette.js');

const cal = { id: 1, name: 'Sample home', color: '#3a7bd5', visible: true, editable: true, kind: 'local', folderIds: [] };
const at = (n, h) => ({ instanceId: n + '@1', eventId: n, calendarId: 1, title: 'Sample event ' + n, start: `2027-05-04T${h}:00:00Z`, end: `2027-05-04T${h}:30:00Z`, allDay: false });
const evs = [at(81, 10), at(82, 12), at(83, 14)];
const saved = { calendars: state.calendars, folders: state.folders, view: state.view, popover: state.popover, anchor: state.anchor };
set({ calendars: [cal], folders: [], tags: [], view: 'month', route: 'calendar', anchor: '2027-05-04' });
for (const o of evs) state.occ.set(o.instanceId, o);
set({ occVersion: state.occVersion + 1 });

const host = dom.doc.createElement('div');
dom.doc.body.appendChild(host);
const title = (el) => el && el.getAttribute('title');
const byLabel = (root, label) => root.querySelectorAll('button').find((b) => b.getAttribute('aria-label') === label || b.textContent.trim() === label);

// The sheet and the palette draw an entry the same way.
const caps = (el) => el.childNodes.map((n) => n.textContent).join('');
const isMac = /Mac|iPhone|iPad/.test((globalThis.navigator && navigator.platform) || '');
render(html`<${ShortcutsSheet} />`, host);
set({ shortcutsOpen: true });
await settle();
const sheetKeys = (label) => caps(host.querySelectorAll('.bc-sc-row').find((r) => r.querySelector('.bc-sc-label').textContent === label).querySelector('.bc-sc-keys'));
same([sheetKeys('Back one day'), sheetKeys('Month rows: fit their days, or all the same height'), sheetKeys('Delete event (event open)'), sheetKeys('Command palette')],
  ['←/h', 'Shift+H', 'Del/Backspace', (isMac ? '⌘' : 'Ctrl') + '+K'], 'the sheet: / between alternatives, + between keys held together');
set({ shortcutsOpen: false });
render(html`<${CommandPalette} />`, host);
set({ paletteOpen: true });
await settle();
const paletteKeys = (label) => caps(host.querySelectorAll('.bc-palette-row').find((r) => r.querySelector('.bc-palette-label').textContent === label).querySelector('.bc-palette-keys'));
same([paletteKeys('Go to today'), paletteKeys('Month rows: fit their days, or all the same height')], ['t', 'Shift+H'], 'the palette draws them the same way');
set({ paletteOpen: false });
render(null, host);
await settle();

// The controls that have a shortcut say it.
render(html`<div><div class="bc-tb-host"><${Toolbar} onToggleSidebar=${() => {}} /></div><div class="bc-sb-host"><${Sidebar} open=${true} collapsed=${false} onClose=${() => {}} /></div><div class="bc-month"><${EventChip} occ=${evs[0]} cal=${cal} /></div><div class="bc-pop-host"><${EventPopover} /></div></div>`, host);
await settle();
const bar = host.querySelector('.bc-tb-host');
same(title(bar.querySelector('.bc-tb-today')), 'Go to today (t)', 'Today says its key');
same(title(bar.querySelector('.bc-filter-input')), 'Filter visible events (f)', 'the filter box says its key');
same(bar.querySelectorAll('button').map(title).filter((t) => t && t.startsWith('Change view')), ['Change view (v cycles, 1-7 direct)'], 'the view menu says 1-7, as the table does');
// The window the toolbar loads as it mounts comes back empty: the events go back in.
for (const o of evs) state.occ.set(o.instanceId, o);
set({ occVersion: state.occVersion + 1, popover: { instanceId: evs[1].instanceId, anchorRect: null } });
await settle();
const pop = host.querySelector('.bc-pop-host');
same([title(byLabel(pop, 'Edit')), title(byLabel(pop, 'Move'))], ['Edit (e)', 'Move (r)'], 'Edit and Move in the event panel say their keys');
same([title(byLabel(pop, 'Previous event this day')), title(byLabel(pop, 'Next event this day')), title(byLabel(pop, 'Close'))],
  ['Previous event this day ([)', 'Next event this day (])', 'Close (Esc)'], 'the previous and next event arrows and Close say theirs');
byLabel(pop, 'More').click();
await settle();
same(title(pop.querySelectorAll('.bc-es-mi').find((b) => b.textContent.includes('Delete'))), 'Delete… (Del / Backspace)', 'Delete in More says its keys');
set({ popover: null });
await settle();

// --- pressed, wherever focus is ------------------------------------------------
const uninstall = kb.installKeyboard();
const real = { ...kb.handlers };
const reached = [];
for (const id of Object.keys(kb.handlers)) kb.handlers[id] = () => { reached.push(id); return true; };
// A key press as a browser sends it: the focused element's listeners, then
// its ancestors', then the window's; a listener may stop it or use it up.
const press = (target, ev) => {
  const e = { type: 'keydown', target, shiftKey: false, metaKey: false, ctrlKey: false, altKey: false, defaultPrevented: false, ...ev,
    preventDefault() { this.defaultPrevented = true; }, stopPropagation() { this.stopped = true; } };
  for (let n = target; n && !e.stopped; n = n.parentNode) for (const fn of [...((n.listeners && n.listeners.keydown) || [])]) fn.call(n, e);
  if (!e.stopped) for (const fn of [...(dom.win.listeners.keydown || [])]) fn(e);
  return e;
};
// A combination as the browser reports it, with Caps Lock off and on.
const MODS = ['Shift', 'Mod', 'Alt'];
const events = (combo, capsLock) => {
  const key = combo.find((k) => !MODS.includes(k));
  const shift = combo.includes('Shift');
  const letter = key.length === 1 && key.toLowerCase() !== key.toUpperCase();
  const typed = !letter ? key : (shift !== capsLock ? key.toUpperCase() : key.toLowerCase());
  const base = { key: typed, shiftKey: shift, altKey: combo.includes('Alt') };
  return combo.includes('Mod') ? [{ ...base, metaKey: true }, { ...base, ctrlKey: true }] : [base];
};
const elsewhere = HOTKEYS.filter((h) => !real[h.id]).map((h) => h.id);
same(elsewhere, ['dragCopy', 'editorSave'], 'only the drag copy and the editor save are handled outside keyboard.js');
const sideRow = host.querySelector('.bc-sb-host').querySelector('.bc-cal-row');
const targets = [
  ['an event in the grid', host.querySelector('.bc-month').querySelector('.bc-chip')],
  ["a sidebar row's checkbox", sideRow.querySelector('input')],
  ["a sidebar row's button", sideRow.closest('.bc-cal-item').querySelector('button')],
  ['a top bar button', bar.querySelector('.bc-tb-today')],
];
const missed = [];
let pressed = 0;
for (const [where, el] of targets) {
  ok(el, where + ': drawn');
  for (const h of HOTKEYS) {
    if (!real[h.id]) continue;
    for (const combo of h.combos) for (const capsLock of [false, true]) for (const ev of events(combo, capsLock)) {
      reached.length = 0;
      el.focus();
      press(el, ev);
      pressed++;
      if (reached.join() !== h.id) missed.push(`${where}: ${combo.join('+')}${capsLock ? ' with Caps Lock' : ''} reached ${reached.join() || 'nothing'}, not ${h.id}`);
    }
  }
}
same(missed, [], `every combination reaches its action from every focus (${pressed} presses)`);
// Caps Lock never turns Shift+H into h, nor h into Shift+H.
reached.length = 0; press(targets[0][1], { key: 'h', shiftKey: true });
reached.push('|'); press(targets[0][1], { key: 'H', shiftKey: false });
same(reached, ['fitRows', '|', 'prevDay'], 'Shift with h is Shift+H with Caps Lock on, and H alone is h');
// A text box keeps its keys; a modifier combination still works from it.
const box = bar.querySelector('.bc-filter-input');
reached.length = 0; box.focus(); press(box, { key: 'h' }); press(box, { key: 'k', metaKey: true });
same(reached, ['palette'], 'typing in a text box: h is typed, the palette key still works');

Object.assign(kb.handlers, real);
uninstall();
render(null, host);
await settle();
globalThis.fetch = realFetch;
set(saved);
if (savedRaf === undefined) delete options.requestAnimationFrame; else options.requestAnimationFrame = savedRaf;
if (savedDebounce === undefined) delete options.debounceRendering; else options.debounceRendering = savedDebounce;
dom.restore();
if (hadHistory) globalThis.history = savedHistory; else delete globalThis.history;
if (hadMatchMedia) globalThis.matchMedia = savedMatchMedia; else delete globalThis.matchMedia;
console.log(`Shortcuts drawn, named and pressed: ${checks} checks`);
