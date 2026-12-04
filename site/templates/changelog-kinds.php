<?php

declare(strict_types=1);

use Site\View\ChangelogView;
use Site\View\Html;

/**
 * The kind filter of both changelog pages. `site.js` shows one kind, or all of them.
 *
 * @var ChangelogView $view
 */
?>
        <div class="kinds" role="group" aria-label="Show">
            <button type="button" aria-pressed="true" data-show="all">All</button>
<?php foreach ($view->kinds() as $kind): ?>
            <button type="button" aria-pressed="false" data-show="<?= Html::e(ChangelogView::kindKey($kind)) ?>"><?= Html::e($kind) ?></button>
<?php endforeach; ?>
        </div>
