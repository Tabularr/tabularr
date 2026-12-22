<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Files\DiskOps;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Paths\TitlePathResolver;
use App\Tasks\Jobs\PlanEntryDraft;

/**
 * Resolves a move, copy or rename selection of files and folders into plan entries, and
 * describes that selection for the dialog.
 *
 * A folder is not a unit of work, because it expands into one entry per live file it
 * contains, each carrying an explicit `new_path` that preserves its subtree, so a mixed
 * selection is one entry list. A folder rename is a move into a same-parent directory under
 * the new name, with the emptied original listed as a prune root.
 */
final class PathActionPlanBuilder
{
    /**
     * What a dialog says when the database did not answer about the files under a folder. A
     * folder it did not reach is not an empty one, so nothing is offered to run.
     */
    public const string DATABASE_SILENT = 'The database did not answer, so the files could not be counted. Nothing was changed.';

    /**
     * How many filenames the "affected items" disclosure lists per folder (and
     * for the standalone-files group). The count beside it is always exact; this
     * caps only the names, because the list is rendered one element per file and
     * a music-library folder would otherwise emit tens of thousands of them into one dialog.
     */
    private const int PREVIEW_FILES_PER_GROUP = 200;

    /** Entries the draft of a move of whole folders takes at a time, see {@see draftFolderEntries()}. */
    private const int DRAFT_PAGE = 2_000;

    public function __construct(
        private readonly MediaFileScopeRepository $mediaFileScopeRepository,
        private readonly TitlePathResolver        $titlePathResolver,
        private readonly UnreachableRootGuard $rootGuard,
    ) {}

    /**
     * Resolve the selection once for every part of the modal presentation.
     *
     * The former render path independently rebuilt the same file selection for
     * mode labels, affected-item previews, and Servarr detection. A loose-file
     * selection therefore performed three repository lookups per file before
     * rendering. This request-scoped bundle keeps one batch result and shares it
     * across all three consumers.
     *
     * A failed read of the folders is {@see self::DATABASE_SILENT}, because a folder it did not
     * reach would otherwise read as one that holds no file.
     *
     * Folders mode takes the selected folders and the folders the selected files are in. With
     * `$shownIds`, the files the table's filters show, it also says how many files of those
     * folders the filters hide and of what kind, and its fold marks each one.
     *
     * @param list<int> $fileIds
     * @param list<string> $folderPaths
     * @param list<int>|null $shownIds The files the table's filters show, or null when they hide none.
     * @return Result<array{
     *     operationModeData: array<string, mixed>,
     *     affectedByMode: array<string, array{
     *         affectedFiles: list<array{id: int, filename: string, dir: string}>,
     *         affectedFolders: list<array{path: string, name: string, fileCount: int, files: list<string>, hidden: list<string>}>
     *     }>,
     *     selectedFileEntries: list<array{media_file_id: int, path: string}>,
     *     folderRoots: list<string>
     * }>
     */
    public function describeSelection(
        array $fileIds,
        array $folderPaths,
        string $prefillPath,
        string $operationMode,
        ?array $shownIds = null,
    ): Result {
        $folderRoots = $this->minimalFolderRoots($folderPaths);
        $titleRoots = $fileIds === [] ? $this->resolveTitleRoots($folderRoots) : null;
        // Bounded by what the browser can put in a request; unlike the folder
        // side, this list cannot grow with the library.
        $selectedRead = $this->buildPlanEntries($fileIds);
        if ($selectedRead->isFailure()) {
            return $selectedRead;
        }
        $selectedFileEntries = $selectedRead->getValue();
        $folderRead = $this->summarizeLiveFilesUnder($folderRoots);
        if ($folderRead->isFailure()) {
            return self::databaseSilent($folderRead);
        }
        $folderSummary = $folderRead->getValue();
        // Title roots usually ARE the folder roots; only re-read when they differ.
        $folderKeys = array_map(PathNormalizer::onDiskKey(...), $folderRoots);
        $titleKeys = array_map(PathNormalizer::onDiskKey(...), $titleRoots ?? []);
        sort($folderKeys);
        sort($titleKeys);
        $titleRead = $folderKeys === $titleKeys ? $folderRead : $this->summarizeLiveFilesUnder($titleRoots ?? []);
        if ($titleRead->isFailure()) {
            return self::databaseSilent($titleRead);
        }
        $titleSummary = $titleRead->getValue();
        $folderMode = $this->folderModeRoots($selectedFileEntries, $folderRoots);
        $folderModeKeys = array_map(PathNormalizer::onDiskKey(...), $folderMode['roots']);
        sort($folderModeKeys);
        // Folders mode that cannot run reads nothing more, because its count would not be shown.
        $folderModeRead = match (true) {
            $folderModeKeys === $folderKeys => $folderRead,
            $folderMode['reason'] !== '' => $this->summarizeLiveFilesUnder([]),
            default => $this->summarizeLiveFilesUnder($folderMode['roots']),
        };
        if ($folderModeRead->isFailure()) {
            return self::databaseSilent($folderModeRead);
        }
        $hidden = ['kinds' => [], 'paths' => []];
        if ($shownIds !== null && $folderMode['reason'] === '' && $folderMode['roots'] !== []) {
            $hiddenRead = $this->hiddenUnder($folderMode['roots'], $shownIds);
            if ($hiddenRead->isFailure()) {
                return self::databaseSilent($hiddenRead);
            }
            $hidden = $hiddenRead->getValue();
        }
        $modeData = $this->buildOperationModeData(
            $fileIds,
            $folderRoots,
            $titleRoots,
            $selectedFileEntries,
            $folderSummary,
            $titleSummary['count'],
            $prefillPath,
            $operationMode,
            $folderMode + ['summary' => $folderModeRead->getValue(), 'hiddenKinds' => $hidden['kinds']],
        );

        return Result::successWithArray([
            'operationModeData'   => $modeData,
            'affectedByMode'      => $this->buildAffectedByMode(
                $folderRoots,
                $titleRoots ?? [],
                $selectedFileEntries,
                $folderSummary,
                $titleSummary,
                $folderMode['roots'],
                $folderModeRead->getValue(),
                $hidden['paths'],
            ),
            'selectedFileEntries' => $selectedFileEntries,
            'folderRoots'         => $folderRoots,
        ]);
    }

    /**
     * How many live files of the library the folders hold, each counted once, or
     * {@see self::DATABASE_SILENT} when the read failed.
     *
     * @param list<string> $folders
     * @return Result<int>
     */
    public function liveFileCountUnder(array $folders): Result
    {
        $summary = $this->summarizeLiveFilesUnder($this->minimalFolderRoots($folders), 1);

        return $summary->isFailure()
            ? self::databaseSilent($summary)
            : Result::successWithInt($summary->getValue()['count']);
    }

    /**
     * A folder read as it came, or {@see self::DATABASE_SILENT} in place of its failure, for the
     * other folder dialogs that read a folder's files.
     *
     * @template T
     * @param Result<T> $read
     * @return Result<T>
     */
    public static function silentWhenFailed(Result $read): Result
    {
        return $read->isFailure() ? self::databaseSilent($read) : $read;
    }

