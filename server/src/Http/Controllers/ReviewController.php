<?php

declare(strict_types=1);

namespace BetterCal\Http\Controllers;

use BetterCal\Domain\Calendars;
use BetterCal\Domain\Duplicates;
use BetterCal\Domain\Plugins;
use BetterCal\Domain\Proposals;
use BetterCal\Domain\Rsvp;
use BetterCal\Domain\ReviewQueue;
use BetterCal\Http\Request;
use BetterCal\Http\Response;
use BetterCal\Support\Time;

/**
 * The Review queue: everything waiting on the owner's decision, in one list.
 *
 * Nine kinds, one shape. Each item says what it is, what it would do, and
 * carries its own `actions` ({name, label, method, path, body?}) for a signed-in
 * browser. Bearer-token callers can inspect the queue but receive no actions:
 *
 *   invite_new     a first-time emailed invitation, held before event creation
 *   invite_change  an emailed change to an invitation already on the calendar,
 *                  held instead of applied (ReviewQueue; BC-07)
 *   mail_limit     a bounded notice that public-mail automation hit a capacity
 *   model_limit    a bounded prompt-filter capacity notice for one calendar
 *   rsvp           an invitation not answered yet (events.invite_json)
 *   proposal       a plan a plugin suggests (plugin_proposals)
 *   duplicate      two events that may be one, arriving by two routes (#9)
 *   subscription   an ICS feed whose updates need an owner decision
 *   plugin         a plugin turned off because the API key that enabled it was revoked
 *   google_half    a series change that stopped half way at Google (Finish, Put back)
 *   google_differs Google kept something else than a series change said (a notice)
 *   google_empty   a Google calendar's whole read listed nothing; nothing removed (a notice)
 *   google_read_only a Google calendar Google now lets this account only view (or see busy
 *                  times of): read-only here until editing is restored there (a notice)
 *   google_not_shown a Google calendar Google no longer shows to this account (a notice)
 *
 * invite_new, invite_change, mail_limit and model_limit are stored by the queue itself;
 * the others live where they always did and keep their own endpoints,
 * which the actions point at.
 */
final class ReviewController
{
    public function __construct(
        private readonly ReviewQueue $queue,
        private readonly Proposals $proposals,
        private readonly Calendars $calendars,
        private readonly ?Duplicates $duplicates = null,
        private readonly ?Rsvp $rsvp = null,
        private readonly ?Plugins $plugins = null,
        private readonly ?\BetterCal\Domain\Events $events = null,
    )
    {
    }

