<?php

declare(strict_types=1);

use PresetSite\View\ReviewListView;
use PresetSite\View\ReviewLogView;
use PresetSite\View\ReviewPeopleView;
use Site\View\Html;

/**
 * The pages of a long list of the review, which its templates hold.
 *
 * @var ReviewListView|ReviewLogView|ReviewPeopleView $view
 */
?>
<?php if ($view->pager->links() !== []): ?>
    <nav class="ps-pages" aria-label="Pages">
<?php foreach ($view->pager->links() as $link): ?>
        <a href="<?= Html::e($link['url']) ?>"<?php if ($link['current']): ?> aria-current="page"<?php endif; ?>><?= Html::e($link['label']) ?></a>
<?php endforeach; ?>
    </nav>
<?php endif; ?>
