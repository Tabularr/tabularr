<?php
declare(strict_types=1);

use App\MediaTable\Presets\PresetLimits;
use App\Web\Presenters\ViewEscape;

/**
 * The Description field of a column, filter, or style preset builder, which `app/preset-description`
 * fills and reads. It is the Tracks Preset Builder's field, with the same limit and the same words.
 *
 * @var 'column'|'filter'|'style' $builderKind
 */
$descriptionId = ViewEscape::escape($builderKind) . '-builder-description';
?>
<div class="shared-builder-header-description">
    <label class="shared-builder-field-label" for="<?= $descriptionId ?>">Description</label>
    <input type="text" id="<?= $descriptionId ?>" class="control control--sm shared-builder-description"
           maxlength="<?= PresetLimits::DESCRIPTION_LENGTH ?>" placeholder="<?= PresetLimits::DESCRIPTION_PLACEHOLDER ?>" autocomplete="off">
</div>
