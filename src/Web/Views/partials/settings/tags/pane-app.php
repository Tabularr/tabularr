<?php

declare(strict_types=1);

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncMode;
use App\MediaTable\Presets\UiPreset;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\ServiceMark;
use App\Web\Presenters\TagFilterText;
use App\Web\Presenters\TagLinkDirections;
use App\Web\Presenters\TagRemoteName;
use App\Web\Presenters\TagRowMenu;
use App\Web\Presenters\TitleTagChip;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;
use App\Web\Query\TagPageSummary;
use App\Web\Query\TagViewPage;
use App\Web\Query\TagViewRemoteRow;

/**
 * The body of an app pane, included by `pane.php`: the connection's remote tags in the
 * state the request names, Imported, Skipped or All. `pane.php` draws the switch between
 * them with the count of each.
 *
 * An Imported row shows the tag it links to here and the link's direction, and ends in the
 * tag's row menu of {@see TagRowMenu}, which also sets the link's direction and unlinks it. The
 * Imported list carries the selection bar of `_selection-bar.php`, and each row checks its link
 * and its tag at once, so the bar's tag actions and its link actions both reach the row. The chip
 * of an imported row, in Imported and in All, drags its tag onto a group, and a checked row drags
 * the tags of every checked row. A row with no tag here drags nothing. A
 * skipped row says why the sync leaves it out and, when a hand can bring it in, imports or
 * restores it.
 * An Off connection shows the card that turns it on above the rows, because a link made by
 * hand keeps syncing while the connection is Off.
 *
 * Every row action posts the pane's state with it, and the answer is the pane again with the
 * nav and the cards out of band. `$actionHtml` is built here from escaped values, `$whyHtml`
 * is `TitleTagChip::render()`'s escaped markup or escaped text with an Icon glyph or
 * `TagFilterText`'s escaped phrase, and `$headHtml` holds the header cells, the sort buttons
 * of `_pane-sort.php` and literal labels.
 *
 * @param TagViewPage<TagViewRemoteRow> $rows
 * @param TagSyncConnection $connection
 * @param TagPageSummary|null $summary the groups and their colors
 * @param string $state `imported`, `skipped` or `all`
 * @param string $q the search the rows are filtered by
 * @param array<string, string> $query
 * @param string $activeSort
 * @param string $activeDir
 * @param bool $sortChanged
 * @param DateFormatter $dateFormatter template global
 * @param array<string, UiPreset> $workspaces each tag's workspace, by tag key, which the row menu offers
 */

/** @var TagViewPage<TagViewRemoteRow> $rows */
/** @var TagSyncConnection $connection */
$state = is_string($state ?? null) && in_array($state, ['imported', 'skipped', 'all'], true) ? $state : 'imported';
$search = is_string($q ?? null) ? $q : '';
$dates = ($dateFormatter ?? null) instanceof DateFormatter ? $dateFormatter : null;
$remoteNoun = ConnectionTypeCatalog::label($connection->type) . ' ' . ConnectionTypeCatalog::tagNoun($connection->type);
$connectionId = $connection->connectionId;
$mode = $connection->settings->mode;
$groupColors = [];
foreach (($summary ?? null) instanceof TagPageSummary ? $summary->groups : [] as $group) {
    $groupColors[$group->id] = $group->colorCssValue();
}
require __DIR__ . '/_pane-sort.php';
/** @var callable(string, string, string, string=): string $sortHeader */

