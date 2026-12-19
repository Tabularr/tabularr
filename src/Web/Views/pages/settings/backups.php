<?php
declare(strict_types=1);

use App\Backup\SetAsideFile;
use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Config\SettingsPage;
use App\Web\Presenters\SettingsPageBaseline;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

/**
 * The Backups settings page: where backups are written and how many are kept, the
 * recurring schedule, the history with create and restore, the library lists, and the two
 * ways a copy leaves this machine.
 *
 * It is on the settings shell (docs/SETTINGS_UI.md): one page form, a header
 * with Reset and Save, six sections listed in `$shellSections`, and a seventh for the files
 * Tabularr set aside while there are any, and a rail built from that list. Each section is a partial under `partials/settings/backups/`, and the keys
 * they render are declared on `SettingsPage::Backups`. The schedule card and the two
 * tables load over HTMX into their own flush cards. The dialogs of the page, the schedule
 * editor, the bundle export and import, the library list export, the two of Watch History, and the restore report,
 * sit after the page grid because a dialog is not a grid item.
 *
 * Expected variables injected by the controller:
 *
 * @var array<string, string> $values Stored values, keyed by setting.
 * @var array<string, array{type: string, category: string, default: string, min?: int, max?: int}> $defaults
 * @var string $backupDirDefault Where a blank backup directory resolves to on this install.
 * @var string $supportExportDir Where a support export is written, or '' when unknown.
 * @var bool $currentPasswordNeeded Whether an encrypted export or import, or a backup download, asks for the current password.
 * @var string $libraryListDirDefault Where a blank Library List Folder resolves to on this install.
 * @var string $libraryListDir Where library lists are written on this install.
 * @var string $libraryListWarning The saved Library List Folder's refusal or same-disk warning, or ''.
 * @var string $libraryListToday Today as `Y-m-d` in the configured time zone.
 * @var string $libraryListEarliest The first scan's day as `Y-m-d`, or ''.
 * @var int $minimumInterval The shortest cadence the schedule editor may save, in minutes.
 * @var bool $showAdvancedSettings Stored state of the Show Advanced switch.
 * @var string $restoreReportHtml The Restore Complete dialog of a restore that waits to be
 *      reported, or '' when there is none. It comes with the page, so it opens as the page loads.
 * @var list<\App\Backup\SetAsideFile> $setAsideFiles The files Tabularr set aside, which have a
 *      section of their own only while there are any.
 */

$values = $values ?? [];
$defaults = $defaults ?? [];
$backupDirDefault = Cast::toString($backupDirDefault ?? '');
$supportExportDir = Cast::toString($supportExportDir ?? '');
$libraryListDirDefault = Cast::toString($libraryListDirDefault ?? '');
$libraryListDir = Cast::toString($libraryListDir ?? '');
$libraryListWarning = Cast::toString($libraryListWarning ?? '');
$restoreReportHtml = Cast::toString($restoreReportHtml ?? '');
$setAsideFiles = array_values(array_filter(is_array($setAsideFiles ?? null) ? $setAsideFiles : [], static fn(mixed $file): bool => $file instanceof SetAsideFile));
// The raw token keeps its name and the escaped one says so, because the two dialog
// partials at the foot of the page escape it themselves.
$csrfToken = Cast::toString($_SESSION['_csrf_token'] ?? '');
$csrfEsc = ViewEscape::escape($csrfToken);

$val = static fn(string $k) => $values[$k] ?? null;
$def = static fn(string $k) => $defaults[$k]['default'] ?? '';
$bound = static fn(string $k, string $which, string $absent = ''): int|string => isset($defaults[$k][$which])
        ? (int) $defaults[$k][$which]
        : ViewEscape::escape($absent);
$isBool = static fn(mixed $raw): bool => in_array(strtolower(trim(Cast::toString($raw))), ['1', 'true', 'yes', 'on'], true);

// A switch says its own state, so it draws no caption beside it.
$toggle = static function (string $name, bool $checked): string {
    return ToggleSwitch::setting($name, $checked);
};

