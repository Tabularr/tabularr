<?php

declare(strict_types=1);

use FeedbackSite\View\ResultView;
use Site\View\Html;

/**
 * A page that holds no form.
 *
 * @var ResultView $view
 */
?>
<section class="page-head center fb-result">
    <div class="wrap">
        <div class="kicker caps">Feedback</div>
        <h1><?= Html::e($view->title) ?></h1>
        <p><?= Html::e($view->text) ?></p>
<?php if ($view->isEnd): ?>
        <div class="head-actions">
            <a class="btn primary" href="<?= Html::e($view->home) ?>">Visit tabularr.com</a>
            <a class="btn" href="/">Send a message</a>
        </div>
<?php elseif ($view->back !== ''): ?>
        <div class="head-actions">
            <a class="btn" href="<?= Html::e($view->back) ?>">Back to the Inbox</a>
        </div>
<?php endif; ?>
    </div>
</section>
