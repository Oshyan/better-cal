<?php

declare(strict_types=1);

namespace BetterCal\Domain;

use BetterCal\Http\HttpError;
use BetterCal\Infra\Db;
use BetterCal\Support\Time;

/**
 * User settings stored in users.settings_json. The server stores and
 * validates; enforcement is client-side except nlParseMode, which QuickAdd
 * reads to decide whether the LLM parse runs (see QuickAdd::useLlm).
 * Reads always return the stored values merged over DEFAULTS.
 */
final class Settings
{
    /** The owner's Home zone as set, or null when none has been (a new account before its first sign-in). */
    public static function homeTzid(Db $db, int $userId): ?string
    {
        // A display hint (which clock a date is written on): it never fails
        // the write it's part of, such as an activity line.
        try {
            $raw = $db->scalar('SELECT settings_json FROM users WHERE id = ?', [$userId]);
        } catch (\PDOException) {
            return null;
        }
        $settings = is_string($raw) ? json_decode($raw, true) : null;
        $tz = is_array($settings) && is_string($settings['tz'] ?? null) ? trim($settings['tz']) : '';
        return $tz !== '' ? Time::normalizeTzid($tz) : null;
    }

    /**
     * The owner's local clock, for a plugin's times that come with no offset:
     * the Home zone when one is set; otherwise the zone most of the owner's
     * own events are written in; UTC when there is neither. A plugin's sync
     * (PluginHost::timezone) and a move or undo on a plugin calendar
     * (Events::pluginReschedule, Undo::undoPluginEdit) all read it here, so
     * the same offset-less time lands on the same instant whichever wrote it.
     */
    public static function localZone(Db $db, int $userId): \DateTimeZone
    {
        $tz = self::homeTzid($db, $userId);
        if ($tz === null) {
            // The client knows its zone from the browser and may never have
            // told the server; the events do know. UTC doesn't vote: a Takeout
            // import writes thousands of rows as UTC, which means "unknown",
            // not "this user lives in Greenwich". Plugin calendars don't vote
            // either: machines write them, in UTC, and would outvote the user.
            try {
                $voted = $db->scalar(
                    "SELECT e.tzid FROM events e JOIN calendars c ON c.id = e.calendar_id
                     WHERE e.user_id = ? AND e.deleted_at IS NULL AND e.tzid <> '' AND e.tzid <> 'UTC'
                       AND c.kind <> 'plugin'
                     GROUP BY e.tzid ORDER BY COUNT(*) DESC LIMIT 1",
                    [$userId]
                );
            } catch (\PDOException) {
                $voted = null;
            }
            $tz = is_string($voted) && $voted !== '' ? $voted : null;
        }
        // Last resort UTC, as for events: the server's own zone is wherever
        // the machine happens to be set.
        try {
            return new \DateTimeZone($tz ?? 'UTC');
        } catch (\Throwable) {
            return new \DateTimeZone('UTC');
        }
    }

    /**
     * The calendar new events go to when nothing says otherwise: the one
     * chosen in Settings. Set while there's a local calendar of the
     * person's own (setup sets it, deleting it moves it, migration 058 set
     * it for accounts from before); unset when only the one the app made
     * for invitations is left, so the next calendar made takes over. When
     * it's missing, or for the next one after a delete: the oldest local
     * calendar that shows, not the invitations one; failing that, the
     * oldest local. Never the list's order.
     */
    public static function defaultCalendarId(Db $db, int $userId): ?int
    {
        $raw = $db->scalar('SELECT settings_json FROM users WHERE id = ?', [$userId]);
        $settings = is_string($raw) ? json_decode($raw, true) : null;
        $chosen = is_array($settings) ? ($settings['defaultCalendarId'] ?? null) : null;
        if (is_numeric($chosen) && (int) $chosen > 0) {
            $owned = $db->scalar("SELECT id FROM calendars WHERE id = ? AND user_id = ? AND kind = 'local'", [(int) $chosen, $userId]);
            if ($owned !== null) {
                return (int) $owned;
            }
        }
        $oldest = $db->scalar(
            "SELECT id FROM calendars WHERE user_id = ? AND kind = 'local' ORDER BY (visible = 1 AND name <> ?) DESC, id LIMIT 1",
            [$userId, MailIngest::INVITE_CALENDAR]
        );
        return $oldest !== null ? (int) $oldest : null;
    }

