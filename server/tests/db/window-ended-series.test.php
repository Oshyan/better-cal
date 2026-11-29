<?php

declare(strict_types=1);

// A series its UNTIL ended before a window is left out of the window's read
// (#286), and what the window shows is as RFC 5545 says it is: UNTIL is
// inclusive, an occurrence that starts before the window and ends inside it
// shows, an all-day series' UNTIL date is its last day, and an edited day of
// an ended series moved to a later date shows at its new date. Invented
// series in UTC; each expectation is written out from the rule by hand.

use BetterCal\Infra\Db;

return static function (Db $db): void {
    $u = freshUser($db);
    $d = domains($db);
    $home = (int) BetterCal\Domain\Settings::defaultCalendarId($db, $u);
    $utc = new DateTimeZone('UTC');
    $shown = static function (int $series, string $from, string $to) use ($d, $u, $utc): array {
        $out = [];
        foreach ($d->events->window($u, new DateTimeImmutable($from, $utc), new DateTimeImmutable($to, $utc), null, null, false) as $o) {
            if ((int) $o['eventId'] === $series || (int) ($o['seriesId'] ?? 0) === $series) {
                $out[] = [$o['title'], $o['start'], $o['end']];
            }
        }
        return $out;
    };

    scenario('window ended series: an edited day moved past the series\' end', function () use ($d, $u, $home, $shown): void {
        // Mondays at 18:00 from 4 January 2027 to 1 February 2027.
        $id = (int) $d->events->create($u, eventAt($home, 'Sample choir', '2027-01-04', ['rrule' => 'FREQ=WEEKLY;UNTIL=20270201T180000Z']))['eventId'];
        // 11 January moved to Wednesday 10 March.
        $d->events->patch($u, $id, ['scope' => 'this', 'instanceStart' => '2027-01-11T18:00:00+00:00', 'title' => 'Sample choir, moved',
            'start' => '2027-03-10T18:00:00+00:00', 'end' => '2027-03-10T19:00:00+00:00']);
        checkEq('window ended series: March shows only the moved day, at its new date',
            [['Sample choir, moved', '2027-03-10T18:00:00+00:00', '2027-03-10T19:00:00+00:00']], $shown($id, '2027-03-01', '2027-04-01'));
        checkEq('window ended series: the week of 1 February shows the last Monday, UNTIL being inclusive',
            [['Sample choir', '2027-02-01T18:00:00+00:00', '2027-02-01T19:00:00+00:00']], $shown($id, '2027-02-01', '2027-02-08'));
        checkEq('window ended series: the rest of February shows nothing of it', [], $shown($id, '2027-02-02', '2027-03-01'));
        checkEq('window ended series: January shows its Mondays but the moved one',
            ['2027-01-04', '2027-01-18', '2027-01-25'], array_map(static fn(array $o): string => substr($o[1], 0, 10), $shown($id, '2027-01-01', '2027-02-01')));
    });

    scenario('window ended series: a long occurrence that ends inside the window', function () use ($d, $u, $home, $shown): void {
        // Three days from 18:00 on 1 January, every day to 10 January 2027:
        // the last one runs from 10 January 18:00 to 13 January 18:00.
        $id = (int) $d->events->create($u, ['calendarId' => $home, 'title' => 'Sample retreat', 'start' => '2027-01-01T18:00:00+00:00',
            'end' => '2027-01-04T18:00:00+00:00', 'allDay' => false, 'tzid' => 'UTC', 'rrule' => 'FREQ=DAILY;UNTIL=20270110T180000Z'])['eventId'];
        checkEq('window ended series: 13 January shows the occurrences still running',
            [['Sample retreat', '2027-01-10T18:00:00+00:00', '2027-01-13T18:00:00+00:00']], $shown($id, '2027-01-13', '2027-01-14'));
        checkEq('window ended series: from 13 January 18:00 nothing', [], $shown($id, '2027-01-13 18:00:00', '2027-02-01'));
    });

    scenario('window ended series: an all-day series ending on a date', function () use ($d, $u, $home, $shown): void {
        // Sundays from 3 January 2027, the last on 31 January.
        $id = (int) $d->events->create($u, ['calendarId' => $home, 'title' => 'Sample market', 'start' => '2027-01-03', 'end' => '2027-01-04',
            'allDay' => true, 'rrule' => 'FREQ=WEEKLY;UNTIL=20270131'])['eventId'];
        checkEq('window ended series: the week from 31 January shows its last Sunday',
            [['Sample market', '2027-01-31T00:00:00+00:00', '2027-02-01T00:00:00+00:00']], $shown($id, '2027-01-31', '2027-02-07'));
        checkEq('window ended series: February shows nothing of it', [], $shown($id, '2027-02-01', '2027-03-01'));
    });
};
