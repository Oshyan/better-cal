<?php

declare(strict_types=1);

// A failed feed poll is tried again within minutes only when the failure
// may pass in minutes: no answer in time, or a server error (HTTP 5xx).
// A 404, a 410, an answer that is not a calendar or a refused connection
// waits for the calendar's next interval (#292). The poll runs as the
// worker runs it (claimed from the queue, failed with the queue's retry
// when Feeds::retriesSoon says so), against a stand-in server for an
// invented host. Whatever the failure, the calendar and its health row
// say it failed, and each failed poll counts toward the health streak.

use BetterCal\Domain\Feeds;
use BetterCal\Infra\Db;
use BetterCal\Infra\FeedCredentials;
use BetterCal\Infra\JobQueue;

return static function (Db $db): void {
    $u = freshUser($db);
    $queue = new JobQueue($db);
    $calendar = static fn(string $name): int => (int) $db->insert('calendars', ['user_id' => $u, 'name' => $name, 'kind' => 'subscribed', 'color' => '#336699',
        'source_url' => FeedCredentials::sealSourceUrl('https://feed.example.test/' . rawurlencode($name) . '.ics', str_repeat('s', 32)), 'subscription_authority' => 'owner', 'poll_interval_minutes' => 60]);
    // One poll as the worker runs it: [the job's status after,
    // the calendar's poll status, the health streak].
    $poll = static function (int $calendarId, \Closure $answer) use ($db, $queue): array {
        $feeds = new Feeds($db, $queue, ['session_secret' => str_repeat('s', 32), 'version' => 'test'],
            httpTransport: static fn(string $method, string $url, array $headers, ?string $body): array => $answer(),
            httpResolver: static fn(string $host): array => ['93.184.216.34']);
        $db->run("DELETE FROM jobs WHERE type = 'feed_poll'");
        $queue->enqueue('feed_poll', ['calendarId' => $calendarId]);
        $job = $queue->claimNext();
        try {
            $feeds->poll($calendarId);
            $queue->markDone((int) $job['id']);
        } catch (\Throwable $e) {
            $queue->markFailed($job, $e->getMessage(), Feeds::retriesSoon($e));
        }
        $after = $db->one('SELECT status, run_after FROM jobs WHERE id = ?', [(int) $job['id']]);
        return [
            (string) $after['status'],
            (string) $db->scalar('SELECT last_poll_status FROM calendars WHERE id = ?', [$calendarId]),
            (int) $db->scalar('SELECT consecutive_failures FROM system_health WHERE subject = ?', ['feed:' . $calendarId]),
        ];
    };
    $status = static fn(int $code): \Closure => static fn(): array => ['status' => $code, 'body' => 'Sample error page', 'headers' => []];
    $fails = static fn(string $words): \Closure => static function () use ($words): array {
        throw new \RuntimeException($words);
    };

    scenario('feed retry: what waits for the next interval', function () use ($calendar, $poll, $status, $fails): void {
        $cases = [
            'HTTP 404' => $status(404),
            'HTTP 410' => $status(410),
            'an answer that is not a calendar' => static fn(): array => ['status' => 200, 'body' => '<html>Sample page</html>', 'headers' => []],
            'a refused connection' => $fails("Failed to connect to feed.example.test port 443 after 2 ms: Couldn't connect to server"),
        ];
        foreach ($cases as $what => $answer) {
            checkEq("feed retry: $what fails the job for good, and the calendar says it failed", ['failed', 'error', 1], $poll($calendar('Sample ' . $what), $answer));
        }
    });

    scenario('feed retry: what is tried again within minutes', function () use ($calendar, $poll, $status, $fails): void {
        $cases = [
            'HTTP 503' => $status(503),
            'HTTP 500' => $status(500),
            'no answer in time' => $fails('Operation timed out after 30001 milliseconds with 0 bytes received'),
        ];
        foreach ($cases as $what => $answer) {
            checkEq("feed retry: $what leaves the job to be retried, and the calendar says it failed", ['pending', 'error', 1], $poll($calendar('Sample ' . $what), $answer));
        }
    });

    scenario('feed retry: each poll that fails counts toward the health streak', function () use ($calendar, $poll, $status): void {
        $id = $calendar('Sample gone for good');
        $poll($id, $status(404));
        checkEq('feed retry: the next interval\'s poll, failing again, is the second in a row', ['failed', 'error', 2], $poll($id, $status(404)));
    });
};
