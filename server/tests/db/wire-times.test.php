<?php

declare(strict_types=1);

// #301, the owner's decision D: the API refuses a date or a time that does not exist, with a 400 that names the field,
// and refuses none of the forms the app itself sends.
//
// 1. The forms the app sends today, each with the instant it means, worked out by hand here (a date at 00:00 in the
//    zone assumed; an offset taken off the clock): the strict reader gives exactly that, so nothing the app sends is
//    refused or read otherwise. Where each form comes from is said beside it.
// 2. The values that do not exist, per form, and text in no form the API documents: each refused, the refusal naming
//    the field it was read for.
// 3. The same through the events controller, as a request arrives (create, edit, one day of a repeating event, typed
//    wall clocks, a repeat rule's end, a delete, a copy, the window): 400 naming the field and nothing
//    written; and the app's forms accepted there, a wall clock the spring change skips among them.
//
// No expectation comes from the reader under test or from PHP's parser. Invented data.

use BetterCal\Domain\RequestAuthority;
use BetterCal\Domain\Settings;
use BetterCal\Domain\Trips;
use BetterCal\Http\Controllers\EventsController;
use BetterCal\Http\HttpError;
use BetterCal\Http\Request;
use BetterCal\Infra\Db;
use BetterCal\Support\Time;

