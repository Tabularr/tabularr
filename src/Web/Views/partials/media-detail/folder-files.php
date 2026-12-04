<?php
declare(strict_types=1);

use App\Core\Utils\ByteFormatter;
use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\MediaFolderFilesTable;
use App\Web\Presenters\MiddleCut;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * A folder's Files pane, fetched into the sheet: every file on disk under the folder, of any
 * type, with what each is as a file. See {@see MediaFolderFilesTable}.
 *
 * The row over the table holds a segmented control of the folder's subfolders when the files
 * span several, which app/media-panel-sheet fetches one at a time as it does a comparison's
 * volumes and folds into +N when they do not fit, a segmented kind filter when the files are of
 * more than one kind, and Columns at its end.
 * The filter writes `data-file-filter` on this element, so a fetch starts at All again. A row
 * opens its file, and its name copies the full path.
 *
 * Each column but the name and Full Path, such as Folder, Size, or Modified, keeps its values on
 * one line at the width they need, and Subtitle Files does so up to a cap past which a value is
 * cut. The name takes what is left, cut in the middle with the whole name as its tooltip. Full
 * Path runs long, so while one of its rows holds a value it shares that room with the name, cut
 * the same way, and the table says so with `media-detail__files--shared`. A cut value carries its
 * whole text in its tooltip.
 *
 * @var list<\App\Web\Repositories\MediaFolderFile> $files
 * @var list<string> $columns
 * @var string $base
 * @var list<array{key: string, label: string, count: int}> $groups
 * @var string $group
 * @var string $source
 */

/** @var ByteFormatter|null $byteFormatter */
$byteFormatter = $byteFormatter ?? null;
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */
$dateFormatter = $dateFormatter ?? null;

$table = MediaFolderFilesTable::build($files, $columns, $base, $byteFormatter ?? new ByteFormatter(), $dateFormatter);
$empty = $table->emptyColumns();
// A shared column takes its share of the row only while a row holds a value in it.
$shared = array_any($table->columns, static fn(array $column): bool => $column['width'] === MediaFolderFilesTable::WIDTH_SHARED && !in_array($column['key'], $empty, true));
$widthClass = static fn(array $column): string => match ($column['width']) {
    MediaFolderFilesTable::WIDTH_SHARED => 'media-detail__shared',
    MediaFolderFilesTable::WIDTH_CAPPED => 'media-detail__fit media-detail__capped',
    default => 'media-detail__fit',
};
$hasOdd = false;

