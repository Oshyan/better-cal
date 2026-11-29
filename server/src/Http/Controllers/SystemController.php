<?php

declare(strict_types=1);

namespace BetterCal\Http\Controllers;

use BetterCal\Domain\PushSubscriptions;
use BetterCal\Domain\Settings;
use BetterCal\Domain\SystemHealth;
use BetterCal\Http\HttpError;
use BetterCal\Http\Request;
use BetterCal\Http\Response;
use BetterCal\Infra\EmailSender;
use BetterCal\Infra\Setup;
use BetterCal\Infra\PrivateFilesCheck;

/**
 * GET /system/health — is background work working, for the Settings panel and boot notices;
 * POST /system/client-event — a start that never finished;
 * GET /system/private-files and POST /system/private-files/check — can the private files be downloaded (#142).
 */
final class SystemController
{
    public function __construct(
        private readonly SystemHealth $health,
        private readonly PushSubscriptions $subscriptions,
        private readonly EmailSender $email,
        private readonly array $cfg,
    ) {
    }

    /**
     * POST /system/client-event {kind:"boot-stalled", at, file?}: a start of
     * the app on this browser that never reached its first render (a white
     * screen), reported by the next start that did. One line in the server's
     * error log, beside the access log of that moment; nothing is stored.
     * Everything is validated to a fixed shape, so no client text reaches the
     * log as written. A signed-in browser only: it describes that browser.
     */
    public function clientEvent(Request $req): Response
    {
        $req->requireSession('Reporting a start of this browser');
        if (($req->body['kind'] ?? null) !== 'boot-stalled') {
            throw HttpError::badRequest('kind must be boot-stalled');
        }
        $at = self::recentInstant($req->body['at'] ?? null);
        if ($at === null) {
            throw HttpError::badRequest('at must be a time within the last 30 days');
        }
        $file = $req->body['file'] ?? null;
        if ($file !== null && (!is_string($file) || preg_match('~^/assets/[A-Za-z0-9/._-]{1,200}$~', $file) !== 1)) {
            throw HttpError::badRequest('file must be an app asset path');
        }
        error_log(sprintf(
            '[Better-Cal] client: a start of the app for user %d did not finish (began %s; %s)',
            (int) $req->user['id'],
            $at->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d\TH:i:s.vP'),
            $file !== null ? 'loading ' . $file . ' failed' : 'no file failed outright, so a download likely hung',
        ));
        return Response::json(['ok' => true]);
    }

    /** An ISO 8601 instant no older than 30 days and not in the future (a day of clock skew allowed). Pure. */
    public static function recentInstant(mixed $raw): ?\DateTimeImmutable
    {
        if (!is_string($raw) || strlen($raw) > 40 || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/', $raw) !== 1) {
            return null;
        }
        try {
            $t = new \DateTimeImmutable($raw);
        } catch (\Exception) {
            return null;
        }
        $now = time();
        return $t->getTimestamp() <= $now + 86400 && $t->getTimestamp() >= $now - 30 * 86400 ? $t : null;
    }

    /** POST /system/worker-off: the owner turned the worker off on purpose; no warnings until it runs again. */
    public function workerOff(Request $req): Response
    {
        $req->requireSession('Turning the background worker off');
        \BetterCal\Domain\WorkerWatch::turnOff($this->health->db(), $req->cookies[\BetterCal\Domain\Auth::COOKIE] ?? null);
        return Response::json(['worker' => \BetterCal\Domain\WorkerWatch::state($this->health->db())]);
    }

    /** The last private-files check (null when it has never run), and the seconds until "Check now" may run. */
    public function privateFiles(Request $req): Response
    {
        $req->requireSession('Reading the private-files check');
        $root = (string) $this->cfg['app_root'];
        return Response::json(['result' => PrivateFilesCheck::last($root), 'wait' => PrivateFilesCheck::wait($root)] + $this->backupReadiness())
            ->withHeader('Cache-Control', 'no-store');
    }

    /** Run the check now: at most once a minute, since it asks other servers. */
    public function checkPrivateFiles(Request $req): Response
    {
        $req->requireSession('Checking the private files');
        $root = (string) $this->cfg['app_root'];
        $wait = PrivateFilesCheck::wait($root);
        if ($wait > 0) {
            throw new HttpError('too_soon', "It was checked moments ago; try again in $wait seconds.", 429);
        }
        @set_time_limit(60);
        $result = PrivateFilesCheck::run($this->cfg);
        return Response::json(['result' => $result, 'wait' => PrivateFilesCheck::COOLDOWN_SECONDS] + $this->backupReadiness())
            ->withHeader('Cache-Control', 'no-store');
    }

