<?php

declare(strict_types=1);
use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;

/** @var array{presets: list<array{id: int, name: string, task: string, options: array<string, mixed>, menu: array<string, string>}>, preset: string, saveTask?: string} $options */
$presetChoices = [['value' => '', 'label' => 'Default']];
$presetValues = [];
if ($options['preset'] === 'custom') {
    $presetChoices[] = ['value' => 'custom', 'label' => 'Custom', 'disabled' => true];
}
foreach ($options['presets'] as $preset) {
    $id = (string) $preset['id'];
    $presetChoices[] = $preset['menu'];
    $presetValues[$id] = $preset['options'];
}
$presetCombo = ViewEscape::jsonAttribute(['name' => 'subtitle_step_preset', 'options' => $presetChoices, 'value' => $options['preset'], 'className' => 'sm-preset-combo']);
$saveTask = $options['saveTask'] ?? '';
?>
<div class="sm-preset" aria-label="Preset" data-combo="<?= $presetCombo ?>"
     data-preset-values="<?= ViewEscape::jsonAttribute($presetValues) ?>"
     data-action-change="subtitles.step-preset"></div>
<?php if ($saveTask !== ''): ?>
    <span class="sm-preset-save" data-step-keep="preset-save-as" data-save-task="<?= ViewEscape::escape($saveTask) ?>">
        <button type="button" class="btn btn--xs btn--ghost" data-action="subtitles.preset-save-as" data-tooltip="Saves these options as a new preset of this task"><?= Icon::Save->html() ?> Save As</button>
        <span hidden data-save-name>
            <input type="text" class="control control--sm" aria-label="New preset name" placeholder="New preset name" autocomplete="off" data-preset-name>
            <button type="button" class="btn btn--xs btn--ghost" data-action="subtitles.preset-save-cancel"><?= Icon::ActionCancel->html() ?> Cancel</button>
            <button type="button" class="btn btn--xs btn--secondary" data-action="subtitles.preset-save-confirm"><?= Icon::ActionApply->html() ?> Save</button>
        </span>
    </span>
<?php endif; ?>
