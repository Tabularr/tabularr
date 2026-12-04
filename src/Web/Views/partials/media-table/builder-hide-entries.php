<?php
declare(strict_types=1);

use App\Web\Config\Icon;

/**
 * Hide Preset and Show Preset in a preset builder's menu. `app/preset-hide` shows the one that
 * applies to the preset the builder edits.
 *
 * @var 'column'|'filter'|'style' $builderKind
 */
?>
<button id="<?= $builderKind ?>-builder-hide" class="menu-item" type="button" role="menuitem"
        data-action="builder.hide-preset">
    <i class="<?= Icon::PresetHide->classes() ?> menu-item-icon" aria-hidden="true"></i>Hide Preset
</button>
<button id="<?= $builderKind ?>-builder-show" class="menu-item" type="button" role="menuitem" hidden
        data-action="builder.show-preset">
    <i class="<?= Icon::PresetShow->classes() ?> menu-item-icon" aria-hidden="true"></i>Show Preset
</button>
