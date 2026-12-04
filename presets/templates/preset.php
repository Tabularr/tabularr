<?php

declare(strict_types=1);

use PresetSite\Accounts\Session;
use PresetSite\Catalog\GivenFile;
use PresetSite\CommunityPages;
use PresetSite\View\PresetView;
use PresetSite\View\Stars;
use Site\View\Html;

/**
 * One preset: its preview, what it does in the app's own words, and how to bring it in.
 *
 * @var PresetView $view
 */
$preset = $view->preset;
$made   = $preset->published;
$said   = $view->standing;
?>
<div class="wrap ps-preset">
    <nav class="ps-crumbs" aria-label="Breadcrumb"><a href="/">Presets</a><span>/</span><a href="<?= Html::e($view->kindUrl()) ?>"><?= Html::e($preset->kind->plural()) ?></a><span>/</span><a href="<?= Html::e($view->categoryUrl()) ?>"><?= Html::e($preset->category) ?></a></nav>
    <div class="ps-title">
        <div>
            <h1><?= Html::e($preset->name) ?></h1>
            <p class="ps-lede"><?= Html::e($preset->description) ?></p>
            <div class="ps-meta"><span class="ps-type ps-type--<?= Html::e($preset->kind->cssName()) ?>"><?= Html::e($preset->kind->label()) ?></span><?php if ($made === null): ?><span>by <b>Tabularr</b></span><?php elseif ($made->login === ''): ?><span>by a former user</span><?php else: ?><span>by <b><a class="ps-author" href="<?= Html::e($view->authorUrl()) ?>"><?= Html::e($made->login) ?></a></b> on GitHub</span><?php endif; ?><?php if ($said !== null): ?><span><?= Html::e($said->score->downloadsText()) ?></span><?= Stars::starsHtml($said->score) ?><span><?= Html::e($view->versionText()) ?></span><?php endif; ?></div>
        </div>
        <div class="ps-actions">
            <button class="btn primary" type="button" data-copy="ps-json" data-copied="Copied"<?php if ($said !== null): ?> data-count="<?= Html::e($said->copiedUrl()) ?>"<?php endif; ?>><?= Html::e(PresetView::COPY_BUTTON) ?></button>
            <a class="btn" href="<?= Html::e($preset->fileUrl()) ?>" download="<?= Html::e($preset->file) ?>">Download file</a>
<?php if ($made !== null): ?>
<?php $sendPath = $preset->id; $sendName = $preset->name; $sendLabel = PresetView::SEND_BUTTON; require __DIR__ . '/send.php'; ?>
<?php endif; ?>
            <button class="ps-text-btn" type="button" data-copy-link data-copied="Link copied">Copy link</button>
        </div>
    </div>

<?php if ($view->isLess()): ?>
    <div class="ps-note ps-note--caution">
        <p><strong><?= Html::e($view->lessText()) ?></strong> The preview is the one Tabularr drew last.</p>
        <ul class="ps-points">
<?php foreach ($made->notes ?? [] as $note): ?>
            <li><?= Html::e($note) ?></li>
<?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>
    <div class="ps-preview">
        <div class="ps-preview-bar">
            <span class="ps-preview-name">Preview <span><?= Html::e($view->drawnWith()) ?>, invented library</span></span>
<?php if ($preset->matches !== null): ?>
            <span class="ps-match"><b><?= Html::e(number_format($preset->matches)) ?></b> <?= Html::e($view->matchText()) ?></span>
<?php endif; ?>
            <div class="ps-seg" role="group" aria-label="Preview theme">
                <button type="button" data-theme-pick="match" aria-pressed="true">Match site</button>
                <button type="button" data-theme-pick="dark" aria-pressed="false">Dark</button>
                <button type="button" data-theme-pick="light" aria-pressed="false">Light</button>
            </div>
        </div>
        <iframe class="ps-frame" sandbox="" data-pick data-src="<?= Html::e($preset->tableUrl()) ?>" title="Preview of <?= Html::e($preset->name) ?>" height="<?= Html::e($view->previewHeight()) ?>"></iframe>
        <noscript><iframe class="ps-frame" sandbox="" src="<?= Html::e($preset->tableUrl()) ?>" title="Preview of <?= Html::e($preset->name) ?>" height="<?= Html::e($view->previewHeight()) ?>"></iframe></noscript>
    </div>
