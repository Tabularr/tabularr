<?php

declare(strict_types=1);

use PresetSite\Accounts\Session;
use PresetSite\Submissions\About;
use PresetSite\Submissions\License;
use PresetSite\SubmitPages;
use PresetSite\View\SubmitView;
use Site\View\Html;

/**
 * Where a person pastes a preset, sees its checks and how it looks, and sends it.
 *
 * @var SubmitView $view
 */
$about = $view->about();
?>
<div class="wrap ps-submit">
    <h1>Submit a preset</h1>
    <p class="ps-lede">Paste what <span class="ui-name ui-menu-item">Export</span> in Tabularr gives you. Nothing is public until it is approved by hand. The <a href="<?= Html::e(SubmitPages::RULES) ?>">rules for presets</a> say what is taken.</p>
<?php if ($view->isReadOnly): ?>
    <p class="ps-note">The website is read only at the moment, so nothing can be sent.</p>
<?php endif; ?>
<?php if (!$view->isReadOnly): ?>
    <p class="ps-note ps-note--app" data-share-note hidden><strong>From your Tabularr.</strong> The preset, its description, category, and license came in this page’s address after the #, which your browser did not send. Nothing is sent until you choose Send for approval.</p>
<?php endif; ?>
<?php if ($view->refusal !== null): ?>
    <p class="ps-note ps-note--bad" role="alert"><strong>The preset was not sent.</strong> <?= Html::e($view->refusal->sentence()) ?></p>
<?php endif; ?>

    <section class="ps-step">
        <h2><span>1</span>The preset</h2>
        <form method="post" action="<?= Html::e(SubmitPages::SUBMIT) ?>">
            <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($view->formToken()) ?>">
            <input type="hidden" name="<?= Html::e(SubmitPages::REPLACES) ?>" value="<?= Html::e($view->replaces) ?>">
            <label class="ps-drop" data-drop hidden>Drop the file here, or <span class="ps-drop-pick">choose it</span>. Up to <?= Html::e($view->limit()) ?>.<input type="file" accept=".json,application/json" data-drop-file></label>
            <label class="ps-field-label" for="ps-preset">The file’s text, up to <?= Html::e($view->limit()) ?></label>
            <textarea class="ps-json" id="ps-preset" name="<?= Html::e(SubmitPages::JSON) ?>" rows="10" spellcheck="false" autocomplete="off" required>
<?= Html::e($view->text()) ?></textarea>
            <div class="ps-row"><button class="btn<?php if ($view->draft === null): ?> primary<?php endif; ?>" type="submit">Check and preview</button></div>
        </form>
    </section>

<?php if ($view->problems !== []): ?>
    <section class="ps-step" role="alert">
        <h2><span>2</span>Checks</h2>
        <ul class="ps-checks">
<?php foreach ($view->problems as $problem): ?>
            <li class="ps-bad"><?= Html::e($problem) ?></li>
<?php endforeach; ?>
        </ul>
        <p class="ps-small">The preview is drawn once nothing is left here.</p>
    </section>
<?php endif; ?>

<?php if ($view->draft !== null): ?>
    <section class="ps-step">
        <h2><span>2</span>Checks</h2>
        <ul class="ps-checks">
<?php foreach ($view->checks() as $check): ?>
            <li class="ps-ok"><?= Html::e($check) ?></li>
<?php endforeach; ?>
<?php if ($view->saidByText() !== ''): ?>
            <li class="ps-warn"><?= Html::e($view->saidByText()) ?></li>
<?php endif; ?>
<?php if ($view->emptyText() !== ''): ?>
            <li class="ps-warn"><?= Html::e($view->emptyText()) ?></li>
<?php endif; ?>
        </ul>
    </section>

    <section class="ps-step">
        <h2><span>3</span>How it looks</h2>
        <div class="ps-both">
<?php foreach (['dark' => 'Dark', 'light' => 'Light'] as $theme => $label): ?>
            <figure class="ps-preview">
                <figcaption class="ps-preview-bar"><span class="ps-preview-name"><?= Html::e($label) ?></span></figcaption>
                <iframe class="ps-frame" sandbox="" src="/draft/table?theme=<?= Html::e($theme) ?>" title="The preview in the <?= Html::e($theme) ?> theme" height="<?= Html::e($view->previewHeight()) ?>"></iframe>
<?php if ($view->hasMarks()): ?>
                <iframe class="ps-frame ps-frame--marks" sandbox="" src="/draft/marks?theme=<?= Html::e($theme) ?>" title="What each style marks, in the <?= Html::e($theme) ?> theme" height="<?= Html::e($view->marksHeight()) ?>"></iframe>
<?php endif; ?>
            </figure>
<?php endforeach; ?>
        </div>
    </section>

<?php if (!$view->isReadOnly): ?>
    <section class="ps-step">
        <h2><span>4</span>About it</h2>
        <form class="ps-form" method="post" action="<?= Html::e(SubmitPages::SEND) ?>">
            <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($view->formToken()) ?>">
            <input type="hidden" name="<?= Html::e(SubmitPages::DRAFT) ?>" value="<?= Html::e($view->draft->mark()) ?>">
