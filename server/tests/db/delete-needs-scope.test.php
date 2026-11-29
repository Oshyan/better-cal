<?php

declare(strict_types=1);

// The owner's decision F (#296 item 11): a delete of a repeating event sent with no scope is refused, as an edit with
// no scope already is, instead of deleting every event of it. Expected from the API contract's lines for DELETE and
// PATCH /events/:id: 400 with the same words for both, nothing deleted; `this`, `following` and `all` each taken; an
// event that does not repeat needs no scope; an edited day's own row with no scope deletes that day alone.
// The series is daily, five days from 4 January 2027 at 18:00 UTC. Rows are read by SQL. Invented data.

use BetterCal\Http\HttpError;
use BetterCal\Infra\Db;

return static function (Db $db): void {
    scenario('a delete of a repeating event names its scope; none is refused and deletes nothing', function () use ($db): void {
        $u = freshUser($db);
        $d = domains($db);
        $cal = (int) $d->calendars->create($u, ['name' => 'Sample classes'])['id'];
        $make = static fn(string $title): int => (int) $d->events->create($u, eventAt($cal, $title, '2027-01-04', ['rrule' => 'FREQ=DAILY;COUNT=5']))['eventId'];
        $refused = static function (callable $fn): ?array {
            try {
                $fn();
                return null;
            } catch (HttpError $e) {
                return [$e->status, $e->getMessage()];
            }
        };
        $live = static fn(int $id): bool => $db->scalar('SELECT 1 FROM events WHERE id = ? AND deleted_at IS NULL', [$id]) !== null;
        $skips = static fn(int $id): int => count(json_decode((string) ($db->scalar('SELECT exdates_json FROM events WHERE id = ?', [$id]) ?? '[]'), true) ?: []);

        $series = $make('Sample class');
        $entry = lastEntry($db, $u);
        $byDelete = $refused(fn() => $d->events->deleteEvent($u, $series, null, null));
        $byEdit = $refused(fn() => $d->events->patch($u, $series, ['title' => 'Sample class, renamed']));
        checkEq('a delete with no scope is a 400', 400, $byDelete[0] ?? null);
        checkEq('in the words an edit with no scope is refused in', $byEdit, $byDelete);
        checkEq('the series is still there, with every day and no new Activity entry', [true, 0, $entry], [$live($series), $skips($series), lastEntry($db, $u)]);
        checkEq('a scope that is not one is refused too', 400, $refused(fn() => $d->events->deleteEvent($u, $series, 'everything', null))[0] ?? null);

        $d->events->deleteEvent($u, $series, 'this', '2027-01-05T18:00:00+00:00');
        checkEq('scope this deletes that day alone', [true, 1], [$live($series), $skips($series)]);
        plannedDelete($d->events, $u, $series, '2027-01-07T18:00:00+00:00');
        $from = new DateTimeImmutable('2027-01-01 00:00:00', new DateTimeZone('UTC'));
        $shown = array_map(static fn(array $o): string => substr((string) $o['start'], 0, 10), $d->events->window($u, $from, $from->modify('+1 month'), [$cal], null, true));
        sort($shown);
        checkEq('scope following ends the series before that day: the 4th and the 6th are left', ['2027-01-04', '2027-01-06'], $shown);
        $d->events->deleteEvent($u, $series, 'all', null);
        checkEq('scope all deletes the series', false, $live($series));

        $single = (int) $d->events->create($u, eventAt($cal, 'Sample visit', '2027-02-01'))['eventId'];
        $d->events->deleteEvent($u, $single, null, null);
        checkEq('an event that does not repeat is deleted with no scope', false, $live($single));

        $other = $make('Sample practice');
        $d->events->patch($u, $other, ['scope' => 'this', 'instanceStart' => '2027-01-06T18:00:00+00:00', 'title' => 'Sample practice, in the hall']);
        $day = (int) $db->scalar('SELECT id FROM events WHERE recurrence_parent_id = ? AND deleted_at IS NULL', [$other]);
        $d->events->deleteEvent($u, $day, null, null);
        checkEq('an edited day\'s own row with no scope deletes that day alone', [true, 1, null], [$live($other), $skips($other), $db->scalar('SELECT id FROM events WHERE id = ?', [$day])]);
    });
};
