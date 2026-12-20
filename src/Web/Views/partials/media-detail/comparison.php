<?php
declare(strict_types=1);

use App\Core\Utils\ByteFormatter;
use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\MediaComparisonTable;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * A comparison of files, fetched into a sheet pane: the Episodes or Tracklist pane, a folder's
 * Files, or the selection band's Files.
 *
 * The row over the table always shows, so the table starts a gap under the tabs, and ends with
 * the Columns button, which opens the shell's Columns menu named by `$columnsMenu`. When the
 * files span more than one volume, a segmented control in the row picks one, each with its
 * count in a box of its own, and app/media-panel-sheet fetches that volume into the same place.
 * The file the panel shows is the selected row. A value unlike most rows in a compared column
 * is marked, and its title names the usual value. A selection's rows carry their season in the
 * code, and a selection larger than the pane reads says so in `$capNote`.
 *
 * With `$opensFiles` a row opens its file in the detail band, through its title for the
 * keyboard. The selection's Files leave it off, because the selection band holds the panel
 * while two or more files are selected, and a file opened there would load out of sight.
 *
 * An album folder can hold two releases of the album, and the songs of a release other than the
 * album's own come after its own songs, under a row that spans the table and names that release, so
 * two songs numbered 1 read as songs of two releases.
 *
 * @var list<\App\Web\Repositories\MediaComparisonFile> $files
 * @var list<string> $columns
 * @var int $currentFileId
 * @var \App\Config\Model\MediaKind|null $kind
 * @var list<array{volume: int|null, label: string, count: int}> $volumes
 * @var string $volume
 * @var string $source
 */

/** @var ByteFormatter|null $byteFormatter */
$byteFormatter = $byteFormatter ?? null;
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */
$dateFormatter = $dateFormatter ?? null;
/** @var bool $withVolume */
$withVolume = $withVolume ?? false;
/** @var string $capNote */
$capNote = $capNote ?? '';
/** @var bool $opensFiles */
$opensFiles = $opensFiles ?? false;
/** @var string $columnsMenu */
$columnsMenu = $columnsMenu ?? 'media-panel-columns';