<?php if ($view->isTagSet() && $preset->empty !== []): ?>
    <p class="ps-small">No invented title fits <?= Html::e($view->untaggedText()) ?>, so the preview shows none for <?= Html::e(count($preset->empty) === 1 ? 'it' : 'them') ?>.</p>
<?php elseif ($preset->empty !== []): ?>
    <p class="ps-small">The preview’s library holds nothing for <?= Html::e($view->emptyText()) ?>, so nothing shows there.</p>
<?php endif; ?>

    <div class="ps-two">
        <div>
<?php if ($view->isTagSet()): ?>
            <h2>Tags</h2>
            <ol class="ps-cols">
<?php foreach ($preset->columns as $column): ?>
                <li><?= Html::e($column['label']) ?><span><?= Html::e($column['group']) ?></span></li>
<?php endforeach; ?>
            </ol>
            <h2>Rules</h2>
            <ol class="ps-rules">
<?php foreach ($preset->rules as $rule): ?>
                <li><span class="ps-field"><?= Html::e($rule['field']) ?></span><span class="ps-op"><?= Html::e($rule['operator']) ?></span><span class="ps-val"><?= Html::e($rule['values']) ?></span></li>
<?php endforeach; ?>
            </ol>
            <p class="ps-small">A tag set holds tags, their groups, colors, icons, and Media Panel choices, and the Auto Tagging rules that fill them. It never holds a connection, a link or a send to an app, a safety policy, or anything that names a library.</p>
<?php elseif ($view->isStyle()): ?>
            <h2>What it marks</h2>
            <p>The first style that matches a value draws it, in this order.</p>
            <iframe class="ps-frame ps-marks" sandbox="" data-pick data-src="<?= Html::e($preset->marksUrl()) ?>" title="What each style marks" height="<?= Html::e($view->marksHeight()) ?>"></iframe>
            <noscript><iframe class="ps-frame ps-marks" sandbox="" src="<?= Html::e($preset->marksUrl()) ?>" title="What each style marks" height="<?= Html::e($view->marksHeight()) ?>"></iframe></noscript>
<?php elseif ($view->isFilter()): ?>
            <h2>Rules</h2>
            <ol class="ps-rules">
<?php foreach ($preset->rules as $rule): ?>
                <li><span class="ps-field"><?= Html::e($rule['field']) ?></span><span class="ps-op"><?= Html::e($rule['operator']) ?></span><?php if ($rule['values'] !== ''): ?><span class="ps-val"><?= Html::e($rule['values']) ?></span><?php endif; ?><?php if ($rule['join'] !== ''): ?><span class="ps-join"><?= Html::e($rule['join']) ?></span><?php endif; ?></li>
<?php endforeach; ?>
            </ol>
<?php else: ?>
            <h2>Columns</h2>
            <ol class="ps-cols">
<?php foreach ($preset->columns as $column): ?>
                <li><?= Html::e($column['label']) ?><span><?= Html::e($column['group']) ?></span></li>
<?php endforeach; ?>
            </ol>
<?php endif; ?>

            <h2 id="how">How to use it</h2>
<?php if ($view->isTagSet()): ?>
<?php if ($made === null): ?>
            <p>It is already in Tabularr. Open Settings, then Title Tags, and choose <span class="ui-name"><?= Html::e(PresetView::TAG_SETS_VIEW) ?></span> in the list on the left. Select it in the list of sets and choose <span class="ui-name ui-button"><?= Html::e(PresetView::TAG_SET_IMPORT) ?></span>.</p>
            <p>To bring in the file instead:</p>
