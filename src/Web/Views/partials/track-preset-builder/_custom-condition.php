<?php

declare(strict_types=1);

use App\Web\Presenters\ComboField;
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
        <?= ComboField::html(
            ComboField::options(['and' => 'AND', 'or' => 'OR']),
            $condition['join'],
            ['name' => "{$conditionBase}[join]", 'ariaLabel' => "$conditionLabel join", 'className' => 'combobox--sm'],
            ['id' => "$conditionKey-join", 'class' => 'tpb-crule-join'],
        ) ?>
    <?php endif; ?>
    <?= ComboField::html(
        array_map(static fn(string $sourceValue): array => ['value' => $sourceValue, 'label' => $sourceLabels[$sourceValue]], array_keys(TrackCustomRuleFormMapper::SOURCES)),
        $condition['source'],
        ['name' => "{$conditionBase}[source]", 'ariaLabel' => "$conditionLabel source", 'className' => 'combobox--sm'],
        ['id' => "$conditionKey-source", 'class' => 'tpb-crule-list'],
        $structural("$conditionKey-source"),
    ) ?>
    <?= ComboField::html(
        array_map(static fn(string $fieldValue): array => ['value' => $fieldValue, 'label' => $fieldLabels[$fieldValue]], TrackCustomRuleFormMapper::SOURCES[$condition['source']]),
        $condition['field'],
        ['name' => "{$conditionBase}[field]", 'ariaLabel' => "$conditionLabel field", 'className' => 'combobox--sm'],
        ['id' => "$conditionKey-field", 'class' => 'tpb-crule-list'],
        $structural("$conditionKey-field"),
    ) ?>
    <?= ComboField::html(
        array_map(static fn(string $operatorValue): array => ['value' => $operatorValue, 'label' => $operatorLabels[$operatorValue]], TrackCustomRuleFormMapper::OPERATORS[$fieldKind]),
        $condition['operator'],
        ['name' => "{$conditionBase}[operator]", 'ariaLabel' => "$conditionLabel operator", 'className' => 'combobox--sm'],
        ['id' => "$conditionKey-operator", 'class' => 'tpb-crule-list'],
        $structural("$conditionKey-operator"),
    ) ?>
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
