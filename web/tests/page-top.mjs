// A page's top line (the back link and the title) stays in place while the
// page scrolls (#338), in the one frame every page uses, and shows a
// hairline once content has scrolled under it. Read from the stylesheet and
// drawn in the stand-in DOM. Run: node web/tests/page-top.mjs (smoke.mjs
// imports it).

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fakeDom } from './fakedom.mjs';

let checks = 0;
const ok = (cond, msg) => { assert.ok(cond, msg); checks++; };

// --- the stylesheet ----------------------------------------------------------
const css = readFileSync(new URL('../styles/app.css', import.meta.url), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
const rule = (sel) => [...css.matchAll(/([^{}]+)\{([^}]*)\}/g)].filter(([, s]) => s.split(',').map((x) => x.trim()).includes(sel)).map(([, , b]) => b).join(';');
ok(/position:\s*sticky/.test(rule('.bc-page-top')) && /top:\s*0/.test(rule('.bc-page-top')), 'the top line is stuck to the top of the page');
ok(/background:/.test(rule('.bc-page-top')), 'with a background, so content scrolling under it does not show through');
ok(/border-bottom-color:\s*var\(--border\)/.test(rule('.bc-page.is-scrolled .bc-page-top')), 'and a hairline once content is under it');
ok(/scroll-padding-top:\s*var\(--page-top-room\)/.test(rule('.bc-page')), 'a confirm revealed as it opens stops below it');

// --- every route that is a page uses the one frame ---------------------------
const app = readFileSync(new URL('../src/app/App.js', import.meta.url), 'utf8');
const pages = [...app.matchAll(/<\$\{(\w+Page)\}/g)].map((m) => m[1]);
ok(pages.length >= 9, 'the route table names the pages (' + pages.join(', ') + ')');
for (const p of new Set(pages)) {
  const src = readFileSync(new URL('../src/app/' + p + '.js', import.meta.url), 'utf8');
  ok(/<\$\{PageShell\}/.test(src), p + ' draws its top line with the shared frame');
}

// --- drawn: the back link and title are in the top line, the hairline on scroll
const dom = fakeDom();
dom.install();
const { options } = await import('../vendor/preact.module.js');
const savedRaf = options.requestAnimationFrame;
const savedDebounce = options.debounceRendering;
options.requestAnimationFrame = (cb) => setImmediate(cb);
options.debounceRendering = (cb) => Promise.resolve().then(cb);
const settle = async () => { for (let i = 0; i < 6; i++) await new Promise((r) => setImmediate(r)); };
const { render, html } = await import('../vendor/index.js');
const { PageShell } = await import('../src/app/PageShell.js');
const host = dom.doc.createElement('div');
dom.doc.body.appendChild(host);
render(html`<${PageShell} title="Sample page" note="A sample note."><p>Sample content</p><//>`, host);
await settle();
const page = host.querySelector('.bc-page');
const top = page.querySelector('.bc-page-top');
ok(top && top.querySelector('.bc-page-back') && top.querySelector('.bc-page-title'), 'the back link and the title are in the top line');
ok(!top.querySelector('.bc-page-note') && top.textContent.indexOf('Sample content') < 0, 'the note and the content scroll under it');
ok(!page.classList.contains('is-scrolled'), 'no hairline at the top of the page');
const scrollTo = (y) => { page.scrollTop = y; page.dispatch('scroll'); };
scrollTo(140);
await settle();
ok(page.classList.contains('is-scrolled'), 'a hairline once scrolled');
scrollTo(0);
await settle();
ok(!page.classList.contains('is-scrolled'), 'gone again back at the top');
render(null, host);
await settle();
if (savedRaf === undefined) delete options.requestAnimationFrame; else options.requestAnimationFrame = savedRaf;
if (savedDebounce === undefined) delete options.debounceRendering; else options.debounceRendering = savedDebounce;
dom.restore();
console.log(`Page top line: ${checks} checks`);
