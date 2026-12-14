<?php

declare(strict_types=1);

namespace App\Library\Services;

use App\Config\Loading\ConfigNormalizer;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\TaskTargetRefusalList;
use App\Library\Libraries\LibraryRepository;

/**
 * Turns a task target outside every library into a work folder, and removes one.
 *
 * A launch asks {@see foldersToCreate()} while it can still refuse, and calls {@see create()}
 * once nothing else will, so a refused launch leaves no work folder behind. The nesting rules
 * and the entry's shape are in docs/LIBRARY_ACCESS.md "Tasks outside libraries".
 *
 * It reads config.json through {@see LibraryRegistry} and nothing is memoized, because under
 * FrankenPHP worker mode a work folder added since boot has to be visible to the next launch.
 */
class WorkFolderService
{
    /** The id a work folder takes when its folder name leaves nothing a config key can hold. */
    private const string FALLBACK_ID = 'work-folder';

    public function __construct(
        private readonly LibraryRegistry          $libraryRegistry,
        private readonly TaskTargetRefusalList    $refusalList,
        private readonly LibraryConfigSyncService $libraryConfigSyncService,
        private readonly LibraryRepository        $libraryRepository,
        private readonly LoggerInterface          $logger,
        private readonly ResultHandler            $resultHandler,
        private readonly UnreachableRootGuard $rootGuard,
    ) {}

    /**
     * The folders that become work folders for a launch naming $outsideTargets, or the
     * sentence refusing the first target that may not become one.
     *
     * A target inside an existing work folder reuses it and adds nothing. A file target's
     * folder is its parent directory. Nested new folders collapse into the outermost one.
     *
     * @param list<string> $outsideTargets paths outside every library
     * @return Result<list<string>> normalized folder paths, outermost first
     */
    public function foldersToCreate(array $outsideTargets): Result
    {
        $libraries = $this->libraryRegistry->getLibraries();
        $workFolders = $this->libraryRegistry->getWorkFolders();

        $folders = [];
        foreach ($outsideTargets as $target) {
            $folderResult = $this->folderFor($target);
            if ($folderResult->isFailure()) {
                return $folderResult;
            }
            $folder = $folderResult->getValue();

            if (self::owningWorkFolder($folder, $workFolders) !== null) {
                continue;
            }

            $overlap = self::overlapRefusal($folder, $libraries, $workFolders);
            if ($overlap !== null) {
                return Result::invalidArgumentFailure($overlap, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }

            $folders[] = $folder;
        }
        $held = $folders === [] ? null : $this->libraryConfigSyncService->heldRefusal(LibraryWriteOrigin::ConfigFile);
        if ($held !== null) {
            return $held;
        }

        return Result::successWithArray(self::outermost($folders), '', LogLevel::Debug);
    }

    /**
     * Writes a work folder for each of $folders into config.json and the tables.
     *
     * @param list<string> $folders what {@see foldersToCreate()} answered
     * @return Result<list<Library>> the work folders created
     */
    public function create(array $folders): Result
    {
        if ($folders === []) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }

        $entriesResult = $this->entriesFor($folders);
        if ($entriesResult->isFailure()) {
            return $entriesResult;
        }

        $createdResult = $this->libraryConfigSyncService->addWorkFolders($entriesResult->getValue())->log($this->resultHandler, __METHOD__);
        if ($createdResult->isFailure()) {
            return $createdResult;
        }

        foreach ($createdResult->getValue() as $workFolder) {
            $this->logger->info(
                'Created the work folder "' . LogText::name($workFolder->name) . '" at ' . self::pathOf($workFolder) . '.',
                LogCategory::forClass(self::class),
            );
        }

        return $createdResult;
    }

    /**
     * What a launch on $target would run in, answered before anything is written, so the
     * browser can name the folder that becomes a work folder.
     *
     * The status is `library` when a library holds the target, `work_folder` when an existing
     * work folder does, and `create` when the launch would create one. A target that may not
     * become a work folder is the failure, carrying the sentence the launch refuses with.
     *
     * @return Result<array{status: string, name: string, path: string}>
     */
    public function preview(string $target): Result
    {
        $candidate = PathNormalizer::collapseTraversal($target);
        if ($candidate === '') {
            return Result::invalidArgumentFailure('Choose a folder.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            foreach ($library->paths as $path) {
                if (PathNormalizer::isAncestorOrEqualOnDisk($path->path, $candidate)) {
                    return Result::successWithArray(['status' => 'library', 'name' => $library->name, 'path' => $path->path], '', LogLevel::Debug);
                }
            }
        }

        $foldersResult = $this->foldersToCreate([$target]);
        if ($foldersResult->isFailure()) {
            return $foldersResult;
        }
        $folder = $foldersResult->getValue()[0] ?? null;
        if ($folder === null) {
            $workFolders = $this->libraryRegistry->getWorkFolders();
            $owner = self::owningWorkFolder($candidate, $workFolders)
                ?? self::owningWorkFolder(PathNormalizer::collapseTraversal(dirname($candidate)), $workFolders);

            return Result::successWithArray([
                'status' => 'work_folder',
                'name'   => $owner === null ? '' : $owner->name,
                'path'   => $owner === null ? '' : self::pathOf($owner),
            ], '', LogLevel::Debug);
        }

        $entriesResult = $this->entriesFor([$folder]);
        if ($entriesResult->isFailure()) {
            return $entriesResult;
        }
        $entry = $entriesResult->getValue()[0] ?? [];

        return Result::successWithArray(['status' => 'create', 'name' => Cast::toString($entry['name'] ?? ''), 'path' => $folder], '', LogLevel::Debug);
    }

