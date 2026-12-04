<?php

declare(strict_types=1);
use App\Web\Presenters\ViewEscape;

/**
 * One segmented control of the sync settings dialog, writing the hidden input
 * `$segName` of its form. The dialog's module presses an item into the input.
 *
 * @param string $segName the input's name
 * @param string $segLabel the control's accessible name
 * @param array<string|int, string> $segOptions value to name
 * @param string $segCurrent the value pressed
 */

/** @var string $segName */
/** @var string $segLabel */
/** @var array<string|int, string> $segOptions */
/** @var string $segCurrent */
?>
<input type="hidden" name="<?= ViewEscape::escape($segName) ?>" value="<?= ViewEscape::escape($segCurrent) ?>">
<div class="segmented-control" role="group" aria-label="<?= ViewEscape::escape($segLabel) ?>">
    <?php foreach ($segOptions as $segValue => $segText): ?>
        <button type="button" class="segmented-control__item" data-action="ttag-sync.segment"
                data-name="<?= ViewEscape::escape($segName) ?>" data-value="<?= ViewEscape::escape((string) $segValue) ?>"
                aria-pressed="<?= (string) $segValue === $segCurrent ? 'true' : 'false' ?>"><?= ViewEscape::escape($segText) ?></button>
    <?php endforeach; ?>
</div>
