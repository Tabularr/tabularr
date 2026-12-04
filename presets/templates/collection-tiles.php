<?php

declare(strict_types=1);

use PresetSite\Collections\Collection;
use Site\View\Html;

/**
 * Collections as tiles, which `gallery.php` and `collections.php` require.
 *
 * @var list<Collection> $tiles
 */
?>
        <div class="ps-tiles">
<?php foreach ($tiles as $collection): ?>
            <a class="ps-tile" href="<?= Html::e($collection->url()) ?>">
                <b><?= Html::e($collection->name) ?></b>
                <span><?= Html::e(count($collection->presets) . (count($collection->presets) === 1 ? ' preset' : ' presets') . ' by ' . $collection->by()) ?></span>
                <span class="ps-tile-kinds"><?= Html::e($collection->kindsText()) ?></span>
            </a>
<?php endforeach; ?>
        </div>
