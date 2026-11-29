<?php

declare(strict_types=1);

// Migration 064 over rows made by the version before it (the last commit on
// the library's expander), through that version's own domain methods: the
// keys it wrote, moved onto the app's own expander. Since 1.5.10 it moves
// the live rows only: the journal entries it once rewrote are all in format
// 1, which migration 077 makes log only in the same update. A weekday list at 02:30 in Los Angeles kept
// the spring gap's 03:30 from 15 Mar 2027 on (10:30Z; 09:30Z now), and a
// yearly 02:30 in Berlin read 31 Oct 2027's repeated clock at its second
// instant (01:30Z; 00:30Z now).
// Each block is a scenario(), with an account of its own: a throw fails
// that block, and the next still runs. Each run of the migration counts
// what is left to move in the whole database, so a block cut off before
// its own run leaves rows the next block's run moves too, and that block's
// counts fail with it.

use BetterCal\Infra\Db;
use BetterCal\Support\Time;

return static function (Db $db): void {
    $migrate = require dirname(__DIR__, 2) . '/migrations/064_series_keys_one_expander.php';
    $source = oldSource('bed10fe');
    try {
        $la = static fn(string $name, string $title, string $rrule): array => ['series' => $name, 'title' => $title, 'start' => '2027-03-01T02:30:00-08:00',
            'end' => '2027-03-01T03:30:00-08:00', 'tzid' => 'America/Los_Angeles', 'rrule' => $rrule];
        $row = static fn(int $id): array => array_values($db->one('SELECT recurrence_instance_utc, start_utc FROM events WHERE id = ?', [$id]) ?? []);
        $editedOf = static fn(int $master): array => array_map(static fn(array $r): array => [$r['recurrence_instance_utc'], $r['start_utc'], $r['title']],
            $db->all('SELECT recurrence_instance_utc, start_utc, title FROM events WHERE recurrence_parent_id = ? ORDER BY recurrence_instance_utc', [$master]));
        $skipsOf = static fn(int $master): array => json_decode((string) $db->scalar('SELECT exdates_json FROM events WHERE id = ?', [$master]), true) ?? [];
        // What the calendar shows of a series over [from, to): each occurrence's start and title.
        $shown = static function (int $master, string $from, string $to) use ($db): array {
            return array_map(static fn(array $o): array => [Time::toDb(new \DateTimeImmutable($o['start'])), $o['title']], array_values(array_filter(
                domains($db)->events->window((int) $db->scalar('SELECT user_id FROM events WHERE id = ?', [$master]), Time::fromDb($from), Time::fromDb($to), null, null, false),
                static fn(array $o): bool => (int) $o['eventId'] === $master || (int) ($o['seriesId'] ?? 0) === $master)));
        };

        // A run cut off after its first series, and run again: what moved
        // isn't moved twice, the rest is.
        scenario('migration 064: a run cut off, and run again', function () use ($db, $migrate, $source, $la, $row, $editedOf, $skipsOf, $shown): void {
            $old = oldVersion($source, [
                $la('first', 'Sample first', 'FREQ=DAILY;BYDAY=MO,WE,FR'),
                ['edit' => 'first', 'at' => '2027-03-17T10:30:00Z', 'fields' => ['title' => 'Sample first, edited']],
                $la('second', 'Sample second', 'FREQ=DAILY;BYDAY=MO,WE,FR'),
                ['skip' => 'second', 'at' => '2027-03-19T10:30:00Z'],
            ]);
            check('migration 064 tests: the rows are made by the older version\'s code', str_starts_with($old['from'], $source . '/'), $old['from']);
            [$first, $second] = [$old['series']['first'], $old['series']['second']];
            $firstEdit = (int) $db->scalar('SELECT id FROM events WHERE recurrence_parent_id = ?', [$first]);
            checkEq('migration 064: the older version keyed the days after the gap at 03:30', [['2027-03-17 10:30:00', '2027-03-17 10:30:00'], ['2027-03-19 10:30:00']],
                [$row($firstEdit), $skipsOf($second)]);
            $committed = [];
            try {
                $migrate($db, false, static function (int $id) use (&$committed): void {
                    $committed[] = $id;
                    throw new \RuntimeException('cut off');
                });
            } catch (\RuntimeException) {
            }
            checkEq('migration 064: cut off after its first series, that one has moved and the next has not', [[$first], ['2027-03-17 09:30:00', '2027-03-17 09:30:00'], ['2027-03-19 10:30:00']],
                [$committed, $row($firstEdit), $skipsOf($second)]);
            $migrate($db);
            checkEq('migration 064: run again, the rest moves and what moved stays where it went', [['2027-03-17 09:30:00', '2027-03-17 09:30:00'], ['2027-03-19 09:30:00']],
                [$row($firstEdit), $skipsOf($second)]);
        });

        // F1: a series' last occurrence, by COUNT and by UNTIL, edited and
        // skipped; its first, edited, is an occurrence of both readings.
        scenario("migration 064: a series' last occurrence", function () use ($db, $migrate, $source, $la, $row, $editedOf, $skipsOf, $shown): void {
            $old = oldVersion($source, [
                $la('countEdited', 'Sample count, edited last', 'FREQ=DAILY;BYDAY=MO,WE,FR;COUNT=9'),
                ['edit' => 'countEdited', 'at' => '2027-03-19T10:30:00Z', 'fields' => ['title' => 'Sample last day']],
                ['edit' => 'countEdited', 'at' => '2027-03-01T10:30:00Z', 'fields' => ['title' => 'Sample first day']],
                $la('countSkipped', 'Sample count, skipped last', 'FREQ=DAILY;BYDAY=MO,WE,FR;COUNT=9'),
                ['skip' => 'countSkipped', 'at' => '2027-03-19T10:30:00Z'],
                $la('untilEdited', 'Sample until, edited last', 'FREQ=DAILY;BYDAY=MO,WE,FR;UNTIL=20270320T000000Z'),
                ['edit' => 'untilEdited', 'at' => '2027-03-19T10:30:00Z', 'fields' => ['title' => 'Sample last day']],
                $la('untilSkipped', 'Sample until, skipped last', 'FREQ=DAILY;BYDAY=MO,WE,FR;UNTIL=20270320T000000Z'),
                ['skip' => 'untilSkipped', 'at' => '2027-03-19T10:30:00Z'],
                ['series' => 'fold', 'title' => 'Sample fold', 'start' => '2026-10-31T02:30:00+01:00', 'end' => '2026-10-31T03:30:00+01:00', 'tzid' => 'Europe/Berlin', 'rrule' => 'FREQ=YEARLY;COUNT=2'],
                ['edit' => 'fold', 'at' => '2027-10-31T01:30:00Z', 'fields' => ['title' => 'Sample last fold']],
            ]);
            $s = $old['series'];
            $before = [$editedOf($s['countEdited']), $skipsOf($s['countSkipped']), $editedOf($s['untilEdited']), $skipsOf($s['untilSkipped']), $editedOf($s['fold'])];
            checkEq('migration 064: the older version keyed each last day by its own reading', [
                [['2027-03-01 10:30:00', '2027-03-01 10:30:00', 'Sample first day'], ['2027-03-19 10:30:00', '2027-03-19 10:30:00', 'Sample last day']], ['2027-03-19 10:30:00'],
                [['2027-03-19 10:30:00', '2027-03-19 10:30:00', 'Sample last day']], ['2027-03-19 10:30:00'], [['2027-10-31 01:30:00', '2027-10-31 01:30:00', 'Sample last fold']],
            ], $before);
            $dry = $migrate($db, true);
            checkEq('migration 064: the dry run counts every last day and writes nothing', [true, $before], [
                str_starts_with($dry, 'dry run: 5 series, 3 edited-day keys and 2 skips would move; '),
                [$editedOf($s['countEdited']), $skipsOf($s['countSkipped']), $editedOf($s['untilEdited']), $skipsOf($s['untilSkipped']), $editedOf($s['fold'])],
            ]);
            $migrate($db);
            checkEq('migration 064: each last day moves to its occurrence, the first stays', [
                [['2027-03-01 10:30:00', '2027-03-01 10:30:00', 'Sample first day'], ['2027-03-19 09:30:00', '2027-03-19 09:30:00', 'Sample last day']], ['2027-03-19 09:30:00'],
                [['2027-03-19 09:30:00', '2027-03-19 09:30:00', 'Sample last day']], ['2027-03-19 09:30:00'], [['2027-10-31 00:30:00', '2027-10-31 00:30:00', 'Sample last fold']],
            ], [$editedOf($s['countEdited']), $skipsOf($s['countSkipped']), $editedOf($s['untilEdited']), $skipsOf($s['untilSkipped']), $editedOf($s['fold'])]);
            checkEq('migration 064: the last day shows once, edited, and a skipped last day stays skipped', [
                [['2027-03-17 09:30:00', 'Sample count, edited last'], ['2027-03-19 09:30:00', 'Sample last day']], [['2027-03-17 09:30:00', 'Sample count, skipped last']],
                [['2027-03-17 09:30:00', 'Sample until, edited last'], ['2027-03-19 09:30:00', 'Sample last day']], [['2027-03-17 09:30:00', 'Sample until, skipped last']],
            ], [$shown($s['countEdited'], '2027-03-17 00:00:00', '2027-03-21 00:00:00'), $shown($s['countSkipped'], '2027-03-17 00:00:00', '2027-03-21 00:00:00'),
                $shown($s['untilEdited'], '2027-03-17 00:00:00', '2027-03-21 00:00:00'), $shown($s['untilSkipped'], '2027-03-17 00:00:00', '2027-03-21 00:00:00')]);
            $again = $migrate($db, true);
            check('migration 064: run again, nothing is left to move', str_starts_with($again, 'dry run: 0 series, 0 edited-day keys and 0 skips would move'), $again);
        });

        // A key the new reading has no occurrence for: under a COUNT, the
        // old reading of a rule naming its hour left out the gap day and
        // ended a day later; the new one keeps the gap day at 03:30, so the
        // old last day is none of its days. Its edited day stays where it is.
        scenario('migration 064: a key the new reading has no occurrence for', function () use ($db, $migrate, $source, $editedOf): void {
            $old = oldVersion($source, [
                ['series' => 'hours', 'title' => 'Sample hours', 'start' => '2027-03-11T02:30:00-08:00', 'end' => '2027-03-11T03:00:00-08:00', 'tzid' => 'America/Los_Angeles',
                    'rrule' => 'FREQ=DAILY;BYHOUR=2;COUNT=5'],
                ['window' => 'before', 'from' => '2027-03-13T00:00:00Z', 'to' => '2027-03-18T00:00:00Z'],
                ['edit' => 'hours', 'at' => '2027-03-16T09:30:00Z', 'fields' => ['title' => 'Sample hours, edited']],
            ]);
            $hours = $old['series']['hours'];
            checkEq('migration 064: the older version left out the gap day and went on a day', [['2027-03-13 10:30:00', 'Sample hours'], ['2027-03-15 09:30:00', 'Sample hours'], ['2027-03-16 09:30:00', 'Sample hours']],
                $old['windows']['before']);
            $said = $migrate($db);
            checkEq('migration 064: a key no occurrence has now stays where it is, and is counted as left', [[['2027-03-16 09:30:00', '2027-03-16 09:30:00', 'Sample hours, edited']], true],
                [$editedOf($hours), (bool) preg_match('/; [1-9]\d* keys? left on no occurrence;/', $said)]);
        });
    } finally {
        removeTree($source);
    }
};
