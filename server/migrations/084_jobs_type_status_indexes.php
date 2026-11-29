<?php

declare(strict_types=1);

use BetterCal\Infra\Db;

/**
 * Two indexes on jobs, which had only (status, run_after): the worker asks
 * every minute, per routine job type, whether one was made within its
 * interval (JobQueue::enqueueIfStale, type and created_at), and prunes and
 * reaps finished and stalled jobs by status and last change (prune,
 * reapStalled, status and updated_at). Without them each read every row of
 * the table (#292). Indexes only; no row changes. Skipped when already
 * there, so a run cut off part way finishes on the next.
 */
return static function (Db $db): string {
    $indexes = ['idx_jobs_type_created' => '(type, created_at)', 'idx_jobs_status_updated' => '(status, updated_at)'];
    $driver = (string) $db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
    foreach ($indexes as $name => $columns) {
        if ($driver === 'sqlite') {
            $db->run("CREATE INDEX IF NOT EXISTS $name ON jobs $columns");
            continue;
        }
        $has = (int) $db->scalar(
            'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
            ['jobs', $name]
        ) > 0;
        if (!$has) {
            $db->run("ALTER TABLE jobs ADD KEY $name $columns");
        }
    }
    return 'The worker finds recent and finished jobs by index.';
};
