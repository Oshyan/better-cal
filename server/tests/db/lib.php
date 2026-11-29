<?php

declare(strict_types=1);

// Helpers for the database suite (run.php): the same check/checkEq as the
// pure-PHP suite, a fresh account per scenario, and the domain objects
// wired as the app wires them.

use BetterCal\Domain\Calendars;
use BetterCal\Domain\Events;
use BetterCal\Domain\Filters;
use BetterCal\Domain\Folders;
use BetterCal\Domain\Labels;
use BetterCal\Domain\Recurrence;
use BetterCal\Domain\Trips;
use BetterCal\Domain\Undo;
use BetterCal\Http\HttpError;
use BetterCal\Infra\Db;
use BetterCal\Infra\JobQueue;
use BetterCal\Infra\Setup;

$GLOBALS['__pass'] = 0;
$GLOBALS['__fail'] = 0;
// Every check by its label, in order, for the report run.php writes when
// BC_TEST_REPORT names a file (the edit harness's mutation runner judges a
// mutation by which assertions it fails). `threw` marks a failure that is a
// throw caught by scenario() or by run.php, not an assertion.
$GLOBALS['__checks'] = [];

function check(string $name, bool $cond, string $detail = '', bool $threw = false): void
{
    $GLOBALS['__checks'][] = ['name' => $name, 'pass' => $cond] + ($cond ? [] : ['detail' => $detail, 'threw' => $threw]);
    if ($cond) {
        $GLOBALS['__pass']++;
        return;
    }
    $GLOBALS['__fail']++;
    echo "FAIL: $name" . ($detail !== '' ? " — $detail" : '') . "\n";
}