    /** GET /review?status=open|all */
    public function index(Request $req): Response
    {
        $userId = (int) $req->user['id'];
        $openOnly = (string) ($req->query['status'] ?? 'open') !== 'all';
        $canDecide = $req->authMethod === 'session';
        $this->queue->closeOrphans($userId);

        $items = [];
        $storedItems = $this->queue->listFor($userId, $openOnly, isset($req->query['before']) ? max(1, (int) $req->query['before']) : null);
        $mailSettings = $this->queue->mailSettings($userId);
        foreach ($storedItems as $c) {
            if ($c['kind'] === 'subscription' || $c['kind'] === ReviewQueue::KIND_GOOGLE_HALF) {
                continue; // a paused feed's or a half-done change's notice row: listed below, from its state now
            }
            $open = $c['status'] === 'open';
            if (in_array($c['kind'], [ReviewQueue::KIND_MAIL_LIMIT, ReviewQueue::KIND_MODEL_LIMIT, ReviewQueue::KIND_MAIL_ERROR, ReviewQueue::KIND_GOOGLE_DIFFERS, ReviewQueue::KIND_GOOGLE_EMPTY, ReviewQueue::KIND_GOOGLE_READ_ONLY, ReviewQueue::KIND_GOOGLE_NOT_SHOWN], true)) {
                $isModel = $c['kind'] === ReviewQueue::KIND_MODEL_LIMIT;
                $dismissPath = match ($c['kind']) {
                    ReviewQueue::KIND_MAIL_ERROR => "/review/mail-errors/{$c['id']}/dismiss",
                    ReviewQueue::KIND_GOOGLE_DIFFERS, ReviewQueue::KIND_GOOGLE_EMPTY, ReviewQueue::KIND_GOOGLE_READ_ONLY, ReviewQueue::KIND_GOOGLE_NOT_SHOWN => "/review/google-differences/{$c['id']}/dismiss",
                    default => $isModel ? "/review/model-limits/{$c['id']}/dismiss" : "/review/mail-limits/{$c['id']}/dismiss",
                };
                $items[] = [
                    'key' => $c['kind'] . ':' . $c['id'],
                    'kind' => $c['kind'],
                    'status' => $c['status'],
                    'title' => $c['title'],
                    'summary' => $c['summary'],
                    'createdAt' => $c['createdAt'],
                    'eventId' => $c['kind'] === ReviewQueue::KIND_GOOGLE_DIFFERS ? $c['eventId'] : null,
                    'detail' => $c['detail'],
                    // A dismissed notice is listed in the history while its state holds (an ended one is gone), with the
                    // way to show it again: what a dismiss hides stays reachable (one rule for every notice kind).
                    'actions' => !$open && $canDecide && $c['status'] === 'dismissed' && in_array($c['kind'], ReviewQueue::NOTICE_KINDS, true)
                        ? [self::action('reopen', 'Show again', "/review/notices/{$c['id']}/reopen") + ['quiet' => true]]
                        : ($open && $canDecide ? [
                        // A calendar read-only at Google: ask Google again now (the person can always ask).
                        ...(in_array($c['kind'], [ReviewQueue::KIND_GOOGLE_READ_ONLY, ReviewQueue::KIND_GOOGLE_NOT_SHOWN], true) && isset($c['detail']['calendarId'])
                            ? [self::action('check', 'Check again', "/calendars/{$c['detail']['calendarId']}/check-access") + ['quiet' => true]] : []),
                        self::action('dismiss', 'Dismiss', $dismissPath),
                    ] : []),
                ];
                continue;
            }
            $isNew = $c['kind'] === ReviewQueue::KIND_INVITE_NEW;
            $fields = is_array($c['detail']['fields'] ?? null) ? $c['detail']['fields'] : [];
            $heldInvite = is_array($c['detail']['invite'] ?? null) ? $c['detail']['invite'] : [];
            $replyable = $isNew && Rsvp::kind($heldInvite) === 'invitation' && Rsvp::blocker($heldInvite, config()) === null;
            // One occurrence: accepting skips that one (a cancellation) or
            // changes just that one (#155). Held before its series (#192) it
            // is still only that one day: approving its sender adds nothing.
            $occurrence = isset($c['detail']['occurrence']) ? (string) $c['detail']['occurrence'] : null;
            $occurrenceCancel = $occurrence !== null && ($c['method'] === 'CANCEL' || ($fields['status'] ?? null) === 'cancelled');
            $approve = [];
            if ($isNew && $occurrence === null && ($mailSettings['mailEventMode'] ?? 'approved') === 'approved') {
                $address = \BetterCal\Domain\MailPolicy::address($c['from']);
                $domain = \BetterCal\Domain\MailPolicy::domainFor($c['from']);
                // A non-ASCII domain reads as Unicode with its stored form
                // beside it (MailPolicy::display): the sender chose it, and
                // a lookalike must stay recognizable right where it is approved.
                if ($address !== null) $approve[] = self::action('approve_address', 'Always add from ' . \BetterCal\Domain\MailPolicy::display($address), "/review/invitations/{$c['id']}/accept", ['approveSender' => 'address']);
                if ($domain !== null) $approve[] = self::action('approve_domain', 'Always add from ' . \BetterCal\Domain\MailPolicy::display($domain), "/review/invitations/{$c['id']}/accept", ['approveSender' => 'domain']);
            }
            $items[] = [
                'key' => $c['kind'] . ':' . $c['id'],
                'kind' => $c['kind'],
                'status' => $c['status'],
                'title' => $c['title'],
                'summary' => $c['summary'],
                'createdAt' => $c['createdAt'],
                'eventId' => $c['eventId'],
                'detail' => [
                    'method' => $c['method'],
                    'isInvitation' => ($heldInvite['method'] ?? '') === 'REQUEST',
                    'from' => $c['from'],
                    // Which reader made the event from the email; an item
                    // held before the reader was stored has none.
                    'tier' => isset($c['detail']['tier']) ? (string) $c['detail']['tier'] : null,
                    'organizer' => $c['organizer'],
                    'sequence' => (int) ($c['detail']['sequence'] ?? $c['detail']['invite']['sequence'] ?? 0),
                    'diff' => $c['diff'],
                    'start' => $fields['start'] ?? null,
                    'end' => $fields['end'] ?? null,
                    'allDay' => (bool) ($fields['allDay'] ?? false),
                    'recurring' => !empty($fields['rrule']),
                    'location' => $fields['location'] ?? null,
                    'decidedAt' => $c['decidedAt'],
                    'occurrence' => $occurrence !== null ? Time::dbToIso($occurrence, 'UTC') : null,
                ],
                'actions' => $open && $canDecide ? [
                    // A new invitation that can be answered from here offers
                    // adding and accepting in one decision, so no second
                    // "not replied" item follows.
                    ...($isNew && $occurrence === null && $this->rsvp !== null && $replyable
                        ? [self::action('accept_reply', 'Add and accept', "/review/invitations/{$c['id']}/accept", ['answer' => 'accepted'])]
                        : []),
                    // A day held before its series (#192) has nothing to
                    // accept until the series is on the calendar; it waits
                    // for that (ReviewQueue::reconcilePending), so the one
                    // decision here is to dismiss it.
                    ...($isNew && $occurrence !== null ? [] : [
                        self::action('accept', $isNew ? 'Add' : ($occurrenceCancel ? 'Skip that occurrence' : ($c['method'] === 'CANCEL' ? 'Accept cancellation' : 'Accept change')), $isNew
                            ? "/review/invitations/{$c['id']}/accept"
                            : "/review/invite-changes/{$c['id']}/accept"),
                    ]),
                    ...$approve,
                    self::action('dismiss', 'Dismiss', $isNew
                        ? "/review/invitations/{$c['id']}/dismiss"
                        : "/review/invite-changes/{$c['id']}/dismiss"),
                ] : [],
            ];
        }
        $versions = [];
        foreach ($items as $item) if ($item['kind'] === 'invite_change' && $item['status'] === 'open') {
            $versions[$item['eventId']] = ($versions[$item['eventId']] ?? 0) + 1;
        }
        foreach ($items as &$item) if ($item['kind'] === 'invite_change' && ($versions[$item['eventId']] ?? 0) > 1) {
            $item['summary'] .= ' Several emailed versions are waiting. Compare them before choosing a change.';
        }
        unset($item);
        // An invitation can be waiting for a reply AND have a change held: two
        // decisions, two items. The reply card says so, because until the change
        // is decided it shows the time and place as they stand on the calendar.
        $changing = [];
        foreach ($items as $held) {
            if ($held['status'] === 'open' && $held['eventId'] !== null) {
                $changing[(int) $held['eventId']] = true;
            }
        }
        foreach ($this->queue->invitationsAwaitingReply($userId) as $inv) {
            $who = (string) (($inv['organizer']['name'] ?? '') ?: ($inv['organizer']['email'] ?? ''));
            $items[] = [
                'key' => 'rsvp:' . $inv['eventId'],
                'kind' => 'rsvp',
                'status' => 'open',
                'title' => $inv['title'],
                'summary' => ($who !== '' ? "Invitation from $who. You have not replied." : 'You have not replied to this invitation.')
                    . (isset($changing[(int) $inv['eventId']]) ? ' The organizer has since sent a change, listed separately; this shows the details as they stand.' : ''),
                'createdAt' => $inv['createdAt'],
                'eventId' => $inv['eventId'],
                'detail' => $inv,
                'actions' => $canDecide ? [
                    self::action('accepted', 'Accept', "/events/{$inv['eventId']}/rsvp", ['answer' => 'accepted']),
                    self::action('tentative', 'Maybe', "/events/{$inv['eventId']}/rsvp", ['answer' => 'tentative']),
                    self::action('declined', 'Decline', "/events/{$inv['eventId']}/rsvp", ['answer' => 'declined']),
                    // Out of the queue without answering; shown quietly.
                    self::action('dismiss', 'Dismiss', "/review/replies/{$inv['eventId']}/dismiss") + ['quiet' => true],
                ] : [],
            ];
        }
        // Each paused feed is a state notice (ReviewQueue::subscriptionNotices): dismissed, it stays out of the list
        // while its updates stay paused for the same reason, and comes back when that changes or a refresh is refused.
        $paused = $this->calendars->subscriptionsAwaitingReview($userId);
        $notices = $this->queue->subscriptionNotices($userId, $paused);
        foreach ($paused as $calendar) {
            $notice = $notices[(int) $calendar['id']] ?? null;
            if ($notice === null || ($notice['status'] !== 'open' && $openOnly)) {
                continue;
            }
            if ($notice['status'] !== 'open') {
                // In the history, dismissed while its state holds: listed with the way to show it again.
                $items[] = ['key' => 'subscription:' . $calendar['id'], 'kind' => 'subscription', 'status' => 'dismissed', 'title' => $calendar['name'],
                    'summary' => $calendar['subscriptionAuthorization']['reason'], 'createdAt' => null, 'eventId' => null, 'detail' => ['calendarId' => $calendar['id']],
                    'actions' => $canDecide ? [self::action('reopen', 'Show again', "/review/notices/{$notice['row']}/reopen") + ['quiet' => true]] : []];
                continue;
            }
            $authorization = $calendar['subscriptionAuthorization'];
            $items[] = [
                'key' => 'subscription:' . $calendar['id'],
                'kind' => 'subscription',
                'status' => 'open',
                'title' => $calendar['name'],
                'summary' => $authorization['reason'],
                'createdAt' => null,
                'eventId' => null,
                'detail' => [
                    'calendarId' => $calendar['id'],
                    'origin' => $authorization['origin'],
                ],
                'actions' => $canDecide ? [
                    self::action('keep_updating', 'Keep updating', "/calendars/{$calendar['id']}/claim-subscription"),
                    self::action('keep_local', 'Keep a local copy', "/calendars/{$calendar['id']}/adopt"),
                    array_replace(self::action('remove', 'Remove', "/calendars/{$calendar['id']}"), ['method' => 'DELETE']),
                    // Acknowledged, not decided: the feed stays paused.
                    self::action('dismiss', 'Dismiss', "/review/notices/{$notice['row']}/dismiss") + ['quiet' => true],
                ] : [],
            ];
        }
        // Each half-done change is a state notice (ReviewQueue::halfDoneNotices): dismissed, it stays out of the list
        // while the change stays half done, and comes back when a change refused because of it is attempted; the event
        // itself says it is half done either way, with the way back here.
        foreach ($this->queue->halfDoneNotices($userId) as $notice) {
            $half = $notice['half'];
            if ($notice['status'] !== 'open') {
                if (!$openOnly) {
                    // In the history, dismissed while the change is still half done: the way to show it again, also
                    // where no event here carries the line (a whole-series delete whose answer was lost).
                    $items[] = ['key' => 'google_half:' . $half['id'], 'kind' => 'google_half', 'status' => 'dismissed', 'title' => $half['title'],
                        'summary' => 'Half done in Google Calendar: ' . $half['summary'], 'createdAt' => $half['createdAt'], 'eventId' => $half['eventId'], 'detail' => $half,
                        'actions' => $canDecide ? [self::action('reopen', 'Show again', "/review/notices/{$notice['row']}/reopen") + ['quiet' => true]] : []];
                }
                continue;
            }
            $items[] = [
                'key' => 'google_half:' . $half['id'],
                'kind' => 'google_half',
                'status' => 'open',
                'title' => $half['title'],
                // A pending undo whose entry is in an older format can't be finished
                // (GoogleUndo::entryToFinish): said up front, and Put back offered alone.
                // Why it stopped is a sentence of its own, ending with its full stop (#281); which step it was is
                // in `detail` (stepsDone), not in the words, since a step's number means nothing to a person.
                'summary' => 'Half done in Google Calendar: ' . $half['summary'] . ' ' . rtrim(trim($half['error']), '.') . '.'
                    . ' ' . ($half['unrecoverable'] ?? $half['finishRefused'] ?? 'Finish sends the rest from what Google Calendar has now; Put back reverses every step done, only while nothing changed there since.'),
                'createdAt' => $half['createdAt'],
                'eventId' => $half['eventId'],
                'detail' => $half,
                // The calendar no longer writes to Google (GoogleSeries::unrecoverable): neither can run, so neither is offered.
                'actions' => $canDecide ? array_values(array_filter([
                    $half['unrecoverable'] === null && $half['finishRefused'] === null ? self::action('finish', 'Finish', "/review/google-half/{$half['id']}/finish") : null,
                    $half['unrecoverable'] === null ? self::action('put_back', 'Put back', "/review/google-half/{$half['id']}/put-back") : null,
                    // Acknowledged, not decided: the change stays half done, and the event says so.
                    self::action('dismiss', 'Dismiss', "/review/notices/{$notice['row']}/dismiss") + ['quiet' => true],
                ])) : [],
            ];
        }
        foreach ($this->plugins?->turnedOffByRevokedKey() ?? [] as $plugin) {
            $items[] = [
                'key' => 'plugin:' . $plugin['id'],
                'kind' => 'plugin',
                'status' => 'open',
                'title' => $plugin['name'],
                'summary' => Plugins::TOKEN_REVOKED . ' Turn it back on if you still want it.',
                'createdAt' => null,
                'eventId' => null,
                'detail' => ['pluginId' => $plugin['id']],
                'actions' => $canDecide ? [
                    self::action('enable', 'Turn back on', "/plugins/{$plugin['id']}/enable"),
                    self::action('leave_off', 'Leave off', "/plugins/{$plugin['id']}/disable"),
                ] : [],
            ];
        }
        foreach ($this->proposals->listFor($userId, $openOnly ? 'open' : 'all') as $p) {
            $n = count($p['plan']['events'] ?? []);
            $actions = [];
            if ($p['status'] === 'open' && $canDecide) {
                $actions = array_values(array_filter([
                    $p['acceptAllowed'] ? self::action(
                        'accept',
                        'Add ' . $n . ' event' . ($n === 1 ? '' : 's') . (!empty($p['plan']['trip']) ? ' as a trip' : ''),
                        "/proposals/{$p['id']}/accept",
                        ['reviewToken' => $p['reviewToken']]
                    ) : null,
                    self::action('dismiss', 'Dismiss', "/proposals/{$p['id']}/reject", ['reviewToken' => $p['reviewToken']]),
                ]));
            }
            // Undo of an accepted proposal takes back every entry its run made, all or nothing
            // (Proposals::undoAccept): offered only when each can be undone now, by the one test
            // Activity lists by; otherwise the item says why instead.
            $cannot = null;
            if ($p['status'] === 'accepted') {
                $cannot = $this->proposals->undoRefusal($userId, (int) $p['id']);
                if ($cannot === null && $canDecide) {
                    $actions = [self::action('undo', 'Undo, remove these again', "/proposals/{$p['id']}/undo")];
                }
            }
            $items[] = [
                'key' => 'proposal:' . $p['id'],
                'kind' => 'proposal',
                'status' => $p['status'] === 'rejected' ? 'dismissed' : $p['status'],
                'title' => $p['title'],
                'summary' => $cannot === null ? ($p['summary'] ?? null) : trim(($p['summary'] ?? '') . ' ' . $cannot),
                'createdAt' => $p['createdAt'] ?? null,
                'eventId' => null,
                'detail' => $p,
                'actions' => $actions,
            ];
        }

        // Possible duplicates, and linked ones whose copies have come apart
        // in time (Duplicates::apart): one kind, two questions.
        $copy = static fn(array $p, string $s): array => [
            'eventId' => (int) $p[$s . '_id'],
            'title' => (string) $p[$s . '_title'],
            'calendar' => (string) $p[$s . '_cal'],
            'allDay' => (int) $p[$s . '_all_day'] === 1,
            'start' => (int) $p[$s . '_all_day'] === 1
                ? substr((string) $p[$s . '_start'], 0, 10)
                : Time::dbToIso((string) $p[$s . '_start'], (string) $p[$s . '_tzid']),
        ];
        foreach ([[false, $this->duplicates?->possible($userId) ?? []], [true, $this->duplicates?->apart($userId) ?? []]] as [$moved, $pairs]) {
            foreach ($pairs as $p) {
                $a = $copy($p, 'a');
                $b = $copy($p, 'b');
                $where = $a['calendar'] === $b['calendar'] ? "twice on {$a['calendar']}" : "on {$a['calendar']} and {$b['calendar']}";
                $items[] = [
                    'key' => 'duplicate:' . $p['id'],
                    'kind' => 'duplicate',
                    'status' => 'open',
                    'title' => $a['title'],
                    'summary' => $moved
                        ? 'Shown as one event until one copy moved. Still the same event?'
                        : "Possibly the same event, $where" . ($a['title'] !== $b['title'] ? " (\"{$a['title']}\" and \"{$b['title']}\")" : '') . '. Confirming will make it show once.',
                    // A pair apart counts from when it was linked or last answered.
                    'createdAt' => Time::dbToIso((string) ($moved ? ($p['decided_at'] ?? $p['created_at']) : $p['created_at']), 'UTC'),
                    'eventId' => $a['eventId'],
                    'detail' => ['pairId' => (int) $p['id'], 'moved' => $moved, 'a' => $a, 'b' => $b],
                    'actions' => [
                        self::action('linked', 'Same event', "/duplicates/{$p['id']}", ['status' => 'linked']),
                        self::action('dismissed', 'Not the same', "/duplicates/{$p['id']}", ['status' => 'dismissed']),
                    ],
                ];
            }
        }

        // Every item about an event says how to open it.
        foreach ($items as &$item) {
            $item['link'] = $item['eventId'] !== null ? $this->queue->eventLink($userId, (int) $item['eventId']) : null;
        }
        unset($item);

        // Open first, then newest first: what needs a decision is never below
        // what has already had one.
        usort($items, static fn(array $a, array $b): int => [$b['status'] === 'open', (string) $b['createdAt']] <=> [$a['status'] === 'open', (string) $a['createdAt']]);
        return Response::json(['count' => self::countOpen($items), 'items' => $items,
            'nextBefore' => count($storedItems) === 200 ? $storedItems[array_key_last($storedItems)]['id'] : null]);
    }

