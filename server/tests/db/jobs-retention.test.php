<?php

declare(strict_types=1);

// Finished jobs are kept a day when done and a week when failed (#292);
// pending and running ones are never pruned, however old. Rows are made
// with their last change set by hand, an hour either side of each bound.

use BetterCal\Infra\Db;
use BetterCal\Infra\JobQueue;

return static function (Db $db): void {
    $queue = new JobQueue($db);
    $now = new DateTimeImmutable('2027-06-15 12:00:00', new DateTimeZone('UTC'));
    $job = static function (string $status, string $ago) use ($db, $now): int {
        $at = $now->modify('-' . $ago)->format('Y-m-d H:i:s');
        return $db->insert('jobs', ['type' => 'sample_retention', 'payload_json' => '{}', 'status' => $status,
            'run_after' => $at, 'created_at' => $at, 'updated_at' => $at]);
    };

    scenario('jobs retention: done a day, failed a week, unfinished kept', function () use ($db, $queue, $now, $job): void {
        $kept = [
            'done 23 hours ago' => $job('done', '23 hours'),
            'failed 6 days 23 hours ago' => $job('failed', '167 hours'),
            'pending 30 days ago' => $job('pending', '30 days'),
            'running 30 days ago' => $job('running', '30 days'),
        ];
        $gone = [
            'done 25 hours ago' => $job('done', '25 hours'),
            'failed 7 days 1 hour ago' => $job('failed', '169 hours'),
        ];
        $queue->prune($now);
        $left = array_map('intval', array_column($db->all("SELECT id FROM jobs WHERE type = 'sample_retention'"), 'id'));
        checkEq('jobs retention: a done job past a day and a failed one past a week go; a done one within the day, a failed one within the week and unfinished ones stay',
            array_keys($kept), array_keys(array_filter($kept + $gone, static fn(int $id): bool => in_array($id, $left, true))));
    });
};
