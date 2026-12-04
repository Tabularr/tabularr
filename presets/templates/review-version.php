<?php

declare(strict_types=1);

use PresetSite\Accounts\Session;
use PresetSite\ReviewPages;
use PresetSite\Reviews\Revealed;
use PresetSite\Reviews\Verdict;
use PresetSite\Submissions\About;
use PresetSite\View\ReviewTabs;
use PresetSite\View\ReviewVersionView;
use Site\View\Html;

/**
 * One version of a preset: how it looks beside the public one, what changed, every word of it, and what
 * the reviewer decides.
 *
 * @var ReviewVersionView $view
 */
$tabs    = $view->tabs;
$version = $view->version;
$about   = $view->about();
?>
<div class="wrap ps-review">
    <h1><?= Revealed::toHtml($version->name) ?></h1>
<?php require __DIR__ . '/review-tabs.php'; ?>
<?php if ($view->refusal !== null): ?>
    <p class="ps-note ps-note--bad" role="alert"><strong>Nothing was decided.</strong> <?= Html::e($view->refusal->sentence()) ?></p>
<?php endif; ?>
    <div class="ps-meta">
        <span class="ps-type ps-type--<?= Html::e($version->kind->cssName()) ?>"><?= Html::e($version->kind->label()) ?></span>
        <span>Version <?= Html::e($version->number) ?><?php if ($view->public !== null && $view->isWaiting()): ?>, replaces version <?= Html::e($view->public->number) ?><?php endif; ?></span>
        <span><?= Html::e($version->license->label()) ?></span>
        <span><?= Html::e($version->stateText()) ?></span>
        <span>Sent <?= Html::e($version->sent()) ?></span>
<?php if ($version->isPublic): ?>
        <a href="<?= Html::e($version->publicUrl()) ?>">Its public page</a>
<?php endif; ?>
    </div>
<?php if ($version->reason !== null): ?>
    <p class="ps-note"><strong><?= Html::e($version->stateText()) ?> on <?= Html::e($version->decided()) ?>.</strong> <?= Html::e($version->reason->sentence()) ?> <?= Html::e($version->note) ?></p>
<?php endif; ?>
<?php if ($version->edited !== []): ?>
    <p class="ps-small">Approved with edits: <?= Html::e(implode(', ', $version->edited)) ?>.</p>
<?php endif; ?>
    <div class="ps-two ps-two--review">
        <div>
<?php if ($view->previews() !== []): ?>
            <div class="ps-seg ps-seg--alone" role="group" aria-label="Preview theme">
                <button type="button" data-theme-pick="match" aria-pressed="true">Match site</button>
                <button type="button" data-theme-pick="dark" aria-pressed="false">Dark</button>
                <button type="button" data-theme-pick="light" aria-pressed="false">Light</button>
            </div>
<?php endif; ?>
<?php foreach ($view->previews() as $preview): ?>
            <figure class="ps-preview">
                <figcaption class="ps-preview-bar"><span class="ps-preview-name"><?= Html::e($preview['label']) ?></span></figcaption>
                <iframe class="ps-frame" sandbox="" data-pick data-src="<?= Html::e($preview['version']->reviewUrl()) ?>/table" title="<?= Html::e($preview['label']) ?>" height="380"></iframe>
                <noscript><iframe class="ps-frame" sandbox="" src="<?= Html::e($preview['version']->reviewUrl()) ?>/table" title="<?= Html::e($preview['label']) ?>" height="380"></iframe></noscript>
<?php if ($preview['hasMarks']): ?>
                <iframe class="ps-frame ps-frame--marks" sandbox="" data-pick data-src="<?= Html::e($preview['version']->reviewUrl()) ?>/marks" title="What each style marks" height="<?= Html::e($preview['marksHeight']) ?>"></iframe>
                <noscript><iframe class="ps-frame ps-frame--marks" sandbox="" src="<?= Html::e($preview['version']->reviewUrl()) ?>/marks" title="What each style marks" height="<?= Html::e($preview['marksHeight']) ?>"></iframe></noscript>
<?php endif; ?>
            </figure>
<?php endforeach; ?>
<?php if ($view->public !== null): ?>
            <h2>What changed</h2>
<?php if ($view->changes() === [] && $view->diff() === []): ?>
            <p>Nothing.</p>
<?php endif; ?>
<?php foreach ($view->changes() as $name => $change): ?>
            <p><b><?= Html::e($name) ?></b> <del><?= Revealed::toHtml($change['before']) ?></del> <ins><?= Revealed::toHtml($change['after']) ?></ins></p>
<?php endforeach; ?>
<?php if ($view->diff() !== []): ?>
            <pre class="ps-diff"><?php foreach ($view->diff() as $line): ?><span class="<?= Html::e(match ($line['mark']) { '-' => 'ps-gone', '+' => 'ps-new', default => 'ps-same' }) ?>"><?= Html::e($line['mark']) ?> <?= Revealed::toHtml($line['text']) ?></span>
<?php endforeach; ?></pre>
<?php endif; ?>
<?php endif; ?>
            <h2>Checks</h2>
            <ul class="ps-checks">
<?php foreach ($view->checks() as $check): ?>
                <li class="<?= Html::e($check['class']) ?>"><?= Revealed::toHtml($check['text']) ?></li>
<?php endforeach; ?>
            </ul>
            <h2>Every word of it</h2>
            <p class="ps-small">A character that shows nothing, and a letter outside the Latin alphabet, is written as its number.</p>
            <dl class="ps-kept">
                <dt>Name</dt><dd><?= Revealed::toHtml($version->name) ?></dd>
                <dt>Description</dt><dd><?= Revealed::toHtml($version->description) ?></dd>
                <dt>Category</dt><dd><?= Revealed::toHtml($version->category) ?></dd>
                <dt>Search words</dt><dd><?= Revealed::toHtml($version->words) ?></dd>
