<?php

declare(strict_types=1);

namespace BetterCal\Domain;

use BetterCal\Dav\ChangeLog;
use BetterCal\Http\HttpError;
use BetterCal\Domain\Series\OwnFields;
use BetterCal\Infra\Db;
use BetterCal\Infra\FeedCredentials;
use BetterCal\Infra\HttpClient;
use BetterCal\Infra\JobQueue;
use BetterCal\Support\Limits;
use BetterCal\Support\Time;

/** ICS feed subscription: fetch, parse, and sync by (calendar_id, uid). */
final class Feeds
{
    // Timeouts now come from HttpClient (5s connect / 20s total).
    private const MAX_BYTES = 20 * 1024 * 1024;

    /**
     * What turns a feed's body into rows, beside the app's version (every
     * release reads each feed afresh once). Raise it for a change to
     * Ics::parse or sync() that ships without a new version, so a feed
     * whose body did not change is read again anyway.
     */
    private const PARSE_VERSION = 1;

    /**
     * How long a feed may go without a fetch that sends no validators and
     * parses and syncs whatever comes back: a server that answers 304 to
     * everything, or a body we keep matching, never hides a change for
     * longer than this.
     */
    private const FULL_READ_SECONDS = 86_400;

    /** The longest validator kept; a longer one is not sent back at all. */
    private const VALIDATOR_MAX = 512;

    public function __construct(
        private readonly Db $db,
        private readonly ?JobQueue $queue = null,
        private readonly ?array $cfg = null,
        // Tests only: HttpClient's transport and resolver for a feed's
        // fetch (a stand-in server answering for an invented host).
        private readonly ?\Closure $httpTransport = null,
        private readonly ?\Closure $httpResolver = null,
    ) {
    }

    /**
     * The rows every sync on this object removed while they held something
     * here alone (droppedDay's shape), its Activity entry's or not: a
     * recovery's store syncs without an entry of its own and names them in
     * its answer and its entry (takeDropped).
     *
     * @var list<array>
     */
    private array $dropped = [];

    /** What the syncs since the last call removed that held something here alone (droppedDay's shape), and forget it. */
    public function takeDropped(): array
    {
        $out = $this->dropped;
        $this->dropped = [];
        return $out;
    }

    /**
     * Force-poll a subscribed calendar now. Returns imported (upserted) count.
     * An ICS subscription is fetched and parsed here; a Google calendar goes
     * through GoogleSync, which produces the same parsed shape. Both share
     * sync() and the outcome bookkeeping below.
     */
    public function poll(int $calendarId): int
    {
        $calendar = $this->db->one('SELECT * FROM calendars WHERE id = ?', [$calendarId]);
        if ($calendar === null || $calendar['kind'] !== 'subscribed') {
            throw HttpError::badRequest('Calendar is not a feed subscription');
        }
        $google = ($calendar['provider'] ?? 'ics') === 'google';
        if (!$google && empty($calendar['source_url'])) {
            throw HttpError::badRequest('Calendar is not a feed subscription');
        }
        if (!$google) {
            // The scheduler is only an optimization. Every direct refresh and
            // already-queued job must stop here before making a network request.
            SubscriptionAuthority::assertCanPoll($this->db, $calendar);
        }
        try {
            if ($google) {
                $cfg = $this->cfg ?? config();
                return (new GoogleSync($this->db, new GoogleAuth($this->db, $cfg), $this))->poll($calendar);
            }
            $cfg = $this->cfg ?? config();
            $secret = (string) ($cfg['session_secret'] ?? '');
            $url = FeedCredentials::openSourceUrl((string) $calendar['source_url'], $secret);
            $homeTz = Settings::homeTzid($this->db, (int) $calendar['user_id']);
            // What was kept from the last read of this same address, read
            // the same way (validators, body hash): an answer that says
            // nothing changed is taken without parsing or syncing.
            $read = [
                'urlKey' => self::validatorKey($url, $secret),
                'parseKey' => self::parseKey((string) ($cfg['version'] ?? ''), $homeTz),
            ];
            $held = $this->heldRead((int) $calendar['id'], $read['urlKey'], $read['parseKey']);
            $send = [];
            if ($held !== null) {
                if ($held['etag'] !== null) {
                    $send[] = 'If-None-Match: ' . $held['etag'];
                }
                if ($held['last_modified'] !== null) {
                    $send[] = 'If-Modified-Since: ' . $held['last_modified'];
                }
            }
            $answer = $this->fetchFeed($url, $send);
            $read['etag'] = self::validator($answer['headers']['etag'] ?? null);
            $read['lastModified'] = self::validator($answer['headers']['last-modified'] ?? null);
            if ($answer['status'] === 304) {
                if ($held === null || $send === []) {
                    throw new \RuntimeException('Feed fetch failed: HTTP 304 to a request that asked for the whole feed');
                }
                // A 304 may carry the validators afresh; the ones sent stand otherwise.
                $read['etag'] ??= $held['etag'];
                $read['lastModified'] ??= $held['last_modified'];
                return $this->pollUnchanged($calendar, $held, $read);
            }
            $ics = $answer['body'];
            // Bounded before parsing, like every other ICS door (F8): the
            // refusal is recorded as this calendar's poll error, so the owner
            // sees why it stopped updating.
            $problem = Ics::budgetProblem($ics, self::MAX_BYTES, Limits::feedEventBudget());
            if ($problem !== null) {
                throw new \RuntimeException(str_replace('calendar file', 'feed', $problem) . '; it was not read');
            }
            $read['bodyHash'] = hash('sha256', $ics);
            if ($held !== null && hash_equals((string) $held['body_hash'], $read['bodyHash'])) {
                return $this->pollUnchanged($calendar, $held, $read);
            }
            $parsed = Ics::parse($ics, $homeTz, $skipped);
            $count = (new Undo($this->db))->write((int) $calendar['user_id'], function () use ($calendar, $parsed, $skipped, $read): int {
                // A token can be revoked while the remote server is answering.
                // Lock user -> token -> calendar, then reread every governing
                // field. Revocation/reset or an owner adopting the feed either
                // commits first and discards this response, or waits for sync.
                SubscriptionAuthority::lockForPoll($this->db, $calendar);
                $lock = $this->db->forUpdate();
                $current = $this->db->one('SELECT * FROM calendars WHERE id = ?' . $lock, [(int) $calendar['id']]);
                if ($current === null
                    || (string) ($current['kind'] ?? '') !== 'subscribed'
                    || (string) ($current['provider'] ?? 'ics') === 'google'
                    || empty($current['source_url'])
                ) {
                    throw HttpError::conflict('subscription_authorization_revoked', 'This calendar no longer uses this feed; the fetched response was discarded.');
                }
                SubscriptionAuthority::lockForPoll($this->db, $current);
                SubscriptionAuthority::assertCanPoll($this->db, $current);
                $count = $this->sync($current, $parsed, true, null, $skipped);
                $warning = Ics::skippedMessage($skipped);
                $this->pollSucceeded($current, count($parsed), $count, $warning);
                $this->keepRead((int) $current['id'], $read + ['eventCount' => count($parsed), 'warning' => $warning, 'fullAt' => Time::nowDb()]);
                return $count;
            });
            return $count;
        } catch (\Throwable $e) {
            if ($e instanceof HttpError && $e->errorCode === 'subscription_authorization_revoked') {
                // Paused by policy, not a broken feed: leave its last actual
                // poll health alone and let the UI show authorization state.
                throw $e;
            }
            $this->pollFailed($calendar, $e);
            throw $e;
        }
    }

    /**
     * A poll whose answer says the feed is as it was last read (a 304, or
     * the same body): the bookkeeping of a poll that worked, with the count
     * and any skipped-events warning of that read, and nothing synced.
     * Locked and rechecked as a sync is: a revocation that commits while the
     * server answers discards this answer too.
     */
    private function pollUnchanged(array $calendar, array $held, array $read): int
    {
        (new Undo($this->db))->write((int) $calendar['user_id'], function () use ($calendar, $held, $read): void {
            SubscriptionAuthority::lockForPoll($this->db, $calendar);
            $current = $this->db->one('SELECT * FROM calendars WHERE id = ?' . $this->db->forUpdate(), [(int) $calendar['id']]);
            if ($current === null
                || (string) ($current['kind'] ?? '') !== 'subscribed'
                || (string) ($current['provider'] ?? 'ics') === 'google'
                || empty($current['source_url'])
            ) {
                throw HttpError::conflict('subscription_authorization_revoked', 'This calendar no longer uses this feed; the fetched response was discarded.');
            }
            SubscriptionAuthority::lockForPoll($this->db, $current);
            SubscriptionAuthority::assertCanPoll($this->db, $current);
            $warning = $held['warning'] !== null ? (string) $held['warning'] : null;
            $this->pollSucceeded($current, (int) $held['event_count'], 0, $warning);
            $this->keepRead((int) $current['id'], $read + [
                'bodyHash' => (string) $held['body_hash'],
                'eventCount' => (int) $held['event_count'],
                'warning' => $warning,
                'fullAt' => (string) $held['full_at'],
            ]);
        });
        return 0;
    }

    /**
     * The last read of this calendar's feed, when it was of the same address
     * read the same way and recently enough read in full; null asks for the
     * whole feed (no validators sent, whatever comes back parsed and synced).
     * A row kept for another address is never used: its validators belong to
     * another server. Missing table (code ahead of migration 073): null.
     */
    private function heldRead(int $calendarId, string $urlKey, string $parseKey): ?array
    {
        try {
            $row = $this->db->one('SELECT * FROM feed_reads WHERE calendar_id = ?', [$calendarId]);
        } catch (\PDOException) {
            return null;
        }
        if ($row === null
            || !hash_equals((string) $row['url_key'], $urlKey)
            || (string) $row['parse_key'] !== $parseKey
            || Time::fromDb((string) $row['full_at'])->getTimestamp() < time() - self::FULL_READ_SECONDS
        ) {
            return null;
        }
        return $row;
    }

    /** This read, kept for the next poll in place of the last; never the address itself. */
    private function keepRead(int $calendarId, array $read): void
    {
        $row = [
            'calendar_id' => $calendarId,
            'url_key' => $read['urlKey'],
            'parse_key' => $read['parseKey'],
            'etag' => $read['etag'],
            'last_modified' => $read['lastModified'],
            'body_hash' => $read['bodyHash'],
            'event_count' => $read['eventCount'],
            'warning' => $read['warning'],
            'full_at' => $read['fullAt'],
        ];
        try {
            $this->db->run('DELETE FROM feed_reads WHERE calendar_id = ?', [$calendarId]);
            $this->db->insert('feed_reads', $row);
        } catch (\PDOException $e) {
            // Before migration 073 there is nowhere to keep it; every poll
            // reads in full, as before.
            if (str_contains($e->getMessage(), 'feed_reads')) {
                return;
            }
            throw $e;
        }
    }