foreach ($table->rows as $row) {
    foreach ($row['cells'] as $cell) {
        $hasOdd = $hasOdd || $cell['odd'];
    }
}
?>
<div class="media-detail__comparison" data-comparison-source="<?= ViewEscape::escape($source) ?>" data-file-filter="all" data-empty-columns="<?= ViewEscape::escape(implode(',', $empty)) ?>">
    <div class="media-detail__filters">
        <?php if ($groups !== []): ?>
            <span class="segmented-control segmented-control--sm media-detail__volumes" role="group" aria-label="Folder">
                <?php foreach ($groups as $entry): ?>
                    <button type="button" class="segmented-control__item<?= $entry['key'] === $group ? ' is-active' : '' ?>"
                            aria-pressed="<?= $entry['key'] === $group ? 'true' : 'false' ?>"
                            data-action="media-panel.volume" data-volume="<?= ViewEscape::escape($entry['key']) ?>"><?= ViewEscape::escape($entry['label']) ?> <span class="segmented-control__count"><?= ViewEscape::escape(CountFormatter::format($entry['count'])) ?></span></button>
                <?php endforeach; ?>
            </span>
        <?php endif; ?>
        <?php if (count($table->kindCounts) > 1): ?>
            <span class="segmented-control segmented-control--sm media-detail__file-kinds" role="group" aria-label="Show files">
                <button type="button" class="segmented-control__item is-active" aria-pressed="true" data-action="media-panel.file-filter" data-filter="all">All <span class="segmented-control__count"><?= ViewEscape::escape(CountFormatter::format(count($table->rows))) ?></span></button>
                <?php foreach ($table->kindCounts as $kind => $count): ?>
                    <button type="button" class="segmented-control__item" aria-pressed="false" data-action="media-panel.file-filter" data-filter="<?= ViewEscape::escape($kind) ?>"><?= ViewEscape::escape(MediaFolderFilesTable::KINDS[$kind]['chip']) ?> <span class="segmented-control__count"><?= ViewEscape::escape(CountFormatter::format($count)) ?></span></button>
                <?php endforeach; ?>
            </span>
        <?php endif; ?>
        <?php if ($hasOdd): ?>
            <span class="media-detail__note">A marked value is unlike most files of its kind.</span>
        <?php endif; ?>
        <button type="button" class="btn btn--sm media-detail__filters-end" data-action="media-panel.toggle-columns"
                aria-haspopup="dialog" aria-expanded="false" aria-controls="media-panel-files-columns" data-tooltip="Columns of this list">
            <?= Icon::ComparisonColumns->html() ?> Columns
        </button>
    </div>
    <?php if ($table->rows === []): ?>
        <?= EmptyState::line('No files in this folder.') ?>
    <?php else: ?>
        <table class="data-table data-table--sm data-table--pan data-table--sticky data-table--hover data-table--select media-detail__files<?= $shared ? ' media-detail__files--shared' : '' ?>">
            <thead>
            <tr>
                <th class="data-table__name">Name</th>
                <?php foreach ($table->columns as $column): ?>
                    <?php $classes = array_filter([$column['numeric'] ? 'data-table__num' : '', $widthClass($column), in_array($column['key'], $empty, true) ? 'data-table__empty' : '']); ?>
                    <th<?= $classes !== [] ? ' class="' . ViewEscape::escape(implode(' ', $classes)) . '"' : '' ?>><?= ViewEscape::escape($column['label']) ?></th>
                <?php endforeach; ?>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($table->rows as $row): ?>
                <tr data-file-id="<?= (int) $row['id'] ?>" data-file-kind="<?= ViewEscape::escape($row['kind']) ?>" data-action="media-panel.open-file"<?= ValueTitle::attribute($row['path']) ?>>
                    <td class="data-table__name media-detail__name"><span class="copy-slot"><button type="button" class="media-detail__file-open"<?= ValueTitle::attribute($row['name']) ?>><?= MiddleCut::html($row['name']) ?></button><button type="button" class="copy-slot__button" data-action="clipboard.copy"
                            data-copy-text="<?= ViewEscape::escape($row['path']) ?>" data-tooltip="Copy the full path" aria-label="Copy the full path"><?= Icon::CopyOutline->html() ?></button></span></td>
                    <?php foreach ($table->columns as $column): ?>
                        <?php
                        $cell = $row['cells'][$column['key']];
                        $cuttable = $column['width'] !== MediaFolderFilesTable::WIDTH_VALUE && $cell['value'] !== '';
                        $classes = array_filter([$column['numeric'] ? 'data-table__num' : '', $widthClass($column), $cuttable ? 'media-detail__cut' : '', $cell['odd'] ? 'media-detail__odd' : '', in_array($column['key'], $empty, true) ? 'data-table__empty' : '']);
                        // A value that can be cut names itself whole in its tooltip, and a marked one says what most files hold.
                        $tooltip = implode("
", array_filter([
                            $cuttable ? $cell['value'] : '',
                            $cell['odd'] ? ($cell['usual'] !== '' ? 'Most of these: ' . $cell['usual'] : 'Most of these have none') : '',
                        ]));
                        ?>
                        <td<?= $classes !== [] ? ' class="' . ViewEscape::escape(implode(' ', $classes)) . '"' : '' ?><?= $tooltip !== '' ? ' data-tooltip="' . ViewEscape::escape($tooltip) . '"' : '' ?>><?php if ($cuttable && $cell['odd']): ?><span class="media-detail__odd-cut"><?= MiddleCut::html($cell['value']) ?></span><?php else: ?><?= $cuttable ? MiddleCut::html($cell['value']) : ViewEscape::escape($cell['value']) ?><?php endif; ?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
