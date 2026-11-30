<?php

declare(strict_types=1);

namespace BetterCal\Domain;

use BetterCal\Dav\ChangeLog;
use BetterCal\Domain\Series\OwnFields as OwnFieldsList;
use BetterCal\Domain\Series\Split;
use BetterCal\Http\HttpError;
use BetterCal\Infra\Db;
use BetterCal\Plugin\PluginHost;
use BetterCal\Support\Ids;
use BetterCal\Support\ExpansionBudget;
use BetterCal\Support\Limits;
use BetterCal\Support\Time;
use BetterCal\Support\WorkBudgetExceeded;

final class Events
{
    use SeriesPlans;
    use FloatingTimes;

    public const MAX_WINDOW_SECONDS = 2 * 366 * 86400; // ~2 year hard cap per query
    // How long a genuinely-new event wears its badge. A day is long enough to
    // catch it on the next visit without the calendar staying lit for most of
    // a week.
    // Public: the change cursor counts the events still inside it, so a mark
    // ending moves the cursor (ChangeCursor::events).
    public const NEW_WINDOW_HOURS = 24;
    private const SCOPES = ['this', 'following', 'all'];

    /**
     * The event a 'following' split created in this request: the occurrence
     * the owner had open now belongs to it, under a new id. Endpoints return
     * it so a client can keep that occurrence open instead of a gone one.
     */
    private ?int $splitEventId = null;

    public function splitEventId(): ?int
    {
        return $this->splitEventId;
    }
    private const ATTENDANCE = ['none', 'interested', 'going', 'hidden'];
    private const WINDOW_SIZE_SQL = "LENGTH(COALESCE(uid, '')) + LENGTH(COALESCE(title, ''))
        + LENGTH(COALESCE(description, '')) + LENGTH(COALESCE(location, '')) + LENGTH(COALESCE(url, ''))
        + LENGTH(COALESCE(tzid, '')) + LENGTH(COALESCE(rrule, '')) + LENGTH(COALESCE(exdates_json, ''))
        + LENGTH(COALESCE(reminders_json, '')) + LENGTH(COALESCE(style_json, ''))
        + LENGTH(COALESCE(dynamic_json, '')) + LENGTH(COALESCE(invite_json, ''))
        + LENGTH(COALESCE(google_event_id, '')) + LENGTH(COALESCE(created_via, '')) + LENGTH(COALESCE(icon, ''))";
    /** Relationship words accepted where an attendance is (the stored enum stays as it was). */
    private const ATTENDANCE_ALIASES = ['planned' => 'going', 'maybe' => 'interested', 'available' => 'none', 'hidden' => 'hidden'];

    /**
     * What an event is to the person, on every event (docs/design: the
     * relationship scale). Derived: the calendar's role sets the default and
     * the row's own marks override it. Pure; unit-tested.
     *
     *   context   the calendar is information; never a plan
     *   hidden    marked hidden (only visible with includeHidden)
     *   planned   marked going, or on one of my calendars and not tentative
     *   maybe     marked interested, or on one of my calendars and tentative
     *   available on an opportunities calendar and not picked
     *
     * $answer is my answer to a Google-synced invitation (its status is the
     * organizer's, not mine): accepted is planned, anything else maybe, as
     * an answer by mail sets the status. A Planned/Maybe chosen by hand is
     * kept as attendance and wins until the next answer.
     */
    public static function relationship(string $attendance, string $status, string $role, ?string $answer = null): string
    {
        if ($role === 'context') {
            return 'context';
        }
        if ($attendance === 'hidden') {
            return 'hidden';
        }
        if ($attendance === 'going') {
            return 'planned';
        }
        if ($attendance === 'interested') {
            return 'maybe';
        }
        if ($role === 'mine') {
            if ($answer !== null) {
                return $answer === 'ACCEPTED' ? 'planned' : 'maybe';
            }
            return $status === 'tentative' ? 'maybe' : 'planned';
        }
        return 'available';
    }

    /**
     * Set the relationship with the vocabulary the calendar's role allows.
     * On my own calendar it is the event's status (tentative or confirmed,
     * which CalDAV clients and Google see too); on an opportunities calendar
     * it is the private attendance mark. Scope applies to a series as for
     * any other change.
     */
    public function setRelationship(int $userId, int $id, string $relationship, ?string $scope = null, ?string $instanceStart = null, ?RequestAuthority $authority = null, ?array $plan = null, ?array $over = null): void
    {
        $this->googleKept = [];
        [$how, $value] = $this->relationshipChange($userId, $id, $relationship, $scope, $instanceStart);
        if ($how === 'patch') {
            // An edit of the status: `over` (what the person was shown) goes with it.
            $this->patch($userId, $id, $value + ($plan !== null ? ['plan' => $plan] : []) + ($over !== null ? ['over' => $over] : []), $authority);
            return;
        }
        $this->setAttendance($userId, $id, $value, $scope, $instanceStart, $plan);
    }

    /** The plan of a relationship from a day on (relationship with preview), written nowhere: the status edit's or the answer's. */
    public function previewRelationship(int $userId, int $id, string $relationship, ?string $scope, ?string $instanceStart, array $choices = []): array
    {
        [$how, $value] = $this->relationshipChange($userId, $id, $relationship, $scope, $instanceStart);
        if ($how === 'patch') {
            return $this->previewPatch($userId, $id, $value + ['plan' => ['choices' => $choices]]);
        }
        return $this->previewAttendance($userId, $id, $value, $scope, $instanceStart, $choices);
    }

    /**
     * What a relationship is on this event's calendar: ['patch', the edit]
     * on my own calendar (its status), else ['attendance', the mark].
     *
     * @return array{0:string,1:mixed}
     */
    private function relationshipChange(int $userId, int $id, string $relationship, ?string $scope, ?string $instanceStart): array
    {
        $event = $this->get($userId, $id);
        $role = (string) ($this->calendarMeta((int) $event['calendar_id'])['role'] ?? 'mine');
        if ($role === 'context') {
            throw HttpError::badRequest('Events on a context calendar are information, not plans');
        }
        if ($role === 'mine') {
            if (!in_array($relationship, ['planned', 'maybe'], true)) {
                throw HttpError::badRequest('On your own calendar an event is planned or maybe');
            }
            // A Google-synced invitation's status is the organizer's; my own
            // choice is kept here, as attendance, and the next answer resets it.
            if (self::googleAnswer($event) !== null) {
                return ['attendance', self::ATTENDANCE_ALIASES[$relationship]];
            }
            $in = ['status' => $relationship === 'maybe' ? 'tentative' : 'confirmed'];
            // From an edited day's own row, all events or this and following
            // is the series' change at that day's key, which patch() routes there.
            if ((!empty($event['rrule']) && empty($event['recurrence_parent_id'])) || (!empty($event['recurrence_parent_id']) && in_array($scope, ['all', 'following'], true))) {
                $in['scope'] = $scope ?? 'all';
                $in['instanceStart'] = $instanceStart;
            }
            return ['patch', $in];
        }
        if (!isset(self::ATTENDANCE_ALIASES[$relationship])) {
            throw HttpError::badRequest('relationship must be planned|maybe|available|hidden');
        }
        return ['attendance', self::ATTENDANCE_ALIASES[$relationship]];
    }

    public function __construct(
        private readonly Db $db,
        private readonly Recurrence $recurrence,
        private readonly Undo $undo,
        private readonly Labels $labels,
        private readonly Filters $filters,
        private readonly Trips $trips,
        /** The plugin registry for plugin calendars' write-through (tests pass one with a stand-in plugin). */
        private readonly ?Plugins $pluginRegistry = null,
        /** Google write-through (tests pass one with a stand-in transport); built on first use otherwise. */
        private ?GoogleWriter $googleWriter = null,
    ) {
    }

    /** @var array<int, array{createdAt:\DateTimeImmutable,kind:string,role:string,reminderDefaults:array|string|null}>|null calendar id => meta, lazy per request */
    private ?array $calMeta = null;
    /** @var array<int, array{timed:list<array>,allDay:list<array>}> user id => global reminder defaults, lazy */
    private array $userReminderDefaults = [];
    /** @var array<int, ?string> recurrence parent id => rrule, memoized per request */
    private array $parentRrules = [];

    // ---- plugin write-through ---------------------------------------------------
    // A plugin calendar whose plugin declares `events:edit` (EditablePlugin)
    // takes new times, and only times: the source system gets the change
    // first, while the person waits, and what it confirms is what's stored.
    // Like a Google edit, Activity gets a plain entry and there's no undo:
    // the row is the source's, and the source keeps its own history.

    private ?Plugins $pluginsSvc = null;

    private function plugins(): Plugins
    {
        return $this->pluginsSvc ??= $this->pluginRegistry ?? new Plugins($this->db, null, config());
    }

    /** @return array{start:string,end:string,allDay:bool} */
    public static function pluginSpan(string $startUtc, string $endUtc, bool $allDay): array
    {
        $s = Time::fromDb($startUtc);
        $e = Time::fromDb($endUtc);
        return $allDay
            ? ['start' => $s->format('Y-m-d'), 'end' => $e->format('Y-m-d'), 'allDay' => true]
            : ['start' => Time::iso($s), 'end' => Time::iso($e), 'allDay' => false];
    }

    private function pluginReschedule(int $userId, array $event, array $in, array $calendar, ?RequestAuthority $authority = null): void
    {
        $pluginId = (string) $calendar['plugin_id'];
        $name = $this->plugins()->displayName($pluginId);
        $extra = array_diff(array_keys($in), ['start', 'end', 'typed', 'allDay', 'tzid', 'scope', 'instanceStart', 'tagNames', 'reminders']);
        if ($extra !== []) {
            throw HttpError::forbidden('plugin_readonly', 'On a ' . $name . ' calendar only the time can be changed here; edit the rest in ' . $name);
        }
        $time = array_intersect_key($in, ['start' => true, 'end' => true, 'allDay' => true, 'tzid' => true]);
        if ($time === []) {
            return;
        }
        $cols = $this->columnPatch($event, $time);
        $allDay = (int) ($cols['all_day'] ?? $event['all_day']) === 1;
        $before = self::pluginSpan((string) $event['start_utc'], (string) $event['end_utc'], (int) $event['all_day'] === 1);
        $after = self::pluginSpan((string) ($cols['start_utc'] ?? $event['start_utc']), (string) ($cols['end_utc'] ?? $event['end_utc']), $allDay);
        if ($after == $before) {
            return;
        }
        $prefix = 'plg-' . $pluginId . '-';
        $uid = (string) $event['uid'];
        // The credential behind this request is checked again just before the
        // source is changed, before every request the plugin sends for it
        // (Plugins::applyEdit), and once more when the change is saved here,
        // so a session or key revoked mid-request can't finish the move.
        $authority?->assertValid($this->db, false);
        $span = $this->plugins()->applyEdit($userId, $pluginId, [
            'sourceKey' => str_starts_with($uid, $prefix) ? substr($uid, strlen($prefix)) : $uid,
            'eventId' => (int) $event['id'],
            'calendarId' => (int) $event['calendar_id'],
            'title' => (string) $event['title'],
            'before' => $before,
            'after' => $after,
        ], $authority);
        try {
            // A time the plugin gives back with no offset is the owner's
            // local time (Settings::localZone), as its sync and undoing the
            // move read it.
            [$startUtc, $endUtc, $isAllDay] = PluginHost::spanToUtc($span, Settings::localZone($this->db, $userId));
        } catch (\Throwable) {
            // Converted to a refusal naming the plugin, before anything is
            // written: whatever a plugin's code throws, the write doesn't happen.
            throw new HttpError('plugin_edit_failed', $name . ' gave back a time Better-Cal could not read', 502);
        }
        $this->undo->write($userId, function () use ($userId, $event, $startUtc, $endUtc, $isAllDay, $authority, $name, $pluginId, $span, $before): void {
            $authority?->assertValid($this->db);
            $this->db->update('events', [
                'start_utc' => $startUtc,
                'end_utc' => $endUtc,
                'all_day' => $isAllDay ? 1 : 0,
                'tzid' => 'UTC',
                'updated_at' => Time::nowDb(),
            ], 'id = ?', [(int) $event['id']]);
            ChangeLog::record($this->db, (int) $event['calendar_id'], (string) $event['uid'], ChangeLog::OP_MODIFY);
            // Undoable like any move: undoing writes the previous time back to
            // the source (Undo::undoPluginEdit). The plugin may say exactly what
            // to put back (an overdue task shown on today goes back to its real
            // due date); otherwise it's where the event showed before.
            $this->undo->record($userId, 'plugin_edit', (int) $event['id'], 'update', [], [], "Moved '" . (string) $event['title'] . "' in " . $name, [
                'pluginId' => $pluginId,
                'span' => $span['undo'] ?? $before,
            ], [(int) $event['calendar_id']], Undo::timeTouches((int) $event['id']));
        });
    }

    // ---- Google write-through ---------------------------------------------------
    // A Google calendar the connected account may edit takes writes here, but
    // Google first: the change goes to the API, and what Google answers with
    // is materialised locally (GoogleWriter::apply) before the local-only
    // parts of the same edit (tags, people, reminders, the trip flag,
    // coordinates) are applied to the resulting row. Every write gets an
    // entry that undoes by a second write to Google (GoogleUndo): one
    // resource (an event, or one occurrence of a series) by its inverse, a
    // whole series by its before state sent through GoogleSeries.
    //
    // The credential behind the request is checked just before each Google
    // call (after any token refresh) and again first thing in the
    // transaction that saves Google's answer here, so a session or API key
    // revoked mid-request can't finish the change.

    /**
     * The calendar row when this event lives on a Google calendar a change
     * may be sent to, else null. $change: a change Google holds is being
     * attempted, so a Google calendar stored below writer asks Google first
     * (GoogleWriter::recheck: one small list) and goes on when Google now
     * says writer, or is refused with the access rule's sentence; without
     * it, the stored level answers, or the level a recheck in this request
     * found, which is stored only once its transaction is over.
     */
    private function googleCalendarFor(int $calendarId, bool $change = false, ?RequestAuthority $authority = null): ?array
    {
        $calendar = $this->db->one('SELECT * FROM calendars WHERE id = ?', [$calendarId]);
        if ($calendar === null || !GoogleWriter::bound($calendar)) {
            return null;
        }
        if (!GoogleWriter::writable($calendar) && isset($this->rechecked[$calendarId])) {
            $calendar['google_access_role'] = $this->rechecked[$calendarId];
        }
        if (!GoogleWriter::writable($calendar) && $change) {
            $calendar = $this->google()->recheck($calendar, $this->googleBeforeSend($authority));
            $this->rechecked[$calendarId] = (string) $calendar['google_access_role'];
        }
        return GoogleWriter::writable($calendar) ? $calendar : null;
    }

    /**
     * Check again: ask Google what this account may do with a Google
     * calendar now, at the person's asking (the Review item about its access,
     * its settings line), through the one small list (GoogleWriter::accessNow,
     * which recheck asks too); the level is stored through settleAccess, so a
     * move gets its line and its item. Returns the level Google gave.
     */
    public function checkGoogleAccess(int $userId, int $calendarId, ?RequestAuthority $authority = null): string
    {
        $calendar = $this->db->one('SELECT * FROM calendars WHERE id = ? AND user_id = ?', [$calendarId, $userId]);
        if ($calendar === null || !GoogleWriter::bound($calendar)) {
            throw HttpError::notFound('No such Google calendar');
        }
        $role = $this->google()->accessNow($calendar, $this->googleBeforeSend($authority));
        if ($role === null) {
            throw new HttpError('google_write_failed', 'Google Calendar could not be asked just now. Try again in a minute.', 502);
        }
        return $role;
    }

    /**
     * The keys of an edit that change what Google holds, as against what is
     * held here alone (OwnFields::feedEditKeys: tags, people, reminders, an
     * answer or attendance mark, ...) and the request's own words (scope,
     * the day, a plan, a preview). The one reading of "this change can be
     * refused for access": a commit asks Google first exactly when it has
     * such keys, and its preview exactly when the commit would (SeriesPlans). Pure.
     *
     * @return list<string>
     */
    private static function googleKeys(array $in): array
    {
        return array_values(array_diff(array_keys($in), ['scope', 'instanceStart', 'plan', 'preview', ...\BetterCal\Domain\Series\OwnFields::feedEditKeys()]));
    }

    /** Levels a recheck found writer in this request, by calendar, until the store after its transaction catches up. @var array<int,string> */
    private array $rechecked = [];

    private ?Duplicates $duplicates = null;

    /**
     * The write gate: an edit, delete or answer touching a series with
     * changes not yet at Google is refused before anything is read or sent
     * (GoogleSeries::refusePending), inside the account's write so the
     * refusal writes nothing. Any row of a calendar that writes to Google
     * can be in such a series, whoever made it (a series a split made here
     * whose insert's answer was lost is one), so the calendar decides,
     * never the row's source.
     */
    private function refuseWhilePending(int $userId, array $event): void
    {
        // Any Google calendar, whatever its level: a half-done change stays frozen while it is read-only too.
        $calendar = $this->db->one('SELECT * FROM calendars WHERE id = ?', [(int) $event['calendar_id']]);
        if ($calendar !== null && GoogleWriter::bound($calendar)) {
            GoogleSeries::refusePending($this->db, $userId, (int) $event['calendar_id'], GoogleSeries::namesOf($event));
        }
    }

    /** The row duplicates are linked by: the series for an occurrence override. */
    private static function seriesId(array $row): int
    {
        return !empty($row['recurrence_parent_id']) ? (int) $row['recurrence_parent_id'] : (int) $row['id'];
    }

    /** @var array<int,array> user id => Duplicates::prefs, memoized per request */
    private array $dupPrefs = [];

    private function dupPrefs(int $userId): array
    {
        return $this->dupPrefs[$userId] ??= Duplicates::prefs($this->db, $userId);
    }

    private function duplicates(): Duplicates
    {
        return $this->duplicates ??= new Duplicates($this->db);
    }

    private function google(): GoogleWriter
    {
        return $this->googleWriter ??= new GoogleWriter($this->db, new GoogleAuth($this->db, config()), new Feeds($this->db, null, config()));
    }

    /** Runs just before a Google call; null when no request credential is attached. */
    private function googleBeforeSend(?RequestAuthority $authority): ?\Closure
    {
        return $authority === null ? null : fn() => $authority->assertValid($this->db, false);
    }

    /** Saves Google's answer (and the local-only parts of the edit) behind the credential check. */
    private function googleCommit(?RequestAuthority $authority, callable $fn): mixed
    {
        return $this->db->tx(function () use ($authority, $fn): mixed {
            $authority?->assertValid($this->db);
            return $fn();
        });
    }

    private static function requireGoogleId(array $row): string
    {
        $id = (string) ($row['google_event_id'] ?? '');
        if ($id === '') {
            throw new HttpError('google_unsynced', 'This event has not finished syncing from Google Calendar yet; refresh the calendar and try again.', 409);
        }
        return $id;
    }

    /**
     * A new row's identity and bookkeeping, which on a Google calendar the
     * sync writes when it stores Google's answer (Feeds::sync, created_via
     * as this write's source): never carried over from the request's row.
     */
    private const GOOGLE_ROW_IDENTITY = ['user_id', 'calendar_id', 'uid', 'source', 'created_via', 'created_at', 'updated_at'];

    /**
     * Columns a write sets, split into Google's and the ones only kept here
     * (reminders, coordinates, the trip and floating flags, and any column
     * added later): the one split of every Google writer, a create's row
     * as a patch's fields, so neither can keep a column the other drops.
     *
     * @return array{0:array,1:array} Google-owned columns and local-only columns
     */
    private static function splitGoogleFields(array $fields): array
    {
        $google = array_intersect_key($fields, array_flip(GoogleWriter::GOOGLE_COLUMNS));
        $local = array_diff_key($fields, $google);
        return [$google, $local];
    }

    /**
     * The body of a PATCH setting $googleFields on $row (GoogleWriter::patchOf):
     * only the fields Google holds that it changes; the event's link travels
     * as Google's `source`, and one removed goes as null, which clears it
     * there (a PATCH keeps what it doesn't name). Empty when it changes
     * nothing Google holds: the change is held here alone and sends nothing.
     */
    private static function patchBody(array $row, array $googleFields): array
    {
        return GoogleWriter::patchOf(GoogleWriter::body($row), GoogleWriter::body(array_merge($row, $googleFields)));
    }

    /**
     * The Activity entry of a write to Google. $google (GoogleUndo::details)
     * is what to send back: given, the entry is undoable; that is every
     * write here to one Google resource, an event in no series or one
     * occurrence of a series, which Google keeps as a resource of its own
     * (the probe's groups 2, 5 and 6). A whole-series change records
     * through googleSeriesJournal. Without $google the entry is log-only:
     * a change that sent Google nothing, or Review's Finish and Put back,
     * which are themselves the way back from a half-done change. $tables
     * (the row and its links before and after) are kept with $google, so
     * the undo puts back what the edit changed here as well (GoogleUndo).
     *
     * @param array{0:array,1:array}|null $tables
     */
    private function googleJournal(int $userId, string $summary, array $calendar, ?int $eventId = null, ?array $google = null, ?array $tables = null, ?array $touches = null, ?array $details = null, array $kept = [], ?string $note = null): void
    {
        $summary = GoogleUndo::line($summary, (string) $calendar['name'], $kept, [], $note);
        if ($google !== null) {
            $this->googleUndo()->record($userId, $eventId ?? 0, $summary, $google, $touches, 'update', $tables);
            return;
        }
        // No snapshots, but what it changed is known: what the caller read
        // it changed (Review's Finish and Put back: the series' rows before
        // and after, Undo::touchesOf), else the event, which an older undo
        // of it (its tags, say) stands on.
        $touches ??= $eventId !== null ? [[Undo::keyOf('events', ['id' => $eventId]), '*']] : [];
        $this->undo->record($userId, 'event', $eventId ?? 0, 'update', null, null, $summary, $details, touches: $touches);
    }

    private function googleUndo(): GoogleUndo
    {
        return new GoogleUndo($this->db, $this->undo);
    }

    /**
     * The Activity entry of a whole-series change on a Google calendar (a
     * plan for all events or from a day on, a series made or deleted
     * whole): undoable, its befores sent back through GoogleSeries and its
     * rows' snapshots put back (GoogleUndo::recordSeries).
     *
     * @param list<array> $befores
     */
    private function googleSeriesJournal(int $userId, string $summary, array $calendar, int $eventId, array $befores, array $beforeTables, array $afterTables, array $kept = [], array $touches = []): void
    {
        // Composed from its parts (GoogleUndo::line): what was done, the calendar, what Google kept.
        $this->googleUndo()->recordSeries($userId, $eventId, $summary, $calendar, $befores, $beforeTables, $afterTables, null, $kept, touches: $touches);
    }

    /**
     * A series entry's snapshot (GoogleUndo::seriesTables): the rows of
     * these series uids on the calendar, the rows $ids name, and their links.
     *
     * @param list<string> $uids
     * @param list<int> $ids
     */
    private function googleSeriesTables(array $calendar, array $uids, array $ids = []): array
    {
        return $this->googleUndo()->seriesTables((int) $calendar['id'], $uids, $ids);
    }

    /** The etag a Google answer carries, or null. */
    private static function answerEtag(?array $resp): ?string
    {
        return is_array($resp) && isset($resp['etag']) && is_string($resp['etag']) && $resp['etag'] !== '' ? $resp['etag'] : null;
    }

