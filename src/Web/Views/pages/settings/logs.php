<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Core\Logging\LogFileScope;
use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Config\SettingsPage;
use App\Web\Presenters\LogThresholdOptions;
use App\Web\Presenters\SettingsPageBaseline;
use App\Web\Presenters\ViewEscape;

/**
 * The Logs settings page: the logging controls, the file inventory grouped by what
 * wrote each file, and the live tail viewer in a modal.
 *
 * It is on the settings shell (docs/SETTINGS_UI.md): one page form, a header
 * with Reset and Save, three sections listed in `$shellSections` and a rail built from
 * that list. Each section is a partial under `partials/settings/logs/`, and the keys
 * the settings section renders are declared on `SettingsPage::Logs`. The viewer modal
 * sits after the page grid, because a dialog is not a grid item, and it renders only
 * while there is a live log to tail.
 *
 * Both toolbar option lists are built by {@see \App\Web\Presenters\LogViewerToolbar}
 * rather than here, because the viewer re-reads them from /ui/logs/state while it is
 * open and a list the page computed privately could not be refreshed the same way it was
 * first rendered.
 *
 * Expected variables injected by the controller:
 *
 * @var bool $logDirConfigured
 * @var string $logDir
 * @var string $supportExportDir Where a support export is written, or '' when unknown.
 * @var list<array{name: string, button: string, size_bytes: int}> $supportDatabaseFiles The files of the newest support export.
 * @var list<array{name: string, button: string, size_bytes: int}> $supportLogFiles The archive of the newest support log export.
 * @var bool $currentPasswordNeeded Whether downloading a support export asks for the current password.
 * @var list<array{value: string, label: string}> $fileOptions
 * @var list<array{value: string, label: string, disabled: bool, title: string}> $levelOptions
 * @var string $defaultFile
 * @var string $defaultLevel
 * @var list<array{name: string, isArchive: bool, isCompressed: bool, sizeLabel: string, mtime: int, origin?: string}> $fileRows
 * @var array{
 *     fileRows: list<array{name: string, isArchive: bool, isCompressed: bool, sizeLabel: string, mtime: int, origin?: string}>,
 *     page: int,
 *     perPage: int,
 *     total: int,
 *     totalPages: int,
 *     rangeStart: int,
 *     rangeEnd: int
 * }|null $fileInventory
 * @var int $logFileCount Every file in the directory, before the scope filter.
 * @var string $fileScope The scope filter's value, a LogFileScope case.
 * @var list<array{value: string, label: string}> $fileScopeOptions
 * @var string $fileSearch The name search, empty for every file in the scope.
 * @var array<string, string> $values Stored values, keyed by setting.
 * @var array<string, array{type: string, category: string, default: string, min?: int, max?: int}> $defaults
 * @var bool $showAdvancedSettings Stored state of the Show Advanced switch.
 */

$values = $values ?? [];
$defaults = $defaults ?? [];
$csrfToken = Cast::toString($_SESSION['_csrf_token'] ?? '');
$csrfEsc = ViewEscape::escape($csrfToken);

$val = static fn(string $k) => $values[$k] ?? null;
$def = static fn(string $k) => $defaults[$k]['default'] ?? '';
$bound = static fn(string $k, string $which, string $absent = ''): int|string => isset($defaults[$k][$which])
        ? (int) $defaults[$k][$which]
        : ViewEscape::escape($absent);

// $showHostPath, because the log directory is on the machine running the app.
require __DIR__ . '/../../partials/_path-display.php';
/** @var callable(string): string $showHostPath */

