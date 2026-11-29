<?php

declare(strict_types=1);

namespace BetterCal\Dav;

use BetterCal\Domain\CalendarMoveGuard;
use BetterCal\Domain\Events;
use BetterCal\Domain\Feeds;
use BetterCal\Domain\Ics;
use BetterCal\Domain\Trips;
use BetterCal\Domain\Undo;
use BetterCal\Domain\Series\OwnFields;
use BetterCal\Infra\Db;
use BetterCal\Support\Limits;
use BetterCal\Support\Time;
use Sabre\CalDAV\Backend\AbstractBackend;
use Sabre\CalDAV\Backend\SyncSupport;
use Sabre\CalDAV\Plugin as CalDAVPlugin;
use Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Conflict;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\PropPatch;

/**
 * CalDAV backend over the Better-Cal schema.
 *
 * Mapping: calendars rows -> DAV calendars (uri "cal-{id}"); one calendar
 * object per event uid ("{uid}.ics") containing the master VEVENT (with
 * RRULE/EXDATEs) plus per-instance overrides as RECURRENCE-ID VEVENTs.
 * Subscribed (feed) calendars are advertised read-only and reject writes.
 * Mutations are journaled via ChangeLog and recorded in the Undo log for
 * parity with the JSON API.
 */
final class CalendarBackend extends AbstractBackend implements SyncSupport
{
    public function __construct(
        private readonly Db $db,
        private readonly Undo $undo,
        private readonly ?\Closure $authority = null,
    ) {
    }

    private function assertAuthority(int $userId): void
    {
        $authority = $this->authority === null ? null : ($this->authority)();
        if (!$authority instanceof \BetterCal\Domain\RequestAuthority || $authority->userId !== $userId) {
            throw new \Sabre\DAV\Exception\NotAuthenticated('Authenticate again before changing this calendar');
        }
        try {
            $authority->assertValid($this->db);
        } catch (\BetterCal\Http\HttpError) {
            throw new \Sabre\DAV\Exception\NotAuthenticated('This credential was revoked or changed; authenticate again');
        }
    }

    // ---- Calendars ----------------------------------------------------

    public function getCalendarsForUser($principalUri)
    {
        $email = self::emailFromPrincipal((string) $principalUri);
        $user = $this->db->one('SELECT id FROM users WHERE email = ?', [$email]);
        if ($user === null) {
            return [];
        }
        $out = [];
        $rows = $this->db->all('SELECT * FROM calendars WHERE user_id = ? ORDER BY position, id', [(int) $user['id']]);
        foreach ($rows as $row) {
            $token = (int) ($row['synctoken'] ?? 1);
            $info = [
                'id' => (int) $row['id'],
                'uri' => DavIcs::calendarUri((int) $row['id']),
                'principaluri' => (string) $principalUri,
                '{DAV:}displayname' => (string) $row['name'],
                '{http://apple.com/ns/ical/}calendar-color' => strtoupper((string) $row['color']) . 'FF',
                '{http://apple.com/ns/ical/}calendar-order' => (string) (int) $row['position'],
                '{http://calendarserver.org/ns/}getctag' => 'http://sabre.io/ns/sync/' . $token,
                '{http://sabredav.org/ns}sync-token' => $token,
                '{' . CalDAVPlugin::NS_CALDAV . '}supported-calendar-component-set' => new SupportedCalendarComponentSet(['VEVENT']),
                // The object size putObject enforces is advertised to clients as
                // CALDAV:max-resource-size by Dav\SizedCalDavPlugin (the stock plugin
                // answers that property itself, so it cannot be set from here).
                // The cap on overrides has no standard property: max-instances
                // means how many occurrences a series may generate, which is not
                // limited, and advertising it could make a strict client refuse
                // an ordinary "repeats forever" event.
            ];
            if ($row['kind'] === 'subscribed') {
                $info['{http://sabredav.org/ns}read-only'] = true;
            }
            $out[] = $info;
        }
        return $out;
    }

