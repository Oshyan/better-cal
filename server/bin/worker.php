<?php

declare(strict_types=1);

// Cron worker, run every minute: enqueues due feed polls and drains the job
// queue. Overlap-safe via MySQL GET_LOCK.

require dirname(__DIR__) . '/src/bootstrap.php';

use BetterCal\Domain\Feeds;
use BetterCal\Domain\MailIngest;
use BetterCal\Domain\PromptEval;
use BetterCal\Domain\PushSubscriptions;
use BetterCal\Domain\Ranking;
use BetterCal\Domain\Recurrence;
use BetterCal\Domain\Reminders;
use BetterCal\Infra\Db;
use BetterCal\Infra\EmailSender;
use BetterCal\Infra\JobQueue;
use BetterCal\Infra\MailFetcher;
use BetterCal\Infra\LlmGateway;
use BetterCal\Infra\PushSender;
use BetterCal\Support\Time;

const MAX_RUNTIME_SECONDS = 50;

// Not set up yet, an update in progress, or database changes waiting to be
// applied: skip this minute's run rather than fail at it.
if (BetterCal\Http\InstallPages::needsSetup(dirname(__DIR__, 2))) {
    exit(0);
}
$cfg = config();
// Its cron line discards output (Infra\Setup::cronLine), so PHP's errors go
// to the private log rather than nowhere, or a file in the app folder.
ini_set('display_errors', '0');
BetterCal\Support\ErrorLog::route($cfg['app_root'], true);
if (BetterCal\Support\Maintenance::active($cfg['app_root'])) {
    exit(0);
}
$db = new Db($cfg['db']);
// GET_LOCK is server-global in MySQL, not per-database: namespace the lock by
// the database name so the dev instance's worker and production's can never
// block each other while sharing one MySQL server. bin/update.php takes the
// same lock to wait out a running job before it backs up.
define('WORKER_LOCK', BetterCal\Infra\Updater::workerLockName((string) $cfg['db']['dsn']));
// A plugin run started from a request (Run now, settings saved; Plugins::
// runQueuedNow) holds this lock for the seconds it takes. Waiting a little
// for it, rather than giving up at once, keeps a reminder due this minute
// from waiting for the next. The wait stays well under the minute between
// ticks, so a long run (another tick's, an update's) still just skips this
// one, and the maintenance check below is made again once the lock is held.
$locked = $db->scalar('SELECT GET_LOCK(?, 20)', [WORKER_LOCK]);
if ((int) $locked !== 1) {
    exit(0); // another worker, a plugin run or a database restore is running
}
// No schema checks, constructors with database work, or writes before the
// worker lock. Maintenance can begin after the initial fast check.
clearstatcache();
if (BetterCal\Support\Maintenance::active($cfg['app_root']) || BetterCal\Http\InstallPages::needsDatabaseUpdate($cfg)) {
    exit(0); // disconnect releases the named lock
}
$queue = new JobQueue($db);
$feeds = new Feeds($db, $queue, $cfg);
$llm = new LlmGateway($cfg);
$reminders = new Reminders($db, new PushSubscriptions($db), new PushSender($cfg), new EmailSender($cfg), new Recurrence());
// Mail ingest needs the full Events domain (create/patch invited events).
$undo = new BetterCal\Domain\Undo($db);
$labels = new BetterCal\Domain\Labels($db);
$filters = new BetterCal\Domain\Filters($db, $undo, $queue);
$trips = new BetterCal\Domain\Trips($db, $undo);
$eventsDomain = new BetterCal\Domain\Events($db, new Recurrence(), $undo, $labels, $filters, $trips);
$ranking = new Ranking($db, $llm, $queue, new BetterCal\Domain\ModelAdmission($db), new BetterCal\Domain\ReviewQueue($db, $eventsDomain));
$promptEval = new PromptEval(
    $db,
    $llm,
    $queue,
    new BetterCal\Domain\ModelAdmission($db),
    new BetterCal\Domain\ReviewQueue($db, $eventsDomain),
);
$pluginsDomain = new BetterCal\Domain\Plugins($db, null, $cfg);
$geocodeSweep = new BetterCal\Domain\GeocodeSweep(
    $db,
    new BetterCal\Domain\Geocode(
        $db,
        $workerGeocoderTransport = new BetterCal\Infra\PoliciedGeocoderTransport($db),
        BetterCal\Domain\PlaceProviders::pin($cfg['places'], $workerGeocoderTransport),
        BetterCal\Domain\PlaceProviders::isOff($cfg['places'], 'lookup'),
    ),
    new BetterCal\Domain\Settings($db)
);
$systemHealth = new BetterCal\Domain\SystemHealth($db);
$emailSender = new EmailSender($cfg);
$updates = new BetterCal\Domain\Updates($db, $cfg);