<?php if ($version->changes !== ''): ?>
                <dt>What changed</dt><dd><?= Revealed::toHtml($version->changes) ?></dd>
<?php endif; ?>
<?php foreach ($view->words() as $place => $texts): ?>
                <dt>In the file, <?= Revealed::toHtml($place) ?></dt><dd><?php foreach ($texts as $text): ?><code><?= Revealed::toHtml($text) ?></code> <?php endforeach; ?></dd>
<?php endforeach; ?>
            </dl>
            <details class="ps-file">
                <summary>The file</summary>
                <pre><?= Revealed::toHtml($version->json) ?></pre>
            </details>
        </div>
        <aside class="ps-facts ps-decide">
            <h3 class="caps">From</h3>
<?php if ($view->author === null): ?>
            <p>A former user</p>
<?php else: ?>
            <p><a href="<?= Html::e(ReviewTabs::PEOPLE . '/' . $view->author->person->id) ?>"><b><?= Html::e($view->author->person->login) ?></b></a><?php if ($view->author->isBlocked): ?> <span class="ps-state ps-state--bad">Blocked</span><?php endif; ?></p>
            <p>GitHub account from <?= Html::e($view->author->person->since) ?>, here since <?= Html::e($view->author->person->firstDay) ?></p>
            <p><?= Html::e($view->author->record()) ?></p>
<?php endif; ?>
<?php if ($view->isWaiting() && !$view->isReadOnly): ?>
            <h3 class="caps">Approve</h3>
            <form class="ps-form" method="post" action="<?= Html::e($version->reviewUrl()) ?>/approve">
                <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($view->formToken()) ?>">
                <input type="hidden" name="<?= Html::e(ReviewPages::MARK) ?>" value="<?= Html::e($version->mark()) ?>">
<?php foreach ([About::NAME => ['Name', $about->name], About::DESCRIPTION => ['Description', $about->description], About::WORDS => ['Search words', $about->words]] as $field => [$label, $value]): ?>
                <div class="ps-form-row">
                    <label for="ps-<?= Html::e($field) ?>"><?= Html::e($label) ?></label>
<?php if ($field === About::DESCRIPTION): ?>
                    <textarea id="ps-<?= Html::e($field) ?>" name="<?= Html::e($field) ?>" rows="5" maxlength="<?= Html::e(About::LENGTHS[$field]) ?>" required><?= Html::e($value) ?></textarea>
<?php else: ?>
                    <input id="ps-<?= Html::e($field) ?>" name="<?= Html::e($field) ?>" value="<?= Html::e($value) ?>" maxlength="<?= Html::e(About::LENGTHS[$field]) ?>"<?php if ($field === About::NAME): ?> required<?php endif; ?>>
<?php endif; ?>
<?php if ($view->aboutProblem($field) !== ''): ?>
                    <p class="ps-field-problem"><?= Html::e($view->aboutProblem($field)) ?></p>
<?php endif; ?>
                </div>
<?php endforeach; ?>
                <div class="ps-form-row">
                    <label for="ps-category">Category</label>
                    <select id="ps-category" name="<?= Html::e(About::CATEGORY) ?>" required>
<?php foreach ($view->categories as $category): ?>
                        <option<?php if ($category === $about->category): ?> selected<?php endif; ?>><?= Html::e($category) ?></option>
<?php endforeach; ?>
                    </select>
<?php if ($view->aboutProblem(About::CATEGORY) !== ''): ?>
                    <p class="ps-field-problem"><?= Html::e($view->aboutProblem(About::CATEGORY)) ?></p>
<?php endif; ?>
                </div>
                <button class="btn primary" type="submit">Approve</button>
                <p class="ps-small">What you change here is what visitors read. Its author sees which fields you changed.</p>
            </form>
            <h3 class="caps">Refuse</h3>
            <form class="ps-form" method="post" action="<?= Html::e($version->reviewUrl()) ?>/refuse">
                <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($view->formToken()) ?>">
                <input type="hidden" name="<?= Html::e(ReviewPages::MARK) ?>" value="<?= Html::e($version->mark()) ?>">
                <div class="ps-form-row">
                    <label for="ps-reason">Reason</label>
                    <select id="ps-reason" name="<?= Html::e(Verdict::REASON) ?>" required>
                        <option value="">Choose one</option>
<?php foreach ($view->reasons() as $reason): ?>
                        <option value="<?= Html::e($reason->value) ?>"<?php if ($reason === $view->verdict->reason): ?> selected<?php endif; ?>><?= Html::e($reason->sentence()) ?></option>
<?php endforeach; ?>
                    </select>
                </div>
                <div class="ps-form-row">
                    <label for="ps-note">A note its author reads</label>
                    <textarea id="ps-note" name="<?= Html::e(Verdict::NOTE) ?>" rows="3" maxlength="<?= Html::e(Verdict::LENGTH) ?>"><?= Html::e($view->verdict->note) ?></textarea>
<?php if ($view->problem !== ''): ?>
                    <p class="ps-field-problem" role="alert"><?= Html::e($view->problem) ?></p>
<?php endif; ?>
                </div>
                <button class="btn" type="submit">Refuse</button>
            </form>
<?php endif; ?>
<?php if ($view->canRemove()): ?>
            <h3 class="caps">More</h3>
            <p><a href="<?= Html::e($view->removeUrl()) ?>">Remove every version</a></p>
<?php endif; ?>
        </aside>
    </div>
</div>
