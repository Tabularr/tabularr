<?php

declare(strict_types=1);

use PresetSite\View\CollectionsView;
use Site\View\Html;

/**
 * Every collection that shows, and the way to send one.
 *
 * @var CollectionsView $view
 */
$tiles = $view->collections;
?>
<section class="page-head ps-head ps-person-head">
    <div class="wrap">
        <div class="kicker caps"><a href="/">Presets</a> / Collections</div>
        <h1>Collections</h1>
        <p class="ps-lede">Named sets of presets that go together, by the people who use them or by the project. A person looks each one over before it shows.</p>
        <div class="ps-row"><a class="btn" href="<?= Html::e($view->newUrl) ?>">Send a collection</a></div>
    </div>
</section>

<div class="wrap ps-collection">
<?php if ($tiles === []): ?>
    <p class="ps-empty">No collection shows yet.</p>
<?php else: ?>
<?php require __DIR__ . '/collection-tiles.php'; ?>
<?php endif; ?>
</div>