    /**
     * {@see self::DATABASE_SILENT} for a read that failed, with the read as its cause.
     *
     * @param Result<mixed> $read
     * @return Result<never>
     */
    private static function databaseSilent(Result $read): Result
    {
        return Result::databaseFailure(self::DATABASE_SILENT)
            ->withFailureReason(MessageAudience::Reader)
            ->withCategory(LogCategory::forClass(self::class))
            ->withCause($read);
    }

    /**
     * Describe Files / Folders / Titles without trusting a browser-supplied path.
     * Disabled options stay visible so the user can see why the current selection
     * cannot be interpreted as complete containers. A mode that covers no file of the
     * library is off too, because the post would refuse it.
     *
     * @param list<int> $fileIds
     * @param list<string> $folderRoots
     * @param list<string>|null $titleRoots
     * @param list<array{media_file_id: int, path: string}> $selectedFileEntries
     * @param array{count: int, commonParent: string, singlePath: string, perRoot: array<string, array{count: int, sample: list<string>}>} $folderSummary
     * @param int $titleFileCount The live files under the title roots.
     * @param array{roots: list<string>, reason: string, summary: array{count: int, commonParent: string, singlePath: string, perRoot: array<string, array{count: int, sample: list<string>, samplePaths: list<string>}>}, hiddenKinds: array<string, int>} $folderMode
     *        Folders mode's folders, why it cannot run or empty, their files, and the kinds of
     *        the files the filters hide there.
     * @return array{
     *     mode: 'files'|'folders'|'titles',
     *     options: list<array{
     *         value: 'files'|'folders'|'titles',
     *         label: string,
     *         enabled: bool,
     *         reason: string,
     *         help: string,
     *         sourceLabel: string,
     *         sourceDisplay: string,
     *         destination: string,
     *         resultSuffix: string,
     *         resultCount: int,
     *         fileCount: int,
     *         note: string
     *     }>,
     *     folderPaths: list<string>,
     *     titlePaths: list<string>,
     *     movingTitle: bool
     * }
     */
    private function buildOperationModeData(
        array $fileIds,
        array $folderRoots,
        ?array $titleRoots,
        array $selectedFileEntries,
        array $folderSummary,
        int $titleFileCount,
        string $prefillPath,
        string $requestedMode,
        array $folderMode,
    ): array {
        $fallbackMode = $fileIds === [] && $folderRoots !== [] ? 'folders' : 'files';
        $mode = $this->normalizeOperationMode($requestedMode);
        if ($mode === '' || $mode === 'selected') {
            $mode = $fallbackMode;
        }
        $folderModeRoots = $folderMode['roots'];
        $folderModeCount = $folderMode['summary']['count'];
        if ($mode === 'folders' && ($folderModeRoots === [] || $folderMode['reason'] !== '')) {
            $mode = $fallbackMode;
        }
        if ($mode === 'titles' && $titleRoots === null) {
            $mode = $fallbackMode;
        }

        // A file that is BOTH picked individually and inside a picked folder was
        // already counted by the folder stream; the old code deduped by
        // media_file_id after materialising both lists, this drops it by path so
        // nothing library-sized has to be held to answer "how many?".
        $standalone = $this->entriesOutsideRoots($selectedFileEntries, $folderRoots);
        $standalonePaths = array_column($standalone, 'path');

        $fileCount = $folderSummary['count'] + count($standalone);
        $folderCount = count($folderModeRoots);
        $titleCount = count($titleRoots ?? []);
        $singleFilePath = $this->singleSelectedPath($fileCount, $folderSummary['singlePath'], $standalonePaths);

        // The folder side contributes its already-folded parent directory, so it joins the
        // fold as a directory rather than through commonParentPath(), which takes dirname()
        // of what it is given and climbs one level too far.
        $fileParents = array_map(
            static fn(string $path): string => PathNormalizer::normalize(dirname($path)),
            $standalonePaths,
        );
        if ($folderSummary['commonParent'] !== '') {
            $fileParents[] = $folderSummary['commonParent'];
        }

        $destinations = [
            'files'   => $this->commonAncestorOfDirs($fileParents),
            'folders' => $this->commonParentPath($folderModeRoots),
            'titles'  => $this->commonParentPath($titleRoots ?? []),
        ];
        if ($prefillPath !== '') {
            $destinations[$mode] = PathNormalizer::normalize($prefillPath);
        }

        $filesLabel = CountFormatter::withNoun($fileCount, 'file', 'files');
        if ($folderRoots !== []) {
            $filesLabel .= ' from ' . CountFormatter::withNoun(count($folderRoots), 'folder', 'folders');
        }
        $foldersLabel = $folderCount === 1
            ? $this->folderBasename($folderModeRoots[0])
            : CountFormatter::withNoun($folderCount, 'folder', 'folders');
        $titlesLabel = $titleCount === 1
            ? $this->folderBasename(($titleRoots ?? [])[0])
            : CountFormatter::withNoun($titleCount, 'title', 'titles');

        $options = [
            [
                'value'         => 'files',
                'label'         => 'Files',
                'enabled'       => $fileCount > 0,
                'reason'        => $fileCount > 0 ? '' : 'The library holds no file of this selection.',
                'help'          => 'Puts each file straight into the destination, without its folders.',
                'sourceLabel'   => $filesLabel,
                'sourceDisplay' => $fileCount === 1 ? $singleFilePath : $filesLabel,
                'destination'   => $destinations['files'],
                'resultSuffix'  => $fileCount === 1 ? basename($singleFilePath) : '',
                'resultCount'   => $fileCount,
                'fileCount'     => $fileCount,
                'note'          => '',
            ],
            [
                'value'         => 'folders',
                'label'         => 'Folders',
                'enabled'       => $folderMode['reason'] === '' && $folderCount > 0 && $folderModeCount > 0,
                'reason'        => match (true) {
                    $folderMode['reason'] !== '' => $folderMode['reason'],
                    $folderCount === 0 => 'No folders are selected.',
                    $folderModeCount === 0 => 'The library holds no file in ' . ($folderCount === 1 ? 'this folder.' : 'these folders.'),
                    default => '',
                },
                'help'          => 'Keeps the name and the subfolders of each selected folder and of each folder a selected file is in, and takes every file they hold, the ones the filters hide included.',
                'sourceLabel'   => $foldersLabel,
                'sourceDisplay' => $folderCount === 1 ? $folderModeRoots[0] : $foldersLabel,
                'destination'   => $destinations['folders'],
                'resultSuffix'  => $folderCount === 1 ? $this->folderBasename($folderModeRoots[0]) : '',
                'resultCount'   => $folderCount,
                'fileCount'     => $folderModeCount,
                'note'          => SelectionFileListing::hiddenSentence($folderCount, $folderMode['hiddenKinds']),
            ],
            [
                'value'         => 'titles',
                'label'         => 'Titles',
                'enabled'       => $titleRoots !== null && $titleCount > 0 && $titleFileCount > 0,
                'reason'        => match (true) {
                    $fileIds !== [] => 'Titles works on a selection of folders alone.',
                    $titleRoots === null => 'A selected folder is in no title.',
                    $titleCount > 0 && $titleFileCount === 0 => 'The library holds no file in ' . ($titleCount === 1 ? 'this title.' : 'these titles.'),
                    default => '',
                },
                'help'          => 'Takes the whole title folder each selected folder is in.',
                'sourceLabel'   => $titlesLabel,
                'sourceDisplay' => $titleCount === 1 ? ($titleRoots ?? [])[0] : $titlesLabel,
                'destination'   => $destinations['titles'],
                'resultSuffix'  => $titleCount === 1 ? $this->folderBasename(($titleRoots ?? [])[0]) : '',
                'resultCount'   => $titleCount,
                'fileCount'     => $titleFileCount,
                'note'          => '',
            ],
        ];
        $mode = self::openingMode($options, $mode, $fallbackMode);
        $folderKeys = array_map(PathNormalizer::onDiskKey(...), $folderModeRoots);
        $titleKeys = array_map(PathNormalizer::onDiskKey(...), $titleRoots ?? []);
        sort($folderKeys);
        sort($titleKeys);
        $selectedFoldersAreTitles = $folderKeys !== [] && $folderKeys === $titleKeys;

        return [
            'mode'        => $mode,
            'options'     => $options,
            'folderPaths' => $folderModeRoots,
            'titlePaths'  => $titleRoots ?? [],
            'movingTitle' => $mode === 'titles' || ($mode === 'folders' && $selectedFoldersAreTitles),
        ];
    }

