<?php
declare(strict_types=1);

use App\Web\Config\Icon;

/**
 * Merge Presets in a preset builder's menu. `app/preset-merge` holds it while there are not two
 * presets to merge.
 *
 * @var 'column'|'style' $builderKind
 */
?>
<button id="<?= $builderKind ?>-builder-merge-open" class="menu-item" type="button" role="menuitem"
        data-action="builder.open-merge">
    <i class="<?= Icon::PresetMerge->classes() ?> menu-item-icon" aria-hidden="true"></i>Merge Presets…
</button>
