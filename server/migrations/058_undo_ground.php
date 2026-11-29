<?php

declare(strict_types=1);

use BetterCal\Domain\MailIngest;
use BetterCal\Domain\Settings;
use BetterCal\Infra\Db;

// Until 1.5.10 this also rewrote undo journal entries (old placements made
// log only, touches filled in). Every entry it could reach is in journal
// format 1, which migration 077 makes log only in the same update, so that
// half served no undo and is gone; what is left corrects live rows.
return static function (Db $db): string {
    // Where new events go, set for every account that has a local calendar
    // of its own: the one the app was picking, the first shown local
    // calendar in the list, unless one was chosen. Never the calendar the
    // app made for invitations: with only that one, nothing is stored, and
    // the next calendar made takes over (Calendars::create).
    $set = 0;
    foreach ($db->all('SELECT id, settings_json FROM users') as $user) {
        $settings = is_string($user['settings_json']) ? json_decode($user['settings_json'], true) : null;
        $chosen = is_array($settings) ? ($settings['defaultCalendarId'] ?? null) : null;
        if (is_numeric($chosen) && $db->scalar("SELECT id FROM calendars WHERE id = ? AND user_id = ? AND kind = 'local'", [(int) $chosen, (int) $user['id']]) !== null) {
            continue;
        }
        $pick = $db->scalar("SELECT id FROM calendars WHERE user_id = ? AND kind = 'local' AND name <> ? ORDER BY visible DESC, position, id LIMIT 1", [(int) $user['id'], MailIngest::INVITE_CALENDAR]);
        if ($pick !== null) {
            Settings::setDefaultCalendar($db, (int) $user['id'], (int) $pick);
            $set++;
        }
    }

    return "Every account has a default calendar ($set set).";
};