    /**
     * The asked-for mode when it can run, else the one the selection reads as when that can,
     * else the first that can, as the Delete dialog opens. With none that can run it stays on
     * the mode the selection reads as, so the dialog says why in the selection's own terms.
     *
     * @param list<array{value: 'files'|'folders'|'titles', enabled: bool, ...}> $options
     * @param 'files'|'folders'|'titles' $asked
     * @param 'files'|'folders' $readsAs
     * @return 'files'|'folders'|'titles'
     */
    private static function openingMode(array $options, string $asked, string $readsAs): string
    {
        $enabled = array_column($options, 'enabled', 'value');
        if ($enabled[$asked] ?? false) {
            return $asked;
        }
        if ($enabled[$readsAs] ?? false) {
            return $readsAs;
        }
        foreach ($options as $option) {
            if ($option['enabled']) {
                return $option['value'];
            }
        }

        return $readsAs;
    }

    /** @return 'files'|'folders'|'titles'|'selected'|'' */
    public function normalizeOperationMode(string $mode): string
    {
        return match (strtolower(trim($mode))) {
            'file', 'files'     => 'files',
            'folder', 'folders' => 'folders',
            'title', 'titles'   => 'titles',
            'selected'          => 'selected',
            default             => '',
        };
    }

    /**
     * @param list<int> $fileIds
     * @param list<string> $folderPaths
     * @return array{
     *     mode: 'files'|'folders'|'titles',
     *     folderPaths: list<string>,
     *     fallbackMode: 'files'|'folders',
     *     error: string
     * }
     */
    public function resolveOperationMode(array $fileIds, array $folderPaths, string $requestedMode): array
    {
        $folderRoots = $this->minimalFolderRoots($folderPaths);
        $fallbackMode = $fileIds === [] && $folderRoots !== [] ? 'folders' : 'files';
        $mode = $this->normalizeOperationMode($requestedMode);
        if ($mode === '' || $mode === 'selected') {
            $mode = $fallbackMode;
        }

        if ($mode === 'folders') {
            if ($fileIds !== []) {
                $entries = $this->buildPlanEntries($fileIds);
                $folderMode = $entries->isFailure()
                    ? ['roots' => $folderRoots, 'reason' => self::DATABASE_SILENT]
                    : $this->folderModeRoots($entries->getValue(), $folderRoots);
                if ($folderMode['reason'] !== '') {
                    return [
                        'mode'         => $fallbackMode,
                        'folderPaths'  => $folderRoots,
                        'fallbackMode' => $fallbackMode,
                        'error'        => $folderMode['reason'],
                    ];
                }
                $folderRoots = $folderMode['roots'];
            }
            if ($folderRoots === []) {
                return [
                    'mode'         => $fallbackMode,
                    'folderPaths'  => [],
                    'fallbackMode' => $fallbackMode,
                    'error'        => 'No folders are selected.',
                ];
            }
        }

        if ($mode === 'titles') {
            if ($fileIds !== []) {
                return [
                    'mode'         => $fallbackMode,
                    'folderPaths'  => $folderRoots,
                    'fallbackMode' => $fallbackMode,
                    'error'        => 'Titles works on a selection of folders alone.',
                ];
            }
            $titleRoots = $this->resolveTitleRoots($folderRoots);
            if ($titleRoots === null) {
                return [
                    'mode'         => $fallbackMode,
                    'folderPaths'  => $folderRoots,
                    'fallbackMode' => $fallbackMode,
                    'error'        => 'A selected folder is in no title.',
                ];
            }
            $folderRoots = $titleRoots;
        }

        return [
            'mode'         => $mode,
            'folderPaths'  => $folderRoots,
            'fallbackMode' => $fallbackMode,
            'error'        => '',
        ];
    }

    /**
     * Folders mode's folders for a selection, which the caller asks the table's filters about,
     * or {@see self::DATABASE_SILENT} when the selected files could not be read.
     *
     * @param list<int> $fileIds
     * @param list<string> $folderPaths
     * @return Result<list<string>>
     */
    public function folderModeRootsOf(array $fileIds, array $folderPaths): Result
    {
        $entries = $this->buildPlanEntries($fileIds);
        if ($entries->isFailure()) {
            return $entries;
        }

        return Result::successWithArray($this->folderModeRoots($entries->getValue(), $this->minimalFolderRoots($folderPaths))['roots']);
    }

    /**
     * The folders a dialog asks the table's filters about with the selected files, so one answer
     * holds every file Folders mode can take: the selected folders and the folders the selected
     * files are in, without a folder above a title, which Folders mode never takes for a file.
     *
     * @param list<int> $fileIds
     * @param list<string> $folderPaths
     * @return Result<list<string>>
     */
    public function folderModeRootsToAskOf(array $fileIds, array $folderPaths): Result
    {
        $entries = $this->buildPlanEntries($fileIds);
        if ($entries->isFailure()) {
            return $entries;
        }
        $folderRoots = $this->minimalFolderRoots($folderPaths);
        $parents = array_filter(
            array_map(static fn(array $entry): string => PathNormalizer::normalize(dirname($entry['path'])), $this->entriesOutsideRoots($entries->getValue(), $folderRoots)),
            fn(string $parent): bool => $this->titlePathResolver->isTitleOrBelowPath($parent),
        );

        return Result::successWithArray($this->minimalFolderRoots([...$folderRoots, ...$parents]));
    }

