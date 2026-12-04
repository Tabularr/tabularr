<?php

declare(strict_types=1);

use PresetSite\Catalog\Preset;
use PresetSite\Ratings\Score;
use PresetSite\View\Stars;
use Site\View\Html;

/**
 * One preset's card in a list, which `gallery.php`, `person.php`, and `collection.php` require. One a person
 * made carries its author, its stars, its downloads, and when it was updated, and one of Tabularr's own none.
 *
 * @var Preset $preset
 * @var Score  $score
 * @var int    $now
 */
$made = $preset->published;
?>
            <article class="ps-card">
                <div class="ps-thumb">
                    <iframe class="ps-frame" sandbox="" tabindex="-1" aria-hidden="true" title="" data-src="<?= Html::e($preset->cardUrl()) ?>"></iframe>
                    <noscript><iframe class="ps-frame" sandbox="" tabindex="-1" aria-hidden="true" title="" loading="lazy" src="<?= Html::e($preset->cardUrl()) ?>"></iframe></noscript>
                </div>
                <div class="ps-card-body">
                    <div class="ps-card-top"><span class="ps-type ps-type--<?= Html::e($preset->kind->cssName()) ?>"><?= Html::e($preset->kind->label()) ?></span><span><?= Html::e($preset->category) ?></span><?php if ($made !== null): ?><span class="ps-by"><?php if ($made->login === ''): ?>by a former user<?php else: ?>by <a href="/by/<?= Html::e(rawurlencode($made->login)) ?>"><?= Html::e($made->login) ?></a><?php endif; ?></span><?php endif; ?></div>
                    <h3><a href="<?= Html::e($preset->url()) ?>"><?= Html::e($preset->name) ?></a></h3>
                    <p><?= Html::e($preset->description) ?></p>
<?php if ($made !== null): ?>
                    <div class="ps-card-foot"><?= Stars::starsHtml($score) ?><span><?= Html::e($score->downloadsText()) ?></span><span class="ps-when"><?= Html::e(Stars::when($made->updated, $made->number, $now)) ?></span></div>
<?php endif; ?>
                </div>
            </article>