    /** GET /review/count: the sidebar badge, without the payloads. */
    public function count(Request $req): Response
    {
        $byKind = $this->countsByKind((int) $req->user['id']);
        return Response::json(['count' => array_sum($byKind), 'byKind' => $byKind]);
    }

    /** Everything waiting in Review, as one number (the app icon's badge, #170). */
    public function total(int $userId): int
    {
        return array_sum($this->countsByKind($userId));
    }

    /** @return array<string, int> */
    private function countsByKind(int $userId): array
    {
        return [
            'invite_new' => $this->queue->openCount($userId, ReviewQueue::KIND_INVITE_NEW),
            'invite_change' => $this->queue->openCount($userId, ReviewQueue::KIND_INVITE_CHANGE),
            'mail_limit' => $this->queue->openCount($userId, ReviewQueue::KIND_MAIL_LIMIT),
            'mail_error' => $this->queue->openCount($userId, ReviewQueue::KIND_MAIL_ERROR),
            'model_limit' => $this->queue->openCount($userId, ReviewQueue::KIND_MODEL_LIMIT),
            'rsvp' => count($this->queue->invitationsAwaitingReply($userId)),
            'proposal' => count($this->proposals->listFor($userId, 'open')),
            'duplicate' => count($this->duplicates?->possible($userId) ?? []) + count($this->duplicates?->apart($userId) ?? []),
            'subscription' => count(array_filter($this->queue->subscriptionNotices($userId, $this->calendars->subscriptionsAwaitingReview($userId)), static fn(array $n): bool => $n['status'] === 'open')),
            'plugin' => count($this->plugins?->turnedOffByRevokedKey() ?? []),
            'google_half' => count(array_filter($this->queue->halfDoneNotices($userId), static fn(array $n): bool => $n['status'] === 'open')),
            'google_differs' => $this->queue->openCount($userId, ReviewQueue::KIND_GOOGLE_DIFFERS),
            'google_empty' => $this->queue->openCount($userId, ReviewQueue::KIND_GOOGLE_EMPTY),
            'google_read_only' => $this->queue->openCount($userId, ReviewQueue::KIND_GOOGLE_READ_ONLY),
            'google_not_shown' => $this->queue->openCount($userId, ReviewQueue::KIND_GOOGLE_NOT_SHOWN),
        ];
    }

