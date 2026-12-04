<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Library\TitleTags\Models\TitleTag;
use App\MediaTable\Presets\UiPreset;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\HelpIcon;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\ServiceMark;
use App\Web\Presenters\TagGroupLetters;
use App\Web\Presenters\TitleTagChip;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;
use App\Web\Query\TagPageSummary;
use App\Web\Query\TagViewPage;
use App\Web\Query\TagViewTagRow;

/**
 * The body of the All tags, group, Ungrouped, Local only and Archived panes, included by
 * `pane.php`. Each view shows the columns it is for.
 *
 * All tags, a group and Ungrouped carry a checkbox per row and the bulk bar, whose Set Group
 * and Archive post the checked rows with the pane's state and answer with the pane.
 * `settings-title-tags-selection.js` owns the checking, the bar and the Set Group popup. An
 * archived row carries Restore.
 *
 * Every row ends in its menu, which `settings-title-tags-tag-menu.js` runs from the row's
 * `data-ttag-*` attributes: Edit tag, Open in Media Table, the tag's workspace, Export this
 * tag, Merge Into and Archive, then Delete Workspace and Delete Tag behind a separator. Delete
 * Tag opens a dialog that says what the delete removes, or what stops it.
 *
 * @param string $view
 * @param string $q
 * @param TagViewPage<TagViewTagRow> $rows
 * @param TagPageSummary|null $summary the groups and their colors
 * @param array<string, string> $query
 * @param string $activeSort
 * @param string $activeDir
 * @param bool $sortChanged
 * @param DateFormatter $dateFormatter template global
 * @param array<string, UiPreset> $workspaces each tag's workspace, by tag key
 * @param string $headerCellsHtml built here: the header row's cells, the select-all box, the sort buttons of `_pane-sort.php` and literal labels
 */

/** @var TagViewPage<TagViewTagRow> $rows */
/** @var string $view */
$dates = ($dateFormatter ?? null) instanceof DateFormatter ? $dateFormatter : null;
$search = is_string($q ?? null) ? $q : '';
$groups = ($summary ?? null) instanceof TagPageSummary ? $summary->groups : [];
$groupColors = [];
$groupNames = [];
foreach ($groups as $group) {
    $groupColors[$group->id] = $group->colorCssValue();
    $groupNames[$group->id] = $group->name;
}
$groupLetters = TagGroupLetters::of($groupNames);
// A tag with more links than this shows the first three and a button that opens the rest, where
// each link has a line of its own.
$linksShown = 4;
require __DIR__ . '/_pane-sort.php';
/** @var callable(string, string, string, string=): string $sortHeader */

$pills = static function (TagViewTagRow $row): string {
    $html = '';
    if ($row->ruleAssignmentCount > 0) {
        $html .= Badge::html('Rule', BadgeTone::Accent);
    }
    if ($row->manualAssignmentCount > 0) {
        $html .= Badge::html('Manual');
    }
    return $html;
};
$groupDot = static fn(?string $color): string => $color === null
    ? '<span class="ttag-group-dot ttag-group-dot--none" aria-hidden="true"></span>'
    : '<span class="ttag-group-dot" style="--ttag-group-color:' . ViewEscape::escape($color) . '" aria-hidden="true"></span>';
$groupCell = static fn(TagViewTagRow $row): string => $row->groupName === null || $row->tag->groupId === null
    ? '<span class="data-table__none">None</span>'
    : '<span class="ttag-group-ref">' . $groupDot($groupColors[$row->tag->groupId] ?? null) . '<span class="ttag-group-name">' . ViewEscape::escape($row->groupName) . '</span>'
        . HelpIcon::shortName(
            $groupLetters[$row->tag->groupId] ?? '',
            $row->groupName,
            'Group: ' . $row->groupName,
            CountFormatter::withNoun(($summary ?? null) instanceof TagPageSummary ? $summary->groupTagCount($row->tag->groupId) : 0, 'tag is', 'tags are') . ' in this group.',
            'ttag-group-peek',
        ) . '</span>';