$why = static function (TagViewRemoteRow $row) use ($mode, $dates): string {
    if ($row->state === 'new') {
        return ViewEscape::escape(match ($mode) {
            TagSyncMode::Review => 'Waits in To review',
            TagSyncMode::Automatic => 'Imports on the next sync',
            TagSyncMode::Off => 'Not imported, sync is off',
        });
    }
    $when = $row->skippedAt !== null && $dates !== null ? ' ' . $dates->eventHtml($row->skippedAt, '') : '';
    $filter = TagFilterText::html($row->filter);
    return match ($row->skipReason) {
        'unlinked' => Icon::UnlinkAppTag->html() . ' Unlinked by you' . $when,
        'skipped' => '<i class="fa-solid fa-ban" aria-hidden="true"></i> Skipped in review' . $when,
        'filter' => Icon::BuilderFilter->html() . ' ' . ViewEscape::escape('Filter ' . $row->filterNumber . ':') . ' ' . $filter,
        'no_filter_match' => Icon::BuilderFilter->html() . ' Matches no filter',
        'filter_failed' => Icon::BuilderFilter->html() . ' ' . ViewEscape::escape('Filter ' . $row->filterNumber . ' could not be checked'),
        'archived_here' => Icon::Archive->html() . ' ' . ViewEscape::escape('Its tag here, ' . ($row->tagLabel ?? '') . ', is archived'),
        'invalid_name' => ViewEscape::escape('Its name cannot be a tag here'),
        default => ViewEscape::escape('Skipped'),
    };
};
/** @return array{label?: string, color?: string, icon?: string} the chip fields of the tag a row links to */
$chipTag = static fn(TagViewRemoteRow $row): array => array_filter([
    'label' => $row->tagLabel ?? '',
    'color' => $row->tagColor,
    'icon' => $row->tagIcon,
], static fn(?string $value): bool => $value !== null && $value !== '');
/**
 * The chip of the tag a row links to. It shares its row with the connection's name, the group,
 * the direction, and the title count, so in a narrow window it ends in an ellipsis, and its whole
 * name is its value title, which the browser shows on hover. It drags its tag onto a group in the
 * left list, and its `data-ttag-drag` names the tag, because the row's `data-tag-id` is the link's.
 */
$linkedChip = static fn(TagViewRemoteRow $row): string => TitleTagChip::render(
    $chipTag($row),
    attributes: array_map(static fn(string|true $value): string => $value === true ? '' : $value, ValueTitle::attributes($row->tagLabel ?? ''))
        + ['draggable' => 'true', 'data-ttag-drag' => (string) (int) $row->tagId],
);
$action = static function (TagViewRemoteRow $row): string {
    $keys = ['connection_id' => (string) $row->connectionId, 'remote_key' => $row->remoteKey];
    $kind = $row->skipAction();
    if ($kind === null) {
        return '';
    }
    [$icon, $label] = $kind === 'restore' ? [Icon::RestoreAppTag, 'Restore'] : [Icon::ImportAppTag, 'Import'];
    return '<button type="button" class="btn btn--ghost btn--xs" hx-post="/ui/tags/skips/restore"'
        . ' hx-vals="' . ViewEscape::jsonAttribute($keys) . '"'
        . ' hx-include="#ttag-pane-state, #ttag-pane-search" hx-target="#ttag-pane" hx-swap="outerHTML"'
        . ' aria-label="' . ViewEscape::escape($label . ' ' . $row->remoteName) . '">' . $icon->html() . ' ' . $label . '</button>';
};
$workspaces = is_array($workspaces ?? null) ? $workspaces : [];
$workspaceOf = static fn(TagViewRemoteRow $row): ?UiPreset => ($workspaces[$row->tagKey ?? ''] ?? null) instanceof UiPreset ? $workspaces[$row->tagKey ?? ''] : null;
/** The row attributes of a link: its tag, which the row menu reads, and the link that the menu unlinks. */
$linkAttributes = static fn(TagViewRemoteRow $row): string => TagRowMenu::attributeHtml(
    TagRowMenu::attributes((int) $row->tagId, $row->tagKey ?? '', $row->tagLabel ?? '', $workspaceOf($row)) + [
        'data-mapping-id' => (string) $row->mappingId,
        'data-connection-id' => (string) $row->connectionId,
        'data-remote-key' => $row->remoteKey,
    ],
);
$linkMenu = static fn(TagViewRemoteRow $row): string => TagRowMenu::html(
    'ttag-link-menu-' . (int) $row->mappingId,
    TagRowMenu::LINK,
    TagRowMenu::config($workspaceOf($row), link: $row),
);
$counts = $rows->counts;
// The Off card already says that nothing is linked here, so an empty Imported list adds no line.
$offAndEmpty = $rows->rows === [] && $mode === TagSyncMode::Off && $state === 'imported' && $search === '';
/** @var non-falsy-string $headHtml the header cells, the sort buttons of `_pane-sort.php` and literal labels */
$headHtml = $state === 'imported'
    ? $sortHeader($remoteNoun, 'remote', 'asc', 'data-table__fit')
        . '<th class="data-table__fit data-table__icon" aria-hidden="true"></th>'
        . $sortHeader('Tag here', 'tag', 'asc', 'data-table__fill')
        . $sortHeader('Group', 'group', 'asc', 'data-table__fit')
        . $sortHeader('Direction', 'direction', 'asc', 'data-table__fit')
        . $sortHeader('Titles', 'titles', 'desc', 'data-table__num')
    : $sortHeader($remoteNoun, 'remote', 'asc', 'data-table__fit')
        . $sortHeader('Titles', 'titles', 'desc', 'data-table__num')
        . '<th class="data-table__fill">' . ($state === 'skipped' ? 'Why it is skipped' : 'Tag here or why it is left out') . '</th>';
