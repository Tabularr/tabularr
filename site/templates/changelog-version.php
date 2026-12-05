<?php

declare(strict_types=1);

use Site\Changelog\ChangelogVersion;
use Site\View\ChangelogView;
use Site\View\Html;
use Site\View\SmallCaps;

/**
 * One version's full list: every shown entry, grouped by kind, then by category in a closed list.
 * Before You Update opens its lists, because a reader acts on it before updating.
 *
 * @var ChangelogView $view
 */
$version = $view->current;
if ($version === null) {
    return;
}
?>
<section class="page-head">
    <div class="wrap">
        <div class="kicker caps">Changelog</div>
        <h1><?= Html::e($version->label) ?></h1>
        <p><?= Html::e($version->summary !== '' ? $version->summary : 'Every change in this version, grouped by kind and by area.') ?></p>
    </div>
</section>

<div class="wrap log">
    <aside class="versions">
        <h4 class="caps">Versions</h4>
<?php foreach ($view->versions as $other): ?>
        <a<?php if ($other->slug === $version->slug): ?> class="on" aria-current="page"<?php endif; ?> href="<?= Html::e($other->url()) ?>"><?= Html::e($other->label) ?> <small><?= Html::e($other->date === null ? 'In progress' : $other->shortDate()) ?></small></a>
<?php endforeach; ?>
        <a href="/changelog">Highlights</a>
<?php require __DIR__ . '/changelog-kinds.php'; ?>
    </aside>

    <div>
        <section class="release">
            <div class="release-head">
                <h2><?= Html::e(number_format(count($version->entries))) ?> <?= Html::e(count($version->entries) === 1 ? 'change' : 'changes') ?></h2>
<?php if ($version->date === null): ?>
                <span class="release-pill">In progress</span>
<?php else: ?>
                <time datetime="<?= Html::e($version->date) ?>"><?= Html::e($version->longDate()) ?></time>
<?php endif; ?>
            </div>
<?php $kindClass = SmallCaps::classes('release-kind', array_map(strval(...), array_keys($version->entriesByKindAndCategory()))); ?>
<?php foreach ($version->entriesByKindAndCategory() as $kind => $categories): ?>
            <div data-kind="<?= Html::e(ChangelogView::kindKey($kind)) ?>">
                <h3 class="<?= Html::e($kindClass) ?>"><?= Html::e($kind) ?></h3>
<?php foreach ($categories as $category => $entries): ?>
<?php if ($category !== ''): ?>
                <details class="area-list"<?php if ($kind === ChangelogVersion::BEFORE_YOU_UPDATE): ?> open<?php endif; ?>>
                    <summary><?= Html::e($category) ?> <small><?= Html::e(number_format(count($entries))) ?></small></summary>
<?php endif; ?>
<?php foreach ($entries as $entry): ?>
                    <div class="<?= Html::e(ChangelogView::entryClass($entry, false)) ?>" id="<?= Html::e($entry->anchor) ?>"><div><b><?= $entry->titleHtml ?></b><?= $entry->bodyHtml ?></div></div>
<?php endforeach; ?>
<?php if ($category !== ''): ?>
                </details>
<?php endif; ?>
<?php endforeach; ?>
            </div>
<?php endforeach; ?>
        </section>
    </div>
</div>
