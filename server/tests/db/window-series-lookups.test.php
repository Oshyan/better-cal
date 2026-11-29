<?php

declare(strict_types=1);

// The window names each edited day's series (seriesTitle, and seriesKey by
// the series' form) from the series rows it has already loaded (#291): no
// statement per series. An edited day whose series the window did not load
// (moved into the window from a series that is not in it) still names its
// series. The statements are counted through PDO's statement class.

use BetterCal\Infra\Db;

if (!class_exists('WindowSeriesStatementLog')) {
    /** Records every statement the connection executes while $on. */
    class WindowSeriesStatementLog extends \PDOStatement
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
    $d = domains($db);
    $home = (int) BetterCal\Domain\Settings::defaultCalendarId($db, $u);
    $utc = new DateTimeZone('UTC');

    // Three invented weekly series in March 2027, two days of each edited.
    $series = [];
    foreach (['Sample choir', 'Sample swim', 'Sample book club'] as $i => $title) {
        $id = (int) $d->events->create($u, eventAt($home, $title, '2027-03-0' . ($i + 1), ['rrule' => 'FREQ=WEEKLY;COUNT=6']))['eventId'];
        foreach (['08', '15'] as $day) {
            $d->events->patch($u, $id, ['scope' => 'this', 'instanceStart' => '2027-03-' . sprintf('%02d', (int) $day + $i) . 'T18:00:00+00:00', 'title' => $title . ', edited']);
        }
        $series[$id] = $title;
    }

    $window = static function (string $from, string $to) use ($db, $d, $u, $utc): array {
        WindowSeriesStatementLog::$sql = [];
        $db->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [WindowSeriesStatementLog::class, []]);
        WindowSeriesStatementLog::$on = true;
        try {
            $occ = $d->events->window($u, new DateTimeImmutable($from, $utc), new DateTimeImmutable($to, $utc), null, null, false);
        } finally {
            WindowSeriesStatementLog::$on = false;
            $db->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
        }
        $lookups = count(array_filter(WindowSeriesStatementLog::$sql, static fn(string $s): bool => $s === 'SELECT title, all_day FROM events WHERE id = ?'));
        return [$occ, $lookups];
    };

    scenario('window series lookups: edited days of series the window loaded', function () use ($window, $series): void {
        [$occ, $lookups] = $window('2027-03-01 00:00:00', '2027-04-12 00:00:00');
        $named = [];
        foreach ($occ as $o) {
            if (!empty($o['isException'])) {
                $named[] = [$o['title'], $o['seriesTitle'], $series[(int) $o['seriesId']] ?? null];
            }
        }
        checkEq('window series lookups: six edited days, each named by its own series', 6, count(array_filter($named, static fn(array $n): bool => $n[1] === $n[2] && $n[0] === $n[2] . ', edited')));
        checkEq('window series lookups: no statement looks up a series the window loaded', 0, $lookups);
    });

    scenario('window series lookups: an edited day moved in from a series the window did not load', function () use ($db, $d, $u, $home, $window): void {
        $id = (int) $d->events->create($u, eventAt($home, 'Sample relay', '2027-05-03', ['rrule' => 'FREQ=DAILY;COUNT=3']))['eventId'];
        $d->events->patch($u, $id, ['scope' => 'this', 'instanceStart' => '2027-05-04T18:00:00+00:00', 'start' => '2027-04-20T18:00:00+00:00', 'end' => '2027-04-20T19:00:00+00:00']);
        [$occ] = $window('2027-04-19 00:00:00', '2027-04-26 00:00:00');
        $moved = array_values(array_filter($occ, static fn(array $o): bool => (int) ($o['seriesId'] ?? 0) === $id));
        checkEq('window series lookups: the moved day shows, named by its series', [['Sample relay', true]], array_map(static fn(array $o): array => [$o['seriesTitle'], $o['isException']], $moved));
    });
};
