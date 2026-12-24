<?php
declare(strict_types=1);

use App\Config\Deployment\WebServerSize;
use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Config\SettingsPage;
use App\Web\Help\HelpSubject;
use App\Web\Presenters\SettingsPageBaseline;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\SettingsValueLabels;

/**
 * The General settings page controls what the app may change, how every page looks, and this install.
 *
 * It is on the settings shell (docs/SETTINGS_UI.md): one page form, a header
 * with Reset and Save, five sections listed in `$shellSections` and a rail built from
 * that list. Each section is a partial under `partials/settings/general/`, and the keys
 * they render are declared on `SettingsPage::General`.
 *
 * Expected variables injected by the controller:
 *
 * @var array<string, string> $values Stored values, keyed by setting.
 * @var array<string, array{type: string, category: string, default: string, min?: int, max?: int}> $defaults
 * @var array<string, string> $themes Theme id to name, from the theme discovery.
 * @var string $automaticTimezone What Automatic resolves the timezone to on this server.
 * @var string $dataDir The data directory this install runs from, for display.
 * @var array<string, \App\Tasks\Execution\Models\TaskDefinition> $taskDefinitions Every task, for the list of what each does with a new version.
 * @var bool $showAdvancedSettings Stored state of the Show Advanced switch.
 * @var WebServerSize|null $webServerSize What this process's environment and the settings give the web server.
 * @var bool $workerMode Whether the web server runs web workers at all.
 */

$values = $values ?? [];
$defaults = $defaults ?? [];
$themes = is_array($themes ?? null) ? $themes : [];
$automaticTimezone = Cast::toString($automaticTimezone ?? 'UTC');
$dataDir = Cast::toString($dataDir ?? '');
$taskDefinitions = $taskDefinitions ?? [];
$csrf = Cast::toString($_SESSION['_csrf_token'] ?? '');
$csrfEsc = ViewEscape::escape($csrf);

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

$themeOptions = [];
foreach ($themes === [] ? SettingsValueLabels::FALLBACK_THEMES : $themes as $themeId => $themeName) {
    $themeOptions[] = ['value' => Cast::toString($themeId), 'label' => Cast::toString($themeName)];
}

// Every zone PHP knows, with the stored one kept even when PHP no longer lists it, so a
// saved choice is never shown as something else.
$storedTimezone = Cast::toString($val('general.timezone') ?? SettingsRegistry::AUTO);
$timezoneOptions = [['value' => SettingsRegistry::AUTO, 'label' => 'Automatic']];
$timezoneListed = $storedTimezone === SettingsRegistry::AUTO;
foreach (DateTimeZone::listIdentifiers() as $timezoneId) {
    $timezoneOptions[] = ['value' => $timezoneId, 'label' => $timezoneId];
    $timezoneListed = $timezoneListed || $timezoneId === $storedTimezone;
}
if (!$timezoneListed) {
    $timezoneOptions[] = ['value' => $storedTimezone, 'label' => $storedTimezone];
}

require __DIR__ . '/../../partials/settings/_advanced.php';
/** @var callable(string ...): string $adv */
/** @var callable(SettingsPage, bool): string $advancedToggle */
$showAdvancedSettings = (bool) ($showAdvancedSettings ?? false);

$shellSections = [
        'safety' => ['title' => 'Safety', 'icon' => 'fa-shield', 'description' => 'Which files Tabularr may change, and whether new versions wait for you.'],
        'appearance' => ['title' => 'Appearance', 'icon' => 'fa-display', 'description' => 'How colors, tag chips, scrollbars, and format names appear across Tabularr.'],
        'date-time' => ['title' => 'Date and Time', 'icon' => Icon::Time, 'description' => 'How times read, and the timezone they and the schedules follow.', 'help' => HelpSubject::DateAndTime->topic()],
        'install' => ['title' => 'This Install', 'icon' => 'fa-server', 'description' => 'Where this copy of Tabularr is reached, which updates it follows, and where it keeps its data.'],
        'memory' => ['title' => 'Memory', 'icon' => 'fa-memory', 'description' => 'What Tabularr does with the memory it is not using.', 'tag' => 'Advanced', 'advanced' => true],
        'web-server' => ['title' => 'Web Server', 'icon' => 'fa-network-wired', 'description' => 'How many pages and actions Tabularr answers at once.', 'tag' => 'Advanced', 'advanced' => true],
];
require __DIR__ . '/../../partials/settings/_shell.php';
/** @var callable(string, string=): string $sectionHead */
/** @var callable(string=): string $shellRail */

$baseline = SettingsPageBaseline::build(SettingsPage::General->keys(), $values);
$pageDefaultsJson = ViewEscape::jsonAttribute($baseline['defaults']);
?>
<div class="settings-page"<?= $showAdvancedSettings ? '' : ' data-hide-advanced' ?>>
    <form id="settings-general-form" class="js-settings-form"
          hx-post="/settings/general/save" hx-target="#settings-save-status" hx-swap="innerHTML"
          data-defaults="<?= $pageDefaultsJson ?>"
          data-settings-form-post="changed" method="post">
        <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">

        <header class="settings-action-bar" data-page-head>
            <div class="settings-header-text">
                <h1 class="settings-action-bar-title">General</h1>
                <p class="settings-header-sub">What Tabularr may change, and display preferences across Tabularr.</p>
            </div>
            <div class="settings-action-bar-actions">
                <?= $advancedToggle(SettingsPage::General, $showAdvancedSettings) ?>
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
            <?php include __DIR__ . '/../../partials/settings/general/section-safety.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/general/section-appearance.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/general/section-date-time.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/general/section-install.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/general/section-memory.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/general/section-web-server.php'; ?>
        </div>

        <?= $shellRail() ?>
    </form>
</div>
