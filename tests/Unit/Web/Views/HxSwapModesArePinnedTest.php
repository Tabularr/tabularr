<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;
use Tests\Support\Web\HxSwapInventory;

/**
 * Every `hx-swap` mode in the views, pinned to the island that carries it.
 *
 * ## The hole this closes
 *
 * `src/Web/Views` produces zero Infection mutants (trap 25), so an Infection run graded it by
 * planting mutants by hand. Six went into the HTMX family and all six lived. Three were
 * `hx-target` selectors renamed to ids nothing renders. Those are dead now, because
 * {@see HxTargetMustNameAnElementThatExistsTest} resolves every literal target against the
 * ids the repository actually renders. The other three were swap MODES, and two rounds of
 * notes recorded them as unheld with the same reason each time: `innerHTML` and `outerHTML`
 * are both valid htmx, so no rule can read one attribute and say which was meant.
 *
 * That reason is a reason not to write a RULE. It is not a reason to leave the family
 * ungraded, and this file is the difference: it does not decide what a mode should be, it
 * records what every one of them IS. Changing one fails here, which is exactly the property
 * the planted mutants were testing for.
 *
 * ## Why a wrong mode is worth a gate
 *
 * `outerHTML` where `innerHTML` was meant replaces the element the page aims at, so the
 * NEXT swap resolves nothing and htmx drops the response with no console error. The same
 * silent failure a dangling `hx-target` gives, reached from the other side. `innerHTML`
 * where `outerHTML` was meant nests a fragment inside a copy of itself, and an island that
 * re-renders itself gains a wrapper per refresh. `none` where either was meant makes a
 * working request look like a dead button. All three are invisible until someone uses the
 * feature twice.
 *
 * ## What this proves, and what it does not
 *
 * It proves the mode written in the template is the mode the reviewer of this file agreed
 * to. It does not prove the mode is RIGHT for the fragment the controller returns. That is
 * a property of two files at once, and the island's own view test is where it belongs. So
 * this is a regression gate, the same kind as `HxTargetMustNameAnElementThatExistsTest`,
 * and it says so rather than claiming more.
 *
 * Measured, not asserted: eleven modes were flipped one at a time across nine files and
 * every one of them failed this test. An Infection run's three surviving mode mutants are among
 * them.
 *
 * All 337 attributes are literal today, so all 337 are pinned. The open-log buttons carry
 * theirs through `TaskLogLink`, which `TaskLogLinkTest` pins. A mode assembled at render
 * time would come back as `(php)` and would need the island's own rendered-HTML test; there
 * are none, and {@see self::testEveryModeIsALiteralTheTemplateCanBePinnedOn} fails the
 * build if one appears.
 */
#[ReadsFolders('src/Web/Views')]
final class HxSwapModesArePinnedTest extends TestCase
{
    private const string VIEWS_DIR = __DIR__ . '/../../../../src/Web/Views';