function checkEq(string $name, mixed $expected, mixed $actual): void
{
    check($name, $expected === $actual, 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}

/**
 * Run one block of a test file. A call that throws (an undo refused where
 * the test expected it to go through, say) fails the block as one check
 * and the file's next block still runs; without this, one wrong outcome
 * threw the rest of the file away unseen.
 *
 * After the block, the rules over all data hold (dataRulesCheck: the link
 * rule and provider identity): a violation the block left is named by the
 * block. $rulesOptOut is for a block that builds an older or broken form on
 * purpose: its reason, beside the call, and the block's own violations of
 * either rule are then not counted.
 */
function scenario(string $name, callable $fn, ?string $rulesOptOut = null): void
{
    $outer = ($GLOBALS['__scenarioDepth'] ?? 0) === 0;
    if ($outer) {
        dataRulesCheck("made outside any block, found before the block '$name'", null, null);
    }
    $journal = $outer ? davJournalLook() : null;
    $GLOBALS['__scenarioDepth'] = ($GLOBALS['__scenarioDepth'] ?? 0) + 1;
    try {
        $fn();
    } catch (\Throwable $e) {
        check($name, false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine(), true);
    } finally {
        $GLOBALS['__scenarioDepth']--;
    }
    if ($outer) {
        dataRulesCheck("left by the block '$name'", $name, $rulesOptOut);
        davJournalCheck($name, $journal);
    }
}

// The CalDAV journal as one rule over all data (docs/caldav.md, What Syncs; Dav\ChangeLog's header): every calendar
// of an account is a collection a CalDAV client syncs, and every change to an event, from CalDAV, the app, the API,
// an import, a feed or a Google poll, reaches the client by delta sync, which reads dav_changes. So after a block,
// every calendar object (a calendar and a uid: a series with its day rows is one object) whose served content changed
// in the block has a dav_changes row for its uri on that calendar written in the block; an object whose calendar is
// gone needs none (the collection went with it). Served content is what the page says a client gets: title,
// description, location, link, status, whether it takes up time, start and end with all-day, zone and the
// same-clock-time setting, the rule, skips and day keys, the reminders as alarms, and whether it exists at all (a
// deleted row serves nothing). Raw SQL on the connection alone; nothing in server/src decides what passes, and the
// object's uri is spelled out here.
const DAV_JOURNAL_CHECK = 'every event changed in the block has its CalDAV journal row';

// The writers known to change events with no journal row, found when the check came (1.5.10, #296), and not fixed
// with it: each listed block below names one.
const DAV_JOURNAL_FIXTURE = 'the test makes or moves rows by raw SQL, a fixture and no writer';
const DAV_JOURNAL_SPLIT = 'a split on a Google calendar (this and following, or Planned or Maybe from a day on): SeriesPlans::googleSplitPlanned writes the new series and its days here (splitWriter) with no CalDAV journal row, and the read-back store finds them unchanged';
const DAV_JOURNAL_ALL = 'a change to all events on a Google calendar: SeriesPlans::googlePatchAllPlanned writes the rows here (seriesPlanWriter, events of their own included) with no CalDAV journal row, and the read-back store finds them unchanged';
const DAV_JOURNAL_RECOVERY = 'Finish or Put back of a half-done Google change (GoogleSeries recovery, its local plan through SeriesPlans::googleLocalPlan): rows written with no CalDAV journal row; rebuilt in 1.5.11';
const DAV_JOURNAL_RESTORE = 'an undo or redo that puts back a calendar removed with its events (here the redo of an import as a new calendar): the calendar\'s journal went with it and the rows come back with none';
/**
 * Blocks known to change events with no journal row, by test file and block name, each with its writer. A listed block
 * records nothing while it still misses one, and fails once it misses none, so the list only shrinks; any other block
 * that misses one fails, so a new writer that skips the journal is caught where a test runs it. BC_TEST_DAV_JOURNAL=off
 * switches the check off; =all prints every block's misses, listed or not.
 */
const DAV_JOURNAL_KNOWN = [
    'link-rule.test.php' => [
        'a sample block that leaves a day without its series\' tags' => DAV_JOURNAL_FIXTURE,
    ],
    'access-read-first-read.test.php' => [
        'access read, first read: an event whose row holds another uid than Google\'s iCalUID is still edited, read by its id after the list' => DAV_JOURNAL_FIXTURE,
    ],
    'access-read-levels.test.php' => [
        'access read, access given back after reader, before any poll: each attempt asks Google with one small list, goes through, and the Review item closes' => DAV_JOURNAL_SPLIT,
        'access read, access given back after none, before any poll: each attempt asks Google with one small list, goes through, and the Review item closes' => DAV_JOURNAL_SPLIT,
    ],
    'access-read-request-counts.test.php' => [
        'access read, request counts: every kind of write on a calendar the account may edit, as the fix branch sent it' => DAV_JOURNAL_SPLIT,
    ],
    'completeness.test.php' => [
        'journal: a file imported' => DAV_JOURNAL_RESTORE,
    ],
    'duplicates-pass.test.php' => [
        'duplicates pass: a hidden calendar holding the same events is linked too, so showing it shows each once' => DAV_JOURNAL_FIXTURE,
        'duplicates pass: a new duplicate elsewhere is still linked' => DAV_JOURNAL_FIXTURE,
        'duplicates pass: what a pass leaves out is said in words, once, and cleared when it no longer holds' => DAV_JOURNAL_FIXTURE,
        'duplicates pass: on a busy stretch an event is compared with its nearest neighbours first, so its twin is found' => DAV_JOURNAL_FIXTURE,
    ],
    'edits-google.test.php' => [
        'edit harness: a seeded slice on a Google calendar' => DAV_JOURNAL_ALL,
    ],
    'edits.test.php' => [
        'edit harness: the fixed cases' => DAV_JOURNAL_SPLIT,
    ],
    'feed-reads.test.php' => [
        'feed reads: a 304 to the validators skips the sync and still counts as a poll that worked' => DAV_JOURNAL_FIXTURE,
    ],
    'google-day-other-form-paths.test.php' => [
        'other form: all-day series with a 15:00 day, this and following renamed from 8 Mar, request 2 of 7 (PATCH fake000001) down, then Finish' => DAV_JOURNAL_RECOVERY,
        'other form: all-day series with a 15:00 day, this and following renamed from 8 Mar, request 3 of 7 (GET events) down, then Finish' => DAV_JOURNAL_RECOVERY,
        'other form: all-day series with a 15:00 day, this and following renamed from 8 Mar, request 4 of 7 (POST events) down, then Finish' => DAV_JOURNAL_RECOVERY,
    ],
    'google-exdate-kept-through-changes.test.php' => [
        'exdate probe: timed, this and following renamed from 25 Jan (after the day)' => DAV_JOURNAL_SPLIT,
        'exdate probe: timed, this and following renamed from 11 Jan (before the day)' => DAV_JOURNAL_SPLIT,
        'exdate probe: timed, this and following moved to 11:00 from 11 Jan' => DAV_JOURNAL_SPLIT,
    ],
    'google-finish-first-write.test.php' => [
        'F2 sibling: this and following renamed, its first write sent and not taken, Fri 8 Jan deleted at Google, then Finish' => DAV_JOURNAL_RECOVERY,
    ],
    'google-series-recovery-grounds.test.php' => [
        'a daily series renamed from 23 July on in one go, a day after the cut deleted before it' => DAV_JOURNAL_SPLIT,
        'a daily series renamed from 23 July on with the answer of the old series\' write lost, finished from Review, a day after the cut deleted before it' => DAV_JOURNAL_RECOVERY,
        'a daily series cut to three events in one go, a tagged day and a deleted day past the new end' => DAV_JOURNAL_ALL,
        'a daily series cut to three events stopped at its first write (before its master write lands), finished from Review, a tagged day and a deleted day past the new end' => DAV_JOURNAL_RECOVERY,
        'a daily series cut to three events stopped at its first write (after its master write, the answer lost), finished from Review, a tagged day and a deleted day past the new end' => DAV_JOURNAL_RECOVERY,
    ],
    'google-series-recovery.test.php' => [
        'google recovery: a split with a new title and tag from the day on, stopped at the old series or at the insert, finishes with the new series as planned' => DAV_JOURNAL_RECOVERY,
        'google recovery sweep F5, a split: the part here goes over what is there now; a later tag list is kept and named, one equal to the plan\'s is not named' => DAV_JOURNAL_RECOVERY,
        'google recovery: a series cut short, a fatal error after its second write, then Finish or Put back: the answer and the Activity entry name as removed only rows that are gone, and the day\'s reminder and tag survive' => DAV_JOURNAL_RECOVERY,
    ],
    'google-series-undo.test.php' => [
        'google undo: a day a later "this and following" took into a series of its own refuses its delete\'s redo as stale, plainly (seed 419 case 852)' => DAV_JOURNAL_SPLIT,
        'google undo: a tag on a day with no row, then "this and following" from before it: the row carries the new series\' instance id, a later edit of that day reaches it, and the tag\'s undo is refused plainly (P2-1, split)' => DAV_JOURNAL_SPLIT,
    ],
    'google-series.test.php' => [
        'google series: a shorter count leaves the exceptions it keeps alone and makes the day past the end an event of its own at Google' => DAV_JOURNAL_ALL,
        'google series: a split with exceptions on both sides of the cut' => DAV_JOURNAL_SPLIT,
        'google series: an insert whose answer was lost is retried, found by its id and carried on' => DAV_JOURNAL_RECOVERY,
        'google series: an insert whose answer was lost, the event then cancelled at Google: Finish makes it live again by the one conditional write, its body only what differs from the read, If-Match that read\'s etag' => DAV_JOURNAL_RECOVERY,
    ],
    'google-snapshot-size.test.php' => [
        'google snapshot size: a delta with a change on a calendar too large is refused before its rows load' => DAV_JOURNAL_FIXTURE,
        'google snapshot size: a whole read of a calendar too large is refused before its sync' => DAV_JOURNAL_FIXTURE,
        'google snapshot size: an unchanged delta loads no row and is not refused' => DAV_JOURNAL_FIXTURE,
        'google snapshot size: the same calendar with room to spare polls as ever' => DAV_JOURNAL_FIXTURE,
    ],
    'google-split-switch.test.php' => [
        'split to all-day over a renamed day at 00:00 UTC: no hidden-days refusal, the change goes through, every day shows here and at Google' => DAV_JOURNAL_SPLIT,
    ],
    'google-token.test.php' => [
        'google token: a second 401 on the retried write is reported, not retried again' => DAV_JOURNAL_FIXTURE,
        'google token: a revoked grant on the refresh after a 401 marks the account for reconnecting and the write fails cleanly' => DAV_JOURNAL_FIXTURE,
        'google token: a poll Google answers 401 refreshes once and lists again with the new token; a second 401 is reported' => DAV_JOURNAL_FIXTURE,
        'google token: a poll\'s 401 that comes past its deadline asks for no token and sends nothing again' => DAV_JOURNAL_FIXTURE,
        'google token: a revoked grant on a poll\'s refresh after a 401 marks the account for reconnecting' => DAV_JOURNAL_FIXTURE,
    ],
    'import-skipped-day.test.php' => [
        'import: a skipped day that lives on as an event of its own is left out and said so' => DAV_JOURNAL_FIXTURE,
    ],
    'link-ownership.test.php' => [
        'link ownership: Finish and Put back of a half-done change, a day owning its tags and one following, each shape' => DAV_JOURNAL_RECOVERY,
    ],
    'own-mail-and-model-refusals.test.php' => [
        'model refusals: the job error and Review carry the provider\'s reason' => DAV_JOURNAL_FIXTURE,
    ],
    'ranking.test.php' => [
        'ranking: an account whose events never get scored does not keep the next account waiting' => DAV_JOURNAL_FIXTURE,
    ],
    'revocation.test.php' => [
        'revocation: a change the journal does not keep' => DAV_JOURNAL_FIXTURE,
    ],
    'search.test.php' => [
        'search: the time a search takes over 20,000 events' => DAV_JOURNAL_FIXTURE,
        'search: a published search feed over its cap reports its matches' => DAV_JOURNAL_FIXTURE,
    ],
    'series-plan-clock.test.php' => [
        'plan clock, a Google calendar, coordinates alone, this and following: previewed, committed a second later, goes through with the stamp of its commit' => DAV_JOURNAL_SPLIT,
    ],
    'undo-day-gate.test.php' => [
        'undo day gate, google: daily split from 7 Jan here (this and following renamed): notes given to 8 Jan and undone, then redone' => DAV_JOURNAL_SPLIT,
        'undo day gate, google: daily split from 8 Jan here: notes given to 6 Jan and undone, then redone (the day stays in the first series)' => DAV_JOURNAL_SPLIT,
    ],
];

/** @return array{rows: array<int,array{0:int,1:string,2:?string,3:string}>, change: int}|null */
function davJournalLook(): ?array
{
    $db = $GLOBALS['__rulesDb'] ?? null;
    if ($db === null || getenv('BC_TEST_DAV_JOURNAL') === 'off') {
        return null;
    }
    $rows = [];
    $st = $db->pdo()->query("SELECT id, calendar_id, uid, recurrence_parent_id, CASE WHEN deleted_at IS NULL THEN MD5(CONCAT_WS('|',
            calendar_id, uid, title, COALESCE(description, '\\0'), COALESCE(location, '\\0'), COALESCE(url, '\\0'), status,
            show_as, start_utc, end_utc, all_day, tzid, floating, COALESCE(rrule, '\\0'), COALESCE(exdates_json, '\\0'),
            COALESCE(recurrence_parent_id, '\\0'), COALESCE(recurrence_instance_utc, '\\0'), COALESCE(reminders_json, '\\0')))
            END AS served FROM events");
    foreach ($st->fetchAll(\PDO::FETCH_NUM) as [$id, $cal, $uid, $parent, $served]) {
        $rows[(int) $id] = [(int) $cal, (string) $uid, $served === null ? null : (string) $served, $parent === null ? 'an event or series' : "a day of $parent"];
    }
    return ['rows' => $rows, 'change' => (int) $db->scalar('SELECT COALESCE(MAX(id), 0) FROM dav_changes'),
        'entry' => (int) $db->scalar('SELECT COALESCE(MAX(id), 0) FROM mutations')];
}

