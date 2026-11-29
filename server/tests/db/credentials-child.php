<?php

declare(strict_types=1);

// A second request for credentials.test.php, in its own process and
// connection: it is admitted under a browser session, says so, waits until
// the test says the session was revoked (recovery committed), then tries a
// settings change under the same session and prints what came of it: the
// refusal's code, or "unsafe" when the change went through.

require dirname(__DIR__, 2) . '/src/bootstrap.php';

use BetterCal\Domain\RequestAuthority;
use BetterCal\Domain\Settings;
use BetterCal\Http\HttpError;
use BetterCal\Infra\Db;

[, $userId, $session] = $argv;
$db = new Db(['dsn' => (string) getenv('BC_TEST_DSN'), 'user' => (string) getenv('BC_TEST_DB_USER'), 'pass' => (string) getenv('BC_TEST_DB_PASS')]);
RequestAuthority::credential((int) $userId, null, $session)->assertValid($db, false);
echo "admitted\n";
fflush(STDOUT);
fgets(STDIN);
try {
    (new Settings($db))->patch((int) $userId, ['theme' => 'dark'], null, $session);
    echo "unsafe\n";
} catch (HttpError $e) {
    echo $e->errorCode . "\n";
}
