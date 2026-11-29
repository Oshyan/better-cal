// Settings, System says whether the web server's PHP has OPcache on, from
// the health answer's opcache field (docs/install.md): a block of its own
// beside the cron job's, its state in the heading as the cron job's is, and
// with it off, how to turn it on. The real Settings page drawn in the
// stand-in DOM, on the System tab, against a stand-in server. Run:
// node web/tests/settings-opcache.mjs (smoke.mjs imports it).

import assert from 'node:assert/strict';
import { fakeDom } from './fakedom.mjs';

let checks = 0;
const ok = (cond, msg) => { assert.ok(cond, msg); checks++; };

const dom = fakeDom();
dom.install();
globalThis.CSS ??= { escape: (s) => String(s) };
class Watcher { observe() {} unobserve() {} disconnect() {} }
globalThis.MutationObserver ??= Watcher;
globalThis.ResizeObserver ??= Watcher;
const { options } = await import('../vendor/preact.module.js');
const savedRaf = options.requestAnimationFrame;
const savedDebounce = options.debounceRendering;
options.requestAnimationFrame = (cb) => setImmediate(cb);
options.debounceRendering = (cb) => Promise.resolve().then(cb);
const settle = async () => { for (let i = 0; i < 20; i++) await new Promise((r) => setImmediate(r)); };
const { render, html } = await import('../vendor/index.js');
const { state, set } = await import('../src/app/store.js');
const { SettingsPage } = await import('../src/app/SettingsPage.js');

const saved = { settingsTab: state.settingsTab, systemHealth: state.systemHealth };
let opcache = true;
const realFetch = globalThis.fetch;
const json = (body) => new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } });
globalThis.fetch = async (url) => {
  const p = new URL(String(url), 'http://app.test').pathname.replace('/api/v1', '');
  if (p === '/system/health') {
    return json({ rows: [], worker: { state: 'running', lastRunAt: new Date().toISOString() }, opcache,
      cron: { command: 'php /srv/sample-app/server/bin/worker.php', line: '* * * * * php /srv/sample-app/server/bin/worker.php', followsServerPhp: true },
      emailAlerts: { configured: false } });
  }
  if (p === '/settings') return json({ settings: state.settings });
  return json({});
};

const host = dom.doc.createElement('div');
dom.doc.body.appendChild(host);
// The block whose heading names it, and what it says.
const block = (title) => host.querySelectorAll('.bc-set-block').find((b) => {
  const h = b.querySelector('.bc-set-block-h');
  return h && h.textContent.startsWith(title);
});

try {
  for (const on of [true, false]) {
    opcache = on;
    set({ settingsTab: 'system', systemHealth: null });
    render(html`<${SettingsPage} key=${String(on)} />`, host);
    await settle();
    const b = block('PHP code cache');
    ok(b, `opcache ${on ? 'on' : 'off'}: System has a PHP code cache block`);
    const aside = b.querySelector('.bc-set-block-aside');
    ok(aside && aside.textContent.trim() === (on ? 'on' : 'off'), `opcache ${on ? 'on' : 'off'}: its heading says ${on ? 'on' : 'off'}, as the cron job's says its state`);
    const text = b.textContent;
    ok(text.includes(on ? 'OPcache is on' : 'OPcache is off'), `opcache ${on ? 'on' : 'off'}: it says so in words`);
    ok(text.includes('opcache.enable=1') === !on, on ? 'on: no advice' : 'off: says what to turn on');
    const titles = host.querySelectorAll('.bc-set-block-h').map((h) => h.textContent);
    const cronAt = titles.findIndex((t) => t.startsWith('Cron job'));
    ok(cronAt >= 0 && titles[cronAt + 1].startsWith('PHP code cache'), `opcache ${on ? 'on' : 'off'}: it sits after the cron job, with the other server blocks`);
    render(null, host);
    await settle();
  }
} finally {
  globalThis.fetch = realFetch;
  set(saved);
  if (savedRaf === undefined) delete options.requestAnimationFrame; else options.requestAnimationFrame = savedRaf;
  if (savedDebounce === undefined) delete options.debounceRendering; else options.debounceRendering = savedDebounce;
  dom.restore();
}
console.log(`Settings opcache: ${checks} checks (the health answer's opcache shown on System, on and off)`);
