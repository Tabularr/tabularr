<?php

declare(strict_types=1);

use App\Tasks\TrackEdit\Recipe\V2\NamesRole;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TitleFormat\TrackTitleTokens;
use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\TrackEditor\TrackPresetLabels;

/**
 * Track Names: the title a player shows for each track of the type.
 *
 * Template is the template input of Edit Tracks' title formats, which
 * app/track-preset-template builds into the field and keeps in step with the hidden
 * template field. The buttons under it insert the tokens used most, and the line under them
 * shows the template on an example track. Each exception row pairs a role with its own
 * template input, and a track takes the first row whose role it has. A row's handle moves
 * it by dragging or by Alt and an arrow key, and its id names the role, which is unique.
 *
 * @var string $kind
 * @var StreamKind $streamKind
 * @var array<string, array<string, mixed>> $type
 * @var string $trackNoun
 * @var callable(array<string, string>): string $editAttributesHtml The htmx attributes of a structural edit, escaped by _section.php.
 * @var callable(string): string $autofocus
 * @var array<string, list<string>> $warnings TrackPresetWarnings, by place
 */

/** @var array{mode: string, template: string, exceptions: list<array{role: string, template: string}>} $names */
$names = $type['names'];
$namesLabelId = "tpb-$kind-names-label";
$namesOptions = $streamKind === StreamKind::Video
    ? ['leave' => 'Leave as Is', 'template' => 'Template', 'clear' => 'Clear']
    : ['leave' => 'Leave as Is', 'language_name' => 'Language Name', 'template' => 'Template', 'clear' => 'Clear'];
