<?php

declare(strict_types=1);

namespace BetterCal\Infra;

use BetterCal\Domain\ExternalActionAdmission;
use BetterCal\Support\Limits;
use BetterCal\Support\Time;

final class JobQueue
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(private readonly Db $db)
    {
    }

    public function enqueue(string $type, array $payload = [], ?\DateTimeImmutable $runAfter = null): int
    {
        return $this->db->insert('jobs', [
            'type' => $type,
            'payload_json' => json_encode($payload),
            'run_after' => Time::toDb($runAfter ?? Time::nowUtc()),
            'status' => 'pending',
        ]);
    }

    /**
     * Atomically coalesce and admit plugin jobs. Both the scheduler and the
     * browser's Run now action use this boundary, so concurrent submissions
     * cannot create duplicate durable work.
     *
     * @param list<string> $jobIds
     * @return array{status:string,queued:list<string>,alreadyQueued:list<string>,retryAt:?string}
     */
    public function enqueuePluginJobs(
        int $userId,
        string $pluginId,
        array $jobIds,
        bool $manual = false,
        ?\DateTimeImmutable $now = null,
        ?int $calendarId = null,
    ): array {
        $now ??= Time::nowUtc();
        $jobIds = array_values(array_unique(array_filter(array_map('strval', $jobIds), static fn(string $id): bool => $id !== '')));
        return $this->db->tx(function () use ($userId, $pluginId, $jobIds, $manual, $now, $calendarId): array {
            $admission = new ExternalActionAdmission($this->db);
            $admission->lock();
            if ($this->db->scalar('SELECT id FROM plugins WHERE id = ? AND enabled = 1', [$pluginId]) === null) {
                return ['status' => 'disabled', 'queued' => [], 'alreadyQueued' => [], 'retryAt' => null];
            }

            $queued = [];
            $already = [];
            $new = [];
            $extract = $this->hashExpression();
            foreach ($jobIds as $jobId) {
                // A run for one calendar (after a save to it) is its own
                // job, so it doesn't wait behind or merge with a full run.
                $hash = 'plugin:' . $pluginId . ':' . $jobId . ($calendarId !== null ? ':cal' . $calendarId : '');
                if ($this->db->scalar(
                    "SELECT id FROM jobs WHERE type = 'plugin_job' AND status IN ('pending', 'running') AND $extract = ? LIMIT 1",
                    [$hash]
                ) !== null) {
                    $already[] = $jobId;
                    continue;
                }
                $new[] = ['job' => $jobId, 'hash' => $hash];
            }
            if ($new === []) {
                return ['status' => 'ok', 'queued' => [], 'alreadyQueued' => $already, 'retryAt' => null];
            }

            $active = (int) ($this->db->scalar(
                "SELECT COUNT(*) FROM jobs WHERE type = 'plugin_job' AND status IN ('pending', 'running')"
            ) ?? 0);
            if ($active + count($new) > Limits::get('PLUGIN_ACTIVE_JOBS')) {
                return ['status' => 'capacity', 'queued' => [], 'alreadyQueued' => $already, 'retryAt' => null];
            }

            if ($manual) {
                $hour = Time::toDb($now->sub(new \DateInterval('PT1H')));
                $day = Time::toDb($now->sub(new \DateInterval('P1D')));
                $hourly = $admission->count(
                    'user_id = ? AND kind = ? AND admitted_at > ?',
                    [$userId, ExternalActionAdmission::PLUGIN_MANUAL_RUN, $hour]
                );
                $daily = $admission->count(
                    'user_id = ? AND kind = ? AND admitted_at > ?',
                    [$userId, ExternalActionAdmission::PLUGIN_MANUAL_RUN, $day]
                );
                if ($hourly + count($new) > Limits::get('PLUGIN_MANUAL_RUNS_PER_HOUR')
                    || $daily + count($new) > Limits::get('PLUGIN_MANUAL_RUNS_PER_DAY')
                ) {
                    return [
                        'status' => 'rate',
                        'queued' => [],
                        'alreadyQueued' => $already,
                        'retryAt' => Time::toDb($now->add(new \DateInterval('PT1H'))),
                    ];
                }
            }

            $ids = [];
            foreach ($new as $item) {
                if ($manual) {
                    $admission->record($userId, ExternalActionAdmission::PLUGIN_MANUAL_RUN, $item['hash'], null, $now);
                }
                $ids[] = $this->enqueue('plugin_job', [
                    'userId' => $userId,
                    'plugin' => $pluginId,
                    'job' => $item['job'],
                    'hash' => $item['hash'],
                    'manual' => $manual,
                ] + ($calendarId !== null ? ['calendarId' => $calendarId] : []), $now);
                $queued[] = $item['job'];
            }
            return ['status' => 'ok', 'queued' => $queued, 'alreadyQueued' => $already, 'retryAt' => null, 'ids' => $ids];
        });
    }

    /**
     * Queue a job of this type unless one was made within $interval, in any
     * status (a failed one still holds its type back for its interval), and
     * only when $canRun, asked after that check, says it can do something
     * here. Returns the new job's id, or null.
     *
     * @param ?\Closure():bool $canRun
     */
    public function enqueueIfStale(string $type, string $interval, array $payload = [], ?\Closure $canRun = null, ?\DateTimeImmutable $now = null): ?int
    {
        $now ??= Time::nowUtc();
        $recent = $this->db->scalar(
            'SELECT id FROM jobs WHERE type = ? AND created_at > ? LIMIT 1',
            [$type, Time::toDb($now->sub(new \DateInterval($interval)))]
        );
        if ($recent !== null || ($canRun !== null && !$canRun())) {
            return null;
        }
        return $this->enqueue($type, $payload);
    }

    /** Is any job of this type pending or running (any payload)? */
    public function hasPending(string $type): bool
    {
        return $this->db->scalar(
            "SELECT id FROM jobs WHERE type = ? AND status IN ('pending', 'running') LIMIT 1",
            [$type]
        ) !== null;
    }

    /** Is a job of this type with the given payload `hash` pending or running? */
    public function hasPendingWithHash(string $type, string $hash): bool
    {
        $extract = $this->hashExpression();
        return $this->db->scalar(
            "SELECT id FROM jobs WHERE type = ? AND status IN ('pending', 'running')
             AND $extract = ? LIMIT 1",
            [$type, $hash]
        ) !== null;
    }

    /** Is a not-yet-running continuation with this stable hash already queued? */
    public function hasQueuedWithHash(string $type, string $hash): bool
    {
        $extract = $this->hashExpression();
        return $this->db->scalar(
            "SELECT id FROM jobs WHERE type = ? AND status = 'pending'
             AND $extract = ? LIMIT 1",
            [$type, $hash]
        ) !== null;
    }

    private function hashExpression(): string
    {
        $driver = (string) $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);
        return $driver === 'sqlite'
            ? "JSON_EXTRACT(payload_json, '$.hash')"
            : "JSON_UNQUOTE(JSON_EXTRACT(payload_json, '$.hash'))";
    }

    public function hasActiveFeedPoll(int $calendarId): bool
    {
        return $this->db->scalar(
            "SELECT id FROM jobs WHERE type = 'feed_poll' AND status IN ('pending', 'running')
             AND JSON_EXTRACT(payload_json, '$.calendarId') = ? LIMIT 1",
            [$calendarId]
        ) !== null;
    }

    /**
     * A move with more to upload runs on the worker's next tick: its pending
     * job is brought forward to now (a recovery job backed off while the
     * request's own run held the lease), or one is queued when there is none.
     */
    public function expediteGoogleMove(int $moveId): void
    {
        $extract = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? "CAST(JSON_EXTRACT(payload_json, '$.moveId') AS TEXT)"
            : "JSON_UNQUOTE(JSON_EXTRACT(payload_json, '$.moveId'))";
        $moved = $this->db->run(
            "UPDATE jobs SET run_after = ? WHERE type = 'google_move' AND status = 'pending' AND $extract = ? AND run_after > ?",
            [Time::toDb(Time::nowUtc()), (string) $moveId, Time::toDb(Time::nowUtc())]
        )->rowCount();
        if ($moved === 0 && !$this->hasQueuedGoogleMove($moveId)) {
            $this->enqueue('google_move', ['moveId' => $moveId]);
        }
    }

    public function hasQueuedGoogleMove(int $moveId): bool
    {
        $extract = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? "CAST(JSON_EXTRACT(payload_json, '$.moveId') AS TEXT)"
            : "JSON_UNQUOTE(JSON_EXTRACT(payload_json, '$.moveId'))";
        return $this->db->scalar(
            "SELECT id FROM jobs WHERE type = 'google_move' AND status = 'pending'
             AND $extract = ? LIMIT 1",
            [(string) $moveId]
        ) !== null;
    }

    /**
     * Claim the next due job (single-worker safe via conditional UPDATE).
     * Reminder delivery goes first so a backlog of slow model-backed jobs can
     * delay other background work but never a due notification.
     */
    public function claimNext(): ?array
    {
        $job = $this->db->one(
            "SELECT * FROM jobs WHERE status = 'pending' AND run_after <= ?
             ORDER BY CASE WHEN type = 'reminder_scan' THEN 0 WHEN type = 'plugin_job' THEN 2 ELSE 1 END, run_after, id LIMIT 1",
            [Time::nowDb()]
        );
        if ($job === null) {
            return null;
        }
        $claimed = $this->db->run(
            "UPDATE jobs SET status = 'running', attempts = attempts + 1 WHERE id = ? AND status = 'pending'",
            [$job['id']]
        )->rowCount();
        if ($claimed === 0) {
            return null;
        }
        $job['attempts'] = (int) $job['attempts'] + 1;
        return $job;
    }

    /** Claim one pending job by id (run now, outside the worker); null if it's gone or taken. */
    public function claimById(int $jobId): ?array
    {
        $claimed = $this->db->run(
            "UPDATE jobs SET status = 'running', attempts = attempts + 1 WHERE id = ? AND status = 'pending'",
            [$jobId]
        )->rowCount();
        return $claimed === 0 ? null : $this->db->one('SELECT * FROM jobs WHERE id = ?', [$jobId]);
    }

    public function markDone(int $jobId): void
    {
        $this->db->run("UPDATE jobs SET status = 'done', last_error = NULL WHERE id = ?", [$jobId]);
    }

    /** Retried with backoff, failed for good after MAX_ATTEMPTS, or at once when $retry is false (nothing left to run it as). */
    public function markFailed(array $job, string $error, bool $retry = true): void
    {
        $attempts = (int) $job['attempts'];
        if (!$retry || $attempts >= self::MAX_ATTEMPTS) {
            $this->db->run("UPDATE jobs SET status = 'failed', last_error = ? WHERE id = ?", [mb_substr($error, 0, 2000), $job['id']]);
            return;
        }
        $delay = new \DateInterval('PT' . ($attempts * 5) . 'M');
        $this->db->run(
            "UPDATE jobs SET status = 'pending', last_error = ?, run_after = ? WHERE id = ?",
            [mb_substr($error, 0, 2000), Time::toDb(Time::nowUtc()->add($delay)), $job['id']]
        );
    }

    /**
     * A job left 'running' by a worker that died mid-job (killed at deploy,
     * out of memory, host reboot) would otherwise stay running forever: it
     * never re-runs, and hasPending() keeps answering yes for its type, so
     * nothing enqueues a fresh one either. Anything running longer than the
     * worker itself may live gets the same treatment as a thrown failure:
     * retried with backoff, failed for good after MAX_ATTEMPTS.
     *
     * @return list<int> the ids reaped
     */
    public function reapStalled(int $minutes = 30): array
    {
        $cut = Time::toDb(Time::nowUtc()->sub(new \DateInterval('PT' . $minutes . 'M')));
        $stalled = $this->db->all("SELECT * FROM jobs WHERE status = 'running' AND updated_at < ?", [$cut]);
        $ids = [];
        foreach ($stalled as $job) {
            $this->markFailed($job, 'stalled: still running after ' . $minutes . ' minutes; the worker probably died');
            $ids[] = (int) $job['id'];
        }
        return $ids;
    }

    /**
     * How long a finished job is kept, by how it finished: a done one is
     * read only by the "already queued" check (enqueueIfStale), whose
     * longest interval is a day, so a day; a failed one says why something
     * stopped, and is read by a person, so a week.
     */
    public const KEPT = ['done' => 'P1D', 'failed' => 'P7D'];

    /** Prune finished jobs past the time KEPT keeps them. */
    public function prune(?\DateTimeImmutable $now = null): void
    {
        $now ??= Time::nowUtc();
        foreach (self::KEPT as $status => $kept) {
            $this->db->run(
                'DELETE FROM jobs WHERE status = ? AND updated_at < ?',
                [$status, Time::toDb($now->sub(new \DateInterval($kept)))]
            );
        }
    }
}
