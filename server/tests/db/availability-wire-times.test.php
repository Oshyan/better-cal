<?php

declare(strict_types=1);

// A person's away and busy times take the events API's dates (#301, the
// owner's decision D): through the people controller, the forms the app's
// People page and calendar bands send (a local time with its offset, from
// toISOWithOffset) are taken, and a start or end that names a date or a
// time that does not exist is a 400 naming the field, with nothing written.
// The expectations are the calendar's: 30 February, month 13 and hour 24
// do not exist.

use BetterCal\Domain\Events;
use BetterCal\Domain\People;
use BetterCal\Domain\RequestAuthority;
use BetterCal\Http\Controllers\PeopleController;
use BetterCal\Http\HttpError;
use BetterCal\Http\Request;
use BetterCal\Infra\Db;

return static function (Db $db): void {
    scenario('availability wire times: real dates are taken, ones that do not exist refused with nothing written', function () use ($db): void {
        $u = freshUser($db);
        $d = domains($db);
        $db->run('INSERT INTO api_tokens (user_id, name, token_hash) VALUES (?, ?, ?)', [$u, 'Sample key', hash('sha256', 'sample-availability-key-' . $u)]);
        $tokenId = (int) $db->pdo()->lastInsertId();
        $controller = new PeopleController(new People($db), $d->events);
        $ask = static function (string $handler, string $method, array $body, array $params) use ($controller, $u, $tokenId): array {
            $req = new Request($method, '/api/v1/people', [], $body);
            $req->user = ['id' => $u];
            $req->authMethod = 'token';
            $req->tokenId = $tokenId;
            try {
                $res = RequestAuthority::during(RequestAuthority::credential($u, $tokenId, null), fn() => $controller->$handler($req, $params), true);
                return [$res->status, ''];
            } catch (HttpError $e) {
                return [$e->status, $e->getMessage()];
            }
        };
        $person = (int) (new People($db))->create($u, ['name' => 'Sam Sample'])['id'];
        $spans = static fn(): array => $db->all('SELECT id, start_utc, end_utc FROM availability WHERE person_id = ? ORDER BY id', [$person]);

        // The app's forms.
        checkEq('availability wire times: a span by two local midnights with offsets is added', 201,
            $ask('addSpan', 'POST', ['start' => '2027-02-27T00:00:00-08:00', 'end' => '2027-03-01T00:00:00-08:00', 'kind' => 'away'], ['id' => $person])[0]);
        $span = (int) ($spans()[0]['id'] ?? 0);
        checkEq('availability wire times: its end moved a day, as a band drag sends it, is saved', 200,
            $ask('patchSpan', 'PATCH', ['end' => '2027-03-02T00:00:00-08:00'], ['id' => $person, 'spanId' => $span])[0]);
        $kept = $spans();

        // Dates and times that do not exist.
        foreach ([
            ['addSpan', 'POST', ['start' => '2027-02-30T00:00:00+00:00', 'end' => '2027-03-03T00:00:00+00:00'], 'start'],
            ['addSpan', 'POST', ['start' => '2027-03-01T00:00:00+00:00', 'end' => '2027-03-01T24:00:00+00:00'], 'end'],
            ['addSpan', 'POST', ['start' => '2027-13-01T00:00:00Z', 'end' => '2028-01-03T00:00:00Z'], 'start'],
            ['patchSpan', 'PATCH', ['start' => '2027-02-29T00:00:00-08:00'], 'start'],
            ['patchSpan', 'PATCH', ['end' => '2027-04-31'], 'end'],
        ] as [$handler, $method, $body, $field]) {
            [$status, $words] = $ask($handler, $method, $body, ['id' => $person, 'spanId' => $span]);
            checkEq("availability wire times: $handler with " . json_encode($body) . " is a 400 naming $field", [400, true],
                [$status, str_starts_with($words, $field . ' ')]);
        }
        checkEq('availability wire times: nothing was written by the refused requests', $kept, $spans());
    });
};
