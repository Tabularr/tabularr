<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\TrackEditor\TrackPresetLabels;

/**
 * The task picker's preset bar.
 *
 * Rendered inside `#task-picker-preset-bar` when the user selects a task in the
 * picker. Shows a menu of the task's presets with Save, Save as Preset, Rename
 * and Delete buttons, and embeds the full preset list as JSON for the JS option-field filler.
 * A built-in preset is read-only, so it offers Duplicate in place of Save, Rename
 * and Delete.
 *
 * Variables injected by the controller:
 *
 * @param array<int, array{
 *     id?:          int,
 *     preset_name?: string,
 *     is_built_in?: bool,
 *     removes_tracks?: bool
 * }> $presets
 *     Saved presets for the selected task. An empty list leaves only the
 *     "Save as Preset" button.
 *
 * @param list<array<string, string>> $menuOptions The presets as menu options, in the same
 *     order, from TaskPresetMenuOption.
 *
 * @param string   $taskKey           The task's key.
 * @param bool     $isEditTracks     Whether the task is Edit Tracks, whose presets stack.
 * @param int|null $selectedPresetId The preset the form was filled from, or null for none.
 * @param list<int> $selectedPresetIds Edit Tracks' presets the bar opens with chosen, in order,
 *     of which a preset the task does not have is left out.
 * @param string   $csrfToken        CSRF protection token.
 */
$presets = is_array($presets ?? null) ? $presets : [];
/** @var array<int, array{id?: int, preset_name?: string, is_built_in?: bool, removes_tracks?: bool}> $presets */
/** @var list<array<string, string>> $menuOptions */
$menuOptions = is_array($menuOptions ?? null) ? $menuOptions : [];
$taskKey = Cast::toString($taskKey ?? '');
$isEditTracks = (bool) ($isEditTracks ?? false);
$selectedPresetId = isset($selectedPresetId) ? Cast::toInt($selectedPresetId) : null;
$presetIdsOfTask = array_map(static fn(array $p): string => (string) (int) ($p['id'] ?? 0), array_values($presets));
$selectedPresetIds = array_values(array_intersect(
    array_map(static fn(mixed $id): string => (string) Cast::toInt($id), is_array($selectedPresetIds ?? null) ? $selectedPresetIds : []),
    $presetIdsOfTask,
));
$csrfToken = Cast::toString($csrfToken ?? $_SESSION['_csrf_token'] ?? '');


// A preset is selected only when the request names one. The form opens on the task's
// defaults and the remembered options, so a preselected preset would claim values the
// fields do not hold, and Save would overwrite it with them.
$selectedPreset = null;
foreach ($presets as $p) {
    if ((int) ($p['id'] ?? 0) === $selectedPresetId) {
        $selectedPreset = $p;
        break;
    }
}
if ($selectedPreset === null) {
    $selectedPresetId = null;
}

// A built-in preset is read-only, and a default preset cannot be deleted.
$builtIn = $selectedPreset !== null && (bool) ($selectedPreset['is_built_in'] ?? false);
$canDelete = $selectedPreset !== null && !$builtIn;

// The single-preset menu. It shows a placeholder until a preset is chosen.
$presetComboJson = ViewEscape::jsonAttribute([
    'options'     => $menuOptions,
    'value'       => $selectedPresetId !== null ? (string) $selectedPresetId : '',
    'placeholder' => 'Choose a preset…',
    'ariaLabel'   => 'Preset',
]);

// The presets as JSON, read by the option-field filling and the CRUD actions.
$presetsJson = ViewEscape::jsonAttribute(array_values($presets));

