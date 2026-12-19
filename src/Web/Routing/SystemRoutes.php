<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Backup\WaitingRestoreHealthCheck;
use App\Core\Diagnostics\WorkerActivity;
use App\Web\Controllers\ApiTokenController;
use App\Web\Controllers\SystemMemoryController;
use App\Web\Http\Request;
use App\Web\Http\Response;

final class SystemRoutes
{
    public static function register(
        Router $router,
        SystemMemoryController $systemMemoryController,
        \App\Web\Controllers\SystemMemoryApiController $systemMemoryApiController,
        ApiTokenController $apiTokenController,
        \App\Web\Controllers\PowerController $powerController,
        \App\Web\Controllers\DesktopOpenController $desktopOpenController,
        \App\Web\Controllers\TrayActivityController $trayActivityController,
        \App\Web\Controllers\SecurityController $securityController,
        \App\Web\Controllers\SettingsLogsController $settingsLogsController,
        \App\Web\Controllers\SettingsEventsController $settingsEventsController,
        \App\Web\Controllers\SettingsTrashController $settingsTrashController,
        \App\Web\Controllers\SettingsStatusController $settingsStatusController,
    ): void {
        // The idle auto-release calls this from the scheduler process with the internal
        // `system:memory` token, which no user can mint. It is the app's own housekeeping,
        // so it is private and reached over HTTP like any other request.
        $router->post(WorkerActivity::RELEASE_PROBE_PATH, fn(Request $r): Response => $systemMemoryApiController->release($r));
        // The presence note an open page sends while a person acts in it and sends nothing else,
        // which the kernel counts as use before it gets here, so Release Idle Memory waits.
        $router->get(WorkerActivity::PRESENCE_PATH, fn(Request $r): Response => new Response('', 204, ['Cache-Control' => 'no-store']));

        // The Status settings page, holding the health list and the version details.
        $router->get('/settings/status', fn(Request $r): Response => $settingsStatusController->index($r));
        $router->post(
            '/settings/status/clear-boot-errors',
            fn(Request $r): Response => $settingsStatusController->clearBootErrors($r),
        );
        $router->post(
            '/settings/status/dismiss-health',
            fn(Request $r): Response => $settingsStatusController->dismissHealth($r),
        );
        $router->post(
            WaitingRestoreHealthCheck::CANCEL_URL,
            fn(Request $r): Response => $settingsStatusController->cancelRestore($r),
        );
        $router->post(
            \App\Web\Setup\SetupWebhookPortMove::URL,
            fn(Request $r): Response => $settingsStatusController->updateSetupWebhooks($r),
        );
        // The About settings page, and the third-party notices file it links to.
        $router->get('/settings/about', fn(Request $r): Response => $settingsStatusController->about($r));
        $router->get(\App\Web\About\ProjectCredits::NOTICES_URL, fn(Request $r): Response => $settingsStatusController->notices($r));
        // The health section of the Status page, fetched again each time a webhook job of Update Webhooks ends.
        $router->get('/partials/settings/status-health', fn(Request $r): Response => $settingsStatusController->healthPartial($r));
        // The top bar's health badge, fetched again when a run ends failed or the runs change.
        $router->get('/partials/topbar-health', fn(Request $r): Response => $settingsStatusController->topbarHealthPartial($r));
        // The update card. GET re-renders from persisted state (no network); the two POSTs
        // queue a task each and answer with the status banner carrying its job id.
        $router->get('/partials/settings/update', fn(Request $r): Response => $settingsStatusController->updatePartial($r));
        $router->post('/partials/settings/check-update', fn(Request $r): Response => $settingsStatusController->checkUpdate($r));
        $router->post('/partials/settings/apply-update', fn(Request $r): Response => $settingsStatusController->applyUpdate($r));

        // The Logs settings page, holding the log file viewer, the live tail and the
        // downloads.
        $router->get('/settings/logs', fn(Request $r): Response => $settingsLogsController->index($r));
        $router->get('/settings/events', fn(Request $r): Response => $settingsEventsController->index($r));
        $router->get('/settings/events/table', fn(Request $r): Response => $settingsEventsController->table($r));
        // app/tooltip reports a native title outside a clipped value here while development_mode is on.
        $router->post('/settings/events/native-title', fn(Request $r): Response => $settingsEventsController->reportNativeTitle($r));
        $router->get('/settings/trash', fn(Request $r): Response => $settingsTrashController->index($r));
        $router->get('/settings/trash/table', fn(Request $r): Response => $settingsTrashController->table($r));
        $router->get('/settings/trash/empty-count', fn(Request $r): Response => $settingsTrashController->emptyCount($r));
        $router->get('/settings/trash/empty-offline', fn(Request $r): Response => $settingsTrashController->emptyOffline($r));
        $router->post('/settings/trash/empty', fn(Request $r): Response => $settingsTrashController->empty($r));
        $router->post('/settings/trash/forget', fn(Request $r): Response => $settingsTrashController->forget($r));
        $router->post('/settings/trash/find-unrecorded', fn(Request $r): Response => $settingsTrashController->findUnrecorded($r));
        $router->post('/ui/trash-copies/{id}/restore', fn(Request $r): Response => $settingsTrashController->restoreCopy($r));
        $router->get('/partials/logs/files', fn(Request $r): Response => $settingsLogsController->filesPartial($r));
        $router->get('/ui/logs/state', fn(Request $r): Response => $settingsLogsController->state($r));
        $router->get('/ui/logs/tail', fn(Request $r): Response => $settingsLogsController->tail($r));
        $router->get('/ui/logs/download', fn(Request $r): Response => $settingsLogsController->download($r));

        // The Security settings page, holding the auth policy, the API tokens and TLS.
        $router->get('/settings/security', fn(Request $r): Response => $securityController->index($r));
        $router->post('/settings/security/save', fn(Request $r): Response => $securityController->save($r));
        $router->post('/settings/security/host-names/allow', fn(Request $r): Response => $securityController->allowHostName($r));
        $router->post('/settings/security/host-names/dismiss', fn(Request $r): Response => $securityController->dismissHostName($r));

        // API token management, over a browser session and with CSRF.
        $router->get('/ui/settings/api-tokens', fn(Request $r): Response => $apiTokenController->list($r));
        $router->post('/ui/settings/api-tokens', fn(Request $r): Response => $apiTokenController->create($r));
        $router->post('/ui/settings/api-tokens/{id}/revoke', fn(Request $r): Response => $apiTokenController->revoke($r));
        $router->post('/ui/settings/api-tokens/{id}/reveal', fn(Request $r): Response => $apiTokenController->reveal($r));

        // Lives on the controller rather than in a closure here: it reports the same
        // app-wide snapshot the widget partial does, and the two drifting apart is
        // how this endpoint came to carry its own copy of the byte formatter and the
        // memory_limit parser.
        $router->get('/ui/system/memory', fn(Request $request): Response => $systemMemoryController->memoryJson($request));
        // POST: it drops this worker's SQLite page cache, so it must not be reachable
        // by a prefetcher or a crawler following the GET above.
        $router->post('/ui/system/memory/release', fn(Request $request): Response => $systemMemoryController->releaseMemoryJson($request));

        // The topbar system menu's power actions. They are POST for the reason /logout is
        // POST, because this host's cookie jar is shared across ports and a GET is
        // reachable from an <img> on any page in it. They are absent from
        // PublicRouteRegistry, so AuthGuard gates both before the router runs.
        $router->post('/ui/system/power/restart', fn(Request $request): Response => $powerController->restart($request));
        $router->post('/ui/system/power/shutdown', fn(Request $request): Response => $powerController->shutdown($request));
        // App mode's window close. It is a shutdown with a running-task guard in front of
        // it, because closing a window is reflexive in a way pressing "Shut down" is not.
        // It is gated by
        // AuthGuard like its siblings: TabularrShell.exe calls it from inside the page,
        // so it carries the signed-in session and the CSRF token the page already has.
        $router->post('/ui/system/power/quit', fn(Request $request): Response => $powerController->quit($request));

        // Play a file in this machine's own player, show its "Open with" chooser, or reveal
        // it in the file manager - for a browser tab that is running ON the machine the app
        // is installed on. TabularrShell.exe does all three without a round trip; this is
        // the same three for the person who opened http://localhost:7676 in Firefox instead.
        //
        // The controller refuses anything that is not loopback, every request, whatever the
        // page did or did not offer. See its docblock's second section.
        $router->post('/ui/desktop/open', fn(Request $request): Response => $desktopOpenController->open($request));

        // The Windows tray icon asks whether a task is running. It is public and answers only
        // this machine, which TrayActivityController checks on every request.
        $router->get('/ui/system/tray-activity', fn(Request $request): Response => $trayActivityController->activity($request));
    }
}
