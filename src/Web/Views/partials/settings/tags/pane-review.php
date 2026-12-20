<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ServiceMark;
use App\Web\Presenters\TagRemoteName;
use App\Web\Presenters\TitleTagChip;
use App\Web\Presenters\ViewEscape;
use App\Web\Query\TagPageSummary;
use App\Web\Query\TagViewPage;
use App\Web\Query\TagViewRemoteRow;

/**
 * The body of the To review pane, included by `pane.php`: every new remote tag of the
 * connections on Review, with the tag it would become here. `pane.php` draws the switch
 * that filters the list to one app.
 *
 * Import All and Skip All act on every row the switch and the search list, on all pages,
 * which is why they sit here, where the search swaps them, rather than beside the search.
 * Each row imports, links to a tag of the user's choice, or skips. With All chosen, the
 * Connection column names each row's connection, because two connections can offer a tag of one
 * name, and with one connection chosen the switch names it. A Review connection whose list could
 * not load is a row with its reason. `$becomesHtml` is `TitleTagChip::render()`'s
 * markup with a pill of escaped text, `$actionsHtml` is built here from escaped values, and
 * `$headHtml` holds the sort buttons of `_pane-sort.php`.
 *
 * @param TagViewPage<TagViewRemoteRow> $rows
 * @param string $q the search the rows are filtered by
 * @param array<string, string> $query
 * @param string $activeSort
 * @param string $activeDir
 * @param bool $sortChanged
 * @param TagPageSummary|null $summary the page's counts, which name the connection chosen
 */

/** @var TagViewPage<TagViewRemoteRow> $rows */
$search = is_string($q ?? null) ? $q : '';
$everyApp = !is_array($query ?? null) || ($query['app'] ?? '') === '';
// The connection the switch chooses, which the empty list names once its last row is gone.
$chosenApp = !$everyApp && is_array($query ?? null) && ($summary ?? null) instanceof TagPageSummary
    ? $summary->connection(is_numeric($query['app'] ?? null) ? (int) $query['app'] : 0)
    : null;
require __DIR__ . '/_pane-sort.php';
/** @var callable(string, string, string, string=): string $sortHeader */

$becomes = static function (TagViewRemoteRow $row): string {
    $chip = TitleTagChip::render(array_filter([
        'label' => $row->tagLabel ?? $row->remoteName,
        'color' => $row->tagColor,
        'icon' => $row->tagIcon,
    ], static fn(?string $value): bool => $value !== null && $value !== ''));
    [$pill, $title] = match ($row->resolution) {
        'created' => $row->nameTaken ? ['New', 'Its name is taken here, so the connection name is added'] : ['New', ''],
        'former_link' => ['Earlier tag of ' . $row->resolutionConnectionName, 'The tag this connection tag was linked to before'],
        'linked_name' => ['Linked in ' . $row->resolutionConnectionName, 'The tag another connection links under this name'],
        'label' => ['Existing', 'The tag here with this name'],
        default => ['', ''],
    };
    if ($row->restoresTag) {
        [$pill, $title] = [$pill . ', restored', 'The tag is archived and returns from Archived'];
    }

    return $chip . ($pill === '' ? '' : ' ' . Badge::html(
        $pill,
        $row->resolution === 'created' ? BadgeTone::Accent : BadgeTone::Neutral,
        attributes: $title === '' ? [] : ['data-tooltip' => $title],
    ));
};
$actions = static function (TagViewRemoteRow $row): string {
    $key = $row->connectionId . ':' . $row->remoteKey;
    $linkQuery = http_build_query(['connection_id' => $row->connectionId, 'remote_key' => $row->remoteKey], '', '&', PHP_QUERY_RFC3986);

    return '<button type="button" class="btn btn--xs" hx-post="/ui/tags/review" hx-vals="' . ViewEscape::jsonAttribute(['action' => 'import', 'rows' => $key]) . '"'
        . ' hx-include="#ttag-pane-state, #ttag-pane-search" hx-target="#ttag-pane" hx-swap="outerHTML"'
        . ' aria-label="' . ViewEscape::escape('Import ' . $row->remoteName . ' from ' . $row->connectionName) . '">' . Icon::ImportAppTag->html() . ' Import</button>'
        . '<button type="button" class="btn btn--ghost btn--xs" hx-get="/partials/tags/review/link?' . ViewEscape::escape($linkQuery) . '"'
        . ' hx-target="#ctx-dialog-anchor" hx-swap="innerHTML" aria-label="' . ViewEscape::escape('Link ' . $row->remoteName . ' from ' . $row->connectionName . ' to a tag here') . '">' . Icon::LinkAppTag->html() . ' Link To…</button>'
        . '<button type="button" class="btn btn--ghost btn--xs" hx-post="/ui/tags/review" hx-vals="' . ViewEscape::jsonAttribute(['action' => 'skip', 'rows' => $key]) . '"'
        . ' hx-include="#ttag-pane-state, #ttag-pane-search" hx-target="#ttag-pane" hx-swap="outerHTML"'
        . ' aria-label="' . ViewEscape::escape('Skip ' . $row->remoteName . ' from ' . $row->connectionName) . '"><i class="fa-solid fa-ban" aria-hidden="true"></i> Skip</button>';
};
$total = $rows->total;
/** @var string $headHtml the sortable header cells, the sort buttons of `_pane-sort.php` */
$headHtml = $sortHeader('New connection tag', 'remote', 'asc', 'data-table__fit')
    . ($everyApp ? $sortHeader('Connection', 'app', 'asc', 'data-table__fit') : '')
    . $sortHeader('Titles', 'titles', 'desc', 'data-table__num');
