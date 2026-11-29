<?php

declare(strict_types=1);

// The post-response plugin run takes the worker's lock and steps aside for an
// update (Plugins::runQueuedNow). The lock is a MySQL named lock (GET_LOCK),
// held here by a second connection as the worker or an update would hold it;
// the unit suite can only check that the run fails closed without one.
// (Was server/tests/plugin-lock-mysql.php, run by nothing.)

use BetterCal\Domain\Plugins;
use BetterCal\Infra\Db;
use BetterCal\Infra\JobQueue;
use BetterCal\Infra\Updater;
use BetterCal\Support\Maintenance;

return static function (Db $db): void {
    $u = freshUser($db);
    $dsn = (string) getenv('BC_TEST_DSN');
    $dbCfg = ['dsn' => $dsn, 'user' => (string) getenv('BC_TEST_DB_USER'), 'pass' => (string) getenv('BC_TEST_DB_PASS')];
    // An app root of its own: the real migrations, and room for a maintenance file.
    $root = realpath(sys_get_temp_dir()) . '/bc-lock-test-' . bin2hex(random_bytes(4));
    mkdir($root . '/server', 0700, true);
    symlink((string) realpath(dirname(__DIR__, 2) . '/migrations'), $root . '/server/migrations');
    $plugins = new Plugins($db, null, ['db' => $dbCfg, 'app_root' => $root]);
    $queue = new JobQueue($db);
    $status = static fn(int $id): string => (string) $db->scalar('SELECT status FROM jobs WHERE id = ?', [$id]);
    $other = otherConnection();
    $lock = Updater::workerLockName($dsn);
    try {
        $job = $queue->enqueue('plugin_job', ['userId' => $u, 'plugin' => 'sample-missing', 'job' => 'sync']);

        scenario('plugin lock: another holder of the worker lock', function () use ($other, $lock, $plugins, $job, $status): void {
            // The worker, or an update: nothing runs, and the job is left for the worker.
            check('plugin lock: another connection holds the worker lock', (int) $other->scalar('SELECT GET_LOCK(?, 0)', [$lock]) === 1);
            try {
                $t = microtime(true);
                checkEq('plugin lock: while it is held, nothing runs', 0, $plugins->runQueuedNow([$job]));
                check('plugin lock: it waits no longer than its limit', microtime(true) - $t < Plugins::AFTER_RESPONSE_LOCK_WAIT + 3,
                    sprintf('%.1f s', microtime(true) - $t));
                checkEq('plugin lock: and the job stays queued for the worker', 'pending', $status($job));
            } finally {
                $other->scalar('SELECT RELEASE_LOCK(?)', [$lock]);
            }
        });

        scenario('plugin lock: an update under way', function () use ($root, $other, $lock, $plugins, $job, $status): void {
            // The maintenance file: it steps aside, and lets go of the lock.
            Maintenance::on($root, 'sample update');
            try {
                checkEq('plugin lock: during maintenance, nothing runs and the job stays queued', [0, 'pending'], [$plugins->runQueuedNow([$job]), $status($job)]);
                check('plugin lock: and it lets go of the lock', (int) $other->scalar('SELECT GET_LOCK(?, 0)', [$lock]) === 1);
                $other->scalar('SELECT RELEASE_LOCK(?)', [$lock]);
            } finally {
                Maintenance::off($root);
            }
        });

        scenario('plugin lock: nothing in the way', function () use ($other, $lock, $plugins, $job, $status): void {
            // The job is claimed and run (an unknown plugin's job fails, which shows it was attempted), and the lock is let go.
            checkEq('plugin lock: with the lock free and no update, the job runs', 1, $plugins->runQueuedNow([$job]));
            check('plugin lock: the job is no longer queued', $status($job) !== 'pending', $status($job));
            check('plugin lock: and the lock is free again afterwards', (int) $other->scalar('SELECT GET_LOCK(?, 0)', [$lock]) === 1);
            $other->scalar('SELECT RELEASE_LOCK(?)', [$lock]);
        });
    } finally {
        @unlink($root . '/' . Maintenance::FILE);
        @unlink($root . '/server/migrations');
        removeTree($root);
    }
};
