<?php
declare(strict_types=1);

use App\Config\Automatic\AutomaticValue;
use App\Core\Files\LongNameMode;
use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Config\SettingsPage;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsPageBaseline;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

/**
 * The File Naming settings page: what a task does with a name past the length limits, the
 * version tag a task stamps onto a filename, the Sonarr and Radarr layouts it is placed in,
 * and the custom formats that keep the tag through a rename.
 *
 * It is on the settings shell (docs/SETTINGS_UI.md): one page form, a header
 * with Reset and Save, four sections listed in `$shellSections` and a rail built from
 * that list. Each section is a partial under `partials/settings/file-naming/`, and the
 * keys they render are declared on `SettingsPage::FileNaming`. Version Tag ends in a short
 * sample and Naming Formats in the full preview, so each change shows beside its field.
 * Every field that changes them carries `js-version-tag-field`, which both listen to.
 *
 * Expected variables injected by the controller:
 *
 * @var array<string, string> $values Stored values, keyed by setting.
 * @var array<string, array{type: string, category: string, default: string, min?: int, max?: int}> $defaults
 * @var array{previewHtml: string, sampleHtml: string, warningHtml: string, hasServarrConnection: bool} $versionTag
 * @var string $sonarrConnectionName The Sonarr connection the formats are pulled from, or ''.
 * @var string $radarrConnectionName The Radarr connection the formats are pulled from, or ''.
 * @var bool $showAdvancedSettings Stored state of the Show Advanced switch.
 * @var AutomaticValue $longNamesAutomatic What Automatic resolves Long Name Handling to here.
 */

$values = $values ?? [];
$defaults = $defaults ?? [];
$versionTag = $versionTag ?? ['previewHtml' => '', 'sampleHtml' => '', 'warningHtml' => '', 'hasServarrConnection' => false];
$sonarrConnectionName = Cast::toString($sonarrConnectionName ?? '');
$radarrConnectionName = Cast::toString($radarrConnectionName ?? '');
$longNamesAutomatic = ($longNamesAutomatic ?? null) instanceof AutomaticValue
    ? $longNamesAutomatic
    : new AutomaticValue(LongNameMode::FitFileNames->value, 'Fit File Names');
$csrf = Cast::toString($_SESSION['_csrf_token'] ?? '');
$csrfEsc = ViewEscape::escape($csrf);

$val = static fn(string $k) => $values[$k] ?? null;
$def = static fn(string $k) => $defaults[$k]['default'] ?? '';
$bound = static fn(string $k, string $which, string $absent = ''): int|string
    => isset($defaults[$k][$which])
        ? (int) $defaults[$k][$which]
        : ViewEscape::escape($absent);
$isBool = static fn(mixed $raw): bool => in_array(strtolower(trim(Cast::toString($raw))), ['1', 'true', 'yes', 'on'], true);

// A switch says its own state, so it draws no caption beside it. The checkbox takes an
// optional class, because the preview listens for a change on `js-version-tag-field`.
$toggle = static function (string $name, bool $checked, string $checkboxClass = ''): string {
    return ToggleSwitch::setting($name, $checked, $checkboxClass === '' ? [] : ['class' => $checkboxClass]);
};

require __DIR__ . '/../../partials/settings/_advanced.php';
/** @var callable(string ...): string $adv */
/** @var callable(SettingsPage, bool): string $advancedToggle */
$showAdvancedSettings = (bool) ($showAdvancedSettings ?? false);

$shellSections = [
    'long-names'     => ['title' => 'Long Name Handling', 'icon' => 'fa-ruler-horizontal', 'description' => 'What a task does with a name too long for the file system.'],
    'version-tag'    => ['title' => 'Version Tag', 'icon' => Icon::VersionTag->glyph(), 'description' => 'The version tag a task writes into the name of a file it changes.'],
    'naming-formats' => ['title' => 'Naming Formats', 'icon' => Icon::FileNamingPage->glyph(), 'description' => 'The Sonarr and Radarr formats that Rename from Template and Rename Title Folders from Template name files and folders with. The format of a file also says where the version tag goes and helps Long Name Handling find the title in its name. A format with ' . OptionName::html('Automatic') . ' checked is copied from Sonarr or Radarr and kept up to date with it.'],
    'custom-formats' => ['title' => 'Custom Formats', 'icon' => 'fa-rectangle-list', 'description' => 'Custom formats that keep the stamped tag through a Sonarr or Radarr rename, where their naming format holds ' . OptionName::html('Custom Formats') . '.', 'tag' => 'Advanced', 'advanced' => true],
];
require __DIR__ . '/../../partials/settings/_shell.php';
/** @var callable(string, string=): string $sectionHead */
/** @var callable(string=): string $shellRail */

$baseline = SettingsPageBaseline::build(SettingsPage::FileNaming->keys(), $values);
$pageDefaultsJson = ViewEscape::jsonAttribute($baseline['defaults']);
?>
<div class="settings-page"<?= $showAdvancedSettings ? '' : ' data-hide-advanced' ?>>
    <form id="settings-file-naming-form" class="js-settings-form"
          hx-post="/settings/file-naming/save" hx-target="#settings-save-status" hx-swap="innerHTML"
          data-defaults="<?= $pageDefaultsJson ?>"
          data-settings-form-post="changed" method="post">
        <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">

        <header class="settings-action-bar" data-page-head>
            <div class="settings-header-text">
                <h1 class="settings-action-bar-title">File Naming</h1>
                <p class="settings-header-sub">How a task names the file it writes.</p>
            </div>
            <div class="settings-action-bar-actions">
                <?= $advancedToggle(SettingsPage::FileNaming, $showAdvancedSettings) ?>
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
            <?php /* The save answers with this block out of band when the tag cannot be stamped. */ ?>
            <div id="version-tag-warning" class="version-tag-warning"><?= Cast::toString($versionTag['warningHtml']) ?></div>
            <?php include __DIR__ . '/../../partials/settings/file-naming/section-long-names.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/file-naming/section-version-tag.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/file-naming/section-naming-formats.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/file-naming/section-custom-formats.php'; ?>
        </div>

        <?= $shellRail() ?>
    </form>
</div>