$direction = static fn(string $direction): string => match ($direction) {
    'bidirectional' => '<span class="ttag-link-direction" role="img" aria-label="Both ways" data-tooltip="Both ways">' . Icon::TagLinkBothWays->html() . '</span>',
    'outbound' => '<span class="ttag-link-direction" role="img" aria-label="Pushes to the linked app" data-tooltip="Pushes to the linked app">' . Icon::TagLinkPushes->html() . '</span>',
    default => '',
};
$workspaces = is_array($workspaces ?? null) ? $workspaces : [];
$isArchived = $view === 'archived';
$isLocal = $view === 'local';
$isPanel = $view === 'panel:shown' || $view === 'panel:hidden';
$selectable = $view === 'all' || $view === 'ungrouped' || $isPanel || str_starts_with($view, 'group:');
$showGroup = $view === 'all' || $isLocal || $isPanel;
$paneState = '#ttag-pane-state, #ttag-pane-search';
$selectionInclude = '#ttag-pane-state, #ttag-pane-search, #ttag-pane-results [data-ttag-select]:checked';
$restoreVals = static fn(int $id): string => ViewEscape::jsonAttribute(['archived' => '0', 'tag_ids[]' => (string) $id]);
// The header row's cells, documented in the docblock above.
$headerCellsHtml = ($selectable ? '<th class="ttag-col-select data-table__select"><label class="checkbox-hit-area"><input type="checkbox" data-ttag-select-all aria-label="Select every tag on this page"><span class="checkbox-hit-area__ring"></span></label></th>' : '')
    . $sortHeader('Tag', 'tag', 'asc', 'data-table__fit ttag-col-tag')
    . match (true) {
        $isArchived => '<th class="data-table__fill">Why</th>' . $sortHeader('Archived', 'when', 'desc', 'data-table__fit')
            . '<th class="data-table__fit"></th>',
        $isLocal => '<th class="data-table__fill">Assigned by</th>',
        default => $sortHeader('Linked app tags', 'linked', 'asc', 'data-table__fill data-table__wrap ttag-col-links'),
    }
    . ($showGroup ? $sortHeader('Group', 'group', 'asc', 'data-table__fit ttag-col-group') : '')
    . ($isArchived ? '' : $sortHeader('Titles', 'titles', 'desc', 'data-table__num ttag-col-titles'))
    . '<th class="data-table__actions ttag-col-menu"></th>';

/**
 * The row menu's options for one tag, as the shared combobox reads them.
 *
 * @return array<string, mixed>
 */
$menuConfig = static function (?UiPreset $workspace) use ($isArchived): array {
    $options = [['value' => 'edit', 'label' => 'Edit Tag', 'icon' => Icon::EditItem->classes()]];
    if (!$isArchived) {
        $options[] = ['value' => 'browse', 'label' => 'Open in Media Table', 'icon' => 'fa-solid fa-arrow-up-right-from-square'];
        $options[] = ['value' => 'workspace', 'label' => $workspace === null ? 'Create Workspace' : 'Edit Workspace', 'icon' => Icon::Workspace->classes()];
    }
    $options[] = ['value' => 'export', 'label' => 'Export This Tag', 'icon' => Icon::Export->classes()];
    if (!$isArchived) {
        $options[] = ['value' => 'merge', 'label' => 'Merge Into…', 'icon' => 'fa-solid fa-code-merge'];
        $options[] = ['value' => 'archive', 'label' => 'Archive', 'icon' => Icon::Archive->classes()];
    }
    $danger = [];
    if ($workspace !== null) {
        $danger[] = ['value' => 'workspace-delete', 'label' => 'Delete Workspace', 'icon' => Icon::Workspace->classes(), 'optClass' => 'menu-item--danger'];
    }
    $danger[] = ['value' => 'delete', 'label' => 'Delete Tag…', 'icon' => Icon::DeleteItem->classes(), 'optClass' => 'menu-item--danger'];
    $options[count($options) - 1]['separator'] = true;

    return [
        'icon' => Icon::MoreActions->classes(),
        'placeholder' => '',
        'closeOnSelect' => true,
        'checkmark' => false,
        'options' => array_merge($options, $danger),
    ];
};

/**
 * The row attributes the menu reads: the tag, its Media Table link and its workspace.
 *
 * @return array<string, string>
 */
