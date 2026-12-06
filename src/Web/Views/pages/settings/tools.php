<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Config\SettingsPage;
use App\Web\Presenters\SettingsPageBaseline;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

/**
 * The Media Tools settings page: which external tools are installed, and where each tool's
 * executable is.
 *
 * It is on the settings shell (docs/SETTINGS_UI.md): one page form, a header
 * with Reset and Save, two sections listed in `$shellSections` and a rail built from
 * that list. Each section is a partial under `partials/settings/tools/`, and the keys they
 * render are declared on `SettingsPage::Tools`. The Tool Status section is loaded over
 * HTMX and installs tools on its own, so it sits outside the page form's baseline.
 *
 * Expected variables injected by the controller:
 *
 * @var array<string, string> $values Stored values, keyed by setting.
 * @var array<string, array{type: string, category: string, default: string, min?: int, max?: int}> $defaults
 * @var array<string, array{label: string, desc: string, path: string, resolved: string, status: string}> $external_tools
 *      One row per executable, keyed by its `tools.*_path` setting, in display order.
 * @var bool $showAdvancedSettings Stored state of the Show advanced switch.
 */

$values = $values ?? [];
$defaults = $defaults ?? [];
/** @var array<string, array{label: string, desc: string, path: string, resolved: string, status: string}> $tools */
$tools = is_array($external_tools ?? null) ? $external_tools : [];
$csrf = Cast::toString($_SESSION['_csrf_token'] ?? '');
$csrfEsc = ViewEscape::escape($csrf);

$val = static fn(string $k) => $values[$k] ?? null;
$def = static fn(string $k) => $defaults[$k]['default'] ?? '';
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
    'external-tools'    => ['title' => 'Tool Status', 'icon' => Icon::Download->glyph(), 'description' => 'The media tools Tabularr uses, and whether the copy it found runs.'],
    'executables'       => ['title' => 'Custom Executable Paths', 'icon' => Icon::ToolViewer->glyph(), 'description' => 'A path here is used in place of the copy Tabularr finds. Tabularr starts only a file named after the tool, such as ffmpeg, that is in a folder on PATH, in a folder its own account cannot change, or in a folder of installed programs. It also starts any file in a folder listed under tools.trusted_folders in config.json.', 'tag' => 'Advanced', 'advanced' => true],
];
require __DIR__ . '/../../partials/settings/_shell.php';
/** @var callable(string, string=): string $sectionHead */
/** @var callable(string=): string $shellRail */

$baseline = SettingsPageBaseline::build(SettingsPage::Tools->keys(), $values);
$pageDefaultsJson = ViewEscape::jsonAttribute($baseline['defaults']);
?>
<div class="settings-page"<?= $showAdvancedSettings ? '' : ' data-hide-advanced' ?>>
    <form id="settings-tools-form" class="js-settings-form"
          hx-post="/settings/tools/save" hx-target="#settings-save-status" hx-swap="innerHTML"
          data-defaults="<?= $pageDefaultsJson ?>"
          data-settings-form-post="changed" method="post">
        <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">

        <header class="settings-action-bar" data-page-head>
            <div class="settings-header-text">
                <h1 class="settings-action-bar-title">Media Tools</h1>
                <p class="settings-header-sub">The external programs a task runs.</p>
            </div>
            <div class="settings-action-bar-actions">
                <?= $advancedToggle(SettingsPage::Tools, $showAdvancedSettings) ?>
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
            <?php include __DIR__ . '/../../partials/settings/tools/section-tool-status.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/tools/section-executables.php'; ?>
        </div>

        <?= $shellRail() ?>
    </form>
</div>