    /**
     * Which address a kept read belongs to, without keeping the address (it
     * may carry credentials): keyed with the install's secret, so a copy of
     * the database does not reveal it either. Pure.
     */
    public static function validatorKey(string $url, string $sessionSecret): string
    {
        return hash_hmac('sha256', $url, 'feed-reads|' . $sessionSecret);
    }

    /**
     * The configured limits a body's parse reads (Ics::parse and the
     * Recurrence checks it calls): a description or link cut at its limit,
     * EXDATE and list values counted against theirs. A change to one reads
     * every feed afresh, as a new version does.
     */
    private const PARSE_LIMITS = ['DESCRIPTION_CHARS', 'URL_CHARS', 'EXDATE_VALUES_PER_EVENT', 'EXDATE_VALUES_PER_INPUT', 'ICS_LIST_VALUES_PER_INPUT', 'ICS_LIST_VALUES_PER_LINE'];

    /** What a body is read with besides itself: the parser's version, the Home zone and the limits the parse reads (PARSE_LIMITS). */
    public static function parseKey(string $appVersion, ?string $homeTz): string
    {
        $limits = array_map(static fn(string $name): string => $name . '=' . Limits::get($name), self::PARSE_LIMITS);
        return self::PARSE_VERSION . '|' . $appVersion . '|' . ($homeTz ?? '') . '|' . hash('sha256', implode(';', $limits));
    }

    /** A validator header as it may be sent back: one line, of bounded length, or null. Pure. */
    public static function validator(?string $value): ?string
    {
        $value = $value === null ? '' : trim($value);
        if ($value === '' || strlen($value) > self::VALIDATOR_MAX || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            return null;
        }
        return $value;
    }

    /** Bookkeeping for a poll that worked: status, stats, health, follow-up jobs. */
    public function pollSucceeded(array $calendar, int $rawCount, int $upserts, ?string $warning = null): void
    {
        $calendarId = (int) $calendar['id'];
        $now = Time::nowDb();
        $this->db->update('calendars', [
            'last_polled_at' => $now,
            'last_poll_status' => 'ok',
            'last_poll_error' => $warning,
            'last_ok_at' => $now,
        ], 'id = ?', [$calendarId]);
        $this->recordStats($calendarId, $rawCount);
        (new SystemHealth($this->db))->recordOk('feed:' . $calendarId, 'feed', (int) $calendar['user_id'], 'Feed: ' . (string) $calendar['name']);
        $health = new SystemHealth($this->db);
        if ($warning !== null) $health->recordFailure('feed-input:' . $calendarId, 'feed', (int) $calendar['user_id'], 'Skipped events: ' . (string) $calendar['name'], $warning);
        else $health->recordOk('feed-input:' . $calendarId, 'feed', (int) $calendar['user_id'], 'Skipped events: ' . (string) $calendar['name'], false);
        // New/updated feed events need background prompt-filter evaluation
        // and rank scoring (mirrors the ChangeLog hook: fired per poll).
        if ($upserts > 0 && $this->queue !== null) {
            if (!$this->queue->hasPending('geocode_sweep')) {
                $this->queue->enqueue('geocode_sweep', []);
            }
            $filterHash = 'filter-calendar:' . $calendarId;
            if (!$this->queue->hasPendingWithHash('filter_eval', $filterHash)) {
                $this->queue->enqueue('filter_eval', ['calendarId' => $calendarId, 'hash' => $filterHash]);
            }
            if (!$this->queue->hasPending('rank_events')) {
                $this->queue->enqueue('rank_events', []);
            }
        }
    }

    /** Bookkeeping for a poll that failed: status with the reason, health streak. */
    public function pollFailed(array $calendar, \Throwable $e): void
    {
        $calendarId = (int) $calendar['id'];
        // A Google calendar whose access dropped below reader was read all the same: the access line, the Review notice
        // and the calendar's settings say what changed (#281). Not a failure of the feed, so no streak, no "started
        // failing" or "recovered" line in Activity and no toast; the poll is recorded as one that reached Google.
        if ($e instanceof AccessStateException) {
            RequestAuthority::checkedTx($this->db, fn() => $this->db->update('calendars', [
                'last_polled_at' => Time::nowDb(),
                'last_poll_status' => 'ok',
                'last_poll_error' => null,
            ], 'id = ?', [$calendarId]));
            (new SystemHealth($this->db))->recordOk('feed:' . $calendarId, 'feed', (int) $calendar['user_id'], 'Feed: ' . (string) $calendar['name']);
            return;
        }
        RequestAuthority::checkedTx($this->db, fn() => $this->db->update('calendars', [
            'last_polled_at' => Time::nowDb(),
            'last_poll_status' => 'error',
            'last_poll_error' => mb_substr($e->getMessage(), 0, 2000),
        ], 'id = ?', [$calendarId]));
        // The badge says "error" while you look; this gives it a since-when,
        // a history, and eventually an email if it stays that way.
        (new SystemHealth($this->db))->recordFailure('feed:' . $calendarId, 'feed', (int) $calendar['user_id'], 'Feed: ' . (string) $calendar['name'], $e->getMessage());
    }

