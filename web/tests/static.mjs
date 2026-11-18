// Static source checks over the whole frontend tree. These catch the class of
// break that unit tests structurally cannot: a reference that only explodes
// when a particular branch renders (an icon in a drawer nobody opened during
// the test run). Run: node web/tests/static.mjs
//
// 1. Every module parses as a real ES module.
// 2. Every <${Component}> referenced in an htm template is in scope.
//
// Both exist because each has already shipped a live break: a stray import
// inserted inside a multi-line import statement (blank app), and an <${Icon}>
// used in files that imported some OTHER icon (dead "+ New" button, frozen
// agenda).

import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';
import { spawnSync } from 'node:child_process';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', 'src');

function walk(dir, out = []) {
  for (const name of readdirSync(dir)) {
    const p = join(dir, name);
    if (statSync(p).isDirectory()) walk(p, out);
    else if (name.endsWith('.js')) out.push(p);
  }
  return out;
}

let passed = 0;
let failed = 0;
const fail = (msg) => { failed++; console.log('FAIL: ' + msg); };

const files = walk(root);

// --- 1. every module parses ---------------------------------------------
for (const file of files) {
  try {
    new vm.SourceTextModule(readFileSync(file, 'utf8'), { identifier: file });
    passed++;
  } catch (e) {
    fail('syntax in ' + file + ': ' + e.message);
  }
}

// --- 2. every templated component is in scope ---------------------------
for (const file of files) {
  const src = readFileSync(file, 'utf8');
  const used = new Set();
  for (const m of src.matchAll(/<\$\{([A-Za-z_$][\w$]*)\}/g)) used.add(m[1]);
  if (used.size === 0) continue;

  const scope = new Set();
  for (const m of src.matchAll(/^import\s+\{([^}]*)\}\s+from/gms)) {
    for (const part of m[1].split(',')) {
      const name = part.trim().split(/\s+as\s+/).pop().trim();
      if (name) scope.add(name);
    }
  }
  for (const m of src.matchAll(/^import\s+([A-Za-z_$][\w$]*)\s+from/gm)) scope.add(m[1]);
  for (const m of src.matchAll(/(?:function|const|let|var|class)\s+([A-Za-z_$][\w$]*)/g)) scope.add(m[1]);

  for (const name of used) {
    if (scope.has(name)) passed++;
    else fail('<' + name + '> used but not in scope in ' + file);
  }
}

// --- 3. deep-link handoff never reaches a request line ---------------------
// (BC-18) The share target must POST, the worker must answer that POST, and
// the shell's head script must clear the address before the first <link>.
{
  const web = join(root, '..');
  const manifest = JSON.parse(readFileSync(join(web, 'manifest.webmanifest'), 'utf8'));
  const check = (ok, msg) => { if (ok) passed++; else fail(msg); };
  check(manifest.share_target && manifest.share_target.method === 'POST', 'manifest share_target must be POST');
  const sw = readFileSync(join(web, 'sw.js'), 'utf8');
  check(/method === 'POST' && url\.pathname === '\/share'/.test(sw), 'sw.js must handle POST /share');
  const html = readFileSync(join(web, 'index.html'), 'utf8');
  const cleanup = html.indexOf("sessionStorage.setItem('bc-handoff'");
  const firstLink = html.indexOf('<link');
  check(cleanup > 0 && firstLink > cleanup, 'index.html handoff script must run before the first <link>');
  check(/history\.replaceState\(null,'','\/'\)/.test(html), 'index.html handoff script must rewrite the address to /');
  check(/<meta name="referrer" content="strict-origin-when-cross-origin">/.test(html), 'index.html must set a referrer policy');
}

// --- 4. repeated geocoder failures reach the owner ------------------------
// Transport failures stay out of the location-picker response, so the boot
// health notice is the user-visible half of the server health streak.
{
  const web = join(root, '..');
  const system = readFileSync(join(root, 'app', 'system.js'), 'utf8');
  const check = (ok, msg) => { if (ok) passed++; else fail(msg); };
  check(/services\.includes\(r\.subject\) && r\.consecutiveFailures >= 3[\s\S]*down\.length === services\.length/.test(system),
    'system health must announce place search failures only after a three-failure streak, and only when every service in use is down');
  // The client keeps what Settings and the boot notice read from /config:
  // it once kept only the tile key, so the place search row never showed.
  const api = readFileSync(join(root, 'app', 'api.js'), 'utf8');
  check(/placeSearch:\s*\(data && data\.placeSearch\)/.test(api),
    'loadConfig must keep placeSearch from /config (Settings and the place search outage notice read it)');
  check(system.includes('See Settings, System.'),
    'geocoder failure notice must direct the owner to the health details');
}

