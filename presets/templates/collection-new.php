<?php

declare(strict_types=1);

use PresetSite\Accounts\Session;
use PresetSite\CollectionPages;
use PresetSite\Collections\Collections;
use PresetSite\Submissions\About;
use PresetSite\View\CollectionFormView;
use Site\View\Html;

/**
 * Sending a collection: its name, what it is for, and its presets by their addresses.
 *
 * @var CollectionFormView $view
 */
?>
<div class="wrap ps-submit">
    <h1>Send a collection</h1>
    <p class="ps-lede">A named set of presets that go together, such as everything you use for a 4K library. A person looks it over before it shows, and it shows only the presets of it that are public.</p>
<?php if ($view->problem('send') !== ''): ?>
    <p class="ps-note ps-note--bad" role="alert"><strong>Nothing was sent.</strong> <?= Html::e($view->problem('send')) ?></p>
<?php endif; ?>
<?php if ($view->mine !== []): ?>
    <section class="ps-step">
        <h2>Yours</h2>
        <ul class="ps-yours">
<?php foreach ($view->mine as $collection): ?>
            <li><a href="<?= Html::e($collection->url()) ?>"><?= Html::e($collection->name) ?></a><span class="ps-state"><?= Html::e($view->stateText($collection)) ?></span><?php if ($collection->note !== ''): ?><span class="ps-small"><?= Html::e($collection->note) ?></span><?php endif; ?>
                <form method="post" action="<?= Html::e(CollectionPages::DELETE . $collection->id) ?>">
                    <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($view->formToken()) ?>">
                    <button class="ps-text-btn" type="submit">Delete it</button>
                </form>
            </li>
<?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>
    <form class="ps-form" method="post" action="<?= Html::e(CollectionPages::NEW) ?>">
        <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($view->formToken()) ?>">
        <div class="ps-form-row">
            <label for="ps-name">Name</label>
            <input id="ps-name" name="<?= Html::e(About::NAME) ?>" value="<?= Html::e($view->name) ?>" maxlength="<?= Html::e(About::LENGTHS[About::NAME]) ?>" required>
<?php if ($view->problem(About::NAME) !== ''): ?>
            <p class="ps-field-problem"><?= Html::e($view->problem(About::NAME)) ?></p>
<?php endif; ?>
        </div>
        <div class="ps-form-row">
            <label for="ps-description">What it is for</label>
            <textarea id="ps-description" name="<?= Html::e(About::DESCRIPTION) ?>" rows="3" maxlength="<?= Html::e(About::LENGTHS[About::DESCRIPTION]) ?>" required><?= Html::e($view->description) ?></textarea>
<?php if ($view->problem(About::DESCRIPTION) !== ''): ?>
            <p class="ps-field-problem"><?= Html::e($view->problem(About::DESCRIPTION)) ?></p>
<?php else: ?>
            <p class="ps-small">Plain text in English.</p>
<?php endif; ?>
        </div>
        <div class="ps-form-row">
            <label for="ps-presets">Its presets</label>
            <textarea class="ps-json" id="ps-presets" name="<?= Html::e(CollectionPages::PRESETS) ?>" rows="8" required><?= Html::e($view->presets) ?></textarea>
<?php if ($view->problem(CollectionPages::PRESETS) !== ''): ?>
            <p class="ps-field-problem"><?= Html::e($view->problem(CollectionPages::PRESETS)) ?></p>
<?php else: ?>
            <p class="ps-small">Each preset’s address on this website, from <?= Html::e(Collections::FEWEST) ?> to <?= Html::e(Collections::MOST) ?>, one on each line, in the order they show. Yours and anyone’s, Tabularr’s own too.</p>
<?php endif; ?>
        </div>
<?php if ($view->isOperator): ?>
        <div class="ps-form-row">
            <label class="ps-check"><input type="checkbox" name="<?= Html::e(CollectionPages::PROJECTS) ?>" value="1"<?php if ($view->isProjects): ?> checked<?php endif; ?>> <span>By the project. It shows at once, by Tabularr.</span></label>
        </div>
<?php endif; ?>
        <p>Shown with it: by <b><?= Html::e($view->login) ?></b>, your GitHub login, and nothing else about you.</p>
        <div class="ps-row"><button class="btn primary" type="submit">Send for approval</button></div>
    </form>
</div>