    /**
     * The config.json entries for $folders, each with an id and a name no row holds.
     *
     * @param list<string> $folders
     * @return Result<list<array<string, mixed>>>
     */
    private function entriesFor(array $folders): Result
    {
        $takenResult = $this->libraryRepository->listTakenKeysAndNames()->log($this->resultHandler, __METHOD__);
        if ($takenResult->isFailure()) {
            return $takenResult;
        }

        $takenIds = [];
        $takenNames = [];
        foreach ($takenResult->getValue() as $row) {
            $takenIds[strtolower($row['config_key'])] = true;
            $takenNames[mb_strtolower($row['name'], 'UTF-8')] = true;
        }
        foreach ($this->libraryRegistry->getLibrariesAndWorkFolders() as $existing) {
            $takenIds[strtolower($existing->id)] = true;
            $takenNames[mb_strtolower($existing->name, 'UTF-8')] = true;
        }

        $entries = [];
        foreach ($folders as $folder) {
            $baseName = basename($folder);
            $baseName = $baseName === '' ? $folder : $baseName;

            $id = self::unique(ConfigNormalizer::sanitizeKey($baseName) ?: self::FALLBACK_ID, $takenIds, '-');
            $name = self::unique($baseName, $takenNames, ' ');
            $takenIds[strtolower($id)] = true;
            $takenNames[mb_strtolower($name, 'UTF-8')] = true;

            $entries[] = self::entry($id, $name, $folder);
        }

        return Result::successWithArray($entries, '', LogLevel::Debug);
    }

