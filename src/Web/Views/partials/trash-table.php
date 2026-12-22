<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Core\Files\FileExtension;
use App\Core\Files\TrashDirectoryNames;
use App\Core\Files\WritePolicy;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Library\Files\TrashCopyRole;
use App\Library\Files\TrashRemovalReason;
use App\Tasks\System\BackupCopyAction;
use App\Tasks\System\BackupCopyActionKind;
use App\Web\Config\Icon;
use App\Web\Models\TrashLedgerEntry;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\DataTable;
use App\Web\Presenters\DeleteReasonVocabulary;
use App\Web\Presenters\HelpIcon;
use App\Web\Presenters\MiddleCut;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\PreviewableMedia;
use App\Web\Presenters\RestoreDetail;
use App\Web\Presenters\RowMenu;
use App\Web\Presenters\TrashCopyRoleVocabulary;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * One page of the durable trash ledger, GET /settings/trash/table.
 *
 * It fills `#trash-table` on Settings → Trash as the shell's table
 * (docs/SETTINGS_UI.md): the filename over its original folder, the size, when
 * it was trashed over its status, why over the task, and the actions. The filename takes what
 * the other columns leave, and the rows stack where those do not fit. The foot is the shared pager.
 *
 * A row is a deleted file or a backup copy, and both offer the same actions. A backup copy's
 * name is the copy's own, over its source file's name, and its button may read Return to
 * Staged Files or be grayed out with `$copyActions`' reason. A row whose file a purge removed
 * offers no Restore or View of a version the app no longer tracks, and keeps Delete.
 *
 * Four row states:
 *
 *  1. Restorable: the ledger says the copy is in the trash, and `$presentRows` agrees.
 *     View, Restore, Delete and Log are offered as icon buttons.
 *  2. Folder not reachable: the copy's trash folder is in `$offlineRows`, so the copy may
 *     still be there. Dimmed, with Delete, which offers to forget it, and Log. A row also in
 *     `$unrecordedRows` reads Copy not found instead: its folder answered and the copy is not
 *     there, but no record says which drive it went to, so it is not read as missing.
 *  3. Copy missing: the ledger still points at the copy but the file is not there,
 *     because the trash was emptied by hand while retention was off and nothing marked
 *     the row. Dimmed, with the verdict, Delete and Log. This page never writes the marking
 *     on a read, because the ledger's own writers own that.
 *  4. Removed: `deleted_at` is set. Dimmed, with the date and reason, except for the
 *     legacy `unknown` backfill, whose date is a floor rather than a cleanup time and is
 *     not shown. A backup copy has no such state, because its row is deleted when it goes.
 *
 * The view opens no trash path. The controller asks each trash folder on the page through
 * {@see \App\Library\Cleanup\TrashSurvey}, which checks each copy in a child of its own, so
 * a silent share costs the page its patience and no more.
 *
 * @param list<TrashLedgerEntry> $rows
 * @param array<int, string> $changeVerbs
 * @param array<int, true> $splitRows The files a split took apart, by media file id.
 * @param array<int, BackupCopyAction> $copyActions By copy id.
 * @param array<string, true> $offlineRows The keys of rows whose trash folder is not reachable.
 * @param array<string, true> $presentRows The keys of rows whose copy answered as a file.
 * @param array<string, true> $unrecordedRows The keys of rows missing with no recorded volume.
 * @param int $total
 * @param int $ledgerTotal
 * @param int $page
 * @param int $perPage
 * @param int $totalPages
 * @param int $retentionDays
 * @param bool $filtered
 * @var DateFormatter $dateFormatter
 * @var ByteFormatter $byteFormatter
 * @var \App\Core\Files\WritePolicy|null $writePolicy ViewRenderer global. A restore writes
 *      the file back into its library, so the row asks it about the original path, exactly
 *      as {@see \App\Library\Restore\FileRestoreService} does on the way in.
 */

// $showPath, because the original directory is a media path and is rendered in the form
// the user chose to read paths in. No view formats a path itself.
require __DIR__ . '/_path-display.php';
/** @var callable(string): string $showPath */