// --- 5. calendar warnings lead to the decision surface --------------------
// A warning triangle used to show a help cursor but did nothing. Keep the
// sidebar affordance actionable, make touch long-press stay on that button,
// and keep paused subscriptions represented in the Review inbox.
{
  const sidebar = readFileSync(join(root, 'app', 'Sidebar.js'), 'utf8');
  const review = readFileSync(join(root, 'app', 'ReviewPage.js'), 'utf8');
  const settings = readFileSync(join(root, 'app', 'SettingsPage.js'), 'utf8');
  const check = (ok, msg) => { if (ok) passed++; else fail(msg); };
  check(/function healthBadge\(cal, onOpen\)[\s\S]*?<button[\s\S]*?onClick=\$\{\(e\) => \{ e\.stopPropagation\(\); onOpen\(\); \}\}/.test(sidebar),
    'calendar health warning must be a button that opens calendar options');
  check(/class="bc-health"[\s\S]*?onPointerDown=.*?stopPropagation[\s\S]*?onContextMenu=.*?preventDefault.*?stopPropagation/.test(sidebar),
    'calendar health warning must not trigger the phone row long-press menu');
  check(review.includes("item.kind === 'subscription'") && review.includes("manageCal: d.calendarId") && review.includes('Calendar options'),
    'paused subscriptions in Review must open their calendar options');
  check(review.includes("invite_new: 'New emailed invitation'") && review.includes('Added as a Maybe. You have not replied.'),
    'first-time emailed invitations must be visibly distinct and must not imply that adding one sent an RSVP');
  const storeSrc = readFileSync(join(root, 'app', 'store.js'), 'utf8');
  const metaFn = (storeSrc.match(/export function calendarMeta\(\)[\s\S]*?\n}/) || [''])[0];
  check(/editable:/.test(metaFn) && /provider:/.test(metaFn),
    'calendarMeta must carry editable and provider: the grids\' drags read them to allow copying and sidebar drops');
  check(review.includes("item.kind === 'invite_new'") && review.includes("'Dismissed. Nothing was added.'"),
    'dismissing a first-time emailed invitation must say that no event was added');
  check(settings.includes('result.subscriptionsPaused || result.pluginsDisabled ? loadReviewCount()'),
    'revoking a key that pauses subscriptions or turns plugins off must refresh the Review badge');
  check(settings.includes("api('/auth/change-password'") && settings.includes('window.location.reload()'),
    'changing the password must reload: the new session carries a new CSRF token and offline cache');
}

// --- 6. proposal decisions stay bound to what Review displayed -------------
// A card must disclose its resolved calendar, echo its exact revision token,
// and refresh rather than retrying silently if the proposal changed.
{
  const proposal = readFileSync(join(root, 'app', 'ProposalCard.js'), 'utf8');
  const reviewController = readFileSync(join(root, '..', '..', 'server', 'src', 'Http', 'Controllers', 'ReviewController.php'), 'utf8');
  const check = (ok, msg) => { if (ok) passed++; else fail(msg); };
  check(proposal.includes('Destination calendar') && proposal.includes('destinations.events?.[i]'),
    'proposal cards must show each resolved destination calendar');
  check(proposal.includes('{ reviewToken: p.reviewToken }') && proposal.includes("e.code === 'proposal_changed'"),
    'proposal decisions must echo the reviewed token and refresh changed cards');
  check(proposal.includes('disabled=${busy || !p.acceptAllowed}') && proposal.includes('bc-proposal-target-error'),
    'proposal cards must disable acceptance and explain an unavailable target');
  check(reviewController.includes("['reviewToken' => $p['reviewToken']]")
      && reviewController.includes("$p['acceptAllowed'] ? self::action("),
    'Review proposal actions must carry the displayed token and omit unsafe acceptance');
}

