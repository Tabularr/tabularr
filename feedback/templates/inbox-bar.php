<?php

declare(strict_types=1);

use FeedbackSite\View\SessionBar;
use Site\View\Html;

/**
 * The session's bar at the top of every signed-in page: when it ends, and Sign Out.
 *
 * @var SessionBar $bar
 */
?>
<form class="fb-inbox-bar" method="post" action="/inbox/sign-out">
    <span>Signed in until <?= Html::e($bar->ends()) ?></span>
    <input type="hidden" name="<?= Html::e(SessionBar::FORM) ?>" value="<?= Html::e($bar->formToken) ?>">
    <button class="btn small" type="submit">Sign Out</button>
</form>