    /** Current local state, independent of the cached web-exposure probe. */
    private function backupReadiness(): array
    {
        $warning = (string) ($this->cfg['session_secret'] ?? '') === '' ? [
            'message' => \BetterCal\Infra\DbBackup::missingSecretMessage(),
            'settingsLine' => \BetterCal\Infra\DbBackup::newSecretLine(),
        ] : null;
        $storage = [];
        try {
            (new \BetterCal\Infra\Updater($this->cfg['app_root']))->backupDir();
            $cache = $this->cfg['app_root'] . '/.runtime-cache';
            if (is_dir($cache) || is_link($cache)) {
                \BetterCal\Infra\PrivatePath::check($cache, true);
                \BetterCal\Infra\PrivatePath::check($cache . '/exports', true, true);
                if (!is_writable($cache)) {
                    $storage[] = 'Private export storage is not writable by Better-Cal.';
                }
            } elseif (!is_writable($this->cfg['app_root'])) {
                $storage[] = 'Better-Cal cannot create its private export storage.';
            }
        } catch (\Throwable $e) {
            $storage[] = 'Private storage needs attention: ' . $e->getMessage();
        }
        return ['backupWarning' => $warning, 'storageWarnings' => $storage];
    }

    public function health(Request $req): Response
    {
        $userId = (int) $req->user['id'];
        $rows = $this->health->snapshot($userId);
        // The client tells a push row is THIS device by hashing its local
        // endpoint. Never serialize the raw delivery capability merely so a
        // browser can compare identities.
        $endpointHashes = [];
        foreach ($this->subscriptions->forUser($userId) as $sub) {
            $endpointHashes['push:' . $sub['id']] = (string) $sub['endpoint_hash'];
        }
        // A place search service not in use (turned off, or replaced) is no
        // longer news, whatever its last state; the weather service isn't one.
        $places = \BetterCal\Domain\PlaceProviders::healthSubjects($this->cfg['places'] ?? []);
        $rows = array_values(array_filter($rows, static fn(array $r): bool => !str_starts_with((string) $r['subject'], 'geocoder:')
            || $r['subject'] === 'geocoder:open-meteo' || in_array($r['subject'], $places, true)));
        // Work that isn't happening by design reads as such, not as "ok":
        // turned off by the owner, or a service this server never set up.
        $worker = \BetterCal\Domain\WorkerWatch::state($this->health->db());
        $notSetUp = 'not set up';
        $off = [
            'worker' => $worker['state'] === 'off' ? 'off' : null,
            'job:geocode_sweep' => \BetterCal\Domain\PlaceProviders::isOff($this->cfg['places'] ?? [], 'lookup') ? 'off' : null,
            'job:mail_ingest' => (new \BetterCal\Infra\MailFetcher($this->cfg))->isConfigured() ? null : $notSetUp,
            'job:filter_eval' => (new \BetterCal\Infra\LlmGateway($this->cfg))->isConfigured() ? null : $notSetUp,
            'job:rank_events' => (new \BetterCal\Infra\LlmGateway($this->cfg))->isConfigured() ? null : $notSetUp,
            'job:system_alerts' => $this->email->isConfigured() ? null : $notSetUp,
        ];
        foreach ($rows as &$r) {
            $r['off'] = $r['status'] === 'failing' ? null : ($off[$r['subject']] ?? null);
            if ($r['kind'] === 'push') {
                $r['endpointHash'] = $endpointHashes[$r['subject']] ?? null;
            }
        }
        unset($r);
        $alertTo = (string) ($this->cfg['alert_email'] ?? '');
        // From the signed-in user's own row, as the worker reads it for the
        // emails (SystemHealth::userDestination); without a database here an
        // address set by an API token shows as the account address.
        $stored = is_string($req->user['settings_json'] ?? null) ? json_decode((string) $req->user['settings_json'], true) : null;
        $accountTo = Settings::notifyDestination(Settings::withDefaults(is_array($stored) ? $stored : []), (string) ($req->user['email'] ?? ''));
        $root = (string) $this->cfg['app_root'];
        $php = Setup::workerPhp($root);
        $result = [
            'rows' => $rows,
            // running, never, off or stopped (Domain\WorkerWatch::state).
            'worker' => $worker,
            // The last private-files verdict, for the attention dot (null before the first check).
            'privateFiles' => PrivateFilesCheck::last($root)['status'] ?? null,
            'backupsReady' => (string) ($this->cfg['session_secret'] ?? '') !== '',
            // Whether the web server's PHP caches compiled code (docs/install.md).
            'opcache' => \BetterCal\Domain\HealthDiagnostics::opcache(),
            // The worker's cron job as this server needs it now (Setup::workerPhp).
            'cron' => [
                'command' => Setup::cronCommand($root, $php['php']),
                'line' => Setup::cronLine($root, $php['php']),
                'followsServerPhp' => $php['follows'],
            ],
            'emailAlerts' => [
                'configured' => $this->email->isConfigured(),
                // Per-user subjects go where the user's reminders go (Settings
                // "Send email to", else the account address); system-wide ones
                // to BETTERCAL_ALERT_EMAIL when set, else the same.
                'systemTo' => $alertTo !== '' ? $alertTo : $accountTo,
                'accountTo' => $accountTo,
            ],
        ];
        return Response::json($req->authMethod === 'token' ? \BetterCal\Domain\HealthDiagnostics::forToken($result) : $result);
    }
}