    private function googleCreate(int $userId, array $calendar, array $row, array $in, ?RequestAuthority $authority = null): array
    {
        $resp = $this->google()->insert($calendar, $row, $this->googleBeforeSend($authority));
        $id = $this->googleCommit($authority, function () use ($calendar, $resp, $row, $userId, $in): ?int {
            // An insert sends the whole event, its recurrence with it.
            $this->google()->apply($calendar, [$resp], GoogleWriter::sendsRecurrence(GoogleWriter::body($row)));
            $created = $this->google()->rowByGoogleId((int) $calendar['id'], (string) ($resp['id'] ?? ''));
            if ($created === null) {
                return null; // what Google answered is still kept
            }
            $id = (int) $created['id'];
            // What the request set that Google doesn't hold, back on the
            // row the sync stored from Google's answer.
            [, $local] = self::splitGoogleFields(array_diff_key($row, array_flip(self::GOOGLE_ROW_IDENTITY)));
            if ($local !== []) {
                $this->db->update('events', $local, 'id = ?', [$id]);
            }
            if (!empty($in['tagNames']) && is_array($in['tagNames'])) {
                $this->labels->setEventTags($userId, $id, $in['tagNames']);
            }
            $this->applyPeoplePatch($userId, $id, $in);
            return $id;
        });
        if ($id === null) {
            throw new HttpError('google_write_failed', 'Google Calendar accepted the event but it did not come back here', 502);
        }
        if (empty($row['rrule'])) {
            $this->googleJournal($userId, "Created '" . (string) $row['title'] . "'", $calendar, $id,
                GoogleUndo::details(GoogleUndo::CREATE, $calendar, (string) ($resp['id'] ?? ''), null, null, self::answerEtag($resp)));
        } else {
            // A series made whole: its undo is its removal.
            $made = $this->db->one('SELECT * FROM events WHERE id = ?', [$id]);
            $this->googleSeriesJournal($userId, "Created '" . (string) $row['title'] . "'", $calendar, $id,
                [GoogleSeries::removalOf(GoogleSeries::stateOf($made, []))], [], $this->googleSeriesTables($calendar, [(string) $made['uid']]));
        }
        return $this->get($userId, $id);
    }

    private function googlePatchAll(int $userId, array $calendar, array $event, array $in, ?RequestAuthority $authority = null): void
    {
        $id = (int) $event['id'];
        // What the request means is read against what the person was shown
        // (requestBase). On the conflict choice's path a time is sent whole
        // or refused, so nothing of it is taken from the base; with no
        // `over` the base is the row, as in 1.5.6.
        $base = $this->requestBase($userId, $event, $this->requestOver);
        // An edited day changed by its own row is one day of a repeating
        // event (the page "Slice 2"): its base is the day's (dayBase).
        $day = null;
        if (!empty($event['recurrence_parent_id']) && $this->choosesDayOverGoogle($userId)) {
            $master = $this->db->one('SELECT * FROM events WHERE id = ? AND deleted_at IS NULL', [(int) $event['recurrence_parent_id']]);
            if ($master !== null && !empty($master['google_event_id'])) {
                $day = ['master' => $master, 'key' => (string) $event['recurrence_instance_utc']];
                $base = $this->dayBase($userId, $this->dayRow($master, $event, $day['key']));
            }
        }
        $columns = $this->columnPatch($base, $in);
        [$googleFields, $localFields] = self::splitGoogleFields($columns);
        // Only what Google holds goes to Google; a change of nothing it
        // holds sends nothing and is written here as a local change.
        $body = $googleFields === [] ? [] : self::patchBody($event, $googleFields);
        // What needs no answer from Google is decided before Google is asked:
        // the trip rules over the rows as the commit will leave them, the
        // flag put back after, so a refusal sends Google nothing (not even
        // the conflict choice's read) and the read is stored over the row as
        // it stands, a question leaving nothing of the request written. The
        // commit writes the flag with the other local columns.
        $this->tripRules($id, $localFields, putBack: true);
        $read = null;
        $items = null;
        if ($body !== [] && ($day !== null || $this->choosesOverGoogle($userId, $event))) {
            // The conflict choice: Google read and stored first, then the
            // fields to send, or a question and nothing of the request written.
            // Its read is the write's condition (patch, below): one read.
            $step = $this->googleChoice($userId, $calendar, $event, $base, $googleFields, $authority, $day);
            if ($step === null) {
                return;
            }
            if ($step['event'] === null) {
                // The day's row went with the read and nothing was asked: today's refusal, the read kept.
                $this->googleDeferred = new HttpError('google_conflict', GoogleWriter::CONFLICT_MESSAGE, 409);
                return;
            }
            ['event' => $event, 'read' => $read, 'items' => $items, 'columns' => $googleFields] = $step;
            $in = self::withoutKept($in, $step['kept']);
            $body = $googleFields === [] ? [] : self::patchBody($event, $googleFields);
        }
        // The row and its links before and after, as a local edit keeps
        // them: every column it changed is in the entry, Google's sent back
        // to Google on undo, the rest put back here (GoogleUndo).
        $before = ['events' => [$event]] + Undo::linksOf($this->db, [$id]);
        $resp = null;
        if ($body !== []) {
            $googleId = self::requireGoogleId($event);
            $resp = $this->google()->patch($calendar, $googleId, $body, $this->googleBeforeSend($authority), $read, items: $items);
        } else {
            $localFields += $googleFields;
            $googleFields = [];
        }
        $this->googleCommit($authority, function () use ($calendar, $resp, $body, $id, $userId, $localFields, $in, $event): void {
            $held = function () use ($id, $userId, $localFields, $in): void {
                if ($localFields !== []) {
                    $this->db->update('events', $localFields + ['updated_at' => Time::nowDb()], 'id = ?', [$id]);
                }
                if (array_key_exists('tagNames', $in) && is_array($in['tagNames'])) {
                    $this->labels->setEventTags($userId, $id, $in['tagNames']);
                }
                $this->applyPeoplePatch($userId, $id, $in);
            };
            // A day's row exists for its own fields and for whatever refers to
            // it. What the request sets that is held here alone (tags,
            // people, reminders, coordinates) is written, and listed as the
            // day's own, before Google's answer is stored, as googlePatchThis
            // writes a day's row first: the store then keeps the row when
            // the request gives the day something of its own, and takes it
            // only when the request leaves it nothing.
            $day = !empty($event['recurrence_parent_id']);
            if ($day) {
                $held();
                $this->ownAfterRowEdit($event, array_intersect_key($in, array_flip(\BetterCal\Domain\Series\OwnFields::feedEditKeys())));
            }
            if ($resp !== null) {
                $this->google()->apply($calendar, [$resp], GoogleWriter::sendsRecurrence($body));
            }
            if ($day && $this->leftAfter($id)[0] === null) {
                return; // nothing of its own left: an ordinary day again, its row gone with the answer
            }
            if (!$day) {
                $held();
            }
            $this->ownAfterRowEdit($event, $in);
        });
        // A write that leaves a day with nothing of its own is a success, the
        // day an ordinary day of its repeating event again: never "not found"
        // (leftAfter, the one reading of what a day's write left). An event
        // in no series is still read as before.
        [$left, $after] = $this->leftAfter($id);
        if ($left === null && empty($event['recurrence_parent_id'])) {
            $left = $this->get($userId, $id);
        }
        if ($googleFields !== []) {
            // The fields it changed at Google are named, so its undo sends
            // back those alone (GoogleUndo).
            $was = GoogleUndo::bodyOf($event);
            $this->googleJournal($userId, "Updated '" . (string) $event['title'] . "'", $calendar, $left === null ? (int) $event['recurrence_parent_id'] : $id,
                GoogleUndo::details(GoogleUndo::EDIT, $calendar, (string) $event['google_event_id'], $was, $event['google_etag'] ?? null, self::answerEtag($resp),
                    ['changed' => GoogleUndo::editChanged($was, $left, $resp)]),
                [$before, $after]);
        } elseif (Undo::anyChange($before, $after)) {
            // Held here alone: Google is sent nothing, and the entry undoes here.
            $this->undo->record($userId, 'event', $id, 'update', $before, $after);
        }
    }

    private function googlePatchThis(int $userId, array $calendar, array $master, array $in, ?RequestAuthority $authority = null): void
    {
        $instanceUtc = $this->requireInstance($in, $master);
        $masterId = (int) $master['id'];
        $allDay = (int) $master['all_day'] === 1;
        $existing = $this->db->one(
            'SELECT * FROM events WHERE recurrence_parent_id = ? AND recurrence_instance_utc = ? AND deleted_at IS NULL',
            [$masterId, $instanceUtc]
        );
        if (array_key_exists('useSeries', $in)) {
            // "Use series value" by the master and the day's key, as on a local calendar.
            if (!is_array($in['useSeries']) || array_diff_key($in, array_flip(['scope', 'instanceStart', 'useSeries'])) !== []) {
                throw HttpError::badRequest('useSeries is a list of field names, sent on its own with scope this and instanceStart');
            }
            if ($existing !== null) {
                $this->useSeriesValues($userId, $master, $existing, $in['useSeries'], $calendar, $authority);
            }
            return;
        }
        // The conflict choice for one day (the page "Slice 2"), when the edit
        // changes what Google holds of it: the repeating event read and
        // stored, then a question and nothing written, or the rows as stored
        // and the request without what Google Calendar changed and it did not.
        $items = null;
        if ($this->choosesDayOverGoogle($userId)) {
            $dayRow = $this->dayRow($master, $existing, $instanceUtc);
            $base = $this->dayBase($userId, $dayRow);
            [$wantedCols] = $this->placedThis($base, $this->columnPatch($base, $in, $instanceUtc, forOverride: true), $master, $in);
            [$wantedGoogle] = self::splitGoogleFields($wantedCols);
            if ($wantedGoogle !== [] && self::patchBody($dayRow, $wantedGoogle) !== []) {
                $step = $this->googleChoice($userId, $calendar, $dayRow, $base, $wantedGoogle, $authority, ['master' => $master, 'key' => $instanceUtc]);
                if ($step === null) {
                    return;
                }
                ['master' => $master, 'event' => $existing, 'items' => $items] = $step;
                $in = self::withoutKept($in, $step['kept']);
                if (array_diff(array_keys($in), ['scope', 'instanceStart']) === []) {
                    return; // everything it set, Google Calendar had changed and it had not: nothing left to write
                }
            }
        }
        // An edited day never takes the flag this way (forOverride): the
        // rows stand as the commit will leave them.
        $this->tripRules();
        $resp = null;
        $instanceId = null;
        $undo = null; // what to send back (GoogleUndo)
        $occurrence = null;
        $made = null; // the occurrence as this edit leaves it, when it has no row yet
        $googleFields = [];
        // The row and its links before, as googlePatchAll keeps them: none
        // for an ordinary day, whose row this edit makes.
        $before = $existing !== null ? ['events' => [$existing]] + Undo::linksOf($this->db, [(int) $existing['id']]) : [];
        $changed = []; // the fields this edit changed, read from the request before placement
        if ($existing !== null) {
            // The day starts where the own list this edit leaves puts it.
            [$cols, $changed] = $this->placedThis($existing, $this->columnPatch($existing, $in, $instanceUtc, forOverride: true), $master, $in);
            [$googleFields, $localFields] = self::splitGoogleFields($cols);
            $body = $googleFields === [] ? [] : self::patchBody($existing, $googleFields);
            if ($body !== []) {
                // A local-only override (attendance, reminders) has no Google
                // id; the occurrence's instance id addresses it at Google.
                $googleId = !empty($existing['google_event_id'])
                    ? (string) $existing['google_event_id']
                    : GoogleWriter::instanceId(self::requireGoogleId($master), $instanceUtc, $allDay);
                $resp = $this->google()->patch($calendar, $googleId, $body, $this->googleBeforeSend($authority), items: $items);
                $undo = [$googleId, GoogleUndo::bodyOf($existing), $existing['google_etag'] ?? null];
            }
        } else {
            // The occurrence becomes an exception at Google, when the edit
            // changes what Google shows of it: its instance id patched
            // with the occurrence as it should now be. A change held here
            // alone (tags, people, reminders, attendance) sends nothing,
            // so Google keeps no record of the day equal to its series.
            $override = $this->occurrenceRow($master, $instanceUtc);
            [$patch, $changed] = $this->placedThis($override, $this->columnPatch($override, $in, $instanceUtc, forOverride: true), $master, $in);
            [$patchGoogle, $localFields] = self::splitGoogleFields($patch);
            // Before: the occurrence as it showed, the series' at that date.
            $shown = GoogleWriter::instanceBody($override);
            $occurrence = $override;
            $override = array_merge($override, $patch);
            $instanceId = GoogleWriter::instanceId(self::requireGoogleId($master), $instanceUtc, $allDay);
            $body = self::patchBody($occurrence, $patchGoogle);
            if ($body !== []) {
                $resp = $this->google()->patch($calendar, $instanceId, $body, $this->googleBeforeSend($authority), items: $items);
            }
            // Journaled as a write to that resource either way: the row it
            // makes here is undone with the fields it changed at Google,
            // none for a change held here alone (GoogleUndo).
            $undo = [$instanceId, $shown, null];
            $made = $override;
        }
        $rowId = null; // the day's row as the edit leaves it, when it keeps one
        $found = $this->googleCommit($authority, function () use ($calendar, $resp, $existing, $instanceId, $masterId, $master, $instanceUtc, $occurrence, $made, $userId, $googleFields, $localFields, $in, $changed, &$rowId): bool {
            if ($existing !== null) {
                $rowId = (int) $existing['id'];
                // The row as this edit leaves it, written before Google's
                // answer is stored: the sync reads a field it finds unchanged
                // as keeping its ownership (Rows from Elsewhere), so a value
                // the person set to the series' own stays the day's own, and
                // a day left with nothing of its own goes back to the series.
                $fields = $googleFields + $localFields;
                $after = array_merge($existing, $fields);
                $fields['override_fields'] = $this->ownAfterThis($after, $master, $changed);
                if ($fields !== []) {
                    $this->db->update('events', $fields + ['updated_at' => Time::nowDb()], 'id = ?', [$rowId]);
                }
            }
            if ($resp !== null) {
                // One day's write: an instance's body never says the series' recurrence.
                $this->google()->apply($calendar, [$resp], false);
            }
            if ($existing !== null) {
                if ($this->db->one('SELECT id FROM events WHERE id = ? AND deleted_at IS NULL', [$rowId]) === null) {
                    $rowId = null;
                    return true; // an ordinary occurrence again: the sync took the row
                }
            } else {
                $created = $this->google()->rowByGoogleId((int) $calendar['id'], (string) ($resp['id'] ?? $instanceId));
                if ($created === null) {
                    // Nothing sent (what changed is held here alone: tags,
                    // people, reminders, attendance), or Google's answer
                    // equals the series on that day, which the sync stores
                    // no row for (Feeds::sync, an ordinary occurrence). The
                    // day's row is this writer's, under Google's identity
                    // for the occurrence (a later edit of its Google fields
                    // patches that id) and as the sync would have made it (a
                    // Google calendar's rows are Google's: a cancelled day
                    // takes it, as a poll's does). A poll that reads the
                    // calendar whole keeps it while its series has the day,
                    // though Google holds no record of it: its own part is
                    // held here alone (Feeds::sync, rows the feed no longer
                    // carries).
                    $created = array_merge($made, [
                        'recurrence_parent_id' => $masterId,
                        'recurrence_instance_utc' => $instanceUtc,
                        'google_event_id' => (string) ($resp['id'] ?? $instanceId),
                        'google_etag' => is_string($resp['etag'] ?? null) && $resp['etag'] !== '' ? $resp['etag'] : null,
                        'source' => 'feed',
                        // Made by this edit, as a row the sync stores from an answer is (Feeds::sync, madeVia).
                        'created_via' => ActivityContext::get(),
                        // Owning nothing yet: what this edit changed is added below.
                        'override_fields' => OwnFieldsList::encode([]),
                    ]);
                    $created['id'] = (int) $this->db->insert('events', $created);
                }
                $rowId = (int) $created['id'];
                // Same event on one day: its trip flag is the series' (a series column); its tags and people follow below.
                if ((int) ($master['is_container'] ?? 0) === 1 && !array_key_exists('is_container', $localFields)) {
                    $localFields['is_container'] = 1;
                }
            }
            if ($localFields !== []) {
                $this->db->update('events', $localFields + ['updated_at' => Time::nowDb()], 'id = ?', [$rowId]);
            }
            if (array_key_exists('tagNames', $in) && is_array($in['tagNames'])) {
                $this->labels->setEventTags($userId, $rowId, $in['tagNames']);
            }
            $this->applyPeoplePatch($userId, $rowId, $in);
            // The day's own list, as every writer keeps it (Own Fields): what
            // this edit changed, on top of what the row owned (the sync's
            // reading of Google's answer infers only Google's fields).
            $stored = $this->db->one('SELECT * FROM events WHERE id = ?', [$rowId]);
            $this->db->run('UPDATE events SET override_fields = ? WHERE id = ?', [$this->ownAfterThis($stored, $master, $changed), $rowId]);
            // The tags and people it doesn't own are the series' (OwnFields::follow).
            OwnFieldsList::follow($this->db, $masterId, [$rowId]);
            return true;
        });
        if (!$found) {
            throw new HttpError('google_write_failed', 'Google Calendar accepted the change but the occurrence did not come back here', 502);
        }
        // The row and its links after: none for a day the edit made
        // ordinary again. With the row before, the entry says what the edit
        // changed here, a row it made included, so its undo puts back
        // exactly that (GoogleUndo, Undo::restoreSnapshots).
        [$stored, $after] = $this->leftAfter($rowId);
        $summary = "Updated one occurrence of '" . (string) $master['title'] . "'";
        if ($undo === null) {
            // Held here alone: Google is sent nothing, and the entry undoes here.
            if (Undo::anyChange($before, $after)) {
                $this->undo->record($userId, 'event', (int) $existing['id'], 'update', $before, $after, $summary);
            }
            return;
        }
        $this->googleJournal($userId, $summary, $calendar, $masterId,
            GoogleUndo::details(GoogleUndo::EDIT, $calendar, $undo[0], $undo[1], $undo[2], self::answerEtag($resp),
                ['changed' => GoogleUndo::editChanged($undo[1], $stored, $resp)]),
            [$before, $after]);
    }

    /**
     * What a write left of a row, for its entry and its answer: the row and
     * its links, or neither. A day's write that leaves the day nothing of
     * its own makes it an ordinary day of its repeating event again and its
     * row goes with Google's answer (Feeds::sync): that is a success with no
     * row, never "not found". The one reading every write to a day by a row
     * goes through (googlePatchThis, googlePatchAll).
     *
     * @return array{0:?array, 1:array} the row or null, and its snapshot tables
     */
    private function leftAfter(?int $rowId): array
    {
        $row = $rowId === null ? null : $this->db->one('SELECT * FROM events WHERE id = ? AND deleted_at IS NULL', [$rowId]);
        return [$row, $row === null ? [] : ['events' => [$row]] + Undo::linksOf($this->db, [(int) $row['id']])];
    }

    /** "Nov 7" for an activity line: an all-day date as stored, a timed day on the series' clock. */
    private function journalDay(int $userId, array $master, \DateTimeImmutable $at): string
    {
        if ((int) $master['all_day'] === 1) {
            return $at->setTimezone(Time::utc())->format('M j');
        }
        return $at->setTimezone(Time::displayZone((string) $master['tzid'], Settings::homeTzid($this->db, $userId)))->format('M j');
    }

    private function googleDeleteAll(int $userId, array $calendar, array $event, ?RequestAuthority $authority = null): void
    {
        $googleId = self::requireGoogleId($event);
        // What the row has of its own goes with it, and comes back with an
        // undo: an event's in the entry's details, a series' as its rows'
        // snapshot, with the series as it was to send back (GoogleSeries).
        $summary = "Deleted '" . (string) $event['title'] . "'";
        if (!empty($event['rrule'])) {
            // A series goes through GoogleSeries as its removal target: the
            // master cancelled, then every record of it Google still lists
            // live (Google lists a removed series' records with it), so no
            // edited day outlives its series there or comes back by a poll.
            $rows = $this->db->all('SELECT * FROM events WHERE recurrence_parent_id = ? AND deleted_at IS NULL ORDER BY id', [(int) $event['id']]);
            $before = GoogleSeries::stateOf($event, $rows);
            $beforeTables = $this->googleSeriesTables($calendar, [(string) $event['uid']]);
            try {
                $out = $this->googleSeries()->apply($userId, $calendar, [GoogleSeries::removalOf($before)], (string) $event['title'], $summary, (int) $event['id'], $this->googleBeforeSend($authority));
            } catch (HttpError $e) {
                if (!GoogleSeries::reachedGoogle($e)) {
                    throw $e; // nothing at Google: nothing here either, the transaction rolls back whole
                }
                $this->googleDeferred = $e;
                return;
            }
            $this->googleCommit($authority, function () use ($calendar, $out): void {
                $this->googleSeries()->store($calendar, $out['readbacks'], $out['targets']);
                $this->googleSeries()->settle($out['pending']);
            });
            $this->googleAfter($userId, $calendar, (int) $event['id'], (string) $event['title'], $summary, $out['differences'],
                [$out['befores'], $beforeTables, $this->googleSeriesTables($calendar, [(string) $event['uid']])]);
            return;
        }
        $read = null;
        $items = null;
        $gone = false;
        if ($this->choosesOverGoogle($userId, $event)) {
            // The conflict choice: a delete wants every field, so any change
            // at Google since the event was shown is asked about.
            try {
                $step = $this->googleChoice($userId, $calendar, $event, $this->requestBase($userId, $event, $this->requestOver), null, $authority);
                if ($step === null) {
                    return;
                }
                ['event' => $event, 'read' => $read, 'items' => $items] = $step;
            } catch (HttpError $e) {
                if (!GoogleWriter::gone($e)) {
                    throw $e;
                }
                $gone = true;
            }
        }
        $undo = GoogleUndo::details(GoogleUndo::DELETE, $calendar, $googleId, ['status' => GoogleUndo::bodyOf($event)['status']],
            $event['google_etag'] ?? null, null, ['local' => $this->googleUndo()->localOf($event)]);
        $gone = $gone || $this->googleRemove($calendar, $googleId, $authority, $read, $items);
        $this->googleCommit($authority, fn() => $this->google()->apply($calendar, [], false, [GoogleWriter::tombstone((string) $event['uid'], null)]));
        $this->googleJournal($userId, $summary, $calendar, (int) $event['id'], $undo, note: $gone ? GoogleWriter::ALREADY_GONE : null);
    }

    /** Whether a change to $event goes through the conflict choice: the setting on, and an event in no series. */
    private function choosesOverGoogle(int $userId, array $event): bool
    {
        return empty($event['rrule']) && empty($event['recurrence_parent_id']) && Settings::googleConflictChoice($this->db, $userId);
    }

