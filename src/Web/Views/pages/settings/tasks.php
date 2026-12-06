<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\SettingsPath;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Config\SettingsPage;
use App\Web\Help\HelpSubject;
use App\Web\Help\HelpTip;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\LogThresholdOptions;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsPageBaseline;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

/**
 * The Tasks settings page: what a task run does by default, how a file in use is
 * detected, where a run writes, how often a schedule may run and whether a missed one runs
 * after startup, how many workers run and how long the history is kept.
 *
 * It is on the settings shell (docs/SETTINGS_UI.md): one page form, a header
 * with Reset and Save, the sections listed in `$shellSections` and a rail built from that
 * list. Each section is a partial under `partials/settings/tasks/`, and the keys they
 * render are declared on `SettingsPage::Tasks`.
 *
 * Expected variables injected by the controller:
 *
 * @var array<string, string> $values Stored values, keyed by setting.
 * @var array<string, array{type: string, category: string, default: string, min?: int, max?: int}> $defaults
 * @var array<string, array{isAuto: bool, resolved: ?\App\Config\Automatic\AutomaticValue, manualValue: string}> $automatic
 *      The automatic-capable keys of the page, resolved for this machine.
 * @var list<string> $encoderConnectionNames The enabled encoder connections the file-use check asks.
 * @var string $encoderUnreadyText The enabled encoder connections with no API key, in words, or empty.
 * @var string $tempDirDefault What a blank temp directory resolves to, for display.
 * @var bool $showAdvancedSettings Stored state of the Show advanced switch.
 */

$values = $values ?? [];
$defaults = $defaults ?? [];
/** @var array<string, \App\Tasks\Execution\Models\TaskDefinition> $taskDefinitions */
$taskDefinitions = $taskDefinitions ?? [];
$automatic = is_array($automatic ?? null) ? $automatic : [];
$encoderUnreadyText = Cast::toString($encoderUnreadyText ?? '');
$tempDirDefault = Cast::toString($tempDirDefault ?? '');
$encoderConnectionNames = array_values(array_map(Cast::toString(...), is_array($encoderConnectionNames ?? null) ? $encoderConnectionNames : []));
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

$logLevelOptions = [];
foreach (LogThresholdOptions::forSelect() as $option) {
    $logLevelOptions[] = ['value' => $option['value'], 'label' => $option['label']];
}

require __DIR__ . '/../../partials/settings/_advanced.php';
/** @var callable(string ...): string $adv */
/** @var callable(SettingsPage, bool): string $advancedToggle */
$showAdvancedSettings = (bool) ($showAdvancedSettings ?? false);

$shellSections = [
    'run-options'     => ['title' => 'Default Run Options', 'icon' => Icon::RunTask, 'description' => 'Defaults for tasks that do not set their own value.'],
    'file-use-checks' => ['title' => 'File Use Checks', 'icon' => 'fa-file-shield', 'description' => 'The checks that run while ' . OptionName::html('Skip Files in Use') . ' is on.', 'help' => HelpSubject::FileUseChecks->topic()],
    'working-directory' => ['title' => 'Working Folder', 'icon' => Icon::FolderOpen, 'description' => 'Where a task writes its output before the file is replaced.'],
    'health-alerts'   => ['title' => 'Health Alerts', 'icon' => Icon::StatusWarning, 'description' => 'Which warnings appear in the top bar and on ' . OptionName::html(SettingsPath::Status->value) . '.'],
    'scheduler'       => ['title' => 'Scheduler', 'icon' => Icon::Performance, 'description' => 'Limits and startup behavior for the built-in schedules and your own.'],
    'workers'         => ['title' => 'Workers', 'icon' => 'fa-gears', 'description' => 'How much runs at once.', 'tag' => 'Advanced', 'advanced' => true],
    'history'         => ['title' => 'Task History', 'icon' => Icon::FileHistory, 'description' => 'What the history keeps and for how long.'],
];
require __DIR__ . '/../../partials/settings/_shell.php';
/** @var callable(string, string=): string $sectionHead */
/** @var callable(string=): string $shellRail */

$baseline = SettingsPageBaseline::build(SettingsPage::Tasks->keys(), $values);
$pageDefaultsJson = ViewEscape::jsonAttribute($baseline['defaults']);
?>
<div class="settings-page"<?= $showAdvancedSettings ? '' : ' data-hide-advanced' ?>>
    <form id="settings-task-config-form" class="js-settings-form"
          hx-post="/settings/task-config/save" hx-target="#settings-save-status" hx-swap="innerHTML"
          data-defaults="<?= $pageDefaultsJson ?>"
          data-settings-form-post="changed" method="post">
        <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">

        <header class="settings-action-bar" data-page-head>
            <div class="settings-header-text">
                <h1 class="settings-action-bar-title">Tasks</h1>
                <p class="settings-header-sub">What a task run does by default, and how the task engine is sized.</p>
            </div>
            <div class="settings-action-bar-actions">
                <?= $advancedToggle(SettingsPage::Tasks, $showAdvancedSettings) ?>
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
            <?php if (HelpTipCallout::of($helpTipCallout ?? null)->shows(HelpTip::TasksTriggers)): ?>
                <?= Callout::open(CalloutTone::Info, Icon::StatusInfo, small: true, tip: HelpTip::TasksTriggers) ?>
                    <span>Start tasks from Sonarr, Radarr, or another app with a trigger. Open the <?= AppLink::html(SettingsDestination::Triggers) ?> page and select <?= OptionName::html('Add Trigger') ?>.</span>
                <?= Callout::close() ?>
            <?php endif; ?>
            <?php include __DIR__ . '/../../partials/settings/tasks/section-run-options.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/tasks/section-file-use-checks.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/tasks/section-working-directory.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/tasks/section-health-alerts.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/tasks/section-scheduler.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/tasks/section-workers.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/tasks/section-history.php'; ?>
        </div>

        <?= $shellRail() ?>
    </form>
</div>
