<?php

declare(strict_types=1);

use BetterCal\Dav\ChangeLog;
use BetterCal\Domain\Recurrence;
use BetterCal\Domain\Series\Cal;
use BetterCal\Infra\Db;
use BetterCal\Support\Time;

/**
 * Stored keys on the app's own expander (1.5.0). An edited day's key
 * (events.recurrence_instance_utc) and a skip (a master's exdates_json) name
 * an occurrence by its instant. Up to 1.5.0 the expander was sabre/vobject's
 * stepping, whose readings the new expander doesn't share: a weekday list
 * kept the clock a spring gap pushed it to for the rest of the series, a
 * rule naming its hour drifted by a half-hour change, a yearly or monthly
 * clock in a repeated hour was its second instant, a weekly or daily rule
 * with BYHOUR left its BYMINUTE unread. A key such a reading wrote names no
 * occurrence now, so the edited day would show as well as the occurrence it
 * edits, and a skip would skip nothing.
 *
 * The rule: a key that is an occurrence of the old reading (sabre's stepping
 * from the stored start, for the frequencies the old expander left to it)
 * and not of the new one, on a local day where the new expansion has
 * exactly one occurrence, moves to that occurrence. Every key a series
 * stores is a candidate, its first and last occurrences included; the old
 * reading is walked from the start to the last of them, and no further than
 * the series' own COUNT or UNTIL. An edited day whose time is inherited (not
 * one of its own fields) moves with its key, so it shows where the series
 * does that day; one that owns its time stays where it shows. Two keys
 * moving to one: an edited day stays where it is (two rows can't share a
 * key), a skip is the same skip once. Every other key is left as it is: one
 * of the new expansion, an old one on a day the new one gives several
 * occurrences or none, or a key no expander gave. Timed series only: an
 * all-day series' keys are its UTC dates, which no clock rule moves.
 *
 * The live rows only. Until 1.5.10 this also rewrote the undo journal's
 * snapshots by the same mapping; every entry it could reach is in journal
 * format 1, which migration 077 makes log only in the same update, so that
 * half served no undo and is gone.
 *
 * Idempotent and restartable: a moved key is an occurrence of the new
 * expansion, so a run again (after a full run, or one cut off after some
 * series) moves nothing it moved already. With $dryRun nothing is written
 * and the summary says how many rows it would change. $afterSeries (a test
 * seam) is called with each series id once its transaction commits.
 */
