<?php
declare(strict_types=1);

use App\Web\Config\Icon;

/**
 * Add to Preset in a preset builder's Templates view. `app/templates` holds it until a template
 * is chosen.
 *
 * @var 'column'|'filter'|'style' $builderKind
 */
?>
<button class="btn btn--secondary" type="button" id="<?= $builderKind ?>-builder-templates-add" disabled
        data-action="builder.add-template"
        data-tooltip="Adds the templates you choose to the open preset, which is not saved until you save it.">
    <i class="<?= Icon::AddItem->classes() ?> button-icon" aria-hidden="true"></i>Add to Preset
</button>
