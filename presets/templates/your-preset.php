<?php

declare(strict_types=1);

use PresetSite\Accounts\Session;
use PresetSite\SubmitPages;
use PresetSite\View\YourPresetView;
use Site\View\Html;

/**
 * One version of a person's own preset, with what was decided about it, and the other versions.
 *
 * @var YourPresetView $view
 */
$preset = $view->preset;
?>
<div class="wrap ps-preset">
    <nav class="ps-crumbs" aria-label="Breadcrumb"><a href="<?= Html::e(SubmitPages::YOURS) ?>">Your presets</a></nav>
    <div class="ps-title">
        <div>
            <h1><?= Html::e($preset->name) ?></h1>
            <p class="ps-lede"><?= Html::e($preset->description) ?></p>
            <div class="ps-meta"><span class="ps-type ps-type--<?= Html::e($preset->kind->cssName()) ?>"><?= Html::e($preset->kind->label()) ?></span><span>Version <?= Html::e($preset->number) ?></span><span class="ps-state"><?= Html::e($preset->stateText()) ?></span><?php if ($preset->isPublic): ?><a href="<?= Html::e($preset->publicUrl()) ?>">Its public page</a><?php endif; ?></div>
        </div>
        <div class="ps-actions">
            <a class="btn" href="<?= Html::e($preset->url()) ?>/<?= Html::e($preset->number) ?>/<?= Html::e($preset->file()) ?>" download="<?= Html::e($preset->file()) ?>">Download file</a>
<?php if ($view->canReplace()): ?>
            <a class="btn" href="<?= Html::e(SubmitPages::SUBMIT) ?>?<?= Html::e(SubmitPages::REPLACES) ?>=<?= Html::e($preset->id) ?>">Send a new version</a>
<?php endif; ?>
<?php if ($view->canWithdraw()): ?>
            <form method="post" action="<?= Html::e($preset->url()) ?>/withdraw">
                <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($view->formToken()) ?>">
                <input type="hidden" name="<?= Html::e(SubmitPages::NUMBER) ?>" value="<?= Html::e($preset->number) ?>">
                <button class="ps-text-btn" type="submit"><?= Html::e($preset->decidedAt === '' ? 'Withdraw it' : 'Delete it') ?></button>
            </form>
<?php endif; ?>
<?php if ($view->canDelete()): ?>
            <a class="ps-text-btn" href="<?= Html::e($preset->url()) ?>/delete">Delete every version</a>
<?php endif; ?>
        </div>
    </div>
<?php if ($preset->isHidden && $preset->isPublic): ?>
    <p class="ps-note ps-note--bad"><strong>It is hidden for now.</strong> Several people reported it, and someone of the project has not looked at it yet. To say something about it, write to contact@tabularr.com.</p>
<?php endif; ?>
<?php if ($view->decision() !== ''): ?>
    <p class="ps-note<?php if ($preset->reason !== null): ?> ps-note--bad<?php endif; ?>"><?= Html::e($view->decision()) ?><?php if ($preset->note !== ''): ?> <span><?= Html::e($preset->note) ?></span><?php endif; ?></p>
<?php endif; ?>
<?php if ($preset->reason !== null): ?>
    <p class="ps-small">You can put it right and send it again. To say something about it, write to contact@tabularr.com.</p>
<?php endif; ?>
<?php if ($view->less !== null && $preset->isPublic): ?>
    <div class="ps-note ps-note--gold">
        <p><strong>The present release does not take it as it was.</strong> Send a new version to put it right. Your file stays as it is.</p>
        <ul class="ps-points">
<?php foreach ($view->less['notes'] as $note): ?>
            <li><?= Html::e($note) ?></li>
<?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>
<?php if ($view->isDrawn()): ?>
    <div class="ps-preview">
        <div class="ps-preview-bar">
            <span class="ps-preview-name">Preview <span><?= Html::e($view->drawnWith()) ?>, invented library</span></span>
            <div class="ps-seg" role="group" aria-label="Preview theme">
                <button type="button" data-theme-pick="match" aria-pressed="true">Match site</button>
                <button type="button" data-theme-pick="dark" aria-pressed="false">Dark</button>
                <button type="button" data-theme-pick="light" aria-pressed="false">Light</button>
            </div>
        </div>
        <iframe class="ps-frame" sandbox="" data-pick data-src="<?= Html::e($preset->url()) ?>/<?= Html::e($preset->number) ?>/table" title="Preview of <?= Html::e($preset->name) ?>" height="578"></iframe>
        <noscript><iframe class="ps-frame" sandbox="" src="<?= Html::e($preset->url()) ?>/<?= Html::e($preset->number) ?>/table" title="Preview of <?= Html::e($preset->name) ?>" height="578"></iframe></noscript>
    </div>
<?php if ($view->matchText() !== ''): ?>
    <p class="ps-small"><?= Html::e($view->matchText()) ?>.</p>
<?php endif; ?>
<?php if ($view->emptyText() !== ''): ?>
    <p class="ps-small"><?= Html::e($view->emptyText()) ?></p>
<?php endif; ?>
<?php endif; ?>
    <div class="ps-two">
        <div>
<?php if ($view->isStyle() && $view->isDrawn()): ?>
            <h2>What it marks</h2>
            <iframe class="ps-frame ps-marks" sandbox="" data-pick data-src="<?= Html::e($preset->url()) ?>/<?= Html::e($preset->number) ?>/marks" title="What each style marks" height="<?= Html::e($view->marksHeight()) ?>"></iframe>
            <noscript><iframe class="ps-frame ps-marks" sandbox="" src="<?= Html::e($preset->url()) ?>/<?= Html::e($preset->number) ?>/marks" title="What each style marks" height="<?= Html::e($view->marksHeight()) ?>"></iframe></noscript>
<?php endif; ?>
<?php if (count($view->versions) > 1): ?>
            <h2>Versions</h2>
            <ul class="ps-yours">
<?php foreach ($view->versions as $version): ?>
                <li><a href="<?= Html::e($version->url()) ?>/<?= Html::e($version->number) ?>"<?php if ($version->number === $preset->number): ?> aria-current="page"<?php endif; ?>>Version <?= Html::e($version->number) ?></a><span><?= Html::e($version->name) ?></span><span class="ps-state"><?= Html::e($version->stateText()) ?>, sent <?= Html::e($version->sent()) ?></span></li>
<?php endforeach; ?>
            </ul>
<?php endif; ?>
            <details class="ps-file">
                <summary>The file</summary>
                <pre><?= Html::e($preset->json) ?></pre>
            </details>
        </div>
        <aside class="ps-facts">
            <h3>Category</h3>
            <p><?= Html::e($preset->category) ?></p>
            <h3>License</h3>
            <p><?= Html::e($preset->license->label()) ?></p>
<?php if ($preset->words !== ''): ?>
            <h3>Search words</h3>
            <p><?= Html::e($preset->words) ?></p>
<?php endif; ?>
            <h3>Sent</h3>
            <p><?= Html::e($view->sent()) ?></p>
        </aside>
    </div>
</div>
