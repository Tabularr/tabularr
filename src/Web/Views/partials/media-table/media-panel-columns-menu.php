<?php
declare(strict_types=1);

use App\Web\Presenters\MediaComparisonTable;
use App\Web\Presenters\MediaFolderFilesTable;
use App\Web\Presenters\ViewEscape;

/**
 * A Columns menu of the sheet's tables, which the Columns button at the end of a table's row
 * opens: the episodes family's over the Episodes and Tracklist panes, the selection family's
 * over the selection band's Files, and the folder files family's over a folder's Files.
 *
 * It sits in the panel shell beside the band options, so a row click that replaces the band
 * leaves it alone. Each family keeps its choice in its own setting, apart from the media
 * table's column preset so a quick comparison never changes the table. app/media-panel-sheet
 * saves it and fetches the open tables again.
 *
 * @var array{episode_columns?: list<string>, selection_columns?: list<string>, folder_files_columns?: list<string>} $panelOptions
 * @var string $columnsFamily MediaComparisonTable::EPISODES or ::SELECTION, or MediaFolderFilesTable::FAMILY
 */

$panelOptions = $panelOptions ?? [];
$columnsFamily = $columnsFamily ?? MediaComparisonTable::EPISODES;
[$menuId, $settingKey, $catalog, $chosenColumns] = match ($columnsFamily) {
    MediaComparisonTable::SELECTION => ['media-panel-selection-columns', MediaComparisonTable::settingKey($columnsFamily), MediaComparisonTable::COLUMNS, $panelOptions['selection_columns'] ?? []],
    MediaFolderFilesTable::FAMILY => ['media-panel-files-columns', MediaFolderFilesTable::SETTING, MediaFolderFilesTable::COLUMNS, $panelOptions['folder_files_columns'] ?? []],
    default => ['media-panel-columns', MediaComparisonTable::settingKey($columnsFamily), MediaComparisonTable::COLUMNS, $panelOptions['episode_columns'] ?? []],
};
?>
<div class="menu menu--end media-panel-options media-panel-options--columns" id="<?= ViewEscape::escape($menuId) ?>"
     data-columns-setting="<?= ViewEscape::escape($settingKey) ?>" role="dialog" aria-label="Columns" hidden>
    <div class="menu-heading">Columns</div>
    <?php foreach ($catalog as $columnKey => $column): ?>
        <label class="menu-item media-panel-options__row">
            <input type="checkbox" data-action-change="media-panel.save-columns" data-column="<?= ViewEscape::escape($columnKey) ?>"<?= in_array($columnKey, $chosenColumns, true) ? ' checked' : '' ?>>
            <span class="menu-item-label"><?= ViewEscape::escape($column['label']) ?></span>
        </label>
    <?php endforeach; ?>
    <div class="menu-sep" role="presentation"></div>
    <p class="menu-note">These columns are kept apart from the table's column preset.</p>
</div>
