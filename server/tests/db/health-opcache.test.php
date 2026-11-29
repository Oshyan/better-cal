<?php

declare(strict_types=1);

// The health answer says whether the web server's PHP caches compiled code
// (OPcache, #291), read in the process that serves the answer: php-cgi
// running server/public/index.php as a web server would, once with OPcache
// on and once with it off, while this command-line process has its own
// setting. It calls nothing under server/src to say what is right: the
// expectation is the setting each request was started with.

use BetterCal\Infra\Db;

return static function (Db $db): void {
    $phpCgi = null;
    foreach ([dirname(PHP_BINARY) . '/php-cgi', trim((string) shell_exec('command -v php-cgi 2>/dev/null'))] as $c) {
        if ($c !== '' && is_executable($c)) {
            $phpCgi = $c;
            break;
        }
    }
    check('health opcache: php-cgi is here to serve the requests', $phpCgi !== null, 'no php-cgi beside ' . PHP_BINARY . ' or on PATH');
    if ($phpCgi === null) {
        return;
    }
    $public = dirname(__DIR__, 2) . '/public';
    $u = freshUser($db);
    $session = 'sample-opcache-' . bin2hex(random_bytes(8));
    $db->run('INSERT INTO sessions (token_hash, user_id, csrf, expires_at, authenticated_at) VALUES (?, ?, ?, ?, NOW())', [hash('sha256', $session), $u, bin2hex(random_bytes(16)), '2099-01-01 00:00:00']);
    $health = static function (string $opcache) use ($phpCgi, $public, $session): mixed {
        $env = [
            'BETTERCAL_DB_DSN' => (string) getenv('BC_TEST_DSN'),
            'BETTERCAL_DB_USER' => (string) getenv('BC_TEST_DB_USER'),
            'BETTERCAL_DB_PASS' => (string) getenv('BC_TEST_DB_PASS'),
            'BETTERCAL_SESSION_SECRET' => (string) getenv('BETTERCAL_SESSION_SECRET'),
            'BETTERCAL_BASE_URL' => 'http://calendar.example.test',
            'PATH' => (string) getenv('PATH'), 'TZ' => 'UTC',
            'GATEWAY_INTERFACE' => 'CGI/1.1', 'SERVER_PROTOCOL' => 'HTTP/1.1', 'SERVER_SOFTWARE' => 'bc-health-opcache',
            'SERVER_NAME' => 'calendar.example.test', 'SERVER_PORT' => '80', 'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/api/v1/system/health', 'QUERY_STRING' => '',
            'SCRIPT_FILENAME' => $public . '/index.php', 'SCRIPT_NAME' => '/index.php', 'DOCUMENT_ROOT' => $public,
            'REDIRECT_STATUS' => '200', 'HTTP_HOST' => 'calendar.example.test', 'CONTENT_LENGTH' => '0',
            'HTTP_COOKIE' => 'bc_session=' . $session,
        ];
        $proc = proc_open([$phpCgi, '-d', 'display_errors=0', '-d', 'log_errors=0', '-d', 'cgi.force_redirect=1', '-d', 'opcache.enable=' . $opcache],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $public, $env);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        $json = json_decode((string) (preg_split("/\r?\n\r?\n/", $out, 2)[1] ?? ''), true);
        return is_array($json) ? ($json['opcache'] ?? 'missing') : 'no answer: ' . substr($out, 0, 200);
    };

    scenario('health opcache: the web process says what it runs with', function () use ($health): void {
        checkEq('health opcache: a web process with OPcache on answers true, one with it off false, whatever the command line has',
            [true, false], [$health('1'), $health('0')]);
    });
};