    /** The default calendar as stored, checked against nothing (what a change to it finds, for undo). */
    public static function chosenDefaultCalendarId(Db $db, int $userId): ?int
    {
        $raw = $db->scalar('SELECT settings_json FROM users WHERE id = ?', [$userId]);
        $settings = is_string($raw) ? json_decode($raw, true) : null;
        $chosen = is_array($settings) ? ($settings['defaultCalendarId'] ?? null) : null;
        return is_numeric($chosen) && (int) $chosen > 0 ? (int) $chosen : null;
    }

    /** Whether undo of a change to a whole series on a Google calendar is on for this account (DEFAULTS google_series_undo). */
    public static function googleSeriesUndo(Db $db, int $userId): bool
    {
        $raw = $db->scalar('SELECT settings_json FROM users WHERE id = ?', [$userId]);
        $settings = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($settings) && ($settings['google_series_undo'] ?? false) === true;
    }

    /**
     * Whether a change to one Google event asks over a change made at Google since it was shown (DEFAULTS
     * google_conflict_choice): the stored value when there is one, else the default, so an account whose settings
     * lack the key reads on and only an explicit false reads off.
     */
    public static function googleConflictChoice(Db $db, int $userId): bool
    {
        $raw = $db->scalar('SELECT settings_json FROM users WHERE id = ?', [$userId]);
        $settings = is_string($raw) ? json_decode($raw, true) : null;
        return self::withDefaults(is_array($settings) ? $settings : [])['google_conflict_choice'] === true;
    }

    /** Store the default calendar (setup, a calendar made or deleted, migration 058). */
    public static function setDefaultCalendar(Db $db, int $userId, ?int $calendarId): void
    {
        self::put($db, $userId, ['defaultCalendarId' => $calendarId]);
    }

    /**
     * Put settings back as a change found them (undo): each [before, after]
     * whose value is still what the change set, so a choice made since
     * stays; a list by what the change added and removed.
     *
     * @param array<string,array{0:mixed,1:mixed}> $changes
     */
    public static function restore(Db $db, int $userId, array $changes): void
    {
        $raw = $db->scalar('SELECT settings_json FROM users WHERE id = ?' . $db->forUpdate(), [$userId]);
        $current = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $back = [];
        foreach ($changes as $key => $pair) {
            if (!is_array($pair) || !array_key_exists(1, $pair)) {
                continue;
            }
            [$before, $after] = $pair;
            $now = $current[$key] ?? null;
            // A list (approved senders): put back by difference, so another
            // change's entries since stay.
            $list = static fn($v) => $v === null || (is_array($v) && array_is_list($v));
            if (is_array($after) && array_is_list($after) && $list($before) && $list($now)) {
                [$before, $now] = [$before ?? [], $now ?? []];
                $added = array_filter($after, static fn($x) => !in_array($x, $before, true));
                $removed = array_filter($before, static fn($x) => !in_array($x, $after, true));
                $back[$key] = array_values(array_merge(array_filter($now, static fn($x) => !in_array($x, $added, true)), array_filter($removed, static fn($x) => !in_array($x, $now, true))));
            } elseif ($now == $after) {
                $back[$key] = $before;
            }
        }
        if ($back !== []) {
            self::put($db, $userId, $back);
        }
    }

