<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Logging\LogCategory;
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerUpdateOptionsResolver;
use App\MediaServer\Notify\AskConnectionsOptionsResolver;
use App\Web\Http\Request;

/**
 * Describes the Delete dialog's Files, Folders and Titles modes for one selection.
 *
 * Files is exactly the checked files the table shows, and never a file its filters hide, so a
 * folder whose files the filters hide in part stands for the files the table shows of it.
 * Folders widens the selection to the folders it is in, only at a title folder or below, and
 * takes every file those folders hold, the hidden ones included. Titles widens it to every live
 * file of each title it touches, and ignores the filters, because a title is deleted whole.
 *
 * @phpstan-import-type Resolution from SelectionTrashResolver
 * @phpstan-import-type Listing from SelectionFileListing
 * @phpstan-import-type Answer from MediaManagerUpdateOptionsResolver
 * @phpstan-import-type AskAnswer from AskConnectionsOptionsResolver
 * @phpstan-import-type ListingEntry from SelectionFileListing
 * @phpstan-import-type ListingGroup from SelectionFileListing
 * @phpstan-type TitleRow array{id: int, name: string, path: string, fileCount: int, selectedCount: int, groups: list<ListingGroup>}
 * @phpstan-type Description array{
 *     mode: string,
 *     files: array{resolution: Resolution, listing: Listing, reason: string, ask: AskAnswer, unmonitor: Answer},
 *     folders: array{folders: list<string>, resolution: Resolution|null, listing: Listing, hiddenNote: string, reason: string, ask: AskAnswer, unmonitor: Answer},
 *     titles: array{titles: list<TitleRow>, fileIds: list<int>, hash: string, outside: int, more: int, reason: string, removal: Answer, ask: AskAnswer}
 * }
 */
final class SelectionTrashDialog
{
    /**
     * The dialog's answer when a read of the selection's titles or of their files failed. It
     * offers nothing to run, because a title it could not read would drop from the list, and
     * Delete Title deletes the titles listed.
     */
    public const string TITLES_UNREAD = 'The database did not answer, so the titles could not be read. Nothing was changed.';

    public function __construct(
        private readonly SelectionTrashResolver $resolver,
        private readonly MediaFileRepository $mediaFileRepository,
        private readonly MediaIdentityRepository $identityRepository,
        private readonly TitlePathResolver $titlePathResolver,
        private readonly MediaManagerUpdateOptionsResolver $mediaManagerOptions,
        private readonly AskConnectionsOptionsResolver $askConnectionsOptions,
    ) {}

    /**
     * Resolves every mode once. A title id in the selection stands for its live files.
     *
     * The table's filters are asked once which of the files the dialog lists they show: the
     * selected files, the files of the folders Folders mode can take, and the files of the
     * titles Titles mode lists. Each mode, its fold, and its counts read that one answer, because
     * each question reads the filter again, which took about 1.9 seconds on a large library
     * with Also Show on.
     *
     * A failed read of the titles or of their files is {@see self::TITLES_UNREAD} for the whole
     * dialog, while a title that holds no live file is left out of the list as before.
     *
     * @param list<int> $fileIds
     * @param list<string> $folders
     * @param list<int> $titleIds
     * @return Result<Description>
     */
    public function describe(Request $request, array $fileIds, array $folders, array $titleIds, string $requestedMode, bool $includeUntracked): Result
    {
        $files = $fileIds;
        if ($titleIds !== []) {
            $titleFiles = $this->mediaFileRepository->findLiveFileIdsByTitleIds($titleIds);
            if ($titleFiles->isFailure()) {
                return self::titlesUnread($titleFiles);
            }
            $files = array_values(array_unique([...$fileIds, ...$titleFiles->getValue()]));
        }

        $liveResult = $this->resolver->liveFiles($files, $folders);
        if ($liveResult->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($liveResult))->withCause($liveResult);
        }
        /** @var array<int, string> $live */
        $live = $liveResult->getValue();
        $liveIds = array_keys($live);

