<?php

declare(strict_types=1);

namespace BetterCal\Domain;

/** Token-safe diagnostics are assembled from recognized facts, never raw errors. */
final class HealthDiagnostics
{
    public static function error(?string $error): ?string
    {
        if ($error === null || $error === '') return null;
        $reason = 'Operation failed';
        if (($status = self::httpStatus($error)) !== null) {
            $reason = 'HTTP ' . $status;
        } elseif (self::timedOut($error)) {
            $reason = 'Request timed out';
        } elseif (preg_match('/\b(resolve|resolution|DNS)\b/i', $error)) {
            $reason = 'Host lookup failed';
        } elseif (preg_match('/\b(certificate|TLS|SSL)\b/i', $error)) {
            $reason = 'Secure connection failed';
        }
        if (preg_match('~https?://[^\s<>"\x27]+~i', $error, $url)) {
            $host = parse_url($url[0], PHP_URL_HOST);
            if (is_string($host) && strlen($host) <= 253 && preg_match('/^[a-z0-9.-]+$/iD', $host)) {
                $reason .= ' at ' . $host;
            }
        }
        return $reason . '. Sign in with a browser for full details.';
    }

    /**
     * Whether this process caches compiled PHP (OPcache). Read in the web
     * process the health answer is served by, since the command line has a
     * setting of its own (opcache.enable_cli) and says nothing about it.
     * The extension's own status where it may be asked (opcache.restrict_api
     * can refuse it), else the setting this kind of process reads.
     */
    public static function opcache(): bool
    {
        if (!extension_loaded('Zend OPcache')) {
            return false;
        }
        $status = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
        if (is_array($status)) {
            return !empty($status['opcache_enabled']);
        }
        return filter_var(ini_get(PHP_SAPI === 'cli' ? 'opcache.enable_cli' : 'opcache.enable'), FILTER_VALIDATE_BOOL);
    }

    /** The HTTP error status a failure's words name (an answer of 400 to 599), or null. */
    public static function httpStatus(string $error): ?int
    {
        return preg_match('/\bHTTP[ :]+([45][0-9]{2})\b/i', $error, $m) === 1 ? (int) $m[1] : null;
    }

    /** Whether a failure's words say no answer came in time. */
    public static function timedOut(string $error): bool
    {
        return preg_match('/\b(timed out|timeout|deadline)\b/i', $error) === 1;
    }

    public static function forToken(array $health): array
    {
        unset($health['cron']['command'], $health['cron']['line'], $health['emailAlerts']['systemTo'], $health['emailAlerts']['accountTo']);
        foreach ($health['rows'] as &$row) {
            unset($row['endpointHash']);
            $row['lastError'] = self::error($row['lastError'] ?? null);
            if (($row['kind'] ?? '') === 'push') {
                $row['label'] = 'Push delivery';
                $row['subject'] = 'push';
            }
        }
        unset($row);
        return $health;
    }
}
