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
 * Files is the selection as the table filters it. Folders widens it to the folders the
 * selection is in, and only at a title folder or below. Titles widens it to every live file
 * of each title it touches, and ignores the filters, because a title is deleted whole.
 *
 * @phpstan-type Resolution array{all: array{ids: list<int>, count: int, hash: string}, shown: array{ids: list<int>, count: int, hash: string}, hidden: array{count: int, sample: list<string>}, untracked: array{checked: bool, count: int, complete: bool}, paths: list<string>}
 * @phpstan-import-type Answer from MediaManagerUpdateOptionsResolver
 * @phpstan-import-type AskAnswer from AskConnectionsOptionsResolver
 * @phpstan-type TitleRow array{id: int, name: string, path: string, fileCount: int, selectedCount: int}
 * @phpstan-type Description array{
 *     mode: string,
 *     files: array{resolution: Resolution, reason: string, ask: AskAnswer, unmonitor: Answer},
 *     folders: array{folders: list<string>, resolution: Resolution|null, reason: string, ask: AskAnswer, unmonitor: Answer},
 *     titles: array{titles: list<TitleRow>, fileIds: list<int>, hash: string, outside: int, reason: string, removal: Answer, ask: AskAnswer}
 * }
 */
final class SelectionTrashDialog
{
    /** The titles the dialog lists by name. The count and the run cover all of them. */
    public const int TITLE_PREVIEW_LIMIT = 50;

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

        $filesResult = $this->resolver->resolve($request, $files, $folders, $includeUntracked);
        if ($filesResult->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($filesResult))->withCause($filesResult);
        }
        /** @var Resolution $filesResolution */
        $filesResolution = $filesResult->getValue();

        $folderRoots = self::minimalRoots([
            ...$folders,
            ...array_map(static fn(string $path): string => dirname($path), $filesResolution['paths']),
        ]);
        $foldersReason = $this->foldersReason($folderRoots);
        $foldersResolution = null;
        if ($foldersReason === '') {
            $foldersResult = $this->resolver->resolve($request, [], $folderRoots, $includeUntracked);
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

        $titleIdsResult = $this->mediaFileRepository->collectTitleIdsForFiles($filesResolution['all']['ids']);
        if ($titleIdsResult->isFailure()) {
            return self::titlesUnread($titleIdsResult);
        }
        $titlesResult = $this->titles([...$titleIds, ...Cast::toPositiveIntList($titleIdsResult->getValue())], $filesResolution['all']['ids']);
        if ($titlesResult->isFailure()) {
            return self::titlesUnread($titlesResult);
        }
        $titles = $titlesResult->getValue();

        $filesAnswers = $this->askConnectionsOptions->resolveWithUnmonitor($filesResolution['paths']);
        $foldersAnswers = $foldersResolution === null
            ? $filesAnswers
            : $this->askConnectionsOptions->resolveWithUnmonitor($foldersResolution['paths']);
        $titlePaths = array_values(array_filter(array_column($titles['titles'], 'path'), static fn(string $path): bool => $path !== ''));

        $titlesReason = $titles['titles'] === [] ? 'No file in this selection belongs to a title.' : '';
        $filesReason = $filesResolution['all']['count'] > 0 ? '' : 'No file in this selection is in the library.';
        $reasons = ['files' => $filesReason, 'folders' => $foldersReason, 'titles' => $titlesReason];

        return Result::successWithArray([
            'mode' => self::openingMode($reasons, $requestedMode, $fileIds, $folders, $titleIds),
            'files' => [
                'resolution' => $filesResolution,
                'reason' => $filesReason,
                'ask' => $filesAnswers['ask'],
                'unmonitor' => $filesAnswers['unmonitor'],
            ],
            'folders' => [
                'folders' => $folderRoots,
                'resolution' => $foldersResolution,
                'reason' => $foldersReason,
                'ask' => $foldersAnswers['ask'],
                'unmonitor' => $foldersAnswers['unmonitor'],
            ],
            'titles' => $titles + [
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
        $fileCount = $description['files']['resolution']['all']['count'];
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
                    'help' => 'Moves the selected files to the trash.',
                    'sourceLabel' => CountFormatter::withNoun($fileCount, 'file', 'files'),
                ],
                [
                    'value' => 'folders',
                    'label' => 'Folders',
                    'enabled' => $description['folders']['reason'] === '',
                    'reason' => $description['folders']['reason'],
                    'help' => 'Moves every library file in the folders the selection is in to the trash.',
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
     * The files each mode covers, which is 0 for a mode that cannot run.
     *
     * @param array<string, mixed> $description From {@see describe()}.
     * @return array{files: int, folders: int, titles: int}
     */
    public static function fileCounts(array $description): array
    {
        $covered = static function (string $mode) use ($description): int {
            $resolution = (array) (((array) ($description[$mode] ?? []))['resolution'] ?? []);

            return Cast::toInt(((array) ($resolution['all'] ?? []))['count'] ?? 0);
        };

        return [
            'files'   => $covered('files'),
            'folders' => $covered('folders'),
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
     *
     * @param list<int> $titleIds
     * @param list<int> $selectedFileIds
     * @return Result<array{titles: list<TitleRow>, fileIds: list<int>, hash: string, outside: int}>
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
                'id' => $titleId,
                'name' => $name !== '' ? $name : basename(PathNormalizer::normalize($path)),
                'path' => $path,
                'fileCount' => count($liveIds),
                'selectedCount' => $selectedCount,
            ];
        }
        usort($rows, static fn(array $left, array $right): int => strnatcasecmp($left['name'], $right['name']));
        $fileIds = array_keys($covered);
        sort($fileIds);

        return Result::successWithArray([
            'titles' => $rows,
            'fileIds' => $fileIds,
            'hash' => SelectionHash::ofIds($fileIds),
            'outside' => count(array_diff_key($selected, $covered)),
        ]);
    }

    /**
     * The asked-for mode when it can run, else the one the selection reads as. A selection that
     * reads as a mode that cannot run opens on the first that can, or on its own when none can,
     * so the dialog says why in the selection's own terms.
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
