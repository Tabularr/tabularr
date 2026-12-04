<?php

declare(strict_types=1);

use PresetSite\View\NoticeView;
use Site\View\Html;
use Site\View\SmallCaps;

/**
 * A page that says one thing and leads on.
 *
 * @var NoticeView $view
 */
?>
<section class="page-head center">
    <div class="wrap">
        <div class="<?= Html::e(SmallCaps::classes('kicker', [$view->kicker])) ?>"><?= Html::e($view->kicker) ?></div>
        <h1><?= Html::e($view->title) ?></h1>
        <p><?= Html::e($view->text) ?></p>
        <div class="head-actions"><a class="btn primary" href="<?= Html::e($view->link) ?>"><?= Html::e($view->label) ?></a></div>
    </div>
</section>
