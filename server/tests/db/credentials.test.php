<?php

declare(strict_types=1);

// API keys, sessions and the provider's grant as the database holds them:
// what a key may do with plugins and CalDAV, what revoking it turns off, what
// an older snapshot (an undo entry, a repeatable-read transaction) can't bring
// back, a request admitted before a recovery and refused after it, and a
// Google reply cut over before or after it is sent. Needs the database's own
// locks and a second connection in another process (credentials-child.php).
// (Was server/tests/credentials-mysql.php, run by nothing.)

use BetterCal\Domain\{ApiTokens, Auth, Calendars, Feeds, GoogleAuth, GoogleWriter, Plugins, RequestAuthority, Rsvp, Undo};
use BetterCal\Http\{HttpError, Request};
use BetterCal\Http\Controllers\PluginsController;
use BetterCal\Infra\{Db, EmailSender, JobQueue, Secrets};

return static function (Db $db): void {
    $refused = static function (string $name, callable $call, string $code): void {
        try {
            $call();
        } catch (HttpError $e) {
            checkEq($name, $code, $e->errorCode);
            return;
        }
        check($name, false, "expected the refusal $code; it went through");
    };
    $u = freshUser($db);
    $email = (string) $db->scalar('SELECT email FROM users WHERE id = ?', [$u]);
    $password = 'correct horse battery';
    $secret = (string) getenv('BETTERCAL_SESSION_SECRET');
    $dbCfg = ['dsn' => (string) getenv('BC_TEST_DSN'), 'user' => (string) getenv('BC_TEST_DB_USER'), 'pass' => (string) getenv('BC_TEST_DB_PASS')];
    $cfg = ['db' => $dbCfg, 'session_secret' => $secret, 'base_url' => 'https://calendar.example.test', 'google' => ['client_id' => 'sample', 'client_secret' => 'sample']];
    $auth = new Auth($db, $cfg);
    $session = $auth->login($email, $password)['token'];
    $tokens = new ApiTokens($db);
    $token = $tokens->create($u, 'Sample agent');
    $tokenId = (int) $token['id'];
    $undo = new Undo($db);
    $calendars = new Calendars($db, $undo, $secret);
    $calendarId = (int) $calendars->create($u, ['name' => 'Sample calendar'])['id'];
    $eventId = $db->insert('events', ['user_id' => $u, 'calendar_id' => $calendarId, 'uid' => 'sample-event-' . $u, 'title' => 'Sample event', 'start_utc' => '2027-01-01 10:00:00', 'end_utc' => '2027-01-01 11:00:00']);
    $plugins = new Plugins($db, dirname(__DIR__) . '/fixtures/credential-plugins', $cfg);
    $pc = new PluginsController($plugins, new JobQueue($db), null, $undo, $db);
    $request = static function (array $body = []) use ($u, $tokenId): Request {
        $req = new Request('PATCH', '/', body: $body);
        $req->user = ['id' => $u];
        $req->authMethod = 'token';
        $req->tokenId = $tokenId;
        return $req;
    };
    $davAuth = new BetterCal\Dav\AuthBackend($db);
    $dav = new BetterCal\Dav\CalendarBackend($db, $undo, fn() => $davAuth->authority());
    $feedId = 0;

    try {
        scenario('credentials: a key with plugins', function () use ($db, $pc, $request, $calendars, $calendarId, $eventId, $tokenId, $u, $refused): void {
            $pc->enable($request(), ['id' => 'sample-secret']);
            checkEq('credentials: a plugin enabled with a key records the key', $tokenId, (int) $db->scalar("SELECT changed_by_token_id FROM plugins WHERE id = 'sample-secret'"));
            $pc->saveSettings($request(['credential' => 'invented-global-secret']), ['id' => 'sample-secret']);
            $pc->saveCalendarSettings($request(['credential' => 'invented-calendar-secret']), ['id' => 'sample-secret', 'calendarId' => $calendarId]);
            $pc->saveEventData($request(['credential' => 'invented-event-secret']), ['id' => $eventId, 'pluginId' => 'sample-secret']);
            $saved = $pc->saveEventData($request([]), ['id' => $eventId, 'pluginId' => 'sample-secret']);
            check('credentials: an event secret left out keeps its set status, unshown', str_contains($saved->body, '"set":true') && !str_contains($saved->body, 'invented-event-secret'), $saved->body);
            $read = $pc->index($request())->body . $pc->eventData($request(), ['id' => $eventId])->body . json_encode($calendars->listAll($u, $tokenId));
            check('credentials: all three secret scopes hidden from the plugin list and the calendar and event reads', !str_contains($read, 'invented-'));
            $pc->runNow($request(), ['id' => 'sample-secret']);
            $pc->disable($request(), ['id' => 'sample-secret']);
            check('credentials: a key enables, configures, runs and disables a plugin', (int) $db->scalar('SELECT COUNT(*) FROM jobs') > 0
                && !(bool) $db->scalar("SELECT enabled FROM plugins WHERE id = 'sample-secret'"));
            $refused('credentials: a key cannot uninstall a plugin', fn() => $pc->uninstall($request(), ['id' => 'sample-secret']), 'session_required');
        });

        scenario('credentials: a key over CalDAV, and revoking it', function () use ($db, $davAuth, $dav, $email, $token, $tokens, $tokenId, $calendarId, $calendars, $session, $pc, $request, $plugins, $u, $refused, &$feedId): void {
            $validate = new ReflectionMethod($davAuth, 'validateUserPass');
            check('credentials: CalDAV signs in with the key and remembers it', $validate->invoke($davAuth, $email, $token['token']));
            $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example//EN\r\nBEGIN:VEVENT\r\nUID:sample-dav\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20270102T100000Z\r\nDTEND:20270102T110000Z\r\nSUMMARY:Sample DAV event\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
            $dav->createCalendarObject($calendarId, 'sample-dav.ics', $ics);
            checkEq('credentials: a live CalDAV key can write', 1, (int) $db->scalar("SELECT COUNT(*) FROM events WHERE uid = 'sample-dav' AND calendar_id = ?", [$calendarId]));
            $feedId = (int) $calendars->create($u, ['name' => 'Sample feed'], 'subscribed', 'https://feeds.example.test/sample.ics', creatorTokenId: $tokenId)['id'];
            $refused('credentials: a feed a live key made needs no claiming', fn() => $calendars->claimSubscription($u, $feedId, $session), 'subscription_already_authorized');
            $pc->enable($request(), ['id' => 'sample-secret']);
            $tokens->revoke($u, $tokenId);
            check('credentials: revoking the key turns its plugin off, for Review', !(bool) $db->scalar("SELECT enabled FROM plugins WHERE id = 'sample-secret'")
                && $plugins->turnedOffByRevokedKey() === [['id' => 'sample-secret', 'name' => (string) $plugins->manifest('sample-secret')['name']]]);
            try {
                $dav->deleteCalendarObject($calendarId, 'sample-dav.ics');
                check('credentials: a CalDAV key admitted before revocation cannot delete after it', false, 'the delete went through');
            } catch (Sabre\DAV\Exception\NotAuthenticated) {
                checkEq('credentials: a CalDAV key admitted before revocation cannot delete after it', 1,
                    (int) $db->scalar("SELECT COUNT(*) FROM events WHERE uid = 'sample-dav' AND calendar_id = ? AND deleted_at IS NULL", [$calendarId]));
            }
        });

        scenario('credentials: a revoked key\'s feed kept by the owner', function () use ($db, $calendars, $session, $auth, $password, $u, $refused, &$feedId): void {
            $claimed = $calendars->claimSubscription($u, $feedId, $session);
            checkEq('credentials: a revoked key\'s feed can be kept with a recent password', 'active', $claimed['subscriptionAuthorization']['status']);
            $db->run('UPDATE sessions SET authenticated_at = ? WHERE token_hash = ?', ['2000-01-01 00:00:00', hash('sha256', $session)]);
            $db->run("UPDATE calendars SET subscription_authority = 'session_review' WHERE id = ?", [$feedId]);
            $refused('credentials: keeping it with an old password confirmation asks again', fn() => $calendars->claimSubscription($u, $feedId, $session), 'step_up_required');
            $auth->confirmPassword($u, $session, $password);
        });

        scenario('credentials: an unrelated undo cannot restore a cleared secret', function () use ($db, $calendars, $undo, $calendarId, $u): void {
            // The entry's snapshot holds the calendar's whole row, the plugin secret included.
            $calendars->patch($u, $calendarId, ['name' => 'Renamed sample']);
            $entry = lastEntry($db, $u);
            $db->run('UPDATE calendars SET settings_json = ? WHERE id = ?', [json_encode(['plugins' => ['sample-secret' => ['credential' => null]]]), $calendarId]);
            $undo->undoById($u, $entry);
            $settings = json_decode((string) $db->scalar('SELECT settings_json FROM calendars WHERE id = ?', [$calendarId]), true);
            // Cleared is null or gone; either way the entry's copy of the secret is not back.
            checkEq('credentials: the undo of a rename leaves a cleared plugin secret cleared', null, $settings['plugins']['sample-secret']['credential'] ?? null);
            check('credentials: no plugin secret is back on the calendar', !str_contains((string) $db->scalar('SELECT settings_json FROM calendars WHERE id = ?', [$calendarId]), 'invented-'));
            checkEq('credentials: and it undid the rename', 'Sample calendar', (string) $db->scalar('SELECT name FROM calendars WHERE id = ?', [$calendarId]));
        });

        scenario('credentials: an older snapshot never shows a revoked credential live', function () use ($db, $session, $u, $refused): void {
            // Repeatable read: a transaction begun before the revocation would still see the session; the check reads current rows.
            $other = otherConnection();
            $db->pdo()->beginTransaction();
            try {
                $db->scalar('SELECT COUNT(*) FROM sessions');
                $other->run('DELETE FROM sessions WHERE token_hash = ?', [hash('sha256', $session)]);
                $refused('credentials: a session revoked after this transaction began is refused inside it', fn() => RequestAuthority::credential($u, null, $session)->assertValid($db), 'session_revoked');
            } finally {
                $db->pdo()->rollBack();
            }
        });

        scenario('credentials: a request admitted before a recovery', function () use ($auth, $email, $password, $u): void {
            // Two processes meet at a pipe barrier: admission happens before recovery, the change starts only after recovery committed.
            $session = $auth->login($email, $password)['token'];
            $proc = proc_open([PHP_BINARY, __DIR__ . '/credentials-child.php', (string) $u, $session], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            try {
                checkEq('credentials: the other request is admitted before the recovery', 'admitted', trim((string) fgets($pipes[1])));
                otherConnection()->run('DELETE FROM sessions WHERE token_hash = ?', [hash('sha256', $session)]);
                fwrite($pipes[0], "recovered\n");
                fflush($pipes[0]);
                checkEq('credentials: its settings change after the recovery is refused', 'session_revoked', trim((string) fgets($pipes[1])));
            } finally {
                foreach ($pipes as $p) {
                    fclose($p);
                }
                proc_close($proc);
            }
        });

        scenario('credentials: a Google reply cut over before or after it is sent', function () use ($db, $auth, $email, $password, $cfg, $calendarId, $eventId, $u, $refused): void {
            // The provider's callbacks are the barriers, before the send and after it.
            $grant = Secrets::seal('invented-grant', $cfg['session_secret']);
            $accountId = $db->insert('google_accounts', ['user_id' => $u, 'email' => $email, 'refresh_token_enc' => $grant, 'scopes' => 'sample', 'status' => 'ok']);
            $db->update('calendars', ['kind' => 'subscribed', 'provider' => 'google', 'google_account_id' => $accountId, 'google_calendar_id' => 'sample-calendar', 'google_access_role' => 'writer'], 'id = ?', [$calendarId]);
            $invite = ['via' => 'google', 'kind' => 'invitation', 'myPartstat' => 'NEEDS-ACTION'];
            $db->update('events', ['google_event_id' => 'sample-event', 'invite_json' => json_encode($invite)], 'id = ?', [$eventId]);
            $resource = ['id' => 'sample-event', 'etag' => '"sample-1"', 'status' => 'confirmed', 'updated' => '2026-12-01T00:00:00.000Z', 'iCalUID' => 'sample-event-' . $u, 'summary' => 'Sample event', 'start' => ['dateTime' => '2027-01-01T10:00:00Z'], 'end' => ['dateTime' => '2027-01-01T11:00:00Z'],
                'organizer' => ['email' => 'alex@example.test'], 'attendees' => [['email' => $email, 'self' => true, 'responseStatus' => 'needsAction']]];
            // Google holds the invitation unanswered, as before any answer: the read a reply makes first stores what Google holds.
            foreach (['before-patch', 'after-patch', 'grant-replaced', 'control'] as $mode) {
                $session = $auth->login($email, $password)['token'];
                $db->update('events', ['invite_json' => json_encode($invite)], 'id = ?', [$eventId]);
                $sent = 0;
                $outside = true;
                $google = new GoogleAuth($db, $cfg, fn() => ['status' => 200, 'body' => '{"access_token":"synthetic-access"}']);
                // A list (the writer's access check, GoogleWriter::admit) answers the account's level with the event in it.
                $writer = new GoogleWriter($db, $google, new Feeds($db, null, $cfg), static function ($method, $url = '') use ($mode, $db, $calendarId, $accountId, $resource, $cfg, &$sent, &$outside): array {
                    $outside = $outside && !$db->pdo()->inTransaction();
                    if ($method === 'GET' && $mode === 'before-patch') {
                        $db->run('UPDATE calendars SET google_binding_version = google_binding_version + 1 WHERE id = ?', [$calendarId]);
                    }
                    if ($method === 'GET' && preg_match('~/events$~', (string) parse_url((string) $url, PHP_URL_PATH))) {
                        return ['status' => 200, 'body' => json_encode(['accessRole' => 'writer', 'items' => [$resource]])];
                    }
                    if ($method === 'PATCH') {
                        $sent++;
                        if ($mode === 'after-patch') {
                            $db->run('DELETE FROM sessions');
                        }
                        if ($mode === 'grant-replaced') {
                            $db->update('google_accounts', ['refresh_token_enc' => Secrets::seal('replacement-grant', $cfg['session_secret'])], 'id = ?', [$accountId]);
                        }
                    }
                    return ['status' => 200, 'body' => json_encode($resource)];
                });
                $rsvp = new Rsvp($db, new EmailSender([]), $cfg, $writer);
                if ($mode === 'control') {
                    check('credentials: a legitimate Google reply still commits', (bool) $rsvp->answer($u, $eventId, 'accepted', $session)['sent']);
                } else {
                    $code = ['before-patch' => 'google_binding_changed', 'after-patch' => 'session_revoked', 'grant-replaced' => 'google_connection_changed'][$mode];
                    $refused("credentials ($mode): the reply is refused", fn() => $rsvp->answer($u, $eventId, 'accepted', $session), $code);
                    checkEq("credentials ($mode): a refused reply leaves the invitation unanswered here", 'NEEDS-ACTION',
                        json_decode((string) $db->scalar('SELECT invite_json FROM events WHERE id = ?', [$eventId]), true)['myPartstat']);
                }
                check("credentials ($mode): every request to the provider is made outside a database transaction", $outside);
                checkEq("credentials ($mode): a cut-over before the send stops the PATCH; one after it cannot recall it", $mode === 'before-patch' ? 0 : 1, $sent);
            }
        });
    } finally {
        $db->run("DELETE FROM plugins WHERE id = 'sample-secret'");
    }
};