    /** POST /duplicates/:id {status: linked|dismissed}: the owner's word on a pair. */
    public function decideDuplicate(Request $req, array $params): Response
    {
        if ($this->duplicates === null) {
            return Response::json(['ok' => false], 404);
        }
        $this->duplicates->decide((int) $req->user['id'], (int) $params['id'], (string) ($req->str('status') ?? ''), \BetterCal\Domain\RequestAuthority::request($req));
        return Response::json(['ok' => true]);
    }

    public function acceptInviteChange(Request $req, array $params): Response
    {
        $req->requireSession('Review decisions');
        return Response::json($this->queue->accept((int) $req->user['id'], (int) $params['id'], null, \BetterCal\Domain\RequestAuthority::request($req)));
    }

    public function dismissInviteChange(Request $req, array $params): Response
    {
        $req->requireSession('Review decisions');
        return Response::json(['item' => $this->queue->dismiss((int) $req->user['id'], (int) $params['id'])]);
    }

    public function acceptInvitation(Request $req, array $params): Response
    {
        $req->requireSession('Review decisions');
        $userId = (int) $req->user['id'];
        $result = $this->queue->accept($userId, (int) $params['id'], $req->str('approveSender'), \BetterCal\Domain\RequestAuthority::request($req));
        if ($req->str('approveSender') !== null) $result['settings'] = $this->queue->mailSettings($userId);
        // "Add and accept": the event exists now, so answer it the way the
        // event's own Accept would. A reply that can't go still leaves the
        // invitation added; the outcome says why.
        if ($req->str('answer') === 'accepted' && $this->rsvp !== null) {
            $result['reply'] = $this->rsvp->answer($userId, (int) $result['eventId'], 'accepted', $req->cookies[\BetterCal\Domain\Auth::COOKIE] ?? null);
        }
        return Response::json($result);
    }

