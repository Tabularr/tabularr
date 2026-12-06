<?php
declare(strict_types=1);

use App\Config\Model\TitleFolderException;
use App\Core\Utils\Cast;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\TitleFolderList;
use App\Web\Services\TitleFolderListPage;

/**
 * One page of the path dialog's title folder exceptions list, which
 * `POST /settings/libraries/path/title-folders` answers with into `#path-title-exceptions-list`.
 *
 * Each row's dropdown counts from its own folder. The option equal to the path's Title
 * Folders setting carries the Path default badge, and choosing it removes the exception. A
 * suggested row carries a tag naming the option a signal or its indexed media suggests, and
 * the tag's tooltip says which.
 * `app/settings-libraries` keeps the working list, writes each row's layout line and hides
 * the tag once the row holds the suggested option.
 *
 * @var TitleFolderListPage|null $folderPage The page, or null when the list could not be read.
 * @var string $folderView {@see TitleFolderList::VIEW_CHANGED} or {@see TitleFolderList::VIEW_ALL}.
 * @var string $folderSearch The All view's search text.
 * @var int $pathTitleDepth The path's own Title Folders setting.
 * @var string $folderError Why the list could not be read, or empty.
 */

$folderPage = $folderPage ?? null;
$folderView = Cast::toString($folderView ?? TitleFolderList::VIEW_CHANGED);
$folderSearch = Cast::toString($folderSearch ?? '');
$pathTitleDepth = max(1, Cast::toInt($pathTitleDepth ?? 1));
$folderError = Cast::toString($folderError ?? '');

// The depth each option names, counted from the row's folder.
$depthLabels = TitleFolderException::DEPTH_LABELS;
$pathDefault = $pathTitleDepth - 1;
$depthOptions = [];
foreach ($depthLabels as $depth => $label) {
    $option = ['value' => (string) $depth, 'label' => $label];
    if ($depth === $pathDefault) {
        $option['badge'] = 'Path default';
    }
    $depthOptions[] = $option;
}
?>
<?php if ($folderPage === null): ?>
    <?= EmptyState::html('The folders could not be listed', $folderError, error: true) ?>
<?php elseif ($folderPage->total === 0 && $folderView === TitleFolderList::VIEW_ALL): ?>
    <?= EmptyState::html(
        $folderSearch === '' ? 'No folders under this path' : 'No folder matches the search',
        $folderSearch === '' ? 'Folders appear here once they exist on disk or a scan finds them.' : '',
    ) ?>
<?php elseif ($folderPage->total === 0): ?>
    <?= EmptyState::open() ?>
        <?= EmptyState::textOpen() ?>
            <p class="empty-state__title">No folder reads differently</p>
            <p class="empty-state__hint">Every folder under this path takes the path's setting, and its indexed files suggest no change. Search all folders to change one.</p>
        <?= EmptyState::textClose() ?>
        <button type="button" class="btn btn--sm" data-path-title-exceptions-search-all>Search All Folders</button>
    <?= EmptyState::close() ?>
<?php else: ?>
    <table class="data-table data-table--inset path-title-exceptions-table">
        <thead>
        <tr>
            <th>Folder</th>
            <th class="data-table__fit" data-path-title-exceptions-header>Title folders are</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($folderPage->rows as $index => $row): ?>
            <?php
            $value = $row->titleDepth ?? $pathDefault;
            $changed = $value !== $pathDefault;
            $comboId = 'path-title-exceptions-row-' . (int) $index;
            $suggested = $row->suggestedDepth;
            ?>
            <tr class="path-title-exceptions-row<?= $changed ? ' is-changed' : '' ?>" data-folder="<?= ViewEscape::escape($row->folder) ?>"<?php if ($suggested !== null): ?> data-suggested-depth="<?= (int) $suggested ?>"<?php endif; ?>>
                <td class="data-table__wrap">
                    <span class="path-title-exceptions-name"><?= ViewEscape::name($row->folder) ?></span>
                    <?php if ($row->onDisk === false): ?>
                        <?= Badge::html('Not found', BadgeTone::Warning, small: true, attributes: ['data-tooltip' => 'This folder is not on disk, and its exception is kept because a share can be down.']) ?>
                    <?php endif; ?>
                    <?php if ($suggested !== null && isset($depthLabels[$suggested])): ?>
                        <?= Badge::html('Suggested: ' . strtolower($depthLabels[$suggested]), BadgeTone::Info, small: true, attributes: [
                            'data-path-title-exceptions-suggestion' => true,
                            'data-tooltip' => ($row->suggestionReason ?? 'Where this folder\'s indexed files sit suggests this option.') . ' Nothing changes until you choose it.',
                        ] + ($suggested === $value ? ['hidden' => true] : [])) ?>
                    <?php endif; ?>
                    <code class="path-title-exceptions-layout" data-path-title-exceptions-layout<?= $changed ? '' : ' hidden' ?>></code>
                </td>
                <td class="data-table__fit">
                    <div id="<?= ViewEscape::escape($comboId) ?>" data-combo="<?= ViewEscape::jsonAttribute([
                        'name' => 'folder_title_depth',
                        'options' => $depthOptions,
                        'value' => (string) $value,
                        'className' => 'combobox--sm',
                    ]) ?>"></div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php
    $pagination = [
        'id' => 'path-title-exceptions-pagination',
        'ariaLabel' => 'Pages of folders',
        'page' => $folderPage->page,
        'perPage' => $folderPage->perPage,
        'total' => $folderPage->total,
        'totalPages' => $folderPage->totalPages(),
        'rangeStart' => min($folderPage->total, ($folderPage->page - 1) * $folderPage->perPage + 1),
        'rangeEnd' => min($folderPage->total, $folderPage->page * $folderPage->perPage),
        'itemSingular' => 'folder',
        'itemPlural' => 'folders',
        'showPageSize' => false,
        'pageAttributes' => [
            'hx-post' => '/settings/libraries/path/title-folders',
            'hx-include' => '#path-title-exceptions-query',
            'hx-vals' => '{"page":"{page}"}',
            'hx-target' => '#path-title-exceptions-list',
            'hx-swap' => 'innerHTML',
        ],
    ];
    require __DIR__ . '/../../pagination.php';
    ?>
<?php endif; ?>
