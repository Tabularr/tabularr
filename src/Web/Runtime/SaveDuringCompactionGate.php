<?php

declare(strict_types=1);

namespace App\Web\Runtime;

use App\Config\SettingsRegistry;
use App\Core\Background\WorkPause;
use App\Core\Background\WorkPauseReason;
use App\Core\Diagnostics\WorkerActivity;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\NameMark;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\ViewEscape;
use App\Web\Security\CsrfExemptRouteRegistry;
use App\Web\Security\CsrfGuard;

/**
 * Answers a save a person makes on a page while Optimize Databases compacts a database.
 *
 * SQLite lets nothing else write meanwhile, which takes minutes on a large database. A save that
 * waited for it held one of the few web workers for the whole busy timeout and then failed with "The
 * database reported an error". So a save waits only while the compaction is young, as
 * {@see WorkPause::waitForCompaction()} says, and is then answered at once with what happens, before
 * any of it was done. The page keeps what the person typed, because an error answer replaces nothing
 * on it, see `app/csrf-recovery`.
 *
 * Every request that is not a read counts as a save, unless {@see SAVES_NOTHING} names its route, so a
 * new route is answered truthfully before anybody thinks of this class. A call of the public API or
 * of a trigger is answered by {@see \App\Web\Api\HeldCalls\HeldCallGate} instead.
 */
