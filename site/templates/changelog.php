<?php

declare(strict_types=1);

use Site\View\ChangelogView;
use Site\View\Html;
use Site\View\SmallCaps;

/**
 * The changelog: each version's summary and highlights, grouped by kind, and a link to its full list.
 *
 * @var ChangelogView $view
 */
?>
<section class="page-head">
    <div class="wrap">
        <div class="kicker caps">Changelog</div>
        <h1>What changed</h1>
        <p>Each version's highlights, grouped as added, changed, fixed, and security, with what to do before you update first. Every version keeps its full list one click away.</p>
    </div>
</section>

<div class="wrap log">
    <aside class="versions">
        <h4 class="caps">Versions</h4>
<?php foreach ($view->versions as $version): ?>
        <a href="#<?= Html::e($version->slug) ?>"><?= Html::e($version->label) ?> <small><?= Html::e($version->date === null ? 'In progress' : $version->shortDate()) ?></small></a>
<?php endforeach; ?>
<?php require __DIR__ . '/changelog-kinds.php'; ?>
    </aside>

    <div>
<?php foreach ($view->versions as $version): ?>
        <section class="release">
            <div class="release-head">
                <h2 id="<?= Html::e($version->slug) ?>"><?= Html::e($version->label) ?></h2>
<?php if ($version->date === null): ?>
                <span class="release-pill">In progress</span>
<?php else: ?>
                <time datetime="<?= Html::e($version->date) ?>"><?= Html::e($version->longDate()) ?></time>
<?php endif; ?>
            </div>
<?php if ($version->summary !== ''): ?>
            <p class="release-summary"><?= Html::e($version->summary) ?></p>
<?php endif; ?>
<?php $kindClass = SmallCaps::classes('release-kind', array_map(strval(...), array_keys($version->highlightsByKind()))); ?>
<?php foreach ($version->highlightsByKind() as $kind => $entries): ?>
            <div data-kind="<?= Html::e(ChangelogView::kindKey($kind)) ?>">
                <h3 class="<?= Html::e($kindClass) ?>"><?= Html::e($kind) ?></h3>
<?php foreach ($entries as $entry): ?>
                <div class="<?= Html::e(ChangelogView::entryClass($entry, true)) ?>"><?php if ($entry->category !== null): ?><span class="area"><?= Html::e($entry->category) ?></span><?php endif; ?><div><b><?= $entry->titleHtml ?></b><?= $entry->bodyHtml ?></div></div>
<?php endforeach; ?>
            </div>
<?php endforeach; ?>
            <a class="btn small release-more" href="<?= Html::e($version->url()) ?>"><?= Html::e(ChangelogView::showAll($version)) ?></a>
        </section>
<?php endforeach; ?>
    </div>
</div>