return static function (Db $db, bool $dryRun = false, ?callable $afterSeries = null): string {
    $skipsOf = static function (array $row): array {
        try {
            return Recurrence::decodeExdates($row['exdates_json'] ?? null);
        } catch (\InvalidArgumentException) {
            return []; // quarantined over its limit: no path reads it
        }
    };

    // The old reading, for the frequencies the old expander left to sabre:
    // not MINUTELY or SECONDLY (its own steps, the new expander's), not a
    // rule with BYSETPOS or a yearly one naming its days by number (read a
    // period at a time, as the new one does). Walked from the start to
    // $through and no further than the rule's own COUNT (UNTIL ends sabre's
    // walk itself), never asking for an occurrence after the last one
    // wanted: sabre searches on far where a rule has no further day. Null:
    // no old reading to undo.
    $oldKeys = static function (array $master, string $through): ?array {
        $parts = Recurrence::rruleParts((string) $master['rrule']);
        $freq = $parts['FREQ'] ?? '';
        if (!in_array($freq, ['HOURLY', 'DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true) || isset($parts['BYSETPOS'])
            || ($freq === 'YEARLY' && (isset($parts['BYWEEKNO']) || isset($parts['BYYEARDAY'])))) {
            return null;
        }
        $count = isset($parts['COUNT']) ? max(1, (int) $parts['COUNT']) : null;
        $start = Time::fromDb((string) $master['start_utc'])->setTimezone(Time::zone((string) $master['tzid']));
        $it = new \Sabre\VObject\Recur\RRuleIterator((string) $master['rrule'], $start);
        $out = [];
        for ($it->rewind(), $n = 1; $it->valid(); $it->next(), $n++) {
            $key = Time::toDb(\DateTimeImmutable::createFromInterface($it->current()));
            if ($key > $through) {
                break;
            }
            $out[$key] = true;
            if ($key === $through || ($count !== null && $n >= $count)) {
                break;
            }
        }
        return $out;
    };

    // The reading of a series over the keys it stores: where each key goes.
    // ['to' => key => the occurrence it moves to, 'isNew' => key => true].
    // Null: a rule neither expander reads, which names no key to move.
    $reading = static function (array $master, array $keys) use ($oldKeys): ?array {
        $keys = array_values(array_unique($keys));
        if ($keys === []) {
            return ['to' => [], 'isNew' => []];
        }
        $zone = Time::zone((string) $master['tzid']);
        $dayOf = static fn(string $key): int => Cal::dnOf(Time::fromDb($key)->setTimezone($zone));
        // The new expansion, by local day, through two days past the last
        // key, so its day is whole.
        $end = Time::fromDb(max($keys))->modify('+2 days')->getTimestamp();
        $byDay = [];
        $isNew = [];
        try {
            foreach (Recurrence::iterator($master) as $t) {
                if ($t->getTimestamp() > $end) {
                    break;
                }
                $k = Time::toDb($t);
                $byDay[Cal::dnOf($t->setTimezone($zone))][] = $k;
                $isNew[$k] = true;
            }
        } catch (\Throwable) {
            return null; // RuleNotReadable, WalkIncomplete, a rule over its limits
        }
        $others = array_values(array_filter($keys, static fn(string $k): bool => !isset($isNew[$k])));
        $to = [];
        if ($others !== []) {
            try {
                $old = $oldKeys($master, max($others));
            } catch (\Throwable) {
                $old = null;
            }
            foreach ($others as $k) {
                if ($old === null || !isset($old[$k])) {
                    continue; // no expander gave it: not an identity this rewrites
                }
                $day = $byDay[$dayOf($k)] ?? [];
                if (count($day) === 1) {
                    $to[$k] = $day[0];
                }
            }
        }
        return ['to' => $to, 'isNew' => $isNew];
    };

    // A series' edited-day rows and skips as the reading moves them. Rows
    // (each with id, recurrence_instance_utc, start_utc, end_utc,
    // override_fields) come back changed, by id; skips come back as a list
    // when they changed, else null. 'left': keys on no new occurrence, left
    // as they are. Pure.
    $move = static function (array $reading, array $rows, array $skips): array {
        $to = $reading['to'];
        $changedRows = [];
        $left = 0;
        $taken = array_fill_keys(array_map(static fn(array $r): string => (string) $r['recurrence_instance_utc'], $rows), true);
        foreach ($rows as $row) {
            $key = (string) $row['recurrence_instance_utc'];
            $target = $to[$key] ?? null;
            if ($target === null || isset($taken[$target])) {
                if (!isset($reading['isNew'][$key])) {
                    $left++;
                }
                continue;
            }
            unset($taken[$key]);
            $taken[$target] = true;
            $own = json_decode((string) ($row['override_fields'] ?? ''), true);
            // An inherited time follows its key; an own one stays. With no
            // list (rows older than 063, filled by 078 after this), a row at
            // its key inherits.
            $inherits = is_array($own) ? !in_array('time', $own, true) && !in_array('date', $own, true) : (string) $row['start_utc'] === $key;
            $shift = $inherits ? Time::fromDb($target)->getTimestamp() - Time::fromDb($key)->getTimestamp() : 0;
            $by = ($shift >= 0 ? '+' : '') . $shift . ' seconds';
            $changedRows[$row['id']] = ['recurrence_instance_utc' => $target,
                'start_utc' => Time::toDb(Time::fromDb((string) $row['start_utc'])->modify($by)),
                'end_utc' => Time::toDb(Time::fromDb((string) $row['end_utc'])->modify($by))] + $row;
        }
        $newSkips = [];
        $skipsMoved = 0;
        foreach ($skips as $key) {
            $target = $to[$key] ?? $key;
            if ($target !== $key) {
                $skipsMoved++;
            } elseif (!isset($reading['isNew'][$key])) {
                $left++;
            }
            if (!in_array($target, $newSkips, true)) {
                $newSkips[] = $target; // the same skip once
            }
        }
        return ['rows' => $changedRows, 'skips' => $newSkips === $skips ? null : $newSkips, 'skipsMoved' => $skipsMoved, 'left' => $left];
    };

    $series = $keysMoved = $skipsMoved = $left = $unread = 0;
    $after = 0;
    while (true) {
        $masters = $db->all("SELECT * FROM events WHERE id > ? AND rrule IS NOT NULL AND rrule <> '' AND recurrence_parent_id IS NULL AND all_day = 0 ORDER BY id LIMIT 200", [$after]);
        if ($masters === []) {
            break;
        }
        $after = (int) end($masters)['id'];
        foreach ($masters as $master) {
            if (!isset($master['start_utc'])) {
                continue;
            }
            $id = (int) $master['id'];
            $edited = $db->all('SELECT id, recurrence_instance_utc, start_utc, end_utc, override_fields FROM events WHERE recurrence_parent_id = ? AND recurrence_instance_utc IS NOT NULL', [$id]);
            $skips = $skipsOf($master);
            if ($edited === [] && $skips === []) {
                continue;
            }
            $r = $reading($master, array_merge(array_column($edited, 'recurrence_instance_utc'), $skips));
            if ($r === null) {
                $unread++;
                continue;
            }
            $m = $move($r, $edited, $skips);
            $writes = [];
            foreach ($m['rows'] as $rowId => $row) {
                $writes[] = ['UPDATE events SET recurrence_instance_utc = ?, start_utc = ?, end_utc = ? WHERE id = ?', [$row['recurrence_instance_utc'], $row['start_utc'], $row['end_utc'], (int) $rowId]];
            }
            if ($m['skips'] !== null) {
                $writes[] = ['UPDATE events SET exdates_json = ? WHERE id = ?', [json_encode($m['skips']), $id]];
            }
            $keysMoved += count($m['rows']);
            $skipsMoved += $m['skipsMoved'];
            $left += $m['left'];
            if ($writes === []) {
                continue;
            }
            $series++;
            if ($dryRun) {
                continue;
            }
            $db->tx(static function () use ($db, $writes, $master): void {
                foreach ($writes as [$sql, $params]) {
                    $db->run($sql, $params);
                }
                // CalDAV clients and open tabs fetch the series again.
                ChangeLog::record($db, (int) $master['calendar_id'], (string) $master['uid'], ChangeLog::OP_MODIFY);
            });
            ChangeLog::touchAccount($db, (int) $master['user_id']);
            if ($afterSeries !== null) {
                $afterSeries($id);
            }
        }
    }
    return sprintf('%s%d series, %d edited-day key%s and %d skip%s %s; %d key%s left on no occurrence; %d series unread',
        $dryRun ? 'dry run: ' : '', $series, $keysMoved, $keysMoved === 1 ? '' : 's', $skipsMoved, $skipsMoved === 1 ? '' : 's',
        $dryRun ? 'would move' : 'moved', $left, $left === 1 ? '' : 's', $unread);
};
