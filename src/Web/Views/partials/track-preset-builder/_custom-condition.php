<?php

declare(strict_types=1);

use App\Web\Presenters\ViewEscape;
use App\Web\Services\TrackEditor\TrackCustomRuleFormMapper;

/**
 * One condition of a custom rule: IF or the AND and OR join, then the source, the field, the
 * operator and the value, then remove and add.
 *
 * @var int $ruleIndex
 * @var string $ruleBase
 * @var string $ruleKey
 * @var int $ruleNumber
 * @var string $rowState
 * @var bool $ruleEnabled
 * @var int $conditionIndex
 * @var int $conditionGroup
 * @var array{join: string, source: string, field: string, operator: string, value: string} $condition
 * @var array<string, string> $sourceLabels
 * @var array<string, string> $fieldLabels
 * @var array<string, string> $operatorLabels
 * @var array<string, string> $languageNames
 * @var callable(array<string, string>): string $customEditHtml The htmx attributes of a structural edit, escaped by _custom-rules.php.
 * @var callable(string): string $customAutofocus
 */

$conditionBase = "{$ruleBase}[conditions][$conditionIndex]";
$conditionKey = "$ruleKey-cond-$conditionIndex";
$conditionNumber = $conditionIndex + 1;
$conditionLabel = "Rule $ruleNumber, condition $conditionNumber";
$fieldKind = TrackCustomRuleFormMapper::FIELD_KINDS[$condition['field']];
$structural = static fn(string $id): string => ' hx-trigger="change consume"' . $customEditHtml(['_focus' => $id]) . $customAutofocus($id);
$groupClass = $conditionGroup % 2 === 1 ? 'shared-builder-row--group-alt' : '';
?>
<div class="shared-builder-row tpb-crule-row <?= ViewEscape::escape(trim($groupClass . ' ' . $rowState)) ?>" role="group" aria-label="<?= ViewEscape::escape($conditionLabel) ?>">
    <?php $ctlPart = $conditionIndex === 0 ? 'enabled' : ''; require __DIR__ . '/_custom-rule-ctl.php'; ?>
    <?php if ($conditionIndex === 0): ?>
        <span class="tpb-crule-lead">IF</span>
    <?php else: ?>
        <select id="<?= ViewEscape::escape("$conditionKey-join") ?>" class="control control--sm tpb-crule-join" name="<?= ViewEscape::escape($conditionBase) ?>[join]" aria-label="<?= ViewEscape::escape("$conditionLabel join") ?>">
            <option value="and"<?= $condition['join'] === 'and' ? ' selected' : '' ?>>AND</option>
            <option value="or"<?= $condition['join'] === 'or' ? ' selected' : '' ?>>OR</option>
        </select>
    <?php endif; ?>
    <select id="<?= ViewEscape::escape("$conditionKey-source") ?>" class="control control--sm" name="<?= ViewEscape::escape($conditionBase) ?>[source]" aria-label="<?= ViewEscape::escape("$conditionLabel source") ?>"<?= $structural("$conditionKey-source") ?>>
        <?php foreach (TrackCustomRuleFormMapper::SOURCES as $sourceValue => $sourceFields): ?>
            <option value="<?= ViewEscape::escape($sourceValue) ?>"<?= $sourceValue === $condition['source'] ? ' selected' : '' ?>><?= ViewEscape::escape($sourceLabels[$sourceValue]) ?></option>
        <?php endforeach; ?>
    </select>
    <select id="<?= ViewEscape::escape("$conditionKey-field") ?>" class="control control--sm" name="<?= ViewEscape::escape($conditionBase) ?>[field]" aria-label="<?= ViewEscape::escape("$conditionLabel field") ?>"<?= $structural("$conditionKey-field") ?>>
        <?php foreach (TrackCustomRuleFormMapper::SOURCES[$condition['source']] as $fieldValue): ?>
            <option value="<?= ViewEscape::escape($fieldValue) ?>"<?= $fieldValue === $condition['field'] ? ' selected' : '' ?>><?= ViewEscape::escape($fieldLabels[$fieldValue]) ?></option>
        <?php endforeach; ?>
    </select>
    <select id="<?= ViewEscape::escape("$conditionKey-operator") ?>" class="control control--sm" name="<?= ViewEscape::escape($conditionBase) ?>[operator]" aria-label="<?= ViewEscape::escape("$conditionLabel operator") ?>"<?= $structural("$conditionKey-operator") ?>>
        <?php foreach (TrackCustomRuleFormMapper::OPERATORS[$fieldKind] as $operatorValue): ?>
            <option value="<?= ViewEscape::escape($operatorValue) ?>"<?= $operatorValue === $condition['operator'] ? ' selected' : '' ?>><?= ViewEscape::escape($operatorLabels[$operatorValue]) ?></option>
        <?php endforeach; ?>
    </select>
    <span class="tpb-crule-value">
        <?php if (TrackCustomRuleFormMapper::isValueless($condition['operator'])): ?>
        <?php elseif ($fieldKind === 'language' || $fieldKind === 'file_language'): ?>
            <?php
            $selectName = "{$conditionBase}[value]";
            $selectValue = $condition['value'];
            $selectLabel = "$conditionLabel language";
            require __DIR__ . '/_language-select.php';
            ?>
        <?php else: ?>
            <input type="text" id="<?= ViewEscape::escape("$conditionKey-value") ?>" name="<?= ViewEscape::escape($conditionBase) ?>[value]"
                   value="<?= ViewEscape::escape($condition['value']) ?>" placeholder="Value"
                   aria-label="<?= ViewEscape::escape("$conditionLabel value") ?>" autocomplete="off"<?= $fieldKind === 'number' ? ' inputmode="numeric"' : '' ?>>
        <?php endif; ?>
    </span>
    <span class="shared-builder-row-actions">
        <button type="button" id="<?= ViewEscape::escape("$conditionKey-remove") ?>" class="shared-builder-row-action shared-builder-row-remove"
                aria-label="Remove <?= ViewEscape::escape(lcfirst($conditionLabel)) ?>"
                <?= $customEditHtml(['_edit' => 'remove', '_target' => "custom_rules.$ruleIndex.conditions", '_index' => (string) $conditionIndex, '_focus' => "$ruleKey-cond-" . max($conditionIndex - 1, 0) . '-add']) ?>>−</button>
        <button type="button" id="<?= ViewEscape::escape("$conditionKey-add") ?>" class="shared-builder-row-action shared-builder-row-add"
                aria-label="Add a condition after <?= ViewEscape::escape(lcfirst($conditionLabel)) ?>"
                <?= $customEditHtml(['_edit' => 'add', '_target' => "custom_rules.$ruleIndex.conditions", '_index' => (string) $conditionIndex, '_focus' => "$ruleKey-cond-" . ($conditionIndex + 1) . '-source']) ?><?= $customAutofocus("$conditionKey-add") ?>>+</button>
    </span>
</div>
