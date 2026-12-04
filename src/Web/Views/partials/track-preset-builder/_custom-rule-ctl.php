<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;

/**
 * The control column of a custom rule's row: the rule's checkbox, its move handle and its
 * number on its first row, the button that removes the rule on its first action row, and
 * nothing elsewhere.
 *
 * Turning the rule on or off redraws the section, which dims the rows of a rule that is off.
 *
 * @var string $ctlPart enabled, remove or an empty string
 * @var int $ruleIndex
 * @var string $ruleBase
 * @var string $ruleKey
 * @var int $ruleNumber
 * @var bool $ruleEnabled
 * @var string $ruleHandleId
 * @var callable(array<string, string>): string $customEditHtml The htmx attributes of a structural edit, escaped by _custom-rules.php.
 * @var callable(string): string $customAutofocus
 */
?>
<span class="shared-builder-row-ctl">
    <?php if ($ctlPart === 'enabled'): ?>
        <label class="shared-builder-enabled-label"><input type="checkbox" id="<?= ViewEscape::escape("$ruleKey-enabled") ?>" class="shared-builder-enabled-check" name="<?= ViewEscape::escape($ruleBase) ?>[enabled]" value="1" aria-label="Rule <?= (int) $ruleNumber ?> is on"<?= $ruleEnabled ? ' checked' : '' ?> hx-trigger="change consume"<?= $customEditHtml(['_focus' => "$ruleKey-enabled"]) ?><?= $customAutofocus("$ruleKey-enabled") ?>></label>
        <button type="button" class="shared-builder-drag-handle" id="<?= ViewEscape::escape($ruleHandleId) ?>" draggable="true"
                aria-label="Move rule <?= (int) $ruleNumber ?>" aria-keyshortcuts="Alt+ArrowUp Alt+ArrowDown"
                data-tooltip="Drag, or press Alt and an arrow key, to move this rule."
                hx-trigger="tpb-move"<?= $customEditHtml(['_edit' => 'move', '_target' => 'custom_rules', '_index' => (string) $ruleIndex, '_focus' => $ruleHandleId]) ?><?= $customAutofocus($ruleHandleId) ?>>&#x28FF;</button>
        <span class="shared-builder-row-num" aria-hidden="true"><?= (int) $ruleNumber ?></span>
    <?php elseif ($ctlPart === 'remove'): ?>
        <button type="button" id="<?= ViewEscape::escape("$ruleKey-remove") ?>" class="btn btn--ghost btn--sm btn--icon" aria-label="Remove rule <?= (int) $ruleNumber ?>"
                <?= $customEditHtml(['_edit' => 'remove', '_target' => 'custom_rules', '_index' => (string) $ruleIndex, '_focus' => 'tpb-custom-add']) ?>><?= Icon::DeleteItem->html() ?></button>
    <?php endif; ?>
</span>