<?php endif; ?>
            <ol class="ps-how">
                <li>Choose <b><?= Html::e(PresetView::COPY_BUTTON) ?></b><?php if ($made !== null): ?>, or <b><?= Html::e(PresetView::SEND_BUTTON) ?></b>, which opens it in your Tabularr’s review and skips the next two steps<?php endif; ?>.</li>
                <li>In Tabularr, open Settings, then Title Tags, and choose <span class="ui-name"><?= Html::e(PresetView::TAG_SETS_VIEW) ?></span> in the list on the left.</li>
                <li>Choose <span class="ui-name ui-button"><?= Html::e(PresetView::TAG_SET_FROM_FILE) ?></span>, paste, and choose <span class="ui-name ui-button"><?= Html::e(PresetView::TAG_SET_REVIEW) ?></span>. <span class="ui-name ui-button"><?= Html::e(PresetView::LOAD_BUTTON) ?></span> takes a downloaded file instead.</li>
                <li>Look over what it adds. For a tag name you already have, choose <span class="ui-name"><?= Html::e(PresetView::TAG_SET_USE_YOURS) ?></span> or <span class="ui-name"><?= Html::e(PresetView::TAG_SET_RENAME) ?></span>. Then choose <span class="ui-name ui-button"><?= Html::e(PresetView::TAG_SET_ADD) ?></span>.</li>
            </ol>
            <p class="ps-small">Importing shows what it adds before anything is saved. Its rules arrive off and tag nothing until you turn each on after its preview, and nothing is sent to Sonarr, Radarr, or Lidarr until you link a tag to one.</p>
<?php else: ?>
<?php if ($made === null): ?>
            <p>It is already in Tabularr. Choose <span class="ui-name ui-menu-item"><?= Html::e($view->editItem()) ?></span> under <span class="ui-name"><?= Html::e($preset->kind->plural()) ?></span> above the table, then <span class="ui-name ui-menu-item"><?= Html::e(PresetView::TEMPLATES_ITEM) ?></span> in the menu beside <span class="ui-name"><?= Html::e(PresetView::PRESET_LABEL) ?></span>. Search for its name and choose <span class="ui-name ui-button"><?= Html::e(PresetView::TEMPLATE_BUTTON) ?></span>.</p>
            <p>To bring in the file instead:</p>
<?php endif; ?>
            <ol class="ps-how">
                <li>Choose <b><?= Html::e(PresetView::COPY_BUTTON) ?></b><?php if ($made !== null): ?>, or <b><?= Html::e(PresetView::SEND_BUTTON) ?></b>, which opens it in your Tabularr’s review and skips the next two steps<?php endif; ?>.</li>
                <li>In Tabularr, choose <span class="ui-name ui-menu-item"><?= Html::e($view->editItem()) ?></span> under <span class="ui-name"><?= Html::e($preset->kind->plural()) ?></span> above the table.</li>
                <li>Choose <span class="ui-name ui-menu-item"><?= Html::e(PresetView::IMPORT_ITEM) ?></span> in the menu beside <span class="ui-name"><?= Html::e(PresetView::PRESET_LABEL) ?></span>, paste, and choose <span class="ui-name ui-button"><?= Html::e(PresetView::IMPORT_BUTTON) ?></span>. <span class="ui-name ui-button"><?= Html::e(PresetView::LOAD_BUTTON) ?></span> takes a downloaded file instead.</li>
                <li>Look the preset over and choose <span class="ui-name ui-button"><?= Html::e(PresetView::SAVE_BUTTON) ?></span>.</li>
            </ol>
            <p class="ps-small">Importing shows the preset before anything is saved. It changes how the table looks or what it lists, and changes no file.</p>
<?php endif; ?>

            <details class="ps-file">
                <summary>The file</summary>
                <pre id="ps-json"><?= Html::e(GivenFile::of($preset)) ?></pre>
            </details>
        </div>
        <aside class="ps-facts">
