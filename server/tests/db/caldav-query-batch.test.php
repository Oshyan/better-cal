<?php

declare(strict_types=1);

// A CalDAV calendar-query (#291) builds the bodies of the objects it answers
// with in one read per 250 objects and holds them for the request: the
// library's fetch of each answered object (getCalendarObject) is given the
// held one, the same object a fetch of it alone gives. What is answered is
// unchanged: a time range, a text match, and no filter at all each answer
// the objects RFC 4791 says they do. A write through the same backend lets
// go of what was held, so an object read after it is the object as it now
// is. The statements are counted through PDO's statement class.

use BetterCal\Dav\CalendarBackend;
use BetterCal\Dav\DavIcs;
use BetterCal\Infra\Db;

if (!class_exists('DavBatchStatementLog')) {
    /** Records every statement the connection executes while $on. */
    class DavBatchStatementLog extends \PDOStatement
    {
        public static bool $on = false;
        /** @var list<string> */
        public static array $sql = [];

        protected function __construct()
        {
        }

        public function execute(?array $params = null): bool
        {
            if (self::$on) {
                self::$sql[] = (string) preg_replace('/\s+/', ' ', trim($this->queryString));
            }
            return parent::execute($params);
        }
    }
}

return static function (Db $db): void {
    $u = freshUser($db);
    $token = (new BetterCal\Domain\ApiTokens($db))->create($u, 'Sample client');
    $authority = fn() => BetterCal\Domain\RequestAuthority::credential($u, (int) $token['id'], null);
    $calendarId = (int) BetterCal\Domain\Settings::defaultCalendarId($db, $u);

    // 260 invented events in one April week, one per half hour, every tenth
    // titled "Sample review"; a weekly series that ended in March; one event
    // in May.
    $row = static function (string $uid, string $title, string $dtstart, string $dtend, string $more = '') use ($db, $u, $calendarId): string {
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example//EN\r\nBEGIN:VEVENT\r\nUID:$uid\r\nDTSTAMP:20261101T000000Z\r\n"
            . "DTSTART:$dtstart\r\nDTEND:$dtend\r\n{$more}SUMMARY:$title\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $parsed = BetterCal\Domain\Ics::parse($ics, 'UTC')[0];
        $db->insert('events', BetterCal\Domain\Feeds::columnsOf($parsed, null, BetterCal\Domain\Feeds::FROM_CALDAV)
            + ['uid' => $uid, 'user_id' => $u, 'calendar_id' => $calendarId, 'source' => 'local', 'created_via' => 'caldav']);
        return DavIcs::objectUri($uid);
    };
    $week = [];
    $reviews = [];
    $at = new DateTimeImmutable('2027-04-05 08:00:00', new DateTimeZone('UTC'));
    for ($i = 0; $i < 260; $i++) {
        $s = $at->modify('+' . (30 * $i) . ' minutes');
        $title = $i % 10 === 0 ? 'Sample review' : 'Sample slot';
        $uri = $row("batch-$i@example.test", $title, $s->format('Ymd\THis\Z'), $s->modify('+20 minutes')->format('Ymd\THis\Z'));
        $week[] = $uri;
        if ($i % 10 === 0) {
            $reviews[] = $uri;
        }
    }
    $ended = $row('batch-ended@example.test', 'Sample review', '20270301T090000Z', '20270301T100000Z', "RRULE:FREQ=WEEKLY;UNTIL=20270322T090000Z\r\n");
    $may = $row('batch-may@example.test', 'Sample slot', '20270510T090000Z', '20270510T100000Z');

    $filter = static fn(?string $s, ?string $e, array $props = []): array => [
        'name' => 'VCALENDAR', 'is-not-defined' => false, 'prop-filters' => [], 'time-range' => false,
        'comp-filters' => [[
            'name' => 'VEVENT', 'is-not-defined' => false, 'comp-filters' => [], 'prop-filters' => $props,
            'time-range' => $s === null ? false : ['start' => new DateTime($s . 'Z'), 'end' => new DateTime($e . 'Z')],
        ]],
    ];
    $review = [['name' => 'SUMMARY', 'is-not-defined' => false, 'param-filters' => [],
        'text-match' => ['negate-condition' => false, 'collation' => 'i;ascii-casemap', 'value' => 'review'], 'time-range' => false]];

    // One request: the query, then the library's fetch of each object it
    // answered. Returns the answer sorted, the objects fetched by uri, and
    // the statements that built object bodies (reads of rows by UID).
    $request = static function (array $filters) use ($db, $authority, $calendarId): array {
        $backend = new CalendarBackend($db, new BetterCal\Domain\Undo($db), $authority);
        DavBatchStatementLog::$sql = [];
        $db->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [DavBatchStatementLog::class, []]);
        DavBatchStatementLog::$on = true;
        try {
            $uris = $backend->calendarQuery($calendarId, $filters);
            $objects = [];
            foreach ($uris as $uri) {
                $objects[$uri] = $backend->getCalendarObject($calendarId, $uri);
            }
        } finally {
            DavBatchStatementLog::$on = false;
            $db->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
        }
        sort($uris);
        $bodies = count(array_filter(DavBatchStatementLog::$sql, static fn(string $s): bool => str_contains($s, 'SELECT * FROM events WHERE calendar_id = ? AND uid IN')));
        return [$uris, $objects, $bodies, count(DavBatchStatementLog::$sql)];
    };
    // Each object fetched alone, by a backend that held nothing: the object
    // as it is. DTSTAMP is the moment a body is built, so it is left out of
    // both sides, with the size it changes.
    $unstamped = static function (?array $object): ?array {
        if ($object === null) {
            return null;
        }
        $object['calendardata'] = (string) preg_replace('/^DTSTAMP:.*\r\n/m', '', (string) $object['calendardata']);
        unset($object['size']);
        return $object;
    };
    $alone = static function (string $uri) use ($db, $calendarId, $unstamped): ?array {
        return $unstamped((new CalendarBackend($db, new BetterCal\Domain\Undo($db)))->getCalendarObject($calendarId, $uri));
    };
    $sorted = static function (array $uris): array {
        sort($uris);
        return $uris;
    };

    scenario('caldav query batch: a week of 260 objects', function () use ($request, $filter, $alone, $unstamped, $week, $sorted): void {
        [$uris, $objects, $bodies, $all] = $request($filter('2027-04-05 00:00:00', '2027-04-12 00:00:00'));
        checkEq('caldav query batch: a week answers its 260 objects, not the ended series nor May', $sorted($week), $uris);
        checkEq('caldav query batch: their bodies are built in two reads (250 and 10), the fetches of each read nothing more', 2, $bodies);
        check('caldav query batch: the whole request is a handful of statements, not one or more per object (' . $all . ')', $all <= 12);
        $same = true;
        foreach ($objects as $uri => $object) {
            $same = $same && $unstamped($object) === $alone((string) $uri);
        }
        check('caldav query batch: each object the request was given is the object fetched alone', $same && count($objects) === 260);
    });

    scenario('caldav query batch: a text match over a week', function () use ($request, $filter, $review, $reviews, $sorted): void {
        [$uris, , $bodies] = $request($filter('2027-04-05 00:00:00', '2027-04-12 00:00:00', $review));
        checkEq('caldav query batch: SUMMARY containing "review" in the week answers every tenth object', $sorted($reviews), $uris);
        checkEq('caldav query batch: the text match reads the 260 bodies in two reads too', 2, $bodies);
    });

    scenario('caldav query batch: no time range', function () use ($request, $filter, $review, $reviews, $ended, $week, $may, $sorted): void {
        [$uris, , $bodies] = $request($filter(null, null, $review));
        checkEq('caldav query batch: a text match with no range answers every object whose SUMMARY says review, the ended series too', $sorted([...$reviews, $ended]), $uris);
        checkEq('caldav query batch: the 262 objects are read in two reads', 2, $bodies);
        [$all] = $request(['name' => 'VCALENDAR', 'is-not-defined' => false, 'prop-filters' => [], 'time-range' => false, 'comp-filters' => []]);
        checkEq('caldav query batch: no filter at all answers every object', $sorted([...$week, $ended, $may]), $all);
    });

    scenario('caldav query batch: a write lets go of what was held', function () use ($db, $authority, $calendarId, $filter): void {
        $backend = new CalendarBackend($db, new BetterCal\Domain\Undo($db), $authority);
        $uri = 'batch-3@example.test.ics';
        $backend->calendarQuery($calendarId, $filter('2027-04-05 00:00:00', '2027-04-12 00:00:00'));
        $body = (string) $backend->getCalendarObject($calendarId, $uri)['calendardata'];
        $backend->updateCalendarObject($calendarId, $uri, str_replace('SUMMARY:Sample slot', 'SUMMARY:Sample slot, moved on', $body));
        check('caldav query batch: the object read after a PUT in the same request is the one the PUT saved',
            str_contains((string) $backend->getCalendarObject($calendarId, $uri)['calendardata'], 'SUMMARY:Sample slot\, moved on'));
    });
};