    public function createCalendar($principalUri, $calendarUri, array $properties)
    {
        throw new Forbidden('Create calendars in the Better-Cal app or API; MKCALENDAR is not supported');
    }

    public function updateCalendar($calendarId, PropPatch $propPatch)
    {
        $calendar = $this->calendarRow($calendarId);
        $propPatch->handle(
            ['{DAV:}displayname', '{http://apple.com/ns/ical/}calendar-color'],
            function (array $mutations) use ($calendar) {
                if ($calendar['kind'] === 'subscribed') {
                    return 403;
                }
                $fields = [];
                if (array_key_exists('{DAV:}displayname', $mutations)) {
                    $name = trim((string) $mutations['{DAV:}displayname']);
                    if ($name === '') {
                        return 400;
                    }
                    $fields['name'] = mb_substr($name, 0, 160);
                }
                if (array_key_exists('{http://apple.com/ns/ical/}calendar-color', $mutations)) {
                    // Apple sends #RRGGBBAA; store #rrggbb.
                    $color = (string) $mutations['{http://apple.com/ns/ical/}calendar-color'];
                    if (preg_match('/^#([0-9a-fA-F]{6})(?:[0-9a-fA-F]{2})?$/', $color, $m) !== 1) {
                        return 400;
                    }
                    $fields['color'] = '#' . strtolower($m[1]);
                }
                if ($fields !== []) {
                    $this->undo->write((int) $calendar['user_id'], function () use ($calendar, $fields, $mutations): void {
                        $this->assertAuthority((int) $calendar['user_id']);
                        CalendarMoveGuard::lockCalendar($this->db, (int) $calendar['id']);
                        $fresh = $this->calendarRow((int) $calendar['id']);
                        if ((string) $fresh['kind'] === 'local' && array_key_exists('{DAV:}displayname', $mutations)) {
                            $this->assertMoveMutable((int) $calendar['id']);
                        }
                        $this->assertWritable($fresh);
                        $this->db->update('calendars', $fields, 'id = ?', [(int) $calendar['id']]);
                        // Renamed or recolored from a phone or desktop app:
                        // undoable, as from the app.
                        $this->undo->record((int) $calendar['user_id'], 'calendar', (int) $calendar['id'], 'update',
                            ['calendars' => [$fresh]], ['calendars' => [$this->calendarRow((int) $calendar['id'])]]);
                    });
                }
                return true;
            }
        );
    }

    public function deleteCalendar($calendarId)
    {
        throw new Forbidden('Delete calendars in the Better-Cal app or API');
    }

    // ---- Calendar objects (read) --------------------------------------

    public function getCalendarObjects($calendarId)
    {
        // Metadata only; bodies are built on demand in getCalendarObject().
        $rows = $this->db->all(
            'SELECT m.id, m.calendar_id, m.uid, m.updated_at,
                    (SELECT MAX(o.updated_at) FROM events o
                      WHERE o.calendar_id = m.calendar_id AND o.uid = m.uid
                        AND o.recurrence_instance_utc IS NOT NULL AND o.deleted_at IS NULL) AS override_updated_at
             FROM events m
             WHERE m.calendar_id = ? AND m.deleted_at IS NULL
               AND m.recurrence_parent_id IS NULL AND m.recurrence_instance_utc IS NULL',
            [(int) $calendarId]
        );
        return array_map(fn(array $row): array => $this->objectMeta($row), $rows);
    }

    /**
     * Objects a calendar-query answered with, built in one read per 250 and
     * held for the request (calendar id => uid => object): the library then
     * fetches each answered object on its own (getCalendarObject), and is
     * given the held one rather than a read per object. Any write in the
     * request lets go of them all, so nothing held outlives a change.
     *
     * @var array<int,array<string,array<string,mixed>>>
     */
    private array $held = [];

