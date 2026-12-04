<?php

declare(strict_types=1);

use App\Tasks\TrackEdit\Recipe\V2\SortCriterion;
use App\Tasks\TrackEdit\StreamKind;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\TrackEditor\TrackPresetLabels;

/**
 * Order: a list of sort rules, top rule first, drawn as shared builder rows.
 *
 * A rule that ranks by values holds a ranked list, and any other rule a direction. Changing
 * a rule's criterion redraws the section, because the row's controls change with it. A
 * rule's handle moves it by dragging or by Alt and an arrow key, and its id names the
 * criterion, which is unique in the list, so focus follows the rule it moved.
 *
 * @var string $kind
 * @var StreamKind $streamKind
 * @var array<string, array<string, mixed>> $type
 * @var string $trackNoun
 * @var callable(array<string, string>): string $editAttributesHtml The htmx attributes of a structural edit, escaped by _section.php.
 * @var callable(string): string $autofocus
 */

/** @var array{mode: string, rules: list<array{by: string, values: list<string>, direction: string}>} $order */
$order = $type['order'];
/** @var array{mode: string, languages: list<string>} $keep */
$keep = $type['keep'];
$orderLabelId = "tpb-$kind-order-label";
$criterionLabels = TrackPresetLabels::CRITERIA;
$offered = SortCriterion::offeredFor($streamKind);
$used = array_column($order['rules'], 'by');
$addRuleId = "tpb-$kind-order-add";
$copyId = "tpb-$kind-order-copy";
?>
<div class="modal-form-row tpb-setting" data-setting="order" data-checked="<?= ViewEscape::escape($order['mode']) ?>">
    <div class="modal-form-key">
        <span class="modal-form-label" id="<?= ViewEscape::escape($orderLabelId) ?>">Order</span>
        <p class="modal-form-desc"><?= ViewEscape::escape(ucfirst($trackNoun)) ?>s are sorted by these rules, top rule first.</p>
    </div>
    <div class="modal-form-control">
        <?php
        $modesName = "{$kind}[order][mode]";
        $modesValue = $order['mode'];
        $modesOptions = ['leave' => 'Leave as Is', 'sort' => 'Sort'];
        $modesLabelId = $orderLabelId;
        $modesClass = 'tpb-mode-radio';
        $modesSmall = false;
        require __DIR__ . '/_modes.php';
        ?>
        <div class="tpb-mode-panel tpb-when" data-when="sort">
            <?php if ($order['rules'] !== []): ?>
                <div class="shared-builder-rows tpb-rules" role="list" aria-label="Sort rules" data-tpb-rank-list>
                    <?php foreach ($order['rules'] as $ruleIndex => $rule): ?>
                        <?php
                        $criterion = SortCriterion::from($rule['by']);
                        $ruleBase = "{$kind}[order][rules][$ruleIndex]";
                        $ruleId = "tpb-$kind-rule-$ruleIndex";
                        $handleId = "tpb-$kind-rule-{$rule['by']}-handle";
                        $ruleNumber = (int) $ruleIndex + 1;
                        ?>
                        <div class="shared-builder-row tpb-rule" role="listitem" aria-label="Sort rule <?= $ruleNumber ?>" data-tpb-rank-item>
                            <div class="shared-builder-row-ctl">
                                <button type="button" class="shared-builder-drag-handle" id="<?= ViewEscape::escape($handleId) ?>" draggable="true"
                                        aria-label="Move sort rule <?= $ruleNumber ?>" aria-keyshortcuts="Alt+ArrowUp Alt+ArrowDown"
                                        data-tooltip="Drag, or press Alt and an arrow key, to move this rule."
                                        hx-trigger="tpb-move"<?= $editAttributesHtml(['_edit' => 'move', '_target' => "$kind.order.rules", '_index' => (string) $ruleIndex, '_focus' => $handleId]) ?><?= $autofocus($handleId) ?>>&#x28FF;</button>
                                <span class="shared-builder-row-num" aria-hidden="true"><?= $ruleNumber ?></span>
                            </div>
                            <select id="<?= ViewEscape::escape($ruleId) ?>-by" class="control control--sm" name="<?= ViewEscape::escape($ruleBase) ?>[by]"
                                    aria-label="Sort rule <?= $ruleNumber ?>"
                                    hx-trigger="change consume"<?= $editAttributesHtml(['_focus' => "$ruleId-by"]) ?><?= $autofocus("$ruleId-by") ?>>
                                <?php foreach ($offered as $option): ?>
                                    <?php if ($option->value === $rule['by'] || !in_array($option->value, $used, true)): ?>
                                        <option value="<?= ViewEscape::escape($option->value) ?>"<?= $option->value === $rule['by'] ? ' selected' : '' ?>><?= ViewEscape::escape($criterionLabels[$option->value]) ?></option>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </select>
                            <div class="shared-builder-value-cell">
                                <?php if ($criterion->ranksByValues()): ?>
                                    <?php
                                    $listName = "{$ruleBase}[values]";
                                    $listValues = $rule['values'];
                                    $listTarget = "$kind.order.rules.$ruleIndex.values";
                                    $listType = $criterion === SortCriterion::Language ? 'language' : 'format';
                                    $listLabel = $criterion === SortCriterion::Language ? 'Languages in rank order' : 'Formats in rank order';
                                    $listAllowOriginal = $criterion === SortCriterion::Language;
                                    $listAllowNoLanguage = $criterion === SortCriterion::Language;
                                    $listRanked = true;
                                    require __DIR__ . '/_tokens.php';
                                    ?>
                                <?php else: ?>
                                    <?php
                                    $modesName = "{$ruleBase}[direction]";
                                    $modesValue = $rule['direction'];
                                    $modesOptions = TrackPresetLabels::directions($rule['by']);
                                    $modesLabelId = "$ruleId-by";
                                    $modesClass = 'tpb-direction-radio';
                                    $modesSmall = true;
                                    require __DIR__ . '/_modes.php';
                                    ?>
                                <?php endif; ?>
                            </div>
                            <button type="button" class="shared-builder-row-action shared-builder-row-remove" aria-label="Remove sort rule <?= $ruleNumber ?>"
                                    <?= $editAttributesHtml(['_edit' => 'remove', '_target' => "$kind.order.rules", '_index' => (string) $ruleIndex, '_focus' => $addRuleId]) ?>>&times;</button>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <div class="tpb-rule-actions">
                <?php if (count($used) < count($offered)): ?>
                    <button type="button" id="<?= ViewEscape::escape($addRuleId) ?>" class="btn btn--sm"
                            <?= $editAttributesHtml(['_edit' => 'add', '_target' => "$kind.order.rules", '_focus' => $addRuleId]) ?><?= $autofocus($addRuleId) ?>>Add Sort Rule</button>
                <?php endif; ?>
                <?php if ($keep['languages'] !== []): ?>
                    <button type="button" id="<?= ViewEscape::escape($copyId) ?>" class="btn btn--sm btn--ghost tpb-copy-languages"
                            data-tooltip="Ranks the languages of Tracks to Keep in a Language rule."
                            <?= $editAttributesHtml(['_edit' => 'copy', '_target' => "$kind.order.rules", '_focus' => $copyId]) ?><?= $autofocus($copyId) ?>>Copy Kept Languages</button>
                <?php endif; ?>
            </div>
            <span class="field-help">A rule decides only between tracks the rules above it tie on. Tracks still tied keep their current order.</span>
        </div>
    </div>
</div>
