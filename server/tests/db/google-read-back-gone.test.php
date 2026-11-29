<?php

declare(strict_types=1);

// #237 item 7: the read of an event by its id reads "gone" the same way wherever it is asked. Google answers a GET of
// a deleted event with 404 or with 410 (GoogleSeries::found's own statement, and the write path's google_deleted for
// both), so the read-back by id gives no record for either, and any other failure is still a failure. Before, the
// read-back took 404 alone and a 410 stopped the change that was reading. The method is private and has many callers,
// so it is asked directly with a sender that answers each status. Invented data.

use BetterCal\Domain\Feeds;
use BetterCal\Domain\GoogleSeries;
use BetterCal\Http\HttpError;
use BetterCal\Infra\Db;

require_once __DIR__ . '/google-hunt-lib.php';

return static function (Db $db): void {
    scenario('a read-back by id: 404 and 410 are both gone, anything else is a failure', function () use ($db): void {
        $t = H::make($db, ['start' => '2027-03-01T10:00:00-08:00', 'end' => '2027-03-01T11:00:00-08:00', 'tzid' => 'America/Los_Angeles']);
        try {
            $series = new GoogleSeries($db, $t->s->writer, new Feeds($db));
            $readBack = new ReflectionMethod($series, 'readBack');
            $calendar = $db->one('SELECT * FROM calendars WHERE id = ?', [$t->s->calendarId]);
            $ask = static function (int $status) use ($readBack, $series, $calendar): string|array {
                $send = static function () use ($status): array {
                    throw new HttpError('google_write_failed', 'Sample refusal', 409, ['googleStatus' => $status]);
                };
                try {
                    return $readBack->invoke($series, $calendar, $send, null, 'sampleid', null);
                } catch (HttpError $e) {
                    return 'threw ' . (int) ($e->extra['googleStatus'] ?? 0);
                }
            };
            checkEq('a 404 is gone: no record', [], $ask(404));
            checkEq('a 410 is gone: no record', [], $ask(410));
            checkEq('a 403 is a failure', 'threw 403', $ask(403));
            checkEq('a 500 is a failure', 'threw 500', $ask(500));
        } finally {
            H::done($t);
        }
    });
};
