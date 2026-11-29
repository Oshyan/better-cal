<?php

declare(strict_types=1);

namespace BetterCal\Dav;

use BetterCal\Infra\Db;

/**
 * CalDAV change journal. Every event mutation (DAV, API, or feed poll) bumps
 * the calendar's synctoken and appends a dav_changes row so sync-collection
 * clients (iOS/macOS/Android) pick up deltas cheaply.
 *
 * Following sabre's PDO backend semantics: the change row carries the token
 * value *before* the bump, and getChanges selects synctoken >= client-token.
 */
final class ChangeLog
{
    public const OP_ADD = 1;
    public const OP_MODIFY = 2;
    public const OP_DELETE = 3;

    /**
     * Move the account's change marker (users.change_seq, part of
     * /changes/cursor) for background work that changes what the app shows
     * without changing an event's calendar data: filter verdicts, duplicate
     * links. Open tabs then refetch the visible window, merged in place. Only
     * call it when something visible actually changed.
     */
    public static function touchAccount(Db $db, int $userId): void
    {
        try {
            $db->run('UPDATE users SET change_seq = change_seq + 1 WHERE id = ?', [$userId]);
        } catch (\PDOException $e) {
            error_log('change marker failed for user ' . $userId . ': ' . $e->getMessage());
        }
    }

    /**
     * Journal one object, in the transaction of the change it journals (the
     * caller's Undo::write or tx): a failure here fails the change with it,
     * so no change is saved with CalDAV clients left untold.
     */
    public static function record(Db $db, int $calendarId, string $uid, int $op): void
    {
        self::assertWithChange($db);
        $token = $db->scalar('SELECT synctoken FROM calendars WHERE id = ?' . $db->forUpdate(), [$calendarId]);
        if ($token === null) {
            return; // calendar gone (cascade delete); nothing to journal
        }
        $db->insert('dav_changes', [
            'calendar_id' => $calendarId,
            'uri' => DavIcs::objectUri($uid),
            'operation' => $op,
            'synctoken' => (int) $token,
        ]);
        $db->run('UPDATE calendars SET synctoken = synctoken + 1 WHERE id = ?', [$calendarId]);
    }

    /**
     * record() for many objects of one calendar (an undo putting back a
     * calendar of tens of thousands of events): the same rows, each with
     * the token it would have had, in a few statements rather than three
     * per object.
     *
     * @param list<string> $uids
     */
    public static function recordMany(Db $db, int $calendarId, array $uids, int $op): void
    {
        if ($uids === []) {
            return;
        }
        self::assertWithChange($db);
        $token = $db->scalar('SELECT synctoken FROM calendars WHERE id = ?' . $db->forUpdate(), [$calendarId]);
        if ($token === null) {
            return; // calendar gone (cascade delete); nothing to journal
        }
        $token = (int) $token;
        foreach (array_chunk($uids, 500) as $chunk) {
            $params = [];
            foreach ($chunk as $uid) {
                array_push($params, $calendarId, DavIcs::objectUri((string) $uid), $op, $token++);
            }
            $db->run('INSERT INTO dav_changes (calendar_id, uri, operation, synctoken) VALUES '
                . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?)')), $params);
        }
        $db->run('UPDATE calendars SET synctoken = synctoken + ? WHERE id = ?', [count($uids), $calendarId]);
    }

    /**
     * Drop the journal rows no sync can read (#286): a client holding any
     * token is told of an object by its newest row at or after that token
     * (CalendarBackend::getChangesForCalendar keeps the last operation it
     * reads per object), and every row of an object is older than its
     * newest, so whenever an older row is at or after a token the newest is
     * too, and the older one changes nothing a client is told. A row is
     * dropped when a row of the same calendar and object name comes after
     * it in the order the reader reads (token, then id); the newest row of
     * each object stays, so the table is bounded by the number of objects a
     * calendar has had. Nothing else is touched: no event, no calendar, no
     * token. Each calendar's rows are read newest first a page at a time on
     * its (calendar_id, synctoken) index, holding only the names seen; at
     * most $batch * $batches rows go in a run, a statement per $batch, the
     * rest left for the next (the worker's daily pass). Returns how many
     * went.
     */
    public static function pruneSuperseded(Db $db, int $batch = 1000, int $batches = 20): int
    {
        $batch = max(1, $batch);
        $room = $batch * max(1, $batches);
        $gone = 0;
        $calendars = array_map('intval', array_column($db->all('SELECT DISTINCT calendar_id FROM dav_changes'), 'calendar_id'));
        foreach ($calendars as $calendarId) {
            $seen = [];
            $drop = [];
            $after = null; // [synctoken, id] of the last row read
            do {
                $rows = $db->all(
                    'SELECT id, uri, synctoken FROM dav_changes WHERE calendar_id = ?'
                    . ($after === null ? '' : ' AND (synctoken < ? OR (synctoken = ? AND id < ?))')
                    . ' ORDER BY synctoken DESC, id DESC LIMIT 5000',
                    $after === null ? [$calendarId] : [$calendarId, $after[0], $after[0], $after[1]]
                );
                foreach ($rows as $row) {
                    if (isset($seen[(string) $row['uri']])) {
                        $drop[] = (int) $row['id'];
                    } else {
                        $seen[(string) $row['uri']] = true;
                    }
                    $after = [(int) $row['synctoken'], (int) $row['id']];
                }
            } while (count($rows) === 5000 && count($drop) < $room - $gone);
            foreach (array_chunk(array_slice($drop, 0, $room - $gone), $batch) as $chunk) {
                [$in, $params] = Db::in($chunk);
                $gone += $db->run("DELETE FROM dav_changes WHERE calendar_id = ? AND id IN $in", [$calendarId, ...$params])->rowCount();
            }
            if ($gone >= $room) {
                break;
            }
        }
        return $gone;
    }

    /**
     * A journal row belongs to the transaction of the change it tells
     * about: written in one of its own, it could fail with the change
     * already saved, or commit without it.
     */
    private static function assertWithChange(Db $db): void
    {
        if (!$db->pdo()->inTransaction()) {
            throw new \LogicException('ChangeLog: a journal row written outside the transaction of the change it journals');
        }
    }

    /**
     * Journal an event update given before/after rows; a calendar move is a
     * delete on the old calendar plus an add on the new one.
     *
     * @param array<string,mixed> $before
     * @param array<string,mixed> $after
     */
    public static function recordUpdate(Db $db, array $before, array $after): void
    {
        $beforeCal = (int) $before['calendar_id'];
        $afterCal = (int) $after['calendar_id'];
        if ($beforeCal !== $afterCal) {
            self::record($db, $beforeCal, (string) $before['uid'], self::OP_DELETE);
            self::record($db, $afterCal, (string) $after['uid'], self::OP_ADD);
            return;
        }
        self::record($db, $afterCal, (string) $after['uid'], self::OP_MODIFY);
    }
}
