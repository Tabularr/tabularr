<?php

declare(strict_types=1);

use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\MetadataChoicesChanges;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * What Changes of the Metadata Choices dialog. An answer to a touched field also draws the line under
 * each field again, out of band.
 *
 * @var MetadataChoicesChanges $changes
 * @var string $lineHtml One of its lines, markup with every value escaped.
 * @var bool $outOfBand
 */

/** @var MetadataChoicesChanges $changes */
?>
<ul class="metadata-choices-changes__list">
    <?php foreach ($changes->lines as $lineHtml): ?>
        <li><?= $lineHtml ?></li>
    <?php endforeach; ?>
    <?php foreach ($changes->warnings as $warning): ?>
        <li><?= InlineStatus::html($warning, StatusTone::Warning, small: true) ?></li>
    <?php endforeach; ?>
</ul>
<?php if (($outOfBand ?? false) === true): ?>
    <?php foreach ($changes->fieldLines as $part => $lineHtml): ?>
        <p class="field-help" id="metadata-choice-<?= ViewEscape::escape($part) ?>-line" hx-swap-oob="true"><?= $lineHtml ?></p>
    <?php endforeach; ?>
<?php endif; ?>