    /**
     * The step every write to one Google event in no series goes through
     * with the setting on (docs/design/google-conflict-choice.md, the page
     * "1.5.7, Slice 1"): Google read and the read stored as a poll stores it
     * (GoogleWriter::readAndStore), the base being what the request's `over`
     * says the person was shown, else the row; then, field by field
     * (GoogleConflict::threeWay), either the question, left for after the
     * transaction (throwDeferred) so the store commits and nothing of the
     * request is written, or the row as stored, the read and its list for
     * the write's condition, and the columns to send: those of each field to
     * send, whole, and the request's columns that are no field (a zone, a
     * rule). $baseRow: the row the request was made against (requestBase).
     * $columns: the Google columns the request sets, read against $baseRow;
     * null for a delete, which wants every field. Sets `kept` (kept()).
     *
     * @return array{event:array, read:array, items:list<array>, columns:array<string,mixed>}|null null: asked
     */
    private function googleChoice(int $userId, array $calendar, array $event, array $baseRow, ?array $columns, ?RequestAuthority $authority, ?array $day = null, bool $undo = false): ?array
    {
        $wantedRow = array_merge($baseRow, $columns ?? []);
        // The one check of a time's values on a request carrying `over` (the
        // page "1.5.7, Slice 1", (b), T4): the time as resolved, after every
        // reading between the request's entry and here, and the base read
        // from `over`, each end after its start, before Google is read.
        if ($this->requestOver !== []) {
            self::resolvedTime($baseRow);
            self::resolvedTime($wantedRow);
        }
        $wanted = $columns === null
            ? array_fill_keys(GoogleConflict::FIELDS, GoogleConflict::DELETE)
            : array_intersect_key(GoogleConflict::mapOf($wantedRow), array_flip(GoogleConflict::fieldsIn($columns)));
        $row = null; // the day's own row once the read is stored, when it has one
        $from = null; // where each change to a day was made (GoogleConflict::from)
        if ($day === null) {
            $step = $this->google()->readAndStore($calendar, self::requireGoogleId($event), GoogleConflict::mapOf($baseRow), $wanted, $this->googleBeforeSend($authority));
            $stored = $this->get($userId, (int) $event['id']);
        } else {
            // One day of a repeating event (the page "Slice 2"): the repeating
            // event read and stored whole, then the day as stored after it.
            ['master' => $master, 'key' => $key] = $day;
            $step = $this->google()->readAndStore($calendar, self::requireGoogleId($master), GoogleConflict::mapOf($baseRow), $wanted, $this->googleBeforeSend($authority),
                ['id' => (string) $master['google_event_id'], 'uid' => (string) $master['uid'], 'key' => $key]);
            $masterNow = $this->db->one('SELECT * FROM events WHERE id = ? AND deleted_at IS NULL', [(int) $master['id']]);
            // (d): still a day of the repeating event as stored after the read,
            // by the one reading of what an occurrence is (requireInstance).
            if ($step['outcomes'] === null || $masterNow === null || !$this->stillDay($masterNow, $key)) {
                if ($columns === null) {
                    return ['gone' => true]; // a delete of a day that is gone already has nothing left to do
                }
                $this->googleDeferred = new HttpError('google_conflict', GoogleConflict::dayGone((string) ($masterNow['title'] ?? $master['title']), $undo), 409);
                return null;
            }
            $row = $this->db->one('SELECT * FROM events WHERE recurrence_parent_id = ? AND recurrence_instance_utc = ? AND deleted_at IS NULL', [(int) $master['id'], $key]);
            $stored = $this->dayRow($masterNow, $row, $key);
            $seriesWas = GoogleConflict::mapOf(GoogleSeries::dayStored($master, null, $key));
            $seriesNow = GoogleConflict::mapOf(GoogleSeries::dayStored($masterNow, null, $key));
            $storedMap = GoogleConflict::mapOf($stored);
            $from = static fn(string $f): array => ['from' => GoogleConflict::from($f, $seriesWas, $seriesNow, $storedMap)];
        }
        $keptFields = GoogleConflict::having($step['outcomes'], 'kept');
        $kept = $this->keptOf($stored, $keptFields);
        $asked = GoogleConflict::having($step['outcomes'], 'ask');
        if ($asked !== []) {
            $was = $this->servedFields($baseRow);
            $now = $this->servedFields($stored);
            $yours = $columns === null ? null : $this->servedFields($wantedRow);
            $fields = array_map(static fn(string $f): array => ['field' => $f, 'was' => $was[$f], 'now' => $now[$f], 'yours' => $yours === null ? null : $yours[$f]] + ($from === null ? [] : $from($f)), $asked);
            $shown = $day === null ? null : $was['time'];
            $this->googleDeferred = new HttpError('google_changed', GoogleConflict::message((string) $was['title'], $fields, $columns === null, null, $shown, $undo), 409,
                ($shown === null ? [] : ['day' => $shown]) + ($undo ? ['name' => (string) $was['title']] : []) + ['fields' => $fields, 'kept' => $kept]); // name: the title an undo's sentences name the event by, which its caller was not shown
            return null;
        }
        $this->googleKept = $kept;
        $send = [];
        foreach (GoogleConflict::having($step['outcomes'], 'send') as $field) {
            foreach (array_merge(GoogleConflict::COLUMNS[$field], $field === 'time' ? ['tzid'] : []) as $column) {
                $send[$column] = $wantedRow[$column] ?? null;
            }
        }
        $fieldColumns = array_merge(...array_values(GoogleConflict::COLUMNS));
        $out = ['read' => $step['read'], 'items' => $step['items'], 'columns' => $send + array_diff_key($columns ?? [], array_flip($fieldColumns)), 'kept' => $keptFields, 'gone' => false];
        // A day's write is conditional on the list, its own version found there (or read by its id): no single read.
        return $day === null ? ['event' => $stored] + $out : ['event' => $row, 'master' => $masterNow, 'read' => null] + $out;
    }

    /**
     * The step for the undo of an edit to one event or one day
     * (docs/design/google-conflict-choice.md, the page "Slice 3a", (b) and
     * (c)): googleChoice, told only that the sentences are an undo's. The
     * base is the row as stored ($row; a day as the series' state reads it,
     * dayRow), under what the entry left ($left, the columns of the fields
     * it changed), under what `over` says was shown; $wanted is the columns
     * the undo puts back. Called outside a transaction (the undo's write to
     * Google comes before its commit), so a question or a day's refusal is
     * thrown here, the store kept. $day: the repeating event's row and the
     * day's key.
     *
     * @param array<string,mixed> $left
     * @param array<string,mixed> $wanted
     * @param array{master:array, key:string}|null $day
     * @return array{event:?array, read:?array, items:list<array>, columns:array<string,mixed>, kept:list<array>}
     */
    public function undoChoice(int $userId, array $calendar, array $row, array $left, array $wanted, array $over, ?RequestAuthority $authority, ?array $day = null): array
    {
        $event = $day === null ? $row : $this->dayRow($day['master'], $row, $day['key']);
        $base = array_merge($event, $left);
        $base = array_merge($base, $this->overColumns($userId, $base, $over));
        $this->googleKept = [];
        $step = $this->googleChoice($userId, $calendar, $event, $base, $wanted, $authority, $day, true);
        $this->throwDeferred();
        return ['kept' => $this->googleKept] + (array) $step;
    }

    /** The PATCH that sets $columns on $row (patchBody), for the undo's send. */
    public static function undoBody(array $row, array $columns): array
    {
        return self::patchBody($row, $columns);
    }

    /** Whether one day of a repeating event goes through the conflict choice (the page "Slice 2"): the setting, the one switch. */
    private function choosesDayOverGoogle(int $userId): bool
    {
        return Settings::googleConflictChoice($this->db, $userId);
    }

    /** Whether $key is still a day of the repeating event $master as stored (the page "Slice 2", (d)): requireInstance's reading, asked of the key itself. */
    private function stillDay(array $master, string $key): bool
    {
        if (empty($master['rrule'])) {
            return false;
        }
        $at = Time::fromDb($key);
        try {
            return $this->requireInstance(['instanceStart' => (int) $master['all_day'] === 1 ? Time::dayOf($at, true, null) : Time::iso($at)], $master) === $key;
        } catch (HttpError $e) {
            if ($e->errorCode !== 'invalid_recurrence_instance') {
                throw $e;
            }
            return false;
        }
    }

    /** One occurrence of a repeating event as a row of its own, not yet stored: the series' fields at that day. */
    private function occurrenceRow(array $master, string $instanceUtc): array
    {
        $start = Time::fromDb($instanceUtc);
        $row = $this->copyForChild($master);
        $row['rrule'] = null;
        $row['exdates_json'] = null;
        $row['start_utc'] = Time::toDb($start);
        $row['end_utc'] = Time::toDb($start->add(new \DateInterval('PT' . Recurrence::durationSeconds($master) . 'S')));
        return $row;
    }

    /**
     * One day of a repeating event as a row, as the series' state reads it
     * (the page "Slice 2", (b); GoogleSeries::dayStored): its own row with
     * each field it does not own read from the repeating event, or, an
     * ordinary day, the repeating event's row at that day.
     */
    private function dayRow(array $master, ?array $row, string $key): array
    {
        return array_merge($row ?? ['id' => 0] + $this->occurrenceRow($master, $key), GoogleSeries::dayStored($master, $row, $key));
    }

    /** The row a request for one day was made against: the day as stored (dayRow), with what `over` says the person was shown (overColumns). */
    private function dayBase(int $userId, array $dayRow): array
    {
        return $this->requestOver === [] ? $dayRow : array_merge($dayRow, $this->overColumns($userId, $dayRow, $this->requestOver));
    }

    /** The request's keys that set each compared field. */
    private const FIELD_KEYS = ['title' => ['title'], 'description' => ['description'], 'location' => ['location'], 'url' => ['url'], 'status' => ['status'], 'showAs' => ['showAs'],
        'time' => ['start', 'end', 'allDay', 'tzid', 'typed']];

    /**
     * A request without the keys of the fields the conflict choice kept: a
     * field set at the value the person was shown, which Google Calendar has
     * changed since, is not written (sending it would put the old value back).
     *
     * @param list<string> $kept
     */
    private static function withoutKept(array $in, array $kept): array
    {
        foreach ($kept as $field) {
            $in = array_diff_key($in, array_flip(self::FIELD_KEYS[$field] ?? []));
        }
        return $in;
    }

    /** A time's keys, one value (the page "1.5.7, Slice 1", (b), T1): the clock-time flag is a field of its own. */
    public const TIME_KEYS = ['start', 'end', 'allDay', 'tzid'];

    /** The refusal of a time sent in parts on a request carrying `over`, which only a client older than the rule sends (T2). */
    public const CLIENT_OUTDATED = 'Better-Cal was updated. Reload the page and make the change again.';

    /**
     * Whether $in (a request body or its `over`) names a time, and that it
     * names it whole: the entry check of a time on the conflict choice's
     * path (the page "1.5.7, Slice 1", (b), T2 and T4). False when it names
     * none (no time key and no typed clock); true when all four parts are
     * there and of the types the API reads (a boolean allDay, a zone it
     * knows, boundaries it can read as the kind says). Their values are not
     * judged here: they are read as the API reads any time, and the one
     * check of the resolved time is resolvedTime. A time in parts is 400
     * client_outdated.
     */
    public static function wholeTime(array $in): bool
    {
        if (array_intersect_key($in, array_flip([...self::TIME_KEYS, 'typed'])) === []) {
            return false;
        }
        $start = $in['start'] ?? null;
        $end = $in['end'] ?? null;
        $allDay = $in['allDay'] ?? null;
        $tzid = $in['tzid'] ?? null;
        $whole = is_string($start) && is_string($end) && is_bool($allDay) && is_string($tzid) && Time::isZone($tzid);
        try {
            foreach ($whole ? [$start, $end] : [] as $at) {
                $allDay ? Time::parseAllDay($at, 'UTC') : Time::parseIso($at, $tzid);
            }
        } catch (\InvalidArgumentException) {
            $whole = false;
        }
        if (!$whole) {
            throw new HttpError('client_outdated', self::CLIENT_OUTDATED, 400);
        }
        return true;
    }

    /**
     * The one check of a time's values (the page "1.5.7, Slice 1", (b), T4):
     * a row's time as it will be compared and written, its end after its
     * start, else 400 invalid_request in POST /events's words: a whole time
     * that is no event is an invalid time, not an old client (client_outdated
     * is a time in parts alone). Called by googleChoice, which every change
     * and delete on the conflict choice's path passes through right before
     * Google is read, for the base read from `over` and the time resolved
     * from the request.
     */
    private static function resolvedTime(array $row): void
    {
        if (Time::fromDb((string) $row['end_utc']) <= Time::fromDb((string) $row['start_utc'])) {
            throw HttpError::badRequest('end must be after start');
        }
    }

    /**
     * The row a request for one event was made against (the page "1.5.7,
     * Slice 1", (b)): for a change that goes through the conflict choice (an
     * event in no series on a Google calendar, the setting on) and carries
     * `over`, the row with the columns of `over` (overColumns), what the
     * person was shown; with no `over`, or on any other path, the row itself.
     * On that path a time is one value, in `over` and in $body alike
     * (wholeTime), so a time in parts is refused here, before Google is read
     * or anything written, and the base's time is `over`'s, never the row's.
     * $body: the request as it came in, checked too; null where it was
     * checked where it came in (fromViewer) or names no time.
     *
     * @param array<string,mixed> $over the request's `over`, by served key
     */
    public function requestBase(int $userId, array $row, array $over, ?array $body = null): array
    {
        $single = empty($row['rrule']) && empty($row['recurrence_parent_id']);
        if ($over === [] || !Settings::googleConflictChoice($this->db, $userId)) {
            return $row;
        }
        $calendar = $this->db->one('SELECT * FROM calendars WHERE id = ?', [(int) $row['calendar_id']]);
        if ($calendar === null || !GoogleWriter::bound($calendar)) {
            return $row;
        }
        if (!$single) {
            // One day of a repeating event (the page "Slice 2", (b)): its
            // base is built where the day is known (dayBase); here the
            // request is checked as it came in, a time whole in `over` and
            // in the body. A change to all events or from a day on carries
            // no `over` that is read.
            $scope = (string) ($body['scope'] ?? '');
            if ($body !== null && (!empty($row['recurrence_parent_id']) ? !in_array($scope, ['all', 'following'], true) : $scope === 'this')) {
                self::wholeTime($over);
                self::wholeTime(array_diff_key($body, ['over' => true]));
            }
            return $row;
        }
        self::wholeTime($over);
        if ($body !== null) {
            self::wholeTime(array_diff_key($body, ['over' => true]));
        }
        return array_merge($row, $this->overColumns($userId, $row, $over));
    }

    /**
     * The columns the request's `over` names, parsed exactly as the same keys
     * in a request body are (fromViewer, columnPatch): the base of the
     * conflict choice. Only the six fields' columns, and the time's zone
     * with them. A time is read in its own terms: `over`'s kind and zone
     * stand in for the row's before it is parsed, so nothing of the row's
     * time enters it (T4); whose clock a floating event's instants are on is
     * the row's flag, a field of its own.
     *
     * @return array<string,mixed>
     */
    public function overColumns(int $userId, array $row, array $over): array
    {
        $over = array_intersect_key($over, array_flip(['title', 'description', 'location', 'url', 'status', 'showAs', ...self::TIME_KEYS]));
        if ($over === []) {
            return [];
        }
        $timed = self::wholeTime($over);
        $shown = $timed ? array_merge($row, ['all_day' => $over['allDay'] ? 1 : 0, 'tzid' => Time::normalizeTzid($over['tzid'])]) : $row;
        $parsed = $this->columnPatch($shown, $this->onOwnClock($userId, $shown, $over));
        $columns = array_intersect_key($parsed, array_flip(array_merge(...array_values(GoogleConflict::COLUMNS))));
        return $timed ? $columns + ['tzid' => $parsed['tzid'] ?? $shown['tzid']] : $columns;
    }

    /**
     * A row's six fields as the API serves them (serializeFields): the form
     * of `over`, of a question's values and of `kept`. The time is whole,
     * {start, end, allDay, tzid}, an all-day time's zone UTC.
     *
     * @return array<string,mixed>
     */
    public function servedFields(array $row): array
    {
        // A floating row's on the viewer's clock, as serializeSingle serves it.
        [$start, $end] = Floating::span($row, Time::fromDb((string) $row['start_utc']), Time::fromDb((string) $row['end_utc']), $this->viewerFor([$row], (int) $row['user_id']));
        $s = $this->serializeFields($row, $start, $end, [], true);
        return ['title' => $s['title'], 'description' => $s['description'], 'location' => $s['location'], 'url' => $s['url'], 'status' => $s['status'], 'showAs' => $s['showAs'],
            'time' => ['start' => $s['start'], 'end' => $s['end'], 'allDay' => $s['allDay'], 'tzid' => $s['allDay'] ? 'UTC' : $s['tzid']]];
    }

    /**
     * `kept` for fields of $row: each with its value as served.
     *
     * @param list<string> $fields
     * @return list<array{field:string, now:mixed}>
     */
    public function keptOf(array $row, array $fields): array
    {
        $served = $fields === [] ? [] : $this->servedFields($row);
        return array_map(static fn(string $f): array => ['field' => $f, 'now' => $served[$f]], $fields);
    }

    /**
     * `kept` for fields of the event $id as it shows: a day of a repeating
     * event as the series' state reads it (dayRow, the reading the question
     * uses), any other event its row.
     *
     * @param list<string> $fields
     */
    public function keptOfEvent(int $userId, int $id, array $fields): array
    {
        if ($fields === []) {
            return [];
        }
        $row = $this->db->one('SELECT * FROM events WHERE id = ? AND user_id = ? AND deleted_at IS NULL', [$id, $userId]);
        if ($row === null) {
            return []; // a day's row gone with the write's answer: an ordinary day again, nothing of its own to name
        }
        $master = empty($row['recurrence_parent_id']) ? null : $this->db->one('SELECT * FROM events WHERE id = ? AND deleted_at IS NULL', [(int) $row['recurrence_parent_id']]);
        return $this->keptOf($master === null ? $row : $this->dayRow($master, $row, (string) $row['recurrence_instance_utc']), $fields);
    }

    /** What the last change to one Google event left as Google changed it (`kept` of a 200); [] when nothing. */
    public function kept(): array
    {
        return $this->googleKept;
    }

    /**
     * The `kept` key of a 200 (PATCH, relationship, rsvp): present only with
     * the setting on, so with it off the answers carry no `kept`. They are not
     * 1.5.6's key for key: a PATCH answer for an event in no series carries
     * `occurrence` either way.
     * $kept: the answer's own (an rsvp's); else the last change's.
     *
     * @return array{kept?:list<array>}
     */
    public function keptAnswer(int $userId, ?array $kept = null): array
    {
        return Settings::googleConflictChoice($this->db, $userId) ? ['kept' => $kept ?? $this->googleKept] : [];
    }

    /**
     * A removal at Google of one event or one day, read as every removal
     * reads one (GoogleWriter::gone, the series path's reading): a target
     * Google no longer has is removed already, so the removal completes
     * here. Returns whether it was gone. $read and $items: the conflict
     * choice's read, for the write's condition.
     */
    private function googleRemove(array $calendar, string $googleId, ?RequestAuthority $authority, ?array $read = null, ?array $items = null): bool
    {
        try {
            $this->google()->delete($calendar, $googleId, $this->googleBeforeSend($authority), $read, items: $items);
        } catch (HttpError $e) {
            if (!GoogleWriter::gone($e)) {
                throw $e;
            }
            return true;
        }
        return false;
    }

    private function googleDeleteThis(int $userId, array $calendar, array $master, ?string $instanceStart, ?RequestAuthority $authority = null): void
    {
        $instanceUtc = $this->requireInstance(['instanceStart' => $instanceStart], $master);
        // Refuse before mutating Google: otherwise its delete could succeed
        // while the local cache rejects the resulting exclusion list.
        $this->withExdate($master, $instanceUtc);
        $allDay = (int) $master['all_day'] === 1;
        $dayRow = fn(array $master): ?array => $this->db->one(
            'SELECT * FROM events WHERE recurrence_parent_id = ? AND recurrence_instance_utc = ? AND deleted_at IS NULL',
            [(int) $master['id'], $instanceUtc]
        );
        $step = $this->googleDayDelete($userId, $calendar, $master, $dayRow($master), $instanceUtc, $authority);
        if ($step === null) {
            return;
        }
        ['master' => $master, 'items' => $items] = $step;
        $override = $dayRow($master);
        $googleId = $override !== null && !empty($override['google_event_id'])
            ? (string) $override['google_event_id']
            : GoogleWriter::instanceId(self::requireGoogleId($master), $instanceUtc, $allDay);
        $shown = $override ?? $master;
        $undo = GoogleUndo::details(GoogleUndo::DELETE, $calendar, $googleId, ['status' => (string) ($shown['status'] ?? '') === 'tentative' ? 'tentative' : 'confirmed'],
            $override['google_etag'] ?? null, null, ['local' => $override !== null ? $this->googleUndo()->localOf($override) : []]);
        $gone = $this->googleRemove($calendar, $googleId, $authority, null, $items);
        $this->googleCommit($authority, fn() => $this->google()->apply($calendar, [], false, [GoogleWriter::tombstone((string) $master['uid'], $instanceUtc)]));
        // What it changed, as on a local calendar: the series' skipped days
        // (and the day's row, when it had one: its snapshot says so), not the series whole.
        $this->googleJournal($userId, "Deleted one occurrence of '" . (string) $master['title'] . "'", $calendar, (int) $master['id'], $undo, null,
            [[Undo::keyOf('events', ['id' => (int) $master['id']]), Undo::SKIP . $instanceUtc]], note: $gone ? GoogleWriter::ALREADY_GONE : null);
    }

    /**
     * The conflict choice for a delete of one day (the page "Slice 2", case
     * 9): a delete wants every field, so any change to that day in Google
     * Calendar since it was shown is asked about. Null: asked, or the day
     * was gone already once the read was stored, and there is nothing left
     * to do. Else the repeating event's row as stored and the read for the
     * delete's condition; with the setting off, or the repeating event gone
     * at Google (the removal then completes as it did), the row as given and
     * no read.
     *
     * @return array{master:array, items:?list<array>}|null
     */
    private function googleDayDelete(int $userId, array $calendar, array $master, ?array $row, string $key, ?RequestAuthority $authority): ?array
    {
        if (!$this->choosesDayOverGoogle($userId) || empty($master['google_event_id'])) {
            return ['master' => $master, 'items' => null];
        }
        try {
            $day = $this->dayRow($master, $row, $key);
            $step = $this->googleChoice($userId, $calendar, $day, $this->dayBase($userId, $day), null, $authority, ['master' => $master, 'key' => $key]);
        } catch (HttpError $e) {
            if (!GoogleWriter::gone($e)) {
                throw $e;
            }
            return ['master' => $master, 'items' => null];
        }
        return $step === null || $step['gone'] ? null : ['master' => $step['master'], 'items' => $step['items']];
    }

    private function googleDeleteOverride(int $userId, array $calendar, array $override, ?RequestAuthority $authority = null): void
    {
        $items = null;
        if (!empty($override['recurrence_parent_id'])) {
            $parent = $this->db->one('SELECT * FROM events WHERE id = ?', [(int) $override['recurrence_parent_id']]);
            if ($parent !== null) {
                $this->withExdate($parent, (string) $override['recurrence_instance_utc']);
                $step = $this->googleDayDelete($userId, $calendar, $parent, $override, (string) $override['recurrence_instance_utc'], $authority);
                if ($step === null) {
                    return;
                }
                $items = $step['items'];
                $stored = $this->db->one('SELECT * FROM events WHERE id = ? AND deleted_at IS NULL', [(int) $override['id']]);
                if ($stored === null) {
                    // The day's row went with the read and nothing was asked: today's refusal, the read kept.
                    $this->googleDeferred = new HttpError('google_conflict', GoogleWriter::CONFLICT_MESSAGE, 409);
                    return;
                }
                $override = $stored;
            }
        }
        $googleId = self::requireGoogleId($override);
        $undo = GoogleUndo::details(GoogleUndo::DELETE, $calendar, $googleId, ['status' => GoogleUndo::bodyOf($override)['status']],
            $override['google_etag'] ?? null, null, ['local' => $this->googleUndo()->localOf($override)]);
        $gone = $this->googleRemove($calendar, $googleId, $authority, null, $items);
        $this->googleCommit($authority, fn() => $this->google()->apply($calendar, [], false, [GoogleWriter::tombstone((string) $override['uid'], (string) $override['recurrence_instance_utc'])]));
        // The day's skip is its ground, as googleDeleteThis records it: the undo takes that skip back.
        $this->googleJournal($userId, "Deleted one occurrence of '" . (string) $override['title'] . "'", $calendar, (int) $override['id'], $undo, null,
            empty($override['recurrence_parent_id']) ? [] : [[Undo::keyOf('events', ['id' => (int) $override['recurrence_parent_id']]), Undo::SKIP . (string) $override['recurrence_instance_utc']]],
            note: $gone ? GoogleWriter::ALREADY_GONE : null);
    }


    /** The master's rrule for an override row (null when the parent is gone). */
    /** @var array<int,array{title:?string,allDay:bool}> an edited day's series, by id, for its serialization */
    private array $parentSeries = [];

    /** The series rows a read already loaded, held as parentSeriesRow() would read them, so their edited days look none up. */
    private function holdSeries(array $rows): void
    {
        foreach ($rows as $row) {
            $this->parentSeries[(int) $row['id']] = ['title' => (string) $row['title'], 'allDay' => (int) $row['all_day'] === 1];
        }
    }