?>
<?php if ($mode === TagSyncMode::Off): ?>
    <?= Callout::open(extra: 'ttag-sync-off') ?>
        <?= ServiceMark::html($connection->type) ?>
        <p class="ttag-sync-off-text">
            <strong>New tags are not imported from <?= ViewEscape::name($connection->name) ?>.</strong>
            <?php if (isset($counts['all'])): ?>
                <span class="ttag-sync-off-sub"><?= ViewEscape::escape(CountFormatter::format($counts['all']) . ' ' . ConnectionTypeCatalog::tagNoun($connection->type, $counts['all']) . ' in ' . $connection->name . ', '
                    . match ($counts['imported']) {
                        0 => 'none linked here.',
                        1 => '1 linked here, which keeps syncing.',
                        default => CountFormatter::format($counts['imported']) . ' linked here, which keep syncing.',
                    }) ?></span>
            <?php endif; ?>
        </p>
        <div class="ttag-sync-off-actions">
            <button type="button" class="btn btn--ghost btn--sm" hx-post="/ui/tags/sync/<?= (int) $connectionId ?>/mode"
                    hx-vals='{"mode":"review"}' hx-target="#ttag-apps" hx-swap="outerHTML" hx-sync="#ttag-apps:replace">Review</button>
            <button type="button" class="btn btn--primary btn--sm" hx-post="/ui/tags/sync/<?= (int) $connectionId ?>/mode"
                    hx-vals='{"mode":"automatic"}' hx-target="#ttag-apps" hx-swap="outerHTML" hx-sync="#ttag-apps:replace">Automatic</button>
        </div>
    <?= Callout::close() ?>
<?php endif; ?>
<?php if (!$offAndEmpty): ?>
<?php if ($rows->rows !== [] && $state === 'imported'): ?>
    <?php $linkConnection = $connection; ?>
    <?php require __DIR__ . '/_selection-bar.php'; ?>