$menuData = static function (TagViewTagRow $row, ?UiPreset $workspace): array {
    $config = $workspace !== null ? $workspace->config : [];
    $styleIds = [];
    foreach (is_array($config['style_preset_ids'] ?? null) ? $config['style_preset_ids'] : [] as $styleId) {
        if (is_string($styleId) || is_int($styleId)) {
            $styleIds[] = (string) $styleId;
        }
    }

    return [
        'data-ttag-key' => $row->tag->tagKey,
        'data-ttag-label' => $row->tag->label,
        'data-ttag-browse-url' => TitleTag::filterUrl($row->tag->tagKey),
        'data-ttag-workspace-id' => $workspace !== null ? (string) $workspace->id : '',
        'data-ttag-workspace-name' => $workspace !== null ? $workspace->name : $row->tag->label . ' Workspace',
        'data-ttag-workspace-column' => is_string($config['column_preset_id'] ?? null) ? $config['column_preset_id'] : '',
        'data-ttag-workspace-view' => is_string($config['view'] ?? null) ? $config['view'] : 'flat',
        'data-ttag-workspace-styles' => implode(',', $styleIds),
    ];
};
?>
<div class="ttag-table-wrap" data-table-scroll>
    <?php if ($rows->rows === []): ?>
        <p class="data-table-caption"><?= ViewEscape::escape(match (true) {
            $search !== '' => 'No tag here matches “' . $search . '”.',
            $isArchived => 'No tag is archived.',
            $isLocal => 'Every tag is linked to an app.',
            $view === 'ungrouped' => 'Every tag is in a group.',
            $view === 'panel:shown' => 'No tag is shown in the Media Panel.',
            $view === 'panel:hidden' => 'No tag is hidden in the Media Panel.',
            str_starts_with($view, 'group:') => 'No tag is in this group.',
            default => 'No title tag yet.',
        }) ?></p>
    <?php else: ?>
        <?php if ($selectable): ?>
            <div class="ttag-bulk" data-ttag-bulk>
                <span class="ttag-bulk-count" data-ttag-bulk-count aria-live="polite"></span>
                <div class="ttag-bulk-menu">
                    <button type="button" class="btn btn--sm" data-ttag-set-group aria-haspopup="dialog" aria-expanded="false" aria-controls="ttag-set-group" disabled>
                        <?= Icon::GroupedItems->html() ?> Set Group <i class="fa-solid fa-chevron-down ttag-bulk-caret" aria-hidden="true"></i>
                    </button>
                    <div id="ttag-set-group" class="menu menu--fixed" role="dialog" aria-labelledby="ttag-set-group-title" hidden>
                        <div id="ttag-set-group-title" class="menu-heading" data-ttag-set-group-title>Set Group</div>
                        <div class="menu-search">
                            <?= SearchField::open(small: true, fill: true) ?>
                                <input type="search" class="search-field-input" placeholder="Find a group" aria-label="Find a group" autocomplete="off" data-ttag-group-filter>
                            <?= SearchField::close() ?>
                        </div>
                        <div class="menu-scroll" role="list">
                            <?php foreach ($groups as $group): ?>
                                <button type="button" class="menu-item" role="listitem" data-ttag-group-name="<?= ViewEscape::escape($group->name) ?>"
                                        hx-post="/ui/tags/groups/assign" hx-vals="<?= ViewEscape::jsonAttribute(['group_id' => (string) $group->id]) ?>"
                                        hx-include="<?= ViewEscape::escape($selectionInclude) ?>" hx-target="#ttag-pane" hx-swap="outerHTML">
                                    <?= $groupDot($group->colorCssValue()) ?><span class="menu-item-label"><?= ViewEscape::escape($group->name) ?></span>
                                    <span class="menu-item-meta"><?= ViewEscape::escape(CountFormatter::format(($summary ?? null) instanceof TagPageSummary ? $summary->groupTagCount($group->id) : 0)) ?></span>
                                </button>
                            <?php endforeach; ?>
                            <button type="button" class="menu-item" role="listitem" data-ttag-group-name="None"
                                    hx-post="/ui/tags/groups/assign" hx-vals='{"group_id":""}'
                                    hx-include="<?= ViewEscape::escape($selectionInclude) ?>" hx-target="#ttag-pane" hx-swap="outerHTML">
                                <?= $groupDot(null) ?><span class="menu-item-label">None</span>
                            </button>
                        </div>
                        <div class="menu-sep" role="none"></div>
                        <button type="button" class="menu-item" hx-get="/partials/tags/group-editor"
                                hx-include="<?= ViewEscape::escape($selectionInclude) ?>" hx-target="#ctx-dialog-anchor" hx-swap="innerHTML"><?= Icon::AddItem->html() ?><span class="menu-item-label">New Group&hellip;</span></button>
                    </div>
                </div>
                <button type="button" class="btn btn--sm btn--ghost" data-ttag-appearance disabled
                        hx-get="/partials/tags/appearance" hx-include="<?= ViewEscape::escape($selectionInclude) ?>"
                        hx-target="#ctx-dialog-anchor" hx-swap="innerHTML">
                    <?= Icon::EditItem->html() ?> Set Appearance&hellip;
                </button>
                <button type="button" class="btn btn--sm btn--ghost" data-ttag-archive disabled
                        hx-post="/ui/tags/archive-many" hx-vals='{"archived":"1"}'
                        hx-include="<?= ViewEscape::escape($selectionInclude) ?>" hx-target="#ttag-pane" hx-swap="outerHTML">
                    <?= Icon::Archive->html() ?> Archive
                </button>
                <span class="ttag-tool-spacer"></span>
                <button type="button" class="btn btn--sm btn--ghost" data-ttag-clear-selection disabled>Clear</button>
            </div>
        <?php endif; ?>
        <div class="data-table-stack"><table class="data-table data-table--share data-table--lg data-table--inset <?= $isArchived ? 'data-table--stack' : 'data-table--lines ttag-list--tags' ?> ttag-list<?= $selectable ? ' ttag-list--select' : '' ?>" data-ttag-selectable="<?= $selectable ? '1' : '0' ?>">
            <thead>
            <tr><?= $headerCellsHtml ?></tr>
            </thead>
            <tbody>
            <?php foreach ($rows->rows as $row): ?>
                <?php
                $workspace = ($workspaces[$row->tag->tagKey] ?? null) instanceof UiPreset ? $workspaces[$row->tag->tagKey] : null;
                ?>
                <tr data-tag-id="<?= (int) $row->tag->id ?>"<?= $isArchived ? ' class="is-disabled"' : '' ?><?php foreach ($menuData($row, $workspace) as $attribute => $value): ?> <?= ViewEscape::escape($attribute) ?>="<?= ViewEscape::escape($value) ?>"<?php endforeach; ?>>
                    <?php if ($selectable): ?>
                        <td class="ttag-col-select data-table__select">
                            <label class="checkbox-hit-area"><input type="checkbox" data-ttag-select name="tag_ids[]" value="<?= (int) $row->tag->id ?>" aria-label="Select <?= ViewEscape::escape($row->tag->label) ?>"><span class="checkbox-hit-area__ring"></span></label>
                        </td>
                    <?php endif; ?>
                    <td class="data-table__fit data-table__main ttag-cell-tag">
                        <button type="button" class="ttag-tag-open" aria-label="Edit <?= ViewEscape::escape($row->tag->label) ?>"<?= $selectable ? ' draggable="true" data-ttag-drag' : '' ?>
                                hx-get="/partials/tags/editor?id=<?= (int) $row->tag->id ?>" hx-target="#ctx-dialog-anchor"
                                hx-swap="innerHTML"><?= TitleTagChip::render($row->tag) ?></button>
                        <?php if (!$row->tag->showInMediaPanel): ?><?= Badge::html('Hidden in panel') ?><?php endif; ?>
                        <?php if (!$isLocal && !$isArchived): ?><?= $pills($row) ?><?php endif; ?>
                    </td>
                    <?php if ($isArchived): ?>
                        <td class="data-table__fill data-table__muted" data-label="Why">
                            <?php if ($row->tag->archiveKind === 'remote_deleted'): ?>
                                <span class="ttag-archive-why">
                                    <?php if ($row->archiveConnectionType !== null): ?><?= ServiceMark::html($row->archiveConnectionType, 'sm') ?><?php endif; ?>
                                    <?= $row->archiveConnectionName !== null ? 'Deleted in ' . ViewEscape::escape($row->archiveConnectionName) : 'Deleted in an app' ?>
                                </span>
                            <?php else: ?>
                                Archived by you
                            <?php endif; ?>
                        </td>
                        <td class="data-table__fit data-table__muted" data-label="Archived"><?= $row->tag->archivedAt === null || $dates === null ? '' : $dates->eventHtml($row->tag->archivedAt, '') ?></td>
                        <td class="data-table__fit data-table__end">
                            <button type="button" class="btn btn--sm btn--ghost"
                                    hx-post="/ui/tags/archive-many" hx-vals="<?= $restoreVals((int) $row->tag->id) ?>"
                                    hx-include="<?= ViewEscape::escape($paneState) ?>" hx-target="#ttag-pane" hx-swap="outerHTML">
                                <?= Icon::Undo->html() ?> Restore
                            </button>
                        </td>
                    <?php elseif ($isLocal): ?>
                        <td class="data-table__fill"><?= $pills($row) ?: '<span class="data-table__none">Nothing</span>' ?></td>
                    <?php else: ?>
                        <td class="data-table__fill ttag-cell-links"><span class="ttag-cell-links-list<?= count($row->links) > $linksShown ? ' is-long' : '' ?>">
                            <?php if ($row->links === []): ?>
                                <span class="data-table__none">Local only</span>
                            <?php endif; ?>
                            <?php foreach ($row->links as $link): ?>
                                <?php if ($link->isHeld()): ?>
                                    <?php $heldNote = $link->appName === ''
                                        ? sprintf('%s no longer has tag %s. This link sends and pulls nothing until you link another app tag or unlink it in the tag editor.', $link->connectionName, $link->remoteKey)
                                        : sprintf('%s now names tag %s “%s”. This link sends and pulls nothing until you keep it or link another app tag in the tag editor.', $link->connectionName, $link->remoteKey, $link->appName); ?>
                                    <span class="ttag-app-link ttag-app-link--held" data-tooltip="<?= ViewEscape::escape($heldNote) ?>"><?= ServiceMark::html($link->connectionType, 'sm') ?><span class="ttag-app-link-name"><?= ViewEscape::escape($link->remoteName) ?></span><span class="ttag-app-link-held" role="img" aria-label="<?= ViewEscape::escape($heldNote) ?>"><?= Icon::StatusWarning->html() ?></span></span>
                                <?php else: ?>
                                    <span class="ttag-app-link" data-tooltip="<?= ViewEscape::escape($link->connectionName . ': ' . $link->remoteName) ?>"><?= ServiceMark::html($link->connectionType, 'sm') ?><span class="ttag-app-link-name"><?= ViewEscape::escape($link->remoteName) ?></span><?= $direction($link->direction) ?></span>
                                <?php endif; ?>
                            <?php endforeach; ?>
                            <?php if (count($row->links) > $linksShown): ?>
                                <button type="button" class="btn btn--link ttag-more-links" data-ttag-more-links aria-expanded="false"
                                        aria-label="<?= ViewEscape::escape('Show ' . CountFormatter::format(count($row->links) - 3) . ' more linked app tags of ' . $row->tag->label) ?>"><?= ViewEscape::escape(CountFormatter::format(count($row->links) - 3)) ?> More</button>
                            <?php endif; ?>
                        </span></td>
                    <?php endif; ?>
                    <?php if ($showGroup): ?>
                        <td class="data-table__fit"><?= $groupCell($row) ?></td>
                    <?php endif; ?>
                    <?php if (!$isArchived): ?>
                        <td class="data-table__num"><button type="button" class="ttag-title-count" hx-get="/partials/tags/titles?id=<?= (int) $row->tag->id ?>" hx-target="#ctx-dialog-anchor" hx-swap="innerHTML" aria-label="Show titles tagged <?= ViewEscape::escape($row->tag->label) ?>"><?= ViewEscape::escape(CountFormatter::format($row->titleCount)) ?></button></td>
                    <?php endif; ?>
                    <td class="data-table__actions">
                        <div id="ttag-tag-menu-<?= (int) $row->tag->id ?>" class="ttag-actions-combo" data-ttag-menu="tag"
                             data-ttag-combo="<?= ViewEscape::jsonAttribute($menuConfig($workspace)) ?>"></div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</div>
