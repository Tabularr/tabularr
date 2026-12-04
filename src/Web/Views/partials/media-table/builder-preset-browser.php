<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

/**
 * The Templates view of a preset builder: a browser of the presets that come with the app and of
 * people's, filling the dialog. `app/preset-browser` draws the cards, the list, and one preset's
 * details into these parts, and `app/online-presets` the review before a save.
 *
 * @var 'column'|'filter'|'style'|'tag_set' $builderKind
 */
$kindId = ViewEscape::escape($builderKind);
$plural = ['column' => 'column presets', 'filter' => 'filters', 'style' => 'styles', 'tag_set' => 'tag sets'][$builderKind];
$searched = $builderKind === 'tag_set' ? 'tag sets, tags, and rules' : $plural . ', descriptions, and columns';
?>
<?php if ($builderKind === 'tag_set'): ?>
<div class="preset-browser-page-body">
<?php else: ?>
<div class="shared-builder-templates">
<?php endif; ?>
    <div id="<?= $kindId ?>-builder-templates-browser" class="preset-browser" data-kind="<?= $kindId ?>" data-origin="included" data-view="expanded" data-mode="browse">
        <div id="<?= $kindId ?>-builder-templates-bar" class="preset-browser-bar">
            <?php include __DIR__ . '/builder-template-origin.php'; ?>
            <div id="<?= $kindId ?>-builder-templates-search-control" class="preset-browser-search">
                <?= SearchField::open(small: true, fill: true) ?>
                <input id="<?= $kindId ?>-builder-templates-search" type="search" class="search-field-input"
                       placeholder="Search <?= ViewEscape::escape($searched) ?>"
                       aria-label="Search <?= ViewEscape::escape($plural) ?>" data-action-input="builder.search-templates">
                <?= SearchField::close() ?>
            </div>
            <div id="<?= $kindId ?>-builder-templates-rating" class="preset-browser-pick" hidden></div>
            <div id="<?= $kindId ?>-builder-templates-sort" class="preset-browser-pick"></div>
            <div id="<?= $kindId ?>-builder-templates-views" class="segmented-control segmented-control--sm preset-browser-views" role="group" aria-label="View">
                <button class="segmented-control__item is-active" type="button" aria-pressed="true" data-view-name="expanded" data-action="builder.template-view">
                    <?= Icon::PresetCardsExpanded->html('button-icon') ?>Expanded
                </button>
                <button class="segmented-control__item" type="button" aria-pressed="false" data-view-name="compact" data-action="builder.template-view">
                    <?= Icon::PresetCardsCompact->html('button-icon') ?>Compact
                </button>
                <button class="segmented-control__item" type="button" aria-pressed="false" data-view-name="list" data-action="builder.template-view">
                    <?= Icon::PresetRows->html('button-icon') ?>List
                </button>
            </div>
        </div>
        <div id="<?= $kindId ?>-builder-templates-main" class="preset-browser-main">
            <nav id="<?= $kindId ?>-builder-templates-rail" class="preset-browser-rail" aria-label="Category"></nav>
            <div class="preset-browser-results">
                <div id="<?= $kindId ?>-builder-templates-note" class="preset-browser-note" role="status" hidden></div>
                <div class="preset-browser-status">
                    <span id="<?= $kindId ?>-builder-templates-summary" aria-live="polite"></span>
                    <span id="<?= $kindId ?>-builder-templates-works-control" class="preset-browser-works" hidden>
                        <?= ToggleSwitch::html(true, [
                            'id' => $builderKind . '-builder-templates-works',
                            'data-action-change' => 'builder.template-works',
                        ], caption: 'Works With This Version', small: true) ?>
                    </span>
                </div>
                <div id="<?= $kindId ?>-builder-templates-list" class="preset-browser-items" tabindex="-1"></div>
            </div>
        </div>
        <div id="<?= $kindId ?>-builder-templates-empty" class="preset-browser-instead" role="status" hidden></div>
        <div id="<?= $kindId ?>-builder-templates-details" class="preset-browser-details" hidden></div>
    </div>
</div>