    public function dismissReply(Request $req, array $params): Response
    {
        $req->requireSession('Review decisions');
        return Response::json($this->queue->dismissReply((int) $req->user['id'], (int) $params['id']));
    }

    public function dismissInvitation(Request $req, array $params): Response
    {
        $req->requireSession('Review decisions');
        return Response::json(['item' => $this->queue->dismiss((int) $req->user['id'], (int) $params['id'])]);
    }

    public function dismissMailLimit(Request $req, array $params): Response
    {
        $req->requireSession('Review decisions');
        return Response::json(['item' => $this->queue->dismissMailLimit((int) $req->user['id'], (int) $params['id'])]);
    }

    public function dismissModelLimit(Request $req, array $params): Response
    {
        $req->requireSession('Review decisions');
        return Response::json(['item' => $this->queue->dismissModelLimit((int) $req->user['id'], (int) $params['id'])]);
    }

    public function dismissMailError(Request $req, array $params): Response
    {
        $req->requireSession('Review decisions');
        return Response::json(['item' => $this->queue->dismissMailError((int) $req->user['id'], (int) $params['id'])]);
    }

    /** POST /review/notices/:id/reopen: a dismissed notice open again, from the event's own line about it. */
    public function reopenNotice(Request $req, array $params): Response
    {
        $req->requireSession('Review decisions');
        return Response::json(['item' => $this->queue->reopenNotice((int) $req->user['id'], (int) $params['id'])]);
    }