    /**
     * Merge values into the stored settings, unchecked: for the app's own
     * changes (and undo putting them back), not a person's (patch()). Call
     * in the change's write (Undo::write), which holds the account's row.
     */
    public static function put(Db $db, int $userId, array $values): void
    {
        $raw = $db->scalar('SELECT settings_json FROM users WHERE id = ?' . $db->forUpdate(), [$userId]);
        $settings = is_string($raw) ? json_decode($raw, true) : null;
        $settings = array_merge(is_array($settings) ? $settings : [], array_intersect_key($values, self::DEFAULTS));
        $db->update('users', ['settings_json' => json_encode($settings)], 'id = ?', [$userId]);
    }

    public const DEFAULTS = [
        'defaultView' => 'month',
        'defaultViewId' => null, // a saved view that "Default view" (0) applies; null = the built-in reset
        'weekStart' => 'sun',
        'timeFormat' => '12',
        'defaultCalendarId' => null,
        // The same event on two calendars (#9): after the default calendar,
        // which copy shows, your own calendars here or Google's (Duplicates::order).
        'duplicateShows' => 'own',
        'theme' => 'system',
        'nlParseMode' => 'smart',
        // Reminder delivery channel: push | email | both | push-fallback
        // (push, with email only when no device looks reachable). Enforced
        // server-side by the reminder scan (Reminders::channelPlan).
        'notifyChannel' => 'push',
        // App release notices: all releases, only releases required by the
        // cumulative security floor, or no proactive notices. The instance
        // still keeps passive status for About and manual checks.
        'updateNotifications' => 'all',
        // Where reminder/test emails are sent; null = the account email
        // (which is also the SMTP sender mailbox and may not be read).
        'notifyEmail' => null,
        // The API token that set notifyEmail, or null when the owner set it
        // signed in. A token-set address is honoured only while that token is
        // valid (notifyDestination), so a revoked token's address stops getting
        // mail. Not settable directly; see patch().
        'notifyEmailToken' => null,
        // Overview layout for the month slot; null = unset (client applies
        // its device default: 3day on mobile, month on desktop).
        'overviewMode' => null,
        'folderVisibility' => [],
        // Sidebar list density: hide unchecked calendars/people from the list
        // itself. Purely a display preference; it never changes visibility.
        'sidebarActiveOnly' => false,
        // Desktop: tuck the sidebar away while an event's panel is open. The
        // switch has been in Settings since 0.5.5 but the server refused it.
        'panelTucksSidebar' => true,
        // Where month, 3-week and 2-week views put the day they go to (today,
        // a jump): with a row or two before it for context, or at the top
        // so the screen is what's ahead (#91).
        'gridAnchor' => 'context',
        // The sidebar's main calendar list: in your own order, or A to Z
        // (#187). Folders keep theirs on the folder.
        'sidebarAllSort' => 'manual',
        // Month view rows on a desktop: all one height, or each as tall as
        // its busiest day needs, up to the screen's height (#171).
        'monthRows' => 'fixed',
        // What the installed app's icon shows (#170): nothing, the Review
        // count, events today, or events still to come today.
        'appBadge' => 'none',
        // Accepting an emailed cancellation deletes the event (with Undo)
        // instead of keeping it struck through (#132).
        'removeAcceptedCancellations' => false,
        'mailEventMode' => 'approved',
        'mailApprovedSenders' => [],
        // Internal idempotency marker, never client-writable.
        'mailSenderMigrationDone' => false,
        'pluginHidden' => [],
        // The sidebar's groups in the order chosen: 'f' + folder id, 'all',
        // 'people', 'plugins'. Unlisted groups take their default place
        // (web/src/lib/sidebarorder.js).
        'sidebarOrder' => [],
        'tz' => null,
        // Where the owner's device last was (its IANA zone), reported by the
        // app at boot. Mail that names no place is read on this clock: an
        // email about "3 PM" arriving while travelling means 3 PM there.
        'hereTz' => null,
        // Global default reminders; effective-reminder resolution falls back
        // to these when neither the event nor its calendar overrides them.
        'reminderTimed' => [['minutes' => 10]],
        'reminderAllDay' => [['daysBefore' => 1, 'time' => '18:00']],
        // Home location: bias point for place search (nullable pair) plus a
        // display label for the Settings page.
        'homeLat' => null,
        'homeLng' => null,
        'homeLabel' => null,
        // MapTiler raster style for the event detail mini-map (used only when
        // BETTERCAL_MAPTILER_KEY is configured; OSM tiles otherwise).
        'mapStyle' => 'streets-v2',
        // Background address lookups for events that have already ended
        // (GeocodeSweep). Off: imported history is not worth a lookup each.
        'placePastEvents' => false,
        // First-run welcome (0.9.2, #79). Done unless an account starts
        // without it: seed.php creates new accounts with false, so existing
        // accounts never see it. welcomeSteps: the "where to start" items
        // taken so far.
        'welcomeDone' => true,
        'welcomeSteps' => [],
        // The worker turned off on purpose (Settings, System), as a database
        // time; null when it never was. It counts until the worker runs
        // again after it (Domain\WorkerWatch::state).
        'workerOffAt' => null,
        // Undo and redo of a change to a whole series on a Google calendar
        // (GoogleUndo::seriesUndoOff). An operator or test switch, never
        // client-writable and not in the Settings page: off in 1.5.5, and off
        // in the test suites and the edit harness too since #290; only that
        // undo's own tests turn it on.
        'google_series_undo' => false,
        // A change to one Google event read against what Google holds first,
        // asking only where the same field changed there (GoogleConflict;
        // docs/design/google-conflict-choice.md). On as 1.5.7 ships (the
        // owner's choice); an operator switch, never client-writable and not
        // in the Settings page, so an account can be turned off by storing
        // false. To be removed in a later release.
        'google_conflict_choice' => true,
    ];
    public const WELCOME_STEPS = ['subscribe', 'import', 'google', 'install', 'reminders', 'plugins'];
    // Every view the app has (web/src/app/actions.js VIEWS). It listed a
    // 'multiweek' that no longer exists and refused 3 weeks, 2 weeks and
    // Split as a default until 0.9.2.
    public const VIEWS = ['month', 'weeks3', 'weeks2', 'week', 'day', 'agenda', 'split'];
    private const MAP_STYLES = ['streets-v2', 'dataviz', 'outdoor-v2', 'bright-v2'];

