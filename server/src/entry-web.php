<?php

declare(strict_types=1);

// The web app, loaded by server/public/index.php once it has checked the PHP
// version and declared itself the web entry.

use BetterCal\Domain;
use BetterCal\Http\AppShell;
use BetterCal\Http\Controllers;
use BetterCal\Http\HttpError;
use BetterCal\Http\Request;
use BetterCal\Http\Response;
use BetterCal\Http\Router;
use BetterCal\Http\StaticFiles;
use BetterCal\Infra\Db;
use BetterCal\Infra\JobQueue;
use BetterCal\Infra\LlmGateway;

require dirname(__DIR__) . '/src/bootstrap.php';

// Not set up yet (no .env): the setup page, for every path, until it is.
if (BetterCal\Http\InstallPages::needsSetup(dirname(__DIR__, 2))) {
    BetterCal\Http\InstallPages::setup(dirname(__DIR__, 2));
}

$cfg = config();
$requestPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

// Only at its own address: the same files reachable as a folder of another
// site (example.com/cal/) would sit on that site's origin.
if (!BetterCal\Http\HostCheck::allowed($cfg['base_url'], (string) ($_SERVER['HTTP_HOST'] ?? ''), $cfg['allowed_hosts'])) {
    BetterCal\Http\HostCheck::respond($cfg['base_url'], (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), (string) ($_SERVER['REQUEST_URI'] ?? '/'));
}

// bin/update.php is swapping the code or migrating: answer "updating". Left
// on by a database update page request that was cut off, the page itself
// takes over, since it's the way back without a command line.
if (BetterCal\Support\Maintenance::active($cfg['app_root'])) {
    $stopped = BetterCal\Http\InstallPages::stoppedDatabaseWork($cfg);
    if ($stopped === null) {
        BetterCal\Support\Maintenance::respond($requestPath);
    }
    if ($stopped === 'page') {
        BetterCal\Http\InstallPages::databaseUpdate($cfg, $requestPath);
    }
}

// New files with database changes still to apply (an update uploaded by
// hand): the update page, and a 503 the app recognises from the API.
if (BetterCal\Http\InstallPages::needsDatabaseUpdate($cfg)) {
    BetterCal\Http\InstallPages::databaseUpdate($cfg, $requestPath);
}

// Is the worker still running? Checked after the response, every few
// minutes at most, since a stopped cron job says nothing (Domain\WorkerWatch).
BetterCal\Domain\WorkerWatch::afterResponse($cfg);

try {
    $request = Request::fromGlobals();
} catch (HttpError $e) {
    Response::error($e->errorCode, $e->getMessage(), $e->status)->send();
    exit;
}

// ---- Public outbound feed: GET /feed/{token}.ics -------------------------
if (preg_match('#^/feed/([A-Za-z0-9_-]{20,64})\.ics$#', $request->path, $m)) {
    if ($request->method !== 'GET' && $request->method !== 'HEAD') {
        Response::error('method_not_allowed', 'Method not allowed', 405)->send();
        exit;
    }
    try {
        $db = new Db($cfg['db']);
        $outFeeds = new Domain\OutFeeds($db, new Domain\Search($db, new Domain\Labels($db)), $cfg);
        (new Controllers\OutFeedsController($outFeeds))->publicFeed($m[1], $request->method === 'HEAD')->send();
    } catch (\Throwable $e) {
        error_log('feed render error: ' . $e->getMessage());
        Response::text('Server error', 'text/plain; charset=utf-8', 500)->send();
    }
    exit;
}

// ---- API: /api/v1/* ------------------------------------------------------
if (str_starts_with($request->path, '/api/')) {
    bc_handle_api($request, $cfg);
    exit;
}

// ---- Static assets + SPA shell ------------------------------------------
bc_handle_static($request);
exit;

// --------------------------------------------------------------------------

