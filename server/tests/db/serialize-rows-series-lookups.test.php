<?php

declare(strict_types=1);

// Search results, a person's events and a trip's members name each edited
// day's series (seriesTitle) as the window does (#291): the series of the
// edited days a read serializes are read together, not one statement per
// series. Each read is taken through the domain call its route makes and
// the same serialization; the statements are counted through PDO's
// statement class, as window-series-lookups.test.php counts the window's.

use BetterCal\Domain\People;
use BetterCal\Domain\Search;
use BetterCal\Domain\Trips;
use BetterCal\Domain\Labels;
use BetterCal\Infra\Db;

if (!class_exists('SerializeRowsStatementLog')) {
    /** Records every statement the connection executes while $on. */
    class SerializeRowsStatementLog extends \PDOStatement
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
    $trips = new Trips($db, $d->undo);
    $trip = (int) $d->events->create($u, eventAt($home, 'Sample trip', '2027-03-01', ['isContainer' => true]))['eventId'];

    // Three invented weekly series, two days of each edited, each edited day
    // given a person and put in the trip.
    $series = [];
    $days = [];
    foreach (['Samplechoir', 'Sampleswim', 'Samplebook'] as $i => $title) {
        $id = (int) $d->events->create($u, eventAt($home, $title, '2027-03-0' . ($i + 1), ['rrule' => 'FREQ=WEEKLY;COUNT=6']))['eventId'];
        foreach (['08', '15'] as $day) {
            $d->events->patch($u, $id, ['scope' => 'this', 'instanceStart' => '2027-03-' . sprintf('%02d', (int) $day + $i) . 'T18:00:00+00:00',
                'title' => $title . ' edited', 'personNames' => ['Sam Sample']]);
        }
        $series[$id] = $title;
        foreach (array_map('intval', array_column($db->all('SELECT id FROM events WHERE recurrence_parent_id = ? AND deleted_at IS NULL', [$id]), 'id')) as $day) {
            $trips->attach($u, $trip, $day);
            $days[] = $day;
        }
    }
    $person = (int) $db->scalar("SELECT id FROM people WHERE user_id = ? AND name = 'Sam Sample'", [$u]);

    // Each read as its route makes it, then serialized; the statements of the serialization counted.
    $serialized = static function (array $rows) use ($db, $d): array {
        $events = new BetterCal\Domain\Events($db, new BetterCal\Domain\Recurrence(), $d->undo, new Labels($db),
            new BetterCal\Domain\Filters($db, $d->undo, new BetterCal\Infra\JobQueue($db)), new Trips($db, $d->undo));
        SerializeRowsStatementLog::$sql = [];
        $db->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [SerializeRowsStatementLog::class, []]);
        SerializeRowsStatementLog::$on = true;
        try {
            $out = $events->serializeRows($rows);
        } finally {
            SerializeRowsStatementLog::$on = false;
            $db->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
        }
        $one = count(array_filter(SerializeRowsStatementLog::$sql, static fn(string $s): bool => $s === 'SELECT title, all_day FROM events WHERE id = ?'));
        $batch = count(array_filter(SerializeRowsStatementLog::$sql, static fn(string $s): bool => str_starts_with($s, 'SELECT id, title, all_day FROM events WHERE id IN (')));
        return [$out, $one, $batch];
    };
    $reads = [
        'search results' => fn(): array => (new Search($db, new Labels($db)))->search($u, 'edited', 50, true, ['when' => 'all', 'calendarId' => null, 'viewer' => null]),
        "a person's events" => fn(): array => (new People($db))->eventRows($u, $person),
        "a trip's members" => fn(): array => $trips->listMembers($u, $trip),
    ];
    foreach ($reads as $label => $read) {
        scenario("serialize rows series lookups: $label", function () use ($label, $read, $serialized, $series): void {
            $rows = $read();
            [$out, $one, $batch] = $serialized($rows);
            $edited = array_values(array_filter($out, static fn(array $o): bool => !empty($o['seriesId'])));
            checkEq("serialize rows series lookups: $label serves the six edited days, each named by its own series", 6,
                count(array_filter($edited, static fn(array $o): bool => ($series[(int) $o['seriesId']] ?? null) === $o['seriesTitle'] && $o['title'] === $o['seriesTitle'] . ' edited')));
            checkEq("serialize rows series lookups: $label looks up no series one by one, and reads them in one statement", [0, 1], [$one, $batch]);
        });
    }
};
