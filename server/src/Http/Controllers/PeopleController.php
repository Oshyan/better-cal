<?php

declare(strict_types=1);

namespace BetterCal\Http\Controllers;

use BetterCal\Domain\Events;
use BetterCal\Domain\People;
use BetterCal\Http\HttpError;
use BetterCal\Http\Request;
use BetterCal\Http\Response;
use BetterCal\Support\Time;

final class PeopleController
{
    public function __construct(
        private readonly People $people,
        private readonly Events $events,
    ) {
    }

    public function index(Request $req): Response
    {
        // A person's next event is next on the device's clock (X-Device-Tz),
        // as search and the event window read it.
        $userId = (int) $req->user['id'];
        return Response::json(['people' => $this->people->list($userId, $this->events->viewerZone($userId))]);
    }

    public function create(Request $req): Response
    {
        $person = $this->people->create((int) $req->user['id'], $req->body);
        return Response::json($person, $person['created'] ? 201 : 200);
    }

    public function patch(Request $req, array $params): Response
    {
        return Response::json($this->people->update((int) $req->user['id'], (int) $params['id'], $req->body));
    }

    public function delete(Request $req, array $params): Response
    {
        $this->people->delete((int) $req->user['id'], (int) $params['id']);
        return Response::json(['ok' => true]);
    }

    /** Same occurrence shape as /search results (first instance per event). */
    public function events(Request $req, array $params): Response
    {
        $rows = $this->people->eventRows((int) $req->user['id'], (int) $params['id']);
        return Response::json(['results' => $this->events->serializeRows($rows)]);
    }

    public function spans(Request $req, array $params): Response
    {
        return Response::json(['spans' => $this->people->spans((int) $req->user['id'], (int) $params['id'])]);
    }

    public function addSpan(Request $req, array $params): Response
    {
        self::realTimes($req->body);
        return Response::json($this->people->addSpan((int) $req->user['id'], (int) $params['id'], $req->body), 201);
    }

    public function patchSpan(Request $req, array $params): Response
    {
        self::realTimes($req->body);
        return Response::json($this->people->updateSpan((int) $req->user['id'], (int) $params['id'], (int) $params['spanId'], $req->body));
    }

    public function deleteSpan(Request $req, array $params): Response
    {
        $this->people->deleteSpan((int) $req->user['id'], (int) $params['id'], (int) $params['spanId']);
        return Response::json(['ok' => true]);
    }

    /**
     * The start and end a request gives an away or busy time are dates and
     * times that exist, read by the events API's one strict reader
     * (Time::parseWire): one that does not (30 February, hour 24) is a 400
     * naming the field, with nothing written. Asked where the request comes
     * in, as EventsController asks it; quick add's spans carry its own
     * dates, not a request's. A value that is not text is left to People's
     * own refusal.
     */
    private static function realTimes(mixed $body): void
    {
        foreach (is_array($body) ? ['start', 'end'] : [] as $key) {
            if (is_string($body[$key] ?? null) && trim($body[$key]) !== '') {
                try {
                    Time::parseWire($body[$key], null, $key);
                } catch (\InvalidArgumentException $e) {
                    throw HttpError::badRequest($e->getMessage());
                }
            }
        }
    }

    /** GET /availability?start&end — visible people's spans (calendar bands). */
    public function window(Request $req): Response
    {
        return Response::json(['spans' => $this->people->spansInWindow(
            (int) $req->user['id'],
            (string) ($req->q('start') ?? ''),
            (string) ($req->q('end') ?? '')
        )]);
    }

    /** GET /availability/check?start&end&names=A,B — scheduling assist. */
    public function check(Request $req): Response
    {
        $names = array_map('trim', explode(',', (string) ($req->q('names') ?? '')));
        return Response::json(['conflicts' => $this->people->check(
            (int) $req->user['id'],
            $names,
            (string) ($req->q('start') ?? ''),
            (string) ($req->q('end') ?? '')
        )]);
    }
}
