<?php

declare(strict_types=1);

// The production deploy's one-time quiesced rollouts guard migrations that
// convert rows an old request could still be reading (scripts/deploy.sh): a
// migration that writes no rows needs none. Each migration the script names
// is read from its own file for a statement or call that writes rows; and
// each one-off flag in the deploy's list (DEPLOY_FLAGS, deploy-config.sh) is
// read by a deploy script. It needs no database: it is here because this
// suite finds new files on its own. Nothing in server/src is read.

use BetterCal\Infra\Db;

return static function (Db $db): void {
    $root = dirname(__DIR__, 3);
    $deploy = (string) file_get_contents($root . '/scripts/deploy.sh');
    $config = (string) file_get_contents($root . '/scripts/deploy-config.sh');

    scenario('deploy guards: every migration a quiesced rollout guards writes rows', function () use ($root, $deploy): void {
        preg_match_all('/MIGRATION_FILE=(\d{3}_[a-z0-9_]+\.php)/', $deploy, $m);
        $named = array_values(array_unique($m[1]));
        check('deploy guards: the script names a guarded migration', $named !== [], 'none named');
        $writesNoRows = [];
        foreach ($named as $file) {
            $src = (string) @file_get_contents($root . '/server/migrations/' . $file);
            // Comments out, then a row write: an SQL UPDATE, INSERT or DELETE, or Db's update/insert.
            $code = (string) preg_replace('#//[^\n]*|/\*.*?\*/#s', '', $src);
            if ($src === '' || preg_match('/\b(UPDATE|INSERT\s+INTO|DELETE\s+FROM)\b|->(update|insert)\(/', $code) !== 1) {
                $writesNoRows[] = $file;
            }
        }
        checkEq('deploy guards: no guarded migration writes no rows', [], $writesNoRows);
    });

    scenario('deploy guards: every one-off flag is read by a deploy script', function () use ($root, $config): void {
        preg_match("/^DEPLOY_FLAGS='([^']*)'/m", $config, $m);
        $flags = preg_split('/\s+/', trim($m[1] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        check('deploy guards: the flag list was found', count($flags) > 3, implode(' ', $flags));
        $scripts = '';
        foreach (glob($root . '/scripts/*.sh') ?: [] as $f) {
            if (basename($f) !== 'deploy-config.sh') {
                $scripts .= (string) file_get_contents($f);
            }
        }
        $scripts .= (string) preg_replace("/^DEPLOY_FLAGS=.*$/m", '', $config);
        checkEq('deploy guards: no flag in the list goes unread', [], array_values(array_filter($flags, static fn(string $f): bool => !str_contains($scripts, '${' . $f))));
    });
};
