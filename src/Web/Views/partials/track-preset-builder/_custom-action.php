<?php

declare(strict_types=1);

use App\Web\Presenters\ComboField;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\TrackEditor\TrackCustomRuleFormMapper;

/**
 * One action of a custom rule: THEN or AND, the action, what it needs, then remove and add.
 *
 * The action list offers only actions whose property no other row of the rule sets, so a
 * rule sets each property once. An After rule's list leaves out the actions it cannot take.
 *
 * @var int $ruleIndex
 * @var string $ruleBase
 * @var string $ruleKey
 * @var int $ruleNumber
 * @var string $rowState
 * @var bool $ruleEnabled
 * @var string $ruleTiming before or after
 * @var list<array{type: string, value: string, flag: string, state: string, pattern: string, replacement: string, flags: string}> $actions
 * @var int $actionIndex
 * @var array{type: string, value: string, flag: string, state: string, pattern: string, replacement: string, flags: string} $action
 * @var array<string, string> $actionLabels
 * @var array<string, string> $flagLabels
 * @var array<string, string> $languageNames
 * @var callable(array<string, string>): string $customEditHtml The htmx attributes of a structural edit, escaped by _custom-rules.php.
 * @var callable(string): string $customAutofocus
 */

$actionBase = "{$ruleBase}[actions][$actionIndex]";
$actionKey = "$ruleKey-act-$actionIndex";
$actionLabel = "Rule $ruleNumber, action " . ($actionIndex + 1);
$actionType = $action['type'];
$structural = static fn(string $id): string => ' hx-trigger="change consume"' . $customEditHtml(['_focus' => $id]) . $customAutofocus($id);
$textPlaceholders = ['title' => 'Title', 'title_template' => 'Title template', 'append' => 'Text to append', 'prepend' => 'Text to prepend'];
?>
<div class="shared-builder-row tpb-crule-row <?= ViewEscape::escape($rowState) ?>" role="group" aria-label="<?= ViewEscape::escape($actionLabel) ?>">
    <?php $ctlPart = $actionIndex === 0 ? 'remove' : ''; require __DIR__ . '/_custom-rule-ctl.php'; ?>
    <span class="tpb-crule-lead<?= $actionIndex === 0 ? '' : ' tpb-crule-lead--join' ?>"><?= $actionIndex === 0 ? 'THEN' : 'AND' ?></span>
    <?= ComboField::html(
        array_map(static fn(string $typeValue): array => ['value' => $typeValue, 'label' => $actionLabels[$typeValue]], TrackCustomRuleFormMapper::actionTypesFor($actions, $actionIndex, $ruleTiming)),
        $actionType,
        ['name' => "{$actionBase}[type]", 'ariaLabel' => $actionLabel, 'className' => 'combobox--sm'],
        ['id' => "$actionKey-type", 'class' => 'tpb-crule-action'],
        $structural("$actionKey-type"),
    ) ?>
    <span class="tpb-crule-values">
        <?php if ($actionType === 'language'): ?>
            <?php
            $selectName = "{$actionBase}[value]";
            $selectValue = $action['value'];
            $selectLabel = "$actionLabel language";
            require __DIR__ . '/_language-select.php';
            ?>
        <?php elseif ($actionType === 'flag'): ?>
            <?= ComboField::html(
                array_map(static fn(string $flagValue): array => ['value' => $flagValue, 'label' => $flagLabels[$flagValue]], TrackCustomRuleFormMapper::flagsFor($actions, $actionIndex, $ruleTiming)),
                $action['flag'],
                ['name' => "{$actionBase}[flag]", 'ariaLabel' => "$actionLabel flag", 'className' => 'combobox--sm'],
                ['id' => "$actionKey-flag", 'class' => 'tpb-crule-list'],
                $structural("$actionKey-flag"),
            ) ?>
            <?= ComboField::html(
                ComboField::options(['on' => 'On', 'off' => 'Off']),
                $action['state'],
                ['name' => "{$actionBase}[state]", 'ariaLabel' => "$actionLabel flag state", 'className' => 'combobox--sm'],
                ['id' => "$actionKey-state", 'class' => 'tpb-crule-list'],
            ) ?>
        <?php elseif ($actionType === 'replace'): ?>
            <input type="text" id="<?= ViewEscape::escape("$actionKey-pattern") ?>" name="<?= ViewEscape::escape($actionBase) ?>[pattern]" value="<?= ViewEscape::escape($action['pattern']) ?>"
                   placeholder="Pattern" aria-label="<?= ViewEscape::escape("$actionLabel pattern") ?>" autocomplete="off" spellcheck="false">
            <input type="text" id="<?= ViewEscape::escape("$actionKey-replacement") ?>" name="<?= ViewEscape::escape($actionBase) ?>[replacement]" value="<?= ViewEscape::escape($action['replacement']) ?>"
                   placeholder="Replacement" aria-label="<?= ViewEscape::escape("$actionLabel replacement") ?>" autocomplete="off">
            <input type="hidden" name="<?= ViewEscape::escape($actionBase) ?>[flags]" value="<?= ViewEscape::escape($action['flags']) ?>">
        <?php elseif (isset($textPlaceholders[$actionType])): ?>
            <input type="text" id="<?= ViewEscape::escape("$actionKey-value") ?>" name="<?= ViewEscape::escape($actionBase) ?>[value]" value="<?= ViewEscape::escape($action['value']) ?>"
                   placeholder="<?= ViewEscape::escape($textPlaceholders[$actionType]) ?>" aria-label="<?= ViewEscape::escape("$actionLabel text") ?>" autocomplete="off">
        <?php endif; ?>
    </span>
    <span class="shared-builder-row-actions">
        <button type="button" id="<?= ViewEscape::escape("$actionKey-remove") ?>" class="shared-builder-row-action shared-builder-row-remove"
                aria-label="Remove <?= ViewEscape::escape(lcfirst($actionLabel)) ?>"
                <?= $customEditHtml(['_edit' => 'remove', '_target' => "custom_rules.$ruleIndex.actions", '_index' => (string) $actionIndex, '_focus' => "$ruleKey-act-" . max($actionIndex - 1, 0) . '-add']) ?>>−</button>
        <button type="button" id="<?= ViewEscape::escape("$actionKey-add") ?>" class="shared-builder-row-action shared-builder-row-add"
                aria-label="Add an action after <?= ViewEscape::escape(lcfirst($actionLabel)) ?>"
                <?= $customEditHtml(['_edit' => 'add', '_target' => "custom_rules.$ruleIndex.actions", '_index' => (string) $actionIndex, '_focus' => "$ruleKey-act-" . ($actionIndex + 1) . '-type']) ?><?= $customAutofocus("$actionKey-add") ?>>+</button>
    </span>
</div>
