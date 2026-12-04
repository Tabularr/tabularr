<?php

declare(strict_types=1);

use Site\View\Html;
use Site\View\SiteUrls;

/**
 * What `/feedback` shows until the feedback form is up.
 */
?>
<section class="page-head center">
    <div class="wrap">
        <div class="kicker caps">Feedback</div>
        <h1>The form is not open yet</h1>
        <p>Open an issue on GitHub with a problem or an idea. A security problem goes to GitHub’s private reporting.</p>
        <div class="head-actions">
            <a class="btn primary" href="<?= Html::e(SiteUrls::GITHUB . '/issues') ?>">Open an issue</a>
            <a class="btn" href="<?= Html::e(SiteUrls::GITHUB . '/security/advisories/new') ?>">Report a security problem</a>
        </div>
    </div>
</section>