        $titleIdsResult = $this->mediaFileRepository->collectTitleIdsForFiles($liveIds);
        if ($titleIdsResult->isFailure()) {
            return self::titlesUnread($titleIdsResult);
        }
        $titlesResult = $this->titles([...$titleIds, ...Cast::toPositiveIntList($titleIdsResult->getValue())], $liveIds);
        if ($titlesResult->isFailure()) {
            return self::titlesUnread($titlesResult);
        }
        $titles = $titlesResult->getValue();

        // Folders mode takes the folders of the files the filters show, which are among the
        // folders of every selected file, and a folder above a title is never taken.
        $askedFolders = self::minimalRoots([
            ...$folders,
            ...array_filter(
                array_unique(array_map(static fn(string $path): string => dirname($path), $live)),
                fn(string $folder): bool => $this->titlePathResolver->isTitleOrBelowPath($folder),
            ),
        ]);
        $shownResult = $this->resolver->shown($request, array_values(array_unique([...$files, ...array_merge([], ...$titles['idsByTitle'])])), $askedFolders);
        if ($shownResult->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($shownResult))->withCause($shownResult);
        }
        /** @var array<int, true> $shown */
        $shown = $shownResult->getValue();

        $filesResult = $this->resolver->resolve($request, $files, $folders, $includeUntracked, $shown);
        if ($filesResult->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($filesResult))->withCause($filesResult);
        }
        /** @var Resolution $filesResolution */
        $filesResolution = $filesResult->getValue();

        $folderRoots = self::minimalRoots([
            ...$folders,
            ...array_map(static fn(string $path): string => dirname($path), $filesResolution['shownPaths']),
        ]);
        $foldersReason = $this->foldersReason($folderRoots);
        $foldersResolution = null;
        if ($foldersReason === '') {
            $foldersResult = $this->resolver->resolve($request, [], $folderRoots, $includeUntracked, self::coversAll($askedFolders, $folderRoots) ? $shown : null);
            if ($foldersResult->isFailure()) {
                return Result::runtimeFailure(ReaderMessage::of($foldersResult))->withCause($foldersResult);
            }
            /** @var Resolution $foldersResolution */
            $foldersResolution = $foldersResult->getValue();
            $foldersReason = match (true) {
                $foldersResolution['all']['count'] > 0 => '',
                count($folderRoots) === 1 => 'No file in this folder is in the library.',
                default => 'No file in these folders is in the library.',
            };
        }

        $listingResult = $this->titlesListing($request, $titles['titles'], $titles['idsByTitle'], $filesResolution['entries'], $shown);
        if ($listingResult->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($listingResult))->withCause($listingResult);
        }
        $listing = $listingResult->getValue();
        $titleRows = [];
        foreach ($titles['titles'] as $index => $row) {
            $titleRows[] = $row + ['groups' => $listing['sections'][$index] ?? []];
        }

        $filesAnswers = $this->askConnectionsOptions->resolveWithUnmonitor($filesResolution['shownPaths']);
        $foldersAnswers = $foldersResolution === null
            ? $filesAnswers
            : $this->askConnectionsOptions->resolveWithUnmonitor($foldersResolution['paths']);
        $titlePaths = array_values(array_filter(array_column($titles['titles'], 'path'), static fn(string $path): bool => $path !== ''));

        $titlesReason = $titles['titles'] === [] ? 'No file in this selection belongs to a title.' : '';
        $filesReason = match (true) {
            $filesResolution['all']['count'] === 0 => 'No file in this selection is in the library.',
            $filesResolution['shown']['count'] === 0 => 'The filters hide every file in this selection.',
            default => '',
        };
        $reasons = ['files' => $filesReason, 'folders' => $foldersReason, 'titles' => $titlesReason];
        // A folder is whole only when the table shows every file it holds, so a selection of
        // folders the filters show part of reads as the files the table shows.
        $wholeFolders = $filesResolution['hidden']['count'] === 0;

        return Result::successWithArray([
            'mode' => self::openingMode($reasons, $requestedMode, $fileIds, $wholeFolders ? $folders : [], $titleIds),
            'files' => [
                'resolution' => $filesResolution,
                'listing' => SelectionFileListing::of(array_values(array_filter($filesResolution['entries'], static fn(array $entry): bool => !$entry['hidden']))),
                'reason' => $filesReason,
                'ask' => $filesAnswers['ask'],
                'unmonitor' => $filesAnswers['unmonitor'],
            ],
            'folders' => [
                'folders' => $folderRoots,
                'resolution' => $foldersResolution,
                'listing' => SelectionFileListing::of($foldersResolution['entries'] ?? []),
                'hiddenNote' => SelectionFileListing::hiddenSentence(count($folderRoots), SelectionFileListing::kindCounts($foldersResolution['hidden']['paths'] ?? [])),
                'reason' => $foldersReason,
                'ask' => $foldersAnswers['ask'],
                'unmonitor' => $foldersAnswers['unmonitor'],
            ],
            'titles' => [
                'titles' => $titleRows,
                'fileIds' => $titles['fileIds'],
                'hash' => $titles['hash'],
                'outside' => $titles['outside'],
                'more' => $listing['more'],
                'reason' => $titlesReason,
                'removal' => $this->mediaManagerOptions->resolveRemoval($titlePaths),
                'ask' => $this->askConnectionsOptions->resolveMediaServers($titlePaths),
            ],
        ]);
    }

    /**
     * The Files, Folders and Titles options of the shared mode switch.
     *
     * @param Description $description
     * @return array{mode: string, options: list<array{value: string, label: string, enabled: bool, reason: string, help: string, sourceLabel: string}>}
     */
    public static function modeSwitch(array $description): array
    {
        $fileCount = $description['files']['resolution']['shown']['count'];
        $folders = $description['folders']['folders'];
        $titles = $description['titles']['titles'];

        return [
            'mode' => $description['mode'],
            'options' => [
                [
                    'value' => 'files',
                    'label' => 'Files',
                    'enabled' => $description['files']['reason'] === '',
                    'reason' => $description['files']['reason'],
                    'help' => 'Moves the selected files the table shows to the trash, and no file the filters hide.',
                    'sourceLabel' => CountFormatter::withNoun($fileCount, 'file', 'files'),
                ],
                [
                    'value' => 'folders',
                    'label' => 'Folders',
                    'enabled' => $description['folders']['reason'] === '',
                    'reason' => $description['folders']['reason'],
                    'help' => 'Moves every library file in the folders the selection is in to the trash, the files the filters hide included.',
                    'sourceLabel' => count($folders) === 1 ? basename($folders[0]) : CountFormatter::withNoun(count($folders), 'folder', 'folders'),
                ],
                [
                    'value' => 'titles',
                    'label' => 'Titles',
                    'enabled' => $description['titles']['reason'] === '',
                    'reason' => $description['titles']['reason'],
                    'help' => 'Moves every file of each title the selection touches to the trash.',
                    'sourceLabel' => count($titles) === 1 ? $titles[0]['name'] : CountFormatter::withNoun(count($titles), 'title', 'titles'),
                ],
            ],
        ];
    }

    /**
     * The files each mode covers, which is 0 for a mode that cannot run. Files covers the files
     * the table shows, and Folders every file of its folders.
     *
     * @param array<string, mixed> $description From {@see describe()}.
     * @return array{files: int, folders: int, titles: int}
     */
    public static function fileCounts(array $description): array
    {
        $covered = static function (string $mode, string $part) use ($description): int {
            $resolution = (array) (((array) ($description[$mode] ?? []))['resolution'] ?? []);

            return Cast::toInt(((array) ($resolution[$part] ?? []))['count'] ?? 0);
        };

        return [
            'files'   => $covered('files', 'shown'),
            'folders' => $covered('folders', 'all'),
            'titles'  => count((array) (((array) ($description['titles'] ?? []))['fileIds'] ?? [])),
        ];
    }

    /** @return 'files'|'folders'|'titles'|'' */
    public static function normalizeMode(string $mode): string
    {
        return match (strtolower(trim($mode))) {
            'files' => 'files',
            'folders' => 'folders',
            'titles' => 'titles',
            default => '',
        };
    }

    /**
     * Why Folders cannot run, or empty. A folder above a title would trash other titles.
     *
     * @param list<string> $roots
     */
    private function foldersReason(array $roots): string
    {
        if ($roots === []) {
            return 'No folder holds this selection.';
        }
        foreach ($roots as $root) {
            if (!$this->titlePathResolver->isTitleOrBelowPath($root)) {
                return 'A selected item sits above a title folder, so a folder would hold other titles.';
            }
        }

        return '';
    }

    /**
     * {@see self::TITLES_UNREAD} for a read that failed, with the read as its cause.
     *
     * @param Result<mixed> $read
     * @return Result<never>
     */
    private static function titlesUnread(Result $read): Result
    {
        return Result::databaseFailure(self::TITLES_UNREAD)
            ->withFailureReason(MessageAudience::Reader)
            ->withCategory(LogCategory::forClass(self::class))
            ->withCause($read);
    }

    /**
     * Each title with its live files, and the selected files no title holds. A title that is
     * gone or holds no live file is left out, and a read that failed fails the whole answer.
     * `idsByTitle` holds each listed title's live files, in the order of `titles`.
     *
     * @param list<int> $titleIds
     * @param list<int> $selectedFileIds
     * @return Result<array{titles: list<array{id: int, name: string, path: string, fileCount: int, selectedCount: int}>, idsByTitle: list<list<int>>, fileIds: list<int>, hash: string, outside: int}>
     */
    private function titles(array $titleIds, array $selectedFileIds): Result
    {
        $titleIds = array_values(array_unique($titleIds));
        $known = $this->identityRepository->findTitleNamesByIds($titleIds);
        if ($known->isFailure()) {
            return $known;
        }
        $selected = array_fill_keys($selectedFileIds, true);
        $covered = [];
        $rows = [];
        foreach ($titleIds as $titleId) {
            $title = $known->getValue()[$titleId] ?? null;
            if ($title === null) {
                continue;
            }
            $liveRead = $this->mediaFileRepository->findLiveFileIdsByTitleIds([$titleId]);
            if ($liveRead->isFailure()) {
                return $liveRead;
            }
            $liveIds = $liveRead->getValue();
            if ($liveIds === []) {
                continue;
            }
            $selectedCount = 0;
            foreach ($liveIds as $id) {
                $covered[$id] = true;
                $selectedCount += isset($selected[$id]) ? 1 : 0;
            }
            $path = $title['title_path'];
            $name = $title['title'];
            $rows[] = [
                'row' => [
                    'id' => $titleId,
                    'name' => $name !== '' ? $name : basename(PathNormalizer::normalize($path)),
                    'path' => $path,
                    'fileCount' => count($liveIds),
                    'selectedCount' => $selectedCount,
                ],
                'ids' => $liveIds,
            ];
        }
        usort($rows, static fn(array $left, array $right): int => strnatcasecmp($left['row']['name'], $right['row']['name']));
        $fileIds = array_keys($covered);
        sort($fileIds);

        return Result::successWithArray([
            'titles' => array_column($rows, 'row'),
            'idsByTitle' => array_column($rows, 'ids'),
            'fileIds' => $fileIds,
            'hash' => SelectionHash::ofIds($fileIds),
            'outside' => count(array_diff_key($selected, $covered)),
        ]);
    }

    /**
     * The Titles fold: each title's files grouped by folder, with the ones the table's filters
     * hide marked, and the fold's limit counted across every title. A file the Files resolution
     * already read keeps its answer, so a title selection reads its files once.
     *
     * @param list<array{id: int, name: string, path: string, fileCount: int, selectedCount: int}> $titles
     * @param list<list<int>> $idsByTitle Each title's live files, in the order of `$titles`.
     * @param list<array{id: int, path: string, hidden: bool}> $knownEntries
     * @param array<int, true> $shown The files the filters show, which holds every title's files.
     * @return Result<array{sections: list<list<ListingGroup>>, more: int}>
     */
    private function titlesListing(Request $request, array $titles, array $idsByTitle, array $knownEntries, array $shown): Result
    {
        /** @var array<int, ListingEntry> $entryOf */
        $entryOf = [];
        foreach ($knownEntries as $entry) {
            $entryOf[$entry['id']] = ['path' => $entry['path'], 'hidden' => $entry['hidden']];
        }
        $unread = array_values(array_diff(array_merge([], ...$idsByTitle), array_keys($entryOf)));
        if ($unread !== []) {
            $read = $this->resolver->resolve($request, $unread, [], false, $shown);
            if ($read->isFailure()) {
                return $read;
            }
            foreach ($read->getValue()['entries'] as $entry) {
                $entryOf[$entry['id']] = ['path' => $entry['path'], 'hidden' => $entry['hidden']];
            }
        }

        $sections = [];
        foreach (array_keys($titles) as $index) {
            $entries = [];
            foreach ($idsByTitle[$index] ?? [] as $id) {
                if (isset($entryOf[$id])) {
                    $entries[] = $entryOf[$id];
                }
            }
            $sections[] = $entries;
        }

        return Result::successWithArray(SelectionFileListing::ofSections($sections));
    }

    /**
     * The asked-for mode when it can run, else the one the selection reads as. A selection that
     * reads as a mode that cannot run opens on the first that can, or on its own when none can,
     * so the dialog says why in the selection's own terms. A selection reads as Folders only
     * when it is whole folders, so the caller passes no folder for one the filters show part of.
     *
     * @param array{files: string, folders: string, titles: string} $reasons Why each mode cannot run, or empty.
     * @param list<int> $fileIds
     * @param list<string> $folders
     * @param list<int> $titleIds
     * @return 'files'|'folders'|'titles'
     */
    private static function openingMode(array $reasons, string $requestedMode, array $fileIds, array $folders, array $titleIds): string
    {
        $requested = self::normalizeMode($requestedMode);
        if ($requested !== '' && $reasons[$requested] === '') {
            return $requested;
        }
        $readsAs = match (true) {
            $titleIds !== [] && $fileIds === [] && $folders === [] => 'titles',
            $fileIds === [] && $folders !== [] => 'folders',
            default => 'files',
        };
        if ($reasons[$readsAs] === '') {
            return $readsAs;
        }
        foreach (['files', 'folders', 'titles'] as $mode) {
            if ($reasons[$mode] === '') {
                return $mode;
            }
        }

        return $readsAs;
    }

    /**
     * Whether every one of `$folders` lies in one of `$asked`, so the answer asked about `$asked`
     * holds their files.
     *
     * @param list<string> $asked
     * @param list<string> $folders
     */
    private static function coversAll(array $asked, array $folders): bool
    {
        foreach ($folders as $folder) {
            if (!array_any($asked, static fn(string $root): bool => PathNormalizer::isAncestorOrEqualOnDisk($root, $folder))) {
                return false;
            }
        }

        return true;
    }

    /**
     * The given folders without any that another one holds.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    private static function minimalRoots(array $paths): array
    {
        $normalized = array_values(array_unique(array_filter(
            array_map(static fn(string $path): string => PathNormalizer::normalize($path), $paths),
            static fn(string $path): bool => $path !== '' && $path !== '.',
        )));
        usort($normalized, static fn(string $left, string $right): int => strlen($left) <=> strlen($right));

        $roots = [];
        foreach ($normalized as $path) {
            foreach ($roots as $root) {
                if (PathNormalizer::isAncestorOrEqualOnDisk($root, $path)) {
                    continue 2;
                }
            }
            $roots[] = $path;
        }
        sort($roots, SORT_NATURAL | SORT_FLAG_CASE);

        return $roots;
    }
}
