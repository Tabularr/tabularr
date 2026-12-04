<?php

declare(strict_types=1);

use FeedbackSite\View\SignInView;
use Site\View\Html;

/**
 * The Inbox to someone who is not signed in. No page links here, and it sets no cookie until the
 * button is pressed.
 *
 * @var SignInView $view
 */
?>
<section class="page-head center fb-result">
    <div class="wrap">
        <div class="kicker caps">Feedback</div>
        <h1>Inbox</h1>
        <p>The messages the form keeps. Only Tabularr’s maintainer can open them, with the GitHub account the website names.</p>
<?php if ($view->trouble !== null): ?>
        <div class="fb-refused fb-inbox-trouble" role="alert"><strong>You are not signed in</strong><p><?= Html::e($view->trouble->sentence()) ?></p></div>
<?php endif; ?>
        <form class="head-actions" method="post" action="/inbox">
            <button class="btn primary" type="submit">Sign In with GitHub</button>
        </form>
    </div>
</section>
