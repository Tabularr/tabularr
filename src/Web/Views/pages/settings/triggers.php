<?php
declare(strict_types=1);

use App\Auth\ApiToken;
use App\Auth\ApiTokenService;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\Cast;
use App\Core\Utils\TitleCase;
use App\MediaManager\MediaManagerWebhookReaders;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Triggers\Trigger;
use App\Web\Config\Icon;
use App\Web\Presenters\TriggerSources;
use App\Web\Presenters\ViewEscape;

/**
 * The Triggers settings page: every stored trigger, and the wizard that adds and edits one.
 *
 * It is a wide page on the settings shell (docs/SETTINGS_UI.md), with Refresh and
 * Add Trigger in the header and no rail and no page form. The section is
 * `partials/settings/triggers/trigger-list.php`, asked for again by `app/settings-triggers`
 * after every write. The wizard, the activity dialog and their combobox data follow it.
 *
 * Variables injected by TriggerController:
 * @var list<array<string, mixed>> $rows the list partial's rows
 * @var string $error the list partial's read failure, or ''
 * @var list<ApiToken> $tokens every token a person created, usable or not
 * @var MediaManagerWebhookReaders $webhookReaders the media managers whose webhooks a trigger reads
 * @var list<array{key: string, handle: string, label: string, system?: bool}> $tasks the tasks a trigger can start, by label with the system tasks last
 * @var list<array{id: int, preset_name: string, task_key: string, menu: array<string, string>}> $presets every task preset, with its menu option
 * @var string $hooksBasePath the base path of the hooks a trigger URL starts with, such as "/hooks"
 * @var string $appAddress the address the apps call Tabularr at, which every trigger URL starts with
 * @var array<string, list<array{id: string, name: string}>> $appConnections the connections Tabularr can add a trigger's webhook to, by source
 */

/** @var list<ApiToken> $tokens */
$tokens = $tokens ?? [];
/** @var list<array{key: string, handle: string, label: string, system?: bool}> $tasks */
$tasks = $tasks ?? [];
/** @var list<array{id: int, preset_name: string, task_key: string, menu: array<string, string>}> $presets */
$presets = $presets ?? [];
$hooksBasePath = Cast::toString($hooksBasePath ?? '/hooks');
$appAddress = Cast::toString($appAddress ?? '');

// The tokens the wizard offers. A trigger fires only with a usable token holding
// triggers:fire, and the repository refuses any other, so no other token is offered.
$activeTokens = array_values(array_filter(
    $tokens,
    static fn(ApiToken $t): bool => $t->isUsable() && $t->hasScope(ApiTokenService::SCOPE_TRIGGERS_FIRE),
));
$tokenComboOptions = [];
foreach ($activeTokens as $token) {
    $tokenComboOptions[] = ['value' => (string) $token->id, 'label' => $token->label];
}
$tokenComboConfig = [
    'options'     => $tokenComboOptions,
    'value'       => $tokenComboOptions !== [] ? $tokenComboOptions[0]['value'] : '',
    'placeholder' => 'No token yet',
];

// Each source has a setup shape. Bazarr has its external webhook, and Custom Webhook and
// Custom Command are both stored as the script source. `storedSource` is what the wizard
// saves for each.
// `$sourceOptions` tells app/trigger-wizard which sources read a media manager's webhook
// and the events each one sends, with the rename event that only a library scan trigger
// checks and the optional missing-file event apart from them, and the kind picker offers the
// same sources as tiles.
$sourceOptions = [];
$managerServices = [];
foreach ($webhookReaders->types() as $type) {
    $label = TriggerSources::label($type);
    $sourceOptions[] = [
        'value'          => $type,
        'label'          => $label,
        'servarrWebhook' => true,
        'eventNames'     => $webhookReaders->forType($type)?->eventNames($type) ?? [],
        'renameEvent'    => $webhookReaders->forType($type)?->renameEventName($type) ?? '',
        'missingFileEvent' => $webhookReaders->forType($type)?->missingFileEventName($type) ?? '',
    ];
    $managerServices[] = [
        'value' => $type,
        'label' => $label,
        'note'  => ConnectionTypes::find($type)?->libraryKind?->titlePluralLabel() ?? '',
        'logo'  => TriggerSources::logo($type) ?? '',
    ];
}
$bazarrLabel = TriggerSources::label(Trigger::SOURCE_BAZARR);
$sourceOptions[] = ['value' => Trigger::SOURCE_BAZARR, 'label' => $bazarrLabel];
$sourceOptions[] = ['value' => 'custom-webhook', 'label' => Trigger::CUSTOM_WEBHOOK_LABEL];
$sourceOptions[] = ['value' => 'custom-command', 'label' => Trigger::CUSTOM_COMMAND_LABEL];