// Job types reported to system_health at the job level, with the label a
// person sees. feed_poll is reported per calendar by Feeds::poll and
// plugin_job per plugin by the plugin runner, so neither is listed: one bad
// feed must not read as "feed polling is broken".
const HEALTH_JOB_LABELS = [
    'filter_eval' => 'Prompt filter evaluation',
    'rank_events' => 'Event ranking',
    'mail_ingest' => 'Mail ingest',
    'reminder_scan' => 'Reminder scan',
    'activity_prune' => 'Activity retention',
    'geocode_sweep' => 'Geocoding',
    'system_alerts' => 'Alert emails',
    'duplicate_scan' => 'Duplicate detection',
    'update_check' => BetterCal\Domain\Updates::HEALTH_LABEL,
];

$started = time();
try {
    // Maintenance may have started after the startup check, before this lock.
    if (BetterCal\Support\Maintenance::active($cfg['app_root'])) {
        exit(0);
    }
    if (BetterCal\Infra\PrivateFiles::pending($cfg)) {
        foreach (BetterCal\Infra\PrivateFiles::secure($cfg) as $line) {
            echo bc_ts() . " private_files $line\n";
            if (str_starts_with($line, "Couldn't")) {
                error_log('Better-Cal worker: ' . $line);
            }
        }
    }
    BetterCal\Domain\WorkerWatch::ran($systemHealth);
    foreach ($queue->reapStalled() as $stalledId) {
        echo bc_ts() . " job $stalledId reaped: stuck in running, retried or failed\n";
    }
    bc_enqueue_due_polls($db, $queue);
    bc_enqueue_recurring($db, $queue, $cfg, $geocodeSweep);

    while (time() - $started < MAX_RUNTIME_SECONDS) {
        if (BetterCal\Support\Maintenance::active($cfg['app_root'])) {
            break;
        }
        $job = $queue->claimNext();
        if ($job === null) {
            break;
        }
        $payload = json_decode((string) ($job['payload_json'] ?? '{}'), true) ?: [];
        try {
            switch ((string) $job['type']) {
                case 'feed_poll':
                    $calendarId = (int) ($payload['calendarId'] ?? 0);
                    $imported = $feeds->poll($calendarId);
                    echo bc_ts() . " feed_poll calendar=$calendarId imported=$imported\n";
                    break;
                case 'filter_eval':
                    $filterId = isset($payload['filterId']) ? (int) $payload['filterId'] : null;
                    $eventIds = isset($payload['eventIds']) && is_array($payload['eventIds'])
                        ? array_map('intval', $payload['eventIds'])
                        : null;
                    $calendarId = isset($payload['calendarId']) ? (int) $payload['calendarId'] : null;
                    $evaluated = $promptEval->run($filterId, $eventIds, $calendarId);
                    echo bc_ts() . ' filter_eval'
                        . ($filterId !== null ? " filter=$filterId" : '')
                        . ($eventIds !== null ? ' events=' . count($eventIds) : '')
                        . ($calendarId !== null ? " calendar=$calendarId" : '')
                        . " evaluated=$evaluated\n";
                    break;
                case 'google_move':
                    // Moving a calendar to Google (#55): up to 40 seconds of
                    // uploading per run; an unfinished move queues itself again.
                    $moveId = (int) ($payload['moveId'] ?? 0);
                    $googleAuth = new BetterCal\Domain\GoogleAuth($db, $cfg);
                    $mover = new BetterCal\Domain\GoogleMove($db, $googleAuth, new BetterCal\Domain\GoogleWriter($db, $googleAuth, $feeds), $feeds, $undo, $queue);
                    $result = $mover->run($moveId, 40);
                    if ($result === BetterCal\Domain\GoogleMove::RESULT_MORE) {
                        $queue->expediteGoogleMove($moveId);
                    } elseif ($result === BetterCal\Domain\GoogleMove::RESULT_BUSY) {
                        // The browser request may own the short first lease.
                        // Keep one recovery job so a killed PHP request cannot
                        // strand the move after its lease expires.
                        $queue->enqueue('google_move', ['moveId' => $moveId], Time::nowUtc()->modify('+2 minutes'));
                    }
                    echo bc_ts() . " google_move move=$moveId $result\n";
                    break;
                case 'duplicate_scan':
                    // One slice; at the end of a pass, its health line
                    // (Duplicates::workerSlice).
                    $run = (new BetterCal\Domain\Duplicates($db))->workerSlice($payload, $systemHealth);
                    $dup = $run['slice'];
                    if ($run['next'] !== null) {
                        // One slice per worker minute. This leaves room for
                        // reminders, mail and feed jobs even when a calendar
                        // needs many duplicate-detection pages.
                        $queue->enqueue('duplicate_scan', $run['next'], Time::nowUtc()->modify('+1 minute'));
                    }
                    echo bc_ts() . " duplicate_scan linked={$dup['linked']} possible={$dup['possible']}"
                        . " rows={$dup['rows']} comparisons={$dup['comparisons']}"
                        . ($dup['more'] ? ' continued=1' : '')
                        . ($dup['throttled'] ? ' slice_full=1' : '')
                        . ($run['skipped'] !== [] ? ' left_out=' . implode(',', array_keys($run['skipped'])) : '') . "\n";
                    break;
                case 'rank_events':
                    $scored = $ranking->run();
                    echo bc_ts() . " rank_events scored=$scored\n";
                    break;
                case 'mail_ingest':
                    $fetcher = new MailFetcher($cfg);
                    if ($fetcher->isConfigured()) {
                        $ingest = new MailIngest($db, $eventsDomain, $llm);
                        $uid = (int) ($db->scalar('SELECT id FROM users ORDER BY id LIMIT 1') ?? 0);
                        $tzRow = $db->scalar('SELECT settings_json FROM users ORDER BY id LIMIT 1');
                        $tzSettings = is_string($tzRow) ? (json_decode($tzRow, true) ?: []) : [];
                        $tz = is_string($tzSettings['tz'] ?? null) && $tzSettings['tz'] !== '' ? $tzSettings['tz'] : 'UTC';
                        $hereTz = \BetterCal\Infra\LlmGateway::validZone($tzSettings['hereTz'] ?? null);
                        $ingest->recoverInterrupted($uid);
                        $ingest->pruneReceipts();
                        $done = 0;
                        // begin/abort: a message is recorded as started before its
                        // body is downloaded, so one that crashes the worker is not
                        // walked into again on the next run (see MailFetcher).
                        foreach ($fetcher->fetchUnseen(
                            10,
                            $ingest->beginTransport(...),
                            $ingest->identifyTransport(...),
                            $ingest->abortTransport(...),
                            fn(string $key, array $envelope, string $reason) => $ingest->failTransport($uid, $key, $envelope, $reason),
                        ) as $msg) {
                            $r = $ingest->ingestMessage($uid, $msg, $tz, $hereTz);
                            // A held change waits for a decision, and the
                            // owner is not looking at the queue: tell them. One
                            // notification tag per existing meeting; new
                            // invitations share a queue tag so a burst replaces
                            // the prior notice instead of buzzing repeatedly.
                            if ($r['outcome'] === 'held') {
                                try {
                                    $isNewInvitation = $r['eventId'] === null;
                                    $heldTitle = $isNewInvitation
                                        ? 'an emailed invitation'
                                        : (string) ($db->scalar('SELECT title FROM events WHERE id = ?', [(int) $r['eventId']]) ?? 'an invitation');
                                    (new \BetterCal\Infra\Notifier($db, $cfg))->send(
                                        $uid,
                                        $isNewInvitation ? 'New emailed event to review' : 'An organizer changed "' . $heldTitle . '"',
                                        $isNewInvitation
                                            ? 'It has not been added to your calendar. Review it to add or dismiss.'
                                            : 'Nothing has changed on your calendar yet. Review it to accept or dismiss.',
                                        '/review',
                                        $isNewInvitation ? 'review-new-invitation' : 'review-' . (int) $r['eventId']
                                    );
                                } catch (\Throwable $e) {
                                    echo bc_ts() . ' mail_ingest notify failed: ' . $e->getMessage() . "\n";
                                }
                            }
                            echo bc_ts() . ' mail_ingest msg=' . substr($msg['messageId'], 0, 40)
                                . ' tier=' . ($r['tier'] ?? '-') . ' outcome=' . $r['outcome']
                                . ($r['error'] !== null ? ' reason=' . str_replace(["\r", "\n"], ' ', (string) $r['error']) : '')
                                . "\n";
                            $done++;
                        }
                        if ($done === 0) {
                            echo bc_ts() . " mail_ingest idle\n";
                        }
                    }
                    break;
                case 'reminder_scan':
                    $cursor = isset($payload['cursor']) && is_array($payload['cursor']) ? $payload['cursor'] : [];
                    try {
                        $scanNow = isset($payload['scanNow']) && is_string($payload['scanNow'])
                            ? Time::fromDb($payload['scanNow'])
                            : Time::nowUtc();
                    } catch (\Throwable) {
                        $scanNow = Time::nowUtc();
                    }
                    $cycleId = isset($payload['cycleId']) && is_string($payload['cycleId'])
                        ? substr($payload['cycleId'], 0, 40)
                        : bin2hex(random_bytes(12));
                    $result = $reminders->scan($scanNow, $cursor + ['cycleId' => $cycleId]);
                    if ($result['more'] && is_array($result['cursor'])) {
                        // Continue promptly inside this worker's 50-second
                        // envelope. If it runs out, the pending slice resumes
                        // next minute. The stable cycle clock prevents later
                        // slices from aging past the reminder grace window;
                        // notified_instances key makes replay after a crash
                        // safe, and the durable cursor prevents a dense prefix
                        // from starving later reminders.
                        $queue->enqueue('reminder_scan', [
                            'cycleId' => $cycleId,
                            'scanNow' => Time::toDb($scanNow),
                            'cursor' => $result['cursor'],
                        ]);
                    }
                    echo bc_ts() . ' reminder_scan sent=' . $result['sent'] . ' failed=' . $result['failed']
                        . ' emailed=' . ($result['emailed'] ?? 0)
                        . ' email_suppressed=' . ($result['emailSuppressed'] ?? 0)
                        . ($result['more'] ? ' continued=1' : '') . "\n";
                    break;
                case 'plugin_job':
                    // Plugin code runs ONLY here (and in explicit settings
                    // validation): budgeted, health-recorded, circuit-broken.
                    $payload = json_decode((string) $job['payload_json'], true) ?: [];
                    $uidP = (int) ($payload['userId'] ?? ($db->scalar('SELECT id FROM users ORDER BY id LIMIT 1') ?? 0));
                    $r = $pluginsDomain->runJob($uidP, (string) ($payload['plugin'] ?? ''), (string) ($payload['job'] ?? ''), isset($payload['calendarId']) ? (int) $payload['calendarId'] : null);
                    echo bc_ts() . ' plugin_job ' . ($payload['plugin'] ?? '?') . '/' . ($payload['job'] ?? '?')
                        . ' outcome=' . $r['outcome'] . (isset($r['durationMs']) ? ' ' . $r['durationMs'] . 'ms' : '')
                        . ($r['error'] !== null ? ' error=' . $r['error'] : '') . "\n";
                    break;
                case 'system_alerts':
                    // A failing place search service nothing else asks (one
                    // standing behind another) gets a plain query now and
                    // then, so its row recovers when it does.
                    $rechecked = BetterCal\Domain\PlaceProviders::recheck(
                        $cfg['places'],
                        $db->all("SELECT subject, last_failed_at FROM system_health WHERE status = 'failing' AND subject LIKE 'geocoder:%'"),
                        $workerGeocoderTransport,
                        time(),
                    );
                    if ($rechecked !== []) {
                        echo bc_ts() . ' system_alerts rechecked=' . implode(',', $rechecked) . "\n";
                    }
                    $r = $systemHealth->sweepAlerts($emailSender, $cfg['alert_email'] ?? null, BetterCal\Domain\PlaceProviders::healthSubjects($cfg['places']));
                    if ($r['failureEmails'] + $r['recoveryEmails'] > 0 || $r['skipped'] !== null) {
                        echo bc_ts() . " system_alerts failure_emails={$r['failureEmails']} recovery_emails={$r['recoveryEmails']}"
                            . ($r['skipped'] !== null ? " skipped={$r['skipped']}" : '') . "\n";
                    }
                    break;
                case 'geocode_sweep':
                    // Queued only with something to place (bc_enqueue_recurring).
                    $r = $geocodeSweep->run();
                    echo bc_ts() . " geocode_sweep groups={$r['groups']} lookups={$r['lookups']} resolved={$r['resolved']}"
                        . " unplaced={$r['unplaced']}" . ($r['transient'] ? ' transient=1' : '') . " in {$r['seconds']}s\n";
                    break;
                case 'activity_prune':
                    $result = (new BetterCal\Domain\Activity($db))->prune();
                    $modelAdmissions = (new BetterCal\Domain\ModelAdmission($db))->prune();
                    $externalAdmissions = (new BetterCal\Domain\ExternalActionAdmission($db))->prune();
                    $httpCache = BetterCal\Plugin\PluginHost::pruneHttpCache($db);
                    // The CalDAV journal's rows no sync reads (ChangeLog::pruneSuperseded).
                    $davChanges = BetterCal\Dav\ChangeLog::pruneSuperseded($db);
                    echo bc_ts() . ' activity_prune cleared=' . $result['snapshotsCleared']
                        . ' deleted=' . $result['deleted'] . ' plugin_rows=' . $result['pluginRowsForgotten'] . ' model_admissions=' . $modelAdmissions
                        . ' external_action_admissions=' . $externalAdmissions . ' http_cache=' . $httpCache . ' dav_changes=' . $davChanges . "\n";
                    break;
                case 'update_check':
                    $result = $updates->check(true);
                    echo bc_ts() . ' update_check latest=' . ($result['latest_version'] ?? 'none') . "\n";
                    break;
                default:
                    throw new \RuntimeException('Unknown job type: ' . $job['type']);
            }
            $queue->markDone((int) $job['id']);
            if (isset(HEALTH_JOB_LABELS[(string) $job['type']])) {
                $systemHealth->recordOk('job:' . $job['type'], 'job', null, HEALTH_JOB_LABELS[(string) $job['type']]);
            }
        } catch (\Throwable $e) {
            if ((string) $job['type'] === 'feed_poll'
                && $e instanceof BetterCal\Http\HttpError
                && $e->errorCode === 'subscription_authorization_revoked'
            ) {
                // This is a durable security stop, not a transient fetch
                // failure. Complete the stale queued job without retries.
                $queue->markDone((int) $job['id']);
                echo bc_ts() . ' feed_poll skipped: ' . $e->getMessage() . "\n";
            } else {
                // A failed feed poll is tried again soon only when the
                // failure may pass in minutes (Feeds::retriesSoon); otherwise
                // the calendar's next interval polls it again.
                $queue->markFailed($job, $e->getMessage(), (string) $job['type'] !== 'feed_poll' || Feeds::retriesSoon($e));
                if (isset(HEALTH_JOB_LABELS[(string) $job['type']])) {
                    $systemHealth->recordFailure('job:' . $job['type'], 'job', null, HEALTH_JOB_LABELS[(string) $job['type']], $e->getMessage());
                }
                fwrite(STDERR, bc_ts() . ' job ' . $job['id'] . ' (' . $job['type'] . ') failed: ' . $e->getMessage() . "\n");
                error_log('Better-Cal worker: job ' . $job['id'] . ' (' . $job['type'] . ') failed: ' . $e->getMessage());
            }
        }
    }

    $queue->prune();
} finally {
    $db->run('SELECT RELEASE_LOCK(?)', [WORKER_LOCK]);
}

