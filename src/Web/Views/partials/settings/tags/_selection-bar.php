<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Web\Config\Icon;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\TagLinkDirections;
use App\Web\Presenters\ViewEscape;
use App\Web\Query\TagPageSummary;

/**
 * The selection bar of the Title Tags panes, which All tags, a group, Ungrouped, the Media
 * Panel views and a connection's Imported list all include, so each offers the same actions.
 *
 * Set Group, Set Appearance and Archive post the checked rows' `tag_ids[]` with the pane's
 * state and answer with the pane. A connection's Imported row checks its link's `mapping_ids[]`
 * with its tag, so that list's bar also sets the direction of the checked links and unlinks
 * them. `settings-title-tags-selection.js` owns the checking, the count, and the Set Group and
 * Direction menus, and `settings-title-tags-confirms.js` asks before an unlink.
 *
 * Each action's words sit in `.ttag-bulk-label`, which the stylesheet hides where the bar is too
 * narrow to hold them on one line, so each action also carries its name as its tooltip and its
 * accessible name. A connection's bar is `ttag-bulk--links`, because its two more actions need
 * more width before the words go.
 *
 * @param TagPageSummary|null $summary the groups and how many tags each holds
 * @param TagSyncConnection|null $linkConnection the connection whose Imported list the bar is on, or null on a list of tags
 */

$barSummary = ($summary ?? null) instanceof TagPageSummary ? $summary : null;
$barConnection = ($linkConnection ?? null) instanceof TagSyncConnection ? $linkConnection : null;
// A row of a connection's Imported list holds a box for its link and one for its tag, and a page lists up to 500 rows, so each action
// sends only the boxes of the list it reads, which keeps a page of every row checked under the 1,000 fields a form keeps.
$barInclude = "#ttag-pane-state, #ttag-pane-search, #ttag-pane-results [data-ttag-select][name='tag_ids[]']:checked";
$barLinkInclude = "#ttag-pane-state, #ttag-pane-search, #ttag-pane-results [data-ttag-select][name='mapping_ids[]']:checked";
$barDot = static fn(?string $color): string => $color === null
    ? '<span class="ttag-group-dot ttag-group-dot--none" aria-hidden="true"></span>'
    : '<span class="ttag-group-dot" style="--ttag-group-color:' . ViewEscape::escape($color) . '" aria-hidden="true"></span>';