    /**
     * The series of the edited days among $rows that nothing holds yet, read
     * in one statement per 500 and held by holdSeries, so serializing those
     * days looks none up one by one. Every read that serializes many rows
     * asks this first (serializeRows; the window for days moved in from a
     * series it did not load). A series row that is gone is not returned and
     * is read alone, as parentSeriesRow reads it.
     */
    private function holdParentsOf(array $rows): void
    {
        $ids = [];
        foreach ($rows as $row) {
            $parentId = (int) ($row['recurrence_parent_id'] ?? 0);
            if ($parentId > 0 && !array_key_exists($parentId, $this->parentSeries)) {
                $ids[$parentId] = $parentId;
            }
        }
        foreach (array_chunk(array_values($ids), 500) as $chunk) {
            $this->holdSeries($this->db->all('SELECT id, title, all_day FROM events WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk));
        }
    }

    private function parentSeriesRow(int $parentId): array
    {
        if (!array_key_exists($parentId, $this->parentSeries)) {
            $row = $this->db->one('SELECT title, all_day FROM events WHERE id = ?', [$parentId]);
            $this->parentSeries[$parentId] = ['title' => $row === null ? null : (string) $row['title'], 'allDay' => $row !== null && (int) $row['all_day'] === 1];
        }
        return $this->parentSeries[$parentId];
    }

    private function parentTitle(int $parentId): ?string
    {
        return $this->parentSeriesRow($parentId)['title'];
    }

    private function parentAllDay(int $parentId): bool
    {
        return $this->parentSeriesRow($parentId)['allDay'];
    }

    private function parentRrule(int $parentId): ?string
    {
        if (!array_key_exists($parentId, $this->parentRrules)) {
            $parent = $this->db->one('SELECT rrule, start_utc, end_utc, all_day, tzid, exdates_json FROM events WHERE id = ?', [$parentId]);
            $value = $parent !== null ? self::shownRrule($parent) : null;
            $this->parentRrules[$parentId] = is_string($value) && $value !== '' ? $value : null;
        }
        return $this->parentRrules[$parentId];
    }

    /** @return array{createdAt:\DateTimeImmutable,kind:string,role:string,reminderDefaults:array|string|null}|null */
    private function calendarMeta(int $calendarId): ?array
    {
        if ($this->calMeta === null) {
            $this->calMeta = [];
            foreach ($this->db->all('SELECT id, created_at, kind, provider, role, settings_json FROM calendars') as $c) {
                $defaults = Reminders::calendarDefaults($c['settings_json'] ?? null);
                $this->calMeta[(int) $c['id']] = [
                    'createdAt' => Time::fromDb((string) $c['created_at']),
                    'kind' => (string) $c['kind'],
                    'provider' => (string) ($c['provider'] ?? 'ics'),
                    'role' => (string) ($c['role'] ?? 'mine'),
                    'reminderDefaults' => $defaults,
                ];
            }
        }
        return $this->calMeta[$calendarId] ?? null;
    }

    /** @var array<int,string> user id => tzid, memoized per request */
    private array $userTz = [];

    /**
     * The user's own timezone: their stored setting (the client posts it at
     * boot), else the most common non-UTC tzid already on their calendars,
     * else UTC. Never a hardcoded region.
     */
    private function userTzid(int $userId): string
    {
        if (isset($this->userTz[$userId])) {
            return $this->userTz[$userId];
        }
        $raw = $this->db->scalar('SELECT settings_json FROM users WHERE id = ?', [$userId]);
        $settings = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $tz = is_string($settings['tz'] ?? null) && $settings['tz'] !== '' ? $settings['tz'] : null;
        if ($tz === null) {
            // UTC is excluded: a bulk import writes thousands of rows as UTC,
            // which means "unknown", not a place anyone lives.
            $guess = $this->db->scalar(
                "SELECT e.tzid FROM events e JOIN calendars c ON c.id = e.calendar_id
                 WHERE e.user_id = ? AND e.deleted_at IS NULL AND e.tzid <> '' AND e.tzid <> 'UTC'
                   AND c.kind <> 'plugin'
                 GROUP BY e.tzid ORDER BY COUNT(*) DESC LIMIT 1",
                [$userId]
            );
            $tz = is_string($guess) && $guess !== '' ? $guess : 'UTC';
        }
        return $this->userTz[$userId] = Time::normalizeTzid($tz);
    }

    private function calendarCreatedAt(int $calendarId): ?\DateTimeImmutable
    {
        return $this->calendarMeta($calendarId)['createdAt'] ?? null;
    }

    /** @return array{timed:list<array>,allDay:list<array>} */
    private function reminderDefaultsForUser(int $userId): array
    {
        if (!isset($this->userReminderDefaults[$userId])) {
            $raw = $this->db->scalar('SELECT settings_json FROM users WHERE id = ?', [$userId]);
            $stored = is_string($raw) ? json_decode($raw, true) : $raw;
            $settings = Settings::withDefaults(is_array($stored) ? $stored : []);
            $this->userReminderDefaults[$userId] = [
                'timed' => is_array($settings['reminderTimed'] ?? null) ? $settings['reminderTimed'] : [],
                'allDay' => is_array($settings['reminderAllDay'] ?? null) ? $settings['reminderAllDay'] : [],
            ];
        }
        return $this->userReminderDefaults[$userId];
    }

    // ---- Window query -------------------------------------------------

    /** @return list<array> occurrences, sorted start asc / end desc / title asc */
    public function window(
        int $userId,
        \DateTimeImmutable $start,
        \DateTimeImmutable $end,
        ?array $calendarIds,
        ?string $q,
        bool $includeHidden,
        ?ExpansionBudget $expansionBudget = null,
    ): array {
        if ($end <= $start) {
            throw HttpError::badRequest('end must be after start');
        }
        if ($end->getTimestamp() - $start->getTimestamp() > self::MAX_WINDOW_SECONDS) {
            $end = $start->add(new \DateInterval('PT' . self::MAX_WINDOW_SECONDS . 'S'));
        }

        $expansionBudget ??= ExpansionBudget::standard();
        try {
            // Refuse dense windows at the database boundary. Charging rows
            // only after Db::all() had already materialized them left the
            // request open to the exact memory spike the expansion budget is
            // meant to prevent.
            $masterLimit = $expansionBudget->candidateRowLimit();
            $qContext = $this->queryContext($userId, $q, $masterLimit);
            // A floating row shows on the viewer's clock, so it is selected
            // over the window widened by every zone's offset (Floating).
            [$overlap, $overlapParams] = Floating::overlapSql($start, $end, true);
            $params = [$userId, ...$overlapParams];
            $sql = 'SELECT id, rrule, start_utc, end_utc, floating FROM events WHERE user_id = ? AND deleted_at IS NULL AND recurrence_parent_id IS NULL
                    AND ' . $overlap;
            $sql .= $this->windowFilters($params, $calendarIds, $qContext, $includeHidden);
            $sql .= ' LIMIT ' . ($masterLimit + 1);
            $candidates = $this->db->all($sql, $params);
            if (count($candidates) > $masterLimit) {
                throw new WorkBudgetExceeded('too many stored event candidates');
            }
            // A series its UNTIL ended before the window is not loaded or
            // expanded (Recurrence::endedBefore); an edited day of it moved
            // into the window is still found by its own times (editedDays).
            $masterIds = [];
            foreach ($candidates as $row) {
                if (!Recurrence::endedBefore($row, $start)) {
                    $masterIds[] = (int) $row['id'];
                }
            }
            $masters = $this->windowRowsWithinBudget($masterIds);
            $this->holdSeries($masters);
            $expansionBudget->checkpoint();

            $overrides = $this->windowOverrides(
                $userId,
                $masterIds,
                $start,
                $end,
                $calendarIds,
                $expansionBudget->occurrenceLimit(),
                $expansionBudget,
            );
            $ovByParent = [];
            foreach ($overrides as $ov) {
                $ovByParent[(int) $ov['recurrence_parent_id']][] = $ov;
            }
            // Days moved in from a series the window did not load.
            $this->holdParentsOf($overrides);
            $viewer = $this->viewerFor([...$masters, ...$overrides], $userId);

            $expanded = [];
            $seenParents = [];
            foreach ($masters as $master) {
                $mid = (int) $master['id'];
                $seenParents[$mid] = true;
                foreach ($this->recurrence->expand($master, $ovByParent[$mid] ?? [], $start, $end, $expansionBudget, $viewer) as $occ) {
                    $expanded[] = $occ;
                }
            }
            // Overrides in-window whose master was not selected (series otherwise out of range).
            foreach ($ovByParent as $parentId => $ovs) {
                if (isset($seenParents[$parentId])) {
                    continue;
                }
                foreach ($ovs as $ov) {
                    [$ovStart, $ovEnd] = Floating::span($ov, Time::fromDb((string) $ov['start_utc']), Time::fromDb((string) $ov['end_utc']), $viewer);
                    if ($ovStart < $end && $ovEnd > $start) {
                        $expansionBudget->occurrence();
                        $expanded[] = ['row' => $ov, 'start' => $ovStart, 'end' => $ovEnd, 'instanceUtc' => (string) $ov['recurrence_instance_utc']];
                    }
                }
            }
        } catch (WorkBudgetExceeded $e) {
            throw new HttpError(
                'event_window_too_large',
                'This calendar window has too many events or repeating occurrences to process safely. Narrow the dates or calendars and try again.',
                422,
            );
        }

        if (!$includeHidden) {
            $expanded = array_values(array_filter($expanded, static fn(array $o): bool => (string) ($o['row']['attendance'] ?? 'none') !== 'hidden'));
        }

        // Deterministic order: start asc, end desc, title asc (by UTC instant).
        usort($expanded, static function (array $a, array $b): int {
            return [$a['start']->getTimestamp(), $b['end']->getTimestamp(), (string) $a['row']['title']]
                <=> [$b['start']->getTimestamp(), $a['end']->getTimestamp(), (string) $b['row']['title']];
        });

        // User filters: hide drops the occurrence, dim/highlight mark it
        // (additive fields). Keyword/regex filters match inline; prompt
        // filters join the cached background verdicts (filter_evals) — no
        // LLM calls here, ever.
        $activeFilters = $this->filters->enabledForUser($userId);
        $windowRows = [];
        foreach ($expanded as $occ) {
            $windowRows[(int) $occ['row']['id']] ??= $occ['row'];
        }
        $promptCtx = $this->filters->promptFilterContext($userId, array_keys($windowRows));

        // When an enabled keyword/regex filter matches the tags field, tag
        // links are needed at disposition time: load them for the candidate
        // rows up front (the same link set is reused for serialization).
        $links = Filters::anyUsesTags($activeFilters)
            ? $this->labels->forEvents(array_keys($windowRows))
            : null;

        // On-read healing: feed events in this window that an enabled prompt
        // filter covers but has no cached verdict for (e.g. past months never
        // swept) get queued for background evaluation. Enqueue only — the LLM
        // never runs in the request path.
        if ($promptCtx['filters'] !== []) {
            $missing = [];
            foreach ($windowRows as $eventId => $row) {
                if ((string) $row['source'] !== 'feed') {
                    continue;
                }
                foreach ($promptCtx['filters'] as $pf) {
                    if ($pf['calendarIds'] !== null && !isset($pf['calendarIds'][(int) $row['calendar_id']])) {
                        continue;
                    }
                    if (!isset($promptCtx['evaluated'][$pf['id']][$eventId])) {
                        $missing[] = $eventId;
                        break;
                    }
                }
            }
            if ($missing !== []) {
                $this->filters->enqueueEvalForEvents($missing);
            }
        }
        if ($activeFilters !== [] || $promptCtx['filters'] !== []) {
            $kept = [];
            foreach ($expanded as $occ) {
                $row = $occ['row'];
                if ($links !== null) {
                    $row['tags'] = $links['tags'][(int) $row['id']] ?? [];
                }
                $disposition = Filters::strongest(
                    Filters::disposition($row, $activeFilters),
                    Filters::promptDisposition($row, $promptCtx['filters'], $promptCtx['applies'])
                );
                // includeHidden=1 also bypasses filter hiding: reminders fire
                // regardless of filters, and the notification deep link must
                // be able to resolve the occurrence it points at.
                if ($disposition === 'hide' && !$includeHidden) {
                    continue;
                }
                if ($disposition === 'dim' || $disposition === 'highlight') {
                    // Which filter, and where it matched: the app's hover
                    // card says why an event is underlined or dimmed.
                    $occ['filterReason'] = Filters::reasonFor($row, $activeFilters, $promptCtx['filters'], $promptCtx['applies'], $disposition);
                }
                if ($disposition === 'dim') {
                    $occ['dimmed'] = true;
                } elseif ($disposition === 'highlight') {
                    $occ['highlighted'] = true;
                    // Which filter won decides the glow colour; keyword and
                    // regex filters answer first, then prompt filters.
                    $occ['highlightColor'] = Filters::highlightColorFor($row, $activeFilters)
                        ?? Filters::promptHighlightColorFor($row, $promptCtx['filters'], $promptCtx['applies']);
                }
                $kept[] = $occ;
            }
            $expanded = $kept;
        }

        $eventIds = [];
        $seriesIds = [];
        foreach ($expanded as $occ) {
            $eventIds[(int) $occ['row']['id']] = true;
            $seriesIds[self::seriesId($occ['row'])] = true;
        }
        if ($links === null) {
            $links = $this->labels->forEvents(array_keys($eventIds));
        }
        // Trip membership, batch-loaded like tags (one query, no N+1).
        $links['containers'] = $this->trips->containersFor(array_keys($eventIds));
        $links['dupes'] = $this->duplicates()->linkedFor(array_keys($seriesIds));
        $links['feedback'] = $this->feedbackFor(self::feedIds(array_map(static fn($o) => $o['row'], $expanded)));

        return array_map(
            function (array $occ) use ($links): array {
                $serialized = $this->serialize($occ['row'], $occ['start'], $occ['end'], $links, full: false);
                if (!empty($occ['dimmed'])) {
                    $serialized['dimmed'] = true;
                }
                if (!empty($occ['filterReason'])) {
                    $serialized['filterReason'] = $occ['filterReason'];
                }
                if (!empty($occ['highlighted'])) {
                    $serialized['highlighted'] = true;
                    if (!empty($occ['highlightColor'])) {
                        $serialized['highlightColor'] = $occ['highlightColor'];
                    }
                }
                return $serialized;
            },
            $expanded
        );
    }

    /**
     * The window's edited days of its series (Recurrence::editedDays, the
     * one loader every reader of a series' occurrences uses), filtered to
     * $calendarIds when given.
     *
     * @param list<int> $masterIds
     * @return list<array>
     */
    private function windowOverrides(
        int $userId,
        array $masterIds,
        \DateTimeImmutable $start,
        \DateTimeImmutable $end,
        ?array $calendarIds,
        int $limit,
        ExpansionBudget $budget,
    ): array {
        return Recurrence::editedDays($this->db, $userId, $masterIds, $start, $end, $budget, $calendarIds, $limit);
    }

    /** @param list<int> $ids @return list<array> rowsWithinBudget() on this connection */
    private function windowRowsWithinBudget(array $ids): array
    {
        return self::rowsWithinBudget($this->db, $ids);
    }

    /**
     * Load admitted event rows under an actual stored-text/JSON byte budget.
     * Size checks and row fetches share one transaction snapshot so a
     * concurrent edit cannot grow a candidate after admission.
     *
     * @param list<int> $ids
     * @return list<array>
     */
    public static function rowsWithinBudget(Db $db, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        return $db->tx(function () use ($db, $ids): array {
            $bytes = 0;
            $rows = [];
            $limit = Limits::get('EVENT_WINDOW_BYTES');
            foreach (array_chunk($ids, 250) as $chunk) {
                [$in, $params] = Db::in($chunk);
                $bytes += (int) $db->scalar(
                    'SELECT COALESCE(SUM(' . self::WINDOW_SIZE_SQL . "), 0) FROM events WHERE id IN $in",
                    $params
                );
                if ($bytes > $limit) {
                    throw new WorkBudgetExceeded('stored event candidates are too large');
                }
                array_push($rows, ...$db->all("SELECT * FROM events WHERE id IN $in", $params));
            }
            return $rows;
        });
    }

    /**
     * Resolve a q= text query into SQL-ready context: LIKE text match plus
     * tag-name matches; a query equal to or prefixed with `#` searches tags
     * only (mirrors GET /search).
     *
     * @return array{like:?string,tagOnly:bool,tagEventIds:list<int>}|null null = no query
     */
    private function queryContext(int $userId, ?string $q, ?int $limit = null): ?array
    {
        $q = $q !== null ? trim($q) : '';
        if ($q === '') {
            return null;
        }
        $tagOnly = str_starts_with($q, '#');
        $term = $tagOnly ? trim(mb_substr($q, 1)) : $q;
        $tagEventIds = $term !== '' ? $this->labels->eventIdsForTagQuery($userId, $term, $limit) : [];
        if ($limit !== null && count($tagEventIds) > $limit) {
            throw new WorkBudgetExceeded('too many tag-matched event candidates');
        }
        return [
            'like' => $tagOnly || $term === '' ? null : '%' . addcslashes($term, '%_\\') . '%',
            'tagOnly' => $tagOnly,
            'tagEventIds' => $tagEventIds,
        ];
    }

    private function windowFilters(array &$params, ?array $calendarIds, ?array $qContext, bool $includeHidden): string
    {
        $sql = '';
        if ($calendarIds !== null && $calendarIds !== []) {
            [$in, $inParams] = Db::in($calendarIds);
            $sql .= " AND calendar_id IN $in";
            array_push($params, ...$inParams);
        }
        if (!$includeHidden) {
            $sql .= " AND attendance <> 'hidden'";
        }
        if ($qContext !== null) {
            [$tagIn, $tagParams] = Db::in($qContext['tagEventIds'] !== [] ? $qContext['tagEventIds'] : [0]);
            if ($qContext['tagOnly'] || $qContext['like'] === null) {
                $sql .= " AND id IN $tagIn";
                array_push($params, ...$tagParams);
            } else {
                $sql .= " AND (title LIKE ? OR description LIKE ? OR location LIKE ? OR id IN $tagIn)";
                array_push($params, $qContext['like'], $qContext['like'], $qContext['like'], ...$tagParams);
            }
        }
        return $sql;
    }

    // ---- CRUD ---------------------------------------------------------

    /**
     * Series whose occurrences were cut short at Recurrence::MAX_INSTANCES in
     * this request (#23), when the answer shows any of them: $occurrences is
     * what window() returned. A series every occurrence of which a filter
     * hid (or every one an edited date) shows nothing that is cut short, and
     * a client finishes an answer that names capped series at the last
     * occurrence of each it returned.
     */
    public function cappedSeries(?array $occurrences = null): array
    {
        $capped = $this->recurrence->capped();
        return $occurrences === null ? $capped : self::cappedShown($capped, $occurrences);
    }

    /**
     * The capped series ids with at least one of their own occurrences (not an
     * edited date, which is a row of its own) among the served occurrences.
     *
     * @param list<int> $capped
     * @param list<array> $occurrences serialized, as window() returns them
     * @return list<int>
     */
    public static function cappedShown(array $capped, array $occurrences): array
    {
        $shown = [];
        foreach ($occurrences as $occ) {
            if (empty($occ['isException'])) {
                $shown[(int) ($occ['eventId'] ?? 0)] = true;
            }
        }
        return array_values(array_filter($capped, static fn(int $id): bool => isset($shown[$id])));
    }

    public function get(int $userId, int $id): array
    {
        $row = $this->db->one('SELECT * FROM events WHERE id = ? AND user_id = ? AND deleted_at IS NULL', [$id, $userId]);
        if ($row === null) {
            throw HttpError::notFound('Event not found');
        }
        return $row;
    }

    /** @return array occurrence for the created event (first instance) */
    public function create(int $userId, array $in, ?RequestAuthority $authority = null, array $cameFrom = []): array
    {
        $calendarId = (int) ($in['calendarId'] ?? 0);
        return $this->undo->write($userId, function () use ($userId, $in, $calendarId, $authority, $cameFrom): array {
            // The request's credential is locked first (user before calendar),
            // so the checks around a Google write below keep the lock order.
            $authority?->assertValid($this->db);
            $calendar = CalendarMoveGuard::lockCalendar($this->db, $calendarId);
            if ($calendar !== null && (int) $calendar['user_id'] === $userId && (string) $calendar['kind'] === 'local') {
                CalendarMoveGuard::assertMutableLocked($this->db, $calendarId);
            }
            // Keep the row lock through the sink even for a subscription. It
            // prevents adopt() from changing its authority between this
            // decision and a Google/local write.
            return $this->createLocked($userId, $in, $authority, $cameFrom);
        });
    }

    /** @return array occurrence for the created event (first instance) */
    private function createLocked(int $userId, array $in, ?RequestAuthority $authority = null, array $cameFrom = []): array
    {
        $calendarId = (int) ($in['calendarId'] ?? 0);
        $calendar = $this->db->one('SELECT * FROM calendars WHERE id = ? AND user_id = ?', [$calendarId, $userId]);
        if ($calendar === null) {
            throw HttpError::badRequest('Unknown calendarId');
        }
        $in = $this->typedTimes($userId, $in, null);
        $google = $calendar['kind'] === 'subscribed' ? $this->googleCalendarFor($calendarId, true, $authority) : null;
        if ($calendar['kind'] === 'subscribed' && $google === null) {
            throw HttpError::forbidden('feed_readonly', 'Cannot create events on a subscribed calendar');
        }
        if (($calendar['kind'] ?? '') === 'plugin' && !str_starts_with(ActivityContext::get(), 'plugin:')) {
            throw HttpError::forbidden('plugin_readonly', 'This calendar is managed by a plugin');
        }

        // No tzid supplied (a server-side creator: an accepted proposal, an
        // agent call). Fall back to the USER's zone rather than a constant —
        // hardcoding Pacific here silently stamps every such event with the
        // wrong zone for anyone who does not live there, which changes how
        // all-day events and recurrences are interpreted.
        $tzid = isset($in['tzid'])
            ? Time::normalizeTzid((string) $in['tzid'])
            : $this->userTzid($userId);
        $allDay = filter_var($in['allDay'] ?? false, FILTER_VALIDATE_BOOL);
        $writtenIn = $tzid;
        // All-day events are dates, stored one way (0.9.16): UTC midnights,
        // tzid UTC, as imports, Google and CalDAV store them.
        if ($allDay) {
            $tzid = 'UTC';
        }
        [$startUtc, $endUtc] = $this->parseTimes($in, $allDay, $tzid, null);

        $rrule = null;
        if (!empty($in['rrule'])) {
            // In the series' own form (Recurrence::inForm).
            $rrule = Recurrence::inForm(Recurrence::validateRrule((string) $in['rrule']), $allDay, $writtenIn);
        }
        $exdates = [];
        if ($rrule !== null && !empty($in['exdates']) && is_array($in['exdates'])) {
            // Count before mapping/filtering: invalid and duplicate input still
            // costs work and must not provide a cardinality bypass.
            try {
                $exdates = array_values(array_filter(
                    Recurrence::validateExdates($in['exdates']),
                    static fn(string $d): bool => preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $d) === 1,
                ));
            } catch (\InvalidArgumentException $e) {
                throw HttpError::badRequest($e->getMessage(), 'recurrence_exception_limit');
            }
        }

        $row = [
            'user_id' => $userId,
            'calendar_id' => $calendarId,
            // Callers with an external identity (mail ingest iMIP) pass uid so
            // updates and cancellations can find the event again.
            // Control characters never enter a UID or URL: both are written to
            // feeds and CalDAV unescaped, where a newline is a new property.
            'uid' => Ics::uidOrNew(is_string($in['uid'] ?? null) ? $in['uid'] : ''),
            'title' => mb_substr(trim((string) ($in['title'] ?? '')), 0, 500),
            'description' => isset($in['description']) ? Sanitize::description(Ics::clip((string) $in['description'], Limits::get('DESCRIPTION_CHARS'))) : null,
            'location' => isset($in['location']) ? mb_substr((string) $in['location'], 0, 500) : null,
            'location_lat' => self::coordOrNull($in, 'locationLat'),
            'location_lng' => self::coordOrNull($in, 'locationLng'),
            // Provenance only alongside coordinates: without them the columns
            // keep their NULL default.
            ...(self::coordOrNull($in, 'locationLat') !== null && self::coordOrNull($in, 'locationLng') !== null
                ? self::locationProvenance($in, true)
                : []),
            'url' => isset($in['url']) ? self::cleanUrl((string) $in['url']) : null,
            'start_utc' => $startUtc,
            'end_utc' => $endUtc,
            'all_day' => $allDay ? 1 : 0,
            'tzid' => $tzid,
            ...self::floatingColumn([], $in, $allDay),
            'rrule' => $rrule,
            // Only a copy of a series carries these in; the editor never sends them.
            'exdates_json' => $exdates === [] ? null : json_encode($exdates),
            'is_container' => filter_var($in['isContainer'] ?? false, FILTER_VALIDATE_BOOL) ? 1 : 0,
            'reminders_json' => array_key_exists('reminders', $in)
                ? self::encodeReminders(Reminders::validateEventReminders($in['reminders']))
                : null,
            'status' => $this->statusOrDefault($in['status'] ?? null),
            // As the request says, else the calendar's rule for a new event
            // (GoogleWriter::newShowAs: free for an all-day event on a Google
            // calendar, else busy). On Google free is sent and busy is not
            // (GoogleWriter::body).
            'show_as' => array_key_exists('showAs', $in) && $in['showAs'] !== null ? self::showAs($in['showAs']) : GoogleWriter::newShowAs($calendar, $allDay),
            'source' => 'local',
            'created_via' => ActivityContext::get(),
            'created_at' => Time::nowDb(),
            'updated_at' => Time::nowDb(),
        ];
        // A series starts on a day it actually repeats on, for every family
        // (series-model.md, Creating a Series).
        $row = array_merge($row, self::seriesStart($row, self::typedClock($in, $tzid, $allDay)));
        // Where a copy came from (copyTo, through cameFrom); never from a request.
        if ($cameFrom !== []) {
            $row = self::cameFrom($row, ...$cameFrom);
        }

        if ($google !== null) {
            return $this->serializeSingle($this->googleCreate($userId, $google, $row, $in, $authority));
        }

        $id = $this->db->tx(function () use ($row, $userId, $in): int {
            $id = $this->db->insert('events', $row);
            if (!empty($in['tagNames']) && is_array($in['tagNames'])) {
                $this->labels->setEventTags($userId, $id, $in['tagNames']);
            }
            $this->applyPeoplePatch($userId, $id, $in);
            return $id;
        });

        $created = $this->get($userId, $id);
        $this->undo->record($userId, 'event', $id, 'create', null, ['events' => [$created]] + Undo::linksOf($this->db, [$id]));
        ChangeLog::record($this->db, (int) $created['calendar_id'], (string) $created['uid'], ChangeLog::OP_ADD);
        return $this->serializeSingle($created);
    }

    /**
     * Copy an event, or one occurrence of a series, onto another calendar as
     * a new event: same content, recurrence (whole series, with its skipped
     * dates), tags, people, reminders and coordinates; a fresh identity, and
     * no Google event link (that pointed at the original). Goes through
     * create(), so a target on a writable Google calendar is written through
     * and a target that cannot take events is refused the same way. This is
     * also how something crosses the Google boundary: copy, then delete the
     * original if a move was meant.
     */
    public function copyTo(
        int $userId,
        int $id,
        int $targetCalendarId,
        string $scope = 'all',
        ?string $instanceStart = null,
        ?string $start = null,
        ?string $end = null,
        bool $duplicate = false,
        ?RequestAuthority $authority = null,
    ): array {
        $event = $this->get($userId, $id);
        if ($targetCalendarId <= 0 && $duplicate) {
            $targetCalendarId = (int) $event['calendar_id'];
        }
        if ($targetCalendarId === (int) $event['calendar_id'] && !$duplicate) {
            throw HttpError::badRequest('That is the calendar it is already on');
        }
        if (($start === null) !== ($end === null)) {
            throw HttpError::badRequest('start and end go together');
        }
        $source = $event;
        $instanceUtc = null;
        $series = !empty($event['rrule']) && empty($event['recurrence_parent_id']);
        if ($series && $start !== null && $scope !== 'this') {
            throw HttpError::badRequest('A copy at another time is one occurrence: send scope "this" with instanceStart');
        }
        if ($series && $scope === 'this') {
            // One occurrence becomes a plain event: the override for that day
            // if there is one, else the master's content at the instance time.
            $instanceUtc = $this->requireInstance(['instanceStart' => $instanceStart], $event);
            $override = $this->db->one(
                'SELECT * FROM events WHERE recurrence_parent_id = ? AND recurrence_instance_utc = ? AND deleted_at IS NULL',
                [(int) $event['id'], $instanceUtc]
            );
            if ($override !== null) {
                $source = $override;
            } else {
                $duration = Recurrence::durationSeconds($event);
                $source['start_utc'] = $instanceUtc;
                $source['end_utc'] = Time::toDb(Time::fromDb($instanceUtc)->add(new \DateInterval('PT' . $duration . 'S')));
            }
            $series = false;
        }
        $links = $this->labels->forEvents([(int) $source['id']]);
        $personIds = array_map(static fn(array $r): int => (int) $r['person_id'], $this->db->all('SELECT person_id FROM event_people WHERE event_id = ?', [(int) $source['id']]));
        $tzid = (string) $source['tzid'];
        $in = [
            'calendarId' => $targetCalendarId,
            'title' => (string) $source['title'],
            'description' => $source['description'],
            'location' => $source['location'],
            'locationLat' => $source['location_lat'],
            'locationLng' => $source['location_lng'],
            // A copy keeps where its coordinates came from (unknown stays
            // unknown); the time becomes the copy's.
            'locationSource' => $source['location_source'] ?? null,
            'locationProvider' => $source['location_provider'] ?? null,
            'start' => Time::dbToIso((string) $source['start_utc'], $tzid),
            'end' => Time::dbToIso((string) $source['end_utc'], $tzid),
            'allDay' => (int) $source['all_day'] === 1,
            'tzid' => $tzid,
            'floating' => Floating::is($source),
            'status' => (string) $source['status'],
            'showAs' => (string) $source['show_as'],
            'tagNames' => $links['tags'][(int) $source['id']] ?? [],
            'personIds' => $personIds,
        ];
        $reminders = Reminders::decode($source['reminders_json'] ?? null);
        if ($reminders !== null) {
            $in['reminders'] = $reminders;
        }
        if ($series) {
            $in['rrule'] = (string) $event['rrule'];
            $in['exdates'] = $this->decodeExdates($event);
        }
        if ($event['source'] === 'local' && !empty($source['url'])) {
            $in['url'] = (string) $source['url'];
        }
        if ($start !== null) {
            $in['start'] = $start;
            $in['end'] = $end;
        }
        // Its source: the event copied (a series by its uid), and the day's
        // key where one day of a series was copied, its own row or not.
        $copy = $this->create($userId, $in, $authority, [
            (string) $event['uid'],
            $instanceUtc ?? (empty($event['recurrence_instance_utc']) ? null : (string) $event['recurrence_instance_utc']),
            $duplicate ? 'duplicate' : 'copy',
        ]);
        // A copy made on purpose is not a duplicate of its source (#9).
        Duplicates::markDistinct($this->db, $userId, (int) $event['id'], (int) $copy['eventId']);
        return $copy;
    }

    /**
     * Does this patch move the event to another calendar? Editors send the
     * whole form, calendar included, so a calendarId equal to the event's own
     * is not a move and must not trip the move refusals (a time edit on a
     * Google calendar once did).
     */
    public static function isCalendarChange(array $event, array $in): bool
    {
        return isset($in['calendarId']) && (int) $in['calendarId'] !== (int) $event['calendar_id'];
    }

    public function patch(int $userId, int $id, array $in, ?RequestAuthority $authority = null): void
    {
        $this->parentSeries = [];
        // `over`: the fields as the person was shown them, the base of the
        // conflict choice (googleChoice), never a field to write.
        $this->googleKept = [];
        $this->requestOver = is_array($in['over'] ?? null) ? $in['over'] : [];
        unset($in['over']);
        if (!empty($in['preview'])) {
            // A preview is answered by previewPatch and never applied.
            throw HttpError::badRequest('preview is answered without applying the change; send it to the preview path', 'preview_unavailable');
        }
        $event = $this->get($userId, $id);
        // An `over` time in parts is refused before anything is asked of
        // Google (the body was checked where it came in, fromViewer).
        $this->requestBase($userId, $event, $this->requestOver);
        $in = $this->typedTimes($userId, $in, (string) $event['tzid']);
        $editKeys = array_diff(array_keys($in), ['scope', 'instanceStart', 'tagNames', 'reminders']);
        if ($editKeys !== [] && !str_starts_with(ActivityContext::get(), 'plugin:')) {
            $calendar = $this->db->one('SELECT * FROM calendars WHERE id = ?', [(int) $event['calendar_id']]);
            if ($calendar !== null && $this->plugins()->calendarReschedulable($calendar)) {
                $this->pluginReschedule($userId, $event, $in, $calendar, $authority);
                $local = array_intersect_key($in, ['tagNames' => true, 'reminders' => true]);
                if ($local !== []) {
                    $this->patch($userId, $id, $local, $authority);
                }
                return;
            }
        }
        $structuralScope = !empty($event['rrule']) && empty($event['recurrence_parent_id'])
            && in_array((string) ($in['scope'] ?? ''), ['this', 'following'], true);
        $snapshotChanging = $editKeys !== [] || $structuralScope;
        $calendarIds = [(int) $event['calendar_id']];
        if (isset($in['calendarId'])) {
            $calendarIds[] = (int) $in['calendarId'];
        }
        $movingMembers = !empty($in['moveMembers']) && (int) ($event['is_container'] ?? 0) === 1;
        $memberCalendarIds = [];
        $memberAuthority = [];
        if ($movingMembers) {
            foreach ($this->db->all(
                'SELECT e.id, e.calendar_id, e.source, c.kind, COALESCE(c.provider, \'ics\') AS provider
                 FROM events e JOIN event_links l ON l.event_id = e.id JOIN calendars c ON c.id = e.calendar_id
                 WHERE l.container_id = ? AND e.deleted_at IS NULL ORDER BY e.id',
                [$id]
            ) as $row) {
                $memberCalendarIds[] = (int) $row['calendar_id'];
                $memberAuthority[] = [(int) $row['id'], (int) $row['calendar_id'], (string) $row['source'], (string) $row['kind'], (string) $row['provider']];
            }
            $calendarIds = array_merge($calendarIds, $memberCalendarIds);
        }
        sort($memberCalendarIds, SORT_NUMERIC);
        $memberCalendarIds = array_values(array_unique($memberCalendarIds));
        $this->undo->write($userId, function () use ($userId, $id, $in, $calendarIds, $movingMembers, $memberCalendarIds, $memberAuthority, $event, $snapshotChanging, $authority): void {
            // As in create(): the credential is locked before the calendars.
            $authority?->assertValid($this->db);
            $locked = CalendarMoveGuard::lockCalendars($this->db, $calendarIds);
            $localIds = [];
            foreach ($locked as $calendarId => $calendar) {
                if ((string) $calendar['kind'] === 'local') {
                    $localIds[] = $calendarId;
                }
            }
            if ($snapshotChanging) {
                foreach ($localIds as $calendarId) {
                    CalendarMoveGuard::assertMutableLocked($this->db, $calendarId);
                }
            }
            // Tags/reminders stay editable during a move, but every involved
            // row is still locked so its Undo snapshot cannot straddle final
            // cutover or an adopt-from-subscription authority transition.
            $fresh = $this->get($userId, $id);
            if ((int) $fresh['calendar_id'] !== (int) $event['calendar_id']) {
                throw HttpError::conflict('event_changed', 'This event changed calendars; reload it and try again.');
            }
            if ($movingMembers) {
                $lockSuffix = $this->db->forUpdate();
                $freshRows = $this->db->all(
                    'SELECT e.id, e.calendar_id, e.source, c.kind, COALESCE(c.provider, \'ics\') AS provider
                     FROM event_links l JOIN events e ON e.id = l.event_id JOIN calendars c ON c.id = e.calendar_id
                     WHERE l.container_id = ? AND e.deleted_at IS NULL ORDER BY e.id' . $lockSuffix,
                    [$id]
                );
                $freshAuthority = array_map(
                    static fn(array $row): array => [(int) $row['id'], (int) $row['calendar_id'], (string) $row['source'], (string) $row['kind'], (string) $row['provider']],
                    $freshRows
                );
                if ($freshAuthority !== $memberAuthority) {
                    throw HttpError::conflict('event_changed', 'This trip changed while it was being moved; reload it and try again.');
                }
                foreach ($freshRows as $member) {
                    if (!self::tripMemberContentWritable($member)) {
                        throw HttpError::forbidden(
                            'trip_member_readonly',
                            'This trip includes an externally managed event. Move the trip without its members, or move that event through its own calendar.'
                        );
                    }
                }
            }
            // The trip flag set or cleared: the trip rules (Trips::assertRules)
            // over the state the edit leaves, on every row of the event's
            // series, whichever row and scope it names. A link names a row
            // and no edit moves one, so every link the edit can make live,
            // or leave without its trip, touches these rows.
            // A Google path runs them before Google is asked anything
            // (tripRules), so a refusal sends Google nothing, not even the
            // conflict choice's read; they run again here, after the commit's writes.
            $tripRows = array_key_exists('isContainer', $in) ? $this->seriesRowIds($fresh) : [];
            $outer = $this->tripRule;
            $this->tripRule = $tripRows === [] ? null : [$tripRows, Trips::flaggedAmong($this->db, $tripRows)];
            try {
                $this->patchLocked($userId, $id, $in, $authority);
                $this->tripRules();
            } finally {
                $this->tripRule = $outer;
            }
        });
        // A Google series change that stopped half way (GoogleSeries): its
        // pending row and what Google has are committed above; the request
        // fails now.
        $this->throwDeferred();
    }

    /** The patch under way's trip rows and those flagged before it ([rows, flagged]), for tripRules; null when it leaves the flag alone. */
    private ?array $tripRule = null;

    /** The request's `over` (patch, deleteEvent): what the person was shown, by served key. */
    private array $requestOver = [];
    /** `kept` of the change under way (googleChoice): the fields Google changed that it leaves as they are. */
    private array $googleKept = [];

    /**
     * The trip rules (Trips::assertRules) over the patch under way's rows,
     * as they stand. A Google path calls it before Google is asked anything
     * (the conflict choice's read included: the rules need no answer from
     * Google), with $flagRow and the local columns it will write there: the
     * flag goes on first (Google never reads it, and Google's answer never
     * writes it), so the rules read the rows as the commit will leave them.
     * $putBack: the flag is set back as it was once the rules pass, for a
     * path whose commit writes it with its other local columns and which may
     * store Google's read, or stop at a question, in between
     * (googlePatchAll). Inside the patch's transaction: a refusal, or
     * Google's failing, rolls it back.
     */
    private function tripRules(?int $flagRow = null, array $localFields = [], bool $putBack = false): void
    {
        if ($this->tripRule === null) {
            return;
        }
        $flags = $flagRow !== null && array_key_exists('is_container', $localFields);
        $was = $flags ? $this->db->scalar('SELECT is_container FROM events WHERE id = ?', [$flagRow]) : null;
        if ($flags) {
            $this->db->update('events', ['is_container' => $localFields['is_container']], 'id = ?', [$flagRow]);
        }
        Trips::assertRules($this->db, $this->tripRule[0], $this->tripRule[1], Trips::BY_EDIT);
        if ($flags && $putBack) {
            $this->db->update('events', ['is_container' => $was], 'id = ?', [$flagRow]);
        }
    }

    /**
     * The rows of $event's series, its master and every row that names
     * the master, or the event alone when it is in no series.
     *
     * @return list<int>
     */
    private function seriesRowIds(array $event): array
    {
        $master = (int) (!empty($event['recurrence_parent_id']) ? $event['recurrence_parent_id'] : $event['id']);
        $rows = array_map('intval', array_column($this->db->all('SELECT id FROM events WHERE recurrence_parent_id = ?', [$master]), 'id'));
        return array_values(array_unique([(int) $event['id'], $master, ...$rows]));
    }

    /** A bulk time shift is a content write, not local relationship metadata. */
    private static function tripMemberContentWritable(array $member): bool
    {
        return (string) ($member['source'] ?? '') === 'local'
            && (string) ($member['kind'] ?? '') === 'local'
            && (string) ($member['provider'] ?? '') === 'ics';
    }

    private function patchLocked(int $userId, int $id, array $in, ?RequestAuthority $authority = null): void
    {
        $event = $this->get($userId, $id);
        $this->refuseWhilePending($userId, $event);
        if (!empty($event['recurrence_parent_id']) && array_key_exists('useSeries', $in)) {
            // "Use series value" sent to the edited day's own row: that row
            // (the master with the day's key works too, in patchThis).
            if (!is_array($in['useSeries']) || array_diff_key($in, array_flip(['scope', 'instanceStart', 'useSeries'])) !== [] || (string) ($in['scope'] ?? 'this') !== 'this') {
                throw HttpError::badRequest('useSeries is a list of field names, sent on its own with scope this');
            }
            $master = $this->get($userId, (int) $event['recurrence_parent_id']);
            // A writable Google calendar's day takes it as any edit does (Google first).
            $google = $event['source'] === 'feed' ? $this->googleCalendarFor((int) $event['calendar_id'], true, $authority) : null;
            if ($event['source'] === 'feed' && $google === null) {
                throw HttpError::forbidden('feed_readonly', 'Feed events are read-only except attendance, tags, reminders and a place\'s coordinates');
            }
            $this->useSeriesValues($userId, $master, $event, $in['useSeries'], $google, $authority);
            return;
        }
        if (isset($in['calendarId']) && !self::isCalendarChange($event, $in)) {
            unset($in['calendarId']);
        }
        // Reminders are user-local metadata (like tags), so feed events accept
        // them even though their feed-derived content is read-only.
        // What a feed's day may be given is what is held here alone (OwnFields::feedEditKeys, read from the one list).
        $editKeys = self::googleKeys($in);
        $google = $event['source'] === 'feed' ? $this->googleCalendarFor((int) $event['calendar_id'], $editKeys !== [], $authority) : null;
        if ($event['source'] === 'feed' && $editKeys !== [] && $google === null) {
            throw HttpError::forbidden('feed_readonly', 'Feed events are read-only except attendance, tags, reminders and a place\'s coordinates');
        }
        if ($google !== null && self::isCalendarChange($event, $in)) {
            throw HttpError::forbidden('google_move', 'Events on a Google calendar stay there; create it on the other calendar instead');
        }
        if ($google !== null && !empty($in['moveMembers'])) {
            throw HttpError::forbidden('google_trip_move', 'A trip on a Google calendar moves one event at a time');
        }
        if (($this->calendarMeta((int) $event['calendar_id'])['kind'] ?? '') === 'plugin' && $editKeys !== []
            && !str_starts_with(ActivityContext::get(), 'plugin:')) {
            throw HttpError::forbidden('plugin_readonly', 'Plugin events are read-only except attendance, tags and reminders');
        }

        $isRecurringMaster = !empty($event['rrule']) && empty($event['recurrence_parent_id']);
        $scope = $isRecurringMaster ? self::requireScope(isset($in['scope']) ? (string) $in['scope'] : null) : 'all';

        if ($isRecurringMaster && $scope === 'following') {
            self::refuseUnreadableSplit($event);
        }
        if (isset($in['rrule']) && $in['rrule'] !== null && $in['rrule'] !== '') {
            $in['rrule'] = self::validatedSeriesRule($event, (string) $in['rrule'], $isRecurringMaster && $scope === 'all');
        }
        if (isset($in['calendarId'])) {
            $calendar = $this->db->one('SELECT * FROM calendars WHERE id = ? AND user_id = ?', [(int) $in['calendarId'], $userId]);
            if ($calendar === null) {
                throw HttpError::badRequest('Unknown calendarId');
            }
            if ($calendar['kind'] === 'subscribed') {
                throw HttpError::forbidden(
                    GoogleWriter::writable($calendar) ? 'google_move' : 'feed_readonly',
                    GoogleWriter::writable($calendar) ? 'Moving an event onto a Google calendar is not supported yet; create it there instead' : 'Cannot move events onto a subscribed calendar'
                );
            }
            if ($calendar['kind'] === 'plugin') {
                throw HttpError::forbidden('plugin_readonly', 'Cannot move events onto a plugin-managed calendar');
            }
        }

        // Dragging a trip band can move the whole trip: shift every linked
        // member by the same offset, atomically, in ONE undo entry. Done
        // server-side because the client only sees members inside its loaded
        // window; a client-side loop would silently strand the rest.
        if (
            !empty($in['moveMembers'])
            && (int) ($event['is_container'] ?? 0) === 1
            && isset($in['start'])
        ) {
            $this->moveContainerWithMembers($userId, $event, $in);
            return;
        }

        $targetCalendar = isset($in['calendarId']) ? (int) $in['calendarId'] : null;
        if ($targetCalendar !== null && $targetCalendar !== (int) $event['calendar_id'] && $google === null) {
            if (!empty($event['recurrence_parent_id'])) {
                // A date edited on its own, moved to another calendar: on its
                // own (no scope), with all events, or with the following ones
                // (the series' split at its key, routed below as the preview
                // routes it: the new part takes the calendar).
                $whole = (string) ($in['scope'] ?? '');
                // All events: the series moves, edited dates and all, and the
                // rest of the edit stays this date's (applied to the whole
                // series it would rename it after this date, #189). One
                // save, one undo (Undo::group).
                if ($whole === 'all') {
                    $instance = Time::iso(Time::fromDb((string) $event['recurrence_instance_utc']));
                    $this->db->tx(fn() => $this->undo->group(function () use ($userId, $event, $in, $targetCalendar, $instance, $authority): void {
                        $this->patch($userId, (int) $event['recurrence_parent_id'], [
                            'calendarId' => $targetCalendar,
                            'scope' => 'all',
                            'instanceStart' => $instance,
                        ] + (isset($in['plan']) ? ['plan' => $in['plan']] : []), $authority);
                        $rest = array_diff_key($in, ['calendarId' => true, 'scope' => true, 'instanceStart' => true, 'plan' => true]);
                        $still = $this->db->one('SELECT id FROM events WHERE id = ? AND deleted_at IS NULL', [(int) $event['id']]);
                        if ($rest !== [] && $still !== null) {
                            $this->patch($userId, (int) $event['id'], $rest, $authority);
                        }
                    }, "Moved every event of '" . (string) $event['title'] . "' to another calendar"));
                    return;
                }
                if ($whole !== 'following') {
                    $this->detachToCalendar($userId, $event, null, $in);
                    return;
                }
            }
            if ($isRecurringMaster && $scope === 'this') {
                $this->detachToCalendar($userId, $event, $this->requireInstance($in, $event), $in);
                return;
            }
            // 'following': the split's new series takes the calendar (its
            // plan's master); 'all': the plan moves the series and its exceptions.
        }

        // An edit with all events, or this and following, made from an
        // edited day's own row is the series' edit, with that day as the day
        // acted on (Changing the Series from an Edited Day): preview and
        // commit alike, a calendar change included (all events with one has
        // gone as the series' move above).
        if (!empty($event['recurrence_parent_id']) && in_array((string) ($in['scope'] ?? ''), ['all', 'following'], true)) {
            [$master, $masterIn] = $this->routeToMaster($userId, $event, $in);
            $this->patchLocked($userId, (int) $master['id'], $masterIn, $authority);
            return;
        }

        if ($scope === 'this') {
            unset($in['plan']);
        }
        if ($google !== null) {
            // A series change goes to Google through GoogleSeries (a split
            // too); from its first day a split is the whole series'.
            match ($scope) {
                'this' => $this->googlePatchThis($userId, $google, $event, $in, $authority),
                'following' => $this->splitPlanned($userId, $event, $in, Split::EDIT, $authority) === false
                    ? $this->googlePatchAllPlanned($userId, $google, $event, ['scope' => 'all'] + $in, $authority) : null,
                'all' => $isRecurringMaster
                    ? $this->googlePatchAllPlanned($userId, $google, $event, $in, $authority)
                    : $this->googlePatchAll($userId, $google, $event, $in, $authority),
            };
            return;
        }
        match ($scope) {
            'this' => $this->patchThis($userId, $event, $in),
            // A split, or from the series' first day the whole series' plan.
            'following' => $this->splitPlanned($userId, $event, $in, Split::EDIT) === false ? $this->patchAllPlanned($userId, $event, ['scope' => 'all'] + $in) : null,
            'all' => $isRecurringMaster ? $this->patchAllPlanned($userId, $event, $in) : $this->patchAll($userId, $event, $in),
        };
    }

    /** Shift a container and all its members by the container's start delta. */
    private function moveContainerWithMembers(int $userId, array $event, array $in): void
    {
        $id = (int) $event['id'];
        $fields = $this->columnPatch($event, $in);
        // The move as the trip's own calendar sees it: whole days, plus any
        // change in its time of day. Members move by the same days on their
        // own calendars, keeping their wall-clock times; shifting them by the
        // elapsed seconds moved them an hour (and all-day ones a day) when
        // the move crossed a DST change (audit, 0.9.14).
        $deltaDays = 0;
        $deltaSec = 0;
        if (isset($fields['start_utc'])) {
            $ctz = Time::zone((string) ($fields['tzid'] ?? $event['tzid']));
            $was = Time::fromDb((string) $event['start_utc'])->setTimezone($ctz);
            $now = Time::fromDb((string) $fields['start_utc'])->setTimezone($ctz);
            $deltaDays = (int) (new \DateTimeImmutable($was->format('Y-m-d'), Time::utc()))->diff(new \DateTimeImmutable($now->format('Y-m-d'), Time::utc()))->format('%r%a');
            $deltaSec = $now->getTimestamp() - $was->modify(($deltaDays >= 0 ? '+' : '') . $deltaDays . ' days')->getTimestamp();
        }
        $shift = static function (string $utc, string $tzid, bool $allDay) use ($deltaDays, $deltaSec): string {
            $t = Time::fromDb($utc)->setTimezone(Time::zone($tzid))->modify(($deltaDays >= 0 ? '+' : '') . $deltaDays . ' days');
            return Time::toDb($deltaSec !== 0 && !$allDay ? $t->modify(($deltaSec >= 0 ? '+' : '') . $deltaSec . ' seconds') : $t);
        };

        $members = $this->db->all(
            'SELECT e.* FROM events e JOIN event_links l ON l.event_id = e.id
             WHERE l.container_id = ? AND e.user_id = ? AND e.deleted_at IS NULL',
            [$id, $userId]
        );

        $beforeRows = array_merge([$event], $members);
        $this->db->tx(function () use ($id, $fields, $members, $deltaDays, $deltaSec, $shift): void {
            if ($fields !== []) {
                $this->db->update('events', $fields + ['updated_at' => Time::nowDb()], 'id = ?', [$id]);
            }
            if ($deltaDays !== 0 || $deltaSec !== 0) {
                foreach ($members as $m) {
                    $this->db->update('events', [
                        'start_utc' => $shift((string) $m['start_utc'], (string) $m['tzid'], (int) $m['all_day'] === 1),
                        'end_utc' => $shift((string) $m['end_utc'], (string) $m['tzid'], (int) $m['all_day'] === 1),
                        'updated_at' => Time::nowDb(),
                    ], 'id = ?', [(int) $m['id']]);
                }
            }
        });

        $afterRows = [$this->get($userId, $id)];
        foreach ($members as $m) {
            $afterRows[] = $this->get($userId, (int) $m['id']);
        }
        $this->undo->record(
            $userId,
            'event',
            $id,
            'update',
            ['events' => $beforeRows],
            ['events' => $afterRows],
            'Moved trip \'' . (string) $event['title'] . '\' and ' . count($members) . ' event' . (count($members) === 1 ? '' : 's')
        );
        ChangeLog::record($this->db, (int) $event['calendar_id'], (string) $event['uid'], ChangeLog::OP_MODIFY);
        foreach ($members as $m) {
            ChangeLog::record($this->db, (int) $m['calendar_id'], (string) $m['uid'], ChangeLog::OP_MODIFY);
        }
    }

    /**
     * A row that is not a repeating event's own: an event that doesn't
     * repeat, or an edited day's row changed with no scope. Every change to
     * a repeating event as a whole, a move of calendar included, is
     * patchAllPlanned's (patchLocked sends it there).
     */
    private function patchAll(int $userId, array $event, array $in): void
    {
        $id = (int) $event['id'];
        $beforeLinks = Undo::linksOf($this->db, [$id]);
        $fields = $this->columnPatch($event, $in);

        $this->db->tx(function () use ($id, $userId, $fields, $in, $event): void {
            if ($fields !== []) {
                $fields['updated_at'] = Time::nowDb();
                $this->db->update('events', $fields, 'id = ?', [$id]);
            }
            if (array_key_exists('tagNames', $in) && is_array($in['tagNames'])) {
                $this->labels->setEventTags($userId, $id, $in['tagNames']);
            }
            $this->applyPeoplePatch($userId, $id, $in);
            $this->ownAfterRowEdit($event, $in);
        });

        $after = $this->get($userId, $id);
        $this->undo->record(
            $userId,
            'event',
            $id,
            'update',
            ['events' => [$event]] + $beforeLinks,
            ['events' => [$after]] + Undo::linksOf($this->db, [$id])
        );
        ChangeLog::recordUpdate($this->db, $event, $after);
    }

    /**
     * Take edited rows off their occurrence keys for the moment (NULL, which
     * the unique key on calendar, uid and occurrence never matches; every
     * edited row has a key, so nothing else reads as parked), before they
     * are given their new ones in the same transaction.
     *
     * @param list<int> $ids
     */
    public static function parkInstanceKeys(Db $db, array $ids): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            [$in, $params] = Db::in($chunk);
            $db->run("UPDATE events SET recurrence_instance_utc = NULL WHERE id IN $in AND recurrence_parent_id IS NOT NULL", $params);
        }
    }

    /**
     * The override row for one occurrence of a series, creating it from the
     * master (same content, same tags and people) when there is none. This is
     * how a per-occurrence attendance or reminder gets a row to live on
     * without changing anything else about the day.
     */
    private function ensureOverride(int $userId, array $master, string $instanceUtc): array
    {
        $masterId = (int) $master['id'];
        $existing = $this->db->one(
            'SELECT * FROM events WHERE recurrence_parent_id = ? AND recurrence_instance_utc = ? AND deleted_at IS NULL',
            [$masterId, $instanceUtc]
        );
        if ($existing !== null) {
            return $existing;
        }
        $duration = Recurrence::durationSeconds($master);
        $instStart = Time::fromDb($instanceUtc);
        $override = $this->copyForChild($master);
        $override['recurrence_parent_id'] = $masterId;
        $override['recurrence_instance_utc'] = $instanceUtc;
        $override['rrule'] = null;
        $override['exdates_json'] = null;
        $override['google_event_id'] = null;
        $override['created_via'] = ActivityContext::get();
        $override['start_utc'] = Time::toDb($instStart);
        $override['end_utc'] = Time::toDb($instStart->add(new \DateInterval('PT' . $duration . 'S')));
        $override['override_fields'] = OwnFieldsList::encode([]);
        $newId = $this->db->tx(function () use ($override, $masterId): int {
            $id = $this->db->insert('events', $override);
            // Owning nothing, it holds the series' tags and people (OwnFields::follow).
            OwnFieldsList::follow($this->db, $masterId, [$id]);
            return $id;
        });
        return $this->get($userId, $newId);
    }

    /**
     * One occurrence leaves its series for another calendar: it becomes a
     * standalone event there (new identity, same content, tags and people,
     * plus whatever else the same edit changed) and the series skips that
     * day. Used for an override row moved on its own, and for a master with
     * scope 'this'. 'following' is a split (Series\Split, the new series
     * takes the calendar) and 'all' moves the series with its exceptions.
     */
    private function detachToCalendar(int $userId, array $event, ?string $instanceUtc, array $in): void
    {
        if (!empty($event['recurrence_parent_id'])) {
            $master = $this->db->one('SELECT * FROM events WHERE id = ?', [(int) $event['recurrence_parent_id']]);
            $instanceUtc = (string) $event['recurrence_instance_utc'];
            $source = $event;
        } else {
            $master = $event;
            $source = $this->db->one(
                'SELECT * FROM events WHERE recurrence_parent_id = ? AND recurrence_instance_utc = ? AND deleted_at IS NULL',
                [(int) $master['id'], (string) $instanceUtc]
            );
            if ($source === null) {
                $duration = Recurrence::durationSeconds($master);
                $source = $master;
                $source['start_utc'] = (string) $instanceUtc;
                $source['end_utc'] = Time::toDb(Time::fromDb((string) $instanceUtc)->add(new \DateInterval('PT' . $duration . 'S')));
            }
        }
        $existingOverrideId = !empty($source['recurrence_parent_id']) ? (int) $source['id'] : null;
        $row = $this->copyForChild($source);
        $row['uid'] = Ids::ulid();
        $row['recurrence_parent_id'] = null;
        $row['recurrence_instance_utc'] = null;
        $row['rrule'] = null;
        $row['exdates_json'] = null;
        $row['google_event_id'] = null;
        $row['source'] = 'local';
        $row['created_via'] = ActivityContext::get();
        $row['override_fields'] = null;
        // Where it came from: the repeating event and the day's key as the
        // skip below stores it (cameFrom).
        if ($master !== null) {
            $row = self::cameFrom($row, (string) $master['uid'], (string) $instanceUtc, 'moved');
        }
        $row = array_merge($row, $this->columnPatch($row, $in, null, forOverride: true));
        $copyFromId = $existingOverrideId ?? ($master !== null ? (int) $master['id'] : null);

        $beforeRows = array_values(array_filter([$master, $existingOverrideId !== null ? $source : null]));
        $removedLinks = $existingOverrideId !== null ? Undo::linksOf($this->db, [$existingOverrideId]) : [];
        $newId = $this->db->tx(function () use ($row, $copyFromId, $existingOverrideId, $master, $instanceUtc, $userId, $in): int {
            $id = $this->db->insert('events', $row);
            if ($copyFromId !== null) {
                $this->db->run($this->db->insertIgnore() . ' INTO event_tags (event_id, tag_id) SELECT ?, tag_id FROM event_tags WHERE event_id = ?', [$id, $copyFromId]);
                $this->db->run($this->db->insertIgnore() . ' INTO event_people (event_id, person_id) SELECT ?, person_id FROM event_people WHERE event_id = ?', [$id, $copyFromId]);
            }
            if (array_key_exists('tagNames', $in) && is_array($in['tagNames'])) {
                $this->labels->setEventTags($userId, $id, $in['tagNames']);
            }
            $this->applyPeoplePatch($userId, $id, $in);
            if ($master !== null) {
                $exdates = $this->withExdate($master, (string) $instanceUtc);
                $this->db->update('events', ['exdates_json' => json_encode($exdates), 'updated_at' => Time::nowDb()], 'id = ?', [(int) $master['id']]);
            }
            if ($existingOverrideId !== null) {
                $this->db->run('DELETE FROM events WHERE id = ?', [$existingOverrideId]);
            }
            return $id;
        });
        $created = $this->get($userId, $newId);
        $afterRows = [$created];
        if ($master !== null) {
            $afterRows[] = $this->db->one('SELECT * FROM events WHERE id = ?', [(int) $master['id']]);
            ChangeLog::record($this->db, (int) $master['calendar_id'], (string) $master['uid'], ChangeLog::OP_MODIFY);
        }
        $this->undo->record(
            $userId,
            'event',
            $newId,
            'update',
            ['events' => $beforeRows] + $removedLinks,
            ['events' => $afterRows] + Undo::linksOf($this->db, [$newId]),
            "Moved one occurrence of '" . (string) $source['title'] . "' to another calendar"
        );
        ChangeLog::record($this->db, (int) $created['calendar_id'], (string) $created['uid'], ChangeLog::OP_ADD);
    }

    private function patchThis(int $userId, array $master, array $in): void
    {
        $instanceUtc = $this->requireInstance($in, $master);
        $masterId = (int) $master['id'];
        $existing = $this->db->one(
            'SELECT * FROM events WHERE recurrence_parent_id = ? AND recurrence_instance_utc = ? AND deleted_at IS NULL',
            [$masterId, $instanceUtc]
        );
        if (array_key_exists('useSeries', $in)) {
            // "Use series value": no other change rides along.
            if (!is_array($in['useSeries']) || array_diff_key($in, array_flip(['scope', 'instanceStart', 'useSeries'])) !== []) {
                throw HttpError::badRequest('useSeries is a list of field names, sent on its own with scope this and instanceStart');
            }
            if ($existing !== null) {
                $this->useSeriesValues($userId, $master, $existing, $in['useSeries']);
            }
            return;
        }

        if ($existing !== null) {
            // forOverride: an instance row can no more carry the series RRULE
            // or become a trip than a freshly split one can. Without it, the
            // editor (which always sends the series rrule it seeded from) was
            // stamping FREQ=... onto an imported moved instance on every edit.
            // Inert to expansion (masters are selected by parent IS NULL) but
            // wrong on the row, and a trap for anything reading rrule.
            // The fields this edit changed are the day's own from now on, and
            // the day starts where that list puts it.
            [$fields, $changed] = $this->placedThis($existing, $this->columnPatch($existing, $in, $instanceUtc, forOverride: true), $master, $in);
            $own = $this->ownAfterThis($existing, $master, $changed);
            if ($own !== null && $own !== (string) ($existing['override_fields'] ?? '')) {
                $fields['override_fields'] = $own;
            }
            // The day's links are part of what this edit changes (tagNames,
            // people), so they are journaled with its row, as patchAll does.
            $beforeLinks = Undo::linksOf($this->db, [(int) $existing['id']]);
            $this->db->tx(function () use ($existing, $userId, $fields, $in): void {
                if ($fields !== []) {
                    $fields['updated_at'] = Time::nowDb();
                    $this->db->update('events', $fields, 'id = ?', [(int) $existing['id']]);
                }
                if (array_key_exists('tagNames', $in) && is_array($in['tagNames'])) {
                    $this->labels->setEventTags($userId, (int) $existing['id'], $in['tagNames']);
                }
                $this->applyPeoplePatch($userId, (int) $existing['id'], $in);
            });
            $after = $this->get($userId, (int) $existing['id']);
            $this->undo->record($userId, 'event', (int) $existing['id'], 'update', ['events' => [$existing]] + $beforeLinks,
                ['events' => [$after]] + Undo::linksOf($this->db, [(int) $existing['id']]));
            ChangeLog::record($this->db, (int) $master['calendar_id'], (string) $master['uid'], ChangeLog::OP_MODIFY);
            return;
        }

        // New override row for this instance.
        $duration = Recurrence::durationSeconds($master);
        $instStart = Time::fromDb($instanceUtc);
        $override = $this->copyForChild($master);
        $override['recurrence_parent_id'] = $masterId;
        $override['recurrence_instance_utc'] = $instanceUtc;
        $override['rrule'] = null;
        $override['exdates_json'] = null;
        // The override row is created NOW by whoever is editing this instance,
        // not by whatever created the master; otherwise splitting one instance
        // of a feed/agent series mints a fresh created_at under an automated
        // via and the "new" pill appears on the user's own edit.
        $override['created_via'] = ActivityContext::get();
        $override['start_utc'] = Time::toDb($instStart);
        $override['end_utc'] = Time::toDb($instStart->add(new \DateInterval('PT' . $duration . 'S')));
        $occurrence = $override;
        // A new edited day owns what this edit changed from its occurrence,
        // and starts where that list puts it.
        [$patch, $changed] = $this->placedThis($occurrence, $this->columnPatch($override, $in, $instanceUtc, forOverride: true), $master, $in);
        $override = array_merge($override, $patch);
        $override['override_fields'] = OwnFieldsList::encode($changed);

        $newId = $this->db->tx(function () use ($override, $masterId, $userId, $in): int {
            $id = $this->db->insert('events', $override);
            // The override is the same event on one day: the tags and people
            // it doesn't own are the series' (OwnFields::follow); the ones
            // this edit sends are its own, set next.
            OwnFieldsList::follow($this->db, $masterId, [$id]);
            if (array_key_exists('tagNames', $in) && is_array($in['tagNames'])) {
                $this->labels->setEventTags($userId, $id, $in['tagNames']);
            }
            $this->applyPeoplePatch($userId, $id, $in);
            return $id;
        });
        $created = $this->get($userId, $newId);
        // The date's row, with the tags and people it took from the series.
        $this->undo->record($userId, 'event', $masterId, 'update', ['events' => [$master]], ['events' => [$master, $created]] + Undo::linksOf($this->db, [$newId]));
        ChangeLog::record($this->db, (int) $master['calendar_id'], (string) $master['uid'], ChangeLog::OP_MODIFY);
    }

    /** $plan: delete following's confirmed plan ({hash, choices}), as for any series change (Series Plans). */
    /** $over: the fields as the person was shown them, the base of the conflict choice (googleChoice); none, the row. */
    public function deleteEvent(int $userId, int $id, ?string $scope, ?string $instanceStart, ?RequestAuthority $authority = null, ?array $plan = null, ?array $over = null): void
    {
        $this->googleKept = [];
        $this->requestOver = $over ?? [];
        $event = $this->get($userId, $id);
        // An `over` time in parts is refused before anything is asked of Google.
        $this->requestBase($userId, $event, $this->requestOver);
        $this->undo->write($userId, function () use ($userId, $id, $scope, $instanceStart, $event, $authority, $plan): void {
            // As in create(): the credential is locked before the calendar.
            $authority?->assertValid($this->db);
            $calendarId = (int) $event['calendar_id'];
            $calendar = CalendarMoveGuard::lockCalendar($this->db, $calendarId);
            if ($calendar !== null && (string) $calendar['kind'] === 'local') {
                CalendarMoveGuard::assertMutableLocked($this->db, $calendarId);
            }
            $fresh = $this->get($userId, $id);
            if ((int) $fresh['calendar_id'] !== $calendarId) {
                throw HttpError::conflict('event_changed', 'This event changed calendars; reload it and try again.');
            }
            $this->deleteEventLocked($userId, $id, $scope, $instanceStart, $authority, $plan);
        });
        $this->throwDeferred();
    }

    /**
     * The scope of a change to a repeating event as a whole: the request
     * names it, for an edit and for a delete alike. It is never assumed:
     * "all" is every event of the series, and a request that left it out
     * may have meant one day. (An answer and a copy keep their documented
     * defaults; neither removes anything.)
     */
    private static function requireScope(?string $scope): string
    {
        if ($scope === null || !in_array($scope, self::SCOPES, true)) {
            throw HttpError::badRequest('scope (this|following|all) is required for recurring events');
        }
        return $scope;
    }

    private function deleteEventLocked(int $userId, int $id, ?string $scope, ?string $instanceStart, ?RequestAuthority $authority = null, ?array $plan = null): void
    {
        $row = $this->get($userId, $id);
        $this->refuseWhilePending($userId, $row);
        [$event, $instanceStart] = $this->seriesFrom($userId, $row, $scope, $instanceStart);
        $google = $event['source'] === 'feed' ? $this->googleCalendarFor((int) $event['calendar_id'], true, $authority) : null;
        if ($event['source'] === 'feed' && $google === null) {
            throw HttpError::forbidden('feed_readonly', 'Feed events cannot be deleted; hide them instead');
        }
        if (($this->calendarMeta((int) $event['calendar_id'])['kind'] ?? '') === 'plugin'
            && !str_starts_with(ActivityContext::get(), 'plugin:')) {
            throw HttpError::forbidden('plugin_readonly', 'Plugin events are managed by their plugin; hide the calendar instead');
        }

        // Deleting an override row directly = deleting that one occurrence.
        if (!empty($event['recurrence_parent_id'])) {
            if ($google !== null) {
                $this->googleDeleteOverride($userId, $google, $event, $authority);
                return;
            }
            $this->deleteOverrideInstance($userId, $event);
            return;
        }

        $isRecurring = !empty($event['rrule']);
        $scope = $isRecurring ? self::requireScope($scope) : 'all';
        if ($isRecurring && $scope === 'following') {
            self::refuseUnreadableSplit($event);
        }

        // Delete following is a split with no new series (Series\Split);
        // from the series' first day it is delete all; on Google the split
        // goes through GoogleSeries.
        $following = static fn(): array => ['instanceStart' => $instanceStart] + ($plan !== null ? ['plan' => $plan] : []);
        if ($google !== null) {
            match ($scope) {
                'this' => $this->googleDeleteThis($userId, $google, $event, $instanceStart, $authority),
                'following' => $this->splitPlanned($userId, $event, $following(), Split::DELETE, $authority) === false
                    ? $this->googleDeleteAll($userId, $google, $event, $authority) : null,
                'all' => $this->googleDeleteAll($userId, $google, $event, $authority),
            };
            return;
        }
        match ($scope) {
            'this' => $this->deleteThis($userId, $event, $instanceStart),
            'following' => $this->splitPlanned($userId, $event, $following(), Split::DELETE) === false ? $this->deleteAll($userId, $event) : null,
            'all' => $this->deleteAll($userId, $event),
        };
    }

    private function deleteAll(int $userId, array $event): void
    {
        $id = (int) $event['id'];
        $overrides = $this->db->all('SELECT * FROM events WHERE recurrence_parent_id = ? AND deleted_at IS NULL', [$id]);
        // The rows the delete reaches are the rows it snapshots: the event
        // and its live days, by id. A day's row deleted earlier is not
        // stamped again and is in neither side, so this entry's undo leaves
        // it for the undo of its own removal.
        [$in, $ids] = Db::in(array_merge([$id], array_map(static fn(array $r): int => (int) $r['id'], $overrides)));
        $now = Time::nowDb();
        $this->db->tx(function () use ($in, $ids, $now): void {
            $this->db->run("UPDATE events SET deleted_at = ? WHERE id IN $in", [$now, ...$ids]);
        });
        $afterRows = $this->db->all("SELECT * FROM events WHERE id IN $in", $ids);
        $this->undo->record($userId, 'event', $id, 'delete', ['events' => array_merge([$event], $overrides)], ['events' => $afterRows]);
        ChangeLog::record($this->db, (int) $event['calendar_id'], (string) $event['uid'], ChangeLog::OP_DELETE);
    }

    private function deleteThis(int $userId, array $master, ?string $instanceStart): void
    {
        $instanceUtc = $this->requireInstance(['instanceStart' => $instanceStart], $master);
        $masterId = (int) $master['id'];
        $exdates = $this->withExdate($master, $instanceUtc);
        $override = $this->db->one(
            'SELECT * FROM events WHERE recurrence_parent_id = ? AND recurrence_instance_utc = ? AND deleted_at IS NULL',
            [$masterId, $instanceUtc]
        );
        $removedLinks = $override !== null ? Undo::linksOf($this->db, [(int) $override['id']]) : [];
        $this->db->tx(function () use ($masterId, $exdates, $override): void {
            $this->db->update('events', ['exdates_json' => json_encode($exdates), 'updated_at' => Time::nowDb()], 'id = ?', [$masterId]);
            if ($override !== null) {
                $this->db->run('DELETE FROM events WHERE id = ?', [(int) $override['id']]);
            }
        });
        $after = $this->get($userId, $masterId);
        $before = ['events' => $override !== null ? [$master, $override] : [$master]] + $removedLinks;
        $this->undo->record($userId, 'event', $masterId, 'update', $before, ['events' => [$after]]);
        ChangeLog::record($this->db, (int) $master['calendar_id'], (string) $master['uid'], ChangeLog::OP_MODIFY);
    }

    private function deleteOverrideInstance(int $userId, array $override): void
    {
        $parent = $this->db->one('SELECT * FROM events WHERE id = ?', [(int) $override['recurrence_parent_id']]);
        $instanceUtc = (string) $override['recurrence_instance_utc'];
        $removedLinks = Undo::linksOf($this->db, [(int) $override['id']]);
        $this->db->tx(function () use ($parent, $override, $instanceUtc): void {
            if ($parent !== null) {
                $exdates = $this->withExdate($parent, $instanceUtc);
                $this->db->update('events', ['exdates_json' => json_encode($exdates), 'updated_at' => Time::nowDb()], 'id = ?', [(int) $parent['id']]);
            }
            $this->db->run('DELETE FROM events WHERE id = ?', [(int) $override['id']]);
        });
        $beforeRows = $parent !== null ? [$parent, $override] : [$override];
        $afterParent = $parent !== null ? $this->db->one('SELECT * FROM events WHERE id = ?', [(int) $parent['id']]) : null;
        $this->undo->record(
            $userId,
            'event',
            (int) $override['id'],
            'delete',
            ['events' => $beforeRows] + $removedLinks,
            ['events' => $afterParent !== null ? [$afterParent] : []]
        );
        ChangeLog::record($this->db, (int) $override['calendar_id'], (string) $override['uid'], ChangeLog::OP_MODIFY);
    }

    /**
     * Attendance is per row, so on a series it needs a scope like any other
     * change: 'this' gives the occurrence a row of its own (an override that
     * differs only in attendance, so the feed or Google series keeps syncing
     * around it; Feeds::sync leaves a person's own overrides alone),
     * 'following' splits the series there, 'all' (or no scope) sets the
     * master and every override.
     */
    public function setAttendance(int $userId, int $id, string $attendance, ?string $scope = null, ?string $instanceStart = null, ?array $plan = null): void
    {
        // From an edited day's own row, an answer for all events or from
        // that day on is the series' at its key (seriesFrom), as an edit is.
        [$event, $instanceStart] = $this->seriesFrom($userId, $this->get($userId, $id), $scope, $instanceStart);
        $id = (int) $event['id'];
        $structural = !empty($event['rrule']) && empty($event['recurrence_parent_id'])
            && in_array($scope, ['this', 'following'], true);
        $this->undo->write($userId, function () use ($userId, $id, $attendance, $scope, $instanceStart, $event, $structural, $plan): void {
            $calendarId = (int) $event['calendar_id'];
            $calendar = CalendarMoveGuard::lockCalendar($this->db, $calendarId);
            if ($structural && $calendar !== null && (string) $calendar['kind'] === 'local') {
                CalendarMoveGuard::assertMutableLocked($this->db, $calendarId);
            }
            $fresh = $this->get($userId, $id);
            if ((int) $fresh['calendar_id'] !== $calendarId) {
                throw HttpError::conflict('event_changed', 'This event changed calendars; reload it and try again.');
            }
            $this->setAttendanceLocked($userId, $id, $attendance, $scope, $instanceStart, $plan);
        });
        $this->throwDeferred();
    }

    private function setAttendanceLocked(int $userId, int $id, string $attendance, ?string $scope = null, ?string $instanceStart = null, ?array $plan = null): void
    {
        $attendance = self::ATTENDANCE_ALIASES[$attendance] ?? $attendance;
        if (!in_array($attendance, self::ATTENDANCE, true)) {
            throw HttpError::badRequest('attendance must be none|interested|going|hidden (or planned|maybe|available)');
        }
        $event = $this->get($userId, $id);
        $this->refuseWhilePending($userId, $event);
        $isMaster = !empty($event['rrule']) && empty($event['recurrence_parent_id']);
        $targetId = $id;
        $made = false; // the date's own row, made for this answer
        if ($isMaster && $scope === 'this') {
            $instanceUtc = $this->requireInstance(['instanceStart' => $instanceStart], $event);
            $made = $this->db->scalar('SELECT id FROM events WHERE recurrence_parent_id = ? AND recurrence_instance_utc = ? AND deleted_at IS NULL', [$id, $instanceUtc]) === null;
            $targetId = (int) $this->ensureOverride($userId, $event, $instanceUtc)['id'];
        } elseif ($isMaster && $scope === 'following') {
            // From the first day it is the whole series, edited dates
            // included. Otherwise a split with no fields (Series\Split), on
            // its plan, then the answer on the new series: one change, with
            // one entry (Undo::group), so undoing it makes the series whole
            // again.
            $instanceUtc = $this->requireInstance(['instanceStart' => $instanceStart], $event);
            $word = ['going' => 'going', 'interested' => 'interested', 'hidden' => 'hidden'][$attendance] ?? null;
            $summary = ($word !== null ? "Marked '" . (string) $event['title'] . "' " . $word : "Cleared the answer to '" . (string) $event['title'] . "'")
                . ' from ' . $this->journalDay($userId, $event, Time::fromDb($instanceUtc)) . ' on';
            $this->undo->group(function () use ($userId, $event, $attendance, $instanceStart, $plan): void {
                $in = ['instanceStart' => $instanceStart] + ($plan !== null ? ['plan' => $plan] : []);
                $newId = $this->splitPlanned($userId, $event, $in, Split::ANSWER);
                $newId === false
                    ? $this->answerAttendance($userId, $event, (int) $event['id'], $attendance, true, 'all', false)
                    : $this->answerAttendance($userId, $event, (int) $newId, $attendance, true, 'following', false);
            }, $summary);
            return;
        }
        $this->answerAttendance($userId, $event, $targetId, $attendance, $isMaster, $scope, $made);
    }

    /**
     * Write the answer to $targetId (an event, a date's own row, or a series
     * and the edited dates it carries) and journal it. $made: the date's row
     * was made for this answer.
     */
    private function answerAttendance(int $userId, array $event, int $targetId, string $attendance, bool $isMaster, ?string $scope, bool $made): void
    {
        $target = $this->get($userId, $targetId);
        $beforeRows = [$target];
        $this->db->tx(function () use ($targetId, $attendance, $isMaster, $scope, &$beforeRows, $target): void {
            $this->db->update('events', ['attendance' => $attendance], 'id = ?', [$targetId]);
            if (!empty($target['recurrence_parent_id'])) {
                // An answer for one day is that day's own.
                $list = OwnFieldsList::stored($target);
                $this->db->update('events', ['override_fields' => OwnFieldsList::encode(array_merge($list, ['attendance']))], 'id = ?', [$targetId]);
            }
            // The series' edited dates answer with it; from a day on, those
            // the split carried to the new series.
            if ($isMaster && ($scope === null || $scope === 'all' || $scope === 'following')) {
                $overrides = $this->db->all('SELECT * FROM events WHERE recurrence_parent_id = ? AND deleted_at IS NULL', [$targetId]);
                $beforeRows = array_merge($beforeRows, $overrides);
                $this->db->run('UPDATE events SET attendance = ? WHERE recurrence_parent_id = ? AND deleted_at IS NULL', [$attendance, $targetId]);
                // The series' answer reached every day: none owns its answer now.
                foreach ($overrides as $ov) {
                    $list = OwnFieldsList::stored($ov);
                    if (in_array('attendance', $list, true)) {
                        $this->db->update('events', ['override_fields' => OwnFieldsList::encode(array_diff($list, ['attendance']))], 'id = ?', [(int) $ov['id']]);
                    }
                }
            }
        });
        $afterRows = [];
        foreach ($beforeRows as $r) {
            $afterRows[] = $this->db->one('SELECT * FROM events WHERE id = ?', [(int) $r['id']]);
        }
        // A date's row made for this answer is part of it: undone, the row
        // goes, and the date follows its series again.
        $this->undo->record($userId, 'event', $targetId, 'update',
            ['events' => $made ? [] : $beforeRows],
            ['events' => array_values(array_filter($afterRows))] + ($made ? Undo::linksOf($this->db, [$targetId]) : []));
        ChangeLog::record($this->db, (int) $event['calendar_id'], (string) $event['uid'], ChangeLog::OP_MODIFY);

        // Triage on feed events doubles as ranking training signal (PRD 5.8):
        // committing/starring is an up, hiding is a down. Clearing is neutral.
        if ((string) $event['source'] === 'feed' && (string) $event['attendance'] !== $attendance) {
            $kind = match ($attendance) {
                'going', 'interested' => 'up',
                'hidden' => 'down',
                default => null,
            };
            if ($kind !== null) {
                $this->db->insert('feedback_signals', ['user_id' => $userId, 'event_id' => (int) $event['id'], 'kind' => $kind]);
            }
        }
    }

    /**
     * Where an address was found on the map, by the event view's lookup:
     * stored as the background lookup (GeocodeSweep) stores it, only while
     * the event has no coordinates, and not as a change of the person's
     * (no journal entry, so it never stands between their edit and its
     * undo). Local events only; false when it had coordinates by then.
     */
    public function placeFromLookup(int $userId, int $id, string $location, mixed $lat, mixed $lng, ?string $provider): bool
    {
        try {
            [$lat, $lng] = [Coordinates::latitude($lat), Coordinates::longitude($lng)];
        } catch (\InvalidArgumentException $e) {
            throw HttpError::badRequest($e->getMessage());
        }
        if ($lat === null || $lng === null || trim($location) === '') {
            throw HttpError::badRequest('lat, lng and the location looked up are required');
        }
        $provider = $provider !== null && preg_match('/^[a-z0-9][a-z0-9.-]{0,31}$/', $provider) === 1 ? $provider : null;
        $now = Time::nowDb();
        // Only for the address it looked up: one changed meanwhile (on another
        // device) isn't given the old one's place. Through the write boundary,
        // so the request's credential is checked, but with no journal entry:
        // the place goes with the address it was looked up for, and undoing
        // that edit takes the place too (it is not a change of the person's).
        return $this->undo->write($userId, fn(): bool => $this->db->run(
            "UPDATE events SET location_lat = ?, location_lng = ?, geocoded_at = ?, location_source = 'lookup', location_provider = ?, location_placed_at = ?
             WHERE id = ? AND user_id = ? AND source = 'local' AND deleted_at IS NULL AND location_lat IS NULL AND location = ?",
            [$lat, $lng, $now, $provider, $now, $id, $userId, $location]
        )->rowCount() > 0);
    }

    /**
     * Explicit thumbs feedback ('up'|'down'); pure training signal, no undo.
     * The newest signal is the event's current one (ranking reads it that
     * way), so repeating it adds nothing and is ignored (#107); the other
     * thumb switches it. Returns the event's feedback after the call.
     */
    public function recordFeedback(int $userId, int $id, string $signal): string
    {
        if (!in_array($signal, ['up', 'down'], true)) {
            throw HttpError::badRequest('signal must be up|down');
        }
        $this->get($userId, $id); // ownership + existence
        if (($this->feedbackFor([$id])[$id] ?? null) !== $signal) {
            // A training signal, not undoable: in a checked transaction.
            RequestAuthority::checkedTx($this->db, fn() => $this->db->insert('feedback_signals', ['user_id' => $userId, 'event_id' => $id, 'kind' => $signal]));
        }
        return $signal;
    }

    /**
     * The current thumbs state of each event: its newest up/down signal, from
     * the thumbs or from triage (going or interested counts as up, hiding as
     * down). Only feed events take feedback, so only they are looked up.
     *
     * @param list<int> $ids @return array<int, string> event id => up|down
     */
    private function feedbackFor(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        [$in, $params] = Db::in($ids);
        $out = [];
        foreach ($this->db->all("SELECT event_id, kind FROM feedback_signals WHERE event_id IN $in AND kind IN ('up', 'down') ORDER BY id", $params) as $r) {
            $out[(int) $r['event_id']] = (string) $r['kind'];
        }
        return $out;
    }

    /** @param list<array> $rows @return list<int> ids of the feed events among them */
    private static function feedIds(array $rows): array
    {
        $ids = [];
        foreach ($rows as $r) {
            if ((string) ($r['source'] ?? '') === 'feed') {
                $ids[(int) $r['id']] = true;
            }
        }
        return array_keys($ids);
    }

    // ---- Serialization ------------------------------------------------

    /**
     * Serialize ONE event row as the full record (fetching its own labels).
     * This is the detail shape: what the editor, the detail view and API
     * clients get when they ask for a specific event, and what a create
     * returns. It carries everything, uid included.
     */
    /**
     * What an event's details say while a change half done at Google holds it
     * (GoogleSeries::halfDoneFor), whether or not its Review notice was
     * dismissed, since the state is true either way: when it stopped, why
     * neither Finish nor Put back can run (the Review item's own sentence),
     * and the notice to reopen or go to. Null when no change holds it. The
     * client composes the words.
     *
     * @return array{noticeId:?int, open:bool, stoppedAt:string, unrecoverable:?string}|null
     */
    public static function halfDoneLine(Db $db, Events $events, array $row): ?array
    {
        $half = GoogleSeries::halfDoneFor($db, $row);
        if ($half === null) {
            return null;
        }
        $notice = (new ReviewQueue($db, $events))->halfDoneNotices((int) $row['user_id'])[(int) $half['id']] ?? null;
        return ['noticeId' => $notice['row'] ?? null, 'open' => ($notice['status'] ?? 'open') === 'open', 'stoppedAt' => (string) $half['createdAt'], 'unrecoverable' => $half['unrecoverable']];
    }

    public function serializeSingle(array $row): array
    {
        $links = $this->labels->forEvents([(int) $row['id']]);
        $links['containers'] = $this->trips->containersFor([(int) $row['id']]);
        $links['dupes'] = $this->duplicates()->linkedFor([self::seriesId($row)]);
        $links['feedback'] = $this->feedbackFor(self::feedIds([$row]));
        // A series' start as read is its first shown day (shownSpan), a
        // floating one's on the viewer's clock.
        [$start, $end] = Floating::span($row, ...self::shownSpan($row), viewer: $this->viewerFor([$row], (int) $row['user_id']));
        return $this->serialize($row, $start, $end, $links, full: true) + ['cameFrom' => $this->cameFromOut($row)];
    }

    /**
     * Where an event made out of another came from, for the full record:
     * the source's uid, the day's key where it was one day of the source (a
     * UTC instant, or a date at 00:00 UTC for an all-day one; else null),
     * how, and the source as it stands now, live, so a client can name it
     * (null fields when it is gone). Null for an event made out of no other,
     * or made before the link was kept.
     *
     * @return array{uid:string,day:?string,how:string,eventId:?int,title:?string,calendarId:?int}|null
     */
    private function cameFromOut(array $row): ?array
    {
        if (($row['came_from_how'] ?? null) === null) {
            return null;
        }
        $series = $this->db->one(
            'SELECT id, title, calendar_id FROM events WHERE user_id = ? AND uid = ? AND recurrence_parent_id IS NULL AND recurrence_instance_utc IS NULL AND deleted_at IS NULL ORDER BY id DESC LIMIT 1',
            [(int) $row['user_id'], (string) $row['came_from_uid']]
        );
        return [
            'uid' => (string) $row['came_from_uid'],
            'day' => $row['came_from_key'] === null ? null : Time::fromDb((string) $row['came_from_key'])->format('Y-m-d\TH:i:s\Z'),
            'how' => (string) $row['came_from_how'],
            'eventId' => $series !== null ? (int) $series['id'] : null,
            'title' => $series !== null ? (string) $series['title'] : null,
            'calendarId' => $series !== null ? (int) $series['calendar_id'] : null,
        ];
    }

    /**
     * Serialize many rows as grid occurrences: the window, search results,
     * a person's events, a trip's members. This shape is what thousands of
     * rows travel as, so it carries what the grid draws and nothing it does
     * not (#15). `uid` is dropped — no client surface reads it — and null
     * fields are omitted rather than sent as `"key":null`; consumers treat a
     * missing key as null, which every reader already did.
     *
     * @param list<array> $rows @return list<array>
     */
    public function serializeRows(array $rows): array
    {
        $ids = array_map(static fn($r) => (int) $r['id'], $rows);
        $links = $this->labels->forEvents($ids);
        $links['containers'] = $this->trips->containersFor($ids);
        $links['dupes'] = $this->duplicates()->linkedFor(array_values(array_unique(array_map(self::seriesId(...), $rows))));
        $links['feedback'] = $this->feedbackFor(self::feedIds($rows));
        $this->holdParentsOf($rows);
        return array_map(
            function (array $row) use ($links): array {
                [$start, $end] = Floating::span($row, ...self::shownSpan($row), viewer: $this->viewerFor([$row], (int) $row['user_id']));
                return $this->serialize($row, $start, $end, $links, full: false);
            },
            $rows
        );
    }

    /**
     * Measured cost of what this trims, one-month window of several hundred
     * occurrences, roughly 800 bytes each before: `uid` was about a tenth of
     * each occurrence; a null field costs its key plus `:null,` on every row
     * it is absent from, and description alone is null on nearly all of them.
     *
     * @param array{tags:array<int,list<string>>,people:array<int,list<string>>,containers:array<int,list<array{eventId:int,title:string}>>} $links
     */
    private function serialize(array $row, \DateTimeImmutable $startUtc, \DateTimeImmutable $endUtc, array $links, bool $full = false): array
    {
        $out = $this->serializeFields($row, $startUtc, $endUtc, $links, $full);
        if ($full) {
            unset($out['hasReminders'], $out['hasDescription']); // the record carries the real things
            return $out;
        }
        // The list shape: what the grid draws. Everything the detail view,
        // the popover and the editor need beyond this rides the single-event
        // fetch on open (#15). Nulls and empty lists are omitted; a missing
        // key reads as null / [] on every client surface. The time is whole
        // where it is shown: start, end, allDay and the zone (tzid) on every
        // occurrence, so a change made from the grid can name the time it
        // showed (the page "1.5.7, Slice 1", (b), T1), and a timed context
        // moment (sunset, a tide) keeps its own clock (docs/relationships.md).
        foreach (self::DETAIL_ONLY as $k) {
            unset($out[$k]);
        }
        return array_filter($out, static fn($v): bool => $v !== null && $v !== []);
    }

    /**
     * Fields only the single-event record carries. Measured per occurrence
     * before removal: uid 76, reminders 43, createdAt 39, updatedAt 39,
     * rrule 35, reminderSource 26, description 21 — a third of the row, none
     * of it read by anything that draws a grid. The zone (28) went back on in
     * 1.5.7: it is part of the time the grid shows. Free or busy (#303) is
     * the record's: the grid draws nothing of it.
     */
    private const DETAIL_ONLY = ['uid', 'createdAt', 'updatedAt', 'reminders', 'reminderSource', 'rrule', 'description', 'geocodedAt', 'locationSource', 'locationProvider', 'locationPlacedAt', 'showAs'];

    /**
     * Beyond bytes, the list shape skips work: effective reminders need the
     * calendar's defaults and the user's globals per row, and an override's
     * rrule is a lookup of its parent per row — an N+1 the window used to pay
     * for a field nothing on the window read.
     *
     * @param array{tags:array<int,list<string>>,people:array<int,list<string>>,containers:array<int,list<array{eventId:int,title:string}>>} $links
     */
    private function serializeFields(array $row, \DateTimeImmutable $startUtc, \DateTimeImmutable $endUtc, array $links, bool $full): array
    {
        $id = (int) $row['id'];
        $tzid = (string) $row['tzid'];
        // A floating row's instants are already on the viewer's clock, and say so.
        $floating = Floating::is($row);
        $tz = $floating ? $this->viewerZone((int) $row['user_id']) : Time::zone($tzid);
        $style = null;
        if (!empty($row['style_json'])) {
            $style = is_array($row['style_json']) ? $row['style_json'] : json_decode((string) $row['style_json'], true);
        }
        $createdAt = Time::fromDb((string) $row['created_at']);
        // Effective reminders are computed for both shapes: the list needs
        // only the bit (hasReminders, so the popover can reserve the row
        // before the record arrives) and the inputs are cached per calendar
        // and per user, so the per-row cost is the pure merge.
        $calMeta = $this->calendarMeta((int) $row['calendar_id']);
        $globals = $this->reminderDefaultsForUser((int) $row['user_id']);
        [$reminders, $reminderSource] = Reminders::effective(
            Reminders::decode($row['reminders_json'] ?? null),
            $calMeta['reminderDefaults'] ?? null,
            $globals['timed'],
            $globals['allDay'],
            (int) $row['all_day'] === 1,
            $calMeta['role'] ?? 'mine'
        );
        $rrule = null;
        if ($full) {
            // Overrides carry no rrule of their own; surface the parent's so
            // clients can always describe the cadence, not just "repeats".
            // A lookup per override row, which is why it is record-only.
            $rrule = !empty($row['rrule'])
                ? self::shownRrule($row)
                : (!empty($row['recurrence_parent_id']) ? $this->parentRrule((int) $row['recurrence_parent_id']) : null);
        }
        return [
            'instanceId' => Recurrence::instanceId($id, $startUtc),
            'eventId' => $id,
            'calendarId' => (int) $row['calendar_id'],
            'uid' => (string) $row['uid'],
            'title' => (string) $row['title'],
            'description' => $row['description'] !== null ? (string) $row['description'] : null,
            'location' => $row['location'] !== null ? (string) $row['location'] : null,
            // Null when the event shows a place, else why not
            // (LocationText::shownNoPlace): every surface decides its pin
            // row, Directions and map by it. A pin a person placed always shows.
            'noPlace' => LocationText::shownNoPlace(
                $row['location'] !== null ? (string) $row['location'] : null,
                isset($row['location_lat'], $row['location_lng']),
                isset($row['location_source']) ? (string) $row['location_source'] : null
            ),
            'locationLat' => isset($row['location_lat']) ? (float) $row['location_lat'] : null,
            'locationLng' => isset($row['location_lng']) ? (float) $row['location_lng'] : null,
            // When the sweep last tried to place this address. Set with no
            // coordinates means "tried and could not", which the detail view
            // says out loud instead of showing an address with no map.
            'geocodedAt' => !empty($row['geocoded_at']) ? Time::iso(Time::fromDb((string) $row['geocoded_at'])) : null,
            // Where the coordinates came from (migration 048): picked, lookup
            // or source, and the geocoder; null when unknown.
            'locationSource' => isset($row['location_source']) ? (string) $row['location_source'] : null,
            'locationProvider' => isset($row['location_provider']) ? (string) $row['location_provider'] : null,
            'locationPlacedAt' => !empty($row['location_placed_at']) ? Time::iso(Time::fromDb((string) $row['location_placed_at'])) : null,
            'url' => $row['url'] !== null ? (string) $row['url'] : null,
            // All-day events are calendar dates, not instants: serialize the
            // date (Time::dayOf) at a fixed +00:00 midnight so clients can
            // read the date portion literally and never shift it across zones.
            'start' => (int) $row['all_day'] === 1
                ? Time::dayOf($startUtc, true, null) . 'T00:00:00+00:00'
                : Time::iso($startUtc->setTimezone($tz)),
            'end' => (int) $row['all_day'] === 1
                ? Time::dayOf($endUtc, true, null) . 'T00:00:00+00:00'
                : Time::iso($endUtc->setTimezone($tz)),
            'allDay' => (int) $row['all_day'] === 1,
            'tzid' => $tzid,
            // Its clock time holds in any zone (#167); sent only when so.
            'floating' => $floating ? true : null,
            'recurring' => !empty($row['rrule']) || !empty($row['recurrence_parent_id']),
            // A date of a series edited on its own (its own event); sent
            // only when so, like hasReminders, as lists drop nulls.
            'isException' => !empty($row['recurrence_parent_id']) ? true : null,
            // An edited day's own fields (migration 063), in OwnFields::FIELDS order.
            'ownFields' => !empty($row['recurrence_parent_id']) ? OwnFieldsList::stored($row) : null,
            // Its series, for the editor's "Edited day of <title>" and for
            // "Use series value" sent to the master by the day's key:
            // seriesKey is the key (RECURRENCE-ID) as an instant in UTC, or
            // for an all-day series its date.
            'seriesId' => !empty($row['recurrence_parent_id']) ? (int) $row['recurrence_parent_id'] : null,
            'seriesTitle' => !empty($row['recurrence_parent_id']) ? $this->parentTitle((int) $row['recurrence_parent_id']) : null,
            'seriesKey' => !empty($row['recurrence_parent_id']) && !empty($row['recurrence_instance_utc'])
                ? ($this->parentAllDay((int) $row['recurrence_parent_id'])
                    ? Time::dayOf(Time::fromDb((string) $row['recurrence_instance_utc']), true, null)
                    : ($floating
                        ? Floating::shown(Time::fromDb((string) $row['recurrence_instance_utc']), Time::zone($tzid), $tz)
                        : Time::fromDb((string) $row['recurrence_instance_utc']))->format('Y-m-d\TH:i:s\Z'))
                : null,
            'rrule' => $rrule,
            'source' => (string) $row['source'],
            'attendance' => (string) $row['attendance'],
            'status' => (string) $row['status'],
            // Whether it takes up time (#303): 'busy' or 'free'.
            'showAs' => (string) $row['show_as'],
            'relationship' => self::relationship((string) $row['attendance'], (string) $row['status'], (string) ($calMeta['role'] ?? 'mine'), self::googleAnswer($row)),
            'icon' => isset($row['icon']) && $row['icon'] !== '' ? (string) $row['icon'] : null,
            'score' => isset($row['score']) && $row['score'] !== null ? (float) $row['score'] : null,
            // Thumbs (feed events): 'up' or 'down' once given, so the buttons show it (#107).
            'feedback' => $links['feedback'][$id] ?? null,
            'reminders' => $reminders,
            // List-shape bits, sent only when true (null is omitted): they let
            // the popover draw a correctly sized skeleton for the rows the
            // record will fill in, so a late description expands a reserved
            // space instead of pushing everything below it. ~18 bytes per
            // occurrence on average, the one payload cost of the polish pass.
            'hasReminders' => $reminders !== [] ? true : null,
            'hasDescription' => ($row['description'] !== null && $row['description'] !== '') ? true : null,
            'reminderSource' => $reminderSource,
            'tags' => $links['tags'][$id] ?? [],
            'people' => $links['people'][$id] ?? [],
            'isContainer' => (int) ($row['is_container'] ?? 0) === 1,
            // Invitations (from mail or a Google guest list) and bookings read
            // from mail: what they are, and whether an answer can go (Rsvp).
            'invite' => self::invite($row),
            'containers' => $links['containers'][$id] ?? [],
            // The same event on other calendars (#9): the client shows one.
            // Linked by series, so a moved occurrence carries its series' copies.
            'dupes' => $links['dupes'][self::seriesId($row)] ?? [],
            // Which copy of a linked group shows, by the one order
            // (Duplicates::order): the app draws the highest among the copies
            // it shows. Sent only with dupes.
            'dupOrder' => isset($links['dupes'][self::seriesId($row)])
                ? Duplicates::order($row, $calMeta ?? [], $this->dupPrefs((int) $row['user_id'])) : null,
            'styleJson' => $style ?: null,
            'createdAt' => Time::iso($createdAt),
            'updatedAt' => Time::iso(Time::fromDb((string) $row['updated_at'])),
            'isNew' => $this->isNew($row, $createdAt),
        ];
    }

    /** My answer to a Google-synced invitation on this row, or null for anything else. */
    public static function googleAnswer(array $row): ?string
    {
        if (!isset($row['invite_json']) || $row['invite_json'] === null) {
            return null;
        }
        $invite = is_array($row['invite_json']) ? $row['invite_json'] : json_decode((string) $row['invite_json'], true);
        if (!is_array($invite) || ($invite['via'] ?? 'mail') !== 'google' || strtoupper((string) ($invite['method'] ?? '')) !== 'REQUEST') {
            return null;
        }
        return strtoupper((string) ($invite['myPartstat'] ?? 'NEEDS-ACTION'));
    }

    private static function invite(array $row): ?array
    {
        if (!isset($row['invite_json']) || $row['invite_json'] === null) {
            return null;
        }
        $invite = is_array($row['invite_json']) ? $row['invite_json'] : json_decode((string) $row['invite_json'], true);
        return is_array($invite) ? Rsvp::describe($invite, config()) : null;
    }

    /**
     * "New" means it recently ARRIVED on your calendar without you putting it
     * there: a feed poll, mail ingest, an agent writing through the API, an
     * import. Your own creations (web, quick add, your phone via CalDAV) are
     * never new — you were there. The check is source-based (created_via,
     * stamped at insert) so nothing an event does later can change it; the
     * old formula compared created_at against the CURRENT calendar's
     * initial-load window, which meant moving an event out of a young
     * calendar stripped its bulk suppression and resurrected the pill.
     */
    private function isNew(array $row, \DateTimeImmutable $createdAt): bool
    {
        return self::isNewFor(
            (string) ($row['created_via'] ?? 'web'),
            $createdAt,
            $this->calendarCreatedAt((int) $row['calendar_id']),
            Time::nowUtc()
        );
    }

    /** Pure form of the "new" rule, unit-tested in server/tests/run.php. */
    public static function isNewFor(string $via, \DateTimeImmutable $createdAt, ?\DateTimeImmutable $calCreated, \DateTimeImmutable $now): bool
    {
        // Only automated arrivals qualify.
        if ($via !== 'feed' && $via !== 'api' && $via !== 'import' && !str_starts_with($via, 'mail:') && !str_starts_with($via, 'plugin:')) {
            return false;
        }
        if ($createdAt <= $now->sub(new \DateInterval('PT' . self::NEW_WINDOW_HOURS . 'H'))) {
            return false;
        }
        // Bulk population is never "new": a feed's first poll and a Takeout
        // import both create thousands of rows at once, and marking them all
        // new makes the badge meaningless. Anything written within the
        // calendar's own first minutes is part of that initial load.
        return $calCreated === null || $createdAt > $calCreated->add(new \DateInterval('PT5M'));
    }

    // ---- Helpers ------------------------------------------------------

    /**
     * Apply an event's people patch, if the payload carries one at all.
     *
     * `personIds` is the authoritative, id-keyed form and is what the editor
     * sends. `personNames` upserts by name and stays for the callers with
     * nobody to prompt: ICS import, mail ingest, quick-add's own create, API
     * clients. When both arrive they union, so a client may pass known ids
     * alongside a genuinely new name.
     *
     * Why ids matter: a name-keyed save cannot tell "this is a new person"
     * from "my copy of this person's name is out of date". Rename someone in
     * the People manager, then save an event the client still believes is
     * linked to the old name, and the old name comes back as a second,
     * freshly created person while the real link is dropped.
     */
    private function applyPeoplePatch(int $userId, int $eventId, array $in): void
    {
        $hasIds = array_key_exists('personIds', $in) && is_array($in['personIds']);
        $hasNames = array_key_exists('personNames', $in) && is_array($in['personNames']);
        if (!$hasIds && !$hasNames) {
            return;
        }
        $ids = $hasIds ? $this->labels->ownedPersonIds($userId, $in['personIds']) : [];
        if ($hasNames) {
            $ids = array_merge($ids, $this->labels->personIds($userId, $in['personNames']));
        }
        $this->labels->replaceEventPeople($eventId, array_values(array_unique($ids)));
    }

    /** Map API patch fields onto event columns; only returns changed columns. */
    private function columnPatch(array $current, array $in, ?string $fallbackInstance = null, bool $forOverride = false): array
    {
        $fields = [];
        $tzid = isset($in['tzid']) ? Time::normalizeTzid((string) $in['tzid']) : (string) $current['tzid'];
        if (isset($in['tzid'])) {
            $fields['tzid'] = $tzid;
        }
        $allDay = array_key_exists('allDay', $in)
            ? filter_var($in['allDay'], FILTER_VALIDATE_BOOL)
            : (int) $current['all_day'] === 1;
        if (array_key_exists('allDay', $in)) {
            $fields['all_day'] = $allDay ? 1 : 0;
        }
        // An all-day event stored as UTC dates (imports, Google, CalDAV) that
        // becomes timed with no zone given takes the owner's Home zone: kept
        // at UTC, a repeating 9:00 moved an hour at every DST change (audit, 0.9.14).
        if (!isset($in['tzid']) && !$allDay && (int) $current['all_day'] === 1 && Time::normalizeTzid($tzid) === 'UTC') {
            $home = $this->userTzid((int) $current['user_id']);
            if ($home !== 'UTC') {
                $tzid = $home;
                $fields['tzid'] = $home;
            }
        }

        // All-day events are dates, stored one way (0.9.16): UTC midnights,
        // tzid UTC. The zone the stored boundaries are dated in is kept for
        // the conversion: the event's own zone for a timed event becoming
        // all-day.
        $floorTz = Time::zone($tzid);
        if ($allDay) {
            if (Time::normalizeTzid((string) $current['tzid']) !== 'UTC' || isset($in['tzid'])) {
                $fields['tzid'] = 'UTC';
            }
            $tzid = 'UTC';
        }

        // A change of kind is a change of both boundaries, sent or not: an
        // all-day setting sent alone makes the dates of the times it had.
        $kindChanges = $allDay !== ((int) $current['all_day'] === 1);
        if (isset($in['start']) || isset($in['end']) || $kindChanges) {
            $curStart = Time::fromDb((string) $current['start_utc']);
            $curEnd = Time::fromDb((string) $current['end_utc']);
            if ($allDay) {
                // A SENT boundary is a date and is read literally
                // (Time::parseAllDay). A boundary that was not sent is the
                // stored instant's date in the zone it was stored in: that is
                // what turns a timed event into an all-day one.
                $asDate = static fn(\DateTimeImmutable $t): \DateTimeImmutable => new \DateTimeImmutable(Time::dayOf($t, false, $floorTz), Time::utc());
                $newStart = isset($in['start'])
                    ? self::allDayBoundary((string) $in['start'], 'UTC')
                    : $asDate($curStart);
                $newEnd = isset($in['end'])
                    ? self::allDayBoundary((string) $in['end'], 'UTC')
                    : $asDate($curEnd);
                if ($newEnd <= $newStart) {
                    $newEnd = self::nextMidnight($newStart, 'UTC');
                }
            } else {
                $newStart = isset($in['start']) ? Time::parseIso((string) $in['start'], $tzid) : $curStart;
                $newEnd = isset($in['end']) ? Time::parseIso((string) $in['end'], $tzid) : $curEnd;
            }
            // Equal is allowed: a moment with no length (a task's due time,
            // an iCal DTEND equal to DTSTART) moves as one.
            if ($newEnd < $newStart) {
                throw HttpError::badRequest('end must not be before start');
            }
            $fields['start_utc'] = Time::toDb($newStart);
            $fields['end_utc'] = Time::toDb($newEnd);
        }

        foreach (['title' => 'title', 'description' => 'description', 'location' => 'location', 'url' => 'url'] as $key => $col) {
            if (array_key_exists($key, $in)) {
                $value = $in[$key];
                $fields[$col] = $value === null ? null : (string) $value;
                if ($col === 'title') {
                    $fields[$col] = mb_substr(trim((string) $value), 0, 500);
                }
                if ($col === 'location' && $fields[$col] !== null) {
                    $fields[$col] = mb_substr($fields[$col], 0, 500);
                }
                // A new address is looked up afresh (the sweep skips one it
                // tried in the last month), as a feed's is.
                if ($col === 'location' && $fields[$col] !== ($current['location'] ?? null)) {
                    $fields['geocoded_at'] = null;
                }
                if ($col === 'description' && $fields[$col] !== null) {
                    $fields[$col] = Sanitize::description(Ics::clip($fields[$col], Limits::get('DESCRIPTION_CHARS')));
                }
                if ($col === 'url' && $fields[$col] !== null) {
                    $fields[$col] = self::cleanUrl($fields[$col]);
                }
            }
        }
        foreach (['locationLat' => 'location_lat', 'locationLng' => 'location_lng'] as $key => $col) {
            if (array_key_exists($key, $in)) {
                try {
                    $fields[$col] = $key === 'locationLat'
                        ? Coordinates::latitude($in[$key])
                        : Coordinates::longitude($in[$key]);
                } catch (\InvalidArgumentException $e) {
                    throw HttpError::badRequest($key . ' ' . preg_replace('/^(latitude|longitude) /', '', $e->getMessage()));
                }
            }
        }
        // Provenance changes only when the coordinates do: the editor sends an
        // event's coordinates back with every save, and a title edit mustn't
        // turn a looked-up place into a picked one or restamp its time.
        // A place's text and the coordinates picked for it are one value: a
        // new text sent without coordinates leaves none (the sweep may look
        // the new text up), for a single event, a day and a series alike.
        if (array_key_exists('location', $fields) && (string) $fields['location'] !== (string) ($current['location'] ?? '')
            && !array_key_exists('locationLat', $in) && !array_key_exists('locationLng', $in)
            && (($current['location_lat'] ?? null) !== null || ($current['location_lng'] ?? null) !== null)) {
            $fields += ['location_lat' => null, 'location_lng' => null] + self::locationProvenance($in, false);
        }
        if (array_key_exists('locationLat', $in) || array_key_exists('locationLng', $in)) {
            $newLat = array_key_exists('location_lat', $fields) ? $fields['location_lat'] : ($current['location_lat'] ?? null);
            $newLng = array_key_exists('location_lng', $fields) ? $fields['location_lng'] : ($current['location_lng'] ?? null);
            $same = static fn($a, $b): bool => $a === null || $b === null ? $a === $b : abs((float) $a - (float) $b) < 1e-9;
            if (!$same($newLat, $current['location_lat'] ?? null) || !$same($newLng, $current['location_lng'] ?? null)) {
                $fields += self::locationProvenance($in, $newLat !== null && $newLng !== null);
            }
        }
        if (array_key_exists('status', $in) && $in['status'] !== null) {
            $fields['status'] = $this->statusOrDefault($in['status']);
        }
        if (array_key_exists('showAs', $in) && $in['showAs'] !== null) {
            $fields['show_as'] = self::showAs($in['showAs']);
        }
        if (array_key_exists('calendarId', $in)) {
            $fields['calendar_id'] = (int) $in['calendarId'];
        }
        if (array_key_exists('rrule', $in) && !$forOverride) {
            $fields['rrule'] = ($in['rrule'] === null || $in['rrule'] === '') ? null : (string) $in['rrule'];
        }
        // A series' flag, which no edited day owns (Model::SERIES_COLUMNS).
        $fields += $forOverride ? [] : self::floatingColumn($current, $in, $allDay);
        if (array_key_exists('isContainer', $in) && !$forOverride) {
            // patch() refuses what this leaves against the trip rules (Trips::assertRules).
            $fields['is_container'] = filter_var($in['isContainer'], FILTER_VALIDATE_BOOL) ? 1 : 0;
        }
        if (array_key_exists('reminders', $in)) {
            $fields['reminders_json'] = self::encodeReminders(Reminders::validateEventReminders($in['reminders']));
        }
        // A rule written, or a series changing kind, is in the series' own
        // form (Recurrence::inForm): a timed UNTIL becoming all-day is read
        // in the zone it was written in.
        $rule = array_key_exists('rrule', $fields) ? $fields['rrule'] : ($current['rrule'] ?? null);
        if (!$forOverride && $rule !== null && $rule !== '' && (array_key_exists('rrule', $fields) || isset($fields['all_day']))) {
            $inForm = Recurrence::inForm((string) $rule, $allDay, $allDay ? (string) $current['tzid'] : $tzid);
            if (array_key_exists('rrule', $fields) || $inForm !== (string) $current['rrule']) {
                $fields['rrule'] = $inForm;
            }
        }
        return $fields;
    }

    /**
     * The columns a write stamps from the clock, never from what was asked or what a row held: columnPatch's
     * stamps all come from here. A series plan's hash leaves them out of the change it covers (Series\Model::hash),
     * so a preview and its commit a second apart have one hash, and the commit writes them with its own time.
     */
    public const CLOCK_STAMPED = ['location_placed_at'];

    /** Where an event's coordinates came from (migration 048). */
    public const LOCATION_SOURCES = ['picked', 'lookup', 'supplied'];

    /**
     * Provenance columns for coordinates being set or cleared. Without
     * coordinates, all three clear. With them: locationSource from the input
     * ('picked' when absent: coordinates sent with an event are a person's or
     * client's choice; null when given as null, for a copy of coordinates of
     * unknown origin), locationProvider when it's a plain provider name, and
     * the time. Pure but for the time, which is stamped from the clock
     * (CLOCK_STAMPED).
     *
     * @return array{location_source:?string,location_provider:?string,location_placed_at:?string}
     */
    public static function locationProvenance(array $in, bool $hasCoords): array
    {
        if (!$hasCoords) {
            return ['location_source' => null, 'location_provider' => null, 'location_placed_at' => null];
        }
        $source = array_key_exists('locationSource', $in)
            ? (in_array($in['locationSource'], self::LOCATION_SOURCES, true) ? $in['locationSource'] : ($in['locationSource'] === null ? null : 'picked'))
            : 'picked';
        $provider = $in['locationProvider'] ?? null;
        $provider = is_string($provider) && preg_match('/^[a-z0-9][a-z0-9.-]{0,31}$/', $provider) === 1 ? $provider : null;
        return ['location_source' => $source, 'location_provider' => $provider] + array_fill_keys(self::CLOCK_STAMPED, Time::nowDb());
    }

    /** Optional locationLat/locationLng on create: number or null. */
    private static function coordOrNull(array $in, string $key): ?float
    {
        if (!array_key_exists($key, $in) || $in[$key] === null) {
            return null;
        }
        try {
            return $key === 'locationLat'
                ? Coordinates::latitude($in[$key])
                : Coordinates::longitude($in[$key]);
        } catch (\InvalidArgumentException $e) {
            throw HttpError::badRequest($key . ' ' . preg_replace('/^(latitude|longitude) /', '', $e->getMessage()));
        }
    }

    /** null (inherit) stays NULL; [] and lists persist as JSON. */
    private static function encodeReminders(?array $reminders): ?string
    {
        return $reminders === null ? null : json_encode($reminders);
    }

    /** @return array{0:string,1:string} start/end as UTC db strings */
    private function parseTimes(array $in, bool $allDay, string $tzid, ?array $current): array
    {
        if (!isset($in['start'])) {
            throw HttpError::badRequest('start is required');
        }
        if ($allDay) {
            // Dates, not instants: see Time::parseAllDay.
            $start = self::allDayBoundary((string) $in['start'], $tzid);
            $end = isset($in['end']) ? self::allDayBoundary((string) $in['end'], $tzid) : null;
            if ($end === null || $end <= $start) {
                $end = self::nextMidnight($start, $tzid);
            }
        } else {
            $start = Time::parseIso((string) $in['start'], $tzid);
            $end = isset($in['end']) ? Time::parseIso((string) $in['end'], $tzid) : $start->add(new \DateInterval('PT1H'));
        }
        if ($end <= $start) {
            throw HttpError::badRequest('end must be after start');
        }
        return [Time::toDb($start), Time::toDb($end)];
    }

    /** An all-day boundary from a request, as a 400 rather than a 500 when malformed. */
    private static function allDayBoundary(string $iso, string $tzid): \DateTimeImmutable
    {
        try {
            return Time::parseAllDay($iso, $tzid);
        } catch (\InvalidArgumentException $e) {
            throw HttpError::badRequest($e->getMessage());
        }
    }

    /** The midnight after this one in the event's zone (not +24h: DST days are 23 or 25 hours). */
    private static function nextMidnight(\DateTimeImmutable $utc, string $tzid): \DateTimeImmutable
    {
        return $utc->setTimezone(Time::zone($tzid))->modify('+1 day')->setTime(0, 0)->setTimezone(Time::utc());
    }

    /**
     * The key an instanceStart names under $series, read alone (no check
     * that it is an occurrence): what requireInstance checks, and what a
     * writer of a link names the day by. An all-day occurrence is named by
     * its date. Its serialized start is "<date>T00:00:00+00:00", which as an
     * INSTANT is only the occurrence for a series stored in UTC; for a
     * series in any other zone it named no occurrence at all.
     *
     * @throws \InvalidArgumentException
     */
    private static function instanceKey(string $raw, array $series): string
    {
        return Time::toDb((int) ($series['all_day'] ?? 0) === 1
            ? self::allDayBoundary($raw, (string) $series['tzid'])
            : Time::parseIso($raw, (string) $series['tzid']));
    }

    private function requireInstance(array $in, array $master): string
    {
        $raw = $in['instanceStart'] ?? null;
        if ($raw === null || $raw === '') {
            throw HttpError::badRequest('instanceStart is required for this scope');
        }
        try {
            $key = self::instanceKey((string) $raw, $master);
        } catch (\InvalidArgumentException $e) {
            throw HttpError::badRequest($e->getMessage(), 'invalid_recurrence_instance');
        }
        $instance = Time::fromDb($key);

        // Preserve legitimate detached instances created before this policy
        // (including provider exceptions whose master rule later changed),
        // but never create a new arbitrary child from an unproven timestamp.
        if ($this->db->scalar(
            'SELECT id FROM events WHERE recurrence_parent_id = ? AND recurrence_instance_utc = ? AND deleted_at IS NULL LIMIT 1',
            [(int) $master['id'], $key]
        ) !== null) {
            return $key;
        }

        $horizon = Limits::get('RECURRENCE_MUTATION_HORIZON_DAYS');
        $now = Time::nowUtc();
        if ($instance < $now->sub(new \DateInterval('P' . $horizon . 'D'))
            || $instance > $now->add(new \DateInterval('P' . $horizon . 'D'))
        ) {
            throw new HttpError(
                'invalid_recurrence_instance',
                'That occurrence is outside the supported editing horizon.',
                422
            );
        }
        if (empty($master['rrule'])) {
            throw new HttpError('invalid_recurrence_instance', 'That time is not one of the days of this repeating event.', 422);
        }
        Recurrence::validateRrule((string) $master['rrule']);
        // An occurrence is a key the series' own expansion yields, from its
        // stored start with its own clock (series-model.md, Correspondence
        // by Member: one source for days and instants), the same reading the
        // model maps keys with. A skipped day is no occurrence to act on.
        // An all-day occurrence is its date, whatever zone its row names.
        $calc = \BetterCal\Domain\Series\Calc::fromRow($master);
        $allDay = (int) ($master['all_day'] ?? 0) === 1;
        $dn = $allDay ? \BetterCal\Domain\Series\Cal::dnOf($instance->setTimezone(Time::zone((string) $master['tzid']))) : $calc->dnOf($key);
        // A walk that can't be completed reads as a rule the expander can't
        // read, whose occurrences can't be named (Series\WalkIncomplete).
        try {
            $on = $calc->expandable() ? $calc->keysOn($dn) : [];
        } catch (\BetterCal\Domain\Series\WalkIncomplete) {
            $on = [];
        }
        if (($allDay ? $on !== [] : in_array($key, $on, true)) && !in_array($key, $this->decodeExdates($master), true)) {
            return $key;
        }
        throw new HttpError('invalid_recurrence_instance', 'That time is not one of the days of this repeating event.', 422);
    }

    private function copyForChild(array $master): array
    {
        $copy = $master;
        unset($copy['id']);
        $copy['created_at'] = Time::nowDb();
        $copy['updated_at'] = Time::nowDb();
        $copy['deleted_at'] = null;
        // A row made from another starts with no link of its own: each
        // writer that makes an event out of another sets it (cameFrom), and
        // a day row or a series' own row is not one.
        return self::cameFrom($copy, null, null, null);
    }

    /** How an event can come from another (cameFrom), each by its one writer. */
    public const CAME_FROM_HOWS = [
        'moved',     // a day moved to another calendar (detachToCalendar)
        'kept',      // a day a change to all events keeps as an event of its own (SeriesPlans)
        'split',     // the later part of "this and following" (SeriesPlans::splitWriter)
        'copy',      // a copy on another calendar (copyTo)
        'duplicate', // a copy on the same calendar (copyTo)
    ];

    /**
     * $row with where it came from: the source's uid, the day's key where it
     * was one day of the source (else null), and how (CAME_FROM_HOWS). The
     * one function every writer of the link goes through; all null clears
     * it (copyForChild).
     */
    private static function cameFrom(array $row, ?string $uid, ?string $key, ?string $how): array
    {
        if ($how !== null && ($uid === null || !in_array($how, self::CAME_FROM_HOWS, true))) {
            throw new \LogicException('cameFrom: a link needs a source uid and a known how');
        }
        $row['came_from_uid'] = $how === null ? null : $uid;
        $row['came_from_key'] = $how === null ? null : $key;
        $row['came_from_how'] = $how;
        return $row;
    }

    private function decodeExdates(array $row): array
    {
        try {
            return Recurrence::decodeExdates($row['exdates_json'] ?? null);
        } catch (\InvalidArgumentException $e) {
            throw HttpError::conflict('recurrence_exception_limit', $e->getMessage());
        }
    }

    /** Add one skipped occurrence without allowing a series over its durable limit. */
    private function withExdate(array $row, string $instanceUtc): array
    {
        $exdates = $this->decodeExdates($row);
        if (!in_array($instanceUtc, $exdates, true)) {
            $exdates[] = $instanceUtc;
        }
        try {
            return Recurrence::validateExdates($exdates);
        } catch (\InvalidArgumentException $e) {
            throw HttpError::conflict('recurrence_exception_limit', $e->getMessage());
        }
    }

    /** Only bounded absolute web URLs are stored as event source links. */
    private static function cleanUrl(string $url): ?string
    {
        return Ics::webUrl($url);
    }

    /** Whether an event takes up time, as a request says it: 'busy' or 'free', nothing else. */
    private static function showAs(mixed $value): string
    {
        if ($value !== 'busy' && $value !== 'free') {
            throw HttpError::badRequest("showAs must be 'busy' or 'free'", 'invalid_show_as');
        }
        return $value;
    }

    private function statusOrDefault(mixed $status): string
    {
        $status = strtolower((string) ($status ?? 'confirmed'));
        return in_array($status, ['confirmed', 'tentative', 'cancelled'], true) ? $status : 'confirmed';
    }
}