$table = MediaComparisonTable::build($files, $columns, $currentFileId, $kind, $byteFormatter ?? new ByteFormatter(), $dateFormatter, $withVolume);
$numeric = ['runtime', 'size', 'bitrate'];
$empty = $table->emptyColumns();
$hasOdd = false;
foreach ($table->rows as $row) {
    foreach ($row['cells'] as $cell) {
        $hasOdd = $hasOdd || $cell['odd'];
    }
}
?>
<div class="media-detail__comparison" data-comparison-source="<?= ViewEscape::escape($source) ?>" data-empty-columns="<?= ViewEscape::escape(implode(',', $empty)) ?>">
    <div class="media-detail__filters">
        <?php if ($volumes !== []): ?>
            <span class="segmented-control segmented-control--sm media-detail__volumes" role="group" aria-label="<?= ViewEscape::escape($kind?->groupTerm() ?? 'Group') ?>">
                <?php foreach ($volumes as $entry): ?>
                    <?php $key = $entry['volume'] === null ? 'none' : (string) $entry['volume']; ?>
                    <button type="button" class="segmented-control__item<?= $key === $volume ? ' is-active' : '' ?>"
                            aria-pressed="<?= $key === $volume ? 'true' : 'false' ?>"
                            data-action="media-panel.volume" data-volume="<?= ViewEscape::escape($key) ?>"><?= ViewEscape::escape($entry['label']) ?> <span class="segmented-control__count"><?= ViewEscape::escape(CountFormatter::format($entry['count'])) ?></span></button>
                <?php endforeach; ?>
            </span>
        <?php endif; ?>
        <?php if ($capNote !== ''): ?>
            <span class="media-detail__note"><?= OptionName::marked($capNote) ?></span>
        <?php endif; ?>
        <?php if ($hasOdd): ?>
            <span class="media-detail__note">A marked value is unlike most of these files.</span>
        <?php endif; ?>
        <button type="button" class="btn btn--sm media-detail__filters-end" data-action="media-panel.toggle-columns"
                aria-haspopup="dialog" aria-expanded="false" aria-controls="<?= ViewEscape::escape($columnsMenu) ?>" data-tooltip="Columns of this comparison">
            <?= Icon::ComparisonColumns->html() ?> Columns
        </button>
    </div>
    <?php if ($table->rows === []): ?>
        <?= EmptyState::line('No files to compare.') ?>
    <?php else: ?>
        <?php
        // A table with release rows is grouped, so its head and the release rows alternate as every grouped table's do.
        $grouped = array_any($table->rows, static fn(array $row): bool => $row['releaseEdition'] !== '');
        ?>
        <table class="data-table data-table--sm data-table--pan data-table--sticky<?= $grouped ? ' data-table--grouped' : '' ?><?= $opensFiles ? ' data-table--hover data-table--select' : '' ?>">
            <thead>
            <tr>
                <?php if ($table->hasCodes): ?><th><?= ViewEscape::escape($table->codeLabel) ?></th><?php endif; ?>
                <th>Title</th>
                <?php foreach ($table->columns as $column): ?>
                    <?php $classes = array_filter([in_array($column['key'], $numeric, true) ? 'data-table__num' : '', in_array($column['key'], $empty, true) ? 'data-table__empty' : '']); ?>
                    <th<?= $classes !== [] ? ' class="' . ViewEscape::escape(implode(' ', $classes)) . '"' : '' ?>><?= ViewEscape::escape($column['label']) ?></th>
                <?php endforeach; ?>
            </tr>
            </thead>
            <tbody>
            <?php $shownRelease = ''; ?>
            <?php foreach ($table->rows as $row): ?>
                <?php if ($row['releaseEdition'] !== '' && $row['releaseEdition'] !== $shownRelease): ?>
                    <tr class="data-table__group">
                        <th scope="colgroup" colspan="<?= ($table->hasCodes ? 2 : 1) + count($table->columns) ?>"><?= ViewEscape::name($row['release']) ?></th>
                    </tr>
                <?php endif; ?>
                <?php $shownRelease = $row['releaseEdition']; ?>
                <tr<?= $row['current'] ? ' class="is-selected" aria-current="true"' : '' ?> data-file-id="<?= (int) $row['id'] ?>"<?= $opensFiles ? ' data-action="media-panel.open-file"' : '' ?>>
                    <?php if ($table->hasCodes): ?><td><?= ViewEscape::escape($row['code']) ?></td><?php endif; ?>
                    <?php if ($opensFiles): ?>
                        <td><button type="button" class="media-detail__file-open" data-tooltip="Show this file's details"><?= ViewEscape::name($row['title']) ?></button></td>
                    <?php else: ?>
                        <td><?= ViewEscape::name($row['title']) ?></td>
                    <?php endif; ?>
                    <?php foreach ($table->columns as $column): ?>
                        <?php
                        $cell = $row['cells'][$column['key']];
                        $classes = array_filter([
                            in_array($column['key'], $numeric, true) ? 'data-table__num' : '',
                            $cell['odd'] ? 'media-detail__odd' : '',
                            in_array($column['key'], $empty, true) ? 'data-table__empty' : '',
                        ]);
                        $usualText = $cell['usual'] !== '' ? 'Most of these: ' . $cell['usual'] : 'Most of these have none';
                        ?>
                        <td<?= $classes !== [] ? ' class="' . ViewEscape::escape(implode(' ', $classes)) . '"' : '' ?><?= $cell['odd'] ? ' data-tooltip="' . ViewEscape::escape($usualText) . '"' : '' ?>><?= ViewEscape::escape($cell['value']) ?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
