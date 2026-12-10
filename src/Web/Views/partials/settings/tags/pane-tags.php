<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\MediaTable\Presets\UiPreset;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\HelpIcon;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\ServiceMark;
use App\Web\Presenters\TagGroupLetters;
use App\Web\Presenters\TagRowMenu;
use App\Web\Presenters\TitleTagChip;
use App\Web\Presenters\ViewEscape;
use App\Web\Query\TagPageSummary;
use App\Web\Query\TagViewPage;
use App\Web\Query\TagViewTagRow;

/**
 * The body of the All tags, group, Ungrouped, Local only and Archived panes, included by
 * `pane.php`. Each view shows the columns it is for.
 *
 * All tags, a group, Ungrouped and the Media Panel views carry a checkbox per row and the
 * selection bar of `_selection-bar.php`, which a connection's Imported list shares. An archived
 * row carries Restore.
 *
 * Every row ends in the menu {@see TagRowMenu} builds for every view that lists tags, which
 * `settings-title-tags-tag-menu.js` runs from the row's `data-ttag-*` attributes. In every view
 * the tag's chip drags onto a group in the left list, and `settings-title-tags-selection.js`
 * reads the tag from its `data-ttag-drag`. A checked row drags the checked rows with it, and a
 * row of Local only or Archived, which have no boxes, drags alone.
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

// Rule and Manual say how a tag is given, as the parts of one line with the marks before them.
$pills = static function (TagViewTagRow $row): array {
    return [
        ...($row->ruleAssignmentCount > 0 ? [['text' => 'Rule', 'tone' => BadgeTone::Accent]] : []),
        ...($row->manualAssignmentCount > 0 ? [['text' => 'Manual', 'tone' => BadgeTone::Neutral]] : []),
    ];
};
$groupDot = static fn(?string $color): string => $color === null
    ? '<span class="ttag-group-dot ttag-group-dot--none" aria-hidden="true"></span>'
    : '<span class="ttag-group-dot" style="--ttag-group-color:' . ViewEscape::escape($color) . '" aria-hidden="true"></span>';
$groupCell = static fn(TagViewTagRow $row): string => $row->groupName === null || $row->tag->groupId === null
    ? '<span class="data-table__none">None</span>'
    : '<span class="ttag-group-ref">' . $groupDot($groupColors[$row->tag->groupId] ?? null) . '<span class="ttag-group-name">' . ViewEscape::name($row->groupName) . '</span>'
        . HelpIcon::shortName(
            $groupLetters[$row->tag->groupId] ?? '',
            $row->groupName,
            'Group: ' . $row->groupName,
            CountFormatter::withNoun(($summary ?? null) instanceof TagPageSummary ? $summary->groupTagCount($row->tag->groupId) : 0, 'tag is', 'tags are') . ' in this group.',
            'ttag-group-peek',
        ) . '</span>';
$direction = static fn(string $direction): string => match ($direction) {
    'bidirectional' => '<span class="ttag-link-direction" role="img" aria-label="Both ways" data-tooltip="Both ways">' . Icon::TagLinkBothWays->html() . '</span>',
    'outbound' => '<span class="ttag-link-direction" role="img" aria-label="Pushes to the linked connection" data-tooltip="Pushes to the linked connection">' . Icon::TagLinkPushes->html() . '</span>',
    default => '',
};
$workspaces = is_array($workspaces ?? null) ? $workspaces : [];
$isArchived = $view === 'archived';
$isLocal = $view === 'local';
$isPanel = $view === 'panel:shown' || $view === 'panel:hidden';
$selectable = $view === 'all' || $view === 'ungrouped' || $isPanel || str_starts_with($view, 'group:');
$showGroup = $view === 'all' || $isLocal || $isPanel;
$paneState = '#ttag-pane-state, #ttag-pane-search';
$restoreVals = static fn(int $id): string => ViewEscape::jsonAttribute(['archived' => '0', 'tag_ids[]' => (string) $id]);
// The header row's cells, documented in the docblock above.
$headerCellsHtml = ($selectable ? '<th class="ttag-col-select data-table__select"><label class="checkbox-hit-area"><input type="checkbox" data-ttag-select-all aria-label="Select every tag on this page"><span class="checkbox-hit-area__ring"></span></label></th>' : '')
    . $sortHeader('Tag', 'tag', 'asc', 'data-table__fit ttag-col-tag')
    . match (true) {
        $isArchived => '<th class="data-table__fill">Why</th>' . $sortHeader('Archived', 'when', 'desc', 'data-table__fit')
            . '<th class="data-table__fit"></th>',
        $isLocal => '<th class="data-table__fill">Assigned by</th>',
        default => $sortHeader('Linked connection tags', 'linked', 'asc', 'data-table__fill data-table__wrap ttag-col-links'),
    }
    . ($showGroup ? $sortHeader('Group', 'group', 'asc', 'data-table__fit ttag-col-group') : '')
    . ($isArchived ? '' : $sortHeader('Titles', 'titles', 'desc', 'data-table__num ttag-col-titles'))
    . '<th class="data-table__actions ttag-col-menu"></th>';

?>
<?php if ($rows->rows !== [] && $selectable): ?>
    <?php $linkConnection = null; ?>
    <?php require __DIR__ . '/_selection-bar.php'; ?>
<?php endif; ?>
<div class="ttag-table-wrap" data-table-scroll>
    <?php if ($rows->rows === []): ?>
        <p class="data-table-caption"><?= ViewEscape::escape(match (true) {
            $search !== '' => 'No tag here matches “' . $search . '”.',
            $isArchived => 'No tag is archived.',
            $isLocal => 'Every tag is linked to a connection.',
            $view === 'ungrouped' => 'Every tag is in a group.',
            $view === 'panel:shown' => 'No tag is shown in the Media Panel.',
            $view === 'panel:hidden' => 'No tag is hidden in the Media Panel.',
            str_starts_with($view, 'group:') => 'No tag is in this group.',
            default => 'No title tag yet.',
        }) ?></p>
    <?php else: ?>
        <div class="data-table-stack"><table class="data-table data-table--share data-table--lg data-table--inset <?= $isArchived ? 'data-table--stack' : 'data-table--lines ttag-list--tags' ?> ttag-list<?= $selectable ? ' ttag-list--select' : '' ?>" data-ttag-selectable="<?= $selectable ? '1' : '0' ?>">
            <thead>
            <tr><?= $headerCellsHtml ?></tr>
            </thead>
            <tbody>
            <?php foreach ($rows->rows as $row): ?>
                <?php
                $workspace = ($workspaces[$row->tag->tagKey] ?? null) instanceof UiPreset ? $workspaces[$row->tag->tagKey] : null;
                $rowAttributesHtml = TagRowMenu::attributeHtml(TagRowMenu::attributes((int) $row->tag->id, $row->tag->tagKey, $row->tag->label, $workspace));
                $menuHtml = TagRowMenu::html('ttag-tag-menu-' . (int) $row->tag->id, TagRowMenu::TAG, TagRowMenu::config($workspace, $isArchived));
                ?>
                <tr data-tag-id="<?= (int) $row->tag->id ?>"<?= $rowAttributesHtml ?><?= $isArchived ? ' class="is-disabled"' : '' ?>>
                    <?php if ($selectable): ?>
                        <td class="ttag-col-select data-table__select">
                            <label class="checkbox-hit-area"><input type="checkbox" data-ttag-select name="tag_ids[]" value="<?= (int) $row->tag->id ?>" aria-label="Select <?= ViewEscape::escape($row->tag->label) ?>"><span class="checkbox-hit-area__ring"></span></label>
                        </td>
                    <?php endif; ?>
                    <td class="data-table__fit data-table__main ttag-cell-tag">
                        <?php
                        // The tag's chip and its marks are the parts of one line, set apart by the gap every line of parts uses.
                        $open = '<button type="button" class="ttag-tag-open" aria-label="Edit ' . ViewEscape::escape($row->tag->label) . '" draggable="true" data-ttag-drag="' . (int) $row->tag->id . '"'
                            . ' hx-get="/partials/tags/editor?id=' . (int) $row->tag->id . '" hx-target="#ctx-dialog-anchor" hx-swap="innerHTML">' . TitleTagChip::render($row->tag) . '</button>';
                        ?>
                        <span class="parts parts--inline ttag-cell-parts"><?= LineParts::htmlOf([$open, $row->tag->showInMediaPanel ? '' : Badge::html('Hidden in panel'), $isLocal || $isArchived ? '' : Badge::parts($pills($row))]) ?></span>
                    </td>
                    <?php if ($isArchived): ?>
                        <td class="data-table__fill data-table__muted" data-label="Why">
                            <?php if ($row->tag->archiveKind === 'remote_deleted'): ?>
                                <span class="ttag-archive-why">
                                    <?php if ($row->archiveConnectionType !== null): ?><?= ServiceMark::html($row->archiveConnectionType, 'sm') ?><?php endif; ?>
                                    <?= $row->archiveConnectionName !== null ? 'Deleted in ' . ViewEscape::name($row->archiveConnectionName) : 'Deleted in a connection' ?>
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
                        <td class="data-table__fill"><?= $pills($row) !== [] ? Badge::parts($pills($row)) : '<span class="data-table__none">Nothing</span>' ?></td>
                    <?php else: ?>
                        <td class="data-table__fill ttag-cell-links"><span class="ttag-cell-links-list<?= count($row->links) > $linksShown ? ' is-long' : '' ?>">
                            <?php if ($row->links === []): ?>
                                <span class="data-table__none">Local only</span>
                            <?php endif; ?>
                            <?php foreach ($row->links as $link): ?>
                                <?php if ($link->isHeld()): ?>
                                    <?php $heldNote = $link->appName === ''
                                        ? sprintf('%s no longer has tag %s. This link sends and pulls nothing until you link another connection tag or unlink it in the tag editor.', $link->connectionName, $link->remoteKey)
                                        : sprintf('%s now names tag %s “%s”. This link sends and pulls nothing until you keep it or link another connection tag in the tag editor.', $link->connectionName, $link->remoteKey, $link->appName); ?>
                                    <span class="ttag-app-link ttag-app-link--held" data-tooltip="<?= ViewEscape::escape($heldNote) ?>"><?= ServiceMark::html($link->connectionType, 'sm') ?><span class="ttag-app-link-name"><?= ViewEscape::name($link->remoteName) ?></span><span class="ttag-app-link-held" role="img" aria-label="<?= ViewEscape::escape($heldNote) ?>"><?= Icon::StatusWarning->html() ?></span></span>
                                <?php else: ?>
                                    <span class="ttag-app-link" data-tooltip="<?= ViewEscape::escape($link->connectionName . ': ' . $link->remoteName) ?>"><?= ServiceMark::html($link->connectionType, 'sm') ?><span class="ttag-app-link-name"><?= ViewEscape::name($link->remoteName) ?></span><?= $direction($link->direction) ?></span>
                                <?php endif; ?>
                            <?php endforeach; ?>
                            <?php if (count($row->links) > $linksShown): ?>
                                <button type="button" class="btn btn--link ttag-more-links" data-ttag-more-links aria-expanded="false"
                                        aria-label="<?= ViewEscape::escape('Show ' . CountFormatter::format(count($row->links) - 3) . ' more linked connection tags of ' . $row->tag->label) ?>"><?= ViewEscape::escape(CountFormatter::format(count($row->links) - 3)) ?> More</button>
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
                        <?= $menuHtml ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</div>