?>
<?php if ($total > 0): ?>
    <div class="ttag-bulk-actions">
        <button type="button" class="btn btn--ghost btn--sm" hx-post="/ui/tags/review"
                hx-vals="<?= ViewEscape::jsonAttribute(['action' => 'skip', 'all' => '1']) ?>" hx-include="#ttag-pane-state, #ttag-pane-search" hx-target="#ttag-pane" hx-swap="outerHTML"
                hx-confirm="<?= ViewEscape::escape($total === 1 ? 'The connection tag listed here stays out of the sync until you restore it.' : 'The ' . CountFormatter::format($total) . ' connection tags listed here stay out of the sync until you restore them.') ?>"
                data-confirm-title="Skip All" data-confirm-ok="Skip All">Skip All</button>
        <button type="button" class="btn btn--primary btn--sm" hx-post="/ui/tags/review"
                hx-vals="<?= ViewEscape::jsonAttribute(['action' => 'import', 'all' => '1']) ?>" hx-include="#ttag-pane-state, #ttag-pane-search" hx-target="#ttag-pane" hx-swap="outerHTML"
                hx-confirm="<?= ViewEscape::escape($total === 1 ? 'The connection tag listed here links to a tag here, and every title that carries it gets that tag. Where Direction is Both Ways, the link also adds the connection tag there to the titles that have the tag here.' : 'The ' . CountFormatter::format($total) . ' connection tags listed here link to tags here, and every title that carries one gets its tag. Where Direction is Both Ways, each link also adds its connection tag there to the titles that have the tag here.') ?>"
                data-confirm-title="Import All" data-confirm-ok="Import All"><?= Icon::ImportAppTag->html() ?> Import All <?= ViewEscape::escape(CountFormatter::format($total)) ?></button>
    </div>
<?php endif; ?>
<div class="ttag-table-wrap" data-table-scroll>
    <?php if ($rows->rows === [] && $rows->failures === []): ?>
        <p class="data-table-caption"><?= $search !== '' ? ViewEscape::escape('No new connection tag matches the search.')
            : ($chosenApp !== null ? 'No tag of ' . ViewEscape::name($chosenApp->name) . ' waits for review.' : ViewEscape::escape('No connection tag waits for review.')) ?></p>
    <?php else: ?>
        <div class="data-table-stack"><table class="data-table data-table--share data-table--lg data-table--inset data-table--stack ttag-list">
            <thead>
            <tr>
                <?= $headHtml ?>
                <th class="data-table__fill">Becomes</th>
                <th class="data-table__fit" aria-label="Actions"></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($rows->failures as $failure): ?>
                <tr class="ttag-row--error">
                    <td class="data-table__fit data-table__main"><span class="ttag-app-link"><?= ServiceMark::html($failure->connectionType, 'sm') ?><?= ViewEscape::name($failure->connectionName) ?></span></td>
                    <td colspan="<?= $everyApp ? 4 : 3 ?>" class="data-table__fill data-table__whole" role="alert"><?= OptionName::marked('Could not list its tags. ' . ($failure->error ?? '')) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php foreach ($rows->rows as $row): ?>
                <?php
                $becomesHtml = $becomes($row);
                $actionsHtml = $actions($row);
                ?>
                <tr>
                    <?php if ($everyApp): ?>
                        <td class="data-table__fit data-table__main"><?= TagRemoteName::html($row->remoteName) ?></td>
                        <td class="data-table__fit" data-label="Connection"><span class="ttag-app-link"><?= ServiceMark::html($row->connectionType, 'sm') ?><?= ViewEscape::name($row->connectionName) ?></span></td>
                    <?php else: ?>
                        <td class="data-table__fit data-table__main"><span class="ttag-app-link" data-tooltip="<?= ViewEscape::escape($row->connectionName) ?>"><?= ServiceMark::html($row->connectionType, 'sm') ?><?= TagRemoteName::html($row->remoteName) ?></span></td>
                    <?php endif; ?>
                    <td class="data-table__num" data-label="Titles"><?= ViewEscape::escape(CountFormatter::format($row->titleCount)) ?></td>
                    <td class="data-table__fill" data-label="Becomes"><span class="ttag-becomes"><?= $becomesHtml ?></span></td>
                    <td class="data-table__fit data-table__end ttag-row-actions"><?= $actionsHtml ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</div>