    /**
     * Folders mode's folders: the selected folders and the folders the selected files are in,
     * without any another one holds, and why Folders cannot run on them, or empty. A folder a
     * file is in must be a title folder or one inside it, because a folder above a title would
     * take other titles too, which is the rule the Delete dialog's Folders mode keeps.
     *
     * @param list<array{media_file_id: int, path: string}> $selectedFileEntries
     * @param list<string> $folderRoots
     * @return array{roots: list<string>, reason: string}
     */
    private function folderModeRoots(array $selectedFileEntries, array $folderRoots): array
    {
        $parents = array_map(
            static fn(array $entry): string => PathNormalizer::normalize(dirname($entry['path'])),
            $this->entriesOutsideRoots($selectedFileEntries, $folderRoots),
        );
        $roots = $this->minimalFolderRoots([...$folderRoots, ...$parents]);
        $selected = array_fill_keys(array_map(PathNormalizer::onDiskKey(...), $folderRoots), true);
        foreach ($roots as $root) {
            if (!isset($selected[PathNormalizer::onDiskKey($root)]) && !$this->titlePathResolver->isTitleOrBelowPath($root)) {
                return ['roots' => $roots, 'reason' => 'A selected item sits above a title folder, so a folder would hold other titles.'];
            }
        }

        return ['roots' => $roots, 'reason' => ''];
    }

    /**
     * The files under the folders the table's filters hide: how many of each kind, and their
     * paths, which the fold marks. It reads each file of the folders, so it runs only while the
     * filters narrow the table.
     *
     * @param list<string> $folderRoots
     * @param list<int> $shownIds
     * @return Result<array{kinds: array<string, int>, paths: list<string>}>
     */
    private function hiddenUnder(array $folderRoots, array $shownIds): Result
    {
        $shown = array_fill_keys($shownIds, true);
        /** @var array<string, int> $kinds */
        $kinds = [];
        $paths = [];
        $read = $this->mediaFileScopeRepository->streamLiveFilesByFolderPaths(
            $folderRoots,
            static function (int $id, string $path) use ($shown, &$kinds, &$paths): bool {
                if ($id > 0 && !isset($shown[$id]) && !isset($paths[$path])) {
                    $paths[$path] = true;
                    $kind = SelectionFileListing::kindOf($path);
                    $kinds[$kind] = ($kinds[$kind] ?? 0) + 1;
                }

                return true;
            },
        );
        if (!$read) {
            return Result::databaseFailure('The files in the folders could not be read.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray(['kinds' => $kinds, 'paths' => array_keys($paths)]);
    }

    /**
     * @param list<string> $folderPaths
     * @return list<string>
     */
    private function minimalFolderRoots(array $folderPaths): array
    {
        $normalized = array_values(array_unique(array_filter(array_map(
            static fn(string $path): string => PathNormalizer::normalize($path),
            $folderPaths,
        ), static fn(string $path): bool => $path !== '')));
        usort($normalized, static fn(string $left, string $right): int => strlen($left) <=> strlen($right));

        $roots = [];
        foreach ($normalized as $path) {
            $covered = false;
            foreach ($roots as $root) {
                if (PathNormalizer::isAncestorOrEqualOnDisk($root, $path)) {
                    $covered = true;
                    break;
                }
            }
            if ($covered) {
                continue;
            }
            $roots[] = $path;
        }

        return $roots;
    }

    /**
     * @param list<string> $folderRoots
     * @return list<string>|null Null means at least one folder cannot become a title.
     */
    private function resolveTitleRoots(array $folderRoots): ?array
    {
        if ($folderRoots === []) {
            return null;
        }

        $titleRoots = [];
        foreach ($folderRoots as $folderPath) {
            if (!$this->titlePathResolver->isTitleOrBelowPath($folderPath)) {
                return null;
            }
            $titlePath = PathNormalizer::normalize($this->titlePathResolver->getTitlePath($folderPath));
            if ($titlePath === '') {
                return null;
            }
            $titleRoots[] = $titlePath;
        }

        return $this->minimalFolderRoots($titleRoots);
    }

    /**
     * The selected files, followed by every live file the selected folders
     * contain, de-duplicated by id.
     *
     * The folder part is ordered by `file_path` across the whole selection rather than
     * folder by folder in the order the browser sent `folder_paths[]`, which follows from
     * resolving all folders in one lookup. The files are the same, and paths sharing a
     * prefix still sort together, so the flat "Files" preview reads folder by folder
     * without depending on click order.
     *
     * @param list<int> $fileIds
     * @param list<string> $folderRoots
     * @param list<array{media_file_id: int, path: string}>|null $selectedFileEntries
     * @return Result<list<array{media_file_id: int, path: string}>>
     */
    private function buildSelectedSourceEntries(
        array $fileIds,
        array $folderRoots,
        ?array $selectedFileEntries = null,
    ): Result {
        if ($selectedFileEntries === null) {
            $selectedRead = $this->buildPlanEntries($fileIds);
            if ($selectedRead->isFailure()) {
                return $selectedRead;
            }
            $selectedFileEntries = $selectedRead->getValue();
        }
        $entries = $selectedFileEntries;
        $files = $this->liveFilesUnder($folderRoots);
        if ($files->isFailure()) {
            return $files;
        }
        foreach ($files->getValue() as $file) {
            $entries[] = ['media_file_id' => $file['id'], 'path' => $file['path']];
        }

        /** @var array<int, array{media_file_id: int, path: string}> $byId */
        $byId = [];
        foreach ($entries as $entry) {
            $byId[$entry['media_file_id']] = $entry;
        }

        return Result::successWithArray(array_values($byId));
    }

    /**
     * A failed read of the folders is {@see self::DATABASE_SILENT} rather than no entries.
     *
     * @param list<int> $fileIds
     * @param list<string> $folderRoots
     * @return Result<list<array{media_file_id: int, path: string, new_path: string}>>
     */
    public function buildOperationEntries(
        array $fileIds,
        array $folderRoots,
        string $destinationPath,
        string $operationMode,
    ): Result {
        $destination = rtrim($destinationPath, '/\\');
        if ($operationMode === 'files') {
            $sources = $this->buildSelectedSourceEntries($fileIds, $folderRoots);
            if ($sources->isFailure()) {
                return self::databaseSilent($sources);
            }
            $entries = array_map(
                static fn(array $entry): array => $entry + [
                    'new_path' => PathNormalizer::join($destination, basename($entry['path'])),
                ],
                $sources->getValue(),
            );
        } else {
            $moves = [];
            foreach ($folderRoots as $folderPath) {
                $moves[$folderPath] = PathNormalizer::join($destination, $this->folderBasename($folderPath));
            }
            $expanded = $this->expandFoldersToEntries($moves);
            if ($expanded->isFailure()) {
                return $expanded;
            }
            $entries = $expanded->getValue();
        }

        /** @var array<int, array{media_file_id: int, path: string, new_path: string}> $byId */
        $byId = [];
        foreach ($entries as $entry) {
            $byId[$entry['media_file_id']] = $entry;
        }

        return Result::successWithArray(array_values($byId));
    }

    /**
     * A folder cannot be moved or copied into itself, or into anything inside itself.
     *
     * This is not a collision, and {@see self::destinationCollisionMessage()} cannot see it.
     * Moving `A` into `A/B` builds entries taking `A/x.mkv` to `A/B/A/x.mkv`. Source and
     * target differ, no two entries share a target, and nothing exists at the target, so
     * every collision test passes and the move proceeds, burying the folder inside its own
     * subtree and leaving the prune roots pointing at a tree that is no longer empty.
     * Explorer refuses this, and so does this.
     *
     * It applies to folder and title modes only. In files mode the folders are containers
     * being read for the files they hold rather than things being moved, so `A`'s loose
     * files landing in `A/B` is an ordinary flatten the user may have meant.
     *
     * The equal case is included: a folder dropped onto itself would land at `A/A`.
     *
     * @param list<string> $folderRoots
     */
    public function destinationInsideItselfMessage(
        array $folderRoots,
        string $destinationPath,
        string $operationMode,
    ): string {
        if ($operationMode === 'files' || $folderRoots === []) {
            return '';
        }

        foreach ($folderRoots as $root) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($root, $destinationPath)) {
                // Worded for the move AND the copy, both of which reach this: naming the wrong
                // operation in the one sentence the user gets is worse than naming neither.
                return 'Cannot continue: ' . $this->folderBasename($root)
                    . ' cannot be placed inside itself, or inside a folder within it.';
            }
        }

        return '';
    }

