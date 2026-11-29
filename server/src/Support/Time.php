<?php

declare(strict_types=1);

namespace BetterCal\Support;

final class Time
{
    public const DB = 'Y-m-d H:i:s';

    /** Common US abbreviations normalized to IANA zones. */
    private const TZ_ALIASES = [
        'PDT' => 'America/Los_Angeles', 'PST' => 'America/Los_Angeles',
        'MDT' => 'America/Denver', 'MST' => 'America/Denver',
        'CDT' => 'America/Chicago', 'CST' => 'America/Chicago',
        'EDT' => 'America/New_York', 'EST' => 'America/New_York',
        'Z' => 'UTC', 'GMT' => 'UTC', 'UT' => 'UTC',
    ];

    private static ?\DateTimeZone $utc = null;

    public static function utc(): \DateTimeZone
    {
        return self::$utc ??= new \DateTimeZone('UTC');
    }

    /** Resolve a tzid (IANA name or common abbreviation) to a valid zone; UTC fallback. */
    public static function zone(?string $tzid): \DateTimeZone
    {
        if ($tzid === null || $tzid === '') {
            return self::utc();
        }
        $tzid = self::TZ_ALIASES[strtoupper($tzid)] ?? $tzid;
        try {
            return new \DateTimeZone($tzid);
        } catch (\Exception) {
            return self::utc();
        }
    }

    /**
     * The zone a timed event's clock is shown in: its own, unless that's UTC,
     * which is how plugins, feeds that write their times with a Z, and imports
     * store an instant with no place. Then it's the owner's Home zone, when
     * one is set, so a 3:35 PM tide never reads as 11:35 PM.
     */
    public static function displayZone(?string $tzid, ?string $homeTzid): \DateTimeZone
    {
        $own = self::normalizeTzid($tzid);
        if ($own !== 'UTC' || $homeTzid === null || $homeTzid === '') {
            return self::zone($own);
        }
        return self::zone($homeTzid);
    }

    /**
     * The clock an event's day is read on: which day an event belongs to is
     * its start read on this clock (dayOf). An all-day event is a date,
     * stored as a UTC midnight with tzid UTC (0.9.16, migration 035; the
     * series model's "Zones, DST and All-Day Days": an all-day series' local
     * day is its UTC date), so its day is its UTC date whatever zone is
     * passed. A timed event's day is the date of its instant on $tz: its own
     * zone, or the clock a caller reads it on (the Home clock when two copies
     * of one event are compared). Before this, the window's serializer,
     * Review and the duplicate check read an all-day day in the row's zone
     * instead; every all-day row is stored with tzid UTC, so the two readings
     * agreed on every row, and the UTC date is the one kept because it is the
     * stored form. Every "which day is this on" reads it here; nothing else
     * formats a stored boundary as a date.
     */
    public static function dayZone(bool $allDay, \DateTimeZone|string|null $tz): \DateTimeZone
    {
        if ($allDay) {
            return self::utc();
        }
        return $tz instanceof \DateTimeZone ? $tz : self::zone($tz);
    }

    /** The day a boundary is on, as "Y-m-d": its instant read on dayZone. */
    public static function dayOf(\DateTimeImmutable $at, bool $allDay, \DateTimeZone|string|null $tz): string
    {
        return $at->setTimezone(self::dayZone($allDay, $tz))->format('Y-m-d');
    }

    /**
     * The date a day of a repeating event is, from its key: the key read
     * under the series it was written for, in that series' form and zone
     * (its date when all-day, its own zone's day when timed), never the
     * day row's own form or zone and never UTC's. The one reading for every
     * sentence that names a day by its key. "Y-m-d".
     *
     * @param array<string,mixed> $series the series' row as the key was written under (all_day, tzid)
     */
    public static function keyDay(string $key, array $series): string
    {
        return self::dayOf(self::fromDb($key), (int) ($series['all_day'] ?? 0) === 1, (string) (($series['tzid'] ?? '') ?: 'UTC'));
    }

    /** Whether a tzid names a zone (an IANA name or a common abbreviation), where zone() would fall back to UTC for one that doesn't. */
    public static function isZone(string $tzid): bool
    {
        $tzid = self::TZ_ALIASES[strtoupper(trim($tzid))] ?? trim($tzid);
        try {
            return $tzid !== '' && new \DateTimeZone($tzid) instanceof \DateTimeZone;
        } catch (\Exception) {
            return false;
        }
    }