    /**
     * `file => [[island, mode], …]`, in document order.
     *
     * The island is the most identifying attribute on the same tag. Its `id`, else its
     * `hx-target`, else the request that fires it. Because that is what a reader
     * recognizes and it survives reformatting, which a line number does not.
     *
     * @var array<string, list<array{0: string, 1: string}>>
     */
    private const array MODES = [
        'layout.php' => [
            ['id=mem-panel', 'innerHTML'],
            ['hx-post=/ui/system/power/restart', 'none'],
            ['hx-post=/ui/system/power/shutdown', 'none'],
            ['id=sidebar-scan-activity', 'outerHTML'],
        ],
        'pages/help/index.php' => [
            ['hx-target=#help-pages', 'innerHTML'],
        ],
        'pages/media-table.php' => [
            ['id=scan-libraries-btn-wrap', 'innerHTML'],
        ],
        'pages/new-subtitles/index.php' => [
            ['id=new-subtitles', 'innerHTML'],
        ],
        'pages/settings/backups.php' => [
            ['id=settings-backups-form', 'innerHTML'],
        ],
        'pages/settings/database.php' => [
            ['id=settings-database-form', 'innerHTML'],
        ],
        'pages/settings/events.php' => [
            ['id=settings-events-form', 'innerHTML'],
        ],
        'pages/settings/file-naming.php' => [
            ['id=settings-file-naming-form', 'innerHTML'],
        ],
        'pages/settings/general.php' => [
            ['id=settings-general-form', 'innerHTML'],
        ],
        'pages/settings/keyboard.php' => [
            ['hx-target=#keyboard-shortcuts', 'outerHTML'],
        ],
        'pages/settings/libraries.php' => [
            ['hx-get=/settings/libraries/work-folders', 'outerHTML'],
        ],
        'pages/settings/logs.php' => [
            ['id=settings-logs-form', 'innerHTML'],
        ],
        'pages/settings/media-table.php' => [
            ['id=settings-media-table-form', 'innerHTML'],
        ],
        'pages/settings/metadata.php' => [
            ['id=settings-metadata-form', 'innerHTML'],
        ],
        'pages/settings/notifications.php' => [
            ['hx-target=#notifications-list', 'innerHTML'],
            ['id=notifications-list', 'innerHTML'],
        ],
        'pages/settings/scanning.php' => [
            ['id=settings-scanning-form', 'innerHTML'],
        ],
        'pages/settings/schedules.php' => [
            ['hx-target=#schedules-list', 'innerHTML'],
            ['id=schedules-list', 'innerHTML'],
        ],
        'pages/settings/script-tasks.php' => [
            ['id=script-tasks-list', 'innerHTML'],
        ],
        'pages/settings/security.php' => [
            ['id=security-auth-form', 'innerHTML'],
        ],
        'pages/settings/subtitles.php' => [
            ['id=settings-subtitles-form', 'innerHTML'],
        ],
        'pages/settings/system-schedules.php' => [
            ['hx-target=#schedules-list', 'innerHTML'],
            ['id=schedules-list', 'innerHTML'],
        ],
        'pages/settings/task-presets.php' => [
            ['hx-target=#task-presets-list', 'innerHTML'],
            ['id=task-presets-list', 'innerHTML'],
        ],
        'pages/settings/tasks.php' => [
            ['id=settings-task-config-form', 'innerHTML'],
        ],
        'pages/settings/tools.php' => [
            ['id=settings-tools-form', 'innerHTML'],
        ],
        'pages/settings/trash.php' => [
            ['id=settings-trash-form', 'innerHTML'],
        ],
        'pages/settings/triggers.php' => [
            ['hx-target=#triggers-list', 'innerHTML'],
            ['id=triggers-list', 'innerHTML'],
        ],
        'pages/staged/index.php' => [
            ['id=staged-files', 'innerHTML'],
        ],
        'partials/backup-list-table.php' => [
            ['hx-target=#backup-actions-status', 'outerHTML'],
        ],
        'partials/ctx-dialog-bulk-rename.php' => [
            ['id=bulk-rename-form', 'innerHTML'],
        ],
        'partials/ctx-dialog-metadata-choices.php' => [
            ['id=metadata-choices-form', 'none'],
            ['id=metadata-choices-changes', 'innerHTML'],
        ],
        'partials/ctx-dialog-path-copy.php' => [
            ['hx-target=#ctx-dialog-anchor', 'innerHTML'],
        ],
        'partials/ctx-dialog-path-move.php' => [
            ['hx-target=#ctx-dialog-anchor', 'innerHTML'],
        ],
        'partials/ctx-dialog-path-rename.php' => [
            ['hx-target=#ctx-dialog-anchor', 'innerHTML'],
        ],
        'partials/ctx-dialog-release-info.php' => [
            ['id=release-info-form', 'innerHTML'],
        ],
        'partials/ctx-dialog-trash.php' => [
            ['hx-target=#ctx-dialog-anchor', 'innerHTML'],
        ],
        'partials/episode-compare-body.php' => [
            // The order, each of a file's lists, and Clear My Choices draw the list again under the dialog's head.
            ['id=eo-order-pick', 'innerHTML'],
            ['hx-target=#episode-compare-body', 'innerHTML'],
            ['hx-target=#episode-compare-body', 'innerHTML'],
            ['hx-target=#episode-compare-body', 'innerHTML'],
            ['hx-target=#episode-compare-body', 'innerHTML'],
        ],
        'partials/extension-groups-edit-row.php' => [
            ['hx-target=#extension-groups-settings', 'outerHTML'],
        ],
        'partials/extension-groups-settings.php' => [
            ['hx-target=(php)', 'outerHTML'],
            ['hx-target=#extension-groups-settings', 'outerHTML'],
            ['hx-target=#extension-groups-settings', 'outerHTML'],
        ],
        'partials/first-scan-notice.php' => [
            // The slot a page includes, the notice, and its empty node each replace themselves when a scan changes state.
            ['id=first-scan-notice', 'outerHTML'],
            ['id=first-scan-notice', 'outerHTML'],
            // Start First Scan changes nothing on screen, and the launch feedback says what it did.
            ['hx-post=/ui/libraries/scan-library', 'none'],
            ['id=first-scan-notice', 'outerHTML'],
        ],
        'partials/history-file-table.php' => [
            // Compare opens the compare dialog over the history.
            ['hx-target=#task-log-modal-anchor', 'innerHTML'],
            ['hx-post=(php)', 'none'],
        ],
        'partials/history-folder-chart.php' => [
            // The Events tab loads its first page into its own panel.
            ['id=history-tab-events', 'innerHTML'],
            // The period toggle and the date toggle each reload the chart.
            ['hx-target=#history-modal-body', 'innerHTML'],
            ['hx-target=#history-modal-body', 'innerHTML'],
        ],
        'partials/history-folder-event-files.php' => [
            // A group's next files take the place of the item that asks for them.
            ['hx-target=closest li', 'outerHTML'],
        ],
        'partials/history-folder-events.php' => [
            // A group loads its files into its own list, and View More swaps its foot.
            ['hx-target=this', 'innerHTML'],
            ['hx-target=closest .history-events-foot', 'outerHTML'],
        ],
        'partials/history-title.php' => [
            // Split Apart and Merge Again draw the dialog again with what they did, and the file
            // changes load below the lines.
            ['hx-target=#history-modal-body', 'innerHTML'],
            ['hx-target=#history-modal-body', 'innerHTML'],
            ['hx-target=#history-title-files', 'innerHTML'],
        ],
        'partials/library-stats-panel.php' => [
            ['hx-post=(php)', 'none'],
            ['id=library-stats-watcher', 'innerHTML'],
        ],
        'partials/logs-file-inventory.php' => [
            // The pager's page size and its pages reload the inventory in place.
            ['hx-target=#logs-file-inventory', 'innerHTML'],
            ['hx-target=#logs-file-inventory', 'innerHTML'],
        ],
        'partials/media-detail/episode-orders.php' => [
            // While an app is being moved to an order, the Order tab draws itself again when a task ends.
            ['id=(php)', 'outerHTML'],
        ],
        'partials/media-detail/metadata-locks.php' => [
            // Unlock draws the lines again.
            ['hx-target=closest .media-detail__locks', 'outerHTML'],
        ],
        'partials/media-detail/plexmatch.php' => [
            // Remove and Write Again draw the block again.
            ['hx-target=closest .eo-block', 'outerHTML'],
            ['hx-target=closest .eo-block', 'outerHTML'],
        ],
        'partials/media-panel-idle.php' => [
            ['id=library-stats-panel-loader', 'innerHTML'],
        ],
        'partials/media-table.php' => [
            ['hx-target=#task-log-modal-anchor', 'innerHTML'],
            ['hx-post=(php)', 'none'],
        ],
        'partials/mem-summary.php' => [
            ['id=mem-summary', 'outerHTML'],
        ],
        'partials/mem-widget-panel.php' => [
            ['hx-post=/ui/system/memory/release', 'none'],
            ['hx-post=/settings/general/save', 'none'],
        ],
        'partials/new-subtitles-alerts.php' => [
            ['id=ns-alerts', 'outerHTML'],
        ],
        'partials/new-subtitles-content.php' => [
            ['id=new-subtitles-filters', 'innerHTML'],
            ['hx-target=#new-subtitles', 'innerHTML'],
        ],
        'partials/new-subtitles-row.php' => [
            ['hx-target=#new-subtitles-sink', 'innerHTML'],
            ['hx-target=#new-subtitles-sink', 'innerHTML'],
            ['hx-target=#new-subtitles-sink', 'innerHTML'],
            ['hx-target=#new-subtitles', 'innerHTML'],
            ['hx-target=#new-subtitles-sink', 'innerHTML'],
            ['hx-target=#new-subtitles-sink', 'innerHTML'],
        ],
        'partials/new-subtitles-strip.php' => [
            ['hx-target=#new-subtitles-strip', 'outerHTML'],
            ['hx-target=#new-subtitles-strip', 'outerHTML'],
            ['hx-target=#new-subtitles-strip', 'outerHTML'],
        ],
        // A search match's Confirm, Clear Decision, and Not on Provider each draw the block again in place.
        'partials/provider-match-block.php' => [
            ['hx-target=closest [data-match-target]', 'outerHTML'],
            ['hx-target=closest [data-match-target]', 'outerHTML'],
            ['hx-target=closest [data-match-target]', 'outerHTML'],
        ],
        'partials/provider-match-candidates.php' => [
            ['hx-target=closest [data-match-target]', 'outerHTML'],
        ],
        'partials/provider-match-rematch.php' => [
            ['hx-target=next .pm-rematch-results', 'innerHTML'],
        ],
        // Rename in Sonarr's Rename draws the dialog again, saying that the task is queued.
        'partials/rename-in-sonarr-modal.php' => [
            ['hx-target=#rename-in-sonarr-modal', 'outerHTML'],
        ],
        'partials/restore-report-modal.php' => [
            ['hx-target=#restore-report-slot', 'innerHTML'],
        ],
        'partials/review-matches-compare.php' => [
            ['hx-target=#review-matches', 'innerHTML'],
            ['id=review-matches-search', 'innerHTML'],
            ['hx-target=#review-matches', 'innerHTML'],
            ['hx-target=#review-matches', 'innerHTML'],
        ],
        'partials/review-matches-content.php' => [
            ['id=review-matches-head', 'outerHTML'],
            ['id=review-matches-head', 'outerHTML'],
            ['hx-target=#review-matches', 'innerHTML'],
            ['hx-target=#review-matches', 'innerHTML'],
            ['hx-target=#review-matches', 'innerHTML'],
            ['hx-target=#review-matches', 'innerHTML'],
            ['id=review-matches-search', 'innerHTML'],
            ['hx-target=closest [data-match-target]', 'outerHTML'],
            ['hx-target=closest [data-match-target]', 'outerHTML'],
            ['hx-target=#review-matches', 'innerHTML'],
            ['hx-target=#review-matches', 'innerHTML'],
        ],
        'partials/review-matches-menu.php' => [
            ['id=matches-menu', 'outerHTML'],
        ],
        'partials/review-matches-not-on.php' => [
            ['hx-target=closest [data-match-target]', 'outerHTML'],
        ],
        'partials/review-matches-order-card.php' => [
            ['hx-target=#task-log-modal-anchor', 'innerHTML'],
            // Choose Episodes beside Compare Episodes opens its dialog on the files Sonarr does not manage that wait.
            ['hx-target=#task-log-modal-anchor', 'innerHTML'],
            // A server's line in the warning opens the dialog of the files the server shows wrong.
            ['hx-target=#task-log-modal-anchor', 'innerHTML'],
            // Fetch Other Orders, both Hides, the Undo, Set in Tabularr, and the next episode's Hide for This Series draw the card again,
            // and the Hide of Media Server: No Match answers with nothing and draws the page again in place.
            ['hx-target=closest [data-match-target]', 'outerHTML'],
            ['hx-target=closest [data-match-target]', 'outerHTML'],
            ['hx-target=closest [data-match-target]', 'outerHTML'],
            ['hx-target=closest [data-match-target]', 'outerHTML'],
            // Rename in Sonarr beside the warning of files named otherwise than Sonarr opens its dialog,
            // and so does Reorder Files beside it, and beside the notice of a series no media manager manages.
            ['hx-target=#task-log-modal-anchor', 'innerHTML'],
            ['hx-target=#task-log-modal-anchor', 'innerHTML'],
            ['hx-target=#task-log-modal-anchor', 'innerHTML'],
            ['hx-target=closest [data-match-target]', 'outerHTML'],
            ['hx-target=closest [data-match-target]', 'outerHTML'],
            ['hx-target=closest [data-match-target]', 'outerHTML'],
            // Write .plexmatch Files and Rename Files say beside their buttons that the task is queued.
            ['hx-target=next .pm-reach__status', 'innerHTML'],
            ['hx-target=next .pm-reach__status', 'innerHTML'],
            // Tabularr's panel offers Fetch Other Orders for an order not counted yet, which draws the card again.
            ['hx-target=closest [data-match-target]', 'outerHTML'],
            // Plex's panel offers Refresh in Plex, whose answer stands beside its button.
            ['hx-target=next .pm-reach__status', 'innerHTML'],
            // The Set panel's sentence is replaced by what the server's own list of the order gives.
            ['hx-target=this', 'outerHTML'],
        ],
        'partials/review-matches-order-chosen.php' => [
            ['hx-target=closest [data-match-target]', 'outerHTML'],
        ],
        // The chip of the one series Media Server: No Match is narrowed to takes the filter off and draws the page again.
        'partials/review-matches-orders.php' => [
            ['hx-target=#review-matches', 'innerHTML'],
        ],
        'partials/review-matches-search.php' => [
            ['hx-target=#review-matches-search', 'outerHTML'],
        ],
        'partials/review-matches-seasons.php' => [
            // A click on an order's name draws its card again, open on that order or closed.
            ['hx-target=closest [data-match-target]', 'outerHTML'],
        ],
        // A server's cell whose only read of the series is Set Episode Order's kept read, or whose dialog read the server, replaces itself with the counts of that read.
        'partials/review-matches-server-cell.php' => [
            ['hx-target=this', 'outerHTML'],
            // A count of files the server shows wrong opens the dialog of those files, into the dialog anchor;
            // the button's own id keeps the focus on it when the dialog closes.
            ['id=(php)', 'innerHTML'],
        ],
        // The Set panel's sentence asks for itself again each time the Set dialog reads the series.
        'partials/review-matches-would-show.php' => [
            ['hx-target=this', 'outerHTML'],
        ],
        // Hidden Files lists the files a person hid, each with Unhide, which takes its row off.
        'partials/review-matches-wrong.php' => [
            ['hx-target=closest tr', 'outerHTML'],
        ],
        'partials/review-matches-yours.php' => [
            ['hx-target=closest [data-match-target]', 'outerHTML'],
        ],
        'partials/scan-button.php' => [
            ['id=scan-libraries-btn', 'none'],
        ],
        'partials/server-shows-wrong-modal.php' => [
            // Rename in Sonarr and Choose Episodes each open their dialog in the place of this one, which changes nothing.
            ['hx-target=#task-log-modal-anchor', 'innerHTML'],
            ['hx-target=#task-log-modal-anchor', 'innerHTML'],
        ],
        'partials/set-episode-order/series.php' => [
            ['hx-target=closest [data-set-order-refresh]', 'innerHTML'],
        ],
        'partials/settings-bundle-modals.php' => [
            ['id=settings-bundle-import-form', 'outerHTML'],
        ],
        'partials/settings-managed-tools.php' => [
            ['hx-target=#managed-tools-status', 'outerHTML'],
            ['hx-target=#managed-tools-status', 'outerHTML'],
            ['hx-target=#managed-tools-status', 'outerHTML'],
        ],
        'partials/settings/backups/library-list-export-modal.php' => [
            ['id=library-list-export-form', 'outerHTML'],
        ],
        'partials/settings/backups/section-history.php' => [
            ['id=backup-create-btn', 'outerHTML'],
            ['id=backup-restore-latest-btn', 'outerHTML'],
            ['id=backup-list-table', 'innerHTML'],
            ['id=set-aside-files', 'outerHTML'],
        ],
        'partials/settings/backups/section-library-lists.php' => [
            ['id=library-list-table', 'innerHTML'],
        ],
        'partials/settings/backups/section-schedule.php' => [
            ['id=backup-schedule-card', 'innerHTML'],
        ],
        'partials/settings/backups/section-watch-history.php' => [
            ['id=watch-history-table', 'innerHTML'],
        ],
        'partials/settings/backups/set-aside-files.php' => [
            ['hx-target=#set-aside-files', 'outerHTML'],
        ],
        'partials/settings/backups/watch-history-save-dialog.php' => [
            ['id=watch-history-accounts', 'innerHTML'],
        ],
        'partials/settings/backups/watch-history-table.php' => [
            ['hx-target=#watch-history-table', 'innerHTML'],
        ],
        'partials/settings/connections/connection-modal.php' => [
            ['id=connection-form', 'innerHTML'],
            ['id=connection-web-url', 'innerHTML'],
        ],
        'partials/settings/database/section-maintenance.php' => [
            ['id=database-optimize-btn', 'outerHTML'],
        ],
        'partials/settings/database/section-storage.php' => [
            ['id=database-size-card', 'innerHTML'],
        ],
        'partials/settings/desktop/section-default-apps.php' => [
            ['id=opening-rules-settings', 'outerHTML'],
        ],
        'partials/settings/events/section-history.php' => [
            ['id=events-table', 'innerHTML'],
        ],
        'partials/settings/file-naming/section-naming-formats.php' => [
            ['id=version-tag-preview-body', 'innerHTML'],
        ],
        'partials/settings/file-naming/section-version-tag.php' => [
            ['id=version-tag-sample-body', 'innerHTML'],
        ],
        'partials/settings/general/section-appearance.php' => [
            ['hx-target=#hidden-tips-status', 'innerHTML'],
        ],
        'partials/settings/keyboard/_rows.php' => [
            ['hx-target=#keyboard-shortcuts', 'outerHTML'],
        ],
        'partials/settings/libraries/library-modal.php' => [
            ['id=library-form', 'innerHTML'],
        ],
        'partials/settings/libraries/master-detail.php' => [
            ['id=library-reachability', 'innerHTML'],
            ['id=scan-libraries-btn-wrap', 'innerHTML'],
            ['hx-target=this', 'none'],
        ],
        'partials/settings/libraries/media-location-modal.php' => [
            ['id=media-location-form', 'innerHTML'],
        ],
        'partials/settings/libraries/mediainfo-waiting.php' => [
            ['id=mediainfo-waiting', 'outerHTML'],
            ['hx-post=/ui/tasks/launch', 'none'],
            ['id=mediainfo-waiting', 'outerHTML'],
        ],
        'partials/settings/libraries/move-path-modal.php' => [
            ['id=move-path-form', 'innerHTML'],
        ],
        'partials/settings/libraries/owed-refreshes.php' => [
            ['hx-target=#owed-refreshes', 'outerHTML'],
            ['id=owed-refreshes', 'outerHTML'],
        ],
        'partials/settings/libraries/path-metadata.php' => [
            ['id=path-metadata-changes', 'innerHTML'],
        ],
        'partials/settings/libraries/path-modal.php' => [
            ['id=path-form', 'innerHTML'],
            ['id=path-input', 'innerHTML'],
            ['id=path-metadata-summary', 'innerHTML'],
            ['id=path-title-exceptions-query', 'innerHTML'],
            ['id=path-metadata-fields', 'innerHTML'],
        ],
        'partials/settings/libraries/title-folder-exceptions-list.php' => [
            ['hx-target=#path-title-exceptions-list', 'innerHTML'],
        ],
        'partials/settings/logs/section-log-files.php' => [
            ['id=logs-file-scope', 'innerHTML'],
            ['id=logs-file-search', 'innerHTML'],
        ],
        'partials/settings/logs/section-support.php' => [
            ['id=support-export-btn', 'outerHTML'],
            ['id=support-logs-export-btn', 'outerHTML'],
        ],
        'partials/settings/logs/support-export-files.php' => [
            ['id=(php)', 'outerHTML'],
        ],
        'partials/settings/media-table/section-performance.php' => [
            ['hx-target=next .dir-status', 'innerHTML'],
        ],
        'partials/settings/metadata/plex-provider-dialog.php' => [
            ['id=plex-provider-libraries', 'innerHTML'],
        ],
        'partials/settings/metadata/plex-provider-requests.php' => [
            // The pager swaps the list in place, as the filters and Refresh do.
            ['hx-target=#plex-provider-requests-list', 'innerHTML'],
        ],
        'partials/settings/metadata/plex-provider-rows.php' => [
            ['hx-target=#plex-provider-rows', 'innerHTML'],
            ['id=plex-provider-status', 'innerHTML'],
            ['id=plex-provider-requests-list', 'innerHTML'],
        ],
        'partials/settings/scanning/section-extension-groups.php' => [
            ['id=extension-groups-settings', 'outerHTML'],
        ],
        'partials/settings/scanning/section-new-subtitles.php' => [
            ['id=new-subtitles-list-existing', 'innerHTML'],
        ],
        'partials/settings/schedules/schedule-modal.php' => [
            ['id=schedule-form', 'innerHTML'],
        ],
        'partials/settings/search-popover.php' => [
            ['id=settings-search-input', 'innerHTML'],
        ],
        'partials/settings/security/section-access-policy.php' => [
            ['hx-post=/settings/security/host-names/allow', 'none'],
            ['hx-post=/settings/security/host-names/dismiss', 'none'],
        ],
        'partials/settings/status/health.php' => [
            ['hx-target=#health', 'outerHTML'],
            // The section itself, drawn again when a webhook job of Update Webhooks ends.
            ['id=health', 'outerHTML'],
            ['hx-target=#health', 'outerHTML'],
            ['hx-target=#health', 'outerHTML'],
            ['hx-target=#health', 'outerHTML'],
        ],
        'partials/settings/status/section-storage.php' => [
            ['hx-target=#status-measure-status', 'innerHTML'],
            ['id=storage', 'outerHTML'],
        ],
        'partials/settings/status/section-updates.php' => [
            ['id=update-card', 'innerHTML'],
        ],
        'partials/settings/status/update-card.php' => [
            ['hx-target=#update-status', 'outerHTML'],
            ['hx-target=#update-status', 'outerHTML'],
        ],
        'partials/settings/tags/_pane-sort.php' => [
            // A sort header loads the whole pane sorted by its column.
            ['hx-target=#ttag-pane', 'outerHTML'],
        ],
        'partials/settings/tags/_selection-bar.php' => [
            // Set group for each group and Set group to none answer with the pane they were taken on.
            ['hx-target=#ttag-pane', 'outerHTML'],
            ['hx-target=#ttag-pane', 'outerHTML'],
            // New group in the Set group menu opens the group dialog.
            ['hx-target=#ctx-dialog-anchor', 'innerHTML'],
            // Set appearance opens a dialog for the selected tags.
            ['hx-target=#ctx-dialog-anchor', 'innerHTML'],
            // Archive, and each direction of a connection's Imported list, answer with the pane.
            ['hx-target=#ttag-pane', 'outerHTML'],
            ['hx-target=#ttag-pane', 'outerHTML'],
        ],
        'partials/settings/tags/appearance-dialog.php' => [
            ['id=ttag-appearance-form', 'outerHTML'],
        ],
        'partials/settings/tags/apps.php' => [
            // The island itself, then Sync now, the gear that opens the sync settings, the
            // mode buttons, which answer with the island, and the waiting count, which opens
            // To review in the pane.
            ['id=ttag-apps', 'outerHTML'],
            ['hx-target=#ttag-apps', 'outerHTML'],
            ['hx-target=#ctx-dialog-anchor', 'innerHTML'],
            ['hx-target=#ttag-apps', 'outerHTML'],
            ['hx-target=#ttag-pane', 'outerHTML'],
        ],
        'partials/settings/tags/definition-row.php' => [
            // A row's On switch answers with its row alone, so nothing else in the table moves.
            ['hx-target=closest tr', 'outerHTML'],
        ],
        'partials/settings/tags/group-editor.php' => [
            ['id=ttag-group-form', 'innerHTML'],
            // Back to Tag, from a group a tag editor's New Group opened, answers with that editor.
            ['hx-target=#ctx-dialog-anchor', 'innerHTML'],
            ['hx-target=#ctx-dialog-anchor', 'innerHTML'],
        ],
        'partials/settings/tags/modals.php' => [
            // Each dialog's save answers with the pane it was opened over.
            ['id=ttag-workspace-form', 'outerHTML'],
            ['id=ttag-rule-form', 'outerHTML'],
            ['id=ttag-policy-form', 'outerHTML'],
            ['id=ttag-import-form', 'outerHTML'],
            ['id=ttag-set-review-form', 'outerHTML'],
        ],
        'partials/settings/tags/nav.php' => [
            ['id=ttag-nav', 'outerHTML'],
            // New Group, beside the Groups heading, opens the group dialog.
            ['hx-target=#ctx-dialog-anchor', 'innerHTML'],
            ['id=(php)', 'outerHTML'],
        ],
        'partials/settings/tags/pane-app.php' => [
            // Import and Restore answer with the pane, and the Off card's two modes answer
            // with the cards.
            ['hx-target=#ttag-pane', 'outerHTML'],
            ['hx-target=#ttag-apps', 'outerHTML'],
            ['hx-target=#ttag-apps', 'outerHTML'],
        ],
        'partials/settings/tags/pane-definitions.php' => [
            // Starter Rules in the empty Auto Tagging view opens the starters.
            ['hx-target=#ctx-dialog-anchor', 'innerHTML'],
        ],
        'partials/settings/tags/pane-review.php' => [
            // A row's Import, Link to and Skip, then Skip all and Import all.
            ['hx-target=#ttag-pane', 'outerHTML'],
            ['hx-target=#ctx-dialog-anchor', 'innerHTML'],
            ['hx-target=#ttag-pane', 'outerHTML'],
            ['hx-target=#ttag-pane', 'outerHTML'],
            ['hx-target=#ttag-pane', 'outerHTML'],
        ],
        'partials/settings/tags/pane-tags.php' => [
            // A tag's chip opens the tag editor, and an archived tag's Restore answers with the pane.
            ['hx-target=#ctx-dialog-anchor', 'innerHTML'],
            ['hx-target=#ttag-pane', 'outerHTML'],
            // The Titles count opens its list.
            ['hx-target=#ctx-dialog-anchor', 'innerHTML'],
        ],
        'partials/settings/tags/pane-unlinked.php' => [
            // Removing a block refreshes the pane and its navigation count.
            ['hx-target=#ttag-pane', 'outerHTML'],
        ],
        'partials/settings/tags/pane.php' => [
            ['hx-target=#ttag-apps', 'outerHTML'],
            // Settings on an app's pane opens its sync settings, Starter Rules on Auto Tagging
            // opens the starters, and Edit group on a group's pane opens the group dialog.
            ['hx-target=#ctx-dialog-anchor', 'innerHTML'],
            ['hx-target=#ctx-dialog-anchor', 'innerHTML'],
            ['hx-target=#ctx-dialog-anchor', 'innerHTML'],
            // An app or review switch item loads the pane.
            ['hx-target=#ttag-pane', 'outerHTML'],
            ['id=ttag-pane', 'outerHTML'],
            // The search swaps the results alone, selected out of the pane it answers with.
            ['id=ttag-pane-search', 'outerHTML'],
            // New tag opens the tag editor.
            ['hx-target=#ctx-dialog-anchor', 'innerHTML'],
            // The pager's page size and its pages load the whole pane.
            ['hx-target=#ttag-pane', 'outerHTML'],
            ['hx-target=#ttag-pane', 'outerHTML'],
        ],
        'partials/settings/tags/review-link-dialog.php' => [
            ['hx-target=#ttag-pane', 'outerHTML'],
        ],
        'partials/settings/tags/rule-starters.php' => [
            // Add answers with the Auto Tagging pane, and closes the starters.
            ['hx-target=#ttag-pane', 'outerHTML'],
        ],
        'partials/settings/tags/sync-dialog.php' => [
            // Save answers with the app cards, the summary follows every change, and Preview
            // opens over the dialog.
            ['id=ttag-sync-form', 'outerHTML'],
            ['id=ttag-sync-summary', 'innerHTML'],
            ['hx-target=#ttag-sync-preview-layer', 'innerHTML'],
        ],
        'partials/settings/tags/sync-live.php' => [
            ['hx-target=#ttag-sync-preview-layer', 'innerHTML'],
            // Read Tags Now answers with the name preview's waiting line.
            ['hx-target=#ttag-sync-names', 'innerHTML'],
        ],
        'partials/settings/tags/sync-preview.php' => [
            // The confirm redraws the preview where it opened, the search and the list
            // filter redraw the list, and a row's new name redraws the preview.
            ['id=ttag-preview-form', 'innerHTML'],
            ['hx-target=#ttag-preview-list', 'outerHTML'],
            ['hx-target=#ttag-preview-list', 'outerHTML'],
            ['hx-target=(php)', 'innerHTML'],
        ],
        'partials/settings/tags/tag-editor-links.php' => [
            // Every link action answers with the link section of the tag editor, Keep New Name and
            // Link Another Tag on a held link included.
            ['hx-target=#ttag-editor-links', 'outerHTML'],
            ['hx-target=#ttag-editor-links', 'outerHTML'],
            ['hx-target=#ttag-editor-links', 'outerHTML'],
            ['hx-target=#ttag-editor-links', 'outerHTML'],
            ['hx-target=#ttag-editor-links', 'outerHTML'],
            ['hx-target=#ttag-editor-links', 'outerHTML'],
            ['hx-target=#ttag-editor-links', 'outerHTML'],
            ['hx-target=#ttag-editor-links', 'outerHTML'],
        ],
        'partials/settings/tags/tag-editor.php' => [
            // Save answers with nothing, which closes the dialog, or with the dialog again.
            ['id=ttag-editor-form', 'innerHTML'],
            ['hx-target=#ctx-dialog-anchor', 'innerHTML'],
            ['hx-target=#ctx-dialog-anchor', 'innerHTML'],
        ],
        'partials/settings/tags/tag-merge.php' => [
            ['hx-target=#ctx-dialog-anchor', 'innerHTML'],
            ['hx-target=#ctx-dialog-anchor', 'innerHTML'],
        ],
        'partials/settings/task-presets/import-preset-modal.php' => [
            ['id=task-preset-import-json', 'innerHTML'],
        ],
        'partials/settings/tools/section-executables.php' => [
            ['hx-target=next .dir-status', 'innerHTML'],
        ],
        'partials/settings/tools/section-tool-status.php' => [
            ['id=managed-tools-list', 'innerHTML'],
        ],
        'partials/settings/trash/section-trash-settings.php' => [
            ['hx-target=#trash-measure-status', 'innerHTML'],
        ],
        'partials/settings/trash/section-trashed-files.php' => [
            ['id=trash-table', 'innerHTML'],
        ],
        'partials/setup/automation-adds.php' => [
            // What Setup adds in one app, drawn again when a job ends while it names no trigger yet.
            ['id=(php)', 'outerHTML'],
        ],
        'partials/setup/automation-webhooks.php' => [
            // Each app's webhook result, drawn again when a job ends.
            ['id=setup-webhook-results', 'outerHTML'],
        ],
        'partials/setup/automation.php' => [
            // The address check, from the shared address and from each app's own.
            ['hx-target=[data-setup-checks]', 'innerHTML'],
            ['hx-target=[data-setup-checks]', 'innerHTML'],
        ],
        'partials/setup/connections.php' => [
            ['id=setup-apps', 'innerHTML'],
        ],
        'partials/setup/first-scan-actions.php' => [
            // The step's buttons draw themselves again when a scan starts or ends.
            ['id=setup-first-scan-actions', 'outerHTML'],
        ],
        'partials/setup/first-scan.php' => [
            ['hx-get=/setup/first-scan/estimate', 'outerHTML'],
        ],
        'partials/setup/libraries.php' => [
            // The step's list loads in place of its placeholder.
            ['id=setup-libraries-list', 'outerHTML'],
        ],
        'partials/setup/library-suggestions.php' => [
            ['hx-post=/setup/libraries/folder', 'innerHTML'],
            ['hx-target=next .setup-path__check', 'innerHTML'],
        ],
        'partials/setup/rail.php' => [
            // The rail draws itself again when a scan starts or ends.
            ['id=setup-rail', 'outerHTML'],
        ],
        'partials/setup/summary.php' => [
            // The Summary draws itself again when a scan starts or ends.
            ['id=setup-summary', 'outerHTML'],
        ],
        'partials/sidebar-scan-activity.php' => [
            ['id=sidebar-scan-activity', 'outerHTML'],
        ],
        'partials/staged-changes.php' => [
            // Compare in Full opens the compare dialog over the page.
            ['hx-target=#task-log-modal-anchor', 'innerHTML'],
        ],
        // One swap, not two: the "Stop rule 4 assigning anime" button that carried
        // the second is gone. Its action moved onto the locked token's × in the tag
        // picker, which reaches the same endpoint through htmx.ajax with the same
        // target and the same outerHTML swap. JS this source scan cannot see.
        'partials/staged-files-content.php' => [
            // Compare of a subtitle track a run wrote opens the compare dialog in the page's modal anchor.
            ['hx-target=#task-log-modal-anchor', 'innerHTML'],
            // The pager's page size and its pages reload the page's content in place.
            ['hx-target=#staged-files', 'innerHTML'],
            ['hx-target=#staged-files', 'innerHTML'],
        ],
        'partials/tags/title-strip.php' => [
            ['hx-target=(php)', 'outerHTML'],
        ],
        'partials/task-dashboard-content.php' => [
            ['id=td-active-results', 'outerHTML'],
            ['hx-target=#task-log-modal-anchor', 'innerHTML'],
            ['hx-post=(php)', 'none'],
            // The range radios carry IDs, which their labels name.
            ['id=(php)', 'outerHTML'],
            // The task kind radios carry IDs, which their labels name, and reload the whole content.
            ['id=(php)', 'outerHTML'],
            // Status radios keep their IDs when the chip row swaps to preserve keyboard focus.
            ['id=(php)', 'outerHTML'],
            ['id=td-history-search', 'outerHTML'],
            ['id=td-history-results', 'outerHTML'],
            // Retry, Retry failed files, the retry of blocked files, Read Detailed MediaInfo and Run
            // Again, Undo rename and Undo Lock post and swap nothing.
            ['hx-post=(php)', 'none'],
            ['hx-post=(php)', 'none'],
            ['hx-post=(php)', 'none'],
            ['hx-post=(php)', 'none'],
            ['hx-post=(php)', 'none'],
            ['hx-post=(php)', 'none'],
            ['hx-post=(php)', 'none'],
            ['hx-target=#task-log-modal-anchor', 'innerHTML'],
            // Show reloads the results with reviewed runs, and Show all picks the All range.
            ['hx-target=#td-history-results', 'outerHTML'],
            ['hx-target=#task-activity-content', 'outerHTML'],
            // The history pager's page size and its pages swap the results alone.
            ['hx-target=#td-history-results', 'outerHTML'],
            ['hx-target=#td-history-results', 'outerHTML'],
        ],
        'partials/task-dashboard-panel.php' => [
            ['id=task-activity-content', 'outerHTML'],
        ],
        'partials/task-live-notices.php' => [
            ['hx-target=#nfo-schedule-offer', 'outerHTML'],
        ],
        'partials/task-log-modal.php' => [
            ['hx-target=#task-log-modal-anchor', 'innerHTML'],
        ],
        'partials/task-monitor-footer.php' => [
            ['id=task-monitor-footer', 'outerHTML'],
            // Retry Failed, Retry Blocked, Retry Deferred, Read Detailed MediaInfo and Run Again, and
            // Run Again post and swap nothing.
            ['hx-post=(php)', 'none'],
            ['hx-post=(php)', 'none'],
            ['hx-post=(php)', 'none'],
            ['hx-post=(php)', 'none'],
            ['hx-post=(php)', 'none'],
            ['id=task-monitor-real-every', 'none'],
            ['id=task-monitor-real-found', 'none'],
            ['id=task-monitor-cancel-btn', 'none'],
        ],
        'partials/task-monitor-row.php' => [
            // A written file's view button and its Files menu entry open the Written File dialog above the monitor.
            ['hx-target=#task-monitor-stack-anchor', 'innerHTML'],
            ['hx-post=(php)', 'none'],
            // Compare of a subtitle track the run wrote opens the compare dialog above the monitor.
            ['hx-target=#task-monitor-stack-anchor', 'innerHTML'],
            ['hx-target=#task-monitor-stack-anchor', 'innerHTML'],
            ['hx-post=(php)', 'none'],
            ['hx-post=(php)', 'none'],
        ],
        'partials/task-monitor-series.php' => [
            // Compare Episodes opens above the monitor.
            ['hx-target=#task-monitor-stack-anchor', 'innerHTML'],
        ],
        'partials/task-monitor-undo-lock.php' => [
            ['hx-post=(php)', 'none'],
        ],
        'partials/task-monitor-undo.php' => [
            ['hx-post=(php)', 'none'],
        ],
        'partials/task-monitor-unit.php' => [
            // A failed season's or title's Retry runs the task again on every file of it.
            ['hx-post=(php)', 'none'],
        ],
        'partials/task-paths-more.php' => [
            ['hx-target=closest .td-path-extra', 'outerHTML'],
            ['hx-target=closest .td-path-extra', 'outerHTML'],
        ],
        'partials/title-edit-dialog.php' => [
            ['hx-post=(php)', 'none'],
        ],
        'partials/top-search-suggestions.php' => [
            ['hx-target=this', 'innerHTML'],
            ['hx-target=this', 'innerHTML'],
        ],
        'partials/topbar-alerts.php' => [
            ['id=topbar-alerts', 'outerHTML'],
        ],
        'partials/topbar-task-count.php' => [
            ['id=topbar-task-count', 'outerHTML'],
        ],
        'partials/track-preset-builder/_result-file.php' => [
            ['id=tpb-sample-search', 'innerHTML'],
            ['id=tpb-sample-file', 'none'],
        ],
        'partials/track-preset-builder/_sample-hits.php' => [
            ['hx-post=/partials/ctx-dialog/edit-tracks/preset-builder/form', 'none'],
        ],
        'partials/track-preset-builder/builder.php' => [
            ['id=track-preset-form', 'none'],
        ],
        'partials/trash-table.php' => [
            ['hx-post=(php)', 'none'],
        ],
    ];

