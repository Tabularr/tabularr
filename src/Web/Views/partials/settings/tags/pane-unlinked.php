<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Web\Presenters\ServiceMark;
use App\Web\Presenters\TagRemoteName;
use App\Web\Presenters\ViewEscape;
use App\Web\Query\TagViewPage;
use App\Web\Query\TagViewRemoteRow;

/**
 * App tags unlinked by deletion or directly. They remain visible even when a tag is absent
 * from its app's current catalog. Removing the block does not import immediately.
 *
 * @param TagViewPage<TagViewRemoteRow> $rows
 * @param string $q
 * @param array<string, string> $query
 * @param string $activeSort
 * @param string $activeDir
 * @param bool $sortChanged
 * @param DateFormatter $dateFormatter template global
 */

/** @var TagViewPage<TagViewRemoteRow> $rows */
$search = is_string($q ?? null) ? $q : '';
$dates = ($dateFormatter ?? null) instanceof DateFormatter ? $dateFormatter : null;
require __DIR__ . '/_pane-sort.php';
/** @var callable(string, string, string, string=): string $sortHeader */
/** @var string $headHtml sortable headers built by the shared escaped-header presenter */
$headHtml = $sortHeader('Connection tag', 'remote', 'asc', 'data-table__fit')
    . $sortHeader('App', 'app', 'asc', 'data-table__fit')
    . $sortHeader('Titles', 'titles', 'desc', 'data-table__num');
?>
<div class="ttag-table-wrap" data-table-scroll>
    <?php if ($rows->rows === []): ?>
        <p class="data-table-caption"><?= ViewEscape::escape(trim($search) === '' ? 'No connection tags are unlinked.' : 'No unlinked connection tag matches the search.') ?></p>
    <?php else: ?>
        <div class="data-table-stack"><table class="data-table data-table--lg data-table--inset data-table--stack ttag-list">
            <thead><tr>
                <?= $headHtml ?>
                <th class="data-table__fit">When</th>
                <th class="data-table__fit" aria-label="Actions"></th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows->rows as $row): ?>
                <?php
                $values = ['connection_id' => (string) $row->connectionId, 'remote_key' => $row->remoteKey];
                $json = ViewEscape::jsonAttribute($values);
                ?>
                <tr>
                    <td class="data-table__fit data-table__main"><?= TagRemoteName::html($row->remoteName) ?></td>
                    <td class="data-table__fit" data-label="App"><span class="ttag-app-link"><?= ServiceMark::html($row->connectionType, 'sm') ?><?= ViewEscape::escape($row->connectionName) ?></span></td>
                    <td class="data-table__num" data-label="Titles"><?= ViewEscape::escape(CountFormatter::format($row->titleCount)) ?></td>
                    <td class="data-table__fit data-table__muted" data-label="When"><?= $row->skippedAt === null ? '' : ($dates === null ? ViewEscape::escape($row->skippedAt) : $dates->eventHtml($row->skippedAt, '')) ?></td>
                    <td class="data-table__fit data-table__end ttag-row-actions"><button type="button" class="btn btn--ghost btn--xs"
                        hx-post="/ui/tags/skips/unblock" hx-vals="<?= $json ?>"
                        hx-include="#ttag-pane-state, #ttag-pane-search" hx-target="#ttag-pane" hx-swap="outerHTML"
                        aria-label="<?= ViewEscape::escape('Remove import block for ' . $row->remoteName . ' from ' . $row->connectionName) ?>">Remove Block</button></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</div>