final readonly class SaveDuringCompactionGate
{
    /** The sentence for a person, which the public API gives a script too. */
    public const string SENTENCE = 'Tabularr is compacting its database, so it cannot save a change or start a task until that has finished. Nothing was saved or started.';

    /** The code of a JSON answer, and the value of {@see HEADER}. */
    public const string CODE = 'database_compaction';

    /** The header by which `app/csrf-recovery` knows the answer to an HTMX request. */
    public const string HEADER = 'X-Tabularr-Not-Saved';

    /**
     * The routes that change something else than a database, or that read and are sent as a POST
     * because of what they carry, as the router received them.
     *
     * @var list<string>
     */
    public const array SAVES_NOTHING = [
        // Signing in and out, and the controls of the server and the window.
        '/login',
        '/logout',
        '/ui/system/power/restart',
        '/ui/system/power/shutdown',
        '/ui/system/power/quit',
        '/ui/system/memory/release',
        WorkerActivity::RELEASE_PROBE_PATH,
        '/ui/desktop/open',
        '/settings/events/native-title',
        // A film or a waveform on the screen.
        '/ui/files/{mediaFileId}/hls/{audioTrack}/stop',
        '/ui/files/{mediaFileId}/hls/{audioTrack}/alive',
        '/ui/staged/{id}/outputs/{index}/hls/{audioTrack}/stop',
        '/ui/staged/{id}/outputs/{index}/hls/{audioTrack}/alive',
        '/ui/trash-copies/{id}/hls/{audioTrack}/stop',
        '/ui/trash-copies/{id}/hls/{audioTrack}/alive',
        '/ui/hls/stop-all',
        '/ui/subtitles/waveform/release',
        '/partials/subtitles/step/{action}',
        '/ui/subtitles/apply/{action}/check',
        // The Media Table and its selection.
        '/ui/media/table-sort',
        '/ui/media/table-sort/end',
        '/ui/media/folder-values',
        '/ui/media/selection/summary',
        '/ui/media/selection/task-files',
        '/ui/media/selection/paths',
        '/ui/media/copy-values',
        '/ui/media/rows/selection',
        '/ui/media/title-folders',
        '/ui/media/disk-check',
        '/partials/media-selection/files',
        '/ui/tasks/{id}/folder-totals',
        // Presets read, checked, or exported.
        '/ui/media/column-presets/export',
        '/ui/media/filter-presets/export',
        '/ui/media/style-presets/export',
        '/ui/media/presets/check',
        '/ui/media/presets/share',
        '/ui/media/presets/collection-check',
        '/ui/media/presets/online/list',
        '/ui/media/presets/online/preview',
        '/ui/media/presets/online/saved',
        '/ui/media/presets/online/link',
        '/ui/media/presets/online/newer',
        '/ui/media/presets/online/collection',
        '/ui/media/presets/browse/details',
        '/ui/media/presets/browse/yours',
        '/ui/media/presets/browse/yours/drop',
        '/settings/task-presets/import/preview',
        // What a dialog shows before its button is pressed.
        '/ui/import/preview',
        '/ui/upload/conflicts',
        '/ui/subtitles/received/{id}/analyze',
        '/partials/ctx-dialog/path-operation/fitted-name',
        '/partials/ctx-dialog/bulk-rename/fitted-names',
        '/partials/ctx-dialog/bulk-rename/field-values',
        '/partials/ctx-dialog/edit-tracks/preview',
        '/partials/ctx-dialog/edit-tracks/analyze',
        '/partials/ctx-dialog/edit-tracks/issues',
        '/partials/ctx-dialog/edit-tracks/preset-builder',
        '/partials/ctx-dialog/edit-tracks/preset-builder/form',
        '/partials/ctx-dialog/edit-tracks/preset-builder/recipe',
        '/partials/ctx-dialog/edit-tracks/preset-builder/reopen',
        '/partials/ctx-dialog/edit-tracks/preset-builder/import',
        '/partials/ctx-dialog/metadata-choices/changes',
        '/partials/title/{id}/reorder-files',
        '/partials/set-episode-order',
        '/ui/set-episode-order/check',
        '/ui/set-episode-order/forget',
        '/ui/title/{id}/set-episode-order/refresh',
        '/ui/new-subtitles/counts',
        '/ui/new-subtitles/selection',
        '/ui/new-subtitles/trash-dialog',
        '/ui/new-subtitles/facts',
        // Settings and Setup, where a field is checked, a connection is tried, or a change is previewed.
        '/ui/libraries/verify-path',
        '/settings/connections/reveal-key',
        '/settings/connections/test',
        '/settings/connections/validate-web-url',
        '/settings/connections/library-paths',
        '/settings/connections/detect',
        '/settings/connections/sign-in/start',
        '/settings/connections/sign-in/finish',
        '/settings/connections/sign-in/password',
        '/settings/connections/sign-in/cancel',
        '/settings/connections/plex-provider/reveal',
        '/settings/libraries/validate-path',
        '/settings/libraries/media-server-folders',
        '/settings/libraries/path/title-folders',
        '/settings/libraries/path/metadata',
        '/settings/libraries/path/metadata/changes',
        '/settings/libraries/path/metadata/summary',
        '/settings/libraries/reachability',
        '/settings/libraries/media-location/preview',
        '/settings/validate-directory',
        '/settings/validate-tool',
        '/settings/create-directory',
        '/settings/task-config/version-tag-preview',
        '/settings/task-config/pull-filename-layout',
        '/ui/settings/scanning/exclusion-preview',
        '/ui/settings/scanning/extension-group-preview',
        '/ui/settings/scanning/extension-group-removal-preview',
        '/ui/settings/notifications/{id}/test',
        '/ui/settings/notifications/{id}/reveal',
        '/ui/settings/triggers/{id}/app-webhook/check',
        '/ui/settings/api-tokens/{id}/reveal',
        '/ui/settings/export',
        '/ui/settings/import/contents',
        '/ui/system/backups/{id}/download',
        '/ui/system/support-exports/{file}/download',
        '/partials/tags/sync/{connectionId}/live',
        '/ui/tags/sync/{connectionId}/preview',
        '/ui/tags/groups/back',
        '/ui/tags/rules/starters/fields',
        '/ui/tags/rules/preview',
        '/ui/tags/sets/preview',
        '/setup/connections/discover',
        '/setup/libraries/folder',
        '/setup/automation/check',
    ];

    public function __construct(
        private WorkPause $pause,
        private LoggerInterface $logger,
    ) {}

    /** The answer to a save that cannot be made now, or null for a request that goes on. */
    public function answer(Request $request): ?Response
    {
        if (in_array(strtoupper($request->getMethod()), CsrfExemptRouteRegistry::SAFE_METHODS, true)
            || $this->pause->reason() !== WorkPauseReason::DatabaseCompaction
            || self::savesNothing($request->getPath())
            || $this->pause->waitForCompaction()) {
            return null;
        }
        $this->logger->notice(NameMark::fromStars('A change made on a page was not saved, because *Optimize Databases* compacts a database.'), LogCategory::forClass(self::class));
        $sentence = self::SENTENCE . ' Try again in a few minutes.';

        $response = match (true) {
            $request->isHtmx() => Response::html(ViewEscape::escape($sentence), 503),
            CsrfGuard::isNavigation($request) => Response::html('<h1>Not Saved</h1><p>' . ViewEscape::escape($sentence) . '</p>', 503),
            default => Response::json(['ok' => false, 'error' => $sentence, 'code' => self::CODE], 503),
        };

        return $response->withHeader(self::HEADER, self::CODE)->withHeader('Retry-After', (string) SettingsRegistry::API_COMPACTION_RETRY_AFTER_SECONDS);
    }

    private static function savesNothing(string $path): bool
    {
        foreach (self::SAVES_NOTHING as $route) {
            if (preg_match(CsrfExemptRouteRegistry::compile($route), $path) === 1) {
                return true;
            }
        }

        return false;
    }
}
