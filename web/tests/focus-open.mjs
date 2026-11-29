// A panel or field that opens for typing takes the cursor as it opens
// (#336). The HTML autofocus attribute is honoured once in a page's life, so
// nothing in the app may rely on it apart from the sign-in page, which is a
// page of its own; everything else goes through focusOnOpen. Drawn in the
// stand-in DOM: each create drawer opened, a rename started, and the focused
// element read back. Run: node web/tests/focus-open.mjs (smoke.mjs imports
// it). Invented names only.

import assert from 'node:assert/strict';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { fakeDom } from './fakedom.mjs';

let checks = 0;
const ok = (cond, msg) => { assert.ok(cond, msg); checks++; };

// --- no autofocus attribute left, apart from the sign-in page ---------------
const src = new URL('../src/', import.meta.url).pathname;
const files = [];
const walk = (dir) => { for (const f of readdirSync(dir)) { const p = join(dir, f); if (statSync(p).isDirectory()) walk(p); else if (p.endsWith('.js')) files.push(p); } };
walk(src);
const withAttr = files.filter((p) => {
  const code = readFileSync(p, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\s)\/\/.*$/gm, '');
  return /\sautofocus(?=[\s>=/])/.test(code);
}).map((p) => p.slice(src.length));
assert.deepEqual(withAttr, ['app/Login.js'], 'only the sign-in page asks for focus with the autofocus attribute');
checks++;

// --- drawn: the field has the cursor once its panel is open -----------------
const dom = fakeDom();
dom.install();
globalThis.CSS ??= { escape: (s) => String(s) };
const { options } = await import('../vendor/preact.module.js');
const savedRaf = options.requestAnimationFrame;
const savedDebounce = options.debounceRendering;
options.requestAnimationFrame = (cb) => setImmediate(cb);
options.debounceRendering = (cb) => Promise.resolve().then(cb);
const settle = async () => { for (let i = 0; i < 12; i++) await new Promise((r) => setImmediate(r)); };
const { render, html } = await import('../vendor/index.js');
const { state, set } = await import('../src/app/store.js');
const { CreateDrawer } = await import('../src/app/CreateDrawer.js');
const { SavedViewsPage } = await import('../src/app/SavedViewsPage.js');

const saved = { calendars: state.calendars, folders: state.folders, savedViews: state.savedViews };
set({ calendars: [{ id: 1, name: 'Sample home', color: '#3a7bd5', visible: true, editable: true, kind: 'local', folderIds: [] }], folders: [] });

const host = dom.doc.createElement('div');
dom.doc.body.appendChild(host);
const focused = () => dom.doc.activeElement;
const fieldsOf = (root) => root.querySelectorAll('input, select, textarea');

// Whatever had focus before (the filter box, say) keeps it unless the panel takes it.
const before = dom.doc.createElement('input');
dom.doc.body.appendChild(before);
render(html`<${CreateDrawer} />`, host);
for (const kind of ['person', 'calendar', 'subscribe', 'folder', 'import']) {
  before.focus();
  set({ createDrawer: { kind } });
  await settle();
  const panel = host.querySelector('.bc-drawer');
  ok(panel, `${kind}: the drawer is open`);
  ok(focused() === fieldsOf(panel)[0], `${kind}: its first field has the cursor`);
  set({ createDrawer: null });
  await settle();
}
ok(host.querySelector('.bc-drawer') == null, 'the drawer closes');
render(null, host);
await settle();

// A rename on a page: the field appears on Rename and has the cursor.
set({ savedViews: [{ id: 5, name: 'Sample weekdays', config: {} }] });
render(html`<${SavedViewsPage} />`, host);
await settle();
before.focus();
const rename = host.querySelectorAll('button').find((b) => b.textContent.trim() === 'Rename');
ok(rename, 'the saved view has a Rename button');
rename.click();
await settle();
const field = host.querySelector('[aria-label="View name"]');
ok(field && focused() === field, 'Rename: the name field has the cursor');
render(null, host);
await settle();

set(saved);
if (savedRaf === undefined) delete options.requestAnimationFrame; else options.requestAnimationFrame = savedRaf;
if (savedDebounce === undefined) delete options.debounceRendering; else options.debounceRendering = savedDebounce;
dom.restore();
console.log(`Focus on open: ${checks} checks`);
