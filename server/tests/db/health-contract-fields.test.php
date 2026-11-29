<?php

declare(strict_types=1);

// docs/api-contract.md names every field of the health answer
// (GET /system/health): the answer is served by php-cgi running
// server/public/index.php as a web server would, and its top-level keys
// are compared with the ones the contract's line for it lists, both ways.
// It calls nothing under server/src to say what is right: the document's
// line is the expectation.

use BetterCal\Infra\Db;

return static function (Db $db): void {
    $phpCgi = null;
    foreach ([dirname(PHP_BINARY) . '/php-cgi', trim((string) shell_exec('command -v php-cgi 2>/dev/null'))] as $c) {
        if ($c !== '' && is_executable($c)) {
            $phpCgi = $c;
            break;
        }
    }
    check('health contract: php-cgi is here to serve the request', $phpCgi !== null, 'no php-cgi beside ' . PHP_BINARY . ' or on PATH');
    if ($phpCgi === null) {
        return;
    }
    $public = dirname(__DIR__, 2) . '/public';
    $u = freshUser($db);
    $session = 'sample-health-' . bin2hex(random_bytes(8));
    $db->run('INSERT INTO sessions (token_hash, user_id, csrf, expires_at, authenticated_at) VALUES (?, ?, ?, ?, NOW())', [hash('sha256', $session), $u, bin2hex(random_bytes(16)), '2099-01-01 00:00:00']);
    $env = [
        'BETTERCAL_DB_DSN' => (string) getenv('BC_TEST_DSN'),
        'BETTERCAL_DB_USER' => (string) getenv('BC_TEST_DB_USER'),
        'BETTERCAL_DB_PASS' => (string) getenv('BC_TEST_DB_PASS'),
        'BETTERCAL_SESSION_SECRET' => (string) getenv('BETTERCAL_SESSION_SECRET'),
        'BETTERCAL_BASE_URL' => 'http://calendar.example.test',
        'PATH' => (string) getenv('PATH'), 'TZ' => 'UTC',
        'GATEWAY_INTERFACE' => 'CGI/1.1', 'SERVER_PROTOCOL' => 'HTTP/1.1', 'SERVER_SOFTWARE' => 'bc-health-contract',
        'SERVER_NAME' => 'calendar.example.test', 'SERVER_PORT' => '80', 'REMOTE_ADDR' => '127.0.0.1',
        'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/api/v1/system/health', 'QUERY_STRING' => '',
        'SCRIPT_FILENAME' => $public . '/index.php', 'SCRIPT_NAME' => '/index.php', 'DOCUMENT_ROOT' => $public,
        'REDIRECT_STATUS' => '200', 'HTTP_HOST' => 'calendar.example.test', 'CONTENT_LENGTH' => '0',
        'HTTP_COOKIE' => 'bc_session=' . $session,
    ];
    $proc = proc_open([$phpCgi, '-d', 'display_errors=0', '-d', 'log_errors=0', '-d', 'cgi.force_redirect=1'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $public, $env);
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    $answer = json_decode((string) (preg_split("/\r?\n\r?\n/", $out, 2)[1] ?? ''), true);

    scenario('health contract: the contract names every field the answer has', function () use ($answer, $out): void {
        check('health contract: the answer was served', is_array($answer), substr($out, 0, 200));
        $doc = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/api-contract.md');
        preg_match('/^- `GET \/system\/health` → `\{(.*)\}`/mu', $doc, $m);
        // The top level of the listed shape: nested braces taken out.
        $top = (string) preg_replace('/\{[^{}]*\}/', '', $m[1] ?? '');
        $listed = array_values(array_filter(array_map(static fn(string $k): string => trim((string) preg_replace('/:.*$/', '', $k)), explode(',', $top))));
        sort($listed);
        $served = is_array($answer) ? array_keys($answer) : [];
        sort($served);
        checkEq('health contract: the line lists the fields served, no more and no fewer', $served, $listed);
    });
};
