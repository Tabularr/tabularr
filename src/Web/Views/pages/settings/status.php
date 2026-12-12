<?php
declare(strict_types=1);

use App\Core\AppVersion;
use App\Core\Utils\Cast;
use App\Core\Utils\ListWords;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\ViewEscape;

/**
 * The Status settings page, read-only.
 *
 * The "about this instance" page: what needs attention, how much space the app's
 * directories take, what it runs on and what is installed, in that order, because it is
 * the page the topbar badge links to and a reader who followed a warning here should not
 * scroll past version numbers to find out what is wrong.
 *
 * It is on the settings shell as a wide page (docs/SETTINGS_UI.md): a header
 * with a Refresh link, the health island the controller rendered, the storage section,
 * then Version over Runtime beside Updates across the whole width, with no rail and no page
 * form, because nothing here is a setting. The section list is
 * `partials/settings/status/_sections.php`, which the page and the health island share.
 *
 * Variables injected by SettingsStatusController:
 * @param string $appVersion           e.g. "v0.1.0-beta"
 * @param string $appChannel           e.g. "beta" | "stable"
 * @param string $appBuild             commit count stamped at packaging, "" in a checkout
 * @param string $appCommit            commit hash stamped at packaging, "" in a checkout
 * @param bool   $appWithoutProviderKeys a package built without the TMDB and TheTVDB keys
 * @param int    $dbSchemaVersion      live DB PRAGMA user_version
 * @param int    $expectedSchemaVersion SchemaMigrator::SCHEMA_VERSION (this build)
 * @param int    $configSchemaVersion  ConfigJsonStore::SCHEMA_VERSION
 * @param string $phpVersion           PHP_VERSION
 * @param string $phpSapi              PHP_SAPI ("frankenphp" | "cli-server" | …)
 * @param string $sqliteVersion        SQLite library version string
 * @param string $os                   OS name + release + arch
 * @param string $osName               OS name alone, for the subtitle
 * @param string $dataRoot             the resolved data root
 * @param string $dbPath               main database file path
 * @param string $dbSizeLabel          human-formatted database size
 * @param string $backupDir            effective backup directory
 * @param string $latestBackupName     newest restorable backup name ("" = none)
 * @param string $latestBackupAt       its created_at ("" = none)
 * @param array{measured_at: int, directories: list<array{label: string, path: string, sizeLabel: string, filesLabel: string, share: int}>}|null $directorySizes
 *     Last stored measurement from the Clean Up Tabularr Data task, or from Measure Now, with sizes
 *     already formatted by the controller. `filesLabel` is the whole phrase, "170 files"
 *     or "1 file", and `share` is the size as a percentage of the largest directory.
 *     Null when neither has ever run, and when the stored measurement does not read.
 * @param bool   $directorySizesUnread True when the stored measurement is there but does not read.
 * @param string $healthSectionHtml    pre-rendered partials/settings/status/health.php
 * @param string $updateCardHtml       pre-rendered partials/settings/status/update-card.php
 *
 * @internal \App\Core\Utils\DateFormatter|null $dateFormatter is a template global.
 */

// $showHostPath, because the database file, the data root and the backup directory live
// on the machine running the app, so they are separator-normalized and never
// mount-translated.
require __DIR__ . '/../../partials/_path-display.php';
/** @var callable(string): string $showHostPath */

$dateFormatter = $dateFormatter ?? null;
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */

$appVersion = Cast::toString($appVersion ?? '');
// An empty channel means the pre-release suffix was dropped, which is stable.
$appChannel = Cast::toString($appChannel ?? '');
$appChannel = $appChannel === '' ? 'stable' : $appChannel;
// Already resolved by the controller through AppVersion::build() and commit(), the
// single authority for both spellings, so this page, the startup banner,
// /api/v1/system/status and `run.php --version` cannot drift into four words for one state.
// Cast only guards against the template being rendered without the variables.
$appBuild = Cast::toString($appBuild ?? '', AppVersion::UNSTAMPED);
$appCommit = Cast::toString($appCommit ?? '', AppVersion::UNSTAMPED);
$dbSchemaVersion = Cast::toInt($dbSchemaVersion ?? 0);
$expectedSchemaVersion = Cast::toInt($expectedSchemaVersion ?? 0);
$configSchemaVersion = Cast::toInt($configSchemaVersion ?? 0);
$phpVersion = Cast::toString($phpVersion ?? '');
$phpSapi = Cast::toString($phpSapi ?? '');
$sqliteVersion = Cast::toString($sqliteVersion ?? '');
$os = Cast::toString($os ?? '');
$osName = Cast::toString($osName ?? '');
$dataRoot = Cast::toString($dataRoot ?? '');
$dbPath = Cast::toString($dbPath ?? '');
$dbSizeLabel = Cast::toString($dbSizeLabel ?? '');
$backupDir = Cast::toString($backupDir ?? '');
$latestBackupName = Cast::toString($latestBackupName ?? '');
$latestBackupAt = Cast::toString($latestBackupAt ?? '');
/** @var array{measured_at: int, directories: list<array{label: string, path: string, sizeLabel: string, filesLabel: string, share: int}>}|null $directorySizes */
$directorySizes = $directorySizes ?? null;
$directorySizesUnread = ($directorySizesUnread ?? false) === true;

// The subtitle is the facts that never change while the page is open, so it can stay
// static while the health island re-renders. The attention count lives in that island.
$subtitleParts = array_values(array_filter([
    $appVersion,
    $phpVersion !== '' ? 'PHP ' . $phpVersion : '',
    $sqliteVersion !== '' ? 'SQLite ' . $sqliteVersion : '',
    $osName !== '' ? $osName : $os,
], static fn(string $part): bool => $part !== ''));
$subtitle = $subtitleParts === []
    ? 'What needs attention, how much space Tabularr uses, and what it runs on.'
    : ListWords::joined($subtitleParts);

require __DIR__ . '/../../partials/settings/status/_sections.php';
/** @var callable(string, string=): string $sectionHead */
?>
<div class="settings-page settings-page--wide">
    <header class="settings-action-bar" data-page-head>
        <div class="settings-header-text">
            <h1 class="settings-action-bar-title">Status</h1>
            <p class="settings-header-sub" data-visual-nondeterministic="text"><?= ViewEscape::escape($subtitle) ?></p>
        </div>
        <div class="settings-action-bar-actions">
            <a class="btn btn--ghost" href="<?= ViewEscape::escape(AppLink::url(SettingsDestination::Status)) ?>">
                <i class="fa-solid fa-rotate" aria-hidden="true"></i> Refresh
            </a>
        </div>
    </header>

    <div class="settings-page-main">
        <?php
        // Health first. Pre-rendered by the controller so the dismiss and the
        // clear-startup-errors actions can swap the same markup back in on their own.
        ?>
        <?= Cast::toString($healthSectionHtml ?? '') ?>

        <?php include __DIR__ . '/../../partials/settings/status/section-storage.php'; ?>

        <div class="status-two-up">
            <div class="status-column">
                <?php include __DIR__ . '/../../partials/settings/status/section-version.php'; ?>
                <?php include __DIR__ . '/../../partials/settings/status/section-runtime.php'; ?>
            </div>
            <?php include __DIR__ . '/../../partials/settings/status/section-updates.php'; ?>
        </div>
    </div>
</div>