    public function getCalendarObject($calendarId, $objectUri)
    {
        $uid = DavIcs::uidFromObjectUri((string) $objectUri);
        if ($uid !== null && isset($this->held[(int) $calendarId][$uid])) {
            return $this->held[(int) $calendarId][$uid];
        }
        $objects = $this->getMultipleCalendarObjects($calendarId, [(string) $objectUri]);
        return $objects === [] ? null : $objects[0];
    }

    public function getMultipleCalendarObjects($calendarId, array $uris)
    {
        $uids = [];
        foreach ($uris as $uri) {
            $uid = DavIcs::uidFromObjectUri((string) $uri);
            if ($uid !== null) {
                $uids[] = $uid;
            }
        }
        $out = [];
        foreach (array_chunk($uids, self::READ_CHUNK) as $chunk) {
            array_push($out, ...$this->objectsFor((int) $calendarId, $chunk));
        }
        return $out;
    }

    /** How many objects one read builds (getMultipleCalendarObjects, calendarQuery). */
    private const READ_CHUNK = 250;

    /**
     * The objects of these UIDs, in their order, from one read of their rows
     * and one of their trip links; a UID with no live series row has none.
     *
     * @param list<string> $uids
     * @return list<array<string,mixed>>
     */
    private function objectsFor(int $calendarId, array $uids): array
    {
        if ($uids === []) {
            return [];
        }
        [$in, $params] = Db::in($uids);
        $rows = $this->db->all(
            "SELECT * FROM events WHERE calendar_id = ? AND uid IN $in AND deleted_at IS NULL
             ORDER BY recurrence_instance_utc IS NOT NULL, recurrence_instance_utc, id",
            [$calendarId, ...$params]
        );

        $masters = [];
        $overrides = [];
        foreach ($rows as $row) {
            $uid = (string) $row['uid'];
            if ($row['recurrence_instance_utc'] === null && $row['recurrence_parent_id'] === null) {
                $masters[$uid] = $row;
            } else {
                $overrides[$uid][] = $row;
            }
        }

        // Trip relationships export as RELATED-TO on the master VEVENT
        // (batch-loaded once for all requested objects).
        $related = Trips::relatedUidMap(
            $this->db,
            array_map(static fn(array $m): int => (int) $m['id'], array_values($masters))
        );

        $out = [];
        foreach ($uids as $uid) {
            $master = $masters[$uid] ?? null;
            if ($master === null) {
                continue;
            }
            $mid = (int) $master['id'];
            $data = DavIcs::buildObject(
                $master,
                $overrides[$uid] ?? [],
                $related['children'][$mid] ?? [],
                $related['parents'][$mid] ?? []
            );
            $updated = (string) $master['updated_at'];
            foreach ($overrides[$uid] ?? [] as $ov) {
                $updated = max($updated, (string) $ov['updated_at']);
            }
            $out[] = [
                'id' => (int) $master['id'],
                'uri' => DavIcs::objectUri($uid),
                'lastmodified' => Time::fromDb($updated)->getTimestamp(),
                'etag' => '"' . DavIcs::etag($updated, (int) $master['id']) . '"',
                'size' => strlen($data),
                'calendardata' => $data,
                'component' => 'vevent',
            ];
        }
        return $out;
    }