/** @var list<TrashLedgerEntry> $rows */
$rows = $rows ?? [];
$changeVerbs = is_array($changeVerbs ?? null) ? $changeVerbs : [];
$splitRows = is_array($splitRows ?? null) ? $splitRows : [];
$copyActions = is_array($copyActions ?? null) ? $copyActions : [];
$offlineRows = is_array($offlineRows ?? null) ? $offlineRows : [];
$presentRows = is_array($presentRows ?? null) ? $presentRows : [];
$unrecordedRows = is_array($unrecordedRows ?? null) ? $unrecordedRows : [];
$total = Cast::toInt($total ?? 0);
$ledgerTotal = Cast::toInt($ledgerTotal ?? 0);
$page = Cast::toInt($page ?? 1);
$perPage = Cast::toInt($perPage ?? SettingsRegistry::TRASH_DEFAULT_PER_PAGE);
$totalPages = Cast::toInt($totalPages ?? 1);
$retentionDays = Cast::toInt($retentionDays ?? 0);
$filtered = (bool) ($filtered ?? false);
$sort = Cast::toString($sort ?? 'trashed');
$direction = Cast::toString($direction ?? 'desc');
$sortManual = (bool) ($sortManual ?? false);
// Trashed holds a row's status, so it is always shown.
$columnLabels = ['checkboxes' => 'Checkboxes', 'extension' => 'Ext', 'size' => 'Size', 'why' => 'Why'];
$columnDefaults = ['size', 'why'];
$sortColumns = ['file' => 'File', 'extension' => 'Ext', 'size' => 'Size', 'trashed' => 'Trashed', 'why' => 'Why'];
$columnMenu = [
    'options' => array_map(static fn(string $key, string $label): array => ['value' => $key, 'label' => $label], array_keys($columnLabels), array_values($columnLabels)),
    'value' => $columnDefaults,
    'multiSelect' => true,
    'icon' => Icon::BuilderColumns->classes(),
    'ariaLabel' => 'Visible trash columns',
    'className' => 'combobox--sm combobox--icon-menu',
];
$taskLabels = array_column(is_array($taskOptions ?? null) ? $taskOptions : [], 'label', 'value');

/** @var DateFormatter|null $dateFormatter */
$dateFormatter = isset($dateFormatter) && $dateFormatter instanceof DateFormatter ? $dateFormatter : null;
/** @var ByteFormatter|null $byteFormatter */
$byteFormatter = isset($byteFormatter) && $byteFormatter instanceof ByteFormatter ? $byteFormatter : null;

$removalLabels = [
    TrashRemovalReason::EXPIRED  => ['state' => 'Expired', 'detail' => 'Retention cleanup'],
    TrashRemovalReason::EMPTIED  => ['state' => 'Deleted', 'detail' => 'Emptied from settings'],
    TrashRemovalReason::RESTORED => ['state' => 'Restored', 'detail' => 'Put back in the library'],
    TrashRemovalReason::MISSING  => ['state' => 'Missing', 'detail' => 'Removed outside Tabularr'],
    TrashRemovalReason::FORGOTTEN => ['state' => 'Forgotten', 'detail' => 'Forgotten while its trash folder was not reachable'],
];
?>
<?php if ($rows === []): ?>
    <?php
    // "There is nothing in the trash" and "nothing matched what you asked for" are
    // different answers, and confusing them tells someone their file is gone when it is
    // one filter away. The retention wording comes with it because "the trash is empty"
    // and "kept forever" together answer whether the next deletion is still here tomorrow.
    $retentionSentence = $retentionDays > 0
        ? 'Trashed files are kept ' . CountFormatter::withNoun($retentionDays, 'day', 'days') . '.'
        : 'Trashed files are kept until you delete them.';
    ?>
    <p class="data-table-caption"><?= $filtered && $ledgerTotal > 0
        ? 'No trashed files match these filters.'
        : OptionName::marked('Nothing is in the trash. ' . $retentionSentence) ?></p>