    /** POST /review/notices/:id/dismiss: any notice that reports a state or an event (ReviewQueue::NOTICE_KINDS). */
    public function dismissNotice(Request $req, array $params): Response
    {
        $req->requireSession('Review decisions');
        return Response::json(['item' => $this->queue->dismissNotice((int) $req->user['id'], (int) $params['id'])]);
    }

    public function dismissGoogleDifferences(Request $req, array $params): Response
    {
        $req->requireSession('Review decisions');
        return Response::json(['item' => $this->queue->dismissGoogleDifferences((int) $req->user['id'], (int) $params['id'])]);
    }

    /** Finish a series change half done at Google: the rest of it from Google's state (GoogleSeries). */
    public function finishGoogle(Request $req, array $params): Response
    {
        $req->requireSession('Review decisions');
        $out = $this->events->googleFinish((int) $req->user['id'], (int) $params['id'], \BetterCal\Domain\RequestAuthority::request($req));
        $this->events->throwDeferred();
        $this->queue->halfDoneNotices((int) $req->user['id']); // the change complete: its notice ends
        return Response::json($out);
    }

    /** Put back a series change half done at Google: the steps done, reversed, each after an etag check. */
    public function putBackGoogle(Request $req, array $params): Response
    {
        $req->requireSession('Review decisions');
        $out = $this->events->googlePutBack((int) $req->user['id'], (int) $params['id'], \BetterCal\Domain\RequestAuthority::request($req));
        $this->events->throwDeferred();
        $this->queue->halfDoneNotices((int) $req->user['id']); // the change complete: its notice ends
        return Response::json($out);
    }

    /** @return array{name:string,label:string,method:string,path:string,body?:array<string,mixed>} */
    private static function action(string $name, string $label, string $path, ?array $body = null): array
    {
        return ['name' => $name, 'label' => $label, 'method' => 'POST', 'path' => $path] + ($body !== null ? ['body' => $body] : []);
    }

    /** @param list<array<string,mixed>> $items */
    private static function countOpen(array $items): int
    {
        return count(array_filter($items, static fn(array $i): bool => $i['status'] === 'open'));
    }
}