<?php if ($view->replaceable !== []): ?>
            <div class="ps-form-row">
                <label for="ps-replaces">Replaces</label>
                <select id="ps-replaces" name="<?= Html::e(SubmitPages::REPLACES) ?>">
                    <option value="">Nothing, it is a new preset</option>
<?php foreach ($view->replaceable as $mine): ?>
                    <option value="<?= Html::e($mine->id) ?>"<?php if ($mine->id === $view->replaces): ?> selected<?php endif; ?>><?= Html::e($mine->name) ?>, version <?= Html::e($mine->number) ?></option>
<?php endforeach; ?>
                </select>
                <p class="ps-small">The public version stays until this one is approved.</p>
            </div>
            <div class="ps-form-row">
                <label for="ps-<?= Html::e(About::CHANGES) ?>">What changed</label>
                <input id="ps-<?= Html::e(About::CHANGES) ?>" name="<?= Html::e(About::CHANGES) ?>" value="<?= Html::e($about->changes) ?>" maxlength="<?= Html::e(About::LENGTHS[About::CHANGES]) ?>">
<?php if ($view->problem(About::CHANGES) !== ''): ?>
                <p class="ps-field-problem"><?= Html::e($view->problem(About::CHANGES)) ?></p>
<?php else: ?>
                <p class="ps-small">For a new version, in a sentence. Tabularr shows it before someone updates.</p>
<?php endif; ?>
            </div>
<?php endif; ?>
<?php foreach ([About::NAME => ['Name', $about->name, ''], About::DESCRIPTION => ['Description', $about->description, 'Plain text in English. It says what the preset does.'], About::WORDS => ['Search words', $about->words, 'Words a search finds it by, if the name and the description do not hold them.']] as $field => [$label, $value, $help]): ?>
            <div class="ps-form-row">
                <label for="ps-<?= Html::e($field) ?>"><?= Html::e($label) ?></label>
<?php if ($field === About::DESCRIPTION): ?>
                <textarea id="ps-<?= Html::e($field) ?>" name="<?= Html::e($field) ?>" rows="3" maxlength="<?= Html::e(About::LENGTHS[$field]) ?>" required><?= Html::e($value) ?></textarea>
<?php else: ?>
                <input id="ps-<?= Html::e($field) ?>" name="<?= Html::e($field) ?>" value="<?= Html::e($value) ?>" maxlength="<?= Html::e(About::LENGTHS[$field]) ?>"<?php if ($field === About::NAME): ?> required<?php endif; ?>>
<?php endif; ?>
<?php if ($view->problem($field) !== ''): ?>
                <p class="ps-field-problem"><?= Html::e($view->problem($field)) ?></p>
<?php elseif ($help !== ''): ?>
                <p class="ps-small"><?= Html::e($help) ?></p>
<?php endif; ?>
            </div>
<?php endforeach; ?>
            <div class="ps-form-row">
                <label for="ps-category">Category</label>
                <select id="ps-category" name="<?= Html::e(About::CATEGORY) ?>" required>
                    <option value="">Choose one</option>
<?php foreach ($view->categories as $category): ?>
                    <option<?php if ($category === $about->category): ?> selected<?php endif; ?>><?= Html::e($category) ?></option>
<?php endforeach; ?>
                </select>
<?php if ($view->problem(About::CATEGORY) !== ''): ?>
                <p class="ps-field-problem"><?= Html::e($view->problem(About::CATEGORY)) ?></p>
<?php endif; ?>
            </div>
            <fieldset class="ps-form-row">
                <legend>License</legend>
<?php foreach (License::cases() as $license): ?>
                <label class="ps-check"><input type="radio" name="<?= Html::e(About::LICENSE) ?>" value="<?= Html::e($license->value) ?>"<?php if ($license === $about->license): ?> checked<?php endif; ?>> <span><b><?= Html::e($license->label()) ?></b> <?= Html::e($license->sentence()) ?></span></label>
<?php endforeach; ?>
            </fieldset>
            <div class="ps-form-row">
                <label class="ps-check"><input type="checkbox" name="<?= Html::e(About::OWN) ?>" value="1" required<?php if ($about->isOwn): ?> checked<?php endif; ?>> <span>I made this, or its license lets me send it, and I have read the <a href="<?= Html::e(SubmitPages::RULES) ?>">rules for presets</a>.</span></label>
<?php if ($view->problem(About::OWN) !== ''): ?>
                <p class="ps-field-problem"><?= Html::e($view->problem(About::OWN)) ?></p>
<?php endif; ?>
            </div>
            <p>Shown with it: by <b><?= Html::e($view->login()) ?></b>, your GitHub login, and nothing else about you. It is in the copies people take, and they keep it when you delete your account.</p>
            <p class="ps-small"><?= Html::e($view->limitsText()) ?></p>
            <div class="ps-row"><button class="btn primary" type="submit">Send for approval</button></div>
        </form>
        <form method="post" action="<?= Html::e(SubmitPages::DISCARD) ?>">
            <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($view->formToken()) ?>">
            <p class="ps-small">What you prepare here is kept for a day, for you alone. <button class="ps-text-btn" type="submit">Delete it now</button></p>
        </form>
    </section>
<?php endif; ?>
<?php endif; ?>
</div>
