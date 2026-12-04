<?php
declare(strict_types=1);

use App\Web\Presenters\ViewEscape;

/**
 * Where a preset builder's Templates view takes its presets from. The view opens on Included.
 *
 * @var 'column'|'filter'|'style' $builderKind
 */
?>
<div id="<?= ViewEscape::escape($builderKind) ?>-builder-templates-origin" class="segmented-control segmented-control--sm segmented-control--fill" role="group" aria-label="Where presets come from">
    <button class="segmented-control__item is-active" type="button" aria-pressed="true" data-origin="included" data-action="builder.template-origin">Included <span class="preset-browser-origin-count"></span></button>
    <button class="segmented-control__item" type="button" aria-pressed="false" data-origin="online" data-action="builder.template-origin">Online <span class="preset-browser-origin-count"></span></button>
</div>
