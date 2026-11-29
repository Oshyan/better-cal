<?php

declare(strict_types=1);

// A routine job is queued once per its interval, and only when it can do
// something here (#292): asked whether it can after the interval check, so
// a job made within the interval, in any status, holds its type back
// without the question being asked. Times are set by hand.

use BetterCal\Infra\Db;
use BetterCal\Infra\JobQueue;

return static function (Db $db): void {
    $queue = new JobQueue($db);
    $now = new DateTimeImmutable('2027-06-15 12:00:00', new DateTimeZone('UTC'));
    $made = static fn(string $type): int => (int) $db->scalar('SELECT COUNT(*) FROM jobs WHERE type = ?', [$type]);
    $backdate = static function (string $type, string $at) use ($db): void {
        $db->run('UPDATE jobs SET created_at = ?, updated_at = ? WHERE type = ?', [$at, $at, $type]);
    };

    scenario('jobs routine: a job that can do nothing here is not queued', function () use ($queue, $now, $made): void {
        $asked = 0;
        $queue->enqueueIfStale('sample_unset', 'PT2M', canRun: function () use (&$asked): bool {
            $asked++;
            return false;
        }, now: $now);
        checkEq('jobs routine: nothing queued, and the question was asked once', [0, 1], [$made('sample_unset'), $asked]);
    });

    scenario('jobs routine: a job that can is queued once per interval', function () use ($queue, $now, $made, $backdate): void {
        $asked = 0;
        $can = function () use (&$asked): bool {
            $asked++;
            return true;
        };
        $first = $queue->enqueueIfStale('sample_set', 'PT2M', canRun: $can, now: $now);
        $backdate('sample_set', '2027-06-15 11:59:00');
        $second = $queue->enqueueIfStale('sample_set', 'PT2M', canRun: $can, now: $now);
        checkEq('jobs routine: queued the first time; a minute later, within its two minutes, not, without asking again',
            [true, null, 1, 1], [is_int($first), $second, $made('sample_set'), $asked]);
        $backdate('sample_set', '2027-06-15 11:57:00');
        $third = $queue->enqueueIfStale('sample_set', 'PT2M', canRun: $can, now: $now);
        checkEq('jobs routine: three minutes after the last, queued again', [true, 2], [is_int($third), $made('sample_set')]);
    });

    scenario('jobs routine: a failed job still holds its type back for its interval', function () use ($db, $queue, $now, $made): void {
        $db->insert('jobs', ['type' => 'sample_failed', 'payload_json' => '{}', 'status' => 'failed',
            'run_after' => '2027-06-15 11:30:00', 'created_at' => '2027-06-15 11:30:00', 'updated_at' => '2027-06-15 11:31:00']);
        $queue->enqueueIfStale('sample_failed', 'PT1H', now: $now);
        checkEq('jobs routine: a job failed half an hour ago keeps an hourly one from being queued', 1, $made('sample_failed'));
    });
};
