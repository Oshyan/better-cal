// Undoing a plugin run says what was left (#250 item 13): the answer counts
// the changes undone and skipped and lists the ones refused, and the notice
// says so in a sentence instead of "Run undone" whatever happened. The
// sentences are written out here. Run: node web/tests/plugin-undo-words.mjs
// (smoke.mjs imports it). Invented reasons only.

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fakeDom } from './fakedom.mjs';

const dom = fakeDom();
dom.install();
const { runUndoWords } = await import('../src/app/PluginsPage.js');
dom.restore();

let checks = 0;
const same = (a, b, msg) => { assert.equal(a, b, msg); checks++; };
const why = (message) => ({ id: 1, code: 'undo_conflict', message });

same(runUndoWords({ undone: 4, skipped: 0, refused: [] }), 'Run undone', 'everything undone');
same(runUndoWords({ undone: 3, skipped: 2, refused: [] }), "Undid 3 changes of this run. 2 changes were already undone or can't be undone.", 'some had nothing to undo');
same(runUndoWords({ undone: 1, skipped: 1, refused: [] }), "Undid 1 change of this run. 1 change was already undone or can't be undone.", 'one of each, in the singular');
same(runUndoWords({ undone: 2, skipped: 0, refused: [why('A trip cannot hold another trip.')] }),
  'Undid 2 changes of this run. 1 change was kept as it is: A trip cannot hold another trip.', 'one kept, with its reason');
same(runUndoWords({ undone: 0, skipped: 0, refused: [why('Sample reason one'), why('Sample reason two')] }),
  'Nothing in this run was undone. 2 changes were kept as they are; the first: Sample reason one.', 'none undone, two kept, the first reason given');
same(runUndoWords({ undone: 0, skipped: 3, refused: [] }), "Nothing in this run was undone. 3 changes were already undone or can't be undone.", 'nothing left to undo');

// The button toasts these words, not a fixed one.
const page = readFileSync(new URL('../src/app/PluginsPage.js', import.meta.url), 'utf8');
assert.ok(!/'Run undone',\s*\)/.test(page) && /toast\(runUndoWords\(r\)/.test(page), 'Undo this run says what its answer holds');
checks++;
console.log(`Undoing a plugin run: ${checks} checks`);
