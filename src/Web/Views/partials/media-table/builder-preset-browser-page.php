<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\InlineStatus;

/**
 * The preset browser on a page rather than in a builder, which the Title Tags page's Tag Sets view is:
 * the browser of tag sets, with Back, the list's age, and Import… under it. `app/preset-browser` draws it
 * under `data-builder`, so the builders' actions serve it too.
 */
$builderKind = 'tag_set';
?>
<div class="preset-browser-page" data-builder="tag_set">
    <?php include __DIR__ . '/builder-preset-browser.php'; ?>
    <div class="preset-browser-page-foot">
        <button class="btn btn--ghost" type="button" id="tag_set-builder-templates-back" data-action="builder.leave-templates" hidden>
            <?= Icon::Back->html('button-icon') ?>Back
        </button>
        <div class="preset-browser-page-actions">
            <?= InlineStatus::html('', small: true, attributes: ['id' => 'tag_set-builder-templates-status', 'role' => 'status', 'aria-live' => 'polite']) ?>
            <span id="tag_set-builder-templates-kept" class="preset-browser-kept" hidden></span>
            <button class="btn btn--primary" type="button" id="tag_set-builder-templates-import" hidden data-action="builder.import-template">
                <?= Icon::Download->html('button-icon') ?><span id="tag_set-builder-templates-import-label">Import…</span>
            </button>
        </div>
    </div>
</div>
