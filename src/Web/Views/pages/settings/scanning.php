<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Config\SettingsPage;
use App\Web\Help\HelpSubject;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsPageBaseline;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

/**
 * The Scanning settings page: what a library scan indexes and enriches, the extension
 * groups those rules name, whether a new library path reads its NFO files, whether Tabularr may
 * write NFO files, which subtitles wait on the New Subtitles page, and how the watcher, the media server updates and the safety guard behave.
 *
 * It is on the settings shell (docs/SETTINGS_UI.md): one page form, a header
 * with Reset and Save, ten sections listed in `$shellSections` and a rail built from
 * that list. Each section is a partial under `partials/settings/scanning/`, and the keys
 * they render are declared on `SettingsPage::Scanning`. The Extension Groups section is
 * loaded over HTMX and saves itself, so it sits outside the page form's baseline.
 *
 * Expected variables injected by the controller:
 *
 * @var array<string, string> $values Stored values, keyed by setting.
 * @var array<string, array{type: string, category: string, default: string, min?: int, max?: int}> $defaults
 * @var array<string, array{isAuto: bool, resolved: ?\App\Config\Automatic\AutomaticValue, manualValue: string}> $automatic
 *      The automatic-capable keys of the page, resolved for this machine.
 * @var bool $showAdvancedSettings Stored state of the Show Advanced switch.
 * @var list<array{id: int, name: string}> $newSubtitleLibraries The libraries List Existing Subtitles offers.
 * @var list<\App\Web\ValueCatalogs\CatalogEntry> $newSubtitleLanguages The languages Languages to List offers.
 */

$values = $values ?? [];
$defaults = $defaults ?? [];
$automatic = is_array($automatic ?? null) ? $automatic : [];
$csrf = Cast::toString($_SESSION['_csrf_token'] ?? '');
$csrfEsc = ViewEscape::escape($csrf);

$val = static fn(string $k) => $values[$k] ?? null;
$def = static fn(string $k) => $defaults[$k]['default'] ?? '';
$bound = static fn(string $k, string $which, string $absent = ''): int|string
    => isset($defaults[$k][$which])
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
    'indexing'                  => ['title' => 'Indexing Scope', 'icon' => Icon::Search->glyph(), 'description' => 'Which files enter the library.'],
    'enrichment'                => ['title' => 'MediaInfo and Matching', 'icon' => Icon::AutomaticRule->glyph(), 'description' => 'Which indexed files MediaInfo reads and Tabularr matches to your media managers and media servers, and when a file gets its ' . OptionName::html('Detailed MediaInfo') . '.'],
    'extension-groups'          => ['title' => 'Extension Groups', 'icon' => Icon::Workspace->glyph(), 'description' => 'Named extension lists, written as @name in the fields above. A built-in group can be overridden.', 'help' => HelpSubject::ExtensionGroups->topic()],
    'new-paths'                 => ['title' => 'New Library Paths', 'icon' => Icon::NfoFiles, 'description' => 'What a scan reads in each library path you add from now on. A path keeps its own setting once it is added, and the ' . OptionName::html('Libraries') . ' page shows it.'],
    'nfo-writing'               => ['title' => 'NFO Files', 'icon' => Icon::NfoFiles, 'description' => 'Whether Tabularr may change NFO files, or only read them.'],
    'new-subtitles'             => ['title' => 'New Subtitles', 'icon' => Icon::EditSubtitles->glyph(), 'description' => 'Which subtitles wait on the ' . OptionName::html('New Subtitles') . ' page for a check of their sync with their videos.'],
    'watcher'                   => ['title' => 'Filesystem Watcher', 'icon' => Icon::Preview, 'description' => 'How a watched folder turns changes into scans.', 'tag' => 'Advanced', 'advanced' => true],
    'media-servers'             => ['title' => 'Media Server Rescans', 'icon' => Icon::MediaServerRescans->glyph(), 'description' => 'How far apart Tabularr sends its requests that ask a media server to scan.', 'tag' => 'Advanced', 'advanced' => true],
    'safety'                    => ['title' => 'Safety', 'icon' => Icon::Security->glyph(), 'description' => 'What stops a scan that would remove too much.', 'tag' => 'Advanced', 'advanced' => true, 'help' => HelpSubject::ScanSafety->topic()],
    'performance'               => ['title' => 'Performance', 'icon' => Icon::Performance->glyph(), 'description' => 'Whether a scan reads MediaInfo, how many files it reads at once, and how the phases of a scan overlap.', 'tag' => 'Advanced', 'advanced' => true],
];
require __DIR__ . '/../../partials/settings/_shell.php';
/** @var callable(string, string=): string $sectionHead */
/** @var callable(string=): string $shellRail */

$baseline = SettingsPageBaseline::build(SettingsPage::Scanning->keys(), $values);
$pageDefaultsJson = ViewEscape::jsonAttribute($baseline['defaults']);
?>
<div class="settings-page"<?= $showAdvancedSettings ? '' : ' data-hide-advanced' ?>>
    <form id="settings-scanning-form" class="js-settings-form"
          hx-post="/settings/scanning/save" hx-target="#settings-save-status" hx-swap="innerHTML"
          data-defaults="<?= $pageDefaultsJson ?>"
          data-settings-form-post="changed" method="post">
        <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">

        <header class="settings-action-bar" data-page-head>
            <div class="settings-header-text">
                <h1 class="settings-action-bar-title">Scanning</h1>
                <p class="settings-header-sub">What a library scan indexes, reads, matches, and reports.</p>
            </div>
            <div class="settings-action-bar-actions">
                <?= $advancedToggle(SettingsPage::Scanning, $showAdvancedSettings) ?>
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
            <?php include __DIR__ . '/../../partials/settings/scanning/section-indexing.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/scanning/section-enrichment.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/scanning/section-extension-groups.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/scanning/section-new-paths.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/scanning/section-nfo-writing.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/scanning/section-new-subtitles.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/scanning/section-watcher.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/scanning/section-media-servers.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/scanning/section-safety.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/scanning/section-performance.php'; ?>
        </div>

        <?= $shellRail() ?>
    </form>
</div>
