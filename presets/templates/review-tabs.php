<?php

declare(strict_types=1);

use PresetSite\View\ReviewTabs;
use Site\View\Html;

/**
 * The tabs above every page of the review, which each of its templates holds.
 *
 * @var ReviewTabs $tabs
 */
?>
<nav class="ps-tabs" aria-label="Review">
<?php foreach ($tabs->links() as $link): ?>
    <a href="<?= Html::e($link['url']) ?>"<?php if ($link['current']): ?> aria-current="page"<?php endif; ?>><?= Html::e($link['label']) ?><?php if ($link['count'] > 0): ?> <span class="ps-count"><?= Html::e(number_format($link['count'])) ?></span><?php endif; ?></a>
<?php endforeach; ?>
</nav>