$parts = array_values(array_filter(
    TrackTitleTokens::catalog(),
    static fn(array $part): bool => in_array($kind, $part['kinds'], true),
));
$catalogJson = ViewEscape::jsonAttribute($parts);
$partLabels = array_column($parts, 'label', 'id');
$quickParts = match ($streamKind) {
    StreamKind::Audio => ['language_name', 'codec', 'channels', 'channel_layout', 'properties'],
    StreamKind::Text => ['language_name', 'properties', 'codec'],
    StreamKind::Video => ['resolution', 'codec', 'hdr', 'language_name'],
};
$templateId = "tpb-$kind-names-template";
$roleLabels = TrackPresetLabels::NAMES_ROLES;
$offeredRoles = NamesRole::offeredFor($streamKind);
$exceptions = $names['exceptions'];
$usedRoles = array_column($exceptions, 'role');
$addExceptionId = "tpb-$kind-names-add-exception";
?>
<div class="modal-form-row tpb-setting" data-setting="names" data-checked="<?= ViewEscape::escape($names['mode']) ?>">
    <div class="modal-form-key">
        <span class="modal-form-label" id="<?= ViewEscape::escape($namesLabelId) ?>">Track Names</span>
        <p class="modal-form-desc">The title a player shows for each <?= ViewEscape::escape($trackNoun) ?> is rewritten.</p>
    </div>
    <div class="modal-form-control">
        <?php
        $modesName = "{$kind}[names][mode]";
        $modesValue = $names['mode'];
        $modesOptions = $namesOptions;
        $modesLabelId = $namesLabelId;
        $modesClass = 'tpb-mode-radio';
        $modesSmall = false;
        require __DIR__ . '/_modes.php';
        ?>
        <div class="tpb-mode-panel tpb-when" data-when="template">
            <div class="tpb-template tpb-template-main" data-kind="<?= ViewEscape::escape($kind) ?>" data-catalog="<?= $catalogJson ?>"
                 data-on-mount="track-preset.mount-template">
                <input type="hidden" id="<?= ViewEscape::escape($templateId) ?>" name="<?= ViewEscape::escape($kind) ?>[names][template]"
                       value="<?= ViewEscape::escape($names['template']) ?>" data-tpb-template-value>
                <div class="tpb-template-line">
                    <div class="tpb-template-field" data-tpb-template-field></div>
                    <?php if (count($usedRoles) < count($offeredRoles)): ?>
                        <button type="button" id="<?= ViewEscape::escape($addExceptionId) ?>" class="btn btn--sm btn--ghost"
                                data-tooltip="Gives tracks with a role, such as forced, a template of their own."
                                <?= $editAttributesHtml(['_edit' => 'add', '_target' => "$kind.names.exceptions", '_focus' => "tpb-$kind-exception-" . count($exceptions) . '-role']) ?><?= $autofocus($addExceptionId) ?>><?= Icon::AddItem->html() ?> Exception</button>
                    <?php endif; ?>
                </div>
                <div class="tpb-template-tokens" role="group" aria-label="Insert a token">
                    <?php foreach ($quickParts as $partId): ?>
                        <?php if (isset($partLabels[$partId])): ?>
                            <button type="button" class="btn btn--sm btn--ghost" data-token="<?= ViewEscape::escape($partId) ?>"
                                    data-action="track-preset.insert-token" data-action-mousedown="track-preset.keep-caret"><?= ViewEscape::escape($partLabels[$partId]) ?></button>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
                <span class="field-help" data-tpb-template-example aria-live="polite"></span>
            </div>
            <?php if ($exceptions !== []): ?>
                <div class="shared-builder-rows tpb-rules" role="list" aria-label="Exceptions" data-tpb-rank-list>
                    <?php foreach ($exceptions as $exceptionIndex => $exception): ?>
                        <?php
                        $exceptionBase = "{$kind}[names][exceptions][$exceptionIndex]";
                        $exceptionId = "tpb-$kind-exception-$exceptionIndex";
                        $handleId = "tpb-$kind-exception-{$exception['role']}-handle";
                        $exceptionNumber = (int) $exceptionIndex + 1;
                        ?>
                        <div class="shared-builder-row tpb-rule" role="listitem" aria-label="Exception <?= $exceptionNumber ?>" data-tpb-rank-item>
                            <div class="shared-builder-row-ctl">
                                <button type="button" class="shared-builder-drag-handle" id="<?= ViewEscape::escape($handleId) ?>" draggable="true"
                                        aria-label="Move exception <?= $exceptionNumber ?>" aria-keyshortcuts="Alt+ArrowUp Alt+ArrowDown"
                                        data-tooltip="Drag, or press Alt and an arrow key, to move this exception."
                                        hx-trigger="tpb-move"<?= $editAttributesHtml(['_edit' => 'move', '_target' => "$kind.names.exceptions", '_index' => (string) $exceptionIndex, '_focus' => $handleId]) ?><?= $autofocus($handleId) ?>>&#x28FF;</button>
                                <span class="shared-builder-row-num" aria-hidden="true"><?= $exceptionNumber ?></span>
                            </div>
                            <select id="<?= ViewEscape::escape($exceptionId) ?>-role" class="control control--sm" name="<?= ViewEscape::escape($exceptionBase) ?>[role]"
                                    aria-label="Role of exception <?= $exceptionNumber ?>"
                                    hx-trigger="change consume"<?= $editAttributesHtml(['_focus' => "$exceptionId-role"]) ?><?= $autofocus("$exceptionId-role") ?>>
                                <?php foreach ($offeredRoles as $role): ?>
                                    <?php if ($role->value === $exception['role'] || !in_array($role->value, $usedRoles, true)): ?>
                                        <option value="<?= ViewEscape::escape($role->value) ?>"<?= $role->value === $exception['role'] ? ' selected' : '' ?>><?= ViewEscape::escape($roleLabels[$role->value]) ?></option>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </select>
                            <div class="shared-builder-value-cell tpb-template" data-kind="<?= ViewEscape::escape($kind) ?>" data-catalog="<?= $catalogJson ?>"
                                 data-label="Template of exception <?= $exceptionNumber ?>" data-on-mount="track-preset.mount-template">
                                <input type="hidden" id="<?= ViewEscape::escape($exceptionId) ?>-template" name="<?= ViewEscape::escape($exceptionBase) ?>[template]"
                                       value="<?= ViewEscape::escape($exception['template']) ?>" data-tpb-template-value>
                                <div class="tpb-template-field" data-tpb-template-field></div>
                            </div>
                            <button type="button" class="shared-builder-row-action shared-builder-row-remove" aria-label="Remove exception <?= $exceptionNumber ?>"
                                    <?= $editAttributesHtml(['_edit' => 'remove', '_target' => "$kind.names.exceptions", '_index' => (string) $exceptionIndex, '_focus' => $addExceptionId]) ?>>&times;</button>
                        </div>
                    <?php endforeach; ?>
                </div>
                <span class="field-help">A <?= ViewEscape::escape($trackNoun) ?> takes the first exception whose role it has. Every other <?= ViewEscape::escape($trackNoun) ?> takes the template above.</span>
            <?php endif; ?>
        </div>
        <span class="field-help tpb-when" data-when="language_name">Each <?= ViewEscape::escape($trackNoun) ?> is named for its language, such as English.</span>
        <span class="field-help tpb-when" data-when="clear">Every <?= ViewEscape::escape($trackNoun) ?> loses its title.</span>
        <?php
        $warningsKey = "$kind-names";
        require __DIR__ . '/_warnings.php';
        ?>
    </div>
</div>
