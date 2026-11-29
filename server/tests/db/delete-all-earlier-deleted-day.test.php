<?php

declare(strict_types=1);

// #241 item 1b: a delete of all events of a repeating event reaches the rows it snapshots and no others. A repeating
// event with an edited day whose row was deleted earlier (soft-deleted, with an undo entry of its own, as a CalDAV
// client's removal records one): deleting all events must not stamp that row again, the delete's entry must hold the
// same rows before and after, its undo must leave the earlier-deleted row as it was, and the undo of the earlier
// removal must still bring the day back. Before the fix the delete stamped every row naming the series, so its after
// held a row its before did not, and its undo removed that row for good.
//
// Expectations are stated here: the daily series of five from 4 January 2027, its 6 January renamed, the stamp
// '2026-12-01 09:00:00' written by this file. Rows are read by SQL. Invented data.

use BetterCal\Infra\Db;

return static function (Db $db): void {
    scenario('delete all, then undo, over a day deleted earlier: the earlier removal is untouched and its own undo works', function () use ($db): void {
        $u = freshUser($db);
        $d = domains($db);
        $cal = (int) $d->calendars->create($u, ['name' => 'Sample classes'])['id'];
        $id = (int) $d->events->create($u, eventAt($cal, 'Sample class', '2027-01-04', ['rrule' => 'FREQ=DAILY;COUNT=5']))['eventId'];
        $d->events->patch($u, $id, ['scope' => 'this', 'instanceStart' => '2027-01-06T18:00:00+00:00', 'title' => 'Sample class, in the hall']);
        $day = $db->one('SELECT * FROM events WHERE recurrence_parent_id = ? AND deleted_at IS NULL', [$id]);
        check('the edited day has a row of its own', $day !== null);
        $dayId = (int) $day['id'];

        // The day's row removed earlier, by a write that soft-deletes it and records the row before and after.
        $stamp = '2026-12-01 09:00:00';
        $d->undo->write($u, function () use ($db, $d, $u, $day, $dayId, $stamp): void {
            $db->run('UPDATE events SET deleted_at = ? WHERE id = ?', [$stamp, $dayId]);
            $d->undo->record($u, 'event', $dayId, 'delete', ['events' => [$day]], ['events' => [$db->one('SELECT * FROM events WHERE id = ?', [$dayId])]]);
        });
        $dayEntry = lastEntry($db, $u);

        $d->events->deleteEvent($u, $id, 'all', null);
        $allEntry = lastEntry($db, $u);
        check('the delete recorded an entry of its own', $allEntry > $dayEntry);
        checkEq('the delete does not stamp the earlier-deleted day again', $stamp, $db->scalar('SELECT deleted_at FROM events WHERE id = ?', [$dayId]));
        check('the series is deleted', $db->scalar('SELECT deleted_at FROM events WHERE id = ?', [$id]) !== null);
        $entry = $db->one('SELECT before_json, after_json FROM mutations WHERE id = ?', [$allEntry]);
        $idsOf = static function (?string $json): array {
            $ids = array_map(static fn(array $r): int => (int) $r['id'], json_decode((string) $json, true)['tables']['events'] ?? []);
            sort($ids);
            return $ids;
        };
        checkEq('the entry holds the series alone, before and after', [[$id], [$id]], [$idsOf($entry['before_json']), $idsOf($entry['after_json'])]);

        $d->undo->undoById($u, $allEntry);
        checkEq('the undo brings the series back', null, $db->scalar('SELECT deleted_at FROM events WHERE id = ?', [$id]));
        checkEq('and leaves the earlier-deleted day as it was: still there, still deleted at its own time', [1, $stamp],
            [(int) $db->scalar('SELECT COUNT(*) FROM events WHERE id = ?', [$dayId]), $db->scalar('SELECT deleted_at FROM events WHERE id = ?', [$dayId])]);

        $error = refusal(fn() => $d->undo->undoById($u, $dayEntry));
        checkEq('the earlier removal can still be undone', null, $error);
        checkEq('and the day is back with its own title', ['Sample class, in the hall', null],
            array_values($db->one('SELECT title, deleted_at FROM events WHERE id = ?', [$dayId]) ?? ['gone', 'gone']));
    });
};