    /**
     * calendar-query (RFC 4791 7.8). A time range on VEVENT is answered by
     * the app's expander (DavTimeRange), so an object is in the range when
     * an occurrence the calendar's window shows overlaps it; whatever else
     * the filter asks (property and text matches, other components, a time
     * range on an alarm) is the library's validator's, over the same bodies,
     * and an object must pass both. The bodies are built a read per 250
     * objects (answer()), and those answered are held for the library's
     * fetch of each.
     */
    public function calendarQuery($calendarId, array $filters)
    {
        [$rest, $ranges] = DavTimeRange::split($filters);
        if ($ranges === []) {
            $uids = array_map(static fn(array $o): string => (string) DavIcs::uidFromObjectUri((string) $o['uri']), $this->getCalendarObjects($calendarId));
            return $this->answer((int) $calendarId, $uids, $filters, false);
        }
        $rows = $this->db->all(
            'SELECT id, uid, start_utc, end_utc, all_day, tzid, rrule, exdates_json, recurrence_parent_id, recurrence_instance_utc
             FROM events WHERE calendar_id = ? AND deleted_at IS NULL
             ORDER BY recurrence_instance_utc IS NOT NULL, recurrence_instance_utc, id',
            [(int) $calendarId]
        );
        // Grouped as getMultipleCalendarObjects builds an object: its series
        // row, and every other row with its UID as an edited day.
        $masters = [];
        $overrides = [];
        foreach ($rows as $row) {
            if ($row['recurrence_instance_utc'] === null && $row['recurrence_parent_id'] === null) {
                $masters[(string) $row['uid']] = $row;
            } else {
                $overrides[(string) $row['uid']][] = $row;
            }
        }
        $everyEvent = DavTimeRange::holdsForEveryEvent($rest);
        // One budget for the request, as the calendar's window has.
        $budget = \BetterCal\Support\ExpansionBudget::standard();
        $inRange = [];
        foreach ($masters as $uid => $master) {
            foreach ($ranges as $range) {
                try {
                    $none = DavTimeRange::occurrences($master, $overrides[$uid] ?? [], $range['start'], $range['end'], true, $budget) === [];
                } catch (\BetterCal\Support\WorkBudgetExceeded $e) {
                    throw DavTimeRange::refusal($e);
                }
                if ($none) {
                    continue 2;
                }
            }
            $inRange[] = (string) $uid;
        }
        return $this->answer((int) $calendarId, $inRange, $rest, $everyEvent);
    }

    /**
     * The URIs of these objects that pass the library's validator over
     * $filters (all of them when $everyEvent), building their bodies a read
     * per READ_CHUNK and holding each one answered for the request; one not
     * answered is let go with its chunk.
     *
     * @param list<string> $uids
     * @return list<string>
     */
    private function answer(int $calendarId, array $uids, array $filters, bool $everyEvent): array
    {
        $result = [];
        foreach (array_chunk($uids, self::READ_CHUNK) as $chunk) {
            foreach ($this->objectsFor($calendarId, $chunk) as $object) {
                if ($everyEvent || $this->validateFilterForObject($object, $filters)) {
                    $uid = (string) DavIcs::uidFromObjectUri((string) $object['uri']);
                    $this->held[$calendarId][$uid] = $object;
                    $result[] = (string) $object['uri'];
                }
            }
        }
        return $result;
    }

    // ---- Calendar objects (write) -------------------------------------

    public function createCalendarObject($calendarId, $objectUri, $calendarData)
    {
        return $this->putObject((int) $calendarId, (string) $objectUri, (string) $calendarData);
    }

    public function updateCalendarObject($calendarId, $objectUri, $calendarData)
    {
        return $this->putObject((int) $calendarId, (string) $objectUri, (string) $calendarData);
    }

    public function deleteCalendarObject($calendarId, $objectUri)
    {
        $this->held = [];
        $calendar = $this->calendarRow($calendarId);
        $this->assertWritable($calendar);
        return $this->undo->write((int) $calendar['user_id'], function () use ($calendarId, $objectUri, $calendar) {
            $this->assertAuthority((int) $calendar['user_id']);
            $fresh = CalendarMoveGuard::lockCalendar($this->db, (int) $calendarId);
            if ($fresh !== null && (string) $fresh['kind'] === 'local') {
                $this->assertMoveMutable((int) $calendarId);
            }
            return $this->deleteCalendarObjectLocked($calendarId, $objectUri);
        });
    }