// --- 7. sign-out and system health use opaque push identities --------------
// Sign-out stops reminders at the server but deliberately keeps the browser's
// PushManager subscription so signing in can quietly restore it. Health needs
// only a hash to recognise this device; a raw endpoint is a delivery capability.
{
  const api = readFileSync(join(root, 'app', 'api.js'), 'utf8');
  const settings = readFileSync(join(root, 'app', 'SettingsPage.js'), 'utf8');
  const push = readFileSync(join(root, 'app', 'push.js'), 'utf8');
  const system = readFileSync(join(root, 'app', 'system.js'), 'utf8');
  const check = (ok, msg) => { if (ok) passed++; else fail(msg); };
  check(/function logout\(pushEndpointHash = null\)[\s\S]*?body: pushEndpointHash \? \{ pushEndpointHash \} : \{\}/.test(api),
    'logout API must send the current push endpoint hash when available');
  check(settings.includes('logout(await currentEndpointHash())'),
    'Settings sign-out must identify this browser push destination');
  check(/function currentPushEndpoint\(\)[\s\S]*?serviceWorker\.getRegistration\(\)/.test(push)
      && !/function currentPushEndpoint\(\)[\s\S]*?serviceWorker\.ready[\s\S]*?^}/m.test(push),
    'reading the current push endpoint must not hang on serviceWorker.ready');
  check(system.includes('currentEndpointHash') && system.includes('r.endpointHash === endpointHash') && !system.includes('r.endpoint === endpoint'),
    'system health must match this device by an endpoint hash, not the raw endpoint');
}

// --- 8. stored event data cannot set unbounded client loop/navigation work --
{
  const reschedule = readFileSync(join(root, 'ui', 'RescheduleMode.js'), 'utf8');
  const sheet = readFileSync(join(root, 'app', 'EventSheetBody.js'), 'utf8');
  const check = (ok, msg) => { if (ok) passed++; else fail(msg); };
  check(reschedule.includes("scope.querySelectorAll('[data-day]')") && !reschedule.includes('i <= spanDays'),
    'reschedule highlighting must walk rendered cells, not every stored event day');
  check(sheet.includes('const sourceUrl = safeWebUrl(occ.url)') && sheet.includes("window.open(sourceUrl, '_blank', 'noopener')")
      && sheet.includes('href=${sourceUrl}') && !sheet.includes("window.open(occ.url") && !sheet.includes('href=${occ.url}'),
    'event source navigation must revalidate legacy stored URLs at the click sink');
}

// --- 9. login and explicit sign-out local privacy --------------------------
{
  const login = readFileSync(join(root, 'app', 'Login.js'), 'utf8');
  const api = readFileSync(join(root, 'app', 'api.js'), 'utf8');
  const resume = readFileSync(join(root, 'app', 'resume-storage.js'), 'utf8');
  const check = (ok, msg) => { if (ok) passed++; else fail(msg); };
  check(login.includes('useState(false)') && login.includes("autocomplete=\"current-password\"")
      && login.includes("shown ? 'text' : 'password'"),
    'login password must start masked while retaining autofill and an explicit reveal');
  check(api.includes("res.status === 401") && api.includes('clearResume()')
      && /function logout[\s\S]*finally[\s\S]*clearResume\(\)/.test(api),
    '401 and explicit logout must clear saved resume context');
  check(resume.includes("['localStorage', 'sessionStorage']") && resume.includes('globalThis[name]'),
    'resume clearing must cover both installed-app and tab storage');
}

