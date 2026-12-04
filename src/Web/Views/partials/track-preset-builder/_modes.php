<?php

declare(strict_types=1);
use App\Web\Presenters\ViewEscape;

/**
 * A segmented control of radios: the modes of a setting, or a choice inside one.
 *
 * `$modesClass` marks the radios CSS reads to show what the chosen mode needs.
 *
 * @var string $modesName
 * @var string $modesValue
 * @var array<string, string> $modesOptions
 * @var string $modesLabelId
 * @var string $modesClass
 * @var bool $modesSmall
 */

$modesIdBase = 'tpb-' . rtrim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($modesName)), '-');
?>
<div class="segmented-control<?= ($modesSmall ?? false) ? ' segmented-control--sm' : '' ?>" role="radiogroup" aria-labelledby="<?= ViewEscape::escape($modesLabelId) ?>">
    <?php foreach ($modesOptions as $modeValue => $modeLabel): ?>
        <?php $modeId = $modesIdBase . '-' . $modeValue; ?>
        <input type="radio" class="segmented-control__input <?= $modesClass ?>" id="<?= ViewEscape::escape($modeId) ?>" name="<?= ViewEscape::escape($modesName) ?>" value="<?= ViewEscape::escape($modeValue) ?>"<?= $modeValue === $modesValue ? ' checked' : '' ?>><label class="segmented-control__item" for="<?= ViewEscape::escape($modeId) ?>"><?= ViewEscape::escape($modeLabel) ?></label>
    <?php endforeach; ?>
</div>