    private function deleteCalendarObjectLocked($calendarId, $objectUri)
    {
        $calendar = $this->calendarRow($calendarId);
        $this->assertWritable($calendar);
        $uid = DavIcs::uidFromObjectUri((string) $objectUri);
        if ($uid === null) {
            return;
        }
        $rows = $this->db->all(
            'SELECT * FROM events WHERE calendar_id = ? AND uid = ? AND deleted_at IS NULL',
            [(int) $calendar['id'], $uid]
        );
        if ($rows === []) {
            return;
        }
        $ids = array_map(static fn(array $r): int => (int) $r['id'], $rows);
        $masterId = (int) $ids[0];
        foreach ($rows as $row) {
            if ($row['recurrence_instance_utc'] === null && $row['recurrence_parent_id'] === null) {
                $masterId = (int) $row['id'];
            }
        }
        [$in, $params] = Db::in($ids);
        $this->undo->write((int) $calendar['user_id'], function () use ($in, $params, $calendar, $masterId, $rows): void {
            $this->db->run("UPDATE events SET deleted_at = ? WHERE id IN $in", [Time::nowDb(), ...$params]);
            $afterRows = $this->db->all("SELECT * FROM events WHERE id IN $in", $params);
            $this->undo->record((int) $calendar['user_id'], 'event', $masterId, 'delete', ['events' => $rows], ['events' => $afterRows]);
        });
        ChangeLog::record($this->db, (int) $calendar['id'], $uid, ChangeLog::OP_DELETE);
    }

