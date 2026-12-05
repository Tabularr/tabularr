<?php

declare(strict_types=1);

use Site\View\ApiOperationView;
use Site\View\DocsNav;
use Site\View\DocsView;
use Site\View\Html;

/**
 * The section menu beside a docs page. A group's title opens the group's own page, and a long
 * group folds, open only while it holds the current page. A page with pages under it folds the
 * same way. The task groups stand under one heading as links, without their pages. On a phone
 * the menu closes behind its button, which `site.js` works, and without the script the menu
 * stays open.
 *
 * @var DocsView|ApiOperationView $view
 */
$nav = new DocsNav($view->page);
$entries = DocsNav::entries($view->groups());
$headingClass = DocsNav::headingClass($entries);
?>
    <nav class="docs-nav" aria-label="<?= Html::e($view->sectionTitle()) ?>">
        <button class="docs-nav-toggle" type="button" aria-expanded="false" aria-controls="docs-nav-tree"><?= Html::e($view->sectionTitle()) ?> menu<?= $nav->chevronHtml() ?></button>
        <div class="docs-nav-tree" id="docs-nav-tree">
<?php foreach ($entries as $group): ?>
<?php if (is_array($group)): ?>
            <div class="docs-nav-group">
                <div class="docs-nav-head"><span class="<?= Html::e(trim('docs-nav-heading ' . $headingClass)) ?>"><i class="fa-solid <?= Html::e(DocsNav::CATEGORIES_GLYPH) ?> docs-nav-icon" aria-hidden="true"></i><?= Html::e(DocsNav::CATEGORIES) ?></span></div>
<?php foreach ($group as $category): ?>
                <?= $nav->categoryLinkHtml($category) ?>

<?php endforeach; ?>
            </div>
<?php continue; ?>
<?php endif; ?>
<?php if ($group->folds()): ?>
            <details class="docs-nav-group"<?php if ($nav->groupOpen($group)): ?> open<?php endif; ?>>
<?php else: ?>
            <div class="docs-nav-group">
<?php endif; ?>
                <?= $nav->groupHeadHtml($group, $headingClass) ?>

<?php foreach ($group->topPages() as $entry): ?>
<?php $children = $group->childrenOf($entry); ?>
<?php if ($children === []): ?>
                <?= $nav->linkHtml($entry) ?>

<?php else: ?>
                <details class="docs-nav-branch"<?php if ($nav->branchOpen($group, $entry)): ?> open<?php endif; ?>>
                    <summary><?= $nav->linkHtml($entry) ?><?= $nav->chevronHtml() ?></summary>
<?php foreach ($children as $child): ?>
                    <?= $nav->linkHtml($child) ?>

<?php endforeach; ?>
                </details>
<?php endif; ?>
<?php endforeach; ?>
<?php if ($group->folds()): ?>
            </details>
<?php else: ?>
            </div>
<?php endif; ?>
<?php endforeach; ?>
        </div>
    </nav>
