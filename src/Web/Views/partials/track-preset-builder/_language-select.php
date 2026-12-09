<?php

declare(strict_types=1);
use App\Web\Presenters\ComboField;

/**
 * The one language a mode such as A Language reads.
 *
 * @var string $selectName
 * @var string $selectValue
 * @var string $selectLabel
 * @var array<string, string> $languageNames
 */

$selectId = 'tpb-' . rtrim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($selectName)), '-');
// A code the list does not name stays chosen, under its code.
$languageOptions = [['value' => '', 'label' => 'Choose…']];
if ($selectValue !== '' && !isset($languageNames[$selectValue])) {
    $languageOptions[] = ['value' => $selectValue, 'label' => $selectValue];
}
foreach ($languageNames as $optionCode => $optionName) {
    $languageOptions[] = ['value' => (string) $optionCode, 'label' => $optionName];
}
?>
<?= ComboField::html(
    $languageOptions,
    $selectValue,
    ['name' => $selectName, 'ariaLabel' => $selectLabel, 'className' => 'combobox--sm', 'searchable' => true, 'searchPlaceholder' => 'Search languages'],
    ['id' => $selectId, 'class' => 'tpb-language-select'],
) ?>
