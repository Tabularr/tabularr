<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Files\FileExtension;
use App\Core\Files\FileTypeService;
use App\Core\Files\WritePolicy;
use App\Core\Files\WriteRefusal;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\VisibleText;
use App\Library\Paths\TitlePathResolver;
use App\MediaTable\Presets\AdditionalFiles;
use App\Web\Config\Icon;
use App\Web\Http\Request;
use App\Web\Models\TitleCard;
use App\Web\Repositories\RunRemovedFileCounts;
use App\Web\Services\StyleEvaluator;

/**
 * Turns a table payload into the media grid's rows: what each row needs besides its cells,
 * and the cells as the HTML the grid draws, for the flat, folder and tree views.
 *
 * A file row's cells come from {@see MediaRowPresenter}, which stays their one authority.
 */
class MediaGridRows
{
    /** Starts the row id of a folder whose path is not UTF-8. A path in the app is absolute, so none starts so. */
    private const string ENCODED_ID = 'bytes:';

    /**
     * The class around a folder row's cell that a style marks. The table's CSS draws the cell in
     * the row's full text color, so the style's own colors stay at full strength, while the cells no
     * style marks take the dim or accent look Folder Row Style gives the folder.
     */
    public const string STYLED_FOLDER_VALUE = 'folder-value-styled';