$logDirConfigured = Cast::toBool($logDirConfigured ?? false);
$logDir = Cast::toString($logDir ?? '');
$supportExportDir = Cast::toString($supportExportDir ?? '');
/** @var list<array{value: string, label: string}> $fileOptions */
$fileOptions = $fileOptions ?? [];
/** @var list<array{value: string, label: string, disabled: bool, title: string}> $levelOptions */
$levelOptions = $levelOptions ?? [];
$defaultFile = Cast::toString($defaultFile ?? '');
$defaultLevel = Cast::toString($defaultLevel ?? 'DEBUG');
/** @var list<array{name: string, isArchive: bool, isCompressed: bool, sizeLabel: string, mtime: int, origin?: string}> $fileRows */
$fileRows = $fileRows ?? [];
/** @var array{fileRows: list<array{name: string, isArchive: bool, isCompressed: bool, sizeLabel: string, mtime: int, origin?: string}>, page: int, perPage: int, total: int, totalPages: int, rangeStart: int, rangeEnd: int}|null $fileInventory */
if (!isset($fileInventory) || !is_array($fileInventory)) {
    $fileInventory = [
            'fileRows' => $fileRows,
            'page' => 1,
            'perPage' => SettingsRegistry::LOG_FILES_PAGE_SIZE,
            'total' => count($fileRows),
            'totalPages' => 1,
            'rangeStart' => $fileRows === [] ? 0 : 1,
            'rangeEnd' => count($fileRows),
    ];
}
$logFileTotal = Cast::toInt($logFileCount ?? $fileInventory['total']);
$fileScope = Cast::toString($fileScope ?? LogFileScope::Live->value);
$fileSearch = Cast::toString($fileSearch ?? '');
/** @var list<array{value: string, label: string}> $fileScopeOptions */
$fileScopeOptions = $fileScopeOptions ?? LogFileScope::options();
$viewerAvailable = $logDirConfigured && $fileOptions !== [];

$logLevelOptions = [];
foreach (LogThresholdOptions::forSelect() as $option) {
    $logLevelOptions[] = ['value' => $option['value'], 'label' => $option['label']];
}
$shownLogDir = $logDirConfigured && $logDir !== '' ? $showHostPath($logDir) : 'Not configured';

require __DIR__ . '/../../partials/settings/_advanced.php';
/** @var callable(string ...): string $adv */
/** @var callable(SettingsPage, bool): string $advancedToggle */
$showAdvancedSettings = (bool) ($showAdvancedSettings ?? false);

$shellSections = [
        'log-settings' => ['title' => 'Log Settings', 'icon' => Icon::Options, 'description' => 'Which messages are logged, when a log file is archived and how long archives are kept, and the log folder that config.json names.'],
        'log-files' => ['title' => 'Log Files', 'icon' => Icon::FolderOpen, 'description' => 'Every log in the folder, grouped by what wrote it.'],
        'support' => ['title' => 'Support', 'icon' => 'fa-life-ring', 'description' => 'What to send when someone asks for a copy of your database or your logs.'],
];
require __DIR__ . '/../../partials/settings/_shell.php';
/** @var callable(string, string=): string $sectionHead */
/** @var callable(string=): string $shellRail */

$baseline = SettingsPageBaseline::build(SettingsPage::Logs->keys(), $values);
$pageDefaultsJson = ViewEscape::jsonAttribute($baseline['defaults']);
?>
<div class="settings-page"<?= $showAdvancedSettings ? '' : ' data-hide-advanced' ?>>
    <form id="settings-logs-form" class="js-settings-form"
          hx-post="/settings/logs/save" hx-target="#settings-save-status" hx-swap="innerHTML"
          data-defaults="<?= $pageDefaultsJson ?>"
          data-settings-form-post="changed" method="post">
        <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">

        <header class="settings-action-bar" data-page-head>
            <div class="settings-header-text">
                <h1 class="settings-action-bar-title">Logs</h1>
                <p class="settings-header-sub">What the log files hold, and what to send for support.</p>
            </div>
            <div class="settings-action-bar-actions">
                <?= $advancedToggle(SettingsPage::Logs, $showAdvancedSettings) ?>
                <button id="settings-reset-btn" type="button" class="btn btn--ghost"
                        data-action-enter="settings.preview-defaults" data-action-leave="settings.restore-defaults"
                        data-action="settings.commit-defaults"<?= $baseline['allAtDefaults'] ? ' disabled' : '' ?>>
                    <i class="<?= Icon::Reset->classes() ?>" aria-hidden="true"></i> Reset Defaults
                </button>
                <button id="settings-save-btn" type="submit" class="btn btn--primary" disabled>
                    <i class="<?= Icon::Save->classes() ?>" aria-hidden="true"></i> Save
                </button>
                <span id="settings-save-status" class="settings-save-status" role="status" aria-live="polite"></span>
            </div>
        </header>

        <div class="settings-page-main">
            <?php include __DIR__ . '/../../partials/settings/logs/section-log-settings.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/logs/section-log-files.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/logs/section-support.php'; ?>
        </div>

        <?= $shellRail() ?>
    </form>
</div>
<?php if ($viewerAvailable): ?>
    <?php include __DIR__ . '/../../partials/settings/logs/viewer-modal.php'; ?>
<?php endif; ?>
<?php include __DIR__ . '/../../partials/settings/logs/support-download-modal.php'; ?>