    public function testEveryIslandStillCarriesTheModeItWasPinnedWith(): void
    {
        self::assertSame(self::MODES, self::actual());
    }

    /**
     * A mode built at render time cannot be pinned from the source, and would quietly
     * shrink what the list above covers. There are none; this is what keeps it that way.
     */
    public function testEveryModeIsALiteralTheTemplateCanBePinnedOn(): void
    {
        $rendered = [];
        foreach (HxSwapInventory::scan(self::VIEWS_DIR) as $row) {
            if ($row['mode'] === '(php)') {
                $rendered[] = $row['file'] . ' :: ' . $row['island'];
            }
        }

        self::assertSame(
            [],
            $rendered,
            "An hx-swap mode is decided at render time, so this file cannot hold it.\n"
            . "Give that island its own rendered-HTML assertion:\n" . implode("\n", $rendered),
        );
    }

    /**
     * htmx accepts a handful of modes and silently ignores anything else, which is how a
     * typo becomes a swap that never happens.
     */
    public function testEveryModeIsOneHtmxUnderstands(): void
    {
        $known   = ['innerHTML', 'outerHTML', 'beforebegin', 'afterbegin', 'beforeend', 'afterend', 'delete', 'none'];
        $unknown = [];

        foreach (HxSwapInventory::scan(self::VIEWS_DIR) as $row) {
            // A mode may carry modifiers. `innerHTML swap:200ms`. And only the first word
            // is the mode itself.
            $mode = strtok($row['mode'], ' ');
            if ($mode !== false && !in_array($mode, $known, true)) {
                $unknown[] = $row['file'] . ' :: ' . $row['island'] . ' => ' . $row['mode'];
            }
        }

        self::assertSame([], $unknown, "hx-swap mode htmx does not know:\n" . implode("\n", $unknown));
    }

    /** @return array<string, list<array{0: string, 1: string}>> */
    private static function actual(): array
    {
        $byFile = [];
        foreach (HxSwapInventory::scan(self::VIEWS_DIR) as $row) {
            $byFile[$row['file']][] = [$row['island'], $row['mode']];
        }
        ksort($byFile);

        return $byFile;
    }
}