require __DIR__ . '/../../partials/settings/_advanced.php';
/** @var callable(string ...): string $adv */
/** @var callable(SettingsPage, bool): string $advancedToggle */
$showAdvancedSettings = (bool) ($showAdvancedSettings ?? false);

$shellSections = [
        'backup-settings' => ['title' => 'Backup Settings', 'icon' => Icon::Archive->glyph(), 'description' => 'Where backups go and how many are kept.'],
        'schedule' => ['title' => 'Schedule', 'icon' => 'fa-calendar-days', 'description' => 'Recurring backups use the retention count above.'],
        'history' => ['title' => 'Backup History', 'icon' => Icon::FileHistory, 'description' => 'A backup holds the library database and config.json, with every API key, notification address, and the sign-in account, so keep it as private as the database itself. A backup leaves out event history, task logs, and media files.'],
        ...($setAsideFiles === [] ? [] : ['set-aside' => ['title' => 'Set-Aside Files', 'icon' => Icon::Archive->glyph(), 'description' => 'Files Tabularr moved out of the way rather than deleted, such as the databases of a newer version after going back to an older one. Delete each once Tabularr works without it.']]),
        'library-lists' => ['title' => 'Library Lists', 'icon' => Icon::LibraryLists->glyph(), 'description' => 'Every title and file with its IDs, to add them to Radarr, Sonarr, and Lidarr again after losing the files.'],
        'watch-history' => ['title' => 'Watch History', 'icon' => Icon::History->glyph(), 'description' => 'What each person has watched on your media servers, saved to a file only Tabularr can read. These saves are not part of a backup.'],
        'sharing' => ['title' => 'Settings Transfer', 'icon' => 'fa-share-nodes', 'description' => 'Moves your settings to another installation.'],
];
require __DIR__ . '/../../partials/settings/_shell.php';
/** @var callable(string, string=): string $sectionHead */
/** @var callable(string=): string $shellRail */

$baseline = SettingsPageBaseline::build(SettingsPage::Backups->keys(), $values);
$pageDefaultsJson = ViewEscape::jsonAttribute($baseline['defaults']);
?>
    <div class="settings-page"<?= $showAdvancedSettings ? '' : ' data-hide-advanced' ?>>
        <form id="settings-backups-form" class="js-settings-form"
              hx-post="/settings/backups/save" hx-target="#settings-save-status" hx-swap="innerHTML"
              data-defaults="<?= $pageDefaultsJson ?>"
              data-settings-form-post="changed" method="post">
            <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">

            <header class="settings-action-bar" data-page-head>
                <div class="settings-header-text">
                    <h1 class="settings-action-bar-title">Backups</h1>
                    <p class="settings-header-sub">Where backups are written and restored.</p>
                </div>
                <div class="settings-action-bar-actions">
                    <?= $advancedToggle(SettingsPage::Backups, $showAdvancedSettings) ?>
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
                <?php include __DIR__ . '/../../partials/settings/backups/section-backup-settings.php'; ?>
                <?php include __DIR__ . '/../../partials/settings/backups/section-schedule.php'; ?>
                <?php include __DIR__ . '/../../partials/settings/backups/section-history.php'; ?>
                <?php include __DIR__ . '/../../partials/settings/backups/section-set-aside.php'; ?>
                <?php include __DIR__ . '/../../partials/settings/backups/section-library-lists.php'; ?>
                <?php include __DIR__ . '/../../partials/settings/backups/section-watch-history.php'; ?>
                <?php include __DIR__ . '/../../partials/settings/backups/section-sharing.php'; ?>
            </div>

            <?= $shellRail() ?>
        </form>
    </div>
    <div id="restore-report-slot"><?= $restoreReportHtml ?></div>
<?php
$formAction = '/settings/schedules/backup-card-save';
$formTarget = '#backup-schedule-card';
include __DIR__ . '/../../partials/settings/schedules/schedule-modal.php';
include __DIR__ . '/../../partials/settings-bundle-modals.php';
include __DIR__ . '/../../partials/settings/backups/library-list-export-modal.php';
include __DIR__ . '/../../partials/settings/backups/backup-download-modal.php';
include __DIR__ . '/../../partials/settings/backups/watch-history-modals.php';