<?php if ($said !== null): ?>
            <h3 id="rating">Rating</h3>
            <p><?= Html::e($said->ratingText()) ?></p>
<?php if ($said->canSayUsed()): ?>
            <div class="ps-use">
                <p><?php if ($view->cameFromApp): ?><b>You came from Tabularr.</b> <?php endif; ?>Ratings come from people who use a preset, so say that you use it, and then rate it.</p>
                <form method="post" action="<?= Html::e($said->usedUrl()) ?>">
                    <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($said->formToken()) ?>">
                    <button class="btn primary small" type="submit">I Use This in Tabularr</button>
                </form>
                <p class="ps-small">It says once, for your account, that you use it, and counts no download.</p>
            </div>
<?php endif; ?>
<?php if ($said->canRate()): ?>
            <form class="ps-rating" method="post" action="<?= Html::e($said->rateUrl()) ?>">
                <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($said->formToken()) ?>">
                <fieldset>
                    <legend>Your rating</legend>
<?php foreach ($said->choices() as $stars): ?>
                    <label><input type="radio" name="<?= Html::e(CommunityPages::STARS) ?>" value="<?= Html::e($stars) ?>" required<?php if ($stars === $said->stars): ?> checked<?php endif; ?>><?= Html::e($stars) ?></label>
<?php endforeach; ?>
                </fieldset>
                <button class="btn" type="submit">Rate it</button>
            </form>
<?php elseif ($said->whyNot() !== '' && !$said->canSayUsed()): ?>
            <p class="ps-small"><?= Html::e($said->whyNot()) ?></p>
<?php elseif ($said->offersSignIn()): ?>
            <p class="ps-small"><a href="<?= Html::e($said->signInUrl()) ?>">Sign in</a> and download it, or say you use it in Tabularr, to rate it.</p>
<?php endif; ?>
<?php if ($said->canTakeBack()): ?>
            <form method="post" action="<?= Html::e($said->rateUrl()) ?>">
                <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($said->formToken()) ?>">
                <input type="hidden" name="<?= Html::e(CommunityPages::STARS) ?>" value="">
                <button class="ps-text-btn" type="submit">Take your rating back</button>
            </form>
<?php endif; ?>
<?php endif; ?>
            <h3>License</h3>
<?php if ($made !== null): ?>
            <p><?= Html::e($made->license->label()) ?>. <?= Html::e($made->license->sentenceForOthers()) ?></p>
            <h3>Made by</h3>
            <p><?php if ($made->login === ''): ?>A former user<?php else: ?><a href="<?= Html::e($view->authorUrl()) ?>"><?= Html::e($made->login) ?></a>, on GitHub<?php endif; ?>. It was looked at by hand before it was published.</p>
<?php else: ?>
            <p><a href="<?= Html::e($view->urls->main('/download#license')) ?>">AGPL-3.0-or-later</a>, as Tabularr</p>
<?php endif; ?>
            <h3>Made with</h3>
            <p><?= Html::e($preset->madeWith === '' ? 'The file does not say' : $preset->madeWith) ?></p>
            <h3>Works with</h3>
            <p><?php if ($view->isLess()): ?>Not whole with the present release<?php else: ?><?= Html::e($view->drawnWith()) ?> and later<?php endif; ?></p>
<?php if (count($made->versions ?? []) > 1): ?>
            <h3>Versions</h3>
            <ul class="ps-versions">
<?php foreach ($made->versions ?? [] as $version): ?>
                <li><a href="<?= Html::e($preset->versionUrl($version['number'])) ?>">Version <?= Html::e($version['number']) ?></a> <?= Html::e($version['approvedAt']) ?></li>
<?php endforeach; ?>
            </ul>
<?php endif; ?>
<?php if ($view->canReport): ?>
            <p class="ps-report"><a href="<?= Html::e($view->reportUrl()) ?>" rel="nofollow">Report this preset</a></p>
<?php endif; ?>
        </aside>
    </div>
</div>
