<?php

declare(strict_types=1);

use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * One metadata choice as a row of a dialog's form: its picker, and the line that names the default.
 *
 * @var array{part: string, label: string, description: string, options: list<array{value: string, label: string, group?: string}>, value: string, searchable: bool, segmented: bool, line: string} $field
 * @var string $choiceAttribute The attribute that carries what the choice is.
 * @var string $choiceValue What the choice is to the dialog that holds it.
 * @var string $choiceName The name the picker posts.
 * @var string $lineHtml The field's line, markup with every value escaped.
 */

$id = 'metadata-choice-' . $field['part'];
$lineHtml = $field['line'];
?>
<div class="field modal-form-row">
    <div class="modal-form-key">
        <span class="modal-form-label"><?= ViewEscape::escape($field['label']) ?></span>
        <?php if ($field['description'] !== ''): ?>
            <p class="modal-form-desc"><?= OptionName::marked($field['description']) ?></p>
        <?php endif; ?>
    </div>
    <div class="modal-form-control">
        <?php if ($field['segmented']): ?>
            <div class="segmented-control" id="<?= ViewEscape::escape($id) ?>" <?= ViewEscape::escape($choiceAttribute) ?>="<?= ViewEscape::escape($choiceValue) ?>" role="radiogroup" aria-label="<?= ViewEscape::escape($field['label']) ?>">
                <?php foreach ($field['options'] as $index => $option): ?>
                    <input type="radio" class="segmented-control__input" id="<?= ViewEscape::escape($id) ?>-<?= (int) $index ?>" name="<?= ViewEscape::escape($choiceName) ?>" value="<?= ViewEscape::escape($option['value']) ?>"<?= $option['value'] === $field['value'] ? ' checked' : '' ?>><label class="segmented-control__item" for="<?= ViewEscape::escape($id) ?>-<?= (int) $index ?>"><?= ViewEscape::escape($option['label']) ?></label>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
        <div id="<?= ViewEscape::escape($id) ?>" <?= ViewEscape::escape($choiceAttribute) ?>="<?= ViewEscape::escape($choiceValue) ?>" data-combo="<?= ViewEscape::jsonAttribute([
            'name'       => $choiceName,
            'options'    => $field['options'],
            'value'      => $field['value'],
            'ariaLabel'  => $field['label'],
            'searchable' => $field['searchable'],
            'searchPlaceholder' => 'Search',
        ]) ?>"></div>
        <?php endif; ?>
        <p class="field-help" id="<?= ViewEscape::escape($id) ?>-line"><?= $lineHtml ?></p>
    </div>
</div>
