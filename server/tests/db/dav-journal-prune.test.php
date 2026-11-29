<?php

declare(strict_types=1);

// The CalDAV change journal drops rows a newer row of the same object
// supersedes (ChangeLog::pruneSuperseded, #286): what a syncing client is
// told for every token stays what it was. The journal is written as the
// app writes it (ChangeLog::record and recordMany, in a transaction), from
// a fixed random sequence of additions, edits and deletions over two
// calendars sharing object names, with objects deleted and made again and a
// row stored the way names were stored before they were made path-safe.
// Before the prune, the answer of a sync from every token from 0 to one
// past the calendar's current token is recorded; after it, each must be
// the same. RFC 6578 gives the order of the changed objects in an answer
// no meaning, so each list is compared as a set. Events, calendars and
// their tokens are not touched.

use BetterCal\Dav\CalendarBackend;
use BetterCal\Dav\ChangeLog;
use BetterCal\Infra\Db;

return static function (Db $db): void {
    $u = freshUser($db);
    $d = domains($db);
    $home = (int) BetterCal\Domain\Settings::defaultCalendarId($db, $u);
    $away = (int) $d->calendars->create($u, ['name' => 'Sample second'])['id'];
    // One event so the first sync (no token) has something to list.
    $d->events->create($u, eventAt($home, 'Sample standing item', '2027-05-04'));
    $calendars = [$home, $away];
    $backend = new CalendarBackend($db, new BetterCal\Domain\Undo($db));

    mt_srand(4242);
    $ops = [ChangeLog::OP_ADD, ChangeLog::OP_MODIFY, ChangeLog::OP_DELETE];
    for ($i = 0; $i < 160; $i++) {
        $calendar = $calendars[mt_rand(0, 1)];
        $uid = 'journal-sample-' . mt_rand(0, 14);
        $op = $ops[mt_rand(0, 2)];
        $db->tx(static fn() => ChangeLog::record($db, $calendar, $uid, $op));
        if ($i % 40 === 20) {
            $db->tx(static fn() => ChangeLog::recordMany($db, $calendar, ['journal-sample-1', 'journal-sample-2', 'journal-bulk-' . $i], ChangeLog::OP_MODIFY));
        }
    }
    // A name stored raw, as before names were path-safe, older and newer than its object's safe rows.
    $token = static fn(int $c): int => (int) $db->scalar('SELECT synctoken FROM calendars WHERE id = ?', [$c]);
    $db->tx(static function () use ($db, $home, $token): void {
        $db->insert('dav_changes', ['calendar_id' => $home, 'uri' => 'journal/raw.ics', 'operation' => ChangeLog::OP_ADD, 'synctoken' => $token($home)]);
        $db->run('UPDATE calendars SET synctoken = synctoken + 1 WHERE id = ?', [$home]);
        ChangeLog::record($db, $home, 'journal/raw', ChangeLog::OP_MODIFY);
        $db->insert('dav_changes', ['calendar_id' => $home, 'uri' => 'journal/raw.ics', 'operation' => ChangeLog::OP_DELETE, 'synctoken' => $token($home)]);
        $db->run('UPDATE calendars SET synctoken = synctoken + 1 WHERE id = ?', [$home]);
    });

    $told = static function () use ($backend, $calendars, $token): array {
        $out = [];
        foreach ($calendars as $c) {
            foreach ([null, ...range(0, $token($c) + 1)] as $since) {
                $answer = $backend->getChangesForCalendar($c, $since === null ? null : (string) $since, 1);
                if ($answer !== null) {
                    foreach (['added', 'modified', 'deleted'] as $k) {
                        sort($answer[$k]);
                    }
                }
                $out["$c@" . ($since ?? 'none')] = $answer;
            }
        }
        return $out;
    };
    $untouched = static fn(): array => [
        $db->all('SELECT id, synctoken FROM calendars WHERE user_id = ? ORDER BY id', [$u]),
        $db->all('SELECT id, updated_at, deleted_at FROM events WHERE user_id = ? ORDER BY id', [$u]),
    ];
    $objects = static fn(): int => (int) $db->scalar('SELECT COUNT(*) FROM (SELECT DISTINCT calendar_id, uri FROM dav_changes WHERE calendar_id IN (?, ?)) o', $calendars);
    $rows = static fn(): int => (int) $db->scalar('SELECT COUNT(*) FROM dav_changes WHERE calendar_id IN (?, ?)', $calendars);

    scenario('dav journal prune: every token is told the same after', function () use ($db, $told, $untouched, $objects, $rows): void {
        $before = $told();
        $was = $untouched();
        $rowsBefore = $rows();
        $gone = ChangeLog::pruneSuperseded($db);
        checkEq('dav journal prune: what remains is one row per calendar and object name', $objects(), $rows());
        checkEq('dav journal prune: it says how many went', $rowsBefore - $rows(), $gone);
        check('dav journal prune: rows went (' . $rowsBefore . ' to ' . $rows() . ')', $gone > 100);
        $after = $told();
        $differ = array_keys(array_filter($before, static fn($answer, string $at): bool => $answer !== $after[$at], ARRAY_FILTER_USE_BOTH));
        checkEq('dav journal prune: a sync from every token, and the first sync, is told the same objects in the same lists (' . count($before) . ' answers)', [], $differ);
        checkEq('dav journal prune: calendars, their tokens and events are as they were', $was, $untouched());
        checkEq('dav journal prune: a second pass finds nothing', 0, ChangeLog::pruneSuperseded($db));
    });

    scenario('dav journal prune: a run is bounded', function () use ($db, $home, $rows): void {
        $db->tx(static function () use ($db, $home): void {
            for ($i = 0; $i < 7; $i++) {
                ChangeLog::record($db, $home, 'journal-bounded', ChangeLog::OP_MODIFY);
            }
        });
        $was = $rows();
        checkEq('dav journal prune: one read of two rows drops two of the six superseded', [2, $was - 2], [ChangeLog::pruneSuperseded($db, 2, 1), $rows()]);
        checkEq('dav journal prune: the next runs drop the rest, the newest kept', [4, 1], [ChangeLog::pruneSuperseded($db, 2, 5),
            (int) $db->scalar("SELECT COUNT(*) FROM dav_changes WHERE uri = 'journal-bounded.ics'")]);
    });
};
