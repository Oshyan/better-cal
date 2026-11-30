<?php

declare(strict_types=1);

// A release leaves out what only the checks use (scripts/release-assemble.sh,
// its comment): every file under tools/ that a test loads is checking code,
// so it is in one of the assembly's exclude paths. The loads are read from
// the tests' own text (require, require_once, include, with a tools/ path);
// the exclude paths from the script's own git archive line. It needs no
// database: it is here because this suite finds new files on its own.
// Nothing in server/src is read.

use BetterCal\Infra\Db;

return static function (Db $db): void {
    $root = dirname(__DIR__, 3);
    scenario('release leaves out test tools: every tools/ file a test loads is excluded', function () use ($root): void {
        preg_match_all("/':\(exclude\)([^']+)'/", (string) file_get_contents($root . '/scripts/release-assemble.sh'), $m);
        $excluded = $m[1];
        check('release leaves out test tools: the exclude paths were read', count($excluded) > 5, implode(' ', $excluded));
        $loaded = [];
        $tests = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/server/tests', FilesystemIterator::SKIP_DOTS));
        foreach ($tests as $file) {
            if (str_ends_with((string) $file, '.php')) {
                preg_match_all("/\b(?:require|require_once|include|include_once)\b[^;]*?'\/(tools\/[A-Za-z0-9_.\/-]+\.php)'/", (string) file_get_contents((string) $file), $r);
                foreach ($r[1] as $path) {
                    $loaded[$path] = true;
                }
            }
        }
        check('release leaves out test tools: the tests load tools', count($loaded) > 3, implode(' ', array_keys($loaded)));
        $shipped = array_values(array_filter(array_keys($loaded), static function (string $path) use ($excluded): bool {
            foreach ($excluded as $x) {
                if ($path === $x || str_starts_with($path, rtrim($x, '/') . '/')) {
                    return false;
                }
            }
            return true;
        }));
        sort($shipped);
        checkEq('release leaves out test tools: no tool a test loads ships', [], $shipped);
    });
};
