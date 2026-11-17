<?php

declare(strict_types=1);

// The same event on three calendars, as the app reads it (#9): which copy
// shows is the server's one order, served on each occurrence (the default
// calendar, then your own calendars or Google as Settings says); a copy
// moved to another day is linked to nothing the moment it moves, so it is
// drawn on its own day and reminds; the pair waits in Review as a question;
// each answer is undone by its own entry.

use BetterCal\Domain\Duplicates;
use BetterCal\Domain\Proposals;
use BetterCal\Domain\ReviewQueue;
use BetterCal\Domain\Settings;
use BetterCal\Domain\Trips;
use BetterCal\Http\Controllers\ReviewController;
use BetterCal\Http\Request;
use BetterCal\Infra\Db;

return static function (Db $db): void {
    $u = freshUser($db);
    $d = domains($db);
    $home = (int) Settings::defaultCalendarId($db, $u);
    $twin = (int) $d->calendars->create($u, ['name' => 'Sample club'])['id'];
    $google = (int) $d->calendars->create($u, ['name' => 'Sample shared'])['id'];
    $db->update('calendars', ['kind' => 'subscribed', 'provider' => 'google'], 'id = ?', [$google]);

    $mine = (int) $d->events->create($u, eventAt($home, 'Sample recital at Sample Hall', '2026-12-24'))['eventId'];
    $other = (int) $d->events->create($u, eventAt($twin, 'Sample recital at Sample Hall', '2026-12-24'))['eventId'];
    // Google's copy: the same uid as the one on the default calendar.
    $row = $db->one('SELECT * FROM events WHERE id = ?', [$mine]);
    unset($row['id']);
    $fromGoogle = $db->insert('events', ['calendar_id' => $google, 'source' => 'feed', 'created_via' => 'feed'] + $row);
    $dups = new Duplicates($db);
    $dups->scan($u);

    $pair = static fn(int $a, int $b): array => $db->one('SELECT * FROM event_duplicates WHERE event_a = ? AND event_b = ?', [min($a, $b), max($a, $b)]) ?? [];
    $served = static function () use ($db, $u): array {
        $out = [];
        foreach (domains($db)->events->window($u, new DateTimeImmutable('2026-12-20T00:00:00Z'), new DateTimeImmutable('2026-12-31T00:00:00Z'), null, null, true) as $o) {
            $out[(int) $o['eventId']] = $o;
        }
        return $out;
    };
    $linkedTo = static fn(array $occ): array => array_values(array_map(static fn(array $x): int => (int) $x['eventId'], $occ['dupes'] ?? []));

    scenario('duplicates: which copy shows is the one order, served', function () use ($db, $u, $mine, $other, $fromGoogle, $pair, $served, $linkedTo): void {
        checkEq('duplicates: all three linked', ['linked', 'linked'], [$pair($mine, $other)['status'] ?? null, $pair($mine, $fromGoogle)['status'] ?? null]);
        $occ = $served();
        check('duplicates: each copy is served its place in the order', isset($occ[$mine]['dupOrder'], $occ[$other]['dupOrder'], $occ[$fromGoogle]['dupOrder']));
        check('duplicates: the default calendar wins', $occ[$mine]['dupOrder'] > max($occ[$other]['dupOrder'], $occ[$fromGoogle]['dupOrder']));
        check('duplicates: then your own calendars before Google, by default', $occ[$other]['dupOrder'] > $occ[$fromGoogle]['dupOrder']);
        Settings::put($db, $u, ['duplicateShows' => 'google']);
        $occ = $served();
        check('duplicates: the setting puts Google first, the default calendar still wins',
            $occ[$fromGoogle]['dupOrder'] > $occ[$other]['dupOrder'] && $occ[$mine]['dupOrder'] > $occ[$fromGoogle]['dupOrder']);
        Settings::put($db, $u, ['duplicateShows' => 'own']);
        checkEq('duplicates: the linked copies are served their group', [$other, $fromGoogle], (static function (array $l): array { sort($l); return $l; })($linkedTo($occ[$mine])));
        checkEq('duplicates: nothing is apart yet', [], (new Duplicates($db))->apart($u));
    });

    scenario('duplicates: a copy moved to another day', function () use ($db, $d, $u, $mine, $other, $fromGoogle, $pair, $served, $linkedTo): void {
        $d->events->patch($u, $other, ['start' => '2026-12-26T18:00:00+00:00', 'end' => '2026-12-26T19:00:00+00:00']);
        $occ = $served();
        checkEq('moved: the moved copy is linked to nothing, so it is drawn on its own day', [], $linkedTo($occ[$other]));
        checkEq('moved: the other two still show as one', [$fromGoogle], $linkedTo($occ[$mine]));
        $rows = [];
        foreach ($db->all('SELECT * FROM events WHERE id IN (?, ?, ?)', [$mine, $other, $fromGoogle]) as $r) {
            $rows[(int) $r['id']] = $r;
        }
        $cals = [];
        foreach ($db->all('SELECT id, kind, provider, visible FROM calendars WHERE user_id = ?', [$u]) as $c) {
            $cals[(int) $c['id']] = $c;
        }
        $quiet = (new Duplicates($db))->silenced($rows, static fn(array $_r): bool => true, $cals, Duplicates::prefs($db, $u));
        check('moved: the moved copy reminds; of the two still together only the default calendar\'s does',
            !isset($quiet[$other]) && !isset($quiet[$mine]) && isset($quiet[$fromGoogle]));
        $apart = (new Duplicates($db))->apart($u);
        checkEq('moved: the pair waits in Review as a question', [(int) $pair($mine, $other)['id']], array_map(static fn(array $p): int => (int) $p['id'], $apart));
        // As the app reads Review: the question in words, each copy's calendar and date, both answers, counted.
        $controller = new ReviewController(new ReviewQueue($db, $d->events), new Proposals($db, $d->events, new Trips($db, $d->undo)), $d->calendars, new Duplicates($db));
        $req = new Request('GET', '/review');
        $req->user = ['id' => $u];
        $req->authMethod = 'session';
        $body = json_decode($controller->index($req)->body, true);
        $item = array_values(array_filter($body['items'], static fn(array $i): bool => $i['key'] === 'duplicate:' . $pair($mine, $other)['id']))[0] ?? [];
        checkEq('moved: Review asks in plain words, with each copy\'s calendar and date, and both answers',
            ['Shown as one event until one copy moved. Still the same event?', true,
                [$db->scalar('SELECT c.name FROM calendars c JOIN events e ON e.calendar_id = c.id WHERE e.id = ?', [$mine]), 'Sample club'],
                ['2026-12-24T18:00:00+00:00', '2026-12-26T18:00:00+00:00'], ['Same event', 'Not the same']],
            [$item['summary'] ?? null, $item['detail']['moved'] ?? null,
                [$item['detail']['a']['calendar'] ?? null, $item['detail']['b']['calendar'] ?? null],
                [$item['detail']['a']['start'] ?? null, $item['detail']['b']['start'] ?? null], array_column($item['actions'] ?? [], 'label')]);
        checkEq('moved: counted in the badge with the possible duplicates',
            count(array_filter($body['items'], static fn(array $i): bool => $i['kind'] === 'duplicate')), json_decode($controller->count($req)->body, true)['byKind']['duplicate'] ?? null);
    });

    scenario('duplicates: each answer to a pair apart, and its undo', function () use ($db, $d, $u, $mine, $other, $pair, $served, $linkedTo): void {
        $dups = new Duplicates($db);
        $id = (int) $pair($mine, $other)['id'];
        $was = $pair($mine, $other);
        foreach (['linked', 'dismissed'] as $answer) {
            $since = lastEntry($db, $u);
            $dups->decide($u, $id, $answer);
            $entry = lastEntry($db, $u);
            check("apart, $answer: one entry, with what the pair was", $entry > $since
                && $db->scalar('SELECT source FROM mutations WHERE id = ?', [$entry]) === 'dedup:owner'
                && $db->scalar('SELECT before_json IS NOT NULL AND after_json IS NOT NULL FROM mutations WHERE id = ?', [$entry]) == 1);
            checkEq("apart, $answer: not asked again", [], $dups->apart($u));
            checkEq("apart, $answer: the moved copy still shows on its own day", [], $linkedTo($served()[$other]));
            $d->undo->undoById($u, $entry);
            $now = $pair($mine, $other);
            checkEq("apart, $answer undone: the pair as it was", [$was['status'], $was['basis'], $was['start_a'], $was['start_b'], $was['decided_at']],
                [$now['status'], $now['basis'], $now['start_a'], $now['start_b'], $now['decided_at']]);
            checkEq("apart, $answer undone: asked again", [$id], array_map(static fn(array $p): int => (int) $p['id'], $dups->apart($u)));
        }
        // "Same event" at the times they hold, then one moves again: asked again.
        $dups->decide($u, $id, 'linked');
        $d->events->patch($u, $other, ['start' => '2026-12-27T18:00:00+00:00', 'end' => '2026-12-27T19:00:00+00:00']);
        checkEq('apart: confirmed, then moved again: asked again', [$id], array_map(static fn(array $p): int => (int) $p['id'], $dups->apart($u)));
        // Moved back to the same moment: shown as one again, nothing to ask.
        $d->events->patch($u, $other, ['start' => '2026-12-24T18:00:00+00:00', 'end' => '2026-12-24T19:00:00+00:00']);
        check('apart: moved back, shown as one again and not asked', in_array($mine, $linkedTo($served()[$other]), true) && $dups->apart($u) === []);
    });

    scenario('duplicates: "Not the same" on copies together, and its undo', function () use ($db, $d, $u, $mine, $fromGoogle, $pair, $served, $linkedTo): void {
        $id = (int) $pair($mine, $fromGoogle)['id'];
        (new Duplicates($db))->decide($u, $id, 'dismissed');
        $entry = lastEntry($db, $u);
        check('not the same: the Google copy shows on its own', !in_array($mine, $linkedTo($served()[$fromGoogle]), true));
        $d->undo->undoById($u, $entry);
        check('not the same, undone: shown as one again', in_array($mine, $linkedTo($served()[$fromGoogle]), true));
        checkEq('not the same, undone: linked as the check found it', ['linked', 'uid'], [$pair($mine, $fromGoogle)['status'], $pair($mine, $fromGoogle)['basis']]);
    });
};