    /**
     * Whether a failed poll is tried again within minutes (the job queue's
     * retries) or waits for the calendar's next interval (#292). Again soon
     * only for what may pass in minutes: no answer in time, or a server
     * error (HTTP 5xx). Anything else says the feed is not there or not a
     * calendar as asked (404, 410 and every other 4xx, an answer that is
     * not a calendar, a refused connection, a name that does not resolve, a
     * calendar too large), and asking again in five minutes gets the same
     * answer. Read from the failure's words, the cause's included, as the
     * health page reads them (HealthDiagnostics).
     */
    public static function retriesSoon(\Throwable $e): bool
    {
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            $status = HealthDiagnostics::httpStatus($x->getMessage());
            if ($status !== null) {
                return $status >= 500;
            }
            if (HealthDiagnostics::timedOut($x->getMessage())) {
                return true;
            }
        }
        return false;
    }

    public function fetch(string $url): string
    {
        return $this->fetchFeed($url, [])['body'];
    }

    /**
     * A feed's answer to a GET with $headers (validators, on a poll): status,
     * body and the final hop's headers. A 304 comes back as it is, body
     * empty; any other answer is checked as a whole ICS calendar.
     *
     * @param list<string> $headers
     * @return array{status:int,body:string,headers:array<string,string>}
     */
    private function fetchFeed(string $url, array $headers): array
    {
        if (str_starts_with($url, 'webcal://')) {
            $url = 'https://' . substr($url, strlen('webcal://'));
        }
        if (!preg_match('#^https?://#i', $url)) {
            throw new \RuntimeException('Feed URL must be http(s) or webcal');
        }
        // GH #21: this used to be raw cURL with CURLOPT_FOLLOWLOCATION and no
        // address check, so a subscription URL — which the user supplies and an
        // upstream server can redirect at will — could be walked to 127.0.0.1
        // or the cloud metadata endpoint. HttpClient resolves before connecting,
        // refuses private/loopback/link-local/metadata addresses, pins cURL to
        // the vetted IP against DNS rebind, and re-vets every redirect hop.
        // Feed-shaped limits, not plugin-shaped ones: an ICS subscription is
        // legitimately large, and redirect chains through calendar providers are
        // common enough to want more than the default three.
        $http = new HttpClient(
            requestBudget: 8,
            userAgent: HttpClient::userAgentFor('ics-subscriber'),
            maxBytes: self::MAX_BYTES,
            maxRedirects: 5,
            resolver: $this->httpResolver,
            transport: $this->httpTransport,
        );
        try {
            $r = $http->get($url, $headers);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException('Feed fetch failed: ' . $e->getMessage(), 0, $e);
        }
        $body = $r['body'];
        $status = $r['status'];
        $answerHeaders = $r['headers'] ?? [];
        if ($status === 304) {
            return ['status' => 304, 'body' => '', 'headers' => $answerHeaders];
        }
        if ($status >= 400) {
            throw new \RuntimeException("Feed fetch failed: HTTP $status");
        }
        if ($body === '') {
            throw new \RuntimeException('Feed fetch failed: empty response');
        }
        if (!str_contains($body, 'BEGIN:VCALENDAR')) {
            throw new \RuntimeException('Response is not an ICS calendar');
        }
        if (!Ics::completeCalendar($body)) {
            throw new \RuntimeException('Feed fetch failed: incomplete ICS calendar');
        }
        return ['status' => $status, 'body' => $body, 'headers' => $answerHeaders];
    }

    /**
     * Does a stored column already hold this value? Numbers come back as
     * strings, and JSON columns come back reformatted by MySQL ('["a", "b"]'),
     * so those compare by what they say. Comparing JSON as text made every
     * series with two or more skipped dates "change" on every poll. Pure.
     */
    public static function sameValue(string $col, mixed $current, mixed $value): bool
    {
        if ($current !== null && in_array($col, ['all_day', 'recurrence_parent_id'], true)) {
            $current = (int) $current;
        }
        if ($col === 'exdates_json' && $current !== null && $value !== null) {
            try {
                return Recurrence::decodeExdates($current) == Recurrence::decodeExdates($value);
            } catch (\InvalidArgumentException) {
                // A legacy over-limit row is deliberately not decoded. Treat
                // it as changed so a safe value from the feed can repair it.
                return false;
            }
        }
        if ($col === 'invite_json' && $current !== null && $value !== null
            && json_decode((string) $current, true) == json_decode((string) $value, true)) {
            return true;
        }
        return $current === $value || (string) $current === (string) $value;
    }

    /**
     * Whether a sync's changes carry a new answer to a Google-synced
     * invitation that should clear a Planned/Maybe chosen by hand, so the
     * answer decides again (Events::relationship). Pure; unit-tested.
     *
     * @param array<string,mixed> $current the stored row
     * @param array<string,mixed> $changed the columns this sync changes
     */
    public static function answerResetsChoice(array $current, array $changed): bool
    {
        return array_key_exists('invite_json', $changed)
            && in_array((string) ($current['attendance'] ?? 'none'), ['going', 'interested'], true)
            && Events::googleAnswer(['invite_json' => $current['invite_json'] ?? null]) !== Events::googleAnswer(['invite_json' => $changed['invite_json']]);
    }

    /**
     * The own fields of an edited day that no feed carries: what is held
     * here alone. The place is a field too (Own Fields: its text with its
     * coordinates): a feed carries its text, never its coordinates, so a
     * day's picked coordinates are held here alone while it shows the text
     * they were picked for (heldHere), and a new text clears them, as it
     * does on every feed row. The one list (OwnFields::HELD_HERE).
     */
    private const HELD_HERE_FIELDS = OwnFields::HELD_HERE;

    /** The place's columns no feed carries: its coordinates and where they came from (OwnFields::COORDINATE_COLUMNS). */
    private const COORDINATE_COLUMNS = OwnFields::COORDINATE_COLUMNS;

    /**
     * What an edited day holds here alone, of the fields it owns ($own),
     * as $row stands: the HELD_HERE_FIELDS it owns, and its place while it
     * owns it with coordinates (the part of the place no feed carries).
     * What refers to the row (OwnFields::references) is read apart. Pure.
     *
     * @param list<string> $own
     * @return list<string>
     */
    public static function heldHere(array $own, array $row): array
    {
        $held = array_values(array_intersect($own, self::HELD_HERE_FIELDS));
        if (in_array('location', $own, true) && ($row['location_lat'] ?? null) !== null && ($row['location_lng'] ?? null) !== null) {
            $held[] = 'location';
        }
        return OwnFields::normalize($held);
    }

    /**
     * What a row of a series keeps when the feed's record of its day stops
     * holding anything of its own (it changes to hold nothing, goes, or
     * never existed): the fields it owns that are held here alone, its
     * picked coordinates while it shows the place text they were picked for
     * (heldHere, as $row stands, so a row already following its series
     * reads with the series' text), and what refers to it
     * (OwnFields::references). Null when it keeps nothing: an ordinary
     * occurrence again, no row. The one retention function: the sync's
     * removal loop (a delta, a whole read and the 410 reset alike, each
     * through sync) and recovery (rewind, Finish and Put back, whose stores
     * go through sync too, and whose rows a store made are judged here)
     * call it; nothing else decides what an edited day keeps.
     *
     * @param ?list<string> $own the row's own list (default: as stored on it)
     * @return array{fields:list<string>, refs:list<string>}|null
     */
    public static function retained(Db $db, array $row, ?array $own = null): ?array
    {
        if (($row['recurrence_instance_utc'] ?? null) === null) {
            return null;
        }
        $id = (int) ($row['id'] ?? 0);
        $fields = self::heldHere($own ?? OwnFields::stored($row), $row);
        $refs = $id > 0 ? (OwnFields::references($db, [$id])[$id] ?? []) : [];
        return $fields === [] && $refs === [] ? null : ['fields' => $fields, 'refs' => $refs];
    }

    /**
     * Whether the feed's record of an edited day holds something of its
     * own: a field it owns that a feed carries, or a guest list other than
     * its series'. A place is the record's by its text alone: one showing
     * its series' text, now ($series) or before this poll ($was), is the
     * series' text with coordinates of its own, which no record carries (a
     * delta lists a stored copy of such a day, never the series' new text
     * on it). Pure.
     *
     * @param list<string> $own
     */
    public static function recordHolds(array $own, array $row, array $series, ?array $was = null): bool
    {
        $text = (string) ($row['location'] ?? '');
        foreach ($own as $field) {
            if (in_array($field, self::HELD_HERE_FIELDS, true)
                || ($field === 'location' && ($text === (string) ($series['location'] ?? '') || ($was !== null && $text === (string) ($was['location'] ?? ''))))) {
                continue;
            }
            return true;
        }
        return ($row['invite_json'] ?? null) !== null && !self::sameValue('invite_json', $series['invite_json'] ?? null, $row['invite_json']);
    }

    /**
     * $row as it follows its series ($target, ofSeries): a place's text and
     * the coordinates picked for it are one value, so coordinates the
     * target carries with its text are taken with it, and a new text that
     * comes without them clears the row's. Pure.
     */
    public static function followed(array $row, array $target): array
    {
        $after = array_merge($row, $target);
        if (array_key_exists('location', $target) && (string) ($row['location'] ?? '') !== (string) ($target['location'] ?? '')) {
            foreach (self::COORDINATE_COLUMNS as $col) {
                if (!array_key_exists($col, $target)) {
                    $after[$col] = null;
                }
            }
        }
        return $after;
    }

    /**
     * A day's row made to follow its series ($master) in every field it
     * does not own ($own), as Own Fields says a day does: each content
     * field at the series' value, a place's text and coordinates as one
     * value (followed), and its tags and people as the series' links. The
     * one composition of a row following its series that a restore or a
     * recovery applies (Undo's undo of a series change, Finish's rows kept
     * since); what places the day is its caller's. $fields limits it to
     * those fields (a restore's: the ones it put back on the series; null
     * for every field). Returns whether it changed anything.
     *
     * @param list<string> $own
     * @param ?list<string> $fields
     */
    public static function followSeries(Db $db, array $row, array $master, array $own, ?array $fields = null): bool
    {
        $id = (int) $row['id'];
        $set = [];
        foreach (OwnFields::COLUMNS as $field => $cols) {
            if (in_array($field, $own, true) || ($fields !== null && !in_array($field, $fields, true))) {
                continue;
            }
            foreach ($cols as $col) {
                if (array_key_exists($col, $master)) {
                    $set[$col] = $master[$col];
                }
            }
        }
        $after = self::followed($row, $set);
        $changed = array_values(array_filter(array_keys($after), static fn(string $c): bool => array_key_exists($c, $row) && !Undo::same($row[$c], $after[$c])));
        if ($changed !== []) {
            $db->update('events', array_intersect_key($after, array_flip($changed)), 'id = ?', [$id]);
        }
        // Its tags and people: the one function every writer uses (OwnFields::follow).
        $links = array_values(array_filter(array_keys(OwnFields::LINKS),
            static fn(string $f): bool => !in_array($f, $own, true) && ($fields === null || in_array($f, $fields, true))));
        $linked = $links !== [] && OwnFields::follow($db, (int) $master['id'], [$id], $links) !== [];
        return $changed !== [] || $linked;
    }

    /**
     * An edited row's own fields: its list, through the one reader of a
     * stored list (OwnFields::stored). $master is no longer read: a row's
     * list is what it owns.
     *
     * @return list<string>
     */
    public function ownOf(array $row, array $master): array
    {
        unset($master);
        return OwnFields::stored($row);
    }

    /**
     * The own list of a day's row once a record from elsewhere is written
     * to it (series-model.md, Rows from Elsewhere): for a row stored under
     * its series, by what the record changed (OwnFields::afterSync); for a
     * row never seen, by equality with its series. A row held before its
     * series (a day with no parent: the calendar knew one occurrence, and
     * its series arrives now) was never read against a series, so its list
     * says nothing: every field is read by equality with the series as
     * stored now, its tags and people included (ownUnder), and what was
     * given to it here is its own. The one reading for a poll and a CalDAV
     * PUT.
     *
     * @param ?array<string,mixed> $current the row as stored, null for a new one
     * @param array<string,mixed> $columns what the record writes
     * @param array<string,mixed> $master the series' values as the list brings them
     * @param ?int $masterId the series' row, as the list has written it
     * @return list<string>
     */
    public function ownAfter(?array $current, array $columns, array $master, ?int $masterId): array
    {
        if ($current !== null && self::heldBeforeSeries($current) && $masterId !== null
            && ($series = $this->db->one('SELECT * FROM events WHERE id = ?', [$masterId])) !== null) {
            return $this->ownUnder(array_merge($current, $columns), $series);
        }
        return OwnFields::afterSync($current, $current === null ? $columns : array_merge($current, $columns), $master);
    }

    /** A day's row held before its series: a key, and no series above it. Pure. */
    public static function heldBeforeSeries(array $row): bool
    {
        return ($row['recurrence_instance_utc'] ?? null) !== null && ($row['recurrence_parent_id'] ?? null) === null;
    }

    /**
     * What a day's row held before its series owns once that series stands
     * above it: what a row never seen under a series owns, by equality
     * with it (OwnFields::infer, the reading afterSync gives a new row),
     * since whatever list it has was written with no series to read it
     * against. So: the fields that differ from the series, its tags and
     * people compared as sets.
     *
     * @return list<string>
     */
    private function ownUnder(array $row, array $series): array
    {
        $of = fn(string $table, string $col, int $id): array => array_map('intval', array_column($this->db->all("SELECT `$col` FROM `$table` WHERE event_id = ? ORDER BY `$col`", [$id]), $col));
        return OwnFields::infer($row, $series, $of('event_tags', 'tag_id', (int) $row['id']), $of('event_tags', 'tag_id', (int) $series['id']),
            $of('event_people', 'person_id', (int) $row['id']), $of('event_people', 'person_id', (int) $series['id']));
    }

    /**
     * A following row whose image another row holds ($holderId) gives that
     * row what it holds here alone ($held; $source as it follows its
     * series): its tags and people are added to the holder's; its
     * reminders, answer and icon are taken where the holder owns none; its
     * coordinates where the holder owns no place and shows the same text;
     * what refers to it (trip links, duplicate decisions, plugin data) is
     * moved to the holder where that names nothing twice. The holder owns
     * what it took.
     *
     * @param list<string> $held
     */
    private function mergeInto(array $source, int $holderId, array $held, ?array $series): void
    {
        $sourceId = (int) $source['id'];
        $holder = $this->db->one('SELECT * FROM events WHERE id = ?', [$holderId]);
        if ($holder === null) {
            return;
        }
        $own = $this->ownOf($holder, $series ?? $holder);
        $set = [];
        $taken = [];
        foreach (['tags' => ['event_tags', 'tag_id'], 'people' => ['event_people', 'person_id']] as $field => [$table, $col]) {
            if (in_array($field, $held, true)) {
                $this->db->run($this->db->insertIgnore() . " INTO $table (event_id, $col) SELECT ?, $col FROM $table WHERE event_id = ?", [$holderId, $sourceId]);
                $taken[] = $field;
            }
        }
        foreach (['reminders' => 'reminders_json', 'attendance' => 'attendance', 'icon' => 'icon'] as $field => $col) {
            if (in_array($field, $held, true) && !in_array($field, $own, true)) {
                $set[$col] = $source[$col] ?? null;
                $taken[] = $field;
            }
        }
        if (in_array('location', $held, true) && !in_array('location', $own, true) && (string) ($holder['location'] ?? '') === (string) ($source['location'] ?? '')) {
            foreach (self::COORDINATE_COLUMNS as $col) {
                $set[$col] = $source[$col] ?? null;
            }
            $taken[] = 'location';
        }
        foreach ($this->db->all('SELECT * FROM event_links WHERE event_id = ? OR container_id = ?', [$sourceId, $sourceId]) as $link) {
            $container = (int) $link['container_id'] === $sourceId ? $holderId : (int) $link['container_id'];
            $event = (int) $link['event_id'] === $sourceId ? $holderId : (int) $link['event_id'];
            if ($container !== $event && $this->db->scalar('SELECT id FROM event_links WHERE container_id = ? AND event_id = ?', [$container, $event]) === null) {
                $this->db->run('UPDATE event_links SET container_id = ?, event_id = ? WHERE id = ?', [$container, $event, (int) $link['id']]);
            }
        }
        foreach ($this->db->all("SELECT * FROM event_duplicates WHERE (event_a = ? OR event_b = ?) AND status IN ('linked', 'dismissed')", [$sourceId, $sourceId]) as $pair) {
            $other = (int) $pair['event_a'] === $sourceId ? (int) $pair['event_b'] : (int) $pair['event_a'];
            [$a, $b] = [min($holderId, $other), max($holderId, $other)];
            if ($other !== $holderId && $this->db->scalar('SELECT id FROM event_duplicates WHERE event_a = ? AND event_b = ?', [$a, $b]) === null) {
                $this->db->run('UPDATE event_duplicates SET event_a = ?, event_b = ? WHERE id = ?', [$a, $b, (int) $pair['id']]);
            }
        }
        foreach ($this->db->all('SELECT plugin_id, k FROM event_plugin_data WHERE event_id = ?', [$sourceId]) as $data) {
            if ($this->db->scalar('SELECT event_id FROM event_plugin_data WHERE event_id = ? AND plugin_id = ? AND k = ?', [$holderId, $data['plugin_id'], $data['k']]) === null) {
                $this->db->run('UPDATE event_plugin_data SET event_id = ? WHERE event_id = ? AND plugin_id = ? AND k = ?', [$holderId, $sourceId, $data['plugin_id'], $data['k']]);
            }
        }
        if ($taken !== []) {
            $set['override_fields'] = OwnFields::encode(array_merge($own, $taken));
        }
        if ($set !== []) {
            $this->db->update('events', $set + ['updated_at' => Time::nowDb()], 'id = ?', [$holderId]);
        }
    }

    /**
     * A row of its series (an edited day the feed holds no record of its
     * own for) as the series, after this poll, has it: null for a day the
     * series no longer has, else the columns it takes from the series:
     * every field a feed carries (title, place text, notes, link, status,
     * all-day, zone, the guest list, and the time: its key and its series'
     * length from there) and every series column (Model::SERIES_COLUMNS:
     * the trip and floating flags), which no edited day owns.
     *
     * Its day is asked by identity first and by the day second. A key the
     * series' own expansion still yields, in the form the key was written
     * in, is that occurrence, whatever else of the series changed (its
     * zone with no instant moving, its start along its own pattern): the
     * row stays at its key, or is gone when that occurrence is skipped. A
     * key that names no occurrence any more moves to its image, the series'
     * one occurrence on the day the key showed under the series as it was
     * (a new clock time for the whole series, or a change between timed
     * and all-day, moves the day's row with it); a day with none, or
     * several, is gone.
     * A rule the expander can't read keeps the row at its key, its other
     * fields refreshed: it can't be told whether the day is still there.
     * Pure.
     *
     * @param array<string,mixed> $row the edited day's row
     * @param array<string,mixed>|null $was its series' row before this poll
     * @param array<string,mixed> $series its series' row after it
     * @return array<string,mixed>|null
     */
    public static function ofSeries(array $row, ?array $was, array $series): ?array
    {
        $key = (string) $row['recurrence_instance_utc'];
        $allDay = (int) ($series['all_day'] ?? 0) === 1;
        $target = [
            'title' => $series['title'],
            'description' => $series['description'],
            'location' => $series['location'],
            'url' => $series['url'],
            'status' => $series['status'],
            'show_as' => $series['show_as'],
            'all_day' => $allDay ? 1 : 0,
            'tzid' => $series['tzid'],
        ];
        if (array_key_exists('invite_json', $series)) {
            $target['invite_json'] = $series['invite_json'];
        }
        $target += array_intersect_key($series, \BetterCal\Domain\Series\Model::SERIES_COLUMNS);
        if (empty($series['rrule'])) {
            return null;
        }
        // The id Google knows the day by wherever it is placed: its key
        // under the series' form now (googleIdAt), derived every time,
        // since a form change at a key that stays changes the id too.
        $placed = static function (array $target, string $at) use ($row, $series): array {
            if (($id = self::googleIdAt($row, $series, $at)) !== null) {
                $target['google_event_id'] = $id;
            }
            return $target;
        };
        $calcOf = static function (?array $r): ?\BetterCal\Domain\Series\Calc {
            if ($r === null || empty($r['rrule'])) {
                return null;
            }
            try {
                $calc = \BetterCal\Domain\Series\Calc::fromRow($r);
                return $calc->expandable() ? $calc : null;
            } catch (\InvalidArgumentException | \BetterCal\Domain\Series\WalkIncomplete) {
                return null;
            }
        };
        $calc = $calcOf($series);
        if ($calc === null) {
            return $placed($target, $key);
        }
        try {
            $skips = Recurrence::decodeExdates($series['exdates_json'] ?? null);
        } catch (\InvalidArgumentException) {
            $skips = [];
        }
        try {
            // By identity first, by the day second. A key that still names
            // an occurrence of the series, in the form it was written in,
            // is that occurrence: the other end's name for it (the series,
            // the form and the key) has not changed, whatever local date it
            // had under the series' old zone (19:00 in New York and 00:00
            // UTC are one instant on two dates). The row is there, or gone
            // when that occurrence is skipped. A change of form changes
            // every name, so it goes by the day.
            $named = ($was === null || ((int) ($was['all_day'] ?? 0) === 1) === $allDay)
                && in_array($key, $calc->keysOn($calc->dnOf($key)), true);
            $dn = ($calcOf($was) ?? $calc)->dnOf($key);
            $on = array_values(array_diff($named ? [$key] : $calc->keysOn($dn), $skips));
        } catch (\BetterCal\Domain\Series\WalkIncomplete) {
            return $placed($target, $key);
        }
        $at = in_array($key, $on, true) ? $key : (count($on) === 1 ? $on[0] : null);
        if ($at === null) {
            return null;
        }
        $length = max(0, Time::fromDb((string) $series['end_utc'])->getTimestamp() - Time::fromDb((string) $series['start_utc'])->getTimestamp());
        $target['recurrence_instance_utc'] = $at;
        $target['start_utc'] = $at;
        $target['end_utc'] = Time::toDb(Time::fromDb($at)->modify('+' . $length . ' seconds'));
        return $placed($target, $at);
    }

    /**
     * The id Google knows a day by: its series id, its form and its
     * occurrence (GoogleWriter::instanceId). A day's row Google knows ($row
     * has an id there) placed at occurrence $at of $series is that
     * occurrence's instance there, in the series' form as it is now, never
     * the id it carried from the occurrence, the form or the series it
     * left. Derived whenever a row is placed, not only when its key moves:
     * a series made all-day keeps a day at 00:00 UTC on its key while its id
     * changes form. The one derivation every place that places a day uses
     * (a poll, ofSeries; a change for all events and a split, SeriesPlans;
     * an undo placing a day, Undo::overCurrent). Null for a row or series
     * Google doesn't know. Pure.
     */
    public static function googleIdAt(array $row, array $series, string $at): ?string
    {
        if (empty($row['google_event_id']) || empty($series['google_event_id'])) {
            return null;
        }
        return GoogleWriter::instanceId((string) $series['google_event_id'], $at, (int) ($series['all_day'] ?? 0) === 1);
    }

    /**
     * A row a poll or a recovery removes while it held something here
     * alone, named for its Activity entry (decision A5, the one naming of
     * a removal for the sync and recovery): its row id, the date it showed,
     * its title, what it held here ($held, and what referred to it, $refs)
     * and why it went: 'gone' (its series no longer has the day), 'merged'
     * (another row holds the day, and took what it held) or 'deleted' (the
     * event or its whole series is no longer in the calendar). Pure.
     *
     * The date of an edited day is the day its key names, and a key names a
     * day only under the series it was written in: its date for an all-day
     * series, its local date in the series' zone for a timed one (Time::
     * dayOf), never under the row's own form or zone, which a timed day of
     * an all-day series or a whole day of a timed one has otherwise. So the
     * caller gives $series, the series' row the key was written under (as
     * it was before a poll changed it). An event of its own or a series'
     * master has no key and no series ($series null): its date is its own
     * start's, in its own form and zone.
     *
     * @param array<string,mixed>|null $series the row's series as its key was written under, null for a row with no key
     * @param list<string> $held
     * @param list<string> $refs
     * @return array{id:int,title:string,day:string,held:list<string>,why:string}
     */
    public static function droppedDay(array $row, ?array $series, array $held, array $refs, string $why): array
    {
        $words = ['location' => 'its coordinates', 'reminders' => 'its reminders', 'attendance' => 'its answer', 'tags' => 'its tags', 'people' => 'its people', 'icon' => 'its icon'];
        $named = array_values(array_intersect_key($words, array_flip($held)));
        if ($refs !== []) {
            $named[] = 'what refers to it';
        }
        $key = $row['recurrence_instance_utc'] ?? null;
        $day = $key !== null && $series !== null ? Time::keyDay((string) $key, $series)
            : Time::dayOf(Time::fromDb((string) ($key ?? $row['start_utc'])), (int) ($row['all_day'] ?? 0) === 1, (string) ($row['tzid'] ?: 'UTC'));
        return ['id' => (int) $row['id'], 'title' => (string) $row['title'], 'day' => $day, 'held' => $named, 'why' => $why];
    }

    /**
     * The removed rows named in words (droppedDay's shape), grouped by why
     * they went: the days gone, the days kept on another row, the events
     * deleted. A poll's Activity entry puts them after its count; a
     * recovery's answer gives them as a difference.
     */
    public static function droppedWords(array $days): string
    {
        $groups = [];
        foreach (['gone' => ['its repeating event no longer has that day', 'their repeating events no longer have those days'],
            'merged' => ['kept on the row its day already has', 'kept on the rows their days already have'],
            'deleted' => ['it is no longer in the calendar', 'they are no longer in the calendar']] as $why => [$one, $many]) {
            $these = array_values(array_filter($days, static fn(array $d): bool => $d['why'] === $why));
            if ($these === []) {
                continue;
            }
            $named = array_map(static function (array $d): string {
                $held = $d['held'];
                $last = array_pop($held);
                $list = $held === [] ? (string) $last : implode(', ', $held) . ' and ' . $last;
                return "'" . $d['title'] . "' on " . $d['day'] . ($last === null ? '' : ' with ' . $list);
            }, array_slice($these, 0, 3));
            $more = count($these) - count($named);
            $groups[] = implode('; ', $named) . ($more > 0 ? '; ' . $more . ' more' : '') . ': ' . (count($these) === 1 ? $one : $many);
        }
        return implode('; ', $groups);
    }

    /**
     * What a whole event (a series' master, or an event of its own) holds
     * here alone, as it stands: the HELD_HERE_FIELDS with a value, and its
     * coordinates. What refers to it is read apart.
     *
     * @return list<string>
     */
    private function heldByEvent(array $row): array
    {
        $id = (int) $row['id'];
        $held = [];
        if (($row['reminders_json'] ?? null) !== null) {
            $held[] = 'reminders';
        }
        if ((string) ($row['attendance'] ?? 'none') !== 'none') {
            $held[] = 'attendance';
        }
        if ((string) ($row['icon'] ?? '') !== '') {
            $held[] = 'icon';
        }
        if ($this->db->scalar('SELECT 1 FROM event_tags WHERE event_id = ? LIMIT 1', [$id]) !== null) {
            $held[] = 'tags';
        }
        if ($this->db->scalar('SELECT 1 FROM event_people WHERE event_id = ? LIMIT 1', [$id]) !== null) {
            $held[] = 'people';
        }
        if (($row['location_lat'] ?? null) !== null && ($row['location_lng'] ?? null) !== null) {
            $held[] = 'location';
        }
        return OwnFields::normalize(array_values(array_intersect($held, array_merge(self::HELD_HERE_FIELDS, ['location']))));
    }

    /**
     * Where a parsed event comes from, and what each source writes beyond
     * what every source does: whether its alarms are the event's reminders.
     * A feed's and Google's are not: reminders on their events are held
     * here (like tags), and a feed's VALARMs must not overwrite them on
     * every poll. A CalDAV client's and an imported file's are: an alarm set
     * in a phone's calendar app becomes the event's own reminder, as an
     * import's does (#287).
     */
    public const FROM_FEED = 'feed';
    public const FROM_CALDAV = 'caldav';
    public const FROM_IMPORT = 'import';
    private const SOURCES = [
        self::FROM_FEED => ['reminders' => false],
        self::FROM_CALDAV => ['reminders' => true],
        self::FROM_IMPORT => ['reminders' => true],
    ];

    /**
     * The event columns a parsed VEVENT (Ics::parse's shape, which Google's
     * sync produces too) writes, with $parentId as an edited day's master.
     * The one mapping from the parsed shape to a row, for every source
     * (SOURCES): a feed's or Google's poll, a CalDAV client's PUT, a file
     * imported, and a writer that makes a row the sync would have (an
     * edited day of a Google series that holds only local things). Pure.
     *
     * $shown is the row as the source last had it: the stored row a record
     * is for, else, for a day with no row, its series, else null (a new
     * event). A source whose alarms are reminders writes them only where
     * they differ from the ones that row is written out with (Ics::
     * buildEvent: its own list, or none for a row that follows the
     * calendar's defaults or has none), since a client sends back what it
     * was given: equal alarms leave the row's own value, so a row that
     * follows the calendar's defaults keeps following them. Different
     * alarms are the event's own list, and none at all is an explicit none.
     *
     * $floatTimed is the calendar's preset for new timed events (an import
     * into it): a timed event floats where it has no zone, or where the
     * preset says so.
     */
    public static function columnsOf(array $ev, ?int $parentId, string $from = self::FROM_FEED, ?array $shown = null, bool $floatTimed = false): array
    {
        $source = self::SOURCES[$from] ?? throw new \LogicException("no such source of events: $from");
        $columns = [
            'title' => $ev['title'],
            // Cleaned on the way in like every other source (#58):
            // only allowlisted HTML is ever stored.
            'description' => Sanitize::description($ev['description']),
            'location' => $ev['location'],
            'url' => $ev['url'],
            'start_utc' => $ev['start_utc'],
            'end_utc' => $ev['end_utc'],
            'all_day' => $ev['all_day'],
            'tzid' => $ev['tzid'],
            'rrule' => $ev['rrule'],
            'exdates_json' => $ev['exdates'] === [] ? null : json_encode($ev['exdates']),
            'status' => $ev['status'],
            'show_as' => $ev['show_as'],
            'recurrence_instance_utc' => $ev['recurrence_instance_utc'],
            'recurrence_parent_id' => $ev['recurrence_instance_utc'] !== null ? $parentId : null,
        ];
        if (array_key_exists('google_event_id', $ev)) {
            $columns['google_event_id'] = $ev['google_event_id'];
        }
        // A time with no zone floats (#167), and one given a zone no longer
        // does. Google's rows carry no flag, so a Google sync keeps the one
        // set here.
        if (array_key_exists('floating', $ev) || $floatTimed) {
            $columns['floating'] = (int) $ev['all_day'] !== 1 && ((int) ($ev['floating'] ?? 0) === 1 || $floatTimed) ? 1 : 0;
        }
        if (array_key_exists('invite_json', $ev)) {
            $columns['invite_json'] = $ev['invite_json'];
        }
        if ($source['reminders'] && array_key_exists('reminders', $ev)) {
            $alarms = self::alarmMinutes($ev['reminders']);
            $columns['reminders_json'] = $shown !== null && $alarms === self::alarmMinutes(Reminders::decode($shown['reminders_json'] ?? null) ?? [])
                ? ($shown['reminders_json'] ?? null)
                : ($alarms === [] && $shown === null ? null : json_encode(array_map(static fn(int $m): array => ['minutes' => $m], $alarms)));
        }
        return $columns;
    }

    /**
     * The alarms a list of reminders is written out and read back as: each
     * one's minutes before the start, once, in order, as Ics::parse reads
     * the VALARMs Ics::buildEvent writes. Pure.
     *
     * @param list<mixed> $reminders
     * @return list<int>
     */
    private static function alarmMinutes(array $reminders): array
    {
        $out = [];
        foreach ($reminders as $r) {
            if (is_array($r) && isset($r['minutes']) && is_numeric($r['minutes']) && (int) $r['minutes'] >= 0 && (int) $r['minutes'] <= Reminders::MAX_MINUTES) {
                $out[(int) $r['minutes']] = true;
            }
        }
        $out = array_keys($out);
        sort($out);
        return $out;
    }

    /**
     * Where the day rows of a series stand under the series as a list
     * brings it ($series): for each key a record of the list may have, the
     * stored row that record is for. While the series keeps its form
     * (timed, or all-day) a key names the same instance at the other end as
     * it does here (Google's id for an instance is its series, the form and
     * the key; a RECURRENCE-ID is a date-time or a date), so a row stands
     * at its own key, whatever else the series changed. When the form
     * changes, every name changes with it and an equal key decides nothing:
     * a timed key is a UTC instant and an all-day key a date at 00:00 UTC,
     * the same local day at UTC and east of it and different days west of
     * it (19:00 in New York on the 6th has the key of the all-day 7th). A
     * row then stands at its image (ofSeries: the series' one occurrence on
     * the day its key showed under the series as it was), or nowhere when
     * the series no longer has its day.
     *
     * `at` is key => row. `leaving` is the rows that stand at another key
     * than their own, or nowhere: keys are unique per calendar, uid and
     * key, so they let go of theirs (Events::parkInstanceKeys) before any
     * record is written, and each ends with the key it is given or is
     * removed. Where several rows stand at one key, a row standing at its
     * own key is the one found there, as the first to claim a day holds it
     * (sync, below); then a live row before a deleted one, then by id.
     *
     * The one answer to "which stored row is this record's" for every list
     * rows are matched against: a feed's or Google's (sync) and a CalDAV
     * client's PUT (CalendarBackend::putObject). Pure.
     *
     * @param list<array<string,mixed>> $rows the series' day rows as stored
     * @param array<string,mixed> $was the series' row as stored
     * @param array<string,mixed> $series the series' row as the list leaves it
     * @return array{at: array<string,array<string,mixed>>, leaving: list<array<string,mixed>>}
     */
    public static function standing(array $rows, array $was, array $series): array
    {
        $reformed = ((int) ($was['all_day'] ?? 0) === 1) !== ((int) ($series['all_day'] ?? 0) === 1);
        $at = [];
        $leaving = [];
        $images = [];
        foreach ($rows as $row) {
            $key = (string) $row['recurrence_instance_utc'];
            $to = $key;
            if ($reformed) {
                $image = self::ofSeries($row, $was, $series);
                $to = $image === null ? null : (string) ($image['recurrence_instance_utc'] ?? $key);
            }
            if ($to === $key) {
                $at[$key] = $row;
                continue;
            }
            $leaving[] = $row;
            if ($to !== null) {
                $images[] = [$to, $row];
            }
        }
        usort($images, static fn(array $a, array $b): int => [($a[1]['deleted_at'] ?? null) !== null, (int) $a[1]['id']] <=> [($b[1]['deleted_at'] ?? null) !== null, (int) $b[1]['id']]);
        foreach ($images as [$to, $row]) {
            $at[$to] ??= $row;
        }
        return ['at' => $at, 'leaving' => $leaving];
    }

    /**
     * What becomes of the stored rows once a list's records are written:
     * the one function for every list rows are matched against, a feed's or
     * Google's (sync) and a CalDAV client's PUT (CalendarBackend::
     * putObject). A stored day's row no record was given to is never simply
     * removed (series-model.md, Rows from Elsewhere; decisions.md, "A
     * feed's change to a day keeps what is held here"):
     *
     * A row whose event or series the list no longer has goes, named with
     * what it held here alone. Every day's row of a series the list still
     * has is brought up to its series, whoever made it (created_via is
     * provenance only). While the list's record for the day holds something
     * of its own (a field: title, place text, notes, link, status, date,
     * time, length, all-day; or a guest list of its own), the record
     * decides those, as written before this. Otherwise (no record, a record
     * equal to its series, or a delta's stored copy, which says nothing new)
     * the row keeps exactly what is held here alone (heldHere: tags,
     * people, reminders, an answer, an icon, picked coordinates, and what
     * refers to it) and takes the series' values for everything else
     * (ofSeries), its key moving to its image. Then:
     *  - the series no longer has its day: the row goes, named with what
     *    it held;
     *  - another row already holds its image (the list's record of that
     *    day, a row that stays, or another row moving there): what it holds
     *    goes to that row and it goes, named as kept on that day's row;
     *  - it holds nothing: it is an ordinary occurrence again, no row.
     * A day's row held before its series (no parent) is a day of the series
     * the list brings for it, read by equality with that series as a row
     * never seen is, and put under it when it stays.
     *
     * $seriesOf answers for a row: `seen` (the list has the series this
     * day's row is of), `was` (that series as stored before the list) and
     * `series` (as stored now). $rows are the rows as stored before the
     * list; a caller that lets its records decide their rows whatever they
     * hold (a PUT) leaves those rows out.
     *
     * @param iterable<array<string,mixed>> $rows
     * @param array<int,true> $given the rows a record of the list was given to, by id
     * @param list<int> $written the rows the list's records changed, read again here
     * @param callable(array<string,mixed>): array{seen:bool,was:?array,series:?array} $seriesOf
     * @param ?string $uid the one uid the rows are of, when the caller has one
     * @return array{touches:list<array{0:string,1:string}>, uids:array<string,true>, removed:int, updated:list<int>, dropped:list<array>}
     */
    public function settle(int $calendarId, iterable $rows, array $given, array $written, callable $seriesOf, ?float $deadline = null, ?string $uid = null): array
    {
        $touches = [];
        $uids = [];
        $removedUids = []; // the events removed rows belonged to: a series and its edited days are one
        $removed = 0;
        $changedIds = [];
        $droppedDays = [];
        $index = 0;
        $drop = [];   // id => the row, gone with nothing named unless $deleted names it
        $deleted = []; // id => [what it held, what refers to it]: an event or series no longer in the calendar
        $gone = [];   // id => [the row, what it held]: its day is gone
        $follow = []; // id => [the row, the row as it follows, what it holds, what refers to it, its series]
        $under = [];  // id => its series as stored before the list
        $updated = array_flip($written);
        foreach ($rows as $row) {
            if (($index++ & 127) === 0) {
                self::assertSyncDeadline($deadline);
            }
            $id = (int) $row['id'];
            $carried = isset($given[$id]);
            $of = $seriesOf($row);
            // The series a row's key was written under, for the date it is named by if it goes (droppedDay).
            $under[$id] = $of['was'];
            if (!$of['seen'] || $row['deleted_at'] !== null) {
                if (!$carried) {
                    $drop[$id] = $row;
                    // An event or a series no longer in the calendar:
                    // what it held here alone is named (A5).
                    if ($row['deleted_at'] === null) {
                        $master = $row['recurrence_parent_id'] !== null ? $of['was'] : null;
                        $held = $master !== null ? self::heldHere($this->ownOf($row, $master), $row) : ($row['recurrence_parent_id'] === null ? $this->heldByEvent($row) : []);
                        $refs = OwnFields::references($this->db, [$id])[$id] ?? [];
                        if ($held !== [] || $refs !== []) {
                            $deleted[$id] = [$held, $refs];
                        }
                    }
                }
                continue;
            }
            // As the records left it: one given to it may have changed it.
            $now = isset($updated[$id]) ? $this->db->one('SELECT * FROM events WHERE id = ?', [$id]) : $row;
            $series = $of['series'];
            if ($now === null || $series === null) {
                continue;
            }
            $was = $of['was'];
            // A day held before its series was never read against one: its
            // list says nothing, and its fields are read by equality (ownAfter).
            $own = self::heldBeforeSeries($now) ? $this->ownUnder($now, $series) : $this->ownOf($now, $was ?? $series);
            if ($carried && self::recordHolds($own, $now, $series, $was)) {
                continue;
            }
            // Its image, from the key it had under the series as it was:
            // a record given to it may have set its new key already.
            $target = self::ofSeries(['recurrence_instance_utc' => $row['recurrence_instance_utc']] + $now, $was, $series);
            $after = $target === null ? $now : self::followed($now, $target);
            $kept = self::retained($this->db, $after, $own);
            if ($target === null) {
                $gone[$id] = [$now, $kept['fields'] ?? [], $kept['refs'] ?? []];
                continue;
            }
            if ($kept === null) {
                $drop[$id] = $now;
                continue;
            }
            if (self::heldBeforeSeries($now)) {
                $after['recurrence_parent_id'] = (int) $series['id'];
            }
            $follow[$id] = [$now, $after, $kept['fields'], $kept['refs'], $series];
        }
        self::assertSyncDeadline($deadline);

        // Who holds each day after the list: every row left where it is,
        // then each following row at its image, the first to claim a day
        // holding it (a row whose image is its own key first, then by id);
        // a later one merges into the holder.
        $merge = []; // id => the holder's id
        if ($follow !== []) {
            $holderAt = [];
            foreach ($this->db->all('SELECT id, uid, recurrence_instance_utc FROM events WHERE calendar_id = ? AND recurrence_instance_utc IS NOT NULL' . ($uid === null ? '' : ' AND uid = ?'),
                $uid === null ? [$calendarId] : [$calendarId, $uid]) as $r) {
                $rid = (int) $r['id'];
                if (!isset($follow[$rid]) && !isset($drop[$rid]) && !isset($gone[$rid])) {
                    $holderAt[$r['uid'] . '|' . $r['recurrence_instance_utc']] = $rid;
                }
            }
            foreach ([true, false] as $inPlace) {
                foreach ($follow as $id => [$now, $after]) {
                    if (((string) $after['recurrence_instance_utc'] === (string) $now['recurrence_instance_utc']) !== $inPlace) {
                        continue;
                    }
                    $at = $now['uid'] . '|' . $after['recurrence_instance_utc'];
                    if (isset($holderAt[$at])) {
                        $merge[$id] = $holderAt[$at];
                    } else {
                        $holderAt[$at] = $id;
                    }
                }
            }
        }

        // Keys are unique per calendar: a row moving onto a key another
        // row leaves takes it once that row has let it go.
        foreach ($follow as $id => [$now, $after]) {
            if (isset($merge[$id]) || (string) $after['recurrence_instance_utc'] !== (string) $now['recurrence_instance_utc']) {
                $this->db->run('UPDATE events SET recurrence_instance_utc = NULL WHERE id = ?', [$id]);
            }
        }
        foreach ($drop + array_map(static fn(array $g): array => $g[0], $gone) as $id => $row) {
            if (isset($gone[$id]) && ($gone[$id][1] !== [] || $gone[$id][2] !== [])) {
                $droppedDays[] = self::droppedDay($row, $under[$id] ?? null, $gone[$id][1], $gone[$id][2], 'gone');
            } elseif (isset($deleted[$id])) {
                $droppedDays[] = self::droppedDay($row, $under[$id] ?? null, $deleted[$id][0], $deleted[$id][1], 'deleted');
            }
            $touches = array_merge($touches, Undo::touchesOf(Undo::removedRows($this->db, [$row]), null));
            $this->db->run('DELETE FROM events WHERE id = ?', [$id]);
            $uids[(string) $row['uid']] = true;
            $removedUids[(string) $row['uid']] = true;
            $removed++;
        }
        foreach ($follow as $id => [$now, $after, $held]) {
            if (isset($merge[$id])) {
                continue;
            }
            $changed = [];
            foreach ($after as $col => $value) {
                if (array_key_exists($col, $now) && !self::sameValue($col, $now[$col], $value)) {
                    $changed[$col] = $value;
                }
            }
            $list = OwnFields::encode($held);
            if (!self::sameValue('override_fields', $now['override_fields'] ?? null, $list)) {
                $changed['override_fields'] = $list;
            }
            $moved = (string) $after['recurrence_instance_utc'] !== (string) $now['recurrence_instance_utc'];
            if ($changed === [] && !$moved) {
                continue;
            }
            if ($moved) {
                $changed['recurrence_instance_utc'] = $after['recurrence_instance_utc'];
            }
            $touches = array_merge($touches, Undo::touchesOf(['events' => [$now]], ['events' => [array_merge($now, $changed)]]));
            $changed['updated_at'] = Time::nowDb();
            $this->db->update('events', $changed, 'id = ?', [$id]);
            $uids[(string) $now['uid']] = true;
            $changedIds[$id] = true;
        }
        foreach ($merge as $id => $holderId) {
            [$now, $after, $held, $refs, $series] = $follow[$id];
            $before = Undo::removedRows($this->db, [$this->db->one('SELECT * FROM events WHERE id = ?', [$holderId])]);
            $this->mergeInto($after + ['id' => $id], $holderId, $held, $series);
            $touches = array_merge($touches, Undo::touchesOf($before, Undo::removedRows($this->db, [$this->db->one('SELECT * FROM events WHERE id = ?', [$holderId])])));
            $droppedDays[] = self::droppedDay($now, $under[$id] ?? null, $held, $refs, 'merged');
            $touches = array_merge($touches, Undo::touchesOf(Undo::removedRows($this->db, [$now]), null));
            $this->db->run('DELETE FROM events WHERE id = ?', [$id]);
            $changedIds[$holderId] = true;
            $uids[(string) $now['uid']] = true;
            $removedUids[(string) $now['uid']] = true;
            $removed++;
        }
        return ['touches' => $touches, 'uids' => $uids, 'removed' => $removed, 'removedUids' => $removedUids, 'updated' => array_keys($changedIds), 'dropped' => $droppedDays];
    }

    /**
     * Sync parsed VEVENTs into the calendar: update changed, insert new,
     * delete events whose uid disappeared from the feed.
     *
     * $madeVia: the source of the write made here whose answer this is
     * (GoogleWriter::apply, GoogleSeries); a row it inserts was made by that
     * write and says so (events.created_via; decisions.md, "How an event
     * came to exist is the source of the write that made it, on any
     * calendar"). Null for what was read from elsewhere (a poll, a read
     * before a change), whose new rows arrived from outside: 'feed'.
     *
     * @param list<array<string,mixed>> $parsed
     */
    public function sync(array $calendar, array $parsed, bool $journal = true, ?float $deadline = null, array $skipped = [], ?string $madeVia = null): int
    {
        // Keep direct callers inside the same boundary as Ics::parse. Google
        // and tests can hand parsed shapes to this method without passing
        // through the ICS preflight first.
        Recurrence::assertExdateBatch($parsed);
        self::assertSyncDeadline($deadline);

        $calendarId = (int) $calendar['id'];
        $userId = (int) $calendar['user_id'];

        $existing = $this->db->all('SELECT * FROM events WHERE calendar_id = ?', [$calendarId]);
        self::assertSyncDeadline($deadline);
        $existingByKey = [];
        foreach ($existing as $index => $row) {
            if (($index & 127) === 0) {
                self::assertSyncDeadline($deadline);
            }
            $existingByKey[$row['uid'] . '|' . ($row['recurrence_instance_utc'] ?? '')] = $row;
        }

        // Masters first so overrides can resolve recurrence_parent_id.
        usort($parsed, static fn(array $a, array $b): int => ($a['recurrence_instance_utc'] === null ? 0 : 1) <=> ($b['recurrence_instance_utc'] === null ? 0 : 1));
        self::assertSyncDeadline($deadline);

        $masterIdByUid = [];
        foreach ($existing as $index => $row) {
            if (($index & 127) === 0) {
                self::assertSyncDeadline($deadline);
            }
            if ($row['recurrence_instance_utc'] === null) {
                $masterIdByUid[(string) $row['uid']] = (int) $row['id'];
            }
        }

        $seen = [];
        $upserts = 0;
        $changedUids = [];
        $newMasterUids = [];
        $updatedEventIds = [];
        $addedTitles = [];
        $removedCount = 0;
        $removedEvents = [];
        $protected = array_fill_keys(array_filter(array_column($skipped, 'uid')), true);
        $unknownSkipped = count(array_filter($skipped, static fn(array $s): bool => empty($s['uid']))) > 0;
        // What it changes, for undo: a feed's poll isn't undoable (the next
        // one would redo it), but an older undo of these events (an
        // attendance, a tag) stands on them.
        $touches = [];
        // An edited day's own fields follow from what changed at the other
        // end (series-model.md, Rows from Elsewhere): its master's values as
        // this poll brings them.
        $parsedMasters = [];
        foreach ($parsed as $pm) {
            if ($pm['recurrence_instance_utc'] === null) {
                $parsedMasters[(string) $pm['uid']] = ['title' => $pm['title'], 'description' => Sanitize::description($pm['description']), 'location' => $pm['location'],
                    'url' => $pm['url'], 'start_utc' => $pm['start_utc'], 'end_utc' => $pm['end_utc'], 'all_day' => $pm['all_day'], 'tzid' => $pm['tzid'], 'status' => $pm['status'],
                    'show_as' => $pm['show_as'], 'invite_json' => $pm['invite_json'] ?? null];
            }
        }
        // A record of one day is named under its series (Ics::keysUnder):
        // by the parser where the list carries the series, and here where it
        // does not and the poll keeps the series as stored (its own record
        // unreadable: the stored row is the record's master, below).
        foreach ($parsed as $index => $pm) {
            $uid = (string) $pm['uid'];
            if ($pm['recurrence_instance_utc'] !== null && !isset($parsedMasters[$uid]) && ($unknownSkipped || isset($protected[$uid]))
                && ($stored = $existingByKey[$uid . '|'] ?? null) !== null && $stored['deleted_at'] === null) {
                $parsed[$index] = Ics::under($pm, $stored);
            }
        }
        // The stored row each record of the list is for, by uid and key
        // (standing, the one function that says which): the row at the
        // record's key while its series keeps its form, and in a series
        // whose form this list changes the row whose day the key is. A row
        // that leaves its key lets go of it before any record is written
        // ($park), and takes one again below: its record's with the record,
        // or its image's when it follows its series. Only for a series this
        // poll reads whole: one it leaves (an unreadable record, below)
        // keeps its rows where they are.
        $rowFor = $existingByKey;
        $park = [];
        $daysOf = [];
        // A day's row held before its series (no series above it) is found
        // at its own key, the name its record has at the other end too. At
        // Google that name is also a form (an instance's id is its series,
        // its form and its key: GoogleWriter::instanceOf), so a row Google
        // knows in the other form than the series this list brings is no
        // instance of that series: no record of the list is for it, and it
        // is no day of that series when the rows are settled.
        $strangers = [];
        foreach ($existing as $index => $row) {
            if (($index & 127) === 0) {
                self::assertSyncDeadline($deadline);
            }
            if ($row['recurrence_instance_utc'] !== null && $row['recurrence_parent_id'] !== null) {
                $daysOf[(string) $row['uid']][] = $row;
            }
            if (!$unknownSkipped && self::heldBeforeSeries($row) && isset($parsedMasters[(string) $row['uid']])
                && ($known = GoogleWriter::instanceOf((string) ($row['google_event_id'] ?? ''))) !== null
                && $known['allDay'] !== ((int) $parsedMasters[(string) $row['uid']]['all_day'] === 1)) {
                $strangers[(int) $row['id']] = true;
                unset($rowFor[$row['uid'] . '|' . $row['recurrence_instance_utc']]);
            }
        }
        foreach ($unknownSkipped ? [] : $parsed as $pm) {
            if ($pm['recurrence_instance_utc'] !== null) {
                break; // masters come first
            }
            $uid = (string) $pm['uid'];
            $was = $existingByKey[$uid . '|'] ?? null;
            if ($was === null || !isset($daysOf[$uid]) || isset($protected[$uid])) {
                continue;
            }
            $rows = array_values(array_filter($daysOf[$uid], static fn(array $r): bool => (int) $r['recurrence_parent_id'] === (int) $was['id']));
            unset($daysOf[$uid]); // a series' first record in the list is the one stored
            $stand = self::standing($rows, $was, array_merge($was, self::columnsOf($pm, null)));
            foreach ($stand['leaving'] as $r) {
                unset($rowFor[$uid . '|' . $r['recurrence_instance_utc']]);
                $park[] = (int) $r['id'];
            }
            // Never over a row still at that key (one that is no day of this series' stored row keeps its entry).
            foreach ($stand['leaving'] === [] ? [] : $stand['at'] as $at => $r) {
                $rowFor[$uid . '|' . $at] ??= $r;
            }
        }
        unset($daysOf);
        self::assertSyncDeadline($deadline);
        $undo = new Undo($this->db);
        $undo->write($userId, function () use ($parsedMasters, $parsed, $protected, $unknownSkipped, $existingByKey, $rowFor, $park, $strangers, &$masterIdByUid, &$seen, &$upserts, &$changedUids, &$newMasterUids, &$updatedEventIds, &$addedTitles, &$removedCount, &$removedEvents, &$touches, $calendarId, $userId, $deadline, $undo, $journal, $calendar, $madeVia): void {
            Events::parkInstanceKeys($this->db, $park);
            // A held day that is no instance of the series this list brings
            // lets go of its key too (keys are unique per calendar, uid and
            // key), before a record of the series takes it; the row goes
            // when the rows are settled, named with what it held.
            foreach (array_chunk(array_keys($strangers), 500) as $chunk) {
                [$in, $params] = Db::in($chunk);
                $this->db->run("UPDATE events SET recurrence_instance_utc = NULL WHERE id IN $in", $params);
            }
            // The rows a record of the list was given to, by row id: what
            // "the feed carries a record for this row" means below. A record
            // that is an ordinary occurrence here (nothing of its own) is
            // given to none: it is not stored, and a row its day had goes
            // with the rows the feed no longer carries.
            $given = [];
            foreach ($parsed as $index => $ev) {
                if (($index & 127) === 0) {
                    self::assertSyncDeadline($deadline);
                }
                $key = $ev['uid'] . '|' . ($ev['recurrence_instance_utc'] ?? '');
                if (isset($seen[$key])) {
                    continue; // duplicate VEVENT in feed
                }
                $seen[$key] = true;

                // reminders_json is deliberately not synced: reminders on feed
                // events are user-local (like tags), and feed VALARMs must not
                // overwrite them on every poll.
                $columns = self::columnsOf($ev, $ev['recurrence_instance_utc'] !== null ? ($masterIdByUid[(string) $ev['uid']] ?? null) : null);
                // Google's etag (GoogleSync::toParsed) is kept, not compared:
                // every write to a series changes every row's etag (probe,
                // group 5), and a new etag alone is no change to the event.
                $etag = isset($ev['google_etag']) && $ev['google_etag'] !== '' ? (string) $ev['google_etag'] : null;

                $current = $rowFor[$key] ?? null;
                $feedMaster = $ev['recurrence_instance_utc'] !== null ? ($parsedMasters[(string) $ev['uid']] ?? null) : null;
                if ($feedMaster === null && $current === null && $ev['recurrence_instance_utc'] !== null) {
                    // A new edited day whose series' record this poll doesn't
                    // carry still gets its own list. Its series kept here (the
                    // record skipped as unreadable, so the poll leaves the
                    // stored master as it is) is its master, read as stored,
                    // by the same rule below; with no series to stand under
                    // (none stored, or one this poll removes) it owns nothing,
                    // as migration 063 left such a day.
                    $stored = $existingByKey[$ev['uid'] . '|'] ?? null;
                    if ($stored !== null && $stored['deleted_at'] === null && ($unknownSkipped || isset($protected[(string) $ev['uid']]))) {
                        $feedMaster = $stored;
                    } else {
                        $columns['override_fields'] = OwnFields::encode([]);
                    }
                }
                if ($feedMaster !== null) {
                    $own = $this->ownAfter($current, $columns, $feedMaster, $masterIdByUid[(string) $ev['uid']] ?? null);
                    $columns['override_fields'] = OwnFields::encode($own);
                    // An edited day with nothing of its own is an ordinary
                    // occurrence again (series-model.md, Own Fields), from
                    // elsewhere as from a writer here: a record equal to its
                    // series at its occurrence, with no field of its own, no
                    // guest list of its own and nothing here that refers to
                    // it, is no row. Google keeps one for every day a write
                    // touched (a day put back to the series' values, a
                    // skipped day brought back), so the rule is what keeps
                    // those from becoming edited days here.
                    $ownInvite = ($columns['invite_json'] ?? null) !== null && !self::sameValue('invite_json', $feedMaster['invite_json'] ?? null, $columns['invite_json']);
                    if ($own === [] && !$ownInvite
                        && ($current === null || OwnFields::references($this->db, [(int) $current['id']]) === [])) {
                        continue;
                    }
                }
                if ($current !== null) {
                    $given[(int) $current['id']] = true;
                }
                if ($current === null) {
                    // A new edited day takes its series' own columns
                    // (Model::SERIES_COLUMNS: the trip and floating flags),
                    // which no edited day owns, where its record doesn't
                    // carry them: Google's carry neither.
                    $series = $ev['recurrence_instance_utc'] !== null ? ($existingByKey[$ev['uid'] . '|'] ?? null) : null;
                    if ($series !== null) {
                        $columns += array_intersect_key($series, \BetterCal\Domain\Series\Model::SERIES_COLUMNS);
                    }
                    $id = $this->db->insert('events', $columns + ($etag !== null ? ['google_etag' => $etag] : []) + [
                        'user_id' => $userId,
                        'calendar_id' => $calendarId,
                        'uid' => $ev['uid'],
                        'source' => 'feed',
                        'created_via' => $madeVia ?? 'feed',
                    ]);
                    // A day's row starts with its series' tags and people, a
                    // copy it does not own, as every row a writer here makes
                    // does: the one composition (followSeries), links alone.
                    if ($series !== null) {
                        self::followSeries($this->db, $columns + ['id' => $id], $series,
                            OwnFields::decode($columns['override_fields'] ?? null) ?? [], ['tags', 'people']);
                    }
                    // The row, not its calendar: undoing the subscription
                    // still takes what its polls brought (a day's row: the
                    // fields it owns of that day, Undo::touchesOf).
                    $touches = array_merge($touches, Undo::touchesOf(null, ['events' => [$columns + ['id' => $id]]]));
                    if ($ev['recurrence_instance_utc'] === null) {
                        $masterIdByUid[(string) $ev['uid']] = $id;
                        $newMasterUids[(string) $ev['uid']] = true;
                    }
                    $changedUids[(string) $ev['uid']] = true;
                    $addedTitles[] = (string) $ev['title'];
                    $upserts++;
                    continue;
                }

                $changed = [];
                foreach ($columns as $col => $value) {
                    if (!self::sameValue($col, $current[$col], $value)) {
                        $changed[$col] = $value;
                    }
                }
                if ($current['deleted_at'] !== null) {
                    $changed['deleted_at'] = null;
                }
                // An answer changed in Google Calendar decides Planned or
                // Maybe again, as one given here does (Rsvp::answerAtGoogle).
                if (self::answerResetsChoice($current, $changed)) {
                    $changed['attendance'] = 'none';
                }
                if ($changed !== []) {
                    // A new address means the old coordinates are wrong;
                    // the geocode sweep re-resolves within the minute.
                    if (array_key_exists('location', $changed)) {
                        $changed['location_lat'] = null;
                        $changed['location_lng'] = null;
                        $changed['geocoded_at'] = null;
                        $changed['location_source'] = null;
                        $changed['location_provider'] = null;
                        $changed['location_placed_at'] = null;
                    }
                    // What a person would undo stands on, by the one reading (Undo::touchesOf).
                    $touches = array_merge($touches, Undo::touchesOf(['events' => [$current]], ['events' => [array_merge($current, $changed)]]));
                    $changed['updated_at'] = Time::nowDb();
                    if ($etag !== null && $etag !== ($current['google_etag'] ?? null)) {
                        $changed['google_etag'] = $etag;
                    }
                    $this->db->update('events', $changed, 'id = ?', [(int) $current['id']]);
                    $changedUids[(string) $current['uid']] = true;
                    $updatedEventIds[] = (int) $current['id'];
                    $upserts++;
                } elseif ($etag !== null && $etag !== ($current['google_etag'] ?? null)) {
                    // Only the etag: stored quietly, the row's updated_at
                    // (and so its CalDAV ETag) left as it was.
                    $this->db->run('UPDATE events SET google_etag = ?, updated_at = updated_at WHERE id = ?', [$etag, (int) $current['id']]);
                }
            }

            // Rows the feed no longer carries go, and every edited day of a
            // series the feed still has is brought up to its series, by the
            // one function every list of records is settled by (settle): a
            // whole read and a delta read alike. A series this poll leaves
            // (an unreadable record) keeps its rows where they are.
            $newMasters = [];
            $seriesOf = function (array $row) use ($existingByKey, $seen, $masterIdByUid, $strangers, &$newMasters): array {
                $uid = (string) $row['uid'];
                $was = $existingByKey[$uid . '|'] ?? null;
                // A day's row is a day of the series the list has for its
                // uid: the row of a day held before its series too, which
                // has no series above it until this poll brings one (but
                // not one Google knows as an instance of the other form).
                if ($row['recurrence_instance_utc'] === null || !isset($seen[$uid . '|']) || !isset($masterIdByUid[$uid]) || isset($strangers[(int) $row['id']])) {
                    return ['seen' => false, 'was' => $was, 'series' => null];
                }
                if (!array_key_exists($uid, $newMasters)) {
                    $newMasters[$uid] = $this->db->one('SELECT * FROM events WHERE id = ?', [$masterIdByUid[$uid]]);
                }
                return ['seen' => true, 'was' => $was, 'series' => $newMasters[$uid]];
            };
            $settled = $this->settle($calendarId, $unknownSkipped ? [] : array_filter($existingByKey, static fn(array $r): bool => !isset($protected[$r['uid']])),
                $given, $updatedEventIds, $seriesOf, $deadline);
            $droppedDays = $settled['dropped'];
            $touches = array_merge($touches, $settled['touches']);
            $changedUids += $settled['uids'];
            $removedCount += $settled['removed'];
            $removedEvents += $settled['removedUids'];
            foreach ($settled['updated'] as $id) {
                if (!in_array($id, $updatedEventIds, true)) {
                    $updatedEventIds[] = $id;
                    $upserts++;
                }
            }
            // Every series this poll changed: each day not owning its tags or
            // people holds the series' (OwnFields::follow), a day kept while
            // its series was away and put under the series made anew included.
            // Each series as its rows stand under it now, read back after the poll's writes.
            foreach (array_chunk(array_map('strval', array_keys($changedUids)), 500) as $chunk) {
                [$in, $params] = Db::in($chunk);
                $series = $this->db->all("SELECT DISTINCT COALESCE(recurrence_parent_id, id) AS series FROM events WHERE calendar_id = ? AND uid IN $in AND deleted_at IS NULL
                    AND (recurrence_parent_id IS NOT NULL OR rrule IS NOT NULL)", array_merge([$calendarId], $params));
                foreach ($series as $s) {
                    OwnFields::follow($this->db, (int) $s['series']);
                }
            }
            self::assertSyncDeadline($deadline);

            // Content changed: cached prompt-filter verdicts are stale; drop
            // them so the pending sweep re-evaluates (removed events cascade).
            if ($updatedEventIds !== []) {
                [$in, $inParams] = Db::in($updatedEventIds);
                $this->db->run("DELETE FROM filter_evals WHERE event_id IN $in", $inParams);
            }
            $this->dropped = array_merge($this->dropped, $droppedDays);
            // Activity: one roll-up entry per poll that changed anything
            // (log only; the next poll would redo an undo, so none is
            // offered). A write's own copy of Google's answer (journal
            // false) is the write's entry.
            // Counted as events, as a person counts them: a repeating event and its edited days are one (#281), by
            // the uid every row of a series shares; "1 removed" for a series that went with its edited day.
            $updatedEvents = 0;
            foreach (array_chunk($updatedEventIds, 500) as $chunk) {
                [$in, $params] = Db::in($chunk);
                $updatedEvents += (int) $this->db->scalar("SELECT COUNT(DISTINCT uid) FROM events WHERE id IN $in", $params);
            }
            $parts = array_filter([
                $addedTitles !== [] ? count($addedTitles) . ' added' : null,
                $updatedEvents > 0 ? $updatedEvents . ' updated' : null,
                $removedEvents !== [] ? count($removedEvents) . ' removed' . ($droppedDays !== [] ? ' (' . self::droppedWords($droppedDays) . ')' : '') : null,
            ]);
            // A Google calendar's poll is Google's change, and says so.
            $fromGoogle = ($calendar['provider'] ?? 'ics') === 'google';
            if ($journal && $parts !== []) {
                ActivityContext::with($fromGoogle ? 'google' : 'feed', fn() => $undo->record(
                    $userId, 'calendar', $calendarId, 'update', null, null,
                    ($fromGoogle ? "From Google calendar '" : "Feed '") . (string) $calendar['name'] . "': " . implode(', ', $parts),
                    ['addedTitles' => array_slice($addedTitles, 0, 20)] + ($droppedDays !== [] ? ['removedDays' => $droppedDays] : []),
                    touches: $touches
                ));
            }

            // CalDAV change journal: one entry per affected object (uid), in
            // the poll's own transaction, so the poll and what it tells
            // CalDAV clients commit or fail together.
            foreach (array_keys($changedUids) as $index => $uid) {
                if (($index & 127) === 0) {
                    self::assertSyncDeadline($deadline);
                }
                $uid = (string) $uid;
                if (isset($newMasterUids[$uid])) {
                    ChangeLog::record($this->db, $calendarId, $uid, ChangeLog::OP_ADD);
                    continue;
                }
                $masterExists = $this->db->scalar(
                    'SELECT id FROM events WHERE calendar_id = ? AND uid = ? AND deleted_at IS NULL
                       AND recurrence_parent_id IS NULL AND recurrence_instance_utc IS NULL',
                    [$calendarId, $uid]
                );
                ChangeLog::record($this->db, $calendarId, $uid, $masterExists !== null ? ChangeLog::OP_MODIFY : ChangeLog::OP_DELETE);
            }
        });

        // The publisher touched something. This is what "stale" is judged
        // against: not whether the feed HAS events (a dead feed keeps
        // serving its old ones forever) but when it last changed any.
        if (count($addedTitles) + count($updatedEventIds) + $removedCount > 0) {
            RequestAuthority::checkedTx($this->db, fn() => $this->db->update('calendars', ['content_changed_at' => Time::nowDb()], 'id = ?', [$calendarId]));
        }

        return $upserts;
    }

    private static function assertSyncDeadline(?float $deadline): void
    {
        if ($deadline !== null && microtime(true) >= $deadline) {
            throw new \RuntimeException('Google calendar synchronization exceeded its elapsed-time safety limit; no changes were applied.');
        }
    }

    private function recordStats(int $calendarId, int $rawCount): void
    {
        $this->db->run(
            'INSERT INTO feed_stats (calendar_id, poll_date, raw_count, passing_count) VALUES (?, CURDATE(), ?, ?)
             ON DUPLICATE KEY UPDATE raw_count = VALUES(raw_count), passing_count = VALUES(passing_count)',
            [$calendarId, $rawCount, $rawCount]
        );
    }
}