<?php else: ?>
    <div class="trash-ledger-scroll data-table-stack data-table-stack--wide" data-table-scroll>
    <table class="data-table data-table--share data-table--lg data-table--inset data-table--stack data-table--sticky">
        <thead>
            <tr>
                <th class="data-table__fit data-table__select data-table__stack-head" data-trash-column="checkboxes" hidden>
                    <input type="checkbox" class="row-select-cb-master" data-trash-select-all aria-label="Select all files on this page">
                </th>
                <?php foreach ($sortColumns as $column => $label): ?>
                    <?= DataTable::sortHead(
                        $label,
                        $sort === $column ? ($direction === 'asc' ? 'asc' : 'desc') : null,
                        $sortManual,
                        'data-table__stack-head' . match ($column) {
                            'file' => '',
                            'size' => ' data-table__num',
                            default => ' data-table__fit',
                        },
                        ['data-trash-sort' => $column],
                        in_array($column, ['file', 'trashed'], true) ? [] : ['data-trash-column' => $column] + ($column === 'extension' ? ['hidden' => true] : []),
                    ) ?>
                <?php endforeach; ?>
                <th class="data-table__actions data-table__stack-head">
                    <div class="trash-column-controls"><div id="trash-columns" data-tooltip="Columns" data-combo="<?= ViewEscape::jsonAttribute($columnMenu) ?>"></div></div>
                </th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($rows as $entry): ?>
                <?php
                $isCopy = $entry->isBackupCopy();
                $displayName = TrashDirectoryNames::withoutSuffix($entry->filename);
                $rowKey = $entry->key();
                $directory = $entry->filePath !== '' ? dirname($entry->filePath) : '';
                $directoryLabel = $directory !== '' ? $showPath($directory) : '';
                $sizeLabel = match (true) {
                    $entry->fileSize === null => 'Unknown',
                    $byteFormatter !== null => $byteFormatter->format($entry->fileSize),
                    default => (string) $entry->fileSize,
                };
                $trashedWhen = $entry->deletedAt ?? '';
                $trashedHtml = $dateFormatter !== null && $trashedWhen !== ''
                    ? $dateFormatter->eventHtml($trashedWhen)
                    : '<span class="data-table__none">&mdash;</span>';
                // A restored row is live again, so the restore cleared the two columns this
                // cell and the next are drawn from. It gets its own word rather than the
                // vocabulary's "Removed" fallback, which would label a file sitting on disk
                // as gone.
                $why = match (true) {
                    $isCopy => TrashCopyRoleVocabulary::of($entry->role),
                    $entry->isLiveAgain() => ['key' => 'live', 'label' => 'Put back', 'icon' => Icon::RestoreVersion->classes(), 'explanation' => 'This file was restored from the trash and is live again, so Tabularr no longer records when it was trashed.'],
                    default => DeleteReasonVocabulary::of(
                        $entry->deletedReason,
                        is_string($changeVerbs[$entry->mediaFileId] ?? null) ? $changeVerbs[$entry->mediaFileId] : null,
                    ),
                };

                // A removed row's copy is gone by definition, so it was not asked about.
                $folderOffline = $entry->isInTrash() && isset($offlineRows[$rowKey]);
                $copyOnDisk = $entry->isInTrash() && !$folderOffline && isset($presentRows[$rowKey]);

                // What Restore does here. Only the wording, the request and the reason differ
                // between the kinds, so one button below draws them all.
                $restoreRefusalText = '';
                $restoreLabel = 'Restore This File';
                $restoreOk = 'Restore';
                // A split's original has its parts in place of a version that replaced it.
                $restoreDetail = !$isCopy && isset($splitRows[$entry->mediaFileId])
                    ? RestoreDetail::SPLIT_ORIGINAL
                    : 'This file goes back to its old path. The version that replaced it, and any other file at that path, move to the trash. Your media managers and media servers are told.';
                $restoreDone = '';
                if ($isCopy) {
                    $action = $copyActions[$entry->rowId] ?? null;
                    $restoreLabel = 'Restore This Copy';
                    $restoreRefusalText = $action instanceof BackupCopyAction ? $action->refusal : 'This copy is no longer recorded.';
                    if ($action instanceof BackupCopyAction && $action->kind !== BackupCopyActionKind::RestoreVersion) {
                        $restoreDetail = 'This copy moves to ' . $showPath($action->path) . ', and a file already there moves to the trash first.';
                    }
                    if ($action instanceof BackupCopyAction && $action->kind === BackupCopyActionKind::ReturnToStaged) {
                        $restoreLabel = 'Return to Staged Files';
                        $restoreOk = 'Return';
                        $restoreDetail = 'Every file of this output goes back to Staged Files for review. The live file stays as it is until you accept the output.';
                        $restoreDone = 'Returned to Staged Files.';
                    }
                } elseif ($entry->purged) {
                    $restoreRefusalText = 'Tabularr no longer tracks this file, because its library data was purged, so it has no version to restore to.';
                } elseif (($writePolicy ?? null) instanceof WritePolicy) {
                    $restoreVerdict = $writePolicy->verdictFor($entry->filePath);
                    $restoreRefusalText = $restoreVerdict->isRefused() ? $restoreVerdict->message : '';
                }
                ?>
                <tr id="trash-row-<?= ViewEscape::escape($rowKey) ?>" data-trash-row="<?= ViewEscape::escape($rowKey) ?>"<?= $copyOnDisk ? '' : ' class="trash-row--gone"' ?><?= RowMenu::row('trashed-file', $displayName) ?><?= RowMenu::paths([['path' => $entry->filePath, 'folder' => false]]) ?>>
                    <?php // A file that left the trash keeps a disabled box, so the column
                          // reads as one column. The reason sits on the cell, because Chrome
                          // drops the hover of a disabled control.?>
                    <td class="data-table__fit data-table__select" data-trash-column="checkboxes" hidden<?= $entry->isInTrash() ? '' : ' data-tooltip="This file is no longer in the trash"' ?>>
                        <?php if ($entry->isInTrash()): ?>
                            <input type="checkbox" class="row-select-cb" data-trash-select="<?= ViewEscape::escape($rowKey) ?>" aria-label="Select <?= ViewEscape::escape($displayName) ?>">
                        <?php else: ?>
                            <input type="checkbox" class="row-select-cb" disabled aria-label="<?= ViewEscape::escape($displayName) ?> is no longer in the trash">
                        <?php endif; ?>
                    </td>
                    <td class="data-table__fill data-table__main trash-file">
                        <span class="trash-file-name"<?= ValueTitle::attribute($entry->filePath !== '' ? $showPath($entry->filePath) : $entry->filename) ?>><?= MiddleCut::html($displayName) ?></span>
                        <?php if ($isCopy): ?>
                            <span class="trash-file-dir"<?= ValueTitle::attribute($showPath($entry->filePath)) ?> dir="ltr"><?= MiddleCut::html(basename($entry->filePath), $entry->role === TrashCopyRole::TRASHED_WITH ? 'Trashed with ' : 'Copy of ') ?></span>
                        <?php elseif ($directoryLabel !== ''): ?>
                            <span class="trash-file-dir"<?= ValueTitle::attribute($directoryLabel) ?> dir="ltr"><?= ViewEscape::shownPath($directoryLabel) ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="data-table__fit" data-trash-column="extension" data-label="Ext" hidden><?= ViewEscape::escape(strtolower(FileExtension::of($entry->filename))) ?></td>
                    <td class="data-table__num" data-trash-column="size" data-label="Size"><?= ViewEscape::escape($sizeLabel) ?></td>
                    <td class="data-table__fit data-table__muted" data-label="Trashed">
                        <span class="data-table__line"><?= $trashedHtml ?></span>
                        <?php if (!$copyOnDisk): ?>
                        <span class="trash-status">
                        <?php if ($folderOffline && isset($unrecordedRows[$rowKey])): ?>
                            <span class="trash-state">Copy not found</span>
                            <?= HelpIcon::popover(
                                'Copy not found',
                                'The copy is not where Tabularr put it, and no record says which drive it went to, '
                                . 'so another drive may answer in its place. Reconnect its drive. If the drive is '
                                . 'gone for good, Delete offers to forget the copy.',
                            ) ?>
                        <?php elseif ($folderOffline): ?>
                            <span class="trash-state">Folder not reachable</span>
                            <?= HelpIcon::popover(
                                'Trash folder not reachable',
                                'The trash folder that holds this copy does not answer, so the copy may still be '
                                . 'there. Reconnect its drive or share. If the drive is gone for good, Delete offers '
                                . 'to forget the copy.',
                            ) ?>
                        <?php elseif ($entry->isInTrash()): ?>
                            <span class="trash-state">Copy missing</span>
                            <?php /* Two sentences, so it pins open. The reader of this verdict is
                                     looking for a file that is not where the ledger says, and a
                                     hover is not where that is explained. */ ?>
                            <?= HelpIcon::popover(
                                'Missing from the trash',
                                'The ledger still points at a copy in the trash, but the file is '
                                . 'not there. Something outside Tabularr removed it.',
                            ) ?>
                        <?php elseif (!$entry->isInTrash()): ?>
                            <?php
                            $removal = $removalLabels[Cast::toString($entry->removedReason)]
                                ?? ['state' => 'Removed', 'detail' => ''];
                            $removedHtml = $entry->hasRealRemovalDate() && $dateFormatter !== null
                                ? $dateFormatter->eventHtml(Cast::toString($entry->removedAt))
                                : '';
                            ?>
                            <span class="trash-removal">
                                <?= Badge::html($removal['state'], BadgeTone::Muted, attributes: ['data-tooltip' => $removal['detail']]) ?>
                                <?php if ($removedHtml !== ''): ?>
                                    <span class="trash-state-detail"><?= $removedHtml ?></span>
                                <?php endif; ?>
                            </span>
                        <?php endif; ?>
                        </span>
                        <?php endif; ?>
                    </td>
                    <td class="data-table__fit" data-trash-column="why" data-label="Why">
                        <?= Badge::open(attributes: ['data-tooltip' => $why['explanation']]) ?>
                            <i class="<?= ViewEscape::escape($why['icon']) ?>" aria-hidden="true"></i>
                            <?= ViewEscape::escape($why['label']) ?>
                        <?= Badge::close() ?>
                        <?php if ($entry->changeTaskKey !== ''): ?>
                            <span class="data-table__line data-table__muted trash-task"><?= ViewEscape::escape(Cast::toString($taskLabels[$entry->changeTaskKey] ?? 'Removed task')) ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="data-table__actions">
                        <?php if ($copyOnDisk): ?>
                            <?php
                            // Same dispatch the file-history timeline uses: only offer a
                            // preview the modal can open, and draw the glyph that matches how
                            // it will open it. A purged file has no row for the version route
                            // to read.
                            $extension = strtolower(FileExtension::of($entry->filename));
                            $previewable = PreviewableMedia::isPreviewable($extension) && ($isCopy || !$entry->purged);
                            $playable = PreviewableMedia::isPlayable($extension);
                            ?>
                            <?php if ($previewable): ?>
                                <?php // By row id, so the stream resolves through the recorded
                                      // trash path and does not depend on the current trash_dir.?>
                                <button type="button" class="btn btn--sm btn--ghost btn--icon" data-row-action="preview"
                                        data-row-label="<?= $playable ? 'Play Copy' : 'Preview Copy' ?>"
                                        data-tooltip="<?= $playable ? 'Play' : 'Preview' ?> the copy kept in trash"
                                        aria-label="<?= $playable ? 'Play' : 'Preview' ?> the copy kept in trash"
                                        <?php if ($isCopy): ?>
                                        data-action="preview.open-trash"
                                        data-copy-id="<?= (int) $entry->rowId ?>"
                                        <?php else: ?>
                                        data-action="preview.open-trashed-version"
                                        data-file-id="<?= (int) $entry->mediaFileId ?>"
                                        <?php endif; ?>
                                        data-ext="<?= ViewEscape::escape($extension) ?>"
                                        data-label="<?= ViewEscape::escape($displayName) ?>">
                                    <i class="<?= Icon::previewControl($playable)->classes() ?>" aria-hidden="true"></i>
                                </button>
                            <?php endif; ?>
                            <?php // The endpoint queues the job. The global hx-confirm
                                  // interceptor renders the data-confirm-* dialog, and
                                  // app/settings-trash reads the answer and follows the job
                                  // through the `data-trash-restore` hook.?>
                            <?php // aria-disabled rather than `disabled`, as the file-history
                                  // timeline does it: Chrome drops pointer events on a disabled
                                  // control, and with them the title that carries the reason.
                                  // No hx-post, so pressing it does nothing.?>
                            <button type="button" class="btn btn--sm btn--ghost btn--icon" data-trash-restore
                                    data-row-action="restore" data-row-label="<?= ViewEscape::escape($restoreLabel) ?>"
                                    <?= $restoreRefusalText !== '' ? 'aria-disabled="true"' : '' ?>
                                    data-tooltip="<?= ViewEscape::escape($restoreRefusalText !== '' ? $restoreRefusalText : $restoreLabel) ?>"
                                    aria-label="<?= ViewEscape::escape($restoreLabel) ?>: <?= ViewEscape::escape($displayName) ?>"
                                    <?php if ($restoreRefusalText === ''): ?>
                                    <?php if ($isCopy): ?>
                                    hx-post="/ui/trash-copies/<?= (int) $entry->rowId ?>/restore"
                                    <?php else: ?>
                                    hx-post="/ui/files/<?= (int) $entry->mediaFileId ?>/restore"
                                    <?php endif; ?>
                                    hx-swap="none"
                                    hx-confirm="<?= ViewEscape::escape($restoreOk) ?> <?= ViewEscape::escape($displayName) ?>?"
                                    data-confirm-title="<?= ViewEscape::escape($restoreLabel) ?>"
                                    data-confirm-variant="warning"
                                    data-confirm-ok="<?= ViewEscape::escape($restoreOk) ?>"
                                    data-confirm-detail="<?= ViewEscape::escape($restoreDetail) ?>"
                                    <?php if ($restoreDone !== ''): ?>data-trash-restore-done="<?= ViewEscape::escape($restoreDone) ?>"<?php endif; ?>
                                    <?php endif; ?>>
                                <i class="<?= Icon::RestoreVersion->classes() ?>" aria-hidden="true"></i>
                            </button>
                        <?php endif; ?>
                        <?php if ($entry->isInTrash()): ?>
                            <button type="button" class="btn btn--sm btn--ghost btn--icon" data-row-action="delete"
                                    data-tooltip="Delete This Copy"
                                    aria-label="Delete <?= ViewEscape::escape($displayName) ?>"
                                    data-trash-delete="<?= ViewEscape::escape($rowKey) ?>"
                                    data-trash-delete-name="<?= ViewEscape::escape($displayName) ?>">
                                <i class="<?= Icon::DeleteItem->classes() ?>" aria-hidden="true"></i>
                            </button>
                        <?php endif; ?>
                        <?php // The log outlives the copy, and a row whose file is gone is where
                              // it matters most: the log is the only remaining account of what
                              // took it.?>
                        <?php require __DIR__ . '/trash-log-button.php'; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php
    $rangeStart = (($page - 1) * $perPage) + 1;
    $rangeEnd = min($page * $perPage, $total);
    $pageSizeOptions = [];
    foreach (SettingsRegistry::SETTINGS_TABLE_PAGE_SIZES as $size) {
        $pageSizeOptions[] = ['value' => (string) $size, 'label' => (string) $size];
    }
    $pagination = [
        'id' => 'trash-pagination',
        'ariaLabel' => 'Trash pages',
        'page' => $page,
        'perPage' => $perPage,
        'total' => $total,
        'totalPages' => $totalPages,
        'rangeStart' => $rangeStart,
        'rangeEnd' => $rangeEnd,
        'itemSingular' => 'file',
        'itemPlural' => 'files',
        'pageSizeOptions' => $pageSizeOptions,
        'pageSizeName' => 'per_page',
        'pageSizeComboId' => 'trash-page-size',
        'pageSizeAttributes' => [
            'hx-get' => '/settings/trash/table',
            'hx-target' => '#trash-table',
            'hx-include' => '#trash-filters',
            'hx-trigger' => 'change',
            'hx-vals' => '{"page":"1"}',
        ],
        'pageAttributes' => [
            'hx-get' => '/settings/trash/table?page={page}',
            'hx-target' => '#trash-table',
            'hx-include' => '#trash-filters',
        ],
    ];
    require __DIR__ . '/pagination.php';
    ?>
<?php endif; ?>
