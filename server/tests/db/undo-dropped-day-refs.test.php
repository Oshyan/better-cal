<?php

declare(strict_types=1);

// #237 item 4: a day an undo does not bring back is named with what referred to it, as a poll and a series change name
// one (Feeds::droppedWords: "... with <what it held> and what refers to it"). An edited day of a daily series is one of
// a trip's events. Its title is changed again (the entry undone below, whose snapshot holds the row and its trip link),
// then the day is deleted (the row goes, the day is skipped). Undoing the title change, forced over the later delete,
// finds the day skipped by a change that is not its own: the row is not brought back, and the line the undo writes
// names the day. Expected from the sentence form in the decisions register and the data here: the day's title as the
// undone change found it, 6 January 2027, and "what refers to it" for its trip. Before the fix the line named the day
// with nothing referring to it. Invented data.

use BetterCal\Domain\Trips;
use BetterCal\Infra\Db;

return static function (Db $db): void {
    scenario('an undo that leaves a skipped day alone names what referred to its row', function () use ($db): void {
        $u = freshUser($db);
        $d = domains($db);
        $cal = (int) $d->calendars->create($u, ['name' => 'Sample classes'])['id'];
        $series = (int) $d->events->create($u, eventAt($cal, 'Sample class', '2027-01-04', ['rrule' => 'FREQ=DAILY;COUNT=5']))['eventId'];
        $trip = (int) $d->events->create($u, ['calendarId' => $cal, 'title' => 'Sample trip', 'start' => '2027-01-05', 'end' => '2027-01-08', 'allDay' => true, 'tzid' => 'UTC', 'isContainer' => true])['eventId'];
        $d->events->patch($u, $series, ['scope' => 'this', 'instanceStart' => '2027-01-06T18:00:00+00:00', 'title' => 'Sample class, in the hall']);
        $day = (int) $db->scalar('SELECT id FROM events WHERE recurrence_parent_id = ? AND deleted_at IS NULL', [$series]);
        (new Trips($db, $d->undo))->attach($u, $trip, $day);
        checkEq('the day is one of the trip\'s events', 1, (int) $db->scalar('SELECT COUNT(*) FROM event_links WHERE container_id = ? AND event_id = ?', [$trip, $day]));

        $d->events->patch($u, $day, ['title' => 'Sample class, in the garden']);
        $renamed = lastEntry($db, $u);
        $d->events->deleteEvent($u, $day, null, null);
        checkEq('the day is deleted: no row, and its trip link gone with it', [null, 0],
            [$db->scalar('SELECT id FROM events WHERE id = ?', [$day]), (int) $db->scalar('SELECT COUNT(*) FROM event_links WHERE event_id = ?', [$day])]);

        $d->undo->undoById($u, $renamed, true);
        checkEq('the undo does not bring the row back: the day stays deleted', null, $db->scalar('SELECT id FROM events WHERE id = ?', [$day]));
        $line = (string) $db->scalar("SELECT summary FROM mutations WHERE user_id = ? AND summary LIKE 'Undo removed here:%' ORDER BY id DESC LIMIT 1", [$u]);
        checkEq('and says what it left out, with what referred to it',
            "Undo removed here: 'Sample class, in the hall' on 2027-01-06 with what refers to it: its repeating event no longer has that day.", $line);
    });
};
