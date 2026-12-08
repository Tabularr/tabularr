<?php
declare(strict_types=1);

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\Cast;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Confirm\ConfirmLines;
use App\Web\Confirm\RemovedLibraryData;
use App\Web\Confirm\ScannedData;
use App\Web\Help\HelpSubject;
use App\Web\Help\HelpTip;
use App\Web\Help\HelpTopics;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\ViewEscape;

/**
 * The Libraries settings page: where the app looks for media and what each library is
 * bound to, as a master and detail.
 *
 * It is on the settings shell as a wide page (docs/SETTINGS_UI.md): a header
 * with the Scanning Settings link, then the master list and
 * the detail of the chosen library across the whole width, with no rail and no page
 * form. The master and detail is `partials/settings/libraries/master-detail.php`, which
 * every library and path endpoint answers with again, and the two dialogs are the
 * partials beside it.
 *
 * Expected variables injected by the controller:
 *
 * @var array<int, array<string, mixed>> $libraries Every library with its paths.
 * @var array<int, array<string, mixed>> $connections The usable connections a path may bind to.
 * @var array<int, array<string, mixed>> $all_connections Every connection, for labeling a stored binding.
 * @var list<string> $enabled_provider_services The metadata sources with a usable connection.
 * @var array<string, array<string, mixed>|null> $library_stats Cached statistics by library config key.
 * @var array<string, string> $connection_names Connection config key to display name.
 * @var array<string, string> $connection_types Connection config key to its lowercase type.
 * @var bool $inotify_supported
 * @var string $inotify_unsupported_reason
 * @var array<string, string> $unwritable_paths What the last write test of a library path said
 *      when it failed, for the warning beside the path in the partial.
 * @var list<array<string, mixed>> $owed_refresh_groups The owed refreshes, grouped for the callout.
 * @var bool $new_path_reads_nfo Whether a path added in the dialog starts reading its NFO files.
 * @var bool $mediainfo_waiting_shown Whether library scans leave MediaInfo out, so the callout
 *      that counts the files waiting for it loads after the page paints.
 * @var HelpTipCallout|null $helpTipCallout Template global.
 */

$libraries = is_array($libraries ?? null) ? $libraries : [];
$connections = is_array($connections ?? null) ? $connections : [];
$all_connections = is_array($all_connections ?? null) ? $all_connections : [];
$inotifySupported = (bool) ($inotify_supported ?? false);
$inotifyUnsupportedReason = Cast::toString($inotify_unsupported_reason ?? '');
// A render with no template global, such as a view test, knows of no dismissal.
$helpTipCallout = ($helpTipCallout ?? null) instanceof HelpTipCallout ? $helpTipCallout : new HelpTipCallout(static fn(): array => [], HelpTopics::none());

// Change Location for All Libraries suggests the deepest folder every library path shares.
$libraryPathStrings = [];
foreach ($libraries as $library) {
    foreach (is_array($library['paths'] ?? null) ? $library['paths'] : [] as $libraryPath) {
        $libraryPathStrings[] = Cast::toString(is_array($libraryPath) ? ($libraryPath['path'] ?? '') : '');
    }
}
$mediaLocationSuggestion = MediaLocationMove::sharedFolder(array_values(array_filter($libraryPathStrings, static fn(string $path): bool => $path !== '')));
?>
<div class="settings-page settings-page--wide">
    <header class="settings-action-bar" data-page-head>
        <div class="settings-header-text">
            <h1 class="settings-action-bar-title">Libraries</h1>
            <p class="settings-header-sub">Where Tabularr looks for media, and which connections each library uses.</p>
        </div>
        <div class="settings-action-bar-actions">
            <a class="btn btn--ghost" href="<?= ViewEscape::escape(AppLink::url(SettingsDestination::Scanning)) ?>"><i class="<?= Icon::Search->classes() ?>" aria-hidden="true"></i> Scanning Settings</a>
        </div>
    </header>

    <div class="settings-page-main">
        <?php include __DIR__ . '/../../partials/first-scan-notice.php'; ?>
        <?php include __DIR__ . '/../../partials/settings/libraries/owed-refreshes.php'; ?>
        <?php if ($mediainfo_waiting_shown ?? false): ?>
            <?php $mediainfo_waiting = null; include __DIR__ . '/../../partials/settings/libraries/mediainfo-waiting.php'; ?>
        <?php endif; ?>
        <?= $helpTipCallout->tipHtml(
            HelpTip::LibraryScanKinds,
            HelpSubject::ScanKinds->topic(),
            'Which scan to run',
            '',
            [
                'Scan' => 'reads the files added, renamed, or removed on disk, and fills in only those titles. Run it after adding files by hand.',
                'Scan & Update' => 'does the same, then asks every media manager and media server about every title again. Run it when titles show data your apps have since changed.',
                'Deep Scan & Update' => 'checks everything Tabularr holds against every source again, except MediaInfo, and corrects only what is out of date. Run it when anything still looks out of date after Scan & Update.',
            ],
        ) ?>
        <?php // data-live-morph patches every answer that draws the list again, so a save or a delete
        // changes only what it changed, and the open library, the focus, and a selection stay.?>
        <div id="library-list" class="library-list settings-master-frame" data-live-morph>
            <?php include __DIR__ . '/../../partials/settings/libraries/master-detail.php'; ?>
        </div>

        <?php // The Work Folders section, which WorkFolderController renders and Remove reads again once its purge ends.?>
        <div hx-get="/settings/libraries/work-folders" hx-trigger="load" hx-swap="outerHTML"></div>
    </div>
</div>

<?php include __DIR__ . '/../../partials/settings/libraries/library-modal.php'; ?>
<?php include __DIR__ . '/../../partials/settings/libraries/move-path-modal.php'; ?>
<?php include __DIR__ . '/../../partials/settings/libraries/path-modal.php'; ?>
<?php include __DIR__ . '/../../partials/settings/libraries/media-location-modal.php'; ?>

<?php
// Each connection carries what its descriptor says about the path dialog: the media type a
// media manager's library holds, and whether it is a media server a path can list.
foreach ($connections as &$connection) {
    $descriptor = ConnectionTypes::find(strtolower(Cast::toString($connection['type'] ?? '')));
    $connection['expected_media_type'] = $descriptor?->libraryKind?->value;
    $connection['media_server'] = $descriptor?->role === ConnectionRole::MediaServer;
}
unset($connection);
foreach ($all_connections as &$storedConnection) {
    $descriptor = ConnectionTypes::find(strtolower(Cast::toString($storedConnection['type'] ?? '')));
    $storedConnection['expected_media_type'] = $descriptor?->libraryKind?->value;
    $storedConnection['media_server'] = $descriptor?->role === ConnectionRole::MediaServer;
}
unset($storedConnection);
?>
<script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" id="confirm-lines"><?= ViewEscape::jsonElement([
    'purge' => ConfirmLines::of(ScannedData::cases()),
    'remove' => ConfirmLines::of(RemovedLibraryData::cases()),
]) ?></script>
<script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>">
    window.__settingsBootstrap = {
        libraries: <?= ViewEscape::jsonScript($libraries); ?>,
        connections: <?= ViewEscape::jsonScript($connections); ?>,
        allConnections: <?= ViewEscape::jsonScript($all_connections); ?>,
        enabledProviders: <?= ViewEscape::jsonScript($enabled_provider_services ?? []); ?>,
    };
</script>
