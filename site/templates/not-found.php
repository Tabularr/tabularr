<?php

declare(strict_types=1);

use Site\View\ErrorView;
use Site\View\Html;

/**
 * The page for a path the site does not have.
 *
 * @var ErrorView $view
 */
?>
<section class="page-head center">
    <div class="wrap">
        <div class="kicker caps">404</div>
        <h1>Page not found</h1>
        <p><?= Html::e($view->notFoundText()) ?></p>
        <div class="head-actions">
<?php if ($view->opens('guides')): ?>
            <a class="btn primary" href="/guides">Read the guides</a>
<?php endif; ?>
<?php if ($view->opens('manual')): ?>
            <a class="btn" href="/manual">Open the manual</a>
<?php endif; ?>
        </div>
    </div>
</section>
