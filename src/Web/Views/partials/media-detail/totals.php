<?php
declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\MediaTrackTotals;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * What a folder's files hold between them, fetched into the folder's Tracks pane, or the
 * selected files into the selection band's Totals: a row per kind of track, language, format
 * and track title, led by how many files carry it, and for a selection a row per release
 * group. A row fewer files carry than the folder holds is marked. A selection larger than the
 * pane reads says so in `$capNote`.
 *
 * @var \App\Web\Presenters\MediaTrackTotals $totals
 */

/** @var string $capNote */
$capNote = $capNote ?? '';
?>
<div class="media-detail__comparison">
    <div class="media-detail__filters">
        <span class="media-detail__eyebrow">Totals across <?= ViewEscape::escape(CountFormatter::withNoun($totals->fileCount, 'file', 'files')) ?></span>
        <?php if ($capNote !== ''): ?>
            <span class="media-detail__note"><?= OptionName::marked($capNote) ?></span>
        <?php endif; ?>
    </div>
    <?php if ($totals->rows === []): ?>
        <?= EmptyState::line('No file here has been read by MediaInfo yet.') ?>
    <?php else: ?>
        <table class="data-table data-table--sm data-table--pan data-table--sticky">
            <thead><tr><th>Files</th><th>Kind</th><th>Language</th><th>Format</th><th class="data-table__wrap">Track Title</th><th>Default In</th></tr></thead>
            <tbody>
            <?php foreach ($totals->rows as $row): ?>
                <?php $isGroup = $row['kind'] === MediaTrackTotals::RELEASE_GROUP; ?>
                <tr>
                    <td<?= $row['odd'] ? ' class="media-detail__odd"' : '' ?>><?= ViewEscape::escape(CountFormatter::withNoun($row['files'], 'file', 'files')) ?></td>
                    <td><?= ViewEscape::escape($row['kindLabel']) ?></td>
                    <td><?php if ($row['language'] !== ''): ?><?= ViewEscape::escape($row['language']) ?> <?= ViewEscape::name($row['languageName']) ?><?php elseif (!$isGroup): ?><span class="data-table__none">None</span><?php endif; ?></td>
                    <td><?= ViewEscape::escape($row['format']) ?></td>
                    <td class="data-table__wrap"><?php if ($row['title'] !== ''): ?><?= ViewEscape::name($row['title']) ?><?php elseif (!$isGroup): ?><span class="data-table__none">None</span><?php endif; ?></td>
                    <td><?= $row['defaultIn'] > 0 ? ViewEscape::escape(CountFormatter::withNoun($row['defaultIn'], 'file', 'files')) : '' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
