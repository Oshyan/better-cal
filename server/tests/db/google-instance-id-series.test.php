<?php

declare(strict_types=1);

// #250 item 4: which series an id belongs to is read from the id by its one reading. An occurrence with no row of its
// own is addressed at Google as `<series>_<UTC basic time>Z` (timed) or `<series>_<YYYYMMDD>` (all-day); only an id of
// that shape names a series. An id of an event's own that merely holds an underscore names none, though what stands
// before its last underscore may be another event's id. Before, the two helpers asked here cut at the last underscore
// and looked the front part up unchecked, so such an id was read as an occurrence of an unrelated repeating event.
// Both are private, each with several callers, so they are asked directly. The ids are written out here by the shape
// above. Invented data.

use BetterCal\Domain\Feeds;
use BetterCal\Domain\GoogleSeries;
use BetterCal\Infra\Db;

require_once __DIR__ . '/google-hunt-lib.php';

return static function (Db $db): void {
    scenario('an instance id names its series; an id that only holds an underscore names none', function () use ($db): void {
        $t = H::make($db, ['start' => '2027-03-01T10:00:00-08:00', 'end' => '2027-03-01T11:00:00-08:00', 'tzid' => 'America/Los_Angeles', 'rrule' => 'FREQ=WEEKLY;COUNT=4']);
        try {
            $calendar = $db->one('SELECT * FROM calendars WHERE id = ?', [$t->s->calendarId]);
            $uid = (string) $db->scalar('SELECT uid FROM events WHERE id = ?', [$t->id]);
            $seriesOf = new ReflectionMethod($t->s->writer, 'seriesOf');
            $series = new GoogleSeries($db, $t->s->writer, new Feeds($db));
            $storedOf = new ReflectionMethod($series, 'storedOf');
            $both = static function (string $googleId) use ($seriesOf, $storedOf, $t, $series, $calendar): array {
                $master = $storedOf->invoke($series, $calendar, $googleId)[0];
                return [$seriesOf->invoke($t->s->writer, $calendar, $googleId), $master === null ? null : (int) $master['id']];
            };
            checkEq('the series\' own id', [$uid, $t->id], $both($t->gid));
            checkEq('a timed occurrence\'s id (8 March 2027, 18:00 UTC)', [$uid, $t->id], $both($t->gid . '_20270308T180000Z'));
            checkEq('an all-day occurrence\'s id', [$uid, $t->id], $both($t->gid . '_20270308'));
            checkEq('an id with an underscore and no date after it', [null, null], $both($t->gid . '_notes'));
            checkEq('an id with an underscore and a date-like tail too long to be one', [null, null], $both($t->gid . '_202703081'));
            checkEq('an id nothing here knows', [null, null], $both('sampleunknown_20270308T180000Z'));
        } finally {
            H::done($t);
        }
    });
};
