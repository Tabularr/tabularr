<?php

declare(strict_types=1);

use PresetSite\Accounts\Session;
use PresetSite\SubmitPages;
use PresetSite\View\YourPresetView;
use Site\View\Html;

/**
 * Asks before a person's own preset is deleted with every version.
 *
 * @var YourPresetView $view
 */
?>
<div class="wrap ps-narrow ps-account">
    <h1>Delete <?= Html::e($view->preset->name) ?></h1>
    <p>Every version of it goes at once, and its public page with it. It cannot be undone. A copy someone already has stays theirs, under its license. A backup can hold it for up to 35 days.</p>
    <form method="post" action="<?= Html::e($view->preset->url()) ?>/delete">
        <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($view->formToken()) ?>">
        <p><label class="ps-check"><input type="checkbox" name="<?= Html::e(SubmitPages::SURE) ?>" value="1" required> Delete this preset and every version of it</label></p>
        <div class="ps-row">
            <button class="btn primary" type="submit">Delete the preset</button>
            <a class="btn" href="<?= Html::e($view->preset->url()) ?>">Keep it</a>
        </div>
    </form>
</div>