    /**
     * @param list<array{media_file_id: int, path: string, new_path: string}> $entries
     */
    public function destinationCollisionMessage(array $entries): string
    {
        /** @var array<string, string> $targetSources */
        $targetSources = [];
        $duplicates = [];
        $existing = [];
        $sameLocation = [];
        $silent = [];
        // Every destination is asked in one go, a share from a child, so a silent share
        // refuses the plan at once.
        $onDisk = $this->rootGuard->ask(array_map(static fn(array $entry): array => [DiskOps::STAT, $entry['new_path']], $entries));

        foreach ($entries as $index => $entry) {
            $source = $entry['path'];
            $target = $entry['new_path'];
            $targetKey = PathNormalizer::onDiskKey($target);
            if (isset($targetSources[$targetKey]) && !PathNormalizer::equalsOnDisk($targetSources[$targetKey], $source)) {
                $duplicates[$targetKey] = $target;
            } else {
                $targetSources[$targetKey] = $source;
            }
            if (PathNormalizer::equalsOnDisk($source, $target)) {
                $sameLocation[$targetKey] = $target;
            } elseif (!array_key_exists($index, $onDisk)) {
                $silent[$targetKey] = $target;
            } elseif ($onDisk[$index] !== false) {
                $existing[$targetKey] = $target;
            }
        }

        if ($duplicates !== []) {
            return "Cannot continue: multiple selected files would use the same destination path:\n"
                . $this->summarizePaths(array_values($duplicates));
        }
        if ($silent !== []) {
            return "Cannot continue: the drive that holds these destinations is not answering:\n"
                . $this->summarizePaths(array_values($silent));
        }
        if ($existing !== []) {
            return "Cannot continue: destination files already exist:\n"
                . $this->summarizePaths(array_values($existing));
        }
        if ($sameLocation !== []) {
            return "Cannot continue: selected files are already in that destination:\n"
                . $this->summarizePaths(array_values($sameLocation));
        }

        return '';
    }