<?php endif; ?>
<div class="ttag-table-wrap" data-table-scroll>
    <?php if ($rows->rows === []): ?>
        <p class="data-table-caption"><?= ViewEscape::escape(match (true) {
            $search !== '' => 'No ' . $remoteNoun . ' matches the search.',
            $state === 'imported' => 'No ' . $remoteNoun . ' is linked here yet.',
            $state === 'skipped' => 'The sync leaves no ' . $remoteNoun . ' out.',
            default => $connection->name . ' has no ' . ConnectionTypeCatalog::tagNoun($connection->type, 0) . '.',
        }) ?></p>
    <?php else: ?>
        <div class="data-table-stack"><table class="data-table data-table--share data-table--lg data-table--inset data-table--stack ttag-list<?= $state === 'imported' ? ' data-table--stack-select ttag-list--select' : '' ?>" data-ttag-selectable="<?= $state === 'imported' ? '1' : '0' ?>">
            <thead>
            <tr>
                <?php if ($state === 'imported'): ?>
                    <th class="ttag-col-select data-table__select data-table__stack-head"><label class="checkbox-hit-area"><input type="checkbox" data-ttag-select-all aria-label="Select all links on this page"><span class="checkbox-hit-area__ring"></span></label></th>
                <?php endif; ?>
                <?= $headHtml ?>
                <th class="data-table__fit" aria-label="Actions"></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($rows->rows as $row): ?>
                <?php
                $whyHtml = $row->state === 'imported' ? $linkedChip($row) : $why($row);
                $actionHtml = $action($row);
                $rowAttributesHtml = $row->state === 'imported' ? $linkAttributes($row) : '';
                $menuHtml = $row->state === 'imported' ? $linkMenu($row) : '';
                ?>
                <?php if ($state === 'imported'): ?>
                    <tr data-tag-id="<?= (int) $row->mappingId ?>"<?= $rowAttributesHtml ?>>
                        <td class="ttag-col-select data-table__select"><label class="checkbox-hit-area"><input type="checkbox" data-ttag-select name="mapping_ids[]" value="<?= (int) $row->mappingId ?>" aria-label="Select the <?= ViewEscape::escape($row->remoteName) ?> link"><span class="checkbox-hit-area__ring"></span></label><input type="checkbox" data-ttag-select name="tag_ids[]" value="<?= (int) $row->tagId ?>" hidden tabindex="-1" aria-hidden="true"></td>
                        <td class="data-table__fit data-table__main"><?= TagRemoteName::html($row->remoteName) ?></td>
                        <td class="data-table__fit data-table__icon data-table__muted data-table__blank"><?= Icon::ChangedTo->html() ?></td>
                        <td class="data-table__fill" data-label="Tag Here"><?= $linkedChip($row) ?></td>
                        <td class="data-table__fit">
                            <?php if ($row->groupName === null || $row->groupId === null): ?>
                                <span class="data-table__none">None</span>
                            <?php else: ?>
                                <span class="ttag-group-ref"><span class="ttag-group-dot" style="--ttag-group-color:<?= ViewEscape::escape($groupColors[$row->groupId] ?? 'var(--neutral)') ?>" aria-hidden="true"></span><span class="ttag-group-name"<?= ValueTitle::attribute($row->groupName) ?>><?= ViewEscape::name($row->groupName) ?></span></span>
                            <?php endif; ?>
                        </td>
                        <td class="data-table__fit ttag-link-dir" data-label="Direction"><?= ViewEscape::escape(TagLinkDirections::label($row->direction)) ?></td>
                        <td class="data-table__num" data-label="Titles"><?= ViewEscape::escape(CountFormatter::format($row->titleCount)) ?></td>
                        <td class="data-table__actions"><?= $menuHtml ?></td>
                    </tr>
                <?php else: ?>
                    <tr<?= $row->state === 'imported' ? $rowAttributesHtml : ' class="ttag-row--dim"' ?>>
                        <td class="data-table__fit data-table__main"><?= TagRemoteName::html($row->remoteName) ?></td>
                        <td class="data-table__num" data-label="Titles"><?= ViewEscape::escape(CountFormatter::format($row->titleCount)) ?></td>
                        <td class="data-table__fill<?= $row->state === 'imported' ? '' : ' data-table__muted' ?>"><span class="ttag-why"><?= $whyHtml ?></span></td>
                        <td class="data-table__actions ttag-row-actions"><?= $row->state === 'imported' ? $menuHtml : $actionHtml ?></td>
                    </tr>
                <?php endif; ?>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</div>
<?php endif; ?>