// --- 9b. context items use the hover card, not the browser's tooltip -------
// The native title tooltip showed for some context tokens and not others.
// Tokens, timeline marks, day-list rows, "+N" and holiday labels name what
// the hover card shows; a title alongside would show a second tooltip.
{
  const strip = readFileSync(join(root, 'ui', 'ContextStrip.js'), 'utf8');
  const expand = readFileSync(join(root, 'ui', 'DayExpand.js'), 'utf8');
  const card = readFileSync(join(root, 'ui', 'HoverCard.js'), 'utf8');
  const check = (ok, msg) => { if (ok) passed++; else fail(msg); };
  check(!/\btitle=\$\{(contextTitle|text|overflowTitles)/.test(strip) && !/ctxrow"\s*title=/.test(expand),
    'context items must not carry a native title tooltip');
  check((strip.match(/data-ctx-instance=/g) || []).length >= 2 && (strip.match(/data-hovertext=/g) || []).length >= 3
      && expand.includes('data-ctx-instance='),
    'context tokens, marks, "+N", day labels and day-list rows must feed the hover card');
  check(card.includes('[data-ctx-instance]') && card.includes('[data-hovertext]'),
    'the hover card must pick up context items');
}

// --- 10a. the shell document's inline scripts parse --------------------------
// They run before any module (theme, deep-link handoff, the start record and
// its load-failure message); a syntax error there is silent and total.
{
  const doc = readFileSync(join(root, '..', 'index.html'), 'utf8');
  for (const [i, m] of [...doc.matchAll(/<script>([\s\S]*?)<\/script>/g)].entries()) {
    try { new Function(m[1]); passed++; } catch (e) { fail('index.html inline script ' + i + ': ' + e.message); }
  }
}

// --- 10. the offline cache holds every module the app starts with ---------
// The server lists the app's static import graph (server/src/Http/AppShell.php)
// for the service worker to cache and the page to preload. A module it misses
// is fetched from the network on every start, so a stalled download on a weak
// connection hangs the app on a white screen. Its parser once missed imports
// written across lines. Compare it with V8's own reading of the same files.
{
  const webRoot = join(root, '..');
  const want = new Set();
  const queue = ['src/app/main.js'];
  while (queue.length) {
    const rel = queue.shift();
    if (want.has(rel)) continue;
    want.add(rel);
    const mod = new vm.SourceTextModule(readFileSync(join(webRoot, rel), 'utf8'), { identifier: rel });
    for (const spec of mod.dependencySpecifiers) {
      if (spec.startsWith('.')) queue.push(join(dirname(rel), spec).split('\\').join('/'));
    }
  }
  const php = spawnSync('php', ['-r', 'require $argv[1]; echo json_encode((new BetterCal\\Http\\AppShell($argv[2]))->graph());',
    join(webRoot, '..', 'server', 'src', 'bootstrap.php'), webRoot], { encoding: 'utf8' });
  if (php.error && php.error.code === 'ENOENT') {
    console.log('SKIP: php not found, so the offline-cache module list was not compared');
  } else {
    let have = null;
    try { have = new Set(JSON.parse(php.stdout)); } catch { fail('AppShell graph did not return JSON: ' + (php.stderr || php.stdout).slice(0, 300)); }
    if (have) {
      const missing = [...want].filter((m) => !have.has(m));
      const extra = [...have].filter((m) => !want.has(m));
      if (missing.length || extra.length) {
        fail('offline cache module list differs from the real import graph: missing ' + JSON.stringify(missing) + ', extra ' + JSON.stringify(extra));
      } else {
        passed++;
      }
    }
  }
}

// --- 11. dark mode: colours come from tokens with a dark twin (#212) -------
// A colour written straight into a rule stays the same in dark, which is how
// light-only greys and hues kept turning up on dark surfaces. Colours live in
// the token blocks at the top of app.css (:root, and its two dark blocks); a
// literal anywhere else fails here unless it is listed below, each one kept
// on purpose with a comment beside it in the sheet saying why. Every light
// token that holds a colour needs a value in both dark blocks, unless it is
// one that is the same on either ground.
{
  const css = readFileSync(join(root, '..', 'styles', 'app.css'), 'utf8')
    .replace(/\/\*[\s\S]*?\*\//g, (m) => m.replace(/[^\n]/g, ' '));
  const check = (ok, msg) => { if (ok) passed++; else fail(msg); };
  const COLOR = /#[0-9a-fA-F]{3,8}\b|rgba?\(|hsla?\(|(?<![\w-])(white|black)(?![\w-])/;
  // Kept literals: white text or a white ring on a fill that does not change
  // with the theme, a dark glass pill over map tiles, and shadows whose
  // black reads on either ground. Matched as selector plus declaration.
  const KEPT = new Set([
    '.bc-cell.is-holiday::before { background: var(--bc-holiday, #4f9d69) }',
    '.bc-tg-vday-head.is-holiday { box-shadow: inset 0 var(--week-line-w) 0 var(--bc-holiday, #4f9d69) }',
    '.bc-tg-head-day.is-holiday { background-image: linear-gradient(var(--bc-holiday, #4f9d69), var(--bc-holiday, #4f9d69)) }',
    '.bc-map-cover span { background: rgba(20, 26, 40, 0.55) }',
    '.bc-map-cover span { color: #fff }',
    ':is(.bc-bar, .bc-block).is-highlighted .bc-chip-title { text-decoration-color: color-mix(in srgb, var(--hl, var(--accent)) 72%, white) }',
    '.bc-chip.is-anim-shimmer, .bc-bar.is-anim-shimmer, .bc-band.is-anim-shimmer { background-image: linear-gradient(90deg, transparent 20%, rgba(255, 255, 255, 0.22) 50%, transparent 80%) }',
    '.bc-evpanel { box-shadow: -10px 0 30px rgba(20, 24, 34, 0.08) }',
    '.bc-tr-pin span { border: 2px solid #fff }',
    '.bc-tr-pin span { box-shadow: 0 1px 4px rgba(0, 0, 0, 0.35) }',
  ]);
  const SAME_BOTH = new Set(['--accent-fg', '--on-solid']);
  const TOKEN_SEL = new Map([[':root', 'light'], [':root:not([data-theme="light"])', 'os'], [':root[data-theme="dark"]', 'pinned']]);
  const blocks = { light: new Map(), os: new Map(), pinned: new Map() };
  const stray = [];
  // Walk innermost rules: a selector, then declarations up to its close.
  for (const m of css.matchAll(/([^{}]+)\{([^{}]*)\}/g)) {
    const sel = m[1].trim().replace(/\s+/g, ' ');
    const tok = TOKEN_SEL.get(sel);
    for (const raw of m[2].split(';')) {
      const decl = raw.trim().replace(/\s+/g, ' ');
      if (!decl) continue;
      if (tok) {
        const at = decl.indexOf(':');
        blocks[tok].set(decl.slice(0, at).trim(), decl.slice(at + 1).trim());
        continue;
      }
      const key = sel + ' { ' + decl + ' }';
      if (COLOR.test(decl) && !KEPT.has(key)) stray.push(key);
    }
  }
  check(stray.length === 0, 'colour literals outside the token blocks (make a token with a dark twin, or keep it with a reason): ' + stray.join(' | '));
  const needTwin = [...blocks.light].filter(([k, v]) => COLOR.test(v) && !SAME_BOTH.has(k)).map(([k]) => k);
  const missing = needTwin.filter((k) => !blocks.os.has(k) || !blocks.pinned.has(k));
  check(needTwin.length > 20 && missing.length === 0, 'light colour tokens without a value in both dark blocks: ' + missing.join(', '));
  const osKeys = [...blocks.os.keys()].sort().join();
  check(osKeys === [...blocks.pinned.keys()].sort().join() && [...blocks.os].every(([k, v]) => blocks.pinned.get(k) === v),
    'the OS dark block and the pinned dark block must define the same tokens with the same values');
}

// --- Google access, detect and inform (docs/design/google-access-detect-and-inform.md) ---
// The two Review kinds have a label, an icon and a toast that says a dismiss changes nothing, and the
// settings line says, per level Google last stated, what the calendar is here and what changes it.
{
  const check = (ok, msg) => { if (ok) passed++; else fail(msg); };
  const review = readFileSync(join(root, 'app', 'ReviewPage.js'), 'utf8');
  for (const kind of ['google_read_only', 'google_not_shown']) {
    check(new RegExp(`KIND_LABEL = \\{[^}]*${kind}: '`).test(review) && new RegExp(`KIND_ICON = \\{[^}]*${kind}: '`).test(review),
      `Review must label and draw the ${kind} notice`);
    check(review.includes(`item.kind === '${kind}'`), `dismissing a ${kind} notice must say what the dismiss does`);
  }
  check(review.includes("item.kind === 'subscription' && action.name === 'dismiss'") && review.includes('The feed stays paused'),
    'dismissing a paused feed\'s notice must say the feed stays paused (a dismiss decides nothing)');
  // A half-done change: the event's details say so whether or not its Review item was dismissed, with the way back.
  const sheet = readFileSync(join(root, 'app', 'EventSheetBody.js'), 'utf8');
  const wordsSrc = (sheet.match(/export function halfDoneWords\(half, fmtDay\) \{[\s\S]*?\n\}/) || [''])[0];
  const words = wordsSrc ? vm.runInNewContext(wordsSrc.replace('export function', 'function') + '\nhalfDoneWords') : null;
  check(typeof words === 'function', 'EventSheetBody must compose the half-done line in halfDoneWords');
  if (typeof words === 'function') {
    const day = () => 'Thu 12 Mar';
    const ok = words({ stoppedAt: '2027-03-12T10:00:00Z', unrecoverable: null, open: false }, day);
    check(ok.includes('has been waiting to be finished since Thu 12 Mar') && ok.includes("isn't updating from Google") && ok.includes('finished or put back'),
      'the half-done line says what is waiting, that the event is not updating, and the way out: ' + ok);
    const stuck = words({ stoppedAt: '2027-03-12T10:00:00Z', unrecoverable: 'Sample reason the item gives.', open: true }, day);
    check(stuck.endsWith('Sample reason the item gives.'), "when neither Finish nor Put back can run, the line ends with the item's own sentence");
    check(words(null, day) === null, 'no half-done change, no line');
    const joined = words({ stoppedAt: '2027-03-12T10:00:00Z', unrecoverable: "This change is waiting to be finished, and Google no longer shows 'Sample' to this account, so it can't be finished or put back.", open: true }, day);
    check(joined.split('waiting to be finished').length === 2 && joined.includes('since Thu 12 Mar, and Google no longer shows'), 'the line says "waiting to be finished" once when the item\'s sentence is joined to it: ' + joined);
    check(!/pending|master|sync/i.test(ok), 'the half-done line has no jargon');
  }
  check(sheet.includes('${occ.halfDone && html`<${HalfDoneLine} half=${occ.halfDone} />`}'),
    "the half-done line shows on the event's details whenever a change holds it, dismissed or not");
  check(sheet.includes("'/review/notices/' + half.noticeId + '/reopen'") && sheet.includes("route: 'review'"),
    "the half-done line's control reopens a dismissed item and goes to Review");
  const css = readFileSync(join(root, '..', 'styles', 'app.css'), 'utf8');
  check(['bc-es-half', 'bc-es-halfbtn'].every((c) => new RegExp('\\.' + c + '[\\s.{>]').test(css)) && sheet.includes('bc-es-half') && sheet.includes('bc-es-halfbtn'),
    "the half-done line's classes have their rules, and the rules their elements");
  check(review.includes("item.kind === 'google_half' && action.name === 'dismiss'"), 'dismissing a half-done change must say it stays half done');
  check(review.includes('The calendar stays read-only here until Google Calendar allows changes again.'),
    'dismissing an access notice must say the calendar stays read-only (a dismiss acknowledges, it changes nothing)');
  const settingsSrc = readFileSync(join(root, 'app', 'CalendarSettings.js'), 'utf8');
  const fn = (settingsSrc.match(/export function googleReadOnlyLine\(role\) \{[\s\S]*?\n\}/) || [''])[0];
  const line = fn ? vm.runInNewContext(fn.replace('export function', 'function') + '\ngoogleReadOnlyLine') : null;
  check(typeof line === 'function', 'CalendarSettings must compose the read-only line in googleReadOnlyLine(role)');
  if (typeof line === 'function') {
    check(line('reader').startsWith('View only in Google Calendar') && line('freeBusyReader').includes('only busy times') && line('freeBusyReader').includes('don\'t update')
      && line('none').includes('no longer shows it to this account') && line('none').includes('keep it as a calendar of your own'),
      'the read-only line must name view only, busy times only (events not updating) and not shown apart');
    check(['reader', 'freeBusyReader', 'none'].every((r) => !/—/.test(line(r))), 'the read-only line has no em-dash');
  }
  check(settingsSrc.includes('googleReadOnlyLine(cal.googleAccessRole)'), 'the settings panel must use the line for a Google calendar it can\'t change');
  if (typeof line === 'function') {
    check(line(null).includes("hasn't said yet") && line(null).includes('next check'), 'a level not known yet is said as that, not as view only');
  }
  // Check again: the person can always ask Google (rule A of the access read).
  const checkSrc = (settingsSrc.match(/export function accessCheckWords\(role, was\) \{[\s\S]*?\n\}/) || [''])[0];
  const said = checkSrc ? vm.runInNewContext(checkSrc.replace('export function', 'function') + '\naccessCheckWords') : null;
  check(typeof said === 'function' && said('writer', 'reader').includes('changes work here') && said('reader', 'reader').startsWith('Still view only') && said('freeBusyReader', 'freeBusyReader').includes('still shows')
      && said('freeBusyReader', 'reader').includes('now shows') && !said('freeBusyReader', 'reader').includes('still') && said('none', 'none').includes("doesn't show"),
    'Check again says what Google answered in plain words, "still" only when the level did not move');
  check(settingsSrc.includes("'/calendars/' + calendarId + '/check-access'") && settingsSrc.includes('bc-calset-check') && /\.bc-calset-check[\s{]/.test(css),
    'the settings line of a Google calendar it can\'t change offers Check again, with its rule');
  check(review.includes("action.name === 'check'") && review.includes('accessCheckWords(res && res.googleAccessRole, d && d.access)'),
    'Check again on the Review notice says what Google answered');
}

console.log('');
console.log(passed + ' checks passed, ' + failed + ' failed (' + files.length + ' modules)');
if (failed > 0) process.exit(1);
