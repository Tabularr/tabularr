<?php

declare(strict_types=1);
use App\Web\Presenters\ViewEscape;

/**
 * The one language a mode such as A Language reads.
 *
 * @var string $selectName
 * @var string $selectValue
 * @var string $selectLabel
 * @var array<string, string> $languageNames
 */

$selectId = 'tpb-' . rtrim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($selectName)), '-');
?>
<select id="<?= ViewEscape::escape($selectId) ?>" class="control control--sm tpb-language-select" name="<?= ViewEscape::escape($selectName) ?>"
        aria-label="<?= ViewEscape::escape($selectLabel) ?>">
    <option value="">Choose…</option>
    <?php if ($selectValue !== '' && !isset($languageNames[$selectValue])): ?>
        <option value="<?= ViewEscape::escape($selectValue) ?>" selected><?= ViewEscape::escape($selectValue) ?></option>
    <?php endif; ?>
    <?php foreach ($languageNames as $optionCode => $optionName): ?>
        <option value="<?= ViewEscape::escape($optionCode) ?>"<?= $optionCode === $selectValue ? ' selected' : '' ?>><?= ViewEscape::textName($optionName) ?></option>
    <?php endforeach; ?>
</select>