    /**
     * Writes the entries of a move or copy of whole folders into `$draft` a page at a time, each file
     * under its new folder at the place it has below its old one, as {@see buildOperationEntries()}
     * builds them in folder and title modes, and asks of each page what
     * {@see destinationCollisionMessage()} asks of a plan held whole. It gives the refusal that message
     * would give, or '' when the plan may go ahead, and the draft holds every entry, so a move of 200,000
     * files never holds its plan whole. A failed read is {@see self::DATABASE_SILENT}.
     *
     * @param list<string> $folderRoots
     * @return Result<string>
     */
    public function draftFolderEntries(array $folderRoots, string $destinationPath, PlanEntryDraft $draft): Result
    {
        $started = $draft->start();
        if ($started->isFailure()) {
            return self::databaseSilent($started);
        }
        $destination = rtrim($destinationPath, '/\\');
        $moves = [];
        foreach ($folderRoots as $folderPath) {
            $moves[PathNormalizer::normalize($folderPath)] = PathNormalizer::join($destination, $this->folderBasename($folderPath));
        }
        // Longest first, so the first root that holds a file is the most specific one.
        $roots = array_map('strval', array_keys($moves));
        usort($roots, static fn(string $left, string $right): int => strlen($right) <=> strlen($left));

        /** @var array{silent: array{int, list<string>}, existing: array{int, list<string>}, sameLocation: array{int, list<string>}} $found */
        $found = ['silent' => [0, []], 'existing' => [0, []], 'sameLocation' => [0, []]];
        /** @var list<array{media_file_id: int, path: string, new_path: string}> $page */
        $page = [];
        /** @var Result<mixed>|null $failure */
        $failure = null;
        $read = $this->mediaFileScopeRepository->streamLiveFilesByFolderPaths(
            $roots,
            function (int $id, string $path) use (&$page, &$found, &$failure, $roots, $moves, $draft): bool {
                if ($id <= 0 || $path === '') {
                    return true;
                }
                $root = $this->owningRoot($roots, $path);
                $normPath = PathNormalizer::toUnix($path);
                $newPath = str_starts_with($normPath, $root . '/')
                    ? PathNormalizer::join($moves[$root], substr($normPath, strlen($root) + 1))
                    // This is defensive, as in expandFoldersToEntries().
                    : PathNormalizer::join($moves[$root], basename($path));
                $page[] = ['media_file_id' => $id, 'path' => $path, 'new_path' => $newPath];
                if (count($page) >= self::DRAFT_PAGE) {
                    $failure = $this->draftPage($page, $found, $draft);
                }

                return $failure === null;
            },
        );
        $failure ??= $this->draftPage($page, $found, $draft);
        if (!$read || $failure !== null) {
            return self::databaseSilent($failure ?? Result::databaseFailure('The files in the folders could not be read.')->withCategory(LogCategory::forClass(self::class)));
        }

        $shared = $draft->sharedDestinations(3);
        $sharedCount = $shared->isFailure() ? $shared : $draft->sharedDestinationCount();
        if ($sharedCount->isFailure()) {
            return self::databaseSilent($sharedCount);
        }
        $message = match (true) {
            $sharedCount->getValue() > 0 => "Cannot continue: multiple selected files would use the same destination path:\n" . $this->summarizePaths($shared->getValue(), $sharedCount->getValue()),
            $found['silent'][0] > 0 => "Cannot continue: the drive that holds these destinations is not answering:\n" . $this->summarizePaths($found['silent'][1], $found['silent'][0]),
            $found['existing'][0] > 0 => "Cannot continue: destination files already exist:\n" . $this->summarizePaths($found['existing'][1], $found['existing'][0]),
            $found['sameLocation'][0] > 0 => "Cannot continue: selected files are already in that destination:\n" . $this->summarizePaths($found['sameLocation'][1], $found['sameLocation'][0]),
            default => '',
        };

        return Result::successWithString($message, 'The entries of the plan are in the draft.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes one page of entries into the draft and counts what {@see collisionsOf()} finds of it in
     * `$found`, with the first three paths of each kind, and empties the page. It gives the failure of
     * the write, or null.
     *
     * @param list<array{media_file_id: int, path: string, new_path: string}> $page
     * @param array{silent: array{int, list<string>}, existing: array{int, list<string>}, sameLocation: array{int, list<string>}} $found
     * @return Result<mixed>|null
     */
    private function draftPage(array &$page, array &$found, PlanEntryDraft $draft): ?Result
    {
        if ($page === []) {
            return null;
        }
        foreach ($this->collisionsOf($page) as $kind => $paths) {
            $found[$kind] = [$found[$kind][0] + count($paths), array_slice([...$found[$kind][1], ...$paths], 0, 3)];
        }
        $added = $draft->add($page, static fn(array $entry): ?string => is_string($entry['new_path'] ?? null) ? $entry['new_path'] : null);
        $page = [];

        return $added->isFailure() ? $added : null;
    }

    /**
     * The destinations of one page of entries that the disk already holds, that a drive does not answer
     * about, and that are their file's own path, as {@see destinationCollisionMessage()} finds them.
     *
     * @param list<array{media_file_id: int, path: string, new_path: string}> $entries
     * @return array{silent: list<string>, existing: list<string>, sameLocation: list<string>}
     */
    private function collisionsOf(array $entries): array
    {
        $found = ['silent' => [], 'existing' => [], 'sameLocation' => []];
        $onDisk = $this->rootGuard->ask(array_map(static fn(array $entry): array => [DiskOps::STAT, $entry['new_path']], $entries));
        foreach ($entries as $index => $entry) {
            if (PathNormalizer::equalsOnDisk($entry['path'], $entry['new_path'])) {
                $found['sameLocation'][] = $entry['new_path'];
            } elseif (!array_key_exists($index, $onDisk)) {
                $found['silent'][] = $entry['new_path'];
            } elseif ($onDisk[$index] !== false) {
                $found['existing'][] = $entry['new_path'];
            }
        }

        return $found;
    }

    /**
     * The first three names of `$paths`, then how many more there are of `$total`.
     *
     * @param list<string> $paths
     */
    private function summarizePaths(array $paths, ?int $total = null): string
    {
        $shown = array_slice($paths, 0, 3);
        $summary = implode("\n", array_map(static fn(string $path): string => basename($path), $shown));
        $remaining = ($total ?? count($paths)) - count($shown);

        return $remaining > 0 ? $summary . "\nand " . $remaining . ' more.' : $summary;
    }

    /**
     * The "affected items" disclosure for each mode. Every group carries an exact
     * `fileCount`, the groups of a mode name at most {@see SelectionFileListing::LIMIT} files
     * between them, and the flat preview at most {@see self::PREVIEW_FILES_PER_GROUP}, so the
     * view counts the files it does not list rather than list them.
     *
     * @param list<string> $folderRoots
     * @param list<string> $titleRoots
     * @param list<array{media_file_id: int, path: string}> $selectedFileEntries
     * @param array{count: int, commonParent: string, singlePath: string, perRoot: array<string, array{count: int, sample: list<string>, samplePaths?: list<string>}>} $folderSummary
     * @param array{count: int, commonParent: string, singlePath: string, perRoot: array<string, array{count: int, sample: list<string>}>} $titleSummary
     * @param list<string> $folderModeRoots Folders mode's folders.
     * @param array{count: int, commonParent: string, singlePath: string, perRoot: array<string, array{count: int, sample: list<string>, samplePaths: list<string>}>} $folderModeSummary
     * @param list<string> $hiddenPaths The files under Folders mode's folders the filters hide.
     * @return array<string, array{
     *     affectedFiles: list<array{id: int, filename: string, dir: string}>,
     *     affectedFileTotal: int,
     *     affectedFolders: list<array{path: string, name: string, fileCount: int, files: list<string>, hidden: list<string>}>,
     *     listing?: array{groups: list<array{folder: string, files: list<array{name: string, hidden: bool}>}>, more: int}
     * }>
     */
    private function buildAffectedByMode(
        array $folderRoots,
        array $titleRoots,
        array $selectedFileEntries,
        array $folderSummary,
        array $titleSummary,
        array $folderModeRoots,
        array $folderModeSummary,
        array $hiddenPaths,
    ): array {
        // "Files" mode shows the whole selection flat, both the individually picked files
        // and the files the chosen folders contain. The folder half comes from the capped
        // sample, where only basenames survived, so those rows carry no id and nothing
        // reads one for display.
        $standalone = $this->entriesOutsideRoots($selectedFileEntries, $folderRoots);
        $filePreview = array_map(
            static fn(array $entry): array => [
                'id'       => $entry['media_file_id'],
                'filename' => basename($entry['path']),
                'dir'      => dirname($entry['path']),
            ],
            array_slice($standalone, 0, self::PREVIEW_FILES_PER_GROUP),
        );
        foreach ($folderSummary['perRoot'] as $root => $group) {
            foreach ($group['sample'] as $filename) {
                if (count($filePreview) >= self::PREVIEW_FILES_PER_GROUP) {
                    break 2;
                }
                $filePreview[] = ['id' => 0, 'filename' => $filename, 'dir' => $root];
            }
        }
        $fileTotal = count($standalone) + $folderSummary['count'];
        // The fold Files mode draws names the files grouped by the folder each is in.
        $listingPaths = array_column($standalone, 'path');
        foreach ($folderSummary['perRoot'] as $group) {
            array_push($listingPaths, ...($group['samplePaths'] ?? []));
        }
        $listing = SelectionFileListing::of(array_map(static fn(string $path): array => ['path' => $path, 'hidden' => false], array_values(array_unique($listingPaths))));
        $listed = array_sum(array_map(static fn(array $group): int => count($group['files']), $listing['groups']));
        $listing['more'] = max(0, $fileTotal - $listed);

        $folderPreview = $this->folderPreviewFromSummary($folderModeRoots, $folderModeSummary, array_fill_keys($hiddenPaths, true));

        $titlePreview = $this->folderPreviewFromSummary($titleRoots, $titleSummary, []);

        return [
            'files'   => ['affectedFiles' => $filePreview, 'affectedFileTotal' => $fileTotal, 'affectedFolders' => [], 'listing' => $listing],
            'folders' => ['affectedFiles' => [], 'affectedFileTotal' => 0, 'affectedFolders' => $folderPreview],
            'titles'  => ['affectedFiles' => [], 'affectedFileTotal' => 0, 'affectedFolders' => $titlePreview],
        ];
    }

    /**
     * Disclosure groups straight from the streamed summary. No per-file entry list is
     * built or scanned. `hidden` names the listed files the table's filters hide. The groups
     * name {@see SelectionFileListing::LIMIT} files across all the folders, as the Delete
     * dialog's fold does, so a folder past them shows its count alone.
     *
     * @param list<string> $folderRoots
     * @param array{count: int, commonParent: string, singlePath: string, perRoot: array<string, array{count: int, sample: list<string>, samplePaths?: list<string>}>} $summary
     * @param array<string, true> $hiddenPaths
     * @return list<array{path: string, name: string, fileCount: int, files: list<string>, hidden: list<string>}>
     */
    private function folderPreviewFromSummary(array $folderRoots, array $summary, array $hiddenPaths): array
    {
        $preview = [];
        $left = SelectionFileListing::LIMIT;
        foreach ($folderRoots as $folderPath) {
            $group = $summary['perRoot'][$folderPath] ?? ['count' => 0, 'sample' => [], 'samplePaths' => []];
            $files = array_slice($group['sample'], 0, $left);
            $left -= count($files);
            $hidden = [];
            foreach ($group['samplePaths'] ?? [] as $path) {
                if (isset($hiddenPaths[$path])) {
                    $hidden[] = basename($path);
                }
            }
            $preview[] = [
                'path'      => $folderPath,
                'name'      => $this->folderBasename($folderPath),
                'fileCount' => $group['count'],
                'files'     => $files,
                'hidden'    => $hidden,
            ];
        }

        return $preview;
    }

    /** @param list<string> $paths */
    private function commonParentPath(array $paths): string
    {
        return $this->commonAncestorOfDirs(array_map(
            static fn(string $path): string => PathNormalizer::normalize(dirname($path)),
            $paths,
        ));
    }

    /**
     * Deepest directory that contains all of $dirs. Unlike
     * {@see self::commonParentPath()} the inputs are already directories, so
     * they are folded as-is rather than dirname()'d first.
     *
     * @param list<string> $dirs
     */
    private function commonAncestorOfDirs(array $dirs): string
    {
        if ($dirs === []) {
            return '';
        }

        $candidate = $dirs[0];
        foreach ($dirs as $dir) {
            $candidate = $this->narrowToCommonAncestor($candidate, $dir);
        }

        return $candidate;
    }

    /**
     * The entries inside none of $roots, which are the ones a folder stream has not
     * already accounted for.
     *
     * @param list<array{media_file_id: int, path: string}> $entries
     * @param list<string> $roots
     * @return list<array{media_file_id: int, path: string}>
     */
    private function entriesOutsideRoots(array $entries, array $roots): array
    {
        if ($roots === []) {
            return $entries;
        }

        return array_values(array_filter(
            $entries,
            function (array $entry) use ($roots): bool {
                foreach ($roots as $root) {
                    if (PathNormalizer::isAncestorOrEqualOnDisk($root, $entry['path'])) {
                        return false;
                    }
                }

                return true;
            },
        ));
    }

    /**
     * The one selected path when the selection resolves to a single file, which may have
     * come from either side of the selection. It is empty otherwise, and the callers read
     * it only when the count is 1.
     *
     * @param list<string> $standalonePaths
     */
    private function singleSelectedPath(int $fileCount, string $folderSinglePath, array $standalonePaths): string
    {
        if ($fileCount !== 1) {
            return '';
        }

        return $standalonePaths === [] ? $folderSinglePath : $standalonePaths[0];
    }

    /**
     * The live files among the ids, in the order given, or {@see self::DATABASE_SILENT} when the
     * read failed, because files it did not reach are not files the library lacks.
     *
     * @param list<int> $fileIds
     * @return Result<list<array{media_file_id: int, path: string}>>
     */
    public function buildPlanEntries(array $fileIds): Result
    {
        /** @var array<int, string> $pathsById */
        $pathsById = [];
        $read = $this->mediaFileScopeRepository->streamLiveFilesByIds(
            $fileIds,
            static function (int $id, string $path) use (&$pathsById): bool {
                $pathsById[$id] = $path;

                return true;
            },
        );
        if (!$read) {
            return self::databaseSilent(Result::databaseFailure('The selected files could not be read.'));
        }
        $entries = [];
        foreach ($fileIds as $id) {
            $path = $pathsById[$id] ?? '';
            if ($path === '') {
                continue;
            }
            $entries[] = ['media_file_id' => $id, 'path' => $path];
        }

        return Result::successWithArray($entries);
    }

    /**
     * Expand a folder into per-file move or copy entries. Each contained live media file
     * gets an explicit `new_path` under $newFolderPath that preserves its relative subtree,
     * so a folder operation becomes a set of per-file operations. An untracked file is not
     * represented, because it has no media_file_id, which is a limitation of the per-file
     * model. Such files are left behind and keep their source folder from being pruned.
     * A failed read is {@see self::DATABASE_SILENT}.
     *
     * @return Result<list<array{media_file_id: int, path: string, new_path: string}>>
     */
    public function expandFolderToEntries(string $folderPath, string $newFolderPath): Result
    {
        return $this->expandFoldersToEntries([$folderPath => $newFolderPath]);
    }

    /**
     * The same expansion for a whole selection, resolved in one lookup.
     *
     * @param array<string, string> $folderMoves source folder path => its new folder path
     * @return Result<list<array{media_file_id: int, path: string, new_path: string}>>
     */
    private function expandFoldersToEntries(array $folderMoves): Result
    {
        $files = $this->liveFilesUnder(array_keys($folderMoves));
        if ($files->isFailure()) {
            return self::databaseSilent($files);
        }
        $entries = [];
        foreach ($files->getValue() as $file) {
            $folderPath = $file['root'];
            $newFolderPath = $folderMoves[$folderPath] ?? '';
            if ($newFolderPath === '') {
                continue;
            }
            $normOld = PathNormalizer::normalize($folderPath);
            $normPath = PathNormalizer::toUnix($file['path']);
            if (str_starts_with($normPath, $normOld . '/')) {
                $relative = substr($normPath, strlen($normOld) + 1);
                $newPath = PathNormalizer::join($newFolderPath, $relative);
            } else {
                // This is defensive. A file the repository returned that is not under the
                // folder is kept flat in the new folder rather than dropped.
                $newPath = PathNormalizer::join($newFolderPath, basename($file['path']));
            }
            $entries[] = ['media_file_id' => $file['id'], 'path' => $file['path'], 'new_path' => $newPath];
        }

        return Result::successWithArray($entries);
    }

    /**
     * Every live media file under any of $folderRoots, each tagged with the root it
     * belongs to, in one repository call for the whole selection.
     *
     * A per-folder loop is the modal's only cost that grows with the selection. Each
     * iteration is a full walk of the live table. See
     * {@see MediaFileScopeRepository::streamLiveFilesByFolderPaths()}. The dialog makes two
     * passes, so a 30-folder selection pays about 60 of them.
     *
     * A file is attributed to the LONGEST matching root. The roots a selection
     * produces are already mutually non-nesting ({@see minimalFolderRoots()}), so
     * that is simply "the one root it is under"; picking the most specific match
     * keeps the answer well-defined for a caller that does pass nested folders.
     *
     * @param array<array-key, string> $folderRoots
     * @return Result<list<array{id: int, path: string, root: string}>>
     */
    private function liveFilesUnder(array $folderRoots): Result
    {
        // Cast: these arrive as array_keys() of a path-keyed map, and PHP turns a
        // numeric-string key into an int. String access finds the int key again,
        // so the round-trip through $folderMoves still resolves.
        $roots = array_map(static fn(mixed $root): string => Cast::toString($root), array_values($folderRoots));
        if ($roots === []) {
            return Result::successWithArray([]);
        }
        // Longest first, so the first match is the most specific one.
        usort($roots, static fn(string $left, string $right): int => strlen($right) <=> strlen($left));

        $files = [];
        $read = $this->mediaFileScopeRepository->streamLiveFilesByFolderPaths(
            $roots,
            function (int $id, string $path) use (&$files, $roots): bool {
                if ($id <= 0 || $path === '') {
                    return true;
                }
                $files[] = ['id' => $id, 'path' => $path, 'root' => $this->owningRoot($roots, $path)];

                return true;
            },
        );

        if (!$read) {
            return Result::databaseFailure('The files in the folders could not be read.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        // Sorted here rather than in SQL: the scope is several OR-branch chunks,
        // so ORDER BY would cost a temp b-tree per chunk and still not order
        // across them.
        usort($files, static fn(array $left, array $right): int => $left['path'] <=> $right['path']);

        return Result::successWithArray($files);
    }

    /**
     * The most specific selected root a path sits under. Roots arrive sorted
     * longest-first, so the first match is that one.
     *
     * No match is the defensive case the scope predicate makes impossible:
     * attribute it to the first root rather than drop it, so the file still
     * reaches the caller and lands flat in the destination.
     *
     * @param list<string> $roots
     */
    private function owningRoot(array $roots, string $path): string
    {
        foreach ($roots as $root) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($root, $path)) {
                return $root;
            }
        }

        return $roots[0] ?? '';
    }

    /**
     * Everything the dialog needs about the live files under a set of folders:
     * exact counts, the common parent, and at most `$sampleLimit` names per folder, which is
     * {@see SelectionFileListing::LIMIT} so the fold can name its first files from one folder.
     *
     * Materializing an entry per file to answer these questions builds one for every file of a
     * music library, only to count them and list their basenames, on top of the
     * 402 MB read that feeds them. Streaming those rows rather than collecting them takes
     * the memory from 402 MB to 22 MB and does nothing for the time, because a round
     * trip a file through a PHP callback still cost 1.35 s to produce three numbers and 200
     * names.
     *
     * So nothing is read row by row.
     * {@see MediaFileScopeRepository::summarizeLiveFilesByFolderPaths()} answers from
     * `idx_media_files_path_range` with a `COUNT`, the two lexicographic extremes and a
     * `LIMIT`ed sample, in two statements for the whole selection, which is about 103 ms on
     * that same folder. The dialog costs about the same for a folder of five files and a
     * folder of five hundred thousand.
     *
     * Counts stay exact, because they are what the user is asked to confirm. Only the
     * listing is capped, and the view says how many it did not show.
     *
     * @param list<string> $folderRoots Mutually non-nesting, because the total is a sum
     *        over them and an overlapping pair counts its shared files twice. Both call
     *        sites pass {@see self::minimalFolderRoots()} output.
     * @param int $sampleLimit The names read of each folder, 1 where only the counts are wanted.
     * @return Result<array{
     *     count: int,
     *     commonParent: string,
     *     singlePath: string,
     *     perRoot: array<string, array{count: int, sample: list<string>, samplePaths: list<string>}>
     * }>
     */
    private function summarizeLiveFilesUnder(array $folderRoots, int $sampleLimit = SelectionFileListing::LIMIT): Result
    {
        $roots = array_map(static fn(mixed $root): string => Cast::toString($root), array_values($folderRoots));
        if ($roots === []) {
            return Result::successWithArray(['count' => 0, 'commonParent' => '', 'singlePath' => '', 'perRoot' => []]);
        }

        $read = $this->mediaFileScopeRepository->summarizeLiveFilesByFolderPaths($roots, $sampleLimit);
        if ($read->isFailure()) {
            return $read;
        }
        $groups = $read->getValue();

        $count = 0;
        $lowestPath = '';
        $highestPath = '';
        /** @var array<string, true> $totaled */
        $totaled = [];
        /** @var array<string, array{count: int, sample: list<string>, samplePaths: list<string>}> $perRoot */
        $perRoot = [];

        foreach ($roots as $root) {
            // The repository keys by the normalized path; perRoot keeps the
            // caller's spelling, because that is what the preview looks up.
            $key = PathNormalizer::normalize($root);
            $group = $groups[$key] ?? ['count' => 0, 'minPath' => '', 'maxPath' => '', 'sample' => []];

            // A root repeated in the selection is one folder, not two.
            if (!isset($totaled[$key])) {
                $totaled[$key] = true;
                $count += $group['count'];
                if ($group['count'] > 0) {
                    $lowestPath = $lowestPath === '' || $group['minPath'] < $lowestPath
                        ? $group['minPath']
                        : $lowestPath;
                    $highestPath = $group['maxPath'] > $highestPath ? $group['maxPath'] : $highestPath;
                }
            }

            $sample = array_map(static fn(string $path): string => basename($path), $group['sample']);
            sort($sample, SORT_NATURAL | SORT_FLAG_CASE);
            $perRoot[$root] = ['count' => $group['count'], 'sample' => $sample, 'samplePaths' => $group['sample']];
        }

        return Result::successWithArray([
            'count'        => $count,
            'commonParent' => $this->commonAncestorOfPathRange($lowestPath, $highestPath),
            // A single file means the extremes are that file.
            'singlePath'   => $count === 1 ? $lowestPath : '',
            'perRoot'      => $perRoot,
        ]);
    }

    /**
     * The directory containing every path between $lowest and $highest inclusive. This is
     * the folder side's `commonParent`, computed from two strings rather than a fold over
     * the whole subtree.
     *
     * Any path `p` with `$lowest <= p <= $highest` starts with the longest common
     * prefix of the two bounds (differ from it at position `i` and `p` sorts
     * below $lowest or above $highest), so that prefix cut back to its last
     * separator is the deepest directory that contains all of them. Byte-wise,
     * to match the BINARY collation `MIN`/`MAX` were computed under.
     *
     * A prefix whose only separator is the leading one leaves nothing above it, which is
     * `''`, the answer {@see narrowToCommonAncestor()} walks up to.
     */
    private function commonAncestorOfPathRange(string $lowest, string $highest): string
    {
        $limit = min(strlen($lowest), strlen($highest));
        $shared = 0;
        while ($shared < $limit && $lowest[$shared] === $highest[$shared]) {
            $shared++;
        }
        $lastSeparator = strrpos(substr($lowest, 0, $shared), '/');

        return $lastSeparator === false || $lastSeparator === 0
            ? ''
            : substr($lowest, 0, $lastSeparator);
    }

    /** Walk $candidate up until it is an ancestor of (or equal to) $parent. */
    private function narrowToCommonAncestor(string $candidate, string $parent): string
    {
        while ($candidate !== '' && !PathNormalizer::isAncestorOrEqualOnDisk($candidate, $parent)) {
            $candidate = PathNormalizer::normalize(dirname($candidate));
        }

        return $candidate;
    }

    /** Basename of a folder path, tolerant of trailing separators and mixed slashes. */
    public function folderBasename(string $folderPath): string
    {
        return basename(PathNormalizer::normalize($folderPath));
    }
}