/** The object a client holds for a uid: `<uid>.ics`, or base64url of the uid where the uid can't be a file name. */
function davObjectName(string $uid): string
{
    $plain = $uid !== '' && $uid !== '.' && $uid !== '..' && strpbrk($uid, '/\\') === false && !str_starts_with($uid, 'b64-');
    return $plain ? $uid . '.ics' : 'b64-' . rtrim(strtr(base64_encode($uid), '+/', '-_'), '=') . '.ics';
}

/**
 * The objects changed since $before with no journal row written since, as "calendar <id> <uri>: <what changed>".
 *
 * @return list<string>
 */
function davJournalMissing(BetterCal\Infra\Db $db, array $before): array
{
    $now = davJournalLook();
    if ($now === null) {
        return [];
    }
    $changed = [];
    $mark = static function (int $cal, string $uid, string $what, int $id) use (&$changed): void {
        $changed["$cal\0$uid"] ??= [$cal, $uid, $what, []];
        $changed["$cal\0$uid"][3][] = $id;
    };
    foreach ($now['rows'] as $id => [$cal, $uid, $served, $kind]) {
        $was = $before['rows'][$id] ?? null;
        if ($was === null) {
            if ($served !== null) {
                $mark($cal, $uid, "made row $id ($kind)", $id);
            }
            continue;
        }
        if ($was[2] === $served) {
            continue;
        }
        if ($was[2] !== null) {
            $mark($was[0], $was[1], ($served === null ? 'deleted' : 'changed') . " row $id ($kind)", $id);
        }
        if ($served !== null) {
            $mark($cal, $uid, ($was[2] === null ? 'brought back' : 'changed') . " row $id ($kind)", $id);
        }
    }
    foreach ($before['rows'] as $id => [$cal, $uid, $served, $kind]) {
        if (!isset($now['rows'][$id]) && $served !== null) {
            $mark($cal, $uid, "removed row $id ($kind)", $id);
        }
    }
    $missing = [];
    foreach ($changed as [$cal, $uid, $what, $ids]) {
        if ($db->scalar('SELECT 1 FROM calendars WHERE id = ?', [$cal]) === null) {
            continue;
        }
        $uri = davObjectName($uid);
        if ($db->scalar('SELECT 1 FROM dav_changes WHERE calendar_id = ? AND uri = ? AND id > ? LIMIT 1', [$cal, $uri, $before['change']]) === null) {
            // Which write it was, as the undo journal names it: the newest entry of the block that touched a row of it.
            $by = $db->one('SELECT m.source, m.summary FROM mutations m JOIN mutation_touches t ON t.mutation_id = m.id
                WHERE m.id > ? AND t.row_key IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY m.id DESC LIMIT 1',
                array_merge([$before['entry']], array_map(static fn(int $i): string => "events:$i", $ids)));
            $missing[] = "calendar $cal $uri: $what" . ($by === null ? ', by no journal entry' : ", by {$by['source']} '{$by['summary']}'");
        }
    }
    return $missing;
}