function bc_handle_api(Request $request, array $cfg): void
{
    try {
        $db = new Db($cfg['db']);
        $auth = new Domain\Auth($db, $cfg);
        $apiTokens = new Domain\ApiTokens($db);
        $undo = new Domain\Undo($db);
        $labels = new Domain\Labels($db);
        $recurrence = new Domain\Recurrence();
        $jobQueue = new JobQueue($db);
        $filters = new Domain\Filters($db, $undo, $jobQueue);
        $trips = new Domain\Trips($db, $undo);
        $events = new Domain\Events($db, $recurrence, $undo, $labels, $filters, $trips);
        $calendars = new Domain\Calendars($db, $undo, (string) $cfg['session_secret']);
        $folders = new Domain\Folders($db, $undo);
        $feeds = new Domain\Feeds($db, $jobQueue, $cfg);
        $googleAuth = new Domain\GoogleAuth($db, $cfg);
        $search = new Domain\Search($db, $labels);
        $savedViews = new Domain\SavedViews($db, $undo);
        $outFeeds = new Domain\OutFeeds($db, $search, $cfg);
        $settings = new Domain\Settings($db);
        $geocoderTransport = new \BetterCal\Infra\PoliciedGeocoderTransport($db);
        $geocode = new Domain\Geocode($db, $geocoderTransport, Domain\PlaceProviders::pin($cfg['places'], $geocoderTransport),
            Domain\PlaceProviders::isOff($cfg['places'], 'lookup'));
        $placeSearch = new Domain\PlaceSearch(Domain\PlaceProviders::isOff($cfg['places'], 'provider')
            ? new Domain\NoPlaces() : Domain\PlaceProviders::build($cfg['places'], $geocoderTransport));
        $pushSubscriptions = new Domain\PushSubscriptions($db, $cfg['push']['extra_hosts']);
        $pushSender = new \BetterCal\Infra\PushSender($cfg);
        $emailSender = new \BetterCal\Infra\EmailSender($cfg);
        $people = new Domain\People($db);
        $quickAdd = new Domain\QuickAdd($db, new LlmGateway($cfg), $events, $settings, $people);

        $throttle = new \BetterCal\Infra\Throttle($db);
        $loginGuard = new Domain\LoginGuard($throttle, $cfg['auth']['trusted_proxies'], $cfg['auth']['max_failures'], $db);
        $authController = new Controllers\AuthController($auth, $loginGuard, new Domain\TrustedDevices($db), $googleAuth);
        $calendarsController = new Controllers\CalendarsController($db, $calendars, $feeds);
        $exportController = new Controllers\ExportController(new Domain\Export($db), $cfg['app_root']);
        $foldersController = new Controllers\FoldersController($folders);
        $rsvp = new Domain\Rsvp($db, $emailSender, $cfg, new Domain\GoogleWriter($db, $googleAuth, $feeds));
        $eventsController = new Controllers\EventsController($events, $trips, $rsvp, (string) $cfg['version'], new Domain\ChangeCursor($db));
        $quickAddController = new Controllers\QuickAddController($quickAdd);
        $searchController = new Controllers\SearchController($search, $events, $filters, $labels);
        $outFeedsController = new Controllers\OutFeedsController($outFeeds);
        $filtersController = new Controllers\FiltersController($filters);
        $savedViewsController = new Controllers\SavedViewsController($savedViews);
        $tokensController = new Controllers\TokensController($apiTokens);
        $settingsController = new Controllers\SettingsController($settings);
        $geocodeController = new Controllers\GeocodeController($geocode, $placeSearch);
        $peopleController = new Controllers\PeopleController($people, $events);
        $tagsController = new Controllers\TagsController(new Domain\Tags($db));
        $pluginsDomain = new Domain\Plugins($db, null, $cfg);
        $proposalsDomain = new Domain\Proposals($db, $events, $trips);
        $pluginsController = new Controllers\PluginsController($pluginsDomain, $jobQueue, $proposalsDomain, $undo, $db);
        $proposalsController = new Controllers\ProposalsController($proposalsDomain);
        $reviewController = new Controllers\ReviewController(new Domain\ReviewQueue($db, $events), $proposalsDomain, $calendars, new Domain\Duplicates($db), $rsvp, $pluginsDomain, $events);
        $configController = new Controllers\ConfigController($settings, $cfg);
        $badgeController = new Controllers\BadgeController($db, $settings, $events, $reviewController);
        $pushController = new Controllers\PushController($pushSubscriptions, $pushSender, $emailSender, $throttle, $db);
        $systemController = new Controllers\SystemController(new Domain\SystemHealth($db), $pushSubscriptions, $emailSender, $cfg);
        $healthController = new Controllers\HealthController($db, $cfg);
        $updatesController = new Controllers\UpdatesController(new Domain\Updates($db, $cfg));
        $googleMove = new Domain\GoogleMove($db, $googleAuth, new Domain\GoogleWriter($db, $googleAuth, $feeds), $feeds, $undo, $jobQueue);
        $googleController = new Controllers\GoogleController($db, $googleAuth, $calendars, $feeds, $googleMove);

        $router = new Router();
        $base = '/api/v1';

        $router->add('POST', "$base/auth/login", [$authController, 'login']);
        $router->add('POST', "$base/auth/logout", [$authController, 'logout']);
        $router->add('POST', "$base/auth/step-up", [$authController, 'stepUp']);
        $router->add('GET', "$base/auth/sessions", [$authController, 'otherSessions']);
        $router->add('POST', "$base/auth/sign-out-others", [$authController, 'signOutOthers']);
        $router->add('POST', "$base/auth/change-password", [$authController, 'changePassword']);
        $router->add('GET', "$base/me", [$authController, 'me']);

        $router->add('GET', "$base/calendars", [$calendarsController, 'index']);
        $router->add('POST', "$base/calendars/subscribe", [$calendarsController, 'subscribe']);
        $router->add('POST', "$base/calendars/import", [$calendarsController, 'import']);
        $router->add('POST', "$base/calendars", [$calendarsController, 'create']);
        $router->add('POST', "$base/calendars/:id/refresh", [$calendarsController, 'refresh']);
        // Taking your calendars out: one as .ics, or all as a zip (Domain\Export).
        $router->add('GET', "$base/calendars/:id/export", [$exportController, 'calendar']);
        $router->add('GET', "$base/export", [$exportController, 'all']);
        $router->add('POST', "$base/calendars/:id/claim-subscription", [$calendarsController, 'claimSubscription']);
        // Check again: what Google lets this account do with a Google calendar now (Events::checkGoogleAccess).
        $router->add('POST', "$base/calendars/:id/check-access", function (Request $req, array $params) use ($events, $calendars): Response {
            $req->requireSession('Checking a calendar\'s access in Google Calendar');
            $userId = (int) $req->user['id'];
            $role = $events->checkGoogleAccess($userId, (int) $params['id'], Domain\RequestAuthority::request($req));
            return Response::json(['googleAccessRole' => $role, 'calendar' => $calendars->serializeById($userId, (int) $params['id'])]);
        });
        $router->add('PATCH', "$base/calendars", [$calendarsController, 'patchMany']);
        $router->add('PATCH', "$base/calendars/:id", [$calendarsController, 'patch']);
        $router->add('POST', "$base/calendars/:id/position", [$calendarsController, 'position']);
        $router->add('POST', "$base/calendars/:id/adopt", [$calendarsController, 'adopt']);
        $router->add('DELETE', "$base/calendars/:id", [$calendarsController, 'delete']);

        $router->add('POST', "$base/folders", [$foldersController, 'create']);
        $router->add('PATCH', "$base/folders/:id", [$foldersController, 'patch']);
        $router->add('DELETE', "$base/folders/:id", [$foldersController, 'delete']);
        $router->add('POST', "$base/folders/:id/calendars/:calendarId", [$foldersController, 'place']);
        $router->add('DELETE', "$base/folders/:id/calendars/:calendarId", [$foldersController, 'unfile']);

        $router->add('GET', "$base/events", [$eventsController, 'window']);
        $router->add('POST', "$base/events", [$eventsController, 'create']);
        $router->add('PATCH', "$base/events/:id", [$eventsController, 'patch']);
        $router->add('DELETE', "$base/events/:id", [$eventsController, 'delete']);
        $router->add('POST', "$base/events/:id/copy", [$eventsController, 'copy']);
        $router->add('GET', "$base/events/:id/links", [$eventsController, 'links']);
        $router->add('POST', "$base/events/:id/links", [$eventsController, 'attachLink']);
        $router->add('DELETE', "$base/events/:id/links/:eventId", [$eventsController, 'detachLink']);
        $router->add('POST', "$base/events/:id/attendance", [$eventsController, 'attendance']);
        $router->add('POST', "$base/events/:id/relationship", [$eventsController, 'relationship']);
        $router->add('POST', "$base/events/:id/rsvp", [$eventsController, 'rsvp']);
        $router->add('POST', "$base/events/:id/feedback", [$eventsController, 'feedback']);
        $router->add('POST', "$base/events/:id/place", [$eventsController, 'place']);

        $router->add('POST', "$base/quickadd", [$quickAddController, 'run']);
        $router->add('POST', "$base/undo", function (Request $req) use ($undo): Response {
            $past = $req->body['past'] ?? null;
            if ($past !== null && (!is_int($past) || $past <= 0)) {
                throw HttpError::badRequest('past must be the entry id of an earlier refusal or question', 'invalid_request');
            }
            $undone = $undo->undoLatest((int) $req->user['id'], Domain\RequestAuthority::request($req), $past);
            return Response::json(['ok' => true, 'undone' => array_diff_key($undone, ['kept' => true])] + array_intersect_key($undone, ['kept' => true]));
        });

        // Activity log: latest-first, filterable by source group and text.
        $router->add('GET', "$base/activity", function (Request $req) use ($db): Response {
            $sourcesRaw = $req->q('sources');
            $sources = $sourcesRaw !== null && $sourcesRaw !== ''
                ? array_values(array_filter(array_map('trim', explode(',', $sourcesRaw))))
                : null;
            $before = $req->q('before');
            return Response::json((new Domain\Activity($db))->list((int) $req->user['id'], [
                'before' => $before !== null ? (int) $before : null,
                'limit' => (int) ($req->q('limit') ?? 50),
                'sources' => $sources,
                'q' => $req->q('q'),
            ]));
        });
        $router->add('POST', "$base/activity/:id/undo", function (Request $req, array $params) use ($undo): Response {
            $undone = $undo->undoById((int) $req->user['id'], (int) $params['id'], (bool) ($req->body['force'] ?? false), Domain\RequestAuthority::request($req),
                is_array($req->body['over'] ?? null) ? $req->body['over'] : [], $req->header('X-Device-Tz'));
            // `kept`: what Google Calendar changed that the undo left as it is (an undo through the conflict choice).
            return Response::json(['ok' => true, 'undone' => array_diff_key($undone, ['kept' => true])] + array_intersect_key($undone, ['kept' => true]));
        });
        // Single-event occurrence, for activity jump-to-event.
        $router->add('GET', "$base/events/:id/occurrence", function (Request $req, array $params) use ($events, $db): Response {
            $row = $events->get((int) $req->user['id'], (int) $params['id']);
            return Response::json(['occurrence' => $events->serializeSingle($row) + ['halfDone' => Domain\Events::halfDoneLine($db, $events, $row)]]);
        });

        $router->add('GET', "$base/search", [$searchController, 'search']);

        // Change cursor (Domain\ChangeCursor): three opaque parts an open
        // tab polls every 30 seconds while visible, refetching only what the
        // part that moved covers: events, Review, and background status.
        $router->add('GET', "$base/changes/cursor", function (Request $req) use ($db): Response {
            // `app`: the version of the app now installed, so an open page
            // running an older one notices within one check (web/src/app/
            // appversion.js) rather than at its next half-hourly look.
            $webRoot = realpath(dirname(__DIR__, 2) . '/web');
            $app = $webRoot !== false ? AppShell::forWebRoot($webRoot)->version() : null;
            return Response::json((new Domain\ChangeCursor($db))->all((int) $req->user['id']) + ['app' => $app]);
        });

        $router->add('GET', "$base/people", [$peopleController, 'index']);
        $router->add('POST', "$base/people", [$peopleController, 'create']);
        $router->add('PATCH', "$base/people/:id", [$peopleController, 'patch']);
        $router->add('DELETE', "$base/people/:id", [$peopleController, 'delete']);
        $router->add('GET', "$base/people/:id/events", [$peopleController, 'events']);
        $router->add('GET', "$base/people/:id/availability", [$peopleController, 'spans']);
        $router->add('POST', "$base/people/:id/availability", [$peopleController, 'addSpan']);
        $router->add('PATCH', "$base/people/:id/availability/:spanId", [$peopleController, 'patchSpan']);
        $router->add('DELETE', "$base/people/:id/availability/:spanId", [$peopleController, 'deleteSpan']);
        $router->add('GET', "$base/availability", [$peopleController, 'window']);
        $router->add('GET', "$base/tags", [$tagsController, 'index']);
        $router->add('PATCH', "$base/tags/:id", [$tagsController, 'patch']);
        $router->add('DELETE', "$base/tags/:id", [$tagsController, 'delete']);
        $router->add('GET', "$base/availability/check", [$peopleController, 'check']);

        // Plugin system (docs/plugins/prd-v1.md): ops + job-written reads.
        $router->add('GET', "$base/plugins", [$pluginsController, 'index']);
        $router->add('GET', "$base/plugins/ranges", [$pluginsController, 'ranges']);
        $router->add('POST', "$base/plugins/:id/enable", [$pluginsController, 'enable']);
        $router->add('POST', "$base/plugins/:id/disable", [$pluginsController, 'disable']);
        $router->add('POST', "$base/plugins/:id/uninstall", [$pluginsController, 'uninstall']);
        $router->add('PATCH', "$base/plugins/:id/settings", [$pluginsController, 'saveSettings']);
        $router->add('PATCH', "$base/plugins/:id/calendar-settings/:calendarId", [$pluginsController, 'saveCalendarSettings']);
        $router->add('POST', "$base/plugins/:id/calendars", [$pluginsController, 'createCalendar']);
        $router->add('PATCH', "$base/plugins/:id/calendars/:calendarId", [$pluginsController, 'saveOwnCalendar']);
        $router->add('GET', "$base/plugins/:id/options/:field", [$pluginsController, 'searchOptions']);
        $router->add('POST', "$base/plugins/:id/run", [$pluginsController, 'runNow']);
        $router->add('GET', "$base/plugins/:id/warnings", [$pluginsController, 'warnings']);
        $router->add('POST', "$base/plugins/runs/:runId/undo", [$pluginsController, 'undoRun']);

        // Per-event plugin data (C7/C8): fetched when an event is OPENED,
        // deliberately never part of the events-window payload.
        $router->add('GET', "$base/events/:id/plugin-data", [$pluginsController, 'eventData']);
        $router->add('PATCH', "$base/events/:id/plugin-data/:pluginId", [$pluginsController, 'saveEventData']);

        // Review queue: everything waiting on the owner's decision, one list.
        $router->add('GET', "$base/review", [$reviewController, 'index']);
        $router->add('GET', "$base/review/count", [$reviewController, 'count']);
        $router->add('GET', "$base/badge", [$badgeController, 'show']);
        $router->add('POST', "$base/review/invitations/:id/accept", [$reviewController, 'acceptInvitation']);
        $router->add('POST', "$base/review/invitations/:id/dismiss", [$reviewController, 'dismissInvitation']);
        $router->add('POST', "$base/review/replies/:id/dismiss", [$reviewController, 'dismissReply']);
        $router->add('POST', "$base/review/invite-changes/:id/accept", [$reviewController, 'acceptInviteChange']);
        $router->add('POST', "$base/review/invite-changes/:id/dismiss", [$reviewController, 'dismissInviteChange']);
        $router->add('POST', "$base/review/mail-limits/:id/dismiss", [$reviewController, 'dismissMailLimit']);
        $router->add('POST', "$base/review/mail-errors/:id/dismiss", [$reviewController, 'dismissMailError']);
        $router->add('POST', "$base/review/model-limits/:id/dismiss", [$reviewController, 'dismissModelLimit']);
        $router->add('POST', "$base/review/google-differences/:id/dismiss", [$reviewController, 'dismissGoogleDifferences']);
        $router->add('POST', "$base/review/notices/:id/dismiss", [$reviewController, 'dismissNotice']);
        $router->add('POST', "$base/review/notices/:id/reopen", [$reviewController, 'reopenNotice']);
        $router->add('POST', "$base/review/google-half/:id/finish", [$reviewController, 'finishGoogle']);
        $router->add('POST', "$base/review/google-half/:id/put-back", [$reviewController, 'putBackGoogle']);
        $router->add('POST', "$base/duplicates/:id", [$reviewController, 'decideDuplicate']);

        // Proposals (C11): a plugin suggests, the user decides.
        $router->add('GET', "$base/proposals", [$proposalsController, 'index']);
        $router->add('POST', "$base/proposals/:id/accept", [$proposalsController, 'accept']);
        $router->add('POST', "$base/proposals/:id/reject", [$proposalsController, 'reject']);
        $router->add('POST', "$base/proposals/:id/undo", [$proposalsController, 'undoAccept']);

        $router->add('GET', "$base/geocode", [$geocodeController, 'lookup']);
        $router->add('GET', "$base/geocode/search", [$geocodeController, 'search']);

        $router->add('GET', "$base/config", [$configController, 'index']);

        $router->add('GET', "$base/filters", [$filtersController, 'index']);
        $router->add('POST', "$base/filters", [$filtersController, 'create']);
        $router->add('PATCH', "$base/filters/:id", [$filtersController, 'patch']);
        $router->add('DELETE', "$base/filters/:id", [$filtersController, 'delete']);

        $router->add('GET', "$base/views", [$savedViewsController, 'index']);
        $router->add('POST', "$base/views", [$savedViewsController, 'create']);
        $router->add('PATCH', "$base/views/:id", [$savedViewsController, 'patch']);
        $router->add('DELETE', "$base/views/:id", [$savedViewsController, 'delete']);

        $router->add('GET', "$base/outfeeds", [$outFeedsController, 'index']);
        $router->add('POST', "$base/outfeeds", [$outFeedsController, 'create']);
        $router->add('DELETE', "$base/outfeeds/:id", [$outFeedsController, 'delete']);

        $router->add('GET', "$base/push/key", fn(): Response => $pushController->key());
        $router->add('GET', "$base/push/status", [$pushController, 'status']);
        $router->add('POST', "$base/push/subscribe", [$pushController, 'subscribe']);
        $router->add('POST', "$base/push/unsubscribe", [$pushController, 'unsubscribe']);
        $router->add('GET', "$base/push/devices", [$pushController, 'devices']);
        $router->add('DELETE', "$base/push/devices/:id", [$pushController, 'removeDevice']);
        // Is background work working: the Settings panel and boot notices.
        $router->add('GET', "$base/system/health", [$systemController, 'health']);
        // A start of the app that never reached its first render (white screen),
        // reported by the next start: one validated line in the error log.
        $router->add('POST', "$base/system/client-event", [$systemController, 'clientEvent']);
        // Can the private files be downloaded (#142): Settings, System.
        $router->add('GET', "$base/system/private-files", [$systemController, 'privateFiles']);
        $router->add('POST', "$base/system/private-files/check", [$systemController, 'checkPrivateFiles']);
        // The worker turned off on purpose (Domain\WorkerWatch).
        $router->add('POST', "$base/system/worker-off", [$systemController, 'workerOff']);
        // Google Calendar connector (docs/google-calendar.md).
        $router->add('GET', "$base/google/status", [$googleController, 'status']);
        $router->add('GET', "$base/google/connect", [$googleController, 'connect']);
        $router->add('POST', "$base/google/connect", [$googleController, 'connect']);
        $router->add('GET', "$base/google/callback", [$googleController, 'callback']);
        $router->add('POST', "$base/google/accounts/:id/disconnect", [$googleController, 'disconnect']);
        $router->add('GET', "$base/google/accounts/:id/calendars", [$googleController, 'calendars']);
        $router->add('POST', "$base/google/accounts/:id/subscribe", [$googleController, 'subscribe']);
        $router->add('POST', "$base/calendars/:id/move-to-google", [$googleController, 'moveToGoogle']);
        $router->add('DELETE', "$base/calendars/:id/move-to-google", [$googleController, 'stopMove']);
        $router->add('GET', "$base/calendars/:id/move-to-google", [$googleController, 'moveStatus']);
        $router->add('POST', "$base/push/test", [$pushController, 'test']);
        $router->add('POST', "$base/push/test-email", [$pushController, 'testEmail']);

        $router->add('GET', "$base/settings", [$settingsController, 'index']);
        $router->add('PATCH', "$base/settings", [$settingsController, 'patch']);
        $router->add('POST', "$base/settings/mail-senders/parse", [$settingsController, 'parseMailSenders']);
        $router->add('GET', "$base/updates", [$updatesController, 'status']);
        $router->add('POST', "$base/updates/check", [$updatesController, 'check']);
        $router->add('POST', "$base/updates/dismiss", [$updatesController, 'dismiss']);

        $router->add('GET', "$base/tokens", [$tokensController, 'index']);
        $router->add('POST', "$base/tokens", [$tokensController, 'create']);
        $router->add('DELETE', "$base/tokens/:id", [$tokensController, 'delete']);

        // Exempt from auth below, but a valid session still counts: the Settings page reads the version from here.
        $router->add('GET', "$base/health", fn(Request $req): Response => $healthController->health(
            $auth->resolve($req->cookies[Domain\Auth::COOKIE] ?? null) !== null
        ));

        $match = $router->match($request->method, $request->path);

        $isExempt = ($request->path === "$base/auth/login" && $request->method === 'POST')
            || ($request->path === "$base/health");

        if (!$isExempt) {
            $bearer = Domain\ApiTokens::parseBearer($request->header('Authorization'));
            if ($bearer !== null) {
                // Personal access token auth: no cookie involved, so CSRF-exempt.
                $user = $apiTokens->resolve($bearer);
                if ($user === null) {
                    throw HttpError::unauthorized('Invalid or expired API token');
                }
                $request->user = $user;
                $request->authMethod = 'token';
                $request->tokenId = $apiTokens->lastTokenId;
                Domain\ActivityContext::set('api'); // agent/token writes tagged in the activity log
            } else {
                $session = $auth->resolve($request->cookies[Domain\Auth::COOKIE] ?? null);
                if ($session === null) {
                    throw HttpError::unauthorized();
                }
                $request->user = $session['user'];
                $request->csrf = $session['csrf'];
                $request->authMethod = 'session';
                $request->authenticatedAt = $session['authenticatedAt'];
                $request->sessionCacheId = $session['cacheId'];
                $request->offlineUntil = $session['offlineUntil'];

                if (!in_array($request->method, ['GET', 'HEAD', 'OPTIONS'], true)
                    && !hash_equals($session['csrf'], (string) ($request->header('X-CSRF') ?? ''))
                ) {
                    throw HttpError::forbidden('csrf', 'Missing or invalid X-CSRF header');
                }
            }
        }

        // The device's zone, which floating events show on (#167): the app
        // names it with every call; without it they show on the Home clock.
        $events->viewFrom($request->header('X-Device-Tz'));

        // Every write the handler makes is checked against the credential
        // it signed in with (Undo::write, RequestAuthority::checkedTx), or is
        // bookkeeping. A change a request (not a read) makes moves the
        // account's change marker in the transaction that checks it, so every
        // open device refreshes, whatever the write touched (#16).
        $response = Domain\RequestAuthority::during(Domain\RequestAuthority::of($request), fn(): Response => ($match['handler'])($request, $match['params']),
            !in_array($request->method, ['GET', 'HEAD', 'OPTIONS'], true));
        // The entries this request journaled that can be undone: its
        // toast's Undo undoes exactly these, not whatever came last.
        $entries = Domain\ActivityContext::takeEntries();
        if ($entries !== [] && $response->status < 400) {
            [$in, $params] = \BetterCal\Infra\Db::in($entries);
            // Those Activity would list as undoable, by the one test for it
            // (Activity::undoability): less a log-only line and one whose
            // undo is held back.
            $undoable = array_map('intval', array_column(array_filter($db->all(
                "SELECT id, user_id, undone, created_at, format, details_json, (before_json IS NOT NULL OR after_json IS NOT NULL) AS has_snapshot FROM mutations WHERE id IN $in ORDER BY id",
                $params
            ), static function (array $m) use ($db): bool {
                $details = json_decode((string) ($m['details_json'] ?? ''), true);
                return Domain\Activity::undoability($m, is_array($details) ? $details : null, !Domain\GoogleUndo::seriesUndoOff($db, $m))[0];
            }), 'id'));
            if ($undoable !== []) {
                $response = $response->withHeader('X-Undo-Entries', implode(',', $undoable));
            }
        }
        if ($request->authMethod === 'session' && $request->sessionCacheId !== null && $request->offlineUntil !== null) {
            $response = $response
                ->withHeader('X-BetterCal-Session', $request->sessionCacheId)
                ->withHeader('X-BetterCal-Offline-Until', (string) $request->offlineUntil);
        }
        $response->send();
    } catch (HttpError $e) {
        Response::error($e->errorCode, $e->getMessage(), $e->status, $e->extra)->send();
    } catch (\PDOException $e) {
        error_log('db error: ' . $e->getMessage());
        Response::error('db_error', 'Database error', 500)->send();
    } catch (\Throwable $e) {
        error_log('unhandled error: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
        Response::error('internal_error', 'Internal server error', 500)->send();
    }
}

function bc_handle_static(Request $request): void
{
    // The Web Share Target posts to /share; the service worker answers that
    // itself (web/sw.js) and the body never reaches here. Without a
    // controlling worker the shared content is lost, but the user still lands
    // in the app rather than on an error.
    if ($request->method === 'POST' && $request->path === '/share') {
        Response::text('', 'text/plain; charset=utf-8', 303, ['Location' => '/'])->send();
        return;
    }
    if ($request->method !== 'GET' && $request->method !== 'HEAD') {
        Response::error('method_not_allowed', 'Method not allowed', 405)->send();
        return;
    }

    $webRoot = realpath(dirname(__DIR__, 2) . '/web');
    $path = $request->path;

    // The service worker and the document are filled in as they are served
    // (Http\AppShell): the worker's VERSION and shell list, the document's
    // modulepreload block. /assets/sw.js is answered the same way, in case a
    // browser registered it under an older version of the app.
    if ($webRoot !== false && ($path === '/sw.js' || $path === '/assets/sw.js')) {
        $shell = AppShell::forWebRoot($webRoot);
        bc_send_rendered($request, $shell->renderServiceWorker(), 'text/javascript; charset=utf-8', $shell->version(), StaticFiles::cacheControl('sw.js'));
        return;
    }

    $relative = null;
    if (str_starts_with($path, '/assets/')) {
        $relative = substr($path, strlen('/assets/'));
    } elseif (in_array($path, ['/manifest.webmanifest', '/favicon.ico', '/favicon.svg', '/favicon.png'], true)) {
        $relative = ltrim($path, '/');
    }

    if ($relative !== null) {
        if ($webRoot === false) {
            Response::text('Not found', 'text/plain; charset=utf-8', 404)->send();
            return;
        }
        $full = realpath($webRoot . '/' . $relative);
        // realpath resolves ../ and symlink tricks; require the result inside webRoot.
        if ($full === false || !is_file($full) || !str_starts_with($full, $webRoot . DIRECTORY_SEPARATOR)) {
            Response::text('Not found', 'text/plain; charset=utf-8', 404)->send();
            return;
        }
        bc_send_static($request, $full, bc_mime($full), StaticFiles::cacheControl($relative));
        return;
    }

    // Any other GET path serves the SPA shell.
    $index = $webRoot !== false ? $webRoot . '/index.html' : null;
    if ($index === null || !is_file($index)) {
        Response::text('Better-Cal backend is running; frontend not deployed yet.', 'text/plain; charset=utf-8', 200)->send();
        return;
    }
    // The document's referrer policy (also a <meta> in index.html for a docroot
    // that serves it statically): cross-origin requests such as map tiles get
    // the origin only, never the path, so a deep-link URL cannot travel.
    $shell = AppShell::forWebRoot($webRoot);
    bc_send_rendered($request, $shell->renderIndex(), 'text/html; charset=utf-8', $shell->version(), StaticFiles::cacheControl('index.html'), [
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
    ]);
}

/**
 * Send a file the app filled in (Http\AppShell). Its ETag is the shell
 * version, which is a hash of everything the file depends on, so a matching
 * If-None-Match is a 304 exactly until a deploy changes something.
 */
function bc_send_rendered(Request $request, string $body, string $mime, string $version, string $cacheControl, array $extraHeaders = []): void
{
    $etag = 'W/"' . $version . '"';
    $headers = ['Cache-Control' => $cacheControl, 'ETag' => $etag] + $extraHeaders;
    if (StaticFiles::matches($request->header('If-None-Match'), $etag)) {
        Response::notModified($headers)->send();
        return;
    }
    Response::text($body, $mime, 200, $headers)->send();
}

/**
 * Send a frontend file with the app's own cache policy (Http\StaticFiles), so
 * behaviour does not depend on which web server sits in front or how it was
 * configured. "no-cache" files carry an ETag and answer a matching
 * If-None-Match with 304, which is what makes revalidating on every load cheap.
 */
function bc_send_static(Request $request, string $full, string $mime, string $cacheControl, array $extraHeaders = []): void
{
    $etag = StaticFiles::etag((int) filesize($full), (int) filemtime($full));
    $headers = ['Cache-Control' => $cacheControl, 'ETag' => $etag] + $extraHeaders;
    if (StaticFiles::matches($request->header('If-None-Match'), $etag)) {
        Response::notModified($headers)->send();
        return;
    }
    Response::file($full, $mime, $headers)->send();
}

function bc_mime(string $path): string
{
    return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
        'js', 'mjs' => 'text/javascript; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'html' => 'text/html; charset=utf-8',
        'json', 'map' => 'application/json; charset=utf-8',
        'webmanifest' => 'application/manifest+json; charset=utf-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg', 'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'ico' => 'image/x-icon',
        'woff2' => 'font/woff2',
        'woff' => 'font/woff',
        'txt' => 'text/plain; charset=utf-8',
        'ics' => 'text/calendar; charset=utf-8',
        default => 'application/octet-stream',
    };
}
