<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Config\SettingsPage;
use App\Web\Presenters\SettingsPageBaseline;
use App\Web\Presenters\ViewEscape;

/**
 * The Subtitles settings page: the Strings to Keep and Strings to Remove that every clean of a
 * subtitle reads together with its run's own lists, which Always Keep and Always Remove in Edit
 * Subtitles add to.
 *
 * It is on the settings shell (docs/SETTINGS_UI.md): one page form, a header with Reset and
 * Save, and one section, a partial under `partials/settings/subtitles/`, whose keys are declared
 * on `SettingsPage::Subtitles`.
 *
 * Expected variables injected by the controller:
 *
 * @var array<string, string> $values Stored values, keyed by setting.
 * @var bool $showAdvancedSettings Whether the Advanced rows show.
 * @var array<string, array{type: string, category: string, default: string, min?: int, max?: int}> $defaults
 */

$values = $values ?? [];
$defaults = $defaults ?? [];
$csrfToken = Cast::toString($_SESSION['_csrf_token'] ?? '');
$csrfEsc = ViewEscape::escape($csrfToken);

$val = static fn(string $k) => $values[$k] ?? null;
$def = static fn(string $k) => $defaults[$k]['default'] ?? '';

require __DIR__ . '/../../partials/settings/_advanced.php';
/** @var callable(SettingsPage, bool): string $advancedToggle */
$showAdvancedSettings = (bool) ($showAdvancedSettings ?? false);

$shellSections = [
    'subtitle-cleaning' => ['title' => 'Subtitle Cleaning', 'icon' => SettingsDestination::Subtitles->icon()->glyph(), 'description' => 'The strings every task that cleans subtitles keeps or removes, in every run.'],
];
require __DIR__ . '/../../partials/settings/_shell.php';
/** @var callable(string, string=): string $sectionHead */
/** @var callable(string=): string $shellRail */

$baseline = SettingsPageBaseline::build(SettingsPage::Subtitles->keys(), $values);
$pageDefaultsJson = ViewEscape::jsonAttribute($baseline['defaults']);
?>
<div class="settings-page"<?= $showAdvancedSettings ? '' : ' data-hide-advanced' ?>>
    <form id="settings-subtitles-form" class="js-settings-form"
          hx-post="/settings/subtitles/save" hx-target="#settings-save-status" hx-swap="innerHTML"
          data-defaults="<?= $pageDefaultsJson ?>"
          data-settings-form-post="changed" method="post">
        <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">

        <header class="settings-action-bar" data-page-head>
            <div class="settings-header-text">
                <h1 class="settings-action-bar-title">Subtitles</h1>
                <p class="settings-header-sub">What the tasks that clean subtitles always keep and always remove.</p>
            </div>
            <div class="settings-action-bar-actions">
                <?= $advancedToggle(SettingsPage::Subtitles, $showAdvancedSettings) ?>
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
            <?php include __DIR__ . '/../../partials/settings/subtitles/section-subtitle-cleaning.php'; ?>
        </div>
        <?= $shellRail() ?>
    </form>
</div>