function davJournalCheck(string $block, ?array $before): void
{
    $db = $GLOBALS['__rulesDb'] ?? null;
    if ($before === null || $db === null) {
        return;
    }
    $missing = davJournalMissing($db, $before);
    $file = '';
    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (str_ends_with((string) ($frame['file'] ?? ''), '.test.php')) {
            $file = basename((string) $frame['file']);
        }
    }
    $known = DAV_JOURNAL_KNOWN[$file][$block] ?? null;
    $detail = implode('; ', array_slice($missing, 0, 8)) . (count($missing) > 8 ? '; and ' . (count($missing) - 8) . ' more' : '');
    if (getenv('BC_TEST_DAV_JOURNAL') === 'all' && $missing !== []) {
        echo "dav journal: $file, '$block'" . ($known !== null ? ' (listed)' : '') . ": $detail\n";
    }
    if ($known === null) {
        check("$block: " . DAV_JOURNAL_CHECK, $missing === [], $detail);
    } elseif ($missing === []) {
        check("$block: " . DAV_JOURNAL_CHECK . " (listed: $known)", false, 'it misses none now; take it off DAV_JOURNAL_KNOWN');
    }
}

// Rule 2, link ownership, as one invariant over all data (audit-155-links, "The invariant as SQL"): a live day row (an
// events row with a parent and a key, not deleted, whose master is live) holds, as stored event_tags and event_people
// rows, its own set when its own list (override_fields) names tags or people, and otherwise exactly its master's
// current set. Two companions are reported apart: no live day row has a NULL list (the pre-063 form, which no writer
// may leave), and a live day row whose master is missing or deleted is a structure finding, not a link one. Raw SQL on
// the connection alone: nothing in server/src decides what passes. The edit harness runs the same queries.
const LINKS_CHECK = "every live day row holds its own tags and people, or exactly its series'";
const LINKS_LIST_CHECK = 'no live day row has a NULL own list';
const LINKS_SERIES_CHECK = "no live day row's series is missing or deleted";

/**
 * Every violation of the link rule and its companions, keyed by kind and day row ("tags:12"), each with its kind
 * (tags, people, list, series), the day row, its master and what it holds against its master. $userId and $fromId
 * narrow it to one account's rows from an id on (the edit harness's case); null and 0 read every row.
 *
 * @return array<string,array{kind:string,day:int,master:int,what:string}>
 */
