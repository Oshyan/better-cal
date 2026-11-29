<?php

declare(strict_types=1);

// #250 item 14 and #296 item 8: one answer to "can this entry be undone". The Activity list and the plain Undo must
// agree on an entry. The rule (decisions.md, the undo window): a change can be undone for 7 days; after that its
// entry is log only. The daily pass drops snapshots past the window, so for up to a day an entry past the window
// still holds its snapshots. Activity already read such an entry as not undoable; the plain Undo undid it, by a test
// of its own that knew no window. Expected here from the rule alone: a change made 8 days ago is not listed as
// undoable and the plain Undo refuses it, saying which change, and changes nothing; a change made now is listed as
// undoable and the plain Undo takes it back. Invented data.

use BetterCal\Domain\Activity;
use BetterCal\Domain\Settings;
use BetterCal\Http\HttpError;
use BetterCal\Infra\Db;

return static function (Db $db): void {
    scenario('the plain Undo and the Activity list give one answer for an entry past the undo window', function () use ($db): void {
        $u = freshUser($db);
        $d = domains($db);
        $cal = (int) Settings::defaultCalendarId($db, $u);
        $listed = static function (int $entry) use ($db, $u): ?bool {
            foreach ((new Activity($db))->list($u, ['limit' => 50])['entries'] as $e) {
                if ($e['id'] === $entry) {
                    return $e['undoable'];
                }
            }
            return null;
        };
        $name = static fn(): string => (string) $db->scalar('SELECT name FROM calendars WHERE id = ?', [$cal]);

        $d->calendars->patch($u, $cal, ['name' => 'Sample, renamed now']);
        $fresh = lastEntry($db, $u);
        checkEq('a change made now is listed as undoable', true, $listed($fresh));
        $d->undo->undoLatest($u);
        check('and the plain Undo takes it back', $name() !== 'Sample, renamed now');

        $d->calendars->patch($u, $cal, ['name' => 'Sample, renamed last week']);
        $old = lastEntry($db, $u);
        // Eight days ago, its snapshots still held: the daily pass has not run since it left the window.
        $db->run('UPDATE mutations SET created_at = ? WHERE id = ?', [(new DateTimeImmutable('-8 days', new DateTimeZone('UTC')))->format('Y-m-d H:i:s'), $old]);
        check('the old entry still holds its snapshots', $db->scalar('SELECT before_json IS NOT NULL FROM mutations WHERE id = ?', [$old]) == 1);
        checkEq('a change made 8 days ago is not listed as undoable', false, $listed($old));
        $refused = null;
        try {
            $d->undo->undoLatest($u);
        } catch (HttpError $e) {
            $refused = [$e->errorCode, str_contains($e->getMessage(), "can't be undone here"), $e->extra['entry'] ?? null];
        }
        checkEq('the plain Undo refuses it, saying so, with its id', ['not_undoable', true, $old], $refused);
        checkEq('and changes nothing', ['Sample, renamed last week', 0], [$name(), (int) $db->scalar('SELECT undone FROM mutations WHERE id = ?', [$old])]);
    });
};
