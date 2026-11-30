<?php

declare(strict_types=1);

use BetterCal\Infra\Db;

/**
 * The two copies' starts a pair of duplicates was linked or decided at
 * (event_duplicates.start_a, start_b: event_a's and event_b's start_utc
 * then). A linked pair whose copies no longer meet in time goes back to
 * Review (Duplicates::apart), unless its copies hold the starts it was
 * last linked or decided at: "Same event" on a pair whose times differ is
 * then not asked again, and its copies show apart while their times differ.
 *
 * Additions only: a pair stored before this keeps nulls, so a pair linked
 * before the update whose copies are apart is asked about once
 * (decisions.md, "A link between two copies holds while they meet in
 * time"). Skipped
 * when already there.
 */
return static function (Db $db): string {
    $sqlite = (string) $db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $columns = $sqlite
        ? array_column($db->all('PRAGMA table_info(`event_duplicates`)'), 'name')
        : array_column($db->all('SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', ['event_duplicates']), 'name');
    if (in_array('start_a', $columns, true)) {
        return 'event_duplicates.start_a already present';
    }
    if ($sqlite) {
        $db->run('ALTER TABLE `event_duplicates` ADD COLUMN `start_a` TEXT NULL');
        $db->run('ALTER TABLE `event_duplicates` ADD COLUMN `start_b` TEXT NULL');
    } else {
        $db->run('ALTER TABLE `event_duplicates` ADD COLUMN `start_a` DATETIME NULL, ADD COLUMN `start_b` DATETIME NULL');
    }
    return 'added event_duplicates.start_a and start_b';
};
