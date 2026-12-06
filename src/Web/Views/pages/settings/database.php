<?php
declare(strict_types=1);

use App\Config\Config;
use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Config\SettingsPage;
use App\Web\Confirm\ConfirmLines;
use App\Web\Confirm\ScannedData;
use App\Web\Presenters\SettingsPageBaseline;
use App\Web\Presenters\ViewEscape;

/**
 * The Database settings page: where the databases live and what they take on disk, how
 * much memory the library cache may use, and the maintenance that reclaims space.
 *
 * It is on the settings shell (docs/SETTINGS_UI.md): one page form, a header
 * with Reset and Save, three sections listed in `$shellSections` and a rail built from
 * that list. Each section is a partial under `partials/settings/database/`, and the one
 * key they render is declared on `SettingsPage::Database`. The storage table and the
 * maintenance actions hold no field of the form.
 *
 * Expected variables injected by the controller:
 *
 * @var array<string, string> $values Stored values, keyed by setting.
 * @var array<string, array{type: string, category: string, default: string, min?: int, max?: int}> $defaults
 * @var \App\Config\Config|null $config The live configuration, which names the database directory.
 * @var array<string, array{isAuto: bool, resolved: ?\App\Config\Automatic\AutomaticValue, manualValue: string}> $automatic
 *      The automatic-capable keys of the page, resolved for this machine.
 * @var bool $showAdvancedSettings Stored state of the Show Advanced switch.
 */

$values = $values ?? [];
$defaults = $defaults ?? [];
$automatic = is_array($automatic ?? null) ? $automatic : [];
$config = $config ?? null;
$csrf = Cast::toString($_SESSION['_csrf_token'] ?? '');
$csrfEsc = ViewEscape::escape($csrf);

$val = static fn(string $k) => $values[$k] ?? null;
$def = static fn(string $k) => $defaults[$k]['default'] ?? '';
$bound = static fn(string $k, string $which, string $absent = ''): int|string => isset($defaults[$k][$which])
        ? (int) $defaults[$k][$which]
        : ViewEscape::escape($absent);

// $showHostPath, because the database directory is on the machine running the app.
require __DIR__ . '/../../partials/_path-display.php';
/** @var callable(string): string $showHostPath */
$dbDir = $showHostPath($config instanceof Config ? $config->getDbDir() : '');

require __DIR__ . '/../../partials/settings/_advanced.php';
/** @var callable(string ...): string $adv */
/** @var callable(SettingsPage, bool): string $advancedToggle */
$showAdvancedSettings = (bool) ($showAdvancedSettings ?? false);

$shellSections = [
        'storage' => ['title' => 'Storage', 'icon' => Icon::Database->glyph(), 'description' => 'Where the databases live and what they take on disk.'],
        'performance' => ['title' => 'Performance', 'icon' => Icon::Performance->glyph(), 'description' => 'How much memory the library cache may use.', 'tag' => 'Advanced', 'advanced' => true],
        'maintenance' => ['title' => 'Maintenance', 'icon' => Icon::MediaToolsPage->glyph(), 'description' => 'Returns free space to the disk, and removes records of files outside every library, of empty titles, and of albums without audio or video.'],
];
require __DIR__ . '/../../partials/settings/_shell.php';
/** @var callable(string, string=): string $sectionHead */
/** @var callable(string=): string $shellRail */

$baseline = SettingsPageBaseline::build(SettingsPage::Database->keys(), $values);
$pageDefaultsJson = ViewEscape::jsonAttribute($baseline['defaults']);
?>
<div class="settings-page"<?= $showAdvancedSettings ? '' : ' data-hide-advanced' ?>>
    <form id="settings-database-form" class="js-settings-form"
          hx-post="/settings/database/save" hx-target="#settings-save-status" hx-swap="innerHTML"
          data-defaults="<?= $pageDefaultsJson ?>"
          data-settings-form-post="changed" method="post">
        <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">

        <header class="settings-action-bar" data-page-head>
            <div class="settings-header-text">
                <h1 class="settings-action-bar-title">Database</h1>
                <p class="settings-header-sub">Where the databases live, what they cache, and how they stay small.</p>
            </div>
            <div class="settings-action-bar-actions">
                <?= $advancedToggle(SettingsPage::Database, $showAdvancedSettings) ?>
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
            <?php include __DIR__ . '/../../partials/settings/database/section-storage.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/database/section-performance.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/database/section-maintenance.php'; ?>
        </div>

        <?= $shellRail() ?>
    </form>
</div>

<script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" id="confirm-lines"><?= ViewEscape::jsonElement([
    'purgeFiles' => ConfirmLines::of(ScannedData::ofFiles()),
    'purgeTitles' => ConfirmLines::of(ScannedData::ofTitles()),
]) ?></script>