function linkViolations(BetterCal\Infra\Db $db, ?int $userId = null, int $fromId = 0): array
{
    $pdo = $db->pdo();
    $run = static function (string $sql) use ($pdo, $userId, $fromId): array {
        $st = $pdo->prepare($sql);
        $st->execute($userId === null ? [$fromId] : [$fromId, $userId]);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    };
    $day = 'd.recurrence_parent_id IS NOT NULL AND d.recurrence_instance_utc IS NOT NULL AND d.deleted_at IS NULL AND d.id >= ?'
        . ($userId === null ? '' : ' AND d.user_id = ?');
    $out = [];
    foreach (['tags' => ['event_tags', 'tag_id'], 'people' => ['event_people', 'person_id']] as $field => [$table, $col]) {
        $rows = $run("SELECT d.id AS day, m.id AS master, d.override_fields AS own,
                (SELECT GROUP_CONCAT(x.$col ORDER BY x.$col) FROM $table x WHERE x.event_id = d.id) AS day_set,
                (SELECT GROUP_CONCAT(y.$col ORDER BY y.$col) FROM $table y WHERE y.event_id = m.id) AS series_set
            FROM events d JOIN events m ON m.id = d.recurrence_parent_id AND m.deleted_at IS NULL
            WHERE $day AND d.override_fields IS NOT NULL AND d.override_fields NOT LIKE '%\"$field\"%'
              AND (EXISTS (SELECT 1 FROM $table x WHERE x.event_id = d.id
                      AND NOT EXISTS (SELECT 1 FROM $table y WHERE y.event_id = m.id AND y.$col = x.$col))
                OR EXISTS (SELECT 1 FROM $table y WHERE y.event_id = m.id
                      AND NOT EXISTS (SELECT 1 FROM $table x WHERE x.event_id = d.id AND x.$col = y.$col)))
            ORDER BY d.id");
        foreach ($rows as $r) {
            $out["$field:{$r['day']}"] = ['kind' => $field, 'day' => (int) $r['day'], 'master' => (int) $r['master'],
                'what' => "day row {$r['day']} (own list {$r['own']}) holds $field [" . ($r['day_set'] ?? '') . "] where its series {$r['master']} holds [" . ($r['series_set'] ?? '') . ']'];
        }
    }
    foreach ($run("SELECT d.id AS day, d.recurrence_parent_id AS master FROM events d JOIN events m ON m.id = d.recurrence_parent_id AND m.deleted_at IS NULL
            WHERE $day AND d.override_fields IS NULL ORDER BY d.id") as $r) {
        $out["list:{$r['day']}"] = ['kind' => 'list', 'day' => (int) $r['day'], 'master' => (int) $r['master'], 'what' => "day row {$r['day']} of series {$r['master']} has a NULL own list"];
    }
    foreach ($run("SELECT d.id AS day, d.recurrence_parent_id AS master, m.id AS found FROM events d LEFT JOIN events m ON m.id = d.recurrence_parent_id
            WHERE $day AND (m.id IS NULL OR m.deleted_at IS NOT NULL) ORDER BY d.id") as $r) {
        $out["series:{$r['day']}"] = ['kind' => 'series', 'day' => (int) $r['day'], 'master' => (int) $r['master'],
            'what' => "day row {$r['day']} is live under series {$r['master']}, which is " . ($r['found'] === null ? 'missing' : 'deleted')];
    }
    return $out;
}

// Rule 1, provider identity, as invariants over all data (audit-155-identity, "Invariants over all data"). An instance
// at Google is its series id, its form and its key: the id of a key under a master is `<series id>_<YYYYMMDD>` when the
// master is all-day (the key is that date at 00:00:00 UTC) and `<series id>_<UTC basic time>Z` when it is timed.
// I1: every live day row with a Google id, whose master is live and has one, stores the id of its key under its
// master's form. I2: no row is all-day in a zone; and under a live all-day master no live day row's key and no skip has
// a clock. Raw SQL on the connection alone: nothing in server/src decides what passes, so the id is spelled out here
// and never asked of GoogleWriter. The edit harness runs the same queries.
const IDENTITY_CHECK = "every live day row's Google id is its key's id under its series' form";
const ZONE_CHECK = 'no all-day row is stored in a zone';
const CLOCK_CHECK = 'no day row or skip of an all-day series has a clock in its key';

/**
 * Every violation of provider identity, keyed by kind and row ("id:12", "zone:12", "clock:12", "clock:skip:7:<key>"),
 * each with its kind (id, zone, clock), the row, its master (0 for a row of its own) and what it holds. $userId and
 * $fromId narrow it to one account's rows from an id on (the edit harness's case); null and 0 read every row.
 *
 * @return array<string,array{kind:string,day:int,master:int,what:string}>
 */
function identityViolations(BetterCal\Infra\Db $db, ?int $userId = null, int $fromId = 0): array
{
    $pdo = $db->pdo();
    $run = static function (string $sql) use ($pdo, $userId, $fromId): array {
        $st = $pdo->prepare($sql);
        $st->execute($userId === null ? [$fromId] : [$fromId, $userId]);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    };
    $mine = static fn(string $t): string => "$t.id >= ?" . ($userId === null ? '' : " AND $t.user_id = ?");
    $out = [];
    foreach ($run("SELECT d.id AS day, m.id AS master, d.google_event_id AS stored, m.google_event_id AS series, m.all_day, d.recurrence_instance_utc AS k,
            CONCAT(m.google_event_id, '_', CASE WHEN m.all_day = 1 THEN DATE_FORMAT(d.recurrence_instance_utc, '%Y%m%d')
                ELSE DATE_FORMAT(d.recurrence_instance_utc, '%Y%m%dT%H%i%sZ') END) AS want
        FROM events d JOIN events m ON m.id = d.recurrence_parent_id AND m.deleted_at IS NULL AND m.google_event_id IS NOT NULL
        WHERE {$mine('d')} AND d.deleted_at IS NULL AND d.recurrence_instance_utc IS NOT NULL AND d.google_event_id IS NOT NULL
          AND d.google_event_id <> CONCAT(m.google_event_id, '_', CASE WHEN m.all_day = 1 THEN DATE_FORMAT(d.recurrence_instance_utc, '%Y%m%d')
                ELSE DATE_FORMAT(d.recurrence_instance_utc, '%Y%m%dT%H%i%sZ') END)
        ORDER BY d.id") as $r) {
        $out["id:{$r['day']}"] = ['kind' => 'id', 'day' => (int) $r['day'], 'master' => (int) $r['master'],
            'what' => "day row {$r['day']} at key {$r['k']} of " . ((int) $r['all_day'] === 1 ? 'all-day' : 'timed') . " series {$r['master']} ({$r['series']}) stores Google id {$r['stored']} where its key's id is {$r['want']}"];
    }
    foreach ($run("SELECT e.id, e.tzid, e.recurrence_parent_id AS master, e.deleted_at FROM events e WHERE {$mine('e')} AND e.all_day = 1 AND e.tzid <> 'UTC' ORDER BY e.id") as $r) {
        $out["zone:{$r['id']}"] = ['kind' => 'zone', 'day' => (int) $r['id'], 'master' => (int) ($r['master'] ?? 0),
            'what' => "all-day row {$r['id']}" . ($r['deleted_at'] !== null ? ' (deleted)' : '') . " is stored in the zone {$r['tzid']}"];
    }
    foreach ($run("SELECT d.id AS day, m.id AS master, d.recurrence_instance_utc AS k FROM events d JOIN events m ON m.id = d.recurrence_parent_id AND m.deleted_at IS NULL AND m.all_day = 1
        WHERE {$mine('d')} AND d.deleted_at IS NULL AND d.recurrence_instance_utc IS NOT NULL AND TIME(d.recurrence_instance_utc) <> '00:00:00' ORDER BY d.id") as $r) {
        $out["clock:{$r['day']}"] = ['kind' => 'clock', 'day' => (int) $r['day'], 'master' => (int) $r['master'],
            'what' => "day row {$r['day']} of all-day series {$r['master']} has the key {$r['k']}, not a midnight"];
    }
    foreach ($run("SELECT m.id AS master, j.v FROM events m, JSON_TABLE(m.exdates_json, '\$[*]' COLUMNS (v VARCHAR(64) PATH '\$')) j
        WHERE {$mine('m')} AND m.deleted_at IS NULL AND m.all_day = 1 AND m.rrule IS NOT NULL AND m.recurrence_parent_id IS NULL
          AND JSON_VALID(m.exdates_json) AND j.v NOT LIKE '% 00:00:00' ORDER BY m.id, j.v") as $r) {
        $out["clock:skip:{$r['master']}:{$r['v']}"] = ['kind' => 'clock', 'day' => 0, 'master' => (int) $r['master'],
            'what' => "all-day series {$r['master']} skips {$r['v']}, not a midnight"];
    }
    return $out;
}

/**
 * The rules over all data in the database suite (scenario, and run.php after each file): the link rule
 * (linkViolations) and provider identity (identityViolations). The violations not already standing at the last look
 * fail, under $block's labels when a block made them, else as made outside any block ($where says where they were
 * found). A block always records its six checks, pass or fail; the backstop records failures only. The connection is
 * the one run.php made for the files ($GLOBALS['__rulesDb']); without one nothing is checked.
 */
function dataRulesCheck(string $where, ?string $block, ?string $optOut): void
{
    $db = $GLOBALS['__rulesDb'] ?? null;
    if ($db === null) {
        return;
    }
    $now = linkViolations($db) + identityViolations($db);
    $new = array_diff_key($now, $GLOBALS['__rulesSeen'] ?? []);
    // What stands now is what the next look compares with: a row put right and broken again is found again.
    $GLOBALS['__rulesSeen'] = $now;
    if ($optOut !== null) {
        if ($new !== []) {
            $GLOBALS['__rulesOptedOut'][$block] = ['why' => $optOut, 'count' => count($new)];
        }
        return;
    }
    foreach ([LINKS_CHECK => ['tags', 'people'], LINKS_LIST_CHECK => ['list'], LINKS_SERIES_CHECK => ['series'],
        IDENTITY_CHECK => ['id'], ZONE_CHECK => ['zone'], CLOCK_CHECK => ['clock']] as $label => $kinds) {
        $found = array_filter($new, static fn(array $v): bool => in_array($v['kind'], $kinds, true));
        $detail = $where . ': ' . implode('; ', array_slice(array_column($found, 'what'), 0, 12)) . (count($found) > 12 ? '; and ' . (count($found) - 12) . ' more' : '');
        if ($block !== null) {
            check("$block: $label", $found === [], $detail);
        } elseif ($found !== []) {
            check($label, false, $detail);
        }
    }
}

/**
 * Rows put back by a later write (an undo, say) against the rows as they
 * were: their content equal, and each updated_at at or after the
 * original's. The write stamps a row it puts back with its own time, which
 * is right (sync clients read updated_at to see a row changed), so no
 * check compares that wall-clock column for equality across two writes.
 * $was and $now may nest rows at any depth; an updated_at holding a list
 * (stamps gathered from many rows) is compared entry by entry.
 */
function checkRestored(string $name, array $was, array $now): void
{
    $split = static function (array $value, string $path, array &$stamps) use (&$split): array {
        $out = [];
        foreach ($value as $key => $item) {
            if ($key === 'updated_at') {
                $leaves = static function (mixed $v, string $at) use (&$leaves, &$stamps): void {
                    if (!is_array($v)) {
                        $stamps[$at] = $v;
                        return;
                    }
                    foreach ($v as $i => $w) {
                        $leaves($w, "$at/$i");
                    }
                };
                $leaves($item, "$path/updated_at");
                continue;
            }
            $out[$key] = is_array($item) ? $split($item, "$path/$key", $stamps) : $item;
        }
        return $out;
    };
    [$stampsWas, $stampsNow] = [[], []];
    $contentWas = $split($was, '', $stampsWas);
    $contentNow = $split($now, '', $stampsNow);
    $earlier = [];
    foreach ($stampsWas + $stampsNow as $path => $_) {
        [$a, $b] = [$stampsWas[$path] ?? null, $stampsNow[$path] ?? null];
        if ($a === null || $b === null || (string) $b < (string) $a) {
            $earlier[] = "$path: " . var_export($a, true) . ' then ' . var_export($b, true);
        }
    }
    $detail = $contentWas !== $contentNow
        ? substr('content expected ' . var_export($contentWas, true) . ', got ' . var_export($contentNow, true), 0, 4000)
        : 'updated_at missing or earlier than the original: ' . implode('; ', array_slice($earlier, 0, 12));
    check($name, $contentWas === $contentNow && $earlier === [], $detail);
}

/** A second connection to the test database, for a transaction of its own next to the suite's. */
function otherConnection(): Db
{
    return new Db(['dsn' => (string) getenv('BC_TEST_DSN'), 'user' => (string) getenv('BC_TEST_DB_USER'), 'pass' => (string) getenv('BC_TEST_DB_PASS')]);
}

/**
 * How many deadlocks the server has broken so far, or null where it
 * doesn't say: MariaDB counts them in a status variable, MySQL in its
 * InnoDB metrics (when that metric is on). Neither is the other's.
 */
function deadlockCount(Db $db): ?int
{
    if (str_contains(strtolower((string) $db->scalar('SELECT VERSION()')), 'mariadb')) {
        $row = $db->one("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'");
        return $row === null ? null : (int) $row['Value'];
    }
    try {
        $row = $db->one("SELECT COUNT, STATUS FROM information_schema.INNODB_METRICS WHERE NAME = 'lock_deadlocks'");
    } catch (\PDOException) {
        return null;
    }
    return $row !== null && strtolower((string) $row['STATUS']) === 'enabled' ? (int) $row['COUNT'] : null;
}

/** The error code $fn refuses with, or null when it goes through. */
/**
 * A whole-series edit as the client makes it (series-model.md, The API):
 * preview, then commit the plan with every group named, the preselected
 * option unless $choices says otherwise. Anything else is patched as it is.
 */
function planned(BetterCal\Domain\Events $events, int $userId, int $id, array $in, array $choices = []): array
{
    try {
        $plan = $events->previewPatch($userId, $id, $in + ['plan' => ['choices' => $choices]]);
    } catch (BetterCal\Http\HttpError $e) {
        if ($e->errorCode !== 'preview_unavailable') {
            throw $e;
        }
        $events->patch($userId, $id, $in);
        return [];
    }
    $sel = $choices;
    foreach ($plan['groups'] as $g) {
        $sel[$g['id']] ??= $g['selected'];
    }
    $plan = $events->previewPatch($userId, $id, $in + ['plan' => ['choices' => $sel]]);
    foreach ($plan['groups'] as $g) {
        $sel[$g['id']] ??= $g['selected'];
    }
    // The commit a second after the preview, as a person's always is: a plan that depended on the second it was made
    // in would be refused here every time, not only when a boundary fell between the two (Time::$testOffsetSeconds).
    // The upgrade probes run an older release's code through this helper, whose clock has no such seam: there the
    // commit follows the preview as it comes.
    $step = property_exists(BetterCal\Support\Time::class, 'testOffsetSeconds') ? 1 : 0;
    if ($step === 1) {
        BetterCal\Support\Time::$testOffsetSeconds++;
    }
    try {
        $events->patch($userId, $id, $in + ['plan' => ['hash' => $plan['hash'], 'choices' => $sel]]);
    } finally {
        if ($step === 1) {
            BetterCal\Support\Time::$testOffsetSeconds--;
        }
    }
    return $plan;
}

/** Delete following as the client makes it: preview, then the commit with its plan (none from the first day, delete all). */
function plannedDelete(BetterCal\Domain\Events $events, int $userId, int $id, string $instanceStart): array
{
    $plan = $events->previewDelete($userId, $id, 'following', $instanceStart);
    $events->deleteEvent($userId, $id, 'following', $instanceStart, null, !empty($plan['whole']) ? null : ['hash' => $plan['hash'], 'choices' => []]);
    return $plan;
}

function refusal(callable $fn): ?string
{
    try {
        $fn();
        return null;
    } catch (HttpError $e) {
        return $e->errorCode;
    }
}

/**
 * A new account (Setup, as an install makes one): its first calendar and default. Every account has the same password,
 * hashed once per process with the product's own algorithm and options and handed to createOwner: a real hash at the
 * real cost, made once instead of for each of the suite's accounts (one hash cost 0.22 s, about three quarters of a
 * file that makes an account per scenario).
 */
function freshUser(Db $db): int
{
    static $hash = null;
    $hash ??= password_hash('correct horse battery', PASSWORD_DEFAULT);
    $u = Setup::createOwner($db, 'owner-' . bin2hex(random_bytes(4)) . '@example.test', 'correct horse battery', '', $hash);
    // Undo of a whole-series change on a Google calendar is off as shipped
    // (Settings google_series_undo, off by default until #274 rebuilds it),
    // so a new account has it off with nothing stored, as an install does.
    // A file that tests that undo says so once, at its top
    // (seriesUndoDefault(true)); the runner puts it back before the next file.
    if (seriesUndoDefault()) {
        seriesUndo($db, $u, true);
    }
    // A change to one Google event reads Google first and asks only over the
    // same field (Settings google_conflict_choice): on by default, as 1.5.7
    // ships, so a new account has it on with nothing stored. A test about the
    // off path turns it off itself (google-conflict-served.test.php).
    return $u;
}

/** Turn the google_conflict_choice switch on or off for an account (Settings::DEFAULTS). */
function conflictChoice(Db $db, int $userId, bool $on): void
{
    $settings = json_decode((string) $db->scalar('SELECT settings_json FROM users WHERE id = ?', [$userId]), true) ?: [];
    $db->update('users', ['settings_json' => json_encode(['google_conflict_choice' => $on] + $settings)], 'id = ?', [$userId]);
}

/**
 * Whether this test file's new accounts have google_series_undo on. Off, as shipped, unless the file sets it:
 * seriesUndoDefault(true) at the top of a file that tests undo of a change to all events on a Google calendar.
 */
function seriesUndoDefault(?bool $on = null): bool
{
    static $default = false;
    if ($on !== null) {
        $default = $on;
    }
    return $default;
}

/** Turn the google_series_undo switch on or off for an account (Settings::DEFAULTS). */
function seriesUndo(Db $db, int $userId, bool $on): void
{
    $settings = json_decode((string) $db->scalar('SELECT settings_json FROM users WHERE id = ?', [$userId]), true) ?: [];
    $db->update('users', ['settings_json' => json_encode(['google_series_undo' => $on] + $settings)], 'id = ?', [$userId]);
}

/** The newest journal entry's id for an account. */
function lastEntry(Db $db, int $userId): int
{
    return (int) $db->scalar('SELECT MAX(id) FROM mutations WHERE user_id = ?', [$userId]);
}

final class Domains
{
    public function __construct(
        public readonly Undo $undo,
        public readonly Calendars $calendars,
        public readonly Folders $folders,
        public readonly Events $events,
    ) {
    }
}

function domains(Db $db): Domains
{
    $undo = new Undo($db);
    return new Domains(
        $undo,
        new Calendars($db, $undo, str_repeat('t', 32)),
        new Folders($db, $undo),
        new Events($db, new Recurrence(), $undo, new Labels($db), new Filters($db, $undo, new JobQueue($db)), new Trips($db, $undo)),
    );
}

/** An event's fields for create(), an hour on a given UTC day. */
function eventAt(int $calendarId, string $title, string $day = '2026-12-08', array $more = []): array
{
    return ['calendarId' => $calendarId, 'title' => $title, 'start' => $day . 'T18:00:00+00:00', 'end' => $day . 'T19:00:00+00:00', 'allDay' => false, 'tzid' => 'UTC'] + $more;
}

/**
 * Run tests/db/child.php with $args in its own process (a second
 * connection), returning a handle; wait() for its exit code and output.
 */
final class Child
{
    /** @var resource */
    private $proc;
    /** @var array<int,resource> */
    private array $pipes = [];

    public function __construct(array $args)
    {
        $cmd = array_merge([PHP_BINARY, __DIR__ . '/child.php'], array_map('strval', $args));
        $this->proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $this->pipes);
    }

    /** @return array{0:int,1:string} */
    public function wait(): array
    {
        $out = stream_get_contents($this->pipes[1]) . stream_get_contents($this->pipes[2]);
        return [proc_close($this->proc), trim($out)];
    }
}

/** Wait until $cond() holds, at most $seconds, asking every $every seconds: for another process to reach a step. */
function waitFor(callable $cond, float $seconds = 10.0, float $every = 0.02): bool
{
    $until = microtime(true) + $seconds;
    while (microtime(true) < $until) {
        if ($cond()) {
            return true;
        }
        usleep((int) ($every * 1_000_000));
    }
    return false;
}

/** This connection's thread id on the server, for another connection to look for it in INNODB_TRX. */
function connectionId(Db $db): int
{
    return (int) $db->scalar('SELECT CONNECTION_ID()');
}

/**
 * Whether the connection with that thread id is waiting now on a lock this
 * connection's own open transaction holds. Only that is an event the two can
 * be ordered by: "that connection is in LOCK WAIT" alone was read from a
 * snapshot the server keeps of its transactions and refreshes only when
 * nobody has read it for 100ms, so a child started within 100ms of the
 * previous child's last look read that child's answer (the undo waiting on
 * the previous scenario's holder) and went on before the undo had begun;
 * the deadlock scenario then had no deadlock. A snapshot taken before this
 * transaction began cannot name it as the blocker, so a stale answer here is
 * a late one, never a wrong one. MariaDB names lock waits in
 * information_schema, MySQL 8 in performance_schema.
 */
function waitsOnMe(Db $db, int $threadId): bool
{
    $mine = '(SELECT trx_id FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id = CONNECTION_ID())';
    $sql = str_contains(strtolower((string) $db->scalar('SELECT VERSION()')), 'mariadb')
        ? "SELECT COUNT(*) FROM information_schema.INNODB_LOCK_WAITS w JOIN information_schema.INNODB_TRX r ON r.trx_id = w.requesting_trx_id
            WHERE r.trx_mysql_thread_id = ? AND w.blocking_trx_id = $mine"
        : "SELECT COUNT(*) FROM performance_schema.data_lock_waits w JOIN information_schema.INNODB_TRX r ON r.trx_id = w.REQUESTING_ENGINE_TRANSACTION_ID
            WHERE r.trx_mysql_thread_id = ? AND w.BLOCKING_ENGINE_TRANSACTION_ID = $mine";
    return (int) $db->scalar($sql, [$threadId]) > 0;
}

/**
 * Wait until the connection with that thread id is seen waiting on a lock this connection holds, at most $seconds:
 * the handshake of the concurrency tests (child.php). Asked every 150ms, past the 100ms in which the server answers
 * from its last snapshot; the poll's pace changes only how soon the wait is seen, not what is seen.
 */
function waitForWaiter(Db $db, int $threadId, float $seconds = 15.0): bool
{
    return waitFor(static fn() => waitsOnMe($db, $threadId), $seconds, 0.15);
}

/** Remove a directory this suite made under the system temp dir, with everything in it. */
function removeTree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() ? rmdir((string) $entry) : unlink((string) $entry);
    }
    rmdir($dir);
}

/**
 * An older version's server/src, from the repository's history (git
 * archive), in a directory under the system temp dir the caller removes
 * (removeTree). Throws when the history doesn't have it (a shallow clone).
 */
function oldSource(string $revision): string
{
    $dir = realpath(sys_get_temp_dir()) . '/bc-old-src-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700);
    $tar = $dir . '/src.tar';
    $run = static function (array $cmd): void {
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $said = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        if (proc_close($p) !== 0) {
            throw new \RuntimeException(implode(' ', $cmd) . ': ' . trim($said));
        }
    };
    // Named safe for this one command: a container's checkout may belong to
    // another user than the test process, and git refuses it otherwise. A
    // suite run from an exported tree with no history (the deploy's
    // snapshot) names the repository it came from in BC_TEST_REPO.
    $repo = getenv('BC_TEST_REPO') ?: dirname(__DIR__, 3);
    $run([getenv('BC_TEST_GIT') ?: 'git', '-c', 'safe.directory=' . $repo, '-C', $repo, 'archive', '--format=tar', '-o', $tar, $revision, 'server/src']);
    $run(['tar', '-xf', $tar, '-C', $dir]);
    unlink($tar);
    return $dir;
}

/**
 * Run $steps (old-version.php says how they read) through the domain
 * methods of the older version in $source (oldSource), in a process of its
 * own on this suite's database. Returns what they made, by name.
 *
 * @return array{user:int,calendar:int,series:array<string,int>,entries:array<string,int>,from:string}
 */
function oldVersion(string $source, array $steps): array
{
    $stepsFile = $source . '/steps-' . bin2hex(random_bytes(4)) . '.json';
    $outFile = $stepsFile . '.out';
    file_put_contents($stepsFile, json_encode($steps));
    $p = proc_open([PHP_BINARY, __DIR__ . '/old-version.php', $source . '/server/src', $stepsFile, $outFile], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $said = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    $status = proc_close($p);
    $out = is_file($outFile) ? json_decode((string) file_get_contents($outFile), true) : null;
    @unlink($stepsFile);
    @unlink($outFile);
    if ($status !== 0 || !is_array($out)) {
        throw new \RuntimeException('the older version stopped: ' . trim($said));
    }
    return $out;
}

/**
 * A signed-in browser session and an API key for the account, live: each
 * kind's credential, the statement that revokes it (run as another
 * request), and the refusal a write under it then gets.
 *
 * @return array<string,array{0:BetterCal\Domain\RequestAuthority,1:callable():void,2:string}>
 */
function requestCredentials(Db $db, int $userId): array
{
    $session = 'sample-session-' . bin2hex(random_bytes(8));
    $db->run('INSERT INTO sessions (token_hash, user_id, csrf, expires_at) VALUES (?, ?, ?, ?)', [hash('sha256', $session), $userId, str_repeat('c', 32), '2099-01-01 00:00:00']);
    $db->run('INSERT INTO api_tokens (user_id, name, token_hash) VALUES (?, ?, ?)', [$userId, 'Sample key', hash('sha256', $session . '-key')]);
    $tokenId = (int) $db->pdo()->lastInsertId();
    return [
        'session' => [BetterCal\Domain\RequestAuthority::credential($userId, null, $session),
            static fn() => BetterCal\Domain\RequestAuthority::during(null, fn() => $db->run('DELETE FROM sessions WHERE token_hash = ?', [hash('sha256', $session)])), 'session_revoked'],
        'API key' => [BetterCal\Domain\RequestAuthority::credential($userId, $tokenId, null),
            static fn() => BetterCal\Domain\RequestAuthority::during(null, fn() => $db->run('DELETE FROM api_tokens WHERE id = ?', [$tokenId])), 'token_revoked'],
    ];
}