    public function __construct(
        private readonly MediaRowPresenterFactory $presenterFactory,
        private readonly WritePolicy $writePolicy,
        private readonly TitlePathResolver $titlePathResolver,
        private readonly PathDisplay $pathDisplay,
        private readonly RunRemovedFileCounts $removedCounts,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The rows of one fetched block, in table order, with a folder row before each folder's
     * files in the folder view.
     *
     * @param array<string, mixed>  $payload    What `MediaTableService::fetchRows()` returns.
     * @param array<string, string> $fileIconMap
     * @param list<string>          $libraryPaths
     * @return list<array{id: int|string, kind: string, attrs: array<string, mixed>, cells: list<string>}>
     */
    public function rows(
        array $payload,
        array $fileIconMap,
        ?DateFormatter $dateFormatter,
        array $libraryPaths,
    ): array {
        $state = is_array($payload['state'] ?? null) ? $payload['state'] : [];
        $meta = is_array($payload['meta'] ?? null) ? $payload['meta'] : [];
        $view = self::shownView($state);
        $columns = $this->columns($payload);
        $renderCell = $this->cellRenderer($payload, $fileIconMap, $dateFormatter, Cast::toString($state['q'] ?? ''));
        $additionalFiles = ($meta['filter_narrows'] ?? false) === true
            ? AdditionalFiles::fromRequestValue(Cast::toString($state['additional_files'] ?? ''))
            : AdditionalFiles::MatchingFiles;

        /** @var list<array<string, mixed>> $rows */
        $rows = is_array($payload['rows'] ?? null) ? array_values($payload['rows']) : [];

        // The virtual folder view delivers its folder rows as markers at their place. A paged
        // folder view has none, and a folder row goes in wherever the folder changes.
        $explicitFolders = $view === 'folder' && Cast::toString($meta['mode'] ?? 'paged') === 'virtual';
        $groupFileCounts = [];
        $groupMatchCounts = [];
        if ($view === 'folder' && !$explicitFolders) {
            foreach ($rows as $row) {
                $group = Cast::toString($row['group_label'] ?? '');
                $groupFileCounts[$group] = ($groupFileCounts[$group] ?? 0) + 1;
                $groupMatchCounts[$group] = ($groupMatchCounts[$group] ?? 0) + (($row['filter_match'] ?? null) === true ? 1 : 0);
            }
        }

        $removed = $this->removedCounts($rows, $meta, $state, $view);

        $out = [];
        $lastGroup = null;
        foreach ($rows as $row) {
            if (($row['card'] ?? null) instanceof TitleCard) {
                $out[] = $this->titleRow($row['card'], Cast::toString($row['poster'] ?? ''), ($row['poster_held'] ?? false) === true, $removed['titles'][$row['card']->id] ?? null);
                continue;
            }
            if (($row['__row_type'] ?? '') === 'folder') {
                $label = Cast::toString($row['group_label'] ?? '');
                $out[] = $this->folderRow(
                    $label,
                    Cast::toInt($row['file_count'] ?? 0),
                    isset($row['match_count']) ? Cast::toInt($row['match_count']) : null,
                    $libraryPaths,
                    $removed['folders'] === null ? null : $removed['folders'][$label] ?? 0,
                );
                continue;
            }
            $group = Cast::toString($row['group_label'] ?? '');
            if (!$explicitFolders && $view === 'folder' && $group !== $lastGroup) {
                $out[] = $this->folderRow(
                    $group,
                    $groupFileCounts[$group] ?? 0,
                    $additionalFiles !== AdditionalFiles::MatchingFiles ? ($groupMatchCounts[$group] ?? 0) : null,
                    $libraryPaths,
                    $removed['folders'] === null ? null : $removed['folders'][$group] ?? 0,
                );
                $lastGroup = $group;
            }
            $fileRow = $this->fileRow($row, $view, $columns, $renderCell, $additionalFiles);
            if ($fileRow !== null) {
                $out[] = $fileRow;
            }
        }

        return array_map(self::sendable(...), $out);
    }

    /**
     * The file rows of one fetched payload as text, a line a file in table order and a tab
     * between its cells in visible column order, each cell read by {@see GridCellText}. A
     * folder row gives no line.
     *
     * @param array<string, mixed>  $payload What `MediaTableService::fetchRows()` returns.
     * @param array<string, string> $fileIconMap
     * @return list<string>
     */
    public function textLines(array $payload, array $fileIconMap, ?DateFormatter $dateFormatter): array
    {
        return array_map(
            static fn(array $cells): string => implode("\t", $cells),
            $this->textCells($payload, $fileIconMap, $dateFormatter),
        );
    }

    /**
     * The file rows of one fetched payload as text cells, a list a file in table order and a
     * cell a visible column in column order, each read by {@see GridCellText}. A folder row
     * gives no list.
     *
     * @param array<string, mixed>  $payload What `MediaTableService::fetchRows()` returns.
     * @param array<string, string> $fileIconMap
     * @return list<list<string>>
     */
    public function textCells(array $payload, array $fileIconMap, ?DateFormatter $dateFormatter): array
    {
        $state = is_array($payload['state'] ?? null) ? $payload['state'] : [];
        $columns = $this->columns($payload);
        $renderCell = $this->cellRenderer($payload, $fileIconMap, $dateFormatter, Cast::toString($state['q'] ?? ''));

        $rows = [];
        foreach (is_array($payload['rows'] ?? null) ? $payload['rows'] : [] as $row) {
            if (!is_array($row) || ($row['__row_type'] ?? '') === 'folder' || !isset($row['id'])) {
                continue;
            }
            /** @var array<string, mixed> $row */
            $cells = [];
            foreach ($columns['keys'] as $key) {
                $html = Cast::toString($renderCell($key, $row, $columns['metadata'], $columns['configs']));
                $cells[] = GridCellText::fromHtml(VisibleText::validUtf8($html));
            }
            $rows[] = $cells;
        }

        return $rows;
    }

    /**
     * The tree view's rows of one listing, the root's or one folder's children, in the order
     * the listing gives them: folders, files, then a message when there is one. A folder
     * pre-expanded on the server says so, and its children follow it.
     *
     * @param list<array<string, mixed>> $treeRows What `MediaTreeService` or the children listing returns.
     * @param array<string, mixed>       $payload  The column context `columns()` reads, and the style evaluator.
     * @param array<string, string>      $fileIconMap
     * @param list<string>               $libraryPaths
     * @return list<array{id: int|string, kind: string, attrs: array<string, mixed>, cells: list<string>}>
     */
    public function treeRows(
        array $treeRows,
        array $payload,
        array $fileIconMap,
        ?DateFormatter $dateFormatter,
        array $libraryPaths,
        AdditionalFiles $additionalFiles,
    ): array {
        $columns = $this->columns($payload);
        $renderCell = $this->cellRenderer($payload, $fileIconMap, $dateFormatter, '');
        $out = [];
        foreach ($treeRows as $treeRow) {
            $type = Cast::toString($treeRow['type'] ?? 'file');
            $depth = Cast::toInt($treeRow['depth'] ?? 1);
            $parentPath = Cast::toString($treeRow['parent_path'] ?? '');
            if ($type === 'folder') {
                $out[] = $this->treeFolderRow($treeRow, $depth, $parentPath, $libraryPaths);
                continue;
            }
            if ($type === 'filter-empty' || $type === 'truncated') {
                $out[] = $this->treeMessageRow($type, $depth, $parentPath, Cast::toString($treeRow['message'] ?? ''));
                continue;
            }
            $fileRow = $this->fileRow($treeRow, 'tree', $columns, $renderCell, $additionalFiles);
            if ($fileRow === null) {
                continue;
            }
            $placeholder = !empty($treeRow['is_placeholder']);
            // A placeholder from the disk listing has no file id yet, so its path names it.
            $out[] = [
                'id' => $placeholder ? 'placeholder:' . Cast::toString($treeRow['file_path'] ?? '') : $fileRow['id'],
                'kind' => 'file',
                'attrs' => array_merge($fileRow['attrs'], [
                    'parent_path' => $parentPath,
                    'depth' => $depth,
                    'placeholder' => $placeholder,
                    'detail_url' => $placeholder ? '' : $fileRow['attrs']['detail_url'],
                ]),
                'cells' => $fileRow['cells'],
            ];
        }

        return array_map(self::sendable(...), $out);
    }

    /**
     * One file row of a single-row payload, for a live update, or null when it has no id.
     *
     * @param array<string, mixed>  $payload What `MediaTableService::fetchSingleRow()` returns.
     * @param array<string, string> $fileIconMap
     * @return array{id: int|string, kind: string, attrs: array<string, mixed>, cells: list<string>}|null
     */
    public function singleRow(
        array $payload,
        string $view,
        array $fileIconMap,
        ?DateFormatter $dateFormatter,
        string $searchQuery,
        AdditionalFiles $additionalFiles,
    ): ?array {
        $row = $payload['row'] ?? null;
        if (!is_array($row) || empty($row['id'])) {
            return null;
        }
        /** @var array<string, mixed> $row */
        $renderCell = $this->cellRenderer($payload, $fileIconMap, $dateFormatter, $searchQuery);

        $fileRow = $this->fileRow($row, self::shownView(['view' => $view]), $this->columns($payload), $renderCell, $additionalFiles);

        return $fileRow === null ? null : self::sendable($fileRow);
    }

    /**
     * The row as text JSON can hold. A path that is not UTF-8 is blank, because the grid sends
     * its paths back and the cleaned one names another file, and all other text is cleaned.
     *
     * Such a folder's row id, and its children's `parent_path`, is its path as a URL encodes it.
     * The tree sends the id back to list the folder, and {@see listedPath()} reads it. Nothing
     * else does, so a folder action that posts it is refused as outside every library.
     *
     * @template T of array
     * @param T $row
     * @return T
     */
    private static function sendable(array $row): array
    {
        array_walk_recursive($row, static function (mixed &$value, int|string $key): void {
            if (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
                $value = match ($key) {
                    'path', 'file_path' => '',
                    'id', 'parent_path' => self::ENCODED_ID . rawurlencode($value),
                    default => VisibleText::validUtf8($value),
                };
            }
        });

        return $row;
    }

    /**
     * The path of the folder a tree row's id names, which is the id but for a path that is not
     * UTF-8, or an empty text when the decoded path of such an id holds a NUL byte, whose refusal
     * is logged as {@see Request::decodedOnceMore()} says.
     */
    public static function listedPath(string $id): string
    {
        return str_starts_with($id, self::ENCODED_ID)
            ? Request::decodedOnceMore(substr($id, strlen(self::ENCODED_ID)), 'The decoded folder a tree row names')
            : $id;
    }

    /**
     * The visible column keys with their metadata and configuration, keyed for the presenter.
     *
     * @param array<string, mixed> $payload
     * @return array{keys: list<string>, metadata: array<string, array<string, mixed>>, configs: array<string, array<string, mixed>>}
     */
    public function columns(array $payload): array
    {
        $metadata = [];
        foreach (is_array($payload['column_metadata'] ?? null) ? $payload['column_metadata'] : [] as $column) {
            $key = is_array($column) ? Cast::toString($column['key'] ?? '') : '';
            if ($key !== '') {
                $metadata[$key] = $column;
            }
        }
        $configs = [];
        foreach (is_array($payload['visible_column_configs'] ?? null) ? $payload['visible_column_configs'] : [] as $config) {
            $key = is_array($config) ? Cast::toString($config['key'] ?? '') : '';
            if ($key !== '' && !isset($configs[$key])) {
                $configs[$key] = $config;
            }
        }
        $keys = [];
        foreach (is_array($payload['visible_column_keys'] ?? null) ? $payload['visible_column_keys'] : [] as $key) {
            $keys[] = Cast::toString($key);
        }

        /** @var array<string, array<string, mixed>> $metadata */
        /** @var array<string, array<string, mixed>> $configs */
        return ['keys' => $keys, 'metadata' => $metadata, 'configs' => $configs];
    }

    /**
     * @param array<string, mixed>  $payload
     * @param array<string, string> $fileIconMap
     * @return \Closure(string, array<string, mixed>, array<string, array<string, mixed>>, array<string, array<string, mixed>>): string
     */
    private function cellRenderer(array $payload, array $fileIconMap, ?DateFormatter $dateFormatter, string $searchQuery): \Closure
    {
        $styleEvaluator = ($payload['style_evaluator'] ?? null) instanceof StyleEvaluator ? $payload['style_evaluator'] : null;

        return $this->presenterFactory
            ->create($fileIconMap, $dateFormatter, $styleEvaluator, $searchQuery)
            ->renderCellFromMetadata(...);
    }

    /**
     * @param array<string, mixed> $row
     * @param array{keys: list<string>, metadata: array<string, array<string, mixed>>, configs: array<string, array<string, mixed>>} $columns
     * @param \Closure(string, array<string, mixed>, array<string, array<string, mixed>>, array<string, array<string, mixed>>): string $renderCell
     * @return array{id: int, kind: string, attrs: array<string, mixed>, cells: list<string>}|null
     */
    private function fileRow(array $row, string $view, array $columns, \Closure $renderCell, AdditionalFiles $additionalFiles): ?array
    {
        if (!isset($row['id'])) {
            return null;
        }
        $rowId = Cast::toInt($row['id']);
        $filePath = Cast::toString($row['file_path'] ?? '');
        $filename = Cast::toString($row['filename'] ?? basename($filePath));
        $extension = Cast::toString($row['file_extension'] ?? FileExtension::of($filename));
        $exists = (bool) ($row['exists'] ?? true);
        $stale = $exists && (bool) ($row['stale'] ?? false);
        $refusal = $filePath !== '' ? $this->writePolicy->verdictFor($filePath)->refusal : null;
        $filterMatch = is_bool($row['filter_match'] ?? null) ? $row['filter_match'] : null;
        $taskResult = is_array($row['__task_result'] ?? null) ? $row['__task_result'] : [];

        $laneStates = [];
        if (!$exists) {
            $laneStates[] = RowLaneState::Missing;
        } elseif ($stale) {
            $laneStates[] = RowLaneState::Stale;
        }
        if ($filterMatch === true && $additionalFiles !== AdditionalFiles::MatchingFiles) {
            $laneStates[] = RowLaneState::Match;
        }
        $laneText = implode("\n", array_filter(
            [RowLaneState::hoverText($laneStates), RowLaneState::nonMatchText($filterMatch, $additionalFiles) ?? ''],
            static fn(string $line): bool => $line !== '',
        ));

        $cells = [];
        foreach ($columns['keys'] as $key) {
            $cells[] = Cast::toString($renderCell($key, $row, $columns['metadata'], $columns['configs']));
        }

        return [
            'id' => $rowId,
            'kind' => 'file',
            'attrs' => [
                'title_id' => Cast::toInt($row['media_title_id'] ?? 0),
                'file_path' => $filePath,
                'parent_path' => $view === 'folder' ? Cast::toString($row['group_label'] ?? '') : '',
                'filename' => $filename,
                'file_category' => FileTypeService::getCategory($extension),
                'detail_url' => '/media/' . $rowId . '/detail',
                'missing' => !$exists,
                'stale' => $stale,
                'read_only' => $refusal === WriteRefusal::LibraryReadOnly || $refusal === WriteRefusal::LibraryNotWritable,
                'not_writable' => $refusal === WriteRefusal::LibraryNotWritable,
                'filter_match' => $filterMatch,
                'removed' => ($taskResult['removed'] ?? false) === true,
                'lane_text' => $laneText,
                // What the last scan recorded of the file, so the grid asks the disk again once
                // a scan changes it rather than keeping an answer about the old record.
                'disk_record' => Cast::toString($row['file_size'] ?? '') . ':' . Cast::toString($row['file_mtime'] ?? ''),
            ],
            'cells' => $cells,
        ];
    }

    /**
     * A folder row. Its one cell is what the folder cell holds: the expand button, the name and
     * the badges.
     *
     * @param list<string> $libraryPaths
     * @return array{id: string, kind: string, attrs: array<string, mixed>, cells: list<string>}
     */
    private function folderRow(string $group, int $fileCount, ?int $matchCount, array $libraryPaths, ?int $removedCount = null): array
    {
        $name = $group !== '' ? $group : 'Unknown';
        // A folder reads as on disk until Check Files on Disk asks, which it does once scrolling
        // rests. A row with no folder has no directory to find.
        $exists = $group !== '' && $group !== 'Unknown';
        $refusal = $group !== '' ? $this->writePolicy->verdictFor($group)->refusal : null;

        // The folder cell as the folder row's partial writes it: the expand button with its
        // chevron and folder icons, the name, then the badges.
        $label = self::expandButton($this->pathDisplay->display($name), hardDrive: false)
            . '<span class="folder-name folder-name--fullpath">'
            . FolderBreadcrumb::html($name, $libraryPaths, $this->pathDisplay) . '</span>';
        // What follows the name, which a long name makes room for.
        $badges = $exists ? '' : self::folderMissingBadgeHtml();
        if ($matchCount === null) {
            $badges .= Badge::html(
                CountFormatter::withNoun($fileCount, 'file', 'files'),
                BadgeTone::Muted,
                small: true,
                extra: 'folder-file-count',
            );
        } else {
            $badges .= Badge::open(
                BadgeTone::Muted,
                small: true,
                attributes: [
                    'data-tooltip' => CountFormatter::format($matchCount) . ' of the ' . CountFormatter::format($fileCount) . ' files in this folder match the filter.',
                    'data-folder-match-count' => (string) $matchCount,
                    'data-folder-file-count' => (string) $fileCount,
                ],
                extra: 'folder-file-count',
            ) . Icon::FilterMatch->html() . '<span data-folder-match-label>'
                . ViewEscape::escape(CountFormatter::format($matchCount) . ' of ' . CountFormatter::format($fileCount) . ' match')
                . '</span>' . Badge::close();
        }
        if ($removedCount !== null && $removedCount > 0) {
            $badges .= self::removedBadgeHtml($removedCount);
        }

        return [
            'id' => $group,
            'kind' => 'folder',
            'attrs' => [
                'path' => $group,
                'label' => $this->pathDisplay->display($name),
                'file_count' => $fileCount,
                'match_count' => $matchCount,
                'removed_count' => $removedCount ?? 0,
                'removed' => self::allRemoved($removedCount, $fileCount),
                'missing' => !$exists,
                'title_scope' => $group !== '' && $this->titlePathResolver->isTitleOrBelowPath($group),
                'read_only' => $refusal === WriteRefusal::LibraryReadOnly || $refusal === WriteRefusal::LibraryNotWritable,
                'not_writable' => $refusal === WriteRefusal::LibraryNotWritable,
            ],
            'cells' => [$label, $badges],
        ];
    }

    /**
     * What each folder row shows in the visible columns, drawn as the cells of one of its files with
     * the folder's own values in place.
     *
     * @param array<string, mixed> $payload What `MediaTableService::fetchRows()` returns for those files.
     * @param array<string, array{file: int, columns: list<string>, values: array<string, int|float|string>}> $shown
     * @param array<string, string> $fileIconMap
     * @return list<array{path: string, cells: array<string, string>}>
     */
    public function folderCells(array $payload, array $shown, array $fileIconMap, ?DateFormatter $dateFormatter): array
    {
        $columns = $this->columns($payload);
        $renderCell = $this->cellRenderer($payload, $fileIconMap, $dateFormatter, '');
        /** @var list<array<string, mixed>> $rows */
        $rows = is_array($payload['rows'] ?? null) ? array_values($payload['rows']) : [];
        $rowsById = [];
        foreach ($rows as $row) {
            if (isset($row['id'])) {
                $rowsById[Cast::toInt($row['id'])] = $row;
            }
        }
        $out = [];
        foreach ($shown as $path => $folder) {
            $row = $rowsById[$folder['file']] ?? null;
            if ($row === null || !mb_check_encoding($path, 'UTF-8')) {
                continue;
            }
            $cells = [];
            foreach ($folder['columns'] as $key) {
                $cell = VisibleText::validUtf8(Cast::toString($renderCell($key, [...$row, ...$folder['values']], $columns['metadata'], $columns['configs'])));
                $cells[$key] = MediaRowPresenter::holdsStyledValue($cell) ? '<span class="' . self::STYLED_FOLDER_VALUE . '">' . $cell . '</span>' : $cell;
            }
            $out[] = ['path' => $path, 'cells' => $cells];
        }

        return $out;
    }

    /**
     * The view the rows are drawn in, which inside a title of the Posters view is Folder view.
     *
     * @param array<mixed> $state
     */
    private static function shownView(array $state): string
    {
        $view = Cast::toString($state['view'] ?? 'flat');

        return $view === 'posters' ? 'folder' : $view;
    }

    /**
     * How many of each folder's and each title's files a run that lists removed files found
     * removed, for the block's folder rows and cards. Both are null in any other view of rows.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<mixed> $meta
     * @param array<mixed> $state
     * @return array{folders: array<int|string, int>|null, titles: array<int|string, int>}
     */
    private function removedCounts(array $rows, array $meta, array $state, string $view): array
    {
        $jobId = Cast::toInt($state['task_result_job_id'] ?? 0);
        if ($jobId < 1 || ($meta['lists_removed_files'] ?? false) !== true) {
            return ['folders' => null, 'titles' => []];
        }
        $folders = [];
        $titleIds = [];
        foreach ($rows as $row) {
            if (($row['card'] ?? null) instanceof TitleCard) {
                $titleIds[] = $row['card']->id;
            } elseif ($view === 'folder') {
                $folders[Cast::toString($row['group_label'] ?? '')] = true;
            }
        }
        $byFolder = $this->removedCounts->byFolder($jobId, array_map('strval', array_keys($folders)))->log($this->resultHandler, __METHOD__);
        $byTitle = $this->removedCounts->byTitle($jobId, $titleIds)->log($this->resultHandler, __METHOD__);

        return [
            'folders' => $byFolder->isSuccess() ? $byFolder->getValue() : [],
            'titles'  => $byTitle->isSuccess() ? $byTitle->getValue() : [],
        ];
    }

    /** Whether every file of a folder or a title is removed, which draws it struck through. */
    private static function allRemoved(?int $removedCount, int $fileCount): bool
    {
        return $removedCount !== null && $fileCount > 0 && $removedCount >= $fileCount;
    }

    /** The badge that says how many of a folder's files a run found removed. */
    private static function removedBadgeHtml(int $removedCount): string
    {
        return Badge::html(
            CountFormatter::format($removedCount) . ' removed',
            BadgeTone::Muted,
            small: true,
            attributes: ['data-folder-removed-count' => (string) $removedCount],
            extra: 'folder-removed-count',
        );
    }

    /**
     * A card of the Posters view. It is a folder row of the title's folder, so a selection, a menu,
     * and a run's totals are those of that folder, with what the card draws in its attributes.
     *
     * @return array{id: string, kind: string, attrs: array<string, mixed>, cells: list<string>}
     */
    private function titleRow(TitleCard $card, string $poster, bool $posterHeld, ?int $removedCount = null): array
    {
        $refusal = $this->writePolicy->verdictFor($card->path)->refusal;
        $name = VisibleText::validUtf8($card->name());

        return [
            'id' => $card->path,
            'kind' => 'folder',
            'attrs' => [
                'path' => $card->path,
                'label' => $name,
                'file_count' => $card->files,
                'match_count' => $card->matches,
                'removed_count' => $removedCount ?? 0,
                'removed' => self::allRemoved($removedCount, $card->files),
                'missing' => false,
                'title_scope' => true,
                'read_only' => $refusal === WriteRefusal::LibraryReadOnly || $refusal === WriteRefusal::LibraryNotWritable,
                'not_writable' => $refusal === WriteRefusal::LibraryNotWritable,
                'title_id' => $card->id,
                'loose' => $card->isLoose,
                'title_kind' => $card->kind,
                'year' => $card->year,
                'artist' => VisibleText::validUtf8($card->artist),
                'size' => $card->size,
                'poster' => $poster,
                'poster_held' => $posterHeld,
                'initials' => PosterInitials::initials($name),
                'hue' => PosterInitials::hue($name),
                'display_path' => $this->pathDisplay->display($card->path),
                'folder_part' => VisibleText::validUtf8(DifferingFolder::of($this->pathDisplay->display($card->path), array_map($this->pathDisplay->display(...), $card->alsoIn))),
            ],
            // What a screen reader and the card's menu read.
            'cells' => ['<span class="folder-name">' . ViewEscape::name($name) . '</span> <span>'
                . ViewEscape::escape(CountFormatter::format($card->matches) . ' of ' . CountFormatter::withNoun($card->files, 'file', 'files')) . '</span>'],
        ];
    }

    /**
     * A tree view folder row. Its cell is what the folder row's partial writes for the tree:
     * the expand button, the name, which a library root or a path-jump root writes as its
     * breadcrumb, and a Missing badge.
     *
     * @param array<string, mixed> $treeRow
     * @param list<string>         $libraryPaths
     * @return array{id: string, kind: string, attrs: array<string, mixed>, cells: list<string>}
     */
    private function treeFolderRow(array $treeRow, int $depth, string $parentPath, array $libraryPaths): array
    {
        $path = Cast::toString($treeRow['full_path'] ?? '');
        $name = Cast::toString($treeRow['item_name'] ?? '');
        $root = !empty($treeRow['is_library_root']);
        $hardDrive = !empty($treeRow['is_hard_drive_icon']);
        $refusal = $path !== '' ? $this->writePolicy->verdictFor($path)->refusal : null;
        $label = $root ? $this->pathDisplay->display($name) : $name;

        // The folder reads as on disk until Check Files on Disk asks, which it does once
        // scrolling rests, and the grid adds the Missing badge then.
        $cell = self::expandButton($label, $hardDrive)
            . '<span class="folder-name' . ($root ? ' folder-name--fullpath' : '') . '">'
            . ($root ? FolderBreadcrumb::html($name, $libraryPaths, $this->pathDisplay) : ViewEscape::name($name))
            . '</span>';

        return [
            'id' => $path,
            'kind' => 'folder',
            'attrs' => [
                'path' => $path,
                'label' => $label,
                'parent_path' => $parentPath,
                'depth' => $depth,
                'expanded' => !empty($treeRow['pre_expanded']),
                'library_root' => $hardDrive,
                'path_jump_root' => $root && !$hardDrive,
                'placeholder' => !empty($treeRow['is_placeholder']),
                'missing' => false,
                'title_scope' => $path !== '' && $this->titlePathResolver->isTitleOrBelowPath($path),
                'read_only' => $refusal === WriteRefusal::LibraryReadOnly || $refusal === WriteRefusal::LibraryNotWritable,
                'not_writable' => $refusal === WriteRefusal::LibraryNotWritable,
            ],
            'cells' => [$cell],
        ];
    }

    /**
     * A tree view message row: a folder whose files the filter leaves out, or one that has
     * more files than the tree shows. Its cell is the message cell's content.
     *
     * @return array{id: string, kind: string, attrs: array<string, mixed>, cells: list<string>}
     */
    private function treeMessageRow(string $type, int $depth, string $parentPath, string $message): array
    {
        $cell = $type === 'truncated'
            ? '<span class="filter-empty-icon" aria-hidden="true">' . Icon::MoreContent->html() . '</span>'
                . ViewEscape::escape($message !== '' ? $message : 'More files are available.')
            : '<span class="filter-empty-icon" aria-hidden="true"><i class="' . Icon::BuilderFilter->classes() . '"></i></span>'
                . 'No files match the current filters in this folder.';

        return [
            'id' => 'message:' . $type . ':' . $parentPath,
            'kind' => 'message',
            'attrs' => ['parent_path' => $parentPath, 'depth' => $depth, 'message_type' => $type],
            'cells' => [$cell],
        ];
    }

    /** A folder row's expand button: the chevron, then its closed and open icons. */
    private static function expandButton(string $label, bool $hardDrive): string
    {
        $icons = $hardDrive
            ? '<i class="fa-solid fa-fw fa-hard-drive folder-icon-closed" aria-hidden="true"></i>'
                . '<i class="fa-solid fa-fw fa-hard-drive folder-icon-open" aria-hidden="true"></i>'
            : '<i class="fa-solid fa-fw fa-folder folder-icon-closed" aria-hidden="true"></i>'
                . '<i class="' . Icon::FolderExpanded->classes() . ' folder-icon-open" aria-hidden="true"></i>';

        return '<button class="folder-expand-btn" aria-expanded="true" aria-label="' . ViewEscape::escape($label) . '">'
            . '<i class="' . Icon::ExpandFolder->classes() . ' folder-chevron" aria-hidden="true"></i>'
            . $icons . '</button>';
    }

    /**
     * The badge after the name of a folder that is not on disk. The grid adds it to a folder's
     * cell when Check Files on Disk finds the folder gone.
     */
    public static function folderMissingBadgeHtml(): string
    {
        return Badge::html(
            'Missing',
            BadgeTone::Danger,
            small: true,
            icon: Icon::LaneMissing,
            attributes: ['data-tooltip' => 'Missing from disk. The folder is not at its path.'],
            extra: 'folder-missing',
        );
    }
}