/** Enqueue feed_poll jobs for subscribed calendars whose poll interval has elapsed. */
function bc_enqueue_due_polls(Db $db, JobQueue $queue): void
{
    $due = $db->all(
        "SELECT c.id FROM calendars c
         LEFT JOIN google_accounts ga ON ga.id = c.google_account_id
         LEFT JOIN api_tokens creator_token ON creator_token.id = c.created_by_token_id AND creator_token.user_id = c.user_id
         WHERE c.kind = 'subscribed'
           AND ((COALESCE(c.provider, 'ics') <> 'google' AND c.source_url IS NOT NULL
                 AND (c.subscription_authority = 'owner'
                      OR (c.subscription_authority = 'token' AND creator_token.id IS NOT NULL
                          AND (creator_token.expires_at IS NULL OR creator_token.expires_at > ?))))
                OR (c.provider = 'google' AND ga.reauth_required_at IS NULL))
           AND (c.last_polled_at IS NULL
                OR c.last_polled_at <= DATE_SUB(?, INTERVAL poll_interval_minutes MINUTE))",
        [Time::nowDb(), Time::nowDb()]
    );
    foreach ($due as $row) {
        $calendarId = (int) $row['id'];
        if (!$queue->hasActiveFeedPoll($calendarId)) {
            $queue->enqueue('feed_poll', ['calendarId' => $calendarId]);
        }
    }
}

