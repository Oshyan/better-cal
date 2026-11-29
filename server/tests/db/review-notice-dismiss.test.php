<?php

declare(strict_types=1);

// #296 item 4: a Review notice is dismissed through one path. The API contract names one route for it
// (POST /review/notices/:id/dismiss) and says every Review item names its own dismiss path in its actions; the four
// per-kind dismiss routes are gone. Checked two ways, neither by calling what decides it: the routes the web entry
// registers are read from its source, and a stored notice of each kind that needs nothing but its row (an unreadable
// email, an email limit, a model limit, a Google difference) is dismissed by the one function behind that route. An
// invitation is a decision, not a notice, and the one path refuses it.
// Invented data.

use BetterCal\Domain\ReviewQueue;
use BetterCal\Http\HttpError;
use BetterCal\Infra\Db;

return static function (Db $db): void {
    scenario('review notices: one dismiss route, named by every notice, taking every notice kind', function () use ($db): void {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/entry-web.php');
        preg_match_all('~\$router->add\(\'POST\', "\$base(/review/[^"]+/dismiss)"~', $source, $m);
        $routes = $m[1];
        sort($routes);
        checkEq('the dismiss routes under /review: the three decisions and the one for notices', [
            '/review/invitations/:id/dismiss', '/review/invite-changes/:id/dismiss', '/review/notices/:id/dismiss', '/review/replies/:id/dismiss',
        ], $routes);

        $u = freshUser($db);
        $d = domains($db);
        $queue = new ReviewQueue($db, $d->events);
        $kinds = ['mail_error', 'mail_limit', 'model_limit', 'google_differs'];
        $ids = [];
        foreach ($kinds as $kind) {
            $ids[$kind] = (int) $db->insert('review_items', ['user_id' => $u, 'kind' => $kind, 'status' => 'open', 'source_key' => 'sample-' . $kind,
                'title' => 'Sample ' . $kind, 'summary' => 'Sample notice', 'payload_json' => json_encode(['lines' => []])]);
        }
        $after = [];
        foreach ($ids as $kind => $id) {
            $after[$kind] = $queue->dismissNotice($u, $id)['status'];
        }
        checkEq('each kind is dismissed by the one function', array_fill_keys($kinds, 'dismissed'), $after);

        $other = freshUser($db);
        $theirs = (int) $db->insert('review_items', ['user_id' => $other, 'kind' => 'mail_error', 'status' => 'open', 'source_key' => 'sample-theirs', 'title' => 'Sample', 'summary' => 'Sample notice', 'payload_json' => '{}']);
        $invite = (int) $db->insert('review_items', ['user_id' => $u, 'kind' => 'invite_new', 'status' => 'open', 'source_key' => 'sample-invite', 'title' => 'Sample invitation', 'summary' => 'Sample', 'payload_json' => '{}']);
        $refused = static function (int $id) use ($queue, $u): ?array {
            try {
                $queue->dismissNotice($u, $id);
                return null;
            } catch (HttpError $e) {
                return [$e->status, $e->errorCode];
            }
        };
        checkEq('another account\'s notice is not found', 404, $refused($theirs)[0] ?? null);
        checkEq('an invitation is a decision, not a notice: not found by this path, and still open', [404, 'open'],
            [$refused($invite)[0] ?? null, $db->scalar('SELECT status FROM review_items WHERE id = ?', [$invite])]);
        checkEq('a notice already dismissed says so', [409, 'review_decided'], $refused($ids['mail_error']));
    });
};
