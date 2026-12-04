<?php

declare(strict_types=1);

use App\Web\Presenters\ViewEscape;

/**
 * One tag filter row: a field, an operator and a value, posted as
 * `filters[<index>][field|operator|value]`.
 *
 * The group dialog's join filters and the sync settings dialog's filters share it.
 * `title-tag-editor.js` adds a row from the dialog's template, removes one, and swaps the
 * operators when the field changes. A template row renders with `__index__` as its index.
 *
 * @param int|string $filterIndex the row's index in the posted `filters` list
 * @param string $filterField `name` or `titles`
 * @param string $filterOperator
 * @param string $filterValue
 */

/** @var int|string $filterIndex */
/** @var string $filterField */
/** @var string $filterOperator */
/** @var string $filterValue */
$filterOperators = [
    'name' => [
        ['value' => 'is', 'label' => 'Is'],
        ['value' => 'contains', 'label' => 'Contains'],
        ['value' => 'starts_with', 'label' => 'Starts With'],
        ['value' => 'ends_with', 'label' => 'Ends With'],
        ['value' => 'matches', 'label' => 'Matches'],
    ],
    'titles' => [['value' => 'more_than', 'label' => 'More Than'], ['value' => 'less_than', 'label' => 'Less Than']],
];
$filterField = $filterField === 'titles' ? 'titles' : 'name';
$filterChoices = $filterOperators[$filterField];
$fieldCombo = [
    'name' => 'filters[' . $filterIndex . '][field]',
    'value' => $filterField,
    'options' => [['value' => 'name', 'label' => 'Name'], ['value' => 'titles', 'label' => 'Titles']],
];
$operatorCombo = [
    'name' => 'filters[' . $filterIndex . '][operator]',
    'value' => in_array($filterOperator, array_column($filterChoices, 'value'), true) ? $filterOperator : $filterChoices[0]['value'],
    'options' => $filterChoices,
];
?>
<div class="ttag-filter-row" data-ttag-filter-row>
    <div data-combo="<?= ViewEscape::jsonAttribute($fieldCombo) ?>" data-action-change="ttag-editor.filter-field"></div>
    <div data-combo="<?= ViewEscape::jsonAttribute($operatorCombo) ?>" data-ttag-filter-operator></div>
    <input type="text" class="control" name="filters[<?= ViewEscape::escape((string) $filterIndex) ?>][value]" value="<?= ViewEscape::escape($filterValue) ?>"
           aria-label="Value" placeholder="Value" autocomplete="off" spellcheck="false">
    <button type="button" class="btn btn--icon btn--sm btn--ghost" data-tooltip="Remove filter" aria-label="Remove filter"
            data-action="ttag-editor.remove-filter">&times;</button>
</div>