$kindPickerId = 'wizard-kind-picker';
$kindPickerLead = 'Choose what fires the trigger.';
$kindPickerKinds = [];
if ($managerServices !== []) {
    $kindPickerKinds[] = [
        'key'      => 'mediamanager',
        'name'     => ConnectionRole::MediaManager->pluralLabel(),
        'singular' => ConnectionRole::MediaManager->label(),
        'title'    => 'Add ' . TitleCase::apply(ConnectionRole::MediaManager->label()) . ' Trigger',
        'line'     => 'Start a task on each file a media manager imports or upgrades.',
        'services' => $managerServices,
    ];
}
$kindPickerKinds[] = [
    'key'      => 'subtitles',
    'name'     => 'Subtitles',
    'singular' => 'Subtitles',
    'title'    => 'Add Subtitles Trigger',
    'line'     => 'Start a task on each subtitle ' . $bazarrLabel . ' 1.5.4 or later downloads.',
    'services' => [[
        'value' => Trigger::SOURCE_BAZARR,
        'label' => $bazarrLabel,
        'note'  => '',
        'logo'  => TriggerSources::logo(Trigger::SOURCE_BAZARR) ?? '',
    ]],
];
$kindPickerKinds[] = [
    'key'      => 'custom',
    'name'     => 'Custom',
    'singular' => 'Custom source',
    'title'    => 'Add Custom Trigger',
    'line'     => 'Start a task from any app or script that can send a web request or run a command.',
    'services' => [
        ['value' => 'custom-webhook', 'label' => Trigger::CUSTOM_WEBHOOK_LABEL, 'note' => 'Web request', 'logo' => '', 'icon' => Icon::CustomWebhookSource->classes()],
        ['value' => 'custom-command', 'label' => Trigger::CUSTOM_COMMAND_LABEL, 'note' => 'Shell command', 'logo' => '', 'icon' => Icon::CustomCommandSource->classes()],
    ],
];

// A source runs the first two, and a person runs the third at a PowerShell prompt.
$commandFormatComboConfig = [
    'options' => [
        ['value' => 'unix', 'label' => 'Linux or macOS'],
        ['value' => 'windows', 'label' => 'Windows'],
        ['value' => 'powershell', 'label' => 'PowerShell Prompt'],
    ],
    'value' => 'unix',
];

// Read from the constant the endpoint defers by, so the number shown and the wait agree.
$bazarrSettleMinutes = max(1, (int) round(SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS / 60));

// A divider sets the system tasks apart below the rest, and the search box filters both.
$taskComboOptions = [];
foreach ($tasks as $task) {
    $last = array_key_last($taskComboOptions);
    if ($last !== null && ($task['system'] ?? false) && !($tasks[$last]['system'] ?? false)) {
        $taskComboOptions[$last]['separator'] = true;
    }
    $taskComboOptions[] = ['value' => $task['key'], 'label' => $task['label'], 'name' => $task['handle'], 'keywords' => implode(' ', $task['search_terms'] ?? [])];
}
$taskComboConfig = [
    'options'           => $taskComboOptions,
    'value'             => '',
    'placeholder'       => 'Choose…',
    'searchable'        => true,
    'searchPlaceholder' => 'Search tasks',
];

$presetComboOptions = [['value' => '', 'label' => 'Task Defaults']];
foreach ($presets as $preset) {
    $presetComboOptions[] = [
        ...$preset['menu'],
        'name'    => TaskDefinition::handleOf($preset['preset_name']),
        'taskKey' => $preset['task_key'],
    ];
}
$presetComboConfig = [
    'options' => $presetComboOptions,
    'value'   => '',
];
?>
<div class="settings-page settings-page--wide" data-hooks-base="<?= ViewEscape::escape($hooksBasePath) ?>" data-app-address="<?= ViewEscape::escape($appAddress) ?>">
    <header class="settings-action-bar" data-page-head>
        <div class="settings-header-text">
            <h1 class="settings-action-bar-title">Triggers</h1>
            <p class="settings-header-sub">A trigger starts a task when another app calls its URL.</p>
        </div>
        <div class="settings-action-bar-actions">
            <button type="button" class="btn btn--ghost" data-recheck="triggers-list"
                    hx-get="/settings/triggers/list" hx-target="#triggers-list" hx-swap="innerHTML">
                <i class="fa-solid fa-rotate" aria-hidden="true"></i> Refresh
            </button>
            <button data-setting-key="triggers.add" type="button" id="webhook-setup-open" class="btn btn--primary">
                <i class="<?= Icon::AddItem->classes() ?>" aria-hidden="true"></i> Add Trigger
            </button>
        </div>
    </header>

    <div class="settings-page-main">
        <?php // app/settings-triggers fires triggers-refresh after every write, and data-live-morph patches
        // each answer in place, so only the rows that changed are drawn again.?>
        <div id="triggers-list" data-live-morph
             hx-get="/settings/triggers/list"
             hx-target="this" hx-disinherit="hx-target" hx-trigger="triggers-refresh"
             hx-swap="innerHTML">
            <?php include __DIR__ . '/../../partials/settings/triggers/trigger-list.php'; ?>
        </div>
    </div>

    <?php include __DIR__ . '/../../partials/settings/triggers/wizard-modal.php'; ?>
    <?php include __DIR__ . '/../../partials/settings/triggers/activity-modal.php'; ?>
</div>
