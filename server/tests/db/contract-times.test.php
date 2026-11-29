<?php

declare(strict_types=1);

// The server never serves an event's or an entry's time without the zone it is on (#299), checked from outside: the
// response shapes of docs/api-contract.md (contract-times.php, every "METHOD /path" the contract names, each placed in
// one list), asked of a seeded instance over HTTP, every object of each answer walked.
//
// The rule, from the contract ("the time a row shows is whole: start, end, allDay and tzid"; a plan's from, to and
// next carry tz, the plan itself zone): an object holding a start, end or nextStart with a clock time (an ISO
// date-time) also holds its zone, a non-empty tzid, tz or zone, unless it says allDay: true (a day is no clock). This
// file decides that by itself, from the answers' JSON: it calls nothing under server/src to say what is right. The
// instance is made with the suite's helpers (an account, a session row) and by the API's own requests; each request
// is php-cgi running server/public/index.php as a web server would, the transport tools/compare/perf/bench.php uses.
//
// What it cannot see stays a line on the issue: the words Activity and undo use for a time (which clock "9:00" is
// on), and item 5, requests that send a time in parts, which is a request's shape, not a response's.

use BetterCal\Infra\Db;

return static function (Db $db): void {
    $shapes = require __DIR__ . '/contract-times.php';

    scenario('contract times: every endpoint the contract names is placed in one list', function () use ($shapes): void {
        $doc = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/api-contract.md');
        preg_match_all('~`((?:GET|POST|PATCH|PUT|DELETE) /[^` ?]*)~', $doc, $m);
        $named = array_values(array_unique($m[1]));
        sort($named);
        $placed = [];
        foreach (['walk', 'unwalked', 'none'] as $list) {
            foreach (array_keys($shapes[$list]) as $endpoint) {
                $placed[$endpoint][] = $list;
            }
        }
        checkEq('contract times: no endpoint of the contract is left out of the lists', [], array_values(array_diff($named, array_keys($placed))));
        checkEq('contract times: no list names an endpoint the contract does not', [], array_values(array_diff(array_keys($placed), $named)));
        checkEq('contract times: no endpoint is in two lists', [], array_keys(array_filter($placed, static fn(array $l): bool => count($l) > 1)));
    });

    // ---- the transport ---------------------------------------------------------------------------------------------
    $phpCgi = null;
    foreach ([dirname(PHP_BINARY) . '/php-cgi', trim((string) shell_exec('command -v php-cgi 2>/dev/null'))] as $c) {
        if ($c !== '' && is_executable($c)) {
            $phpCgi = $c;
            break;
        }
    }
    check('contract times: php-cgi is here to serve the requests', $phpCgi !== null, 'no php-cgi beside ' . PHP_BINARY . ' or on PATH');
    if ($phpCgi === null) {
        return;
    }
    $public = dirname(__DIR__, 2) . '/public';
    $u = freshUser($db);
    $session = 'sample-contract-' . bin2hex(random_bytes(8));
    $csrf = bin2hex(random_bytes(16));
    $db->run('INSERT INTO sessions (token_hash, user_id, csrf, expires_at, authenticated_at) VALUES (?, ?, ?, ?, NOW())', [hash('sha256', $session), $u, $csrf, '2099-01-01 00:00:00']);
    $baseEnv = [
        'BETTERCAL_DB_DSN' => (string) getenv('BC_TEST_DSN'),
        'BETTERCAL_DB_USER' => (string) getenv('BC_TEST_DB_USER'),
        'BETTERCAL_DB_PASS' => (string) getenv('BC_TEST_DB_PASS'),
        'BETTERCAL_SESSION_SECRET' => (string) getenv('BETTERCAL_SESSION_SECRET'),
        'BETTERCAL_BASE_URL' => 'http://calendar.example.test',
        'PATH' => (string) getenv('PATH'),
        'TZ' => 'UTC',
    ];
    /** One request as a web server passes it: [status, decoded JSON body, raw body]. */
    $http = static function (string $method, string $uri, ?array $body = null) use ($phpCgi, $public, $baseEnv, $session, $csrf): array {
        $payload = $body === null ? '' : json_encode($body);
        $env = $baseEnv + [
            'GATEWAY_INTERFACE' => 'CGI/1.1', 'SERVER_PROTOCOL' => 'HTTP/1.1', 'SERVER_SOFTWARE' => 'bc-contract-times',
            'SERVER_NAME' => 'calendar.example.test', 'SERVER_PORT' => '80', 'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_METHOD' => $method, 'REQUEST_URI' => '/api/v1' . $uri, 'QUERY_STRING' => (string) parse_url($uri, PHP_URL_QUERY),
            'SCRIPT_FILENAME' => $public . '/index.php', 'SCRIPT_NAME' => '/index.php', 'DOCUMENT_ROOT' => $public,
            'REDIRECT_STATUS' => '200', 'HTTP_HOST' => 'calendar.example.test', 'CONTENT_LENGTH' => (string) strlen($payload),
            'HTTP_COOKIE' => 'bc_session=' . $session, 'HTTP_X_CSRF' => $csrf, 'HTTP_X_DEVICE_TZ' => 'America/New_York',
        ] + ($body === null ? [] : ['CONTENT_TYPE' => 'application/json']);
        $proc = proc_open([$phpCgi, '-d', 'display_errors=0', '-d', 'log_errors=0', '-d', 'cgi.force_redirect=1'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $public, $env);
        fwrite($pipes[0], $payload);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        [$head, $raw] = array_pad(preg_split("/\r?\n\r?\n/", $out, 2), 2, '');
        $status = preg_match('/^Status:\s*(\d{3})/mi', $head, $s) ? (int) $s[1] : 200;
        $json = json_decode($raw, true);
        if (!is_array($json)) {
            throw new RuntimeException("$method $uri: no JSON answer (HTTP $status): " . substr($raw . $err, 0, 300));
        }
        return [$status, $json, $raw];
    };
    $ok = static function (string $method, string $uri, ?array $body = null, int $want = 200) use ($http): array {
        [$status, $json] = $http($method, $uri, $body);
        if ($status !== $want) {
            throw new RuntimeException("$method $uri: HTTP $status, " . substr(json_encode($json), 0, 300));
        }
        return $json;
    };

    // ---- the rule --------------------------------------------------------------------------------------------------
    $clock = static fn(mixed $v): bool => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $v) === 1;
    $zoned = static function (array $o): bool {
        foreach (['tzid', 'tz', 'zone'] as $k) {
            if (isset($o[$k]) && is_string($o[$k]) && $o[$k] !== '') {
                return true;
            }
        }
        return false;
    };
    /**
     * The objects of an answer serving a clock time without its zone, by path ("events[]", "plan.next[]"). A zone an
     * enclosing object states holds for what it encloses: the contract gives a plan's next days `tz?`, present when
     * one is on another zone than the plan's own `zone`.
     */
    $walk = static function (mixed $v, string $path = '', bool $inZone = false) use (&$walk, $clock, $zoned): array {
        if (!is_array($v)) {
            return [];
        }
        $found = [];
        if (!array_is_list($v)) {
            $inZone = $inZone || $zoned($v);
            $times = array_filter(['start', 'end', 'nextStart'], static fn(string $k): bool => array_key_exists($k, $v) && $clock($v[$k]));
            if ($times !== [] && ($v['allDay'] ?? false) !== true && !$inZone) {
                $found[$path] = implode(', ', array_map(static fn(string $k): string => "$k " . $v[$k], $times));
            }
        }
        foreach ($v as $k => $child) {
            $found += $walk($child, array_is_list($v) ? $path . '[]' : ($path === '' ? (string) $k : "$path.$k"), $inZone);
        }
        return $found;
    };
    $seen = [];
    $served = [];
    $judge = static function (string $endpoint, array $json) use ($walk, &$seen, &$served): void {
        $served[$endpoint] = true;
        foreach ($walk($json) as $path => $what) {
            $seen[$endpoint . ' ' . $path] ??= $what;
        }
    };

    // ---- the instance, made through the API ------------------------------------------------------------------------
    $home = (int) $db->scalar('SELECT id FROM calendars WHERE user_id = ? ORDER BY id LIMIT 1', [$u]);
    $other = $ok('POST', '/calendars', ['name' => 'Sample club'], 201);
    $at = static fn(string $title, string $start, string $end, array $more = []): array => ['calendarId' => $home, 'title' => $title, 'start' => $start, 'end' => $end] + $more;
    $made = [];
    foreach ([
        'timed' => $at('Sample supper', '2026-12-08T19:00:00-08:00', '2026-12-08T21:00:00-08:00', ['tzid' => 'America/Los_Angeles', 'tagNames' => ['sample']]),
        'all-day' => $at('Sample holiday', '2026-12-09', '2026-12-10', ['allDay' => true]),
        'floating' => $at('Sample stretch', '2026-12-10T07:00:00-05:00', '2026-12-10T07:30:00-05:00', ['floating' => true]),
        'series' => $at('Sample rehearsal', '2026-12-07T18:00:00+01:00', '2026-12-07T20:00:00+01:00', ['tzid' => 'Europe/Berlin', 'rrule' => 'FREQ=WEEKLY;COUNT=6']),
        'trip' => $at('Sample trip', '2026-12-14', '2026-12-18', ['allDay' => true, 'isContainer' => true]),
    ] as $name => $fields) {
        $made[$name] = $ok('POST', '/events', $fields, 201);
        $judge('POST /events', $made[$name]);
    }
    $id = static fn(string $name): int => (int) ($made[$name]['eventId'] ?? $made[$name]['occurrence']['eventId'] ?? 0);
    $window = '/events?start=' . rawurlencode('2026-12-01T00:00:00Z') . '&end=' . rawurlencode('2027-02-01T00:00:00Z');
    $occurrences = $ok('GET', $window)['events'];
    $seriesDays = array_values(array_filter($occurrences, static fn(array $o): bool => (int) $o['eventId'] === $id('series')));
    // An edited day of the series, a person with an away time and a busy time, a member of the trip, a copy.
    $ok('PATCH', '/events/' . $id('series'), ['scope' => 'this', 'instanceStart' => $seriesDays[1]['start'], 'title' => 'Sample dress rehearsal']);
    $person = $ok('POST', '/people', ['name' => 'Sam Sample'], 201);
    $ok('PATCH', '/people/' . $person['id'], ['showOnCalendar' => true]);
    $ok('PATCH', '/events/' . $id('timed'), ['personIds' => [(int) $person['id']]]);
    $span = $ok('POST', '/people/' . $person['id'] . '/availability', ['start' => '2026-12-20T00:00:00Z', 'end' => '2026-12-23T00:00:00Z', 'kind' => 'away'], 201);
    $judge('POST /people/:id/availability', $span);
    $judge('PATCH /people/:id/availability/:spanId', $ok('PATCH', '/people/' . $person['id'] . '/availability/' . $span['id'], ['note' => 'Sample note']));
    $busy = $ok('POST', '/people/' . $person['id'] . '/availability', ['start' => gmdate('Y-m-d\TH:00:00\Z', time() - 3600), 'end' => gmdate('Y-m-d\TH:00:00\Z', time() + 7200), 'kind' => 'busy'], 201);
    $ok('POST', '/events/' . $id('trip') . '/links', ['eventId' => $id('timed')], 201);
    $judge('POST /events/:id/copy', $ok('POST', '/events/' . $id('timed') . '/copy', ['calendarId' => (int) $other['id']], 201));
    $judge('PATCH /events/:id', $ok('PATCH', '/events/' . $id('timed'), ['location' => 'Sample Hall']));
    // A plan for all events, and one for this and following.
    $judge('PATCH /events/:id', $ok('PATCH', '/events/' . $id('series'), ['scope' => 'all', 'instanceStart' => $seriesDays[0]['start'], 'start' => '2026-12-07T19:00:00+01:00', 'end' => '2026-12-07T21:00:00+01:00', 'preview' => true]));
    $judge('DELETE /events/:id', $ok('DELETE', '/events/' . $id('series'), ['scope' => 'following', 'instanceStart' => $seriesDays[2]['start'], 'preview' => true]));
    // Review: an invitation read from mail, held (by the queue, as mail ingest holds one), and a duplicate pair (one
    // calendar holding the same thing twice, which the scan leaves to Review).
    $queue = new BetterCal\Domain\ReviewQueue($db, domains($db)->events);
    $invite = ['method' => 'REQUEST', 'organizer' => ['email' => 'host@example.test'], 'attendees' => [], 'sequence' => 0];
    $held = [];
    foreach (['one', 'two'] as $n) {
        $held[$n] = $queue->holdNewInvitation($u, "sample-invite-$n@example.test", ['title' => "Sample invitation $n", 'start' => '2026-12-11T17:00:00Z', 'end' => '2026-12-11T18:00:00Z', 'allDay' => false, 'tzid' => 'Europe/London'], $invite, 'host@example.test');
    }
    $ok('POST', '/events', $at('Sample quiz night at the Sample Arms', '2026-12-12T20:00:00+00:00', '2026-12-12T22:00:00+00:00', ['tzid' => 'Europe/London']), 201);
    $ok('POST', '/events', $at('Sample quiz night at the Sample Arms', '2026-12-12T20:00:00+00:00', '2026-12-12T22:00:00+00:00', ['tzid' => 'Europe/London']), 201);
    (new BetterCal\Domain\Duplicates($db))->scan($u);

    // ---- the walk --------------------------------------------------------------------------------------------------
    scenario('contract times: the answers walked', function () use ($ok, $judge, $window, $id, $person, $held, $made): void {
        $judge('GET /events', $ok('GET', $window));
        foreach (['timed', 'all-day', 'floating', 'series', 'trip'] as $name) {
            $judge('GET /events/:id/occurrence', $ok('GET', '/events/' . $id($name) . '/occurrence'));
        }
        $judge('GET /events/:id/links', $ok('GET', '/events/' . $id('trip') . '/links'));
        $judge('GET /search', $ok('GET', '/search?q=sample&when=all'));
        $judge('GET /people', $ok('GET', '/people'));
        $judge('GET /people/:id/events', $ok('GET', '/people/' . $person['id'] . '/events'));
        $judge('GET /people/:id/availability', $ok('GET', '/people/' . $person['id'] . '/availability'));
        $judge('GET /availability', $ok('GET', '/availability?start=' . rawurlencode('2026-01-01T00:00:00Z') . '&end=' . rawurlencode('2027-06-01T00:00:00Z')));
        $judge('GET /availability/check', $ok('GET', '/availability/check?start=' . rawurlencode('2026-12-21T00:00:00Z') . '&end=' . rawurlencode('2026-12-22T00:00:00Z') . '&names=' . rawurlencode('Sam Sample')));
        $judge('POST /quickadd', $ok('POST', '/quickadd', ['text' => 'Sample lunch tomorrow at 1pm', 'tz' => 'Asia/Tokyo']));
        $judge('POST /quickadd', $ok('POST', '/quickadd', ['text' => 'Sample retreat next friday', 'tz' => 'Asia/Tokyo']));
        $judge('GET /review', $ok('GET', '/review'));
        $judge('POST /review/invitations/:id/dismiss', $ok('POST', '/review/invitations/' . $held['two'] . '/dismiss', []));
        $judge('POST /review/invitations/:id/accept', $ok('POST', '/review/invitations/' . $held['one'] . '/accept', []));
        $judge('GET /activity', $ok('GET', '/activity?limit=200'));
    });

    scenario('contract times: no time is served without its zone, but the places #299 lists', function () use ($shapes, &$seen, &$served): void {
        checkEq('contract times: every shape the list says is walked was asked for', [], array_values(array_diff(array_keys($shapes['walk']), array_keys($served))));
        $listed = [];
        foreach ($shapes['exceptions'] as [$endpoint, $path, $why]) {
            $listed[$endpoint . ' ' . $path] = $why;
        }
        $bare = array_diff_key($seen, $listed);
        check('contract times: no answer serves a clock time without its zone, outside the listed places',
            $bare === [], implode("\n  ", array_map(static fn(string $k, string $v): string => "$k: $v", array_keys($bare), $bare)));
        // A place on the list that complies now comes off it (the issue's own rule: working in an area takes it off).
        checkEq('contract times: every listed place still serves a time without its zone', [], array_keys(array_diff_key($listed, $seen)));
    });
};