// Edit Tracks' active presets, an orderable token field that offers the presets by name and
// keeps their row ids out of sight.
$presetIdsFieldJson = ViewEscape::jsonAttribute([
    'orderable'   => true,
    'values'      => $selectedPresetIds,
    'label'       => 'Active track presets',
    'placeholder' => 'Choose a preset…',
    'source'      => [
        'entries' => array_map(static fn(array $p): array => [
            'value' => (string) (int) ($p['id'] ?? 0),
            'label' => Cast::toString($p['preset_name'] ?? ''),
        ] + (($p['removes_tracks'] ?? false) ? ['badge' => TrackPresetLabels::REMOVES_TRACKS] : []), array_values($presets)),
        'library'    => null,
        'hideValues' => true,
    ],
]);
?>
<div class="task-picker-preset-bar-inner<?= $isEditTracks ? ' task-picker-preset-bar-inner--tracks' : '' ?>"
     data-task-key="<?= ViewEscape::escape($taskKey) ?>"
     data-presets="<?= $presetsJson ?>"
     data-selected-preset-id="<?= $selectedPresetId !== null ? (int) $selectedPresetId : '' ?>">
    <?php if ($isEditTracks): ?>
        <span class="task-picker-preset-label-text">Presets</span>
        <div class="task-picker-preset-ids">
            <div id="task-picker-preset-ids" class="task-picker-preset-ids-field" data-token-field="<?= $presetIdsFieldJson ?>"></div>
            <small class="field-help">Drag the presets to set their order. When two presets set the same track property, the earlier one wins.</small>
            <?= Callout::open(CalloutTone::Warning, Icon::StatusWarning, small: true, attributes: ['data-removes-tracks-note' => true, 'role' => 'note', 'hidden' => true]) ?><span><?= OptionName::marked(TrackPresetLabels::REMOVES_TRACKS_NOTE) ?></span><?= Callout::close() ?>
        </div>
        <button type="button" class="btn task-picker-preset-new-btn"
                data-action="track-preset-builder.open">
            <i class="<?= Icon::Options->classes() ?> button-icon" aria-hidden="true"></i>Edit Presets
        </button>
    <?php elseif (empty($presets)): ?>
        <span class="task-picker-preset-label-text">Presets</span>
        <button type="button" class="btn task-picker-preset-new-btn"
                data-action="task-options.new-preset">
            <i class="<?= Icon::AddItem->classes() ?> button-icon" aria-hidden="true"></i>Save as Preset
        </button>
    <?php else: ?>
        <span class="task-picker-preset-label-text">Preset</span>
        <div id="task-picker-preset-combo" data-combo="<?= $presetComboJson ?>"></div>
        <?php if ($builtIn): ?>
            <button type="button" class="btn" data-tooltip="A built-in preset is read-only. Duplicate makes a copy to change."
                    data-action="task-options.duplicate-preset">
                <i class="<?= Icon::CopyAction->classes() ?> button-icon" aria-hidden="true"></i>Duplicate
            </button>
        <?php else: ?>
            <button type="button" class="btn" data-tooltip="<?= $selectedPresetId !== null ? 'No changes to save' : 'Save as a new preset' ?>"
                    <?= $selectedPresetId !== null ? 'disabled' : '' ?> data-action="task-options.save-preset">
                <i class="<?= Icon::Save->classes() ?> button-icon" aria-hidden="true"></i>Save
            </button>
        <?php endif; ?>
        <button type="button" class="btn task-picker-preset-new-btn"
                data-action="task-options.new-preset">
            <i class="<?= Icon::AddItem->classes() ?> button-icon" aria-hidden="true"></i>Save as Preset
        </button>
        <?php if ($selectedPresetId !== null && !$builtIn): ?>
            <button type="button" class="btn" data-action="task-options.rename-preset">
                <i class="<?= Icon::EditItem->classes() ?> button-icon" aria-hidden="true"></i>Rename
            </button>
        <?php endif; ?>
        <?php if ($canDelete): ?>
            <button type="button" class="btn btn--danger btn--icon" data-tooltip="Delete preset" aria-label="Delete preset"
                    data-action="task-options.delete-preset">
                <i class="<?= Icon::DeleteItem->classes() ?> button-icon" aria-hidden="true"></i>
            </button>
        <?php endif; ?>
    <?php endif; ?>
</div>
