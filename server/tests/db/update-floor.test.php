<?php

declare(strict_types=1);

// An install may update only from 1.0 or later (decisions.md, "An install
// from before 1.0 is refused where every update path migrates"). The 1.0.0
// release shipped migrations 001 to 051; a database is built in a scratch
// database of its own, through a copy of the first of them, the way an
// older install left it, and the migrator over the real files is asked to
// update it. The expectations come from that history, not from the code:
// an install lacking any of 001 to 051 is refused with nothing applied; a
// database with no account (a new install whose first run stopped part
// way) carries on; one holding all of 001 to 051 updates.

use BetterCal\Infra\Db;
use BetterCal\Infra\Migrator;

return static function (Db $db): void {
    [$host, $port] = array_pad(explode(':', getenv('BC_TEST_DB') ?: '127.0.0.1:3306', 2), 2, '3306');
    $user = (string) (getenv('BC_TEST_DB_USER') ?: 'root');
    $pass = (string) (getenv('BC_TEST_DB_PASS') ?: '');
    $server = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $name = 'bc_test_floor_' . bin2hex(random_bytes(4));
    $server->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    ScratchDatabase::made($server, $name);
    $old = new Db(['dsn' => "mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", 'user' => $user, 'pass' => $pass]);

    $real = dirname(__DIR__, 2) . '/migrations';
    // The first $upTo of the real files, as an older release shipped them.
    $release = static function (string $upTo) use ($real): string {
        $dir = realpath(sys_get_temp_dir()) . '/bc-floor-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        foreach (array_merge(glob("$real/*.sql") ?: [], glob("$real/*.php") ?: []) as $f) {
            if (strcmp(basename($f), $upTo) <= 0) {
                copy($f, $dir . '/' . basename($f));
            }
        }
        return $dir;
    };
    $applied = static fn(): array => array_column($old->all('SELECT filename FROM schema_migrations ORDER BY filename'), 'filename');
    $quiet = static function (string $line): void {
    };

    $before = $release('030_trusted_devices.sql');
    $floor = $release('051_plugin_token_authority.php');
    try {
        scenario('update floor: an install from before 1.0 is refused, nothing applied', function () use ($old, $before, $real, $applied, $quiet): void {
            (new Migrator($old, $before))->run($quiet);
            $old->run("INSERT INTO users (email, password_hash) VALUES ('owner@example.test', 'x')");
            $was = $applied();
            checkEq('update floor: the older release left 30 migrations', 30, count($was));
            $said = null;
            try {
                (new Migrator($old, $real))->run($quiet);
            } catch (\RuntimeException $e) {
                $said = $e->getMessage();
            }
            check('update floor: the refusal says from 1.0 and to update through 1.0 to 1.5.9 first',
                is_string($said) && str_contains($said, 'before 1.0') && str_contains($said, 'from 1.0 through 1.5.9 first'), (string) $said);
            checkEq('update floor: nothing was applied', $was, $applied());
        });

        scenario('update floor: a database with no account carries on, as a new install stopped part way', function () use ($old, $floor, $applied, $quiet): void {
            $old->run('DELETE FROM users');
            (new Migrator($old, $floor))->run($quiet);
            checkEq('update floor: every migration 1.0.0 shipped is applied', 51, count($applied()));
        });

        scenario('update floor: an install at 1.0 updates', function () use ($old, $real, $applied, $quiet): void {
            $old->run("INSERT INTO users (email, password_hash) VALUES ('owner@example.test', 'x')");
            $ran = (new Migrator($old, $real))->run($quiet);
            check('update floor: the migrations after 1.0 were applied', $ran > 0, "$ran applied");
            checkEq('update floor: nothing is pending after', [], (new Migrator($old, $real))->pending());
            checkEq('update floor: the record holds every file', count(array_merge(glob("$real/*.sql") ?: [], glob("$real/*.php") ?: [])), count($applied()));
        });
    } finally {
        removeTree($before);
        removeTree($floor);
        ScratchDatabase::drop($server, $name);
    }
};