    /** Normalize a tzid string to a valid IANA identifier ('UTC' fallback). */
    public static function normalizeTzid(?string $tzid): string
    {
        return self::zone($tzid)->getName();
    }

    /**
     * An all-day boundary as the UTC instant of midnight, in the event's zone,
     * of the calendar date WRITTEN in the string.
     *
     * An all-day event is a date, not an instant, so the date portion is read
     * literally and any time or offset after it is ignored. Converting the
     * instant into the event's zone first (the old behaviour) moved the event
     * a day whenever the sender's offset and the event's zone disagreed:
     * "2026-06-02T00:00:00+01:00" from a browser in Lisbon is June 1 in Los
     * Angeles, and the server's own serialization ("…T00:00:00+00:00") echoed
     * back by an API client was the previous day anywhere west of UTC.
     *
     * This is the write-side twin of the serializer, which already emits the
     * literal date, so a read followed by a write is now the identity in every
     * zone.
     *
     * Three shapes arrive:
     *   "2026-06-02"                  a date: what current clients send.
     *   "2026-06-02T00:00:00+01:00"   midnight somewhere: the date is literal,
     *                                 whatever the offset (a browser's local
     *                                 midnight, or our own +00:00 echoed back).
     *   "2026-06-02T19:00:00-07:00"   a time of day (a timed event being made
     *                                 all-day): the sender's own date, June 2.
     */
    public static function parseAllDay(string $iso, ?string $tzid): \DateTimeImmutable
    {
        $iso = trim($iso);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:$|[T ](\d{2}):(\d{2}))/', $iso, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new \InvalidArgumentException('invalid all-day date: ' . $iso);
        }
        return (new \DateTimeImmutable("$m[1]-$m[2]-$m[3] 00:00:00", self::zone($tzid)))->setTimezone(self::utc());
    }

    /** The forms parseWire reads: a calendar date, alone or with a clock and an optional offset. */
    private const WIRE = '/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d{1,9})?)?(?:(Z)|([+-])(\d{2}):?(\d{2}))?)?$/i';

    /**
     * A date or a time as an API request wrote it, as a UTC instant: what
     * parseIso gives for the same text, once the text is known to name a
     * date and a time that exist. $field is the request's own name for the
     * value, said in the refusal.
     *
     * The text is an ISO 8601 calendar date, alone or with a clock (HH:MM,
     * with optional seconds and a fraction of one) and an optional offset
     * (Z, ±HH:MM or ±HHMM), and every part is a value that exists: the day
     * in that month of that year, an hour to 23, a minute and a second to
     * 59, an offset within the 14 hours any zone has. PHP's own parser,
     * which parseIso hands its text to, takes a part that does not exist
     * into the next unit: 30 February is 2 March, month 00 the December
     * before, day 00 the last day of the month before, hour 24 the next
     * day. A request naming one was saved as another date and answered as
     * a success. Here it is refused, and so is text in any other form,
     * which that parser might read as anything.
     *
     * Whether a wall clock exists in its zone on that day is not asked
     * here: a clock the spring change skips is a real request, read by its
     * own rule (decisions.md, "A clock time the spring change skips").
     *
     * For what a request says. Another program's data (a feed, an import,
     * a CalDAV client's object, a model's or a mail reader's draft) is read
     * as before, by its own reader or by parseIso.
     *
     * @throws \InvalidArgumentException naming $field
     */
    public static function parseWire(string $iso, ?string $assumeTzid, string $field): \DateTimeImmutable
    {
        $iso = trim($iso);
        if (preg_match(self::WIRE, $iso, $m, PREG_UNMATCHED_AS_NULL) !== 1) {
            throw new \InvalidArgumentException("$field is not a date or time in a form read here (YYYY-MM-DD, or YYYY-MM-DDTHH:MM:SS with an optional offset): " . mb_substr($iso, 0, 60));
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new \InvalidArgumentException("$field names a date that does not exist: $iso");
        }
        if ((int) ($m[4] ?? 0) > 23 || (int) ($m[5] ?? 0) > 59 || (int) ($m[6] ?? 0) > 59) {
            throw new \InvalidArgumentException("$field names a time that does not exist: $iso");
        }
        if ((int) ($m[9] ?? 0) * 60 + (int) ($m[10] ?? 0) > 14 * 60 || (int) ($m[10] ?? 0) > 59) {
            throw new \InvalidArgumentException("$field names an offset that does not exist: $iso");
        }
        return self::parseIso($iso, $assumeTzid);
    }

    /**
     * The end a repeat rule names (UNTIL), as an API request wrote it, is a
     * date that exists, and its clock one too: YYYYMMDD, or YYYYMMDDTHHMMSS
     * with or without Z. A rule with no UNTIL, or one whose UNTIL is not in
     * either form (the rule's own validation refuses that), passes. The
     * expander works a rule's end out by arithmetic, so 30 February ran the
     * series to 2 March and month 13 into the next year.
     *
     * @throws \InvalidArgumentException naming $field
     */
    public static function assertRuleEnd(string $rrule, string $field): void
    {
        if (preg_match('/(?:^|;)\s*UNTIL=(\d{4})(\d{2})(\d{2})(?:T(\d{2})(\d{2})(\d{2})Z?)?\s*(?:;|$)/i', $rrule, $m) !== 1) {
            return;
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new \InvalidArgumentException("$field ends on a date that does not exist: UNTIL=" . $m[1] . $m[2] . $m[3]);
        }
        if ((int) ($m[4] ?? 0) > 23 || (int) ($m[5] ?? 0) > 59 || (int) ($m[6] ?? 0) > 59) {
            throw new \InvalidArgumentException("$field ends at a time that does not exist: UNTIL=" . $m[1] . $m[2] . $m[3] . 'T' . $m[4] . $m[5] . $m[6]);
        }
    }

    /**
     * Parse an ISO8601 string (with or without offset) into a UTC instant,
     * as PHP's parser reads it: lenient, and a part that does not exist is
     * taken into the next unit (30 February is 2 March). What a request
     * says goes through parseWire first.
     */
    public static function parseIso(string $iso, ?string $assumeTzid = null): \DateTimeImmutable
    {
        $iso = trim($iso);
        if ($iso === '') {
            throw new \InvalidArgumentException('empty datetime');
        }
        $hasOffset = (bool) preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $iso);
        try {
            $dt = $hasOffset
                ? new \DateTimeImmutable($iso)
                : new \DateTimeImmutable($iso, self::zone($assumeTzid));
        } catch (\Exception $e) {
            throw new \InvalidArgumentException('invalid datetime: ' . $iso, 0, $e);
        }
        return $dt->setTimezone(self::utc());
    }

    public static function toDb(\DateTimeImmutable $dt): string
    {
        return $dt->setTimezone(self::utc())->format(self::DB);
    }

    public static function fromDb(string $db): \DateTimeImmutable
    {
        $dt = \DateTimeImmutable::createFromFormat(self::DB, $db, self::utc());
        if ($dt === false) {
            throw new \InvalidArgumentException('invalid db datetime: ' . $db);
        }
        return $dt;
    }

    /** ISO8601 with offset. */
    public static function iso(\DateTimeImmutable $dt): string
    {
        return $dt->format('Y-m-d\TH:i:sP');
    }

    /** UTC db string rendered as ISO8601 in the given tzid. */
    public static function dbToIso(string $db, ?string $tzid = null): string
    {
        return self::iso(self::fromDb($db)->setTimezone(self::zone($tzid)));
    }

    /**
     * Seconds the tests move the clock on (0 everywhere else): a test makes "a later second" an event it controls,
     * never a wait for the wall clock. Nothing in production sets it.
     */
    public static int $testOffsetSeconds = 0;

    public static function nowUtc(): \DateTimeImmutable
    {
        $now = new \DateTimeImmutable('now', self::utc());
        return self::$testOffsetSeconds === 0 ? $now : $now->modify((self::$testOffsetSeconds > 0 ? '+' : '') . self::$testOffsetSeconds . ' seconds');
    }

    public static function nowDb(): string
    {
        return self::nowUtc()->format(self::DB);
    }
}
