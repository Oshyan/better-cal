// Which reads the service worker may answer from its cache (#297). An
// answer from the cache is older than anything held, so the rule is that it
// only fills what nothing holds and is asked for again (fillWindow, for the
// events window). This pins where that rule has to be checked: the worker's
// own allowlist (cacheableApiPath in web/sw.js) run on sample addresses.
// An event's own record (GET /events/:id/occurrence, ensureFullOccurrence)
// is outside it, so its answer always comes from the server: a refetch
// after a save can't be answered with the copy from before it. A read added
// to the allowlist fails here until its reader is checked against the rule
// (docs/design/decisions.md, the entry for #297's sibling reads) and added
// below. Run: node web/tests/cache-readers.mjs (smoke.mjs imports it).

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

let checks = 0;
const eq = (a, b, msg) => { assert.deepEqual(a, b, msg); checks++; };

const sw = readFileSync(new URL('../sw.js', import.meta.url), 'utf8');
const at = sw.indexOf('function cacheableApiPath(');
assert.ok(at >= 0, 'sw.js has cacheableApiPath');
const cacheable = runInNewContext(sw.slice(at, sw.indexOf('\n}\n', at) + 2) + '\ncacheableApiPath', { URL });
const may = (path) => cacheable({ url: 'https://calendar.example.test/api/v1' + path });

eq(may('/events/42/occurrence'), false, 'an event\'s own record is never answered from the cache');
eq(may('/events/42/links'), false, 'nor a trip\'s events');

// Every read the client makes that the worker may answer from its cache,
// and nothing else of these. Each one's reader, read on 2026-11-29:
const known = {
  '/events': 'fills only (fetchRange, fillWindow)',
  '/me': 'taken as current: settings adopted (reported)',
  '/calendars': 'taken as current (reported)',
  '/people': 'taken as current (reported)',
  '/views': 'taken as current (reported)',
  '/review/count': 'taken as current: a count (reported)',
  '/system/health': 'taken as current: shown only (reported)',
  '/updates': 'taken as current: shown only (reported)',
  '/config': 'taken as current: public settings (reported)',
  '/search': 'nothing held to replace: results shown for the query',
};
const candidates = [
  ...Object.keys(known), '/events/42/occurrence', '/events/42/links', '/settings', '/plugins', '/plugins/ranges',
  '/review', '/activity', '/changes/cursor', '/changes', '/trips', '/filters', '/outfeeds', '/health', '/badge',
];
eq(candidates.filter(may).sort(), Object.keys(known).sort(), 'the reads the worker may answer from its cache are the ones listed with their readers');

console.log(`Cache readers: ${checks} checks (an event's own record is never a cached answer; the cached reads are the listed ones)`);
