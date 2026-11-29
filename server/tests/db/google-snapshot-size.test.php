<?php

declare(strict_types=1);

// A Google poll checks the stored calendar's size where it loads the rows
// (#292): a calendar whose stored payload would not fit in this process's
// memory is refused before a delta's merge loads it and before a whole
// read's sync does, its rows and sync position kept; an unchanged delta,
// which loads no row, is not refused for it. The calendar is made too
// large for memory by lowering memory_limit to a few MiB past what the
// process holds (Limits keeps 32 MiB of headroom) and storing 40 events
// with 60,000-character descriptions, about 8 MiB once copied as a poll
// holds them. Google is a stand-in replaying invented answers.

use BetterCal\Domain\Feeds;
use BetterCal\Domain\GoogleAuth;
use BetterCal\Domain\GoogleSync;
use BetterCal\Infra\Db;

return static function (Db $db): void {
    $cfg = ['session_secret' => 'sample-session-secret', 'google' => ['client_id' => 'sample-client', 'client_secret' => 'sample-client-secret']];
    $tz = 'America/Los_Angeles';
    $event = static fn(string $id, string $etag, string $title): array => [
        'kind' => 'calendar#event', 'id' => $id, 'iCalUID' => $id . '@google.com', 'etag' => $etag, 'status' => 'confirmed', 'summary' => $title,
        'start' => ['dateTime' => '2027-04-07T13:00:00-07:00', 'timeZone' => $tz], 'end' => ['dateTime' => '2027-04-07T14:00:00-07:00', 'timeZone' => $tz],
    ];
    $page = static fn(array $items, string $token): array => ['status' => 200, 'body' => json_encode(['kind' => 'calendar#events', 'items' => $items, 'nextSyncToken' => $token])];

    // One account, one Google calendar polled once in full, then 40 large
    // stored events added beside its one event.
    $setup = static function () use ($db, $cfg, $page, $event): object {
        $u = freshUser($db);
        $google = new class {
            /** @var ?\Closure fn(array $query): array */
            public ?\Closure $pages = null;
            public int $asked = 0;
        };
        $auth = new GoogleAuth($db, $cfg, static fn(string $url, array $fields, ?float $deadline): array
            => ['status' => 200, 'body' => json_encode(['access_token' => 'sample-access', 'expires_in' => 3600])]);
        $sync = new GoogleSync($db, $auth, new Feeds($db), static function (string $url, array $headers) use ($google): array {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $google->asked++;
            return ($google->pages)($query);
        });
        $account = $db->insert('google_accounts', ['user_id' => $u, 'email' => 'owner@example.test',
            'refresh_token_enc' => BetterCal\Infra\Secrets::seal('sample-refresh', $cfg['session_secret']), 'scopes' => GoogleAuth::SCOPES]);
        $calendarId = $db->insert('calendars', ['user_id' => $u, 'name' => 'Sample archive', 'color' => '#336699', 'kind' => 'subscribed', 'provider' => 'google',
            'google_account_id' => $account, 'google_calendar_id' => 'archive@group.calendar.google.com', 'google_access_role' => 'owner', 'subscription_authority' => 'owner',
            'position' => \BetterCal\Domain\Order::endOfList($db, $u), 'role' => 'mine']);
        $google->pages = static fn(array $q): array => $page([$event('sizeplan1a2b', '"s1"', 'Sample planning')], 'sync-1');
        $sync->poll($db->one('SELECT * FROM calendars WHERE id = ?', [$calendarId]));
        for ($i = 0; $i < 40; $i++) {
            $db->insert('events', ['user_id' => $u, 'calendar_id' => $calendarId, 'uid' => "sizenotes$i@google.com", 'google_event_id' => "sizenotes$i",
                'title' => "Sample notes $i", 'description' => str_repeat('Sample minutes of a long meeting. ', 1765),
                'start_utc' => '2027-03-0' . (1 + $i % 9) . ' 18:00:00', 'end_utc' => '2027-03-0' . (1 + $i % 9) . ' 19:00:00',
                'all_day' => 0, 'tzid' => 'UTC', 'source' => 'feed', 'created_via' => 'feed']);
        }
        return (object) ['u' => $u, 'google' => $google, 'sync' => $sync, 'calendarId' => $calendarId];
    };
    $state = static fn(object $t): array => [
        'rows' => $db->all('SELECT id, title, updated_at FROM events WHERE calendar_id = ? ORDER BY id', [$t->calendarId]),
        'token' => $db->scalar('SELECT google_sync_token FROM calendars WHERE id = ?', [$t->calendarId]),
    ];
    // A poll with memory_limit a few MiB past what the process holds now.
    $tight = static function (object $t) use ($db): ?string {
        $calendar = $db->one('SELECT * FROM calendars WHERE id = ?', [$t->calendarId]);
        $was = (string) ini_get('memory_limit');
        gc_collect_cycles();
        ini_set('memory_limit', (string) (memory_get_usage(true) + 36 * 1048576));
        try {
            $t->sync->poll($calendar);
            return null;
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        } finally {
            ini_set('memory_limit', $was);
        }
    };
    $memoryWords = 'MiB of working memory';

    scenario('google snapshot size: a delta with a change on a calendar too large is refused before its rows load', function () use ($setup, $state, $tight, $page, $event, $memoryWords): void {
        $t = $setup();
        $before = $state($t);
        $t->google->pages = static fn(array $q): array => $page([$event('sizeplan1a2b', '"s2"', 'Sample planning, moved')], 'sync-2');
        $refused = $tight($t);
        check('google snapshot size: refused for its stored size (' . substr((string) $refused, 0, 120) . ')', str_contains((string) $refused, $memoryWords));
        checkEq('google snapshot size: its rows and sync position are as they were', $before, $state($t));
    });

    scenario('google snapshot size: a whole read of a calendar too large is refused before its sync', function () use ($db, $setup, $state, $tight, $page, $event, $memoryWords): void {
        $t = $setup();
        $db->run('UPDATE calendars SET google_sync_token = NULL WHERE id = ?', [$t->calendarId]);
        $before = $state($t);
        $t->google->pages = static fn(array $q): array => $page([$event('sizeplan1a2b', '"s2"', 'Sample planning')], 'sync-2');
        $refused = $tight($t);
        check('google snapshot size: refused for its stored size (' . substr((string) $refused, 0, 120) . ')', str_contains((string) $refused, $memoryWords));
        checkEq('google snapshot size: its rows are as they were and it still has no sync position', $before, $state($t));
    });

    scenario('google snapshot size: an unchanged delta loads no row and is not refused', function () use ($db, $setup, $tight, $page): void {
        $t = $setup();
        $t->google->pages = static fn(array $q): array => $page([], 'sync-2');
        checkEq('google snapshot size: the poll succeeds and stores the new token', [null, 'sync-2'],
            [$tight($t), $db->scalar('SELECT google_sync_token FROM calendars WHERE id = ?', [$t->calendarId])]);
    });

    scenario('google snapshot size: the same calendar with room to spare polls as ever', function () use ($db, $setup, $page, $event): void {
        $t = $setup();
        $t->google->pages = static fn(array $q): array => $page([$event('sizeplan1a2b', '"s2"', 'Sample planning, moved')], 'sync-2');
        $t->sync->poll($db->one('SELECT * FROM calendars WHERE id = ?', [$t->calendarId]));
        checkEq('google snapshot size: the change is written', 'Sample planning, moved',
            $db->scalar('SELECT title FROM events WHERE calendar_id = ? AND google_event_id = ?', [$t->calendarId, 'sizeplan1a2b']));
    });
};