/**
 * The routine jobs, each queued once per its interval and only where it can
 * do something here (#292): a job whose service this server has not set up,
 * or which has nothing to work on, is not queued at all. "Recently created"
 * (any status) gates re-enqueue, so failed runs still respect their own
 * backoff instead of piling up. Feed polls and plugin jobs are queued by
 * what is due (bc_enqueue_due_polls, Plugins::dueJobs); a duplicate scan or
 * a reminder scan continues itself while it has more.
 */
function bc_enqueue_recurring(Db $db, JobQueue $queue, array $cfg, BetterCal\Domain\GeocodeSweep $geocodeSweep): void
{
    $model = static fn(): bool => (new LlmGateway($cfg))->isConfigured();
    // Ranking and prompt filters ask the model; without one they do nothing.
    $queue->enqueueIfStale('rank_events', 'PT1H', canRun: $model);
    $queue->enqueueIfStale('filter_eval', 'P1D', canRun: $model);
    // A dense reminder cycle carries a durable cursor across jobs. Never seed
    // another root while any slice is pending/running: parallel cursor chains
    // would repeatedly rescan the prefix and grow the priority queue.
    if (!$queue->hasPending('reminder_scan')) {
        $now = Time::nowUtc();
        $queue->enqueueIfStale('reminder_scan', 'PT50S', [
            'cycleId' => bin2hex(random_bytes(12)),
            'scanNow' => Time::toDb($now),
        ]);
    }
    // Mail ingest polls the calendar@ mailbox every ~2 minutes, when there is one.
    $queue->enqueueIfStale('mail_ingest', 'PT2M', canRun: static fn(): bool => (new MailFetcher($cfg))->isConfigured());
    // Activity retention: snapshots kept 7 days, log rows 90 (docs/api-contract.md).
    // Also expired rows of the shared HTTP cache (plugin fetches, event pages)
    // and the CalDAV journal's rows a newer row of their object supersedes.
    $queue->enqueueIfStale('activity_prune', 'P1D');
    // Coordinates for anything with an address and none yet, upcoming first:
    // not when looking places up is turned off (BETTERCAL_PLACE_SEARCH=off),
    // nor when nothing is waiting to be placed.
    $queue->enqueueIfStale('geocode_sweep', 'PT50S', canRun: static fn(): bool
        => !BetterCal\Domain\PlaceProviders::isOff($cfg['places'], 'lookup') && $geocodeSweep->hasCandidates());
    // Alert emails: ten minutes, so a broken SMTP is one failed attempt per
    // ten minutes rather than per minute. The decision of WHAT to email is
    // SystemHealth::shouldAlert; this is only how often it is asked. Queued
    // with no mail set up too: the same pass forgets the health rows of feeds
    // and devices that are gone and asks a failing place search again.
    $queue->enqueueIfStale('system_alerts', 'PT10M');
    // The same event arriving twice (#9). Feeds poll every few minutes at
    // most, so a duplicate shows as one within ten.
    $queue->enqueueIfStale('duplicate_scan', 'PT10M');
    // Release metadata is small and changes infrequently. Once a day keeps
    // self-hosted installs informed without turning ordinary use into GitHub
    // traffic.
    $queue->enqueueIfStale('update_check', 'P1D');

    // Plugin jobs: manifests declare intervals; staleness is judged from
    // plugin_runs (a failing job still respects its interval). Cap per tick.
    $duePlugin = (new BetterCal\Domain\Plugins($db))->dueJobs();
    $userId = (int) ($db->scalar('SELECT id FROM users ORDER BY id LIMIT 1') ?? 0);
    $newPluginJobs = 0;
    foreach ($duePlugin as $dj) {
        $admitted = $queue->enqueuePluginJobs($userId, (string) $dj['plugin'], [(string) $dj['job']]);
        $newPluginJobs += count($admitted['queued']);
        if ($newPluginJobs >= 4) {
            break;
        }
    }
}

function bc_ts(): string
{
    return (new DateTimeImmutable('now'))->format('Y-m-d\TH:i:sP');
}