    public function __construct(private readonly Db $db)
    {
    }

    /** @return array<string,mixed> stored settings merged over defaults */
    public function forUser(int $userId): array
    {
        $raw = $this->db->scalar('SELECT settings_json FROM users WHERE id = ?', [$userId]);
        $stored = is_string($raw) ? json_decode($raw, true) : $raw;
        return self::withDefaults(is_array($stored) ? $stored : []);
    }

    /**
     * Settings as the app shows and uses them (the settings endpoints and
     * /me send these): where new events go is the calendar it is now
     * (defaultCalendarId's own rule), not a stored id left by a calendar
     * gone since.
     */
    public function resolved(int $userId, array $settings): array
    {
        return ['defaultCalendarId' => self::defaultCalendarId($this->db, $userId)] + $settings;
    }

    /** Validate + merge the given keys into the stored settings; returns the merged result. */
    public function patch(int $userId, array $in, ?int $tokenId = null, ?string $sessionToken = null): array
    {
        if ($tokenId !== null && (array_key_exists('workerOffAt', $in) || ($in['updateNotifications'] ?? null) === 'off')) {
            throw HttpError::forbidden('session_required', 'Turning off security or worker notifications needs a signed-in browser.');
        }
        unset($in['notifyEmailToken']);
        $updates = self::validate($in);
        if (array_key_exists('notifyEmail', $updates)) {
            $updates['notifyEmailToken'] = $updates['notifyEmail'] !== null ? $tokenId : null;
        }
        if (array_key_exists('defaultCalendarId', $updates) && $updates['defaultCalendarId'] === null) {
            // There's always one while there's a calendar to have.
            throw HttpError::badRequest('defaultCalendarId must reference one of your local calendars');
        }
        if (isset($updates['defaultCalendarId'])) {
            $owned = $this->db->scalar(
                "SELECT id FROM calendars WHERE id = ? AND user_id = ? AND kind = 'local'",
                [$updates['defaultCalendarId'], $userId]
            );
            if ($owned === null) {
                throw HttpError::badRequest('defaultCalendarId must reference one of your local calendars');
            }
        }
        if (isset($updates['defaultViewId'])) {
            $owned = $this->db->scalar('SELECT id FROM saved_views WHERE id = ? AND user_id = ?', [$updates['defaultViewId'], $userId]);
            if ($owned === null) {
                throw HttpError::badRequest('defaultViewId must reference one of your saved views');
            }
        }
        return $this->db->tx(function () use ($userId, $updates, $tokenId, $sessionToken): array {
            RequestAuthority::credential($userId, $tokenId, $sessionToken)->assertValid($this->db);
            $raw = $this->db->scalar('SELECT settings_json FROM users WHERE id = ?', [$userId]);
            $stored = is_string($raw) ? json_decode($raw, true) : null;
            $merged = array_merge(is_array($stored) ? $stored : [], $updates);
            // Persist only known keys so stale/renamed keys never accumulate.
            $merged = array_intersect_key($merged, self::DEFAULTS);
            $this->db->update('users', ['settings_json' => json_encode($merged)], 'id = ?', [$userId]);
            // Which copy of a duplicate shows follows both (Duplicates::order,
            // served on each occurrence): open tabs fetch the window again.
            foreach (['duplicateShows', 'defaultCalendarId'] as $key) {
                if (array_key_exists($key, $updates) && $updates[$key] !== ($stored[$key] ?? null)) {
                    \BetterCal\Dav\ChangeLog::touchAccount($this->db, $userId);
                    break;
                }
            }
            if (array_key_exists('notifyEmail', $updates) && ($updates['notifyEmail'] ?? null) !== (($stored['notifyEmail'] ?? null))) {
                (new Undo($this->db))->record($userId, 'settings', $userId, 'update', null, null,
                    $updates['notifyEmail'] ? 'Reminder email now goes to ' . $updates['notifyEmail'] : 'Reminder email goes to the account address again');
            }
            return self::withDefaults($merged);
        });
    }