?>
<div class="ttag-bulk<?= $barConnection !== null ? ' ttag-bulk--links' : '' ?>" data-ttag-bulk>
    <span class="ttag-bulk-count" data-ttag-bulk-count aria-live="polite"></span>
    <div class="ttag-bulk-menu">
        <button type="button" class="btn btn--sm" data-ttag-set-group data-ttag-popup="ttag-set-group" aria-haspopup="dialog" aria-expanded="false" aria-controls="ttag-set-group" aria-label="Set Group" data-tooltip="Set Group" disabled>
            <?= Icon::GroupedItems->html() ?> <span class="ttag-bulk-label">Set Group</span> <i class="fa-solid fa-chevron-down ttag-bulk-caret" aria-hidden="true"></i>
        </button>
        <div id="ttag-set-group" class="menu menu--fixed" role="dialog" aria-labelledby="ttag-set-group-title" hidden>
            <div id="ttag-set-group-title" class="menu-heading" data-ttag-set-group-title>Set Group</div>
            <div class="menu-search">
                <?= SearchField::open(small: true, fill: true) ?>
                    <input type="search" class="search-field-input" placeholder="Find a group" aria-label="Find a group" autocomplete="off" data-ttag-group-filter>
                <?= SearchField::close() ?>
            </div>
            <div class="menu-scroll" role="list">
                <?php foreach ($barSummary->groups ?? [] as $group): ?>
                    <button type="button" class="menu-item" role="listitem" data-ttag-group-name="<?= ViewEscape::escape($group->name) ?>"
                            hx-post="/ui/tags/groups/assign" hx-vals="<?= ViewEscape::jsonAttribute(['group_id' => (string) $group->id]) ?>"
                            hx-include="<?= ViewEscape::escape($barInclude) ?>" hx-target="#ttag-pane" hx-swap="outerHTML">
                        <?= $barDot($group->colorCssValue()) ?><span class="menu-item-label"><?= ViewEscape::name($group->name) ?></span>
                        <span class="menu-item-meta"><?= ViewEscape::escape(CountFormatter::format($barSummary?->groupTagCount($group->id) ?? 0)) ?></span>
                    </button>
                <?php endforeach; ?>
                <button type="button" class="menu-item" role="listitem" data-ttag-group-name="None"
                        hx-post="/ui/tags/groups/assign" hx-vals='{"group_id":""}'
                        hx-include="<?= ViewEscape::escape($barInclude) ?>" hx-target="#ttag-pane" hx-swap="outerHTML">
                    <?= $barDot(null) ?><span class="menu-item-label">None</span>
                </button>
            </div>
            <div class="menu-sep" role="none"></div>
            <button type="button" class="menu-item" hx-get="/partials/tags/group-editor"
                    hx-include="<?= ViewEscape::escape($barInclude) ?>" hx-target="#ctx-dialog-anchor" hx-swap="innerHTML"><?= Icon::AddItem->html() ?><span class="menu-item-label">New Group&hellip;</span></button>
        </div>
    </div>
    <button type="button" class="btn btn--sm btn--ghost" data-ttag-appearance aria-label="Set Appearance&hellip;" data-tooltip="Set Appearance&hellip;" disabled
            hx-get="/partials/tags/appearance" hx-include="<?= ViewEscape::escape($barInclude) ?>"
            hx-target="#ctx-dialog-anchor" hx-swap="innerHTML">
        <?= Icon::EditItem->html() ?> <span class="ttag-bulk-label">Set Appearance&hellip;</span>
    </button>
    <button type="button" class="btn btn--sm btn--ghost" data-ttag-archive aria-label="Archive" data-tooltip="Archive" disabled
            hx-post="/ui/tags/archive-many" hx-vals='{"archived":"1"}'
            hx-include="<?= ViewEscape::escape($barInclude) ?>" hx-target="#ttag-pane" hx-swap="outerHTML">
        <?= Icon::Archive->html() ?> <span class="ttag-bulk-label">Archive</span>
    </button>
    <?php if ($barConnection !== null): ?>
        <span class="ttag-bulk-divider" aria-hidden="true"></span>
        <div class="ttag-bulk-menu">
            <button type="button" class="btn btn--sm btn--ghost" data-ttag-set-direction data-ttag-popup="ttag-set-direction" aria-haspopup="menu" aria-expanded="false" aria-controls="ttag-set-direction" aria-label="Direction" data-tooltip="Direction" disabled>
                <?= Icon::TagLinkBothWays->html() ?> <span class="ttag-bulk-label">Direction</span> <i class="fa-solid fa-chevron-down ttag-bulk-caret" aria-hidden="true"></i>
            </button>
            <div id="ttag-set-direction" class="menu menu--fixed menu--wrap ttag-direction-menu" role="menu" aria-labelledby="ttag-set-direction-title" hidden>
                <div id="ttag-set-direction-title" class="menu-heading" data-ttag-set-direction-title>Set Direction</div>
                <?php foreach (TagLinkDirections::CHOICES as $direction): ?>
                    <button type="button" class="menu-item menu-item--described" role="menuitem"
                            hx-post="/ui/tags/links/direction-many" hx-vals="<?= ViewEscape::jsonAttribute(['connection_id' => (string) $barConnection->connectionId, 'direction' => $direction]) ?>"
                            hx-include="<?= ViewEscape::escape($barLinkInclude) ?>" hx-target="#ttag-pane" hx-swap="outerHTML"><span class="menu-item-label"><?= ViewEscape::escape(TagLinkDirections::label($direction)) ?><span class="menu-item-description"><?= OptionName::marked(TagLinkDirections::description($direction, $barConnection->name)) ?></span></span></button>
                <?php endforeach; ?>
            </div>
        </div>
        <button type="button" class="btn btn--sm btn--ghost" data-ttag-unlink-selected data-action="ttag.unlink-selected" data-connection-id="<?= (int) $barConnection->connectionId ?>" aria-label="Unlink&hellip;" data-tooltip="Unlink&hellip;" disabled>
            <?= Icon::UnlinkAppTag->html() ?> <span class="ttag-bulk-label">Unlink&hellip;</span>
        </button>
    <?php endif; ?>
    <span class="ttag-tool-spacer"></span>
    <button type="button" class="btn btn--sm btn--ghost" data-ttag-clear-selection disabled>Clear</button>
</div>
