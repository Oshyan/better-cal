<?php

declare(strict_types=1);

use BetterCal\Infra\Db;

/**
 * A database or backup must not itself contain usable inbound or outbound
 * feed capabilities. Public feed lookup keeps a one-way verifier; values the
 * owner must see again are purpose-bound under the application secret.
 */
return static function (Db $db): string {
    // Until 1.5.10 this also sealed every stored feed address, outbound token
    // and Undo snapshot of an address. Every install an update may reach (1.0
    // or later) has run it, and a new database has no rows, so what is left is
    // the columns' new shape.
    $driver = (string) $db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
    $hasColumn = static function (string $table, string $column) use ($db, $driver): bool {
        if ($driver === 'sqlite') {
            return in_array($column, array_column($db->all('PRAGMA table_info(`' . $table . '`)'), 'name'), true);
        }
        return (int) $db->scalar(
            'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column]
        ) > 0;
    };
    if ($driver !== 'sqlite') {
        // A sealed address is longer than the address it seals.
        $db->run('ALTER TABLE `calendars` MODIFY COLUMN `source_url` MEDIUMTEXT NULL');
    }
    if (!$hasColumn('out_feeds', 'token_sealed')) {
        $db->run('ALTER TABLE `out_feeds` ADD COLUMN `token_sealed` ' . ($driver === 'sqlite' ? 'TEXT NULL' : 'TEXT NULL AFTER `token`'));
    }
    if ($driver !== 'sqlite') {
        // The SHA-256 verifier is 64 hexadecimal characters. MySQL
        // preserves the existing unique index across this widening.
        $db->run('ALTER TABLE `out_feeds` MODIFY COLUMN `token` CHAR(64) NOT NULL');
        $db->run('ALTER TABLE `out_feeds` MODIFY COLUMN `token_sealed` TEXT NOT NULL');
    }
    return 'feed address and outbound token columns ready';
};