    /** Upsert one calendar object (PUT): master by (calendar_id, uid), overrides by instance. */
    private function putObject(int $calendarId, string $objectUri, string $calendarData): ?string
    {
        $this->held = [];
        $calendar = $this->calendarRow($calendarId);
        $this->assertWritable($calendar);

        // Bounded BEFORE parsing: one object may carry any number of
        // RECURRENCE-ID overrides, and each becomes parser memory and then a row
        // written inside one transaction (BC-13). An event with its overrides
        // is small; a megabyte or 500 overrides is not an event.
        $problem = Ics::budgetProblem($calendarData, Limits::get('DAV_OBJECT_BYTES'), Limits::get('DAV_OVERRIDES') + 1);
        if ($problem !== null) {
            throw new Forbidden(str_replace('calendar file', 'calendar object', $problem) . ' (CALDAV:max-resource-size)');
        }

        $parsed = Ics::parse($calendarData, \BetterCal\Domain\Settings::homeTzid($this->db, (int) $calendar['user_id']), $skipped);
        if ($skipped !== []) throw new BadRequest('Calendar object was not saved: ' . Ics::skippedMessage($skipped));
        $masters = array_values(array_filter($parsed, static fn(array $p): bool => $p['recurrence_instance_utc'] === null));
        $parsedOverrides = array_values(array_filter($parsed, static fn(array $p): bool => $p['recurrence_instance_utc'] !== null));
        if (count($masters) !== 1) {
            throw new BadRequest('Calendar object must contain exactly one non-RECURRENCE-ID VEVENT');
        }
        $uid = (string) $masters[0]['uid'];
        foreach ($parsed as $p) {
            if ((string) $p['uid'] !== $uid) {
                throw new BadRequest('All VEVENTs in a calendar object must share one UID');
            }
        }
        $uriUid = DavIcs::uidFromObjectUri($objectUri);
        if ($uriUid !== $uid) {
            throw new BadRequest('Object URI must be "<UID>.ics" matching the VEVENT UID');
        }

        return $this->undo->write((int) $this->calendarRow($calendarId)['user_id'], function () use ($masters, $parsedOverrides, $calendarId, $uid): ?string {
            $this->assertAuthority((int) $this->calendarRow($calendarId)['user_id']);
            $this->assertMoveMutable($calendarId);
            $calendar = $this->calendarRow($calendarId);
            $this->assertWritable($calendar);
            $userId = (int) $calendar['user_id'];
            $existing = $this->db->all(
                'SELECT * FROM events WHERE calendar_id = ? AND uid = ?',
                [$calendarId, $uid]
            );
            $existingMaster = null;
            $existingByInstance = [];
            foreach ($existing as $row) {
                if ($row['recurrence_instance_utc'] === null && $row['recurrence_parent_id'] === null) {
                    $existingMaster = $row;
                } elseif ($row['recurrence_instance_utc'] !== null) {
                    $existingByInstance[(string) $row['recurrence_instance_utc']] = $row;
                }
            }
            // The undo snapshots hold exactly the rows the statements below
            // reach, with their links: every row of the UID, deleted ones
            // included, since a PUT brings a deleted row back (deleted_at
            // null) or removes it whole. Before, only live rows were kept,
            // so a row brought back read as made by the PUT and its undo
            // deleted it for good, links and all.
            $existingIds = array_map(static fn(array $r): int => (int) $r['id'], $existing);
            $before = $existing === [] ? null : ['events' => $existing] + Undo::linksOf($this->db, $existingIds);
            $isNewObject = $existingMaster === null || $existingMaster['deleted_at'] !== null;

            $now = Time::nowDb();
            // The one mapping of every source (Feeds::columnsOf): a client's
            // alarms are the event's reminders where it changed them, and a
            // zone it gives a time that had none is kept (#287). A deleted
            // row brought back was never the client's to see.
            $masterShown = $existingMaster !== null && $existingMaster['deleted_at'] === null ? $existingMaster : null;
            $masterCols = Feeds::columnsOf($masters[0], null, Feeds::FROM_CALDAV, $masterShown);
            if ($existingMaster !== null) {
                $masterId = (int) $existingMaster['id'];
                $this->db->update('events', $masterCols + ['deleted_at' => null, 'updated_at' => $now], 'id = ?', [$masterId]);
            } else {
                $masterId = $this->db->insert('events', $masterCols + [
                    'user_id' => $userId,
                    'calendar_id' => $calendarId,
                    'uid' => $uid,
                    'source' => 'local',
                    'created_via' => 'caldav',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            // The stored row each record of the PUT is for (Feeds::standing,
            // the one function a list's records are matched by): the row at
            // the record's key while the series keeps its form, and when the
            // PUT changes the form (timed made all-day, or back) the row
            // whose day the key is, since an equal key is then another day
            // west of UTC. A row that leaves its key lets go of it first.
            $rowFor = $existingByInstance;
            if ($existingMaster !== null) {
                $days = array_values(array_filter($existingByInstance, static fn(array $r): bool => (int) ($r['recurrence_parent_id'] ?? 0) === (int) $existingMaster['id']));
                $stand = Feeds::standing($days, $existingMaster, array_merge($existingMaster, $masterCols));
                foreach ($stand['leaving'] as $r) {
                    unset($rowFor[(string) $r['recurrence_instance_utc']]);
                }
                Events::parkInstanceKeys($this->db, array_map(static fn(array $r): int => (int) $r['id'], $stand['leaving']));
                foreach ($stand['at'] as $at => $r) {
                    $rowFor[(string) $at] ??= $r; // never over a row still at that key
                }
            }
            $feeds = new Feeds($this->db);
            $given = []; // the rows a record of the PUT was given to, by id
            foreach ($parsedOverrides as $ov) {
                $current = $rowFor[(string) $ov['recurrence_instance_utc']] ?? null;
                // A day with no row showed its series' alarms.
                $cols = Feeds::columnsOf($ov, $masterId, Feeds::FROM_CALDAV,
                    $current !== null && $current['deleted_at'] === null ? $current : array_merge($existingMaster ?? [], $masterCols));
                if ($current !== null) {
                    $given[(int) $current['id']] = true;
                }
                // A client's PUT carries values, not intent: what it changed decides (Rows from Elsewhere; Feeds::ownAfter, the sync's reading).
                $cols['override_fields'] = OwnFields::encode($feeds->ownAfter($current, $cols, $masterCols, $masterId));
                if ($current !== null) {
                    $this->db->update('events', $cols + ['deleted_at' => null, 'updated_at' => $now], 'id = ?', [(int) $current['id']]);
                } else {
                    $this->db->insert('events', $cols + [
                        'user_id' => $userId,
                        'calendar_id' => $calendarId,
                        'uid' => $uid,
                        'source' => 'local',
                        'created_via' => 'caldav',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
            // What becomes of a stored day's row the PUT gave no record to is
            // decided by the function the sync uses (Feeds::settle), for a
            // PUT as for a poll: a PUT is the whole object as the client
            // has it, and a client holds none of what is kept here alone.
            // So a row whose day the series still has keeps its tags,
            // people, reminders, answer and what refers to it on that day
            // (at its image when the client moved the series' clock or zone
            // and named its edited days anew, given to the row the record
            // made there), one holding nothing is an ordinary day again,
            // and one whose day is gone goes, named in the entry below. A
            // row a record was given to is as the record says, whatever the
            // record holds: those are left out. Before, every row no record
            // was given to was deleted outright with what it held.
            $series = $this->db->one('SELECT * FROM events WHERE id = ?', [$masterId]);
            $settled = $feeds->settle($calendarId, array_filter($existingByInstance, static fn(array $r): bool => !isset($given[(int) $r['id']])), [], [],
                static fn(array $row): array => ['seen' => true, 'was' => $existingMaster, 'series' => $series], null, $uid);
            // A client's PUT carries no tags or people: each day it makes,
            // brings back or keeps holds the series' where its list doesn't
            // name its own (OwnFields::follow), and the after snapshot below
            // records them, so its undo takes them back with the row.
            OwnFields::follow($this->db, $masterId);
            $afterRows = $this->db->all('SELECT * FROM events WHERE calendar_id = ? AND uid = ?', [$calendarId, $uid]);
            $after = ['events' => $afterRows] + Undo::linksOf($this->db, array_map(static fn(array $r): int => (int) $r['id'], $afterRows));
            $op = $isNewObject ? 'create' : 'update';
            // A row that went while it held something here alone is named,
            // by its id and date, as a poll names one (Feeds::droppedDay):
            // in the entry's details, and in its words where what it held is
            // gone with it (a row another row took over lost nothing).
            $dropped = $settled['dropped'];
            $lost = array_values(array_filter($dropped, static fn(array $d): bool => $d['why'] !== 'merged'));
            $this->undo->record($userId, 'event', $masterId, $op, $before, $after,
                $lost === [] ? null : Undo::defaultSummary('event', $op, $before, $after, \BetterCal\Domain\Settings::homeTzid($this->db, $userId)) . '; removed here: ' . Feeds::droppedWords($lost),
                $dropped === [] ? null : ['removedDays' => $dropped]);
            ChangeLog::record($this->db, $calendarId, $uid, $isNewObject ? ChangeLog::OP_ADD : ChangeLog::OP_MODIFY);

            // We re-serialize on read, so the stored bytes differ from the PUT
            // body: per sabre's contract we must not return an etag here.
            return null;
        });
    }

    // ---- Sync (RFC 6578) ----------------------------------------------

    public function getChangesForCalendar($calendarId, $syncToken, $syncLevel, $limit = null)
    {
        $current = $this->db->scalar('SELECT synctoken FROM calendars WHERE id = ?', [(int) $calendarId]);
        if ($current === null) {
            return null;
        }
        $current = (int) $current;
        $result = ['syncToken' => $current, 'added' => [], 'modified' => [], 'deleted' => []];

        if ($syncToken !== null && $syncToken !== '' && (int) $syncToken > 0) {
            $since = (int) $syncToken;
            if ($since > $current) {
                return null; // bogus/foreign token: force a full resync
            }
            $sql = 'SELECT uri, operation FROM dav_changes
                    WHERE calendar_id = ? AND synctoken >= ? AND synctoken < ?
                    ORDER BY synctoken, id';
            if (is_int($limit) && $limit > 0) {
                $sql .= ' LIMIT ' . $limit;
            }
            $latest = [];
            foreach ($this->db->all($sql, [(int) $calendarId, $since, $current]) as $row) {
                // Rows recorded before object names were made path-safe can hold
                // a raw "/" (F7): name them the way the object is named now.
                $uid = DavIcs::uidFromObjectUri((string) $row['uri']);
                $latest[$uid !== null ? DavIcs::objectUri($uid) : (string) $row['uri']] = (int) $row['operation'];
            }
            foreach ($latest as $uri => $op) {
                match ($op) {
                    ChangeLog::OP_ADD => $result['added'][] = $uri,
                    ChangeLog::OP_MODIFY => $result['modified'][] = $uri,
                    ChangeLog::OP_DELETE => $result['deleted'][] = $uri,
                    default => null,
                };
            }
            return $result;
        }

        // Initial sync: everything is an add.
        $rows = $this->db->all(
            'SELECT uid FROM events WHERE calendar_id = ? AND deleted_at IS NULL
               AND recurrence_parent_id IS NULL AND recurrence_instance_utc IS NULL',
            [(int) $calendarId]
        );
        foreach ($rows as $row) {
            $result['added'][] = DavIcs::objectUri((string) $row['uid']);
        }
        return $result;
    }

    // ---- Helpers ------------------------------------------------------

    /** @param array<string,mixed> $row from getCalendarObjects query */
    private function objectMeta(array $row): array
    {
        $updated = max((string) $row['updated_at'], (string) ($row['override_updated_at'] ?? ''));
        return [
            'id' => (int) $row['id'],
            // Sabre's default calendarQuery fetches each body by calendarid.
            'calendarid' => (int) $row['calendar_id'],
            'uri' => DavIcs::objectUri((string) $row['uid']),
            'lastmodified' => Time::fromDb($updated)->getTimestamp(),
            'etag' => '"' . DavIcs::etag($updated, (int) $row['id']) . '"',
            'component' => 'vevent',
        ];
    }

    /** @return array<string,mixed> */
    private function calendarRow(mixed $calendarId): array
    {
        $row = $this->db->one('SELECT * FROM calendars WHERE id = ?', [(int) $calendarId]);
        if ($row === null) {
            throw new \Sabre\DAV\Exception\NotFound('Calendar not found');
        }
        return $row;
    }

    /** @param array<string,mixed> $calendar */
    private function assertWritable(array $calendar): void
    {
        if (!self::writableKind((string) $calendar['kind'])) {
            throw new Forbidden($calendar['kind'] === 'plugin'
                ? 'This calendar is managed by a plugin; its events are read-only'
                : 'This calendar is a read-only feed subscription; changes must be made at the source');
        }
    }

    /** Moving is temporary, so CalDAV reports 409 rather than permanent read-only 403. */
    private function assertMoveMutable(int $calendarId): void
    {
        try {
            CalendarMoveGuard::lockAndAssertMutable($this->db, [$calendarId]);
        } catch (\BetterCal\Http\HttpError $e) {
            if ($e->errorCode === 'calendar_moving') {
                throw new Conflict($e->getMessage());
            }
            throw $e;
        }
    }

    /** Feeds and plugin calendars are filled by their source; a client edit would be overwritten on the next sync. */
    public static function writableKind(string $kind): bool
    {
        return $kind !== 'subscribed' && $kind !== 'plugin';
    }

    private static function emailFromPrincipal(string $principalUri): string
    {
        $pos = strrpos($principalUri, '/');
        return $pos === false ? $principalUri : substr($principalUri, $pos + 1);
    }
}