    // ---- Pure helpers (unit-tested, no DB) -----------------------------

    /** @return array<string,mixed> known keys only, defaults filled in */
    /**
     * The user's IANA timezone. The browser has always known it; nothing ever
     * told the SERVER, which left worker-side code (plugins especially) with
     * no way to build a correct local time. The client posts it at boot.
     */
    private static function tzid(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            throw HttpError::badRequest('tz must be an IANA timezone name');
        }
        try {
            new \DateTimeZone($value);
        } catch (\Throwable) {
            throw HttpError::badRequest('Unknown timezone: ' . $value);
        }
        return $value;
    }

    /** {pluginId: bool} — which plugins' overlay bands are hidden. */
    private static function pluginHidden(mixed $value): array
    {
        if (!is_array($value)) {
            throw HttpError::badRequest('pluginHidden must be an object');
        }
        $out = [];
        foreach ($value as $k => $v) {
            if (is_string($k) && preg_match('/^[a-z][a-z0-9-]{1,63}$/', $k) === 1) {
                $out[$k] = (bool) $v;
            }
        }
        return $out;
    }

    /** @return list<string> */
    private static function sidebarOrder(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > 500) {
            throw HttpError::badRequest('sidebarOrder must be a list of up to 500 group keys');
        }
        $out = [];
        foreach ($value as $key) {
            if (!is_string($key) || preg_match('/^(?:f[1-9]\d{0,9}|all|people|plugins)$/D', $key) !== 1) {
                throw HttpError::badRequest('sidebarOrder keys are f<folder id>, all, people or plugins');
            }
            if (!in_array($key, $out, true)) {
                $out[] = $key;
            }
        }
        return $out;
    }

    public static function withDefaults(array $stored): array
    {
        $out = self::DEFAULTS;
        foreach (self::DEFAULTS as $key => $default) {
            if (array_key_exists($key, $stored)) {
                $out[$key] = $stored[$key];
            }
        }
        return $out;
    }

    /**
     * Validate a settings patch. Unknown keys are rejected; known keys are
     * normalized (timeFormat accepts 12/24 as number or string). Ownership of
     * defaultCalendarId is checked separately in patch().
     *
     * @return array<string,mixed> normalized subset
     */
    public static function validate(array $in): array
    {
        $out = [];
        foreach ($in as $key => $value) {
            $out[$key] = match ($key) {
                'defaultView' => self::enum($key, $value, self::VIEWS),
                'weekStart' => self::enum($key, $value, ['mon', 'sun']),
                'timeFormat' => self::enum($key, is_scalar($value) ? (string) $value : $value, ['12', '24']),
                'theme' => self::enum($key, $value, ['system', 'light', 'dark']),
                'nlParseMode' => self::enum($key, $value, ['always', 'smart', 'never']),
                'notifyChannel' => self::enum($key, $value, ['push', 'email', 'both', 'push-fallback']),
                'updateNotifications' => self::enum($key, $value, ['all', 'security', 'off']),
                'notifyEmail' => self::email($key, $value),
                'overviewMode' => self::enum($key, $value, ['month', '3day']),
                'defaultCalendarId' => self::calendarId($value),
                'duplicateShows' => self::enum($key, $value, Duplicates::SHOWS),
                'defaultViewId' => self::positiveIntOrNull($key, $value),
                'folderVisibility' => self::folderVisibility($value),
                'sidebarActiveOnly' => self::bool($key, $value),
                'panelTucksSidebar' => self::bool($key, $value),
                'gridAnchor' => self::enum($key, $value, ['context', 'top']),
                'sidebarAllSort' => self::enum($key, $value, ['manual', 'az']),
                'monthRows' => self::enum($key, $value, ['fixed', 'fit']),
                'appBadge' => self::enum($key, $value, AppBadge::MODES),
                'removeAcceptedCancellations' => self::bool($key, $value),
                'mailEventMode' => self::enum($key, $value, ['any', 'approved', 'review']),
                'mailApprovedSenders' => MailPolicy::rules($value),
                'pluginHidden' => self::pluginHidden($value),
                'sidebarOrder' => self::sidebarOrder($value),
                'tz' => self::tzid($value),
                'hereTz' => self::tzid($value),
                'reminderTimed' => Reminders::validateTimedList($value),
                'reminderAllDay' => Reminders::validateAllDayList($value),
                'homeLat' => self::coordinate($key, $value, 90.0),
                'homeLng' => self::coordinate($key, $value, 180.0),
                'homeLabel' => self::label($key, $value),
                'mapStyle' => self::enum($key, $value, self::MAP_STYLES),
                'placePastEvents' => self::bool($key, $value),
                'welcomeDone' => self::bool($key, $value),
                'welcomeSteps' => self::welcomeSteps($value),
                'workerOffAt' => $value === null || (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value) === 1)
                    ? $value : throw HttpError::badRequest('workerOffAt must be null or a database time'),
                default => throw HttpError::badRequest("Unknown setting '$key'", 'unknown_setting'),
            };
        }
        return $out;
    }

    /**
     * Effective destination for reminder/test emails: the notifyEmail setting
     * when set, else the account email. $settings is a withDefaults() result.
     */
    public static function notifyDestination(array $settings, string $accountEmail, ?Db $db = null): string
    {
        $to = $settings['notifyEmail'] ?? null;
        if (!is_string($to) || $to === '') {
            return $accountEmail;
        }
        // Set with an API token: honoured only while that token is valid. With
        // no database to ask, the account address is the safe answer.
        if (!empty($settings['notifyEmailToken'])) {
            return $db !== null && ApiTokens::stillValid($db, (int) $settings['notifyEmailToken']) ? $to : $accountEmail;
        }
        return $to;
    }

    /** Nullable email address (notification destination); null or blank clears. */
    private static function email(string $key, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw HttpError::badRequest("$key must be an email address or null");
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (strlen($value) > 254 || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            throw HttpError::badRequest("$key must be a valid email address or null");
        }
        return $value;
    }

    /** Nullable coordinate bounded at +-$bound (90 for lat, 180 for lng). */
    private static function coordinate(string $key, mixed $value, float $bound): ?float
    {
        if ($value === null) {
            return null;
        }
        if (!is_numeric($value) || abs((float) $value) > $bound) {
            throw HttpError::badRequest("$key must be a number between -$bound and $bound, or null");
        }
        return (float) $value;
    }

    /** Nullable short display string (home location label). */
    private static function label(string $key, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw HttpError::badRequest("$key must be a string or null");
        }
        $value = trim($value);
        return $value === '' ? null : mb_substr($value, 0, 200);
    }

    /** @return list<string> */
    private static function welcomeSteps(mixed $value): array
    {
        if (!is_array($value)) {
            throw HttpError::badRequest('welcomeSteps must be a list');
        }
        $out = [];
        foreach ($value as $step) {
            if (!is_string($step) || !in_array($step, self::WELCOME_STEPS, true)) {
                throw HttpError::badRequest('welcomeSteps may only hold: ' . implode('|', self::WELCOME_STEPS));
            }
            $out[$step] = true;
        }
        return array_keys($out);
    }

    private static function bool(string $key, mixed $value): bool
    {
        if (!is_bool($value)) {
            throw HttpError::badRequest("$key must be true or false");
        }
        return $value;
    }

    private static function enum(string $key, mixed $value, array $allowed): string
    {
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw HttpError::badRequest("$key must be one of: " . implode('|', $allowed));
        }
        return $value;
    }

    /**
     * Per-folder visibility state (GH issue #6): map of folderId (string key)
     * to {mode: all|none|custom, custom: [calendarId, ...]}. Client-owned
     * semantics; the server only validates shape and bounds.
     *
     * @return array<string, array{mode:string, custom:list<int>}>
     */
    private static function folderVisibility(mixed $value): array
    {
        if (!is_array($value)) {
            throw HttpError::badRequest('folderVisibility must be an object');
        }
        if (count($value) > 200) {
            throw HttpError::badRequest('folderVisibility has too many entries');
        }
        $out = [];
        foreach ($value as $folderId => $entry) {
            if (!is_array($entry)) {
                throw HttpError::badRequest('folderVisibility entries must be objects');
            }
            $mode = $entry['mode'] ?? null;
            if (!is_string($mode) || !in_array($mode, ['all', 'none', 'custom'], true)) {
                throw HttpError::badRequest('folderVisibility mode must be all|none|custom');
            }
            $custom = $entry['custom'] ?? [];
            if (!is_array($custom) || count($custom) > 500) {
                throw HttpError::badRequest('folderVisibility custom must be a list of calendar ids');
            }
            $ids = [];
            foreach ($custom as $id) {
                if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                    throw HttpError::badRequest('folderVisibility custom must contain integer calendar ids');
                }
                $ids[] = (int) $id;
            }
            $out[(string) $folderId] = ['mode' => $mode, 'custom' => $ids];
        }
        return $out;
    }

    private static function positiveIntOrNull(string $key, mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (!is_numeric($value) || (int) $value <= 0) {
            throw HttpError::badRequest("$key must be a positive integer or null");
        }
        return (int) $value;
    }

    private static function calendarId(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (!is_numeric($value) || (int) $value <= 0) {
            throw HttpError::badRequest('defaultCalendarId must be a positive integer or null');
        }
        return (int) $value;
    }
}