    /**
     * The folder of the work folder $id, which Purge Scanned Data purges before it removes the
     * work folder, refused when no work folder has that ID or while a removal of libraries is
     * held.
     *
     * The purge runs first, so a failed purge leaves the work folder listed for the user to
     * remove again, and a removed work folder never leaves rows behind it. It purges by the
     * work folder's one path, which removes the rows a purge of the library would, because
     * nothing nests in a work folder. The path range reads an index where the library affinity
     * reads every file: 1 ms against 7 s on a 710,000-row library, measured 2026-09-30.
     *
     * @return Result<string>
     */
    public function removalPath(string $id): Result
    {
        $path = '';
        foreach ($this->libraryRegistry->getWorkFolders() as $candidate) {
            if ($candidate->id === $id) {
                $path = self::pathOf($candidate);
                break;
            }
        }
        if ($path === '') {
            return Result::invalidArgumentFailure('No work folder has the ID ' . $id . '.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        // Asked before the purge, which cannot be undone when the save after it is refused.
        $held = $this->libraryConfigSyncService->heldRefusal(LibraryWriteOrigin::ConfigFile);

        return $held ?? Result::successWithString($path, '', LogLevel::Debug);
    }

    /**
     * Removes the work folder $id from config.json and the tables, once Purge Scanned Data has
     * purged its rows. The files on disk stay.
     *
     * @return Result<null>
     */
    public function forget(string $id): Result
    {
        $held = $this->libraryConfigSyncService->heldRefusal(LibraryWriteOrigin::ConfigFile);
        if ($held !== null) {
            return $held;
        }

        return $this->libraryConfigSyncService->removeWorkFolder($id)->log($this->resultHandler, __METHOD__);
    }

    /**
     * The folder a target stands for, refused when the refusal list or the disk says no.
     *
     * The target is asked about before the filesystem is, so a filesystem root is refused
     * without a stat.
     *
     * @return Result<string>
     */
    private function folderFor(string $target): Result
    {
        $refusal = $this->refusalList->refusal($target);
        if ($refusal !== null) {
            return Result::invalidArgumentFailure($refusal, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $collapsed = PathNormalizer::collapseTraversal($target);
        // One stat, asked from a child on a share, so a launch never waits on a silent share.
        $stat = $this->rootGuard->stat($collapsed);
        if ($stat === null) {
            return Result::fileSystemFailure(
                'A task cannot run on ' . $target . ' now, because the drive that holds it is not answering.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }
        if ($stat !== false && $stat['type'] === 'dir') {
            return Result::successWithString($collapsed, '', LogLevel::Debug);
        }
        if ($stat === false || $stat['type'] !== 'file') {
            return Result::invalidArgumentFailure(
                'A task cannot run on ' . $target . ', because it does not exist on this machine.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $folder = PathNormalizer::collapseTraversal(dirname($collapsed));
        $refusal = $this->refusalList->refusal($folder);
        if ($refusal !== null) {
            return Result::invalidArgumentFailure($refusal, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString($folder, '', LogLevel::Debug);
    }

    /**
     * The sentence refusing $folder because it overlaps a library or holds a work folder,
     * or null when it overlaps neither.
     *
     * @param list<Library> $libraries
     * @param list<Library> $workFolders
     */
    private static function overlapRefusal(string $folder, array $libraries, array $workFolders): ?string
    {
        foreach ($libraries as $library) {
            foreach ($library->paths as $path) {
                if (PathNormalizer::isAncestorOrEqualOnDisk($path->path, $folder)) {
                    return 'A task cannot run on ' . $folder . ' as a work folder, because it is inside the library "' . $library->name . '" at ' . $path->path . '.';
                }
                if (PathNormalizer::isAncestorOrEqualOnDisk($folder, $path->path)) {
                    return 'A task cannot run on ' . $folder . ', because it holds the library "' . $library->name . '" at ' . $path->path . '. Run it on the library, or on a folder beside it.';
                }
            }
        }

        $held = [];
        foreach ($workFolders as $workFolder) {
            $path = self::pathOf($workFolder);
            if (PathNormalizer::isAncestorOrEqualOnDisk($folder, $path)) {
                $held[] = '"' . $workFolder->name . '" at ' . $path;
            }
        }
        if ($held !== []) {
            return 'A task cannot run on ' . $folder . ', because it holds the '
                . CountFormatter::noun(count($held), 'work folder', 'work folders') . ' ' . implode(', ', $held) . '. Remove '
                . (count($held) === 1 ? 'it' : 'them') . ' first.';
        }

        return null;
    }

    /**
     * The work folder $folder sits in or equals, or null.
     *
     * @param list<Library> $workFolders
     */
    private static function owningWorkFolder(string $folder, array $workFolders): ?Library
    {
        foreach ($workFolders as $workFolder) {
            $path = self::pathOf($workFolder);
            if ($path !== '' && PathNormalizer::isAncestorOrEqualOnDisk($path, $folder)) {
                return $workFolder;
            }
        }

        return null;
    }

    /**
     * $folders without duplicates and without a folder inside another one of them.
     *
     * @param list<string> $folders
     * @return list<string>
     */
    private static function outermost(array $folders): array
    {
        usort($folders, static fn(string $a, string $b): int => strlen($a) <=> strlen($b));

        $kept = [];
        foreach ($folders as $folder) {
            foreach ($kept as $outer) {
                if (PathNormalizer::isAncestorOrEqualOnDisk($outer, $folder)) {
                    continue 2;
                }
            }
            $kept[] = $folder;
        }

        return $kept;
    }

    /**
     * $candidate, or $candidate with the first free number appended.
     *
     * @param array<string, true> $taken lowercased values already in use
     */
    private static function unique(string $candidate, array $taken, string $separator): string
    {
        $value = $candidate;
        for ($suffix = 2; isset($taken[mb_strtolower($value, 'UTF-8')]); $suffix++) {
            $value = $candidate . $separator . $suffix;
        }

        return $value;
    }

    /**
     * The config.json entry of a new work folder. docs/LIBRARY_ACCESS.md "The entry" gives
     * each value its reason.
     *
     * @return array<string, mixed>
     */
    private static function entry(string $id, string $name, string $folder): array
    {
        return [
            'id'          => $id,
            'name'        => $name,
            'description' => '',
            'kind'        => LibraryKind::WorkFolder->value,
            'paths'       => [[
                'path'            => $folder,
                'media_type'      => 'unknown',
                'title_depth'     => 1,
                'connection_id'   => null,
                'inotify_enabled' => false,
                'media_servers'   => [],
            ]],
        ];
    }

    /** The one path of a work folder. */
    private static function pathOf(Library $workFolder): string
    {
        $paths = array_map(static fn(LibraryPath $path): string => $path->path, $workFolder->paths);

        return $paths[0] ?? '';
    }
}
