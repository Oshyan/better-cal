<?php

declare(strict_types=1);

// #237 item 6a: an answer to an invitation on a Google calendar is a write to Google, and its Activity line is composed
// as every such write's is: what was done, then " on Google calendar '<name>'." (the shape decisions.md gives a write to
// Google's line). Before, the line was built by hand and named no calendar. Expected here from that shape and the
// calendar's stored name, not from the composer. The undo of the answer names the same calendar. Invented data.

use BetterCal\Domain\Rsvp;
use BetterCal\Infra\Db;
use BetterCal\Infra\EmailSender;
use BetterCal\Support\Time;

require_once __DIR__ . '/google-hunt-lib.php';

return static function (Db $db): void {
    scenario('an invitation on a Google calendar answered Yes: the Activity line names the calendar', function () use ($db): void {
        $la = 'America/Los_Angeles';
        $t = H::make($db, ['start' => '2027-03-01T10:00:00-08:00', 'end' => '2027-03-01T11:00:00-08:00', 'tzid' => $la, 'rrule' => 'FREQ=WEEKLY;COUNT=2']);
        try {
            $account = (string) $db->scalar('SELECT email FROM google_accounts WHERE user_id = ?', [$t->u]);
            $when = static fn(string $local): array => ['dateTime' => (new DateTimeImmutable($local, new DateTimeZone('America/Los_Angeles')))->format('Y-m-d\TH:i:sP'), 'timeZone' => 'America/Los_Angeles'];
            $t->s->fake->seed(['id' => 'smplone', 'iCalUID' => 'smplone@google.com', 'summary' => 'Sample review', 'start' => $when('2027-01-04 10:00'), 'end' => $when('2027-01-04 10:30'),
                'organizer' => ['email' => 'host@example.test'],
                'attendees' => [['email' => 'host@example.test', 'responseStatus' => 'accepted'], ['email' => $account, 'self' => true, 'responseStatus' => 'needsAction']]]);
            $t->s->poll();
            $inv = (int) $db->scalar('SELECT id FROM events WHERE calendar_id = ? AND google_event_id = ? AND deleted_at IS NULL', [$t->s->calendarId, 'smplone']);
            $name = (string) $db->scalar('SELECT name FROM calendars WHERE id = ?', [$t->s->calendarId]);
            check('the calendar has a name to be named by', $name !== '');
            $token = bin2hex(random_bytes(16));
            $db->insert('sessions', ['token_hash' => hash('sha256', $token), 'user_id' => $t->u, 'csrf' => 'x', 'authenticated_at' => Time::nowDb(), 'expires_at' => '2030-01-01 00:00:00']);
            $out = (new Rsvp($db, new EmailSender([]), [], $t->s->writer))->answer($t->u, $inv, 'accepted', $token);
            checkEq('the answer is sent', true, $out['sent']);
            $line = (string) $db->scalar('SELECT summary FROM mutations WHERE user_id = ? AND entity_id = ? ORDER BY id DESC LIMIT 1', [$t->u, $inv]);
            checkEq('the line says what was done, then the calendar', "Accepted to 'Sample review' on Google calendar '" . $name . "'.", $line);
        } finally {
            H::done($t);
        }
    });
};
