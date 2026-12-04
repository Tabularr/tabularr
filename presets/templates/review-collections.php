<?php

declare(strict_types=1);

use PresetSite\Accounts\Session;
use PresetSite\Reviews\Verdict;
use PresetSite\View\ReviewCollectionsView;
use Site\View\Html;

/**
 * The review's collections: what waits, with its presets to open, and what shows.
 *
 * @var ReviewCollectionsView $view
 */
$tabs = $view->tabs;
?>
<div class="wrap ps-review">
<?php require __DIR__ . '/review-tabs.php'; ?>
    <h1>Collections</h1>
<?php if ($view->problem !== ''): ?>
    <p class="ps-note ps-note--bad" role="alert"><strong>Nothing was decided.</strong> <?= Html::e($view->problem) ?></p>
<?php endif; ?>
    <h2>Waiting</h2>
<?php if ($view->waiting === []): ?>
    <p class="ps-empty">No collection waits.</p>
<?php endif; ?>
<?php foreach ($view->waiting as $collection): ?>
    <section class="ps-reported">
        <h2><?= Html::e($collection->name) ?> <span class="ps-small">by <?= Html::e($collection->by()) ?>, sent <?= Html::e(substr($collection->madeAt, 0, 10)) ?></span></h2>
        <p><?= Html::e($collection->description) ?></p>
        <ol class="ps-points">
<?php foreach ($collection->presets as $preset): ?>
            <li><a href="/p/<?= Html::e($preset) ?>"><?= Html::e($view->presetText($preset)) ?></a></li>
<?php endforeach; ?>
        </ol>
<?php if (!$view->isReadOnly): ?>
        <div class="ps-decide ps-decide--collection">
            <form method="post" action="<?= Html::e($view->actionUrl($collection, 'approve')) ?>">
                <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($view->formToken()) ?>">
                <button class="btn primary" type="submit">Approve</button>
            </form>
            <form class="ps-form" method="post" action="<?= Html::e($view->actionUrl($collection, 'refuse')) ?>">
                <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($view->formToken()) ?>">
                <div class="ps-form-row">
                    <label for="ps-reason-<?= Html::e($collection->id) ?>">Reason</label>
                    <select id="ps-reason-<?= Html::e($collection->id) ?>" name="<?= Html::e(Verdict::REASON) ?>" required>
                        <option value="">Choose one</option>
<?php foreach ($view->reasons() as $reason): ?>
                        <option value="<?= Html::e($reason->value) ?>"><?= Html::e($reason->sentence()) ?></option>
<?php endforeach; ?>
                    </select>
                </div>
                <div class="ps-form-row">
                    <label for="ps-note-<?= Html::e($collection->id) ?>">A note its author reads</label>
                    <textarea id="ps-note-<?= Html::e($collection->id) ?>" name="<?= Html::e(Verdict::NOTE) ?>" rows="2" maxlength="<?= Html::e(Verdict::LENGTH) ?>"></textarea>
                </div>
                <button class="btn" type="submit">Refuse</button>
            </form>
        </div>
<?php endif; ?>
    </section>
<?php endforeach; ?>

    <h2>Shown</h2>
<?php if ($view->shown === []): ?>
    <p class="ps-empty">No collection shows.</p>
<?php endif; ?>
    <ul class="ps-queue">
<?php foreach ($view->shown as $collection): ?>
        <li>
            <a href="<?= Html::e($collection->url()) ?>"><?= Html::e($collection->name) ?></a>
            <span class="ps-small">by <?= Html::e($collection->by()) ?>, <?= Html::e(count($collection->presets)) ?> presets</span>
<?php if (!$view->isReadOnly): ?>
            <form class="ps-row ps-takedown" method="post" action="<?= Html::e($view->actionUrl($collection, 'remove')) ?>">
                <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($view->formToken()) ?>">
                <select name="<?= Html::e(Verdict::REASON) ?>" aria-label="Reason" required>
                    <option value="">Reason</option>
<?php foreach ($view->reasons() as $reason): ?>
                    <option value="<?= Html::e($reason->value) ?>"><?= Html::e($reason->sentence()) ?></option>
<?php endforeach; ?>
                </select>
                <button class="ps-text-btn" type="submit">Take it down</button>
            </form>
<?php endif; ?>
        </li>
<?php endforeach; ?>
    </ul>
</div>
