<?php

declare(strict_types=1);

use PresetSite\View\BarView;
use Site\View\Html;

/**
 * The site's own bar below the header.
 *
 * @var BarView $view
 */
$account = $view->account();
?>
<nav class="ps-bar" aria-label="Presets">
    <div class="wrap">
<?php foreach ($view->links() as $link): ?>
        <a href="<?= Html::e($link['url']) ?>"<?php if ($link['current']): ?> aria-current="page"<?php endif; ?>><?= Html::e($link['label']) ?><?php if ($link['count'] > 0): ?> <span class="ps-count"><?= Html::e(number_format($link['count'])) ?></span><?php endif; ?></a>
<?php endforeach; ?>
        <a class="ps-bar-end" href="<?= Html::e($account['url']) ?>"<?php if ($account['current']): ?> aria-current="page"<?php endif; ?>><?= Html::e($account['label']) ?></a>
    </div>
</nav>