return static function (Db $db): void {
    $la = 'America/Los_Angeles';

    scenario('wire times: every form the app sends is read as the instant it means', function () use ($la): void {
        // [what sends it, the text, the zone assumed when it carries no offset, the UTC instant it means]
        $forms = [
            ['a date (an all-day start or end, the editor\'s date fields)', '2026-06-02', 'UTC', '2026-06-02 00:00:00'],
            ['a leap day', '2028-02-29', 'UTC', '2028-02-29 00:00:00'],
            ['an all-day boundary as the server serves it (an occurrence\'s start sent back as instanceStart)', '2026-06-02T00:00:00+00:00', 'UTC', '2026-06-02 00:00:00'],
            ['an all-day boundary as a browser\'s local midnight, UTC+1', '2026-06-02T00:00:00+01:00', 'UTC', '2026-06-01 23:00:00'],
            ['the same, Pacific', '2026-06-02T00:00:00-07:00', 'UTC', '2026-06-02 07:00:00'],
            ['the same, a half-hour zone', '2026-06-02T00:00:00+05:30', 'UTC', '2026-06-01 18:30:00'],
            ['the same, past +12', '2026-06-02T00:00:00+13:00', 'UTC', '2026-06-01 11:00:00'],
            ['a midnight with Z', '2026-06-02T00:00:00Z', 'UTC', '2026-06-02 00:00:00'],
            ['a midnight with no seconds', '2026-06-02T00:00+01:00', 'UTC', '2026-06-01 23:00:00'],
            ['an instant with the device\'s offset (toISOWithOffset: a timed start or end, a window bound)', '2026-07-30T14:30:00-07:00', 'UTC', '2026-07-30 21:30:00'],
            ['the same east of UTC', '2027-01-15T09:00:00+09:00', 'UTC', '2027-01-15 00:00:00'],
            ['the same in a 45-minute zone', '2027-01-15T09:00:00+05:45', 'UTC', '2027-01-15 03:15:00'],
            ['the same at the year\'s last second', '2027-12-31T23:59:59-08:00', 'UTC', '2028-01-01 07:59:59'],
            ['an occurrence\'s start as served, sent back as instanceStart', '2027-03-08T10:00:00-08:00', $la, '2027-03-08 18:00:00'],
            ['an instant from Date.toISOString (milliseconds and Z)', '2026-08-01T02:00:00.000Z', 'UTC', '2026-08-01 02:00:00'],
            ['an offset written without its colon', '2026-06-02T19:00:00-0700', 'UTC', '2026-06-03 02:00:00'],
            ['a typed wall clock (the editor\'s datetime-local value), read in its zone', '2027-03-01T10:00', $la, '2027-03-01 18:00:00'],
            ['a typed wall clock with seconds', '2027-03-01T10:00:30', $la, '2027-03-01 18:00:30'],
            // The rule for a clock the spring change skips (decisions.md): kept that day, the clock plus the gap.
            // 02:30 on 14 March 2027 in Los Angeles is 03:30 PDT, which is 10:30 UTC.
            ['a wall clock the spring change skips', '2027-03-14T02:30', $la, '2027-03-14 10:30:00'],
            // The fall change repeats 01:30 on 7 November 2027; text with its offset is that instant.
            ['a clock the fall change repeats, with its offset', '2027-11-07T01:30:00-08:00', $la, '2027-11-07 09:30:00'],
        ];
        foreach ($forms as [$what, $text, $zone, $expected]) {
            $got = null;
            try {
                $got = Time::parseWire($text, $zone, 'start')->format('Y-m-d H:i:s');
            } catch (\InvalidArgumentException $e) {
                $got = 'refused: ' . $e->getMessage();
            }
            checkEq("wire: $what ($text)", $expected, $got);
        }
        foreach ([
            'a rule ending on a date' => 'FREQ=DAILY;UNTIL=20270315',
            'a rule ending at a UTC time, the end not last' => 'FREQ=WEEKLY;UNTIL=20270315T065959Z;BYDAY=MO',
            'a rule ending at a clock with no Z' => 'FREQ=DAILY;UNTIL=20270315T235959',
            'a rule ending on a leap day' => 'FREQ=YEARLY;UNTIL=20280229',
            'a rule ending by count' => 'FREQ=DAILY;COUNT=5',
            'a rule with no end' => 'FREQ=MONTHLY;BYMONTHDAY=31',
        ] as $what => $rule) {
            $refused = null;
            try {
                Time::assertRuleEnd($rule, 'rrule');
            } catch (\InvalidArgumentException $e) {
                $refused = $e->getMessage();
            }
            checkEq("wire: $what ($rule) passes", null, $refused);
        }
    });

    scenario('wire times: a date or time that does not exist is refused, naming the field', function (): void {
        $unreal = [
            'a date: 30 February' => '2027-02-30',
            'a date: 29 February in a common year' => '2027-02-29',
            'a date: 31 April' => '2027-04-31',
            'a date: month 00' => '2027-00-10',
            'a date: day 00' => '2027-01-00',
            'a date: month 13' => '2027-13-01',
            'a date: day 32' => '2027-01-32',
            'an instant: 30 February' => '2027-02-30T18:00:00-08:00',
            'an instant: month 00' => '2027-00-10T10:00:00Z',
            'an instant: day 00' => '2027-01-00T10:00:00Z',
            'an instant: hour 24' => '2027-02-28T24:00:00-08:00',
            'an instant: hour 24 and a half' => '2027-02-28T24:30:00Z',
            'an instant: hour 25' => '2027-02-28T25:00:00Z',
            'an instant: minute 60' => '2027-02-28T23:60:00Z',
            'an instant: second 60' => '2027-02-28T23:59:60Z',
            'an instant: an offset of 15 hours' => '2027-06-01T10:00:00+15:00',
            'an instant: an offset with minute 60' => '2027-06-01T10:00:00+05:60',
            'an all-day midnight: 30 February' => '2027-02-30T00:00:00+00:00',
            'an all-day boundary written as 24:00' => '2027-02-28T24:00:00Z',
            'a wall clock: 30 February' => '2027-02-30T18:00',
            'a wall clock: hour 24' => '2027-02-28T24:00',
            'no form: a word' => 'tomorrow',
            'no form: the basic form' => '20270301T100000Z',
            'no form: one-digit parts' => '2027-3-1',
            'no form: slashes' => '03/01/2027',
            'no form: an hour alone' => '2027-03-01T10',
            'no form: text after the offset' => '2027-03-01T10:00:00Z tomorrow',
            'no form: empty' => '',
        ];
        foreach ($unreal as $what => $text) {
            $got = 'read';
            try {
                $got = 'read as ' . Time::parseWire($text, 'UTC', 'sampleField')->format('Y-m-d H:i:s');
            } catch (\InvalidArgumentException $e) {
                $got = str_starts_with($e->getMessage(), 'sampleField ') ? 'refused, naming the field' : 'refused without the field: ' . $e->getMessage();
            }
            checkEq("wire: $what ($text)", 'refused, naming the field', $got);
        }
        foreach ([
            'a rule ending on 30 February' => 'FREQ=DAILY;UNTIL=20270230',
            'a rule ending in month 13' => 'FREQ=DAILY;UNTIL=20271301',
            'a rule ending on day 00' => 'FREQ=DAILY;UNTIL=20270100;INTERVAL=2',
            'a rule ending on 30 February at a UTC time' => 'FREQ=DAILY;UNTIL=20270230T180000Z',
            'a rule ending at hour 24' => 'FREQ=DAILY;UNTIL=20270228T240000Z',
            'a rule ending at minute 60' => 'FREQ=DAILY;UNTIL=20270228T236000Z',
        ] as $what => $rule) {
            $got = 'passed';
            try {
                Time::assertRuleEnd($rule, 'rrule');
            } catch (\InvalidArgumentException $e) {
                $got = str_starts_with($e->getMessage(), 'rrule ') ? 'refused, naming the field' : 'refused without the field: ' . $e->getMessage();
            }
            checkEq("wire: $what ($rule)", 'refused, naming the field', $got);
        }
    });

    scenario('wire times: through the events API, a value that does not exist is a 400 naming its field and writes nothing; the app\'s forms are taken', function () use ($db, $la): void {
        $u = freshUser($db);
        $d = domains($db);
        $cal = (int) Settings::defaultCalendarId($db, $u);
        $db->run('INSERT INTO api_tokens (user_id, name, token_hash) VALUES (?, ?, ?)', [$u, 'Sample key', hash('sha256', 'sample-wire-times-key')]);
        $tokenId = (int) $db->pdo()->lastInsertId();
        $controller = new EventsController($d->events, new Trips($db, $d->undo));
        // A request as the API takes one from a key: [status, the refusal's words].
        $ask = static function (string $handler, string $method, array $query, array $body, array $params = []) use ($controller, $u, $tokenId): array {
            $req = new Request($method, '/api/v1/events', $query, $body);
            $req->user = ['id' => $u];
            $req->authMethod = 'token';
            $req->tokenId = $tokenId;
            try {
                $res = RequestAuthority::during(RequestAuthority::credential($u, $tokenId, null), fn() => $handler === 'window' ? $controller->window($req) : $controller->$handler($req, $params), $method !== 'GET');
                return [$res->status, ''];
            } catch (HttpError $e) {
                return [$e->status, $e->getMessage()];
            }
        };
        $events = static fn(): int => (int) $db->scalar('SELECT COUNT(*) FROM events WHERE user_id = ?', [$u]);
        $entries = static fn(): int => lastEntry($db, $u);
        $base = ['calendarId' => $cal, 'title' => 'Sample visit', 'allDay' => false, 'tzid' => $la];

        // The app's forms are taken.
        $before = $events();
        checkEq('a timed event with offsets is created', 201, $ask('create', 'POST', [], $base + ['start' => '2027-03-01T10:00:00-08:00', 'end' => '2027-03-01T11:00:00-08:00'])[0]);
        checkEq('an all-day event by dates is created', 201, $ask('create', 'POST', [], ['allDay' => true, 'tzid' => 'UTC', 'start' => '2027-03-02', 'end' => '2027-03-03'] + $base)[0]);
        checkEq('an all-day event by midnights with an offset is created', 201, $ask('create', 'POST', [], ['allDay' => true, 'tzid' => 'UTC', 'start' => '2027-03-04T00:00:00+00:00', 'end' => '2027-03-05T00:00:00+00:00'] + $base)[0]);
        checkEq('a typed wall clock the spring change skips is created', 201, $ask('create', 'POST', [], $base + ['start' => '2027-03-14T02:30:00-08:00', 'end' => '2027-03-14T03:30:00-07:00',
            'typed' => ['start' => '2027-03-14T02:30', 'end' => '2027-03-14T03:30', 'tz' => $la]])[0]);
        checkEq('a daily series ending on a real date is created', 201, $ask('create', 'POST', [], ['title' => 'Sample class', 'start' => '2027-04-05T10:00:00-07:00', 'end' => '2027-04-05T11:00:00-07:00', 'rrule' => 'FREQ=DAILY;UNTIL=20270409'] + $base)[0]);
        checkEq('the window by two instants is answered', 200, $ask('window', 'GET', ['start' => '2027-03-01T00:00:00-08:00', 'end' => '2027-04-01T00:00:00-07:00'], [])[0]);
        checkEq('five events were made', 5, $events() - $before);
        $single = (int) $db->scalar("SELECT id FROM events WHERE user_id = ? AND title = 'Sample visit' AND all_day = 0 ORDER BY id LIMIT 1", [$u]);
        $series = (int) $db->scalar("SELECT id FROM events WHERE user_id = ? AND title = 'Sample class'", [$u]);
        checkEq('an edit with offsets is taken', 200, $ask('patch', 'PATCH', [], ['start' => '2027-03-01T12:00:00-08:00', 'end' => '2027-03-01T13:00:00-08:00'], ['id' => $single])[0]);
        checkEq('one day of the series edited by its served start', 200, $ask('patch', 'PATCH', [], ['scope' => 'this', 'instanceStart' => '2027-04-06T10:00:00-07:00', 'title' => 'Sample class, in the hall'], ['id' => $series])[0]);

        // What does not exist is refused, naming the field, and nothing is written.
        $rows = $events();
        $journal = $entries();
        $refusals = [
            'create: a timed start of 30 February' => ['start', 'create', 'POST', [], $base + ['start' => '2027-02-30T18:00:00-08:00', 'end' => '2027-03-02T19:00:00-08:00'], []],
            'create: a timed end of 31 April' => ['end', 'create', 'POST', [], $base + ['start' => '2027-04-30T18:00:00-07:00', 'end' => '2027-04-31T19:00:00-07:00'], []],
            'create: a start at hour 24' => ['start', 'create', 'POST', [], $base + ['start' => '2027-02-28T24:00:00-08:00', 'end' => '2027-03-01T01:00:00-08:00'], []],
            'create: an all-day date of 30 February' => ['start', 'create', 'POST', [], ['allDay' => true, 'tzid' => 'UTC', 'start' => '2027-02-30', 'end' => '2027-03-02'] + $base, []],
            'create: an all-day end written as 24:00' => ['end', 'create', 'POST', [], ['allDay' => true, 'tzid' => 'UTC', 'start' => '2027-02-28', 'end' => '2027-02-28T24:00:00Z'] + $base, []],
            'create: a start in month 00' => ['start', 'create', 'POST', [], $base + ['start' => '2027-00-10T10:00:00-08:00', 'end' => '2027-01-10T11:00:00-08:00'], []],
            'create: a start on day 00' => ['start', 'create', 'POST', [], $base + ['start' => '2027-01-00T10:00:00-08:00', 'end' => '2027-01-10T11:00:00-08:00'], []],
            'create: a typed wall clock of 30 February' => ['typed.start', 'create', 'POST', [], $base + ['start' => '2027-03-02T18:00:00-08:00', 'end' => '2027-03-02T19:00:00-08:00', 'typed' => ['start' => '2027-02-30T18:00', 'end' => '2027-03-02T19:00', 'tz' => $la]], []],
            'create: a rule ending on 30 February' => ['rrule', 'create', 'POST', [], $base + ['start' => '2027-02-01T10:00:00-08:00', 'end' => '2027-02-01T11:00:00-08:00', 'rrule' => 'FREQ=DAILY;UNTIL=20270230'], []],
            'create: a rule ending in month 13' => ['rrule', 'create', 'POST', [], $base + ['start' => '2027-02-01T10:00:00-08:00', 'end' => '2027-02-01T11:00:00-08:00', 'rrule' => 'FREQ=DAILY;UNTIL=20271301'], []],
            'edit: a start of 30 February' => ['start', 'patch', 'PATCH', [], ['start' => '2027-02-30T12:00:00-08:00', 'end' => '2027-03-02T13:00:00-08:00'], ['id' => $single]],
            'edit: one day named as 30 February' => ['instanceStart', 'patch', 'PATCH', [], ['scope' => 'this', 'instanceStart' => '2027-02-30T10:00:00-08:00', 'title' => 'Sample class, moved'], ['id' => $series]],
            'edit: a rule ending on 30 February' => ['rrule', 'patch', 'PATCH', [], ['scope' => 'all', 'instanceStart' => '2027-04-05T10:00:00-07:00', 'rrule' => 'FREQ=DAILY;UNTIL=20270230'], ['id' => $series]],
            'delete: one day named as 31 April' => ['instanceStart', 'delete', 'DELETE', [], ['scope' => 'this', 'instanceStart' => '2027-04-31T10:00:00-07:00'], ['id' => $series]],
            'delete: one day named in the query at hour 24' => ['instanceStart', 'delete', 'DELETE', ['scope' => 'this', 'instanceStart' => '2027-04-06T24:00:00-07:00'], [], ['id' => $series]],
            'copy: placed on 30 February' => ['start', 'copy', 'POST', [], ['duplicate' => true, 'start' => '2027-02-30T12:00:00-08:00', 'end' => '2027-03-02T13:00:00-08:00'], ['id' => $single]],
            'the window from 30 February' => ['start', 'window', 'GET', ['start' => '2027-02-30T00:00:00-08:00', 'end' => '2027-04-01T00:00:00-07:00'], [], []],
            'the window to hour 24' => ['end', 'window', 'GET', ['start' => '2027-03-01T00:00:00-08:00', 'end' => '2027-03-31T24:00:00-07:00'], [], []],
        ];
        foreach ($refusals as $what => [$field, $handler, $method, $query, $body, $params]) {
            [$status, $words] = $ask($handler, $method, $query, $body, $params);
            checkEq("api: $what is a 400 naming $field", [400, true], [$status, str_starts_with($words, $field . ' ')]);
        }
        checkEq('nothing was written by any of them: the same events, no new Activity entry', [$rows, $journal], [$events(), $entries()]);
        checkEq('the series still has its day of 6 April, renamed and nothing else', ['Sample class, in the hall'],
            array_column($db->all('SELECT title FROM events WHERE recurrence_parent_id = ? AND deleted_at IS NULL', [$series]), 'title'));
    });
};
