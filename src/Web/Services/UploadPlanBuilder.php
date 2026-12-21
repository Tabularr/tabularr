<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\AppFileBoundary;
use App\Core\Files\DiskOps;
use App\Core\Files\FileTypeService;
use App\Core\Files\ProgramFiles;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Cleanup\TrashFileMover;
use App\Library\Rename\SidecarFiles;
use App\Library\TitleTags\TitleTagPolicyService;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Naming\SubtitleFileNamer;
use App\Tasks\Plans\FileOperationNamePlanner;
use App\Tasks\Plans\PlanDestinations;
use App\Tasks\Plans\UploadConflictPolicy;
use App\Tasks\Plans\UploadPlan;
use App\Tasks\Scripts\ScriptTaskMasterSwitch;

/**
 * Turns the list of files a browser is about to upload into a validated
 * {@see UploadPlan} array, or into the one sentence explaining why not.
 *
 * Everything that can refuse an upload is checked here, before a byte is sent: the folder,
 * the names, a program while script tasks are off ({@see ProgramFiles}), a name already in
 * the folder, a replaced file a title-tag safety policy protects and the free space. A refusal after the upload would throw the user's bytes
 * away. A name already in the folder is settled by the {@see UploadConflictPolicy} the
 * dialog chose.
 *
 * The destination comes from a folder row the server rendered, so it is kept in the
 * spelling the page sent rather than realpath'd. {@see LibraryPathGuard::isWithin()} anchors
 * it to a library root, which is what stops `..` and a symlink from landing a write
 * elsewhere.
 */
final class UploadPlanBuilder
{
    /** The refusal of a folder outside every library. */
    private const string OUTSIDE_LIBRARIES = 'Files can only be uploaded into a library folder.';

    /** @var (callable(string): (float|false))|null */
    private $freeSpaceProbe;

    /** @param (callable(string): (float|false))|null $freeSpaceProbe Stands in for disk_free_space(). */
    /** The containment authority, asking every disk question through the guard. */
    private readonly LibraryPathGuard $libraryPathGuard;

    public function __construct(
        LibraryPathGuard                  $libraryPathGuard,
        private readonly WritePolicy      $writePolicy,
        private readonly ByteFormatter    $byteFormatter,
        private readonly TrashFileMover   $trashFileMover,
        private readonly TitleTagPolicyService $titleTagPolicyService,
        private readonly LoggerInterface  $logger,
        private readonly FileOperationNamePlanner $namePlanner,
        private readonly ResultHandler $resultHandler,
        private readonly UnreachableRootGuard $rootGuard,
        private readonly ScriptTaskMasterSwitch $scriptTasks,
        private readonly SubtitleNameParser $subtitleNames,
        private readonly Config $config,
        ?callable                         $freeSpaceProbe = null,
    ) {
        $this->freeSpaceProbe = $freeSpaceProbe;
        $this->libraryPathGuard = $libraryPathGuard->bounded($rootGuard);
    }

    /**
     * Validate an upload of `$files` into `$destinationDir`.
     *
     * A name already in the folder refuses the upload under `Stop`, is overwritten under
     * `Replace` unless it is a folder or its title has an enabled safety policy, and moves
     * to the next free numbered name under `KeepBoth`. {@see conflicts()} reports the same names the same way before the launch.
     * `$trashReplaced` sends each replaced file to the trash, so a file the trash would
     * refuse refuses the upload here rather than after its bytes arrive.
     *
     * @param list<mixed> $files Each `{name, size, mtime}` as the browser sent it.
     * @return Result<array{plan: array<string, mixed>, files: int, bytes: int}>
     */
    public function build(
        string               $destinationDir,
        array                $files,
        bool                 $askConnections,
        UploadConflictPolicy $onConflict = UploadConflictPolicy::Stop,
        bool                 $trashReplaced = false,
    ): Result {
        $trashReplaced = $trashReplaced && $onConflict === UploadConflictPolicy::Replace;
        $destination = PathNormalizer::normalize($destinationDir);
        $problem = $this->destinationProblem($destination);
        if ($problem !== '') {
            return $this->refuse($problem);
        }

        if ($files === []) {
            return $this->refuse('No files were chosen.');
        }
        if (count($files) > SettingsRegistry::UPLOAD_MAX_FILES) {
            return $this->refuse(sprintf(
                'An upload carries at most %s files. Upload them in smaller batches.',
                CountFormatter::format(SettingsRegistry::UPLOAD_MAX_FILES),
            ));
        }

        $paths = [];
        foreach ($files as $file) {
            $paths[] = $destination . '/' . Cast::toString(is_array($file) ? ($file['name'] ?? '') : '');
        }
        $destinations = PlanDestinations::of($paths);
        $entries = [];
        $claimed = [];
        $existing = [];
        $bytes = 0;
        $boundary = AppFileBoundary::writeBoundary($this->config);
        foreach ($files as $file) {
            $file = is_array($file) ? $file : [];
            $name = Cast::toString($file['name'] ?? '');
            $problem = UploadPlan::fileNameProblem($name, checkLength: false);
            if ($problem !== '') {
                return $this->refuse($problem);
            }

            $size = Cast::toIntOrNull($file['size'] ?? null);
            if ($size === null || $size < 0) {
                return $this->refuse('The size of ' . $name . ' is missing.');
            }

            $fitted = $this->namePlanner->fit($destination . '/' . $name, $destinations)->log($this->resultHandler, __METHOD__);
            if ($fitted->isFailure()) {
                return $this->refuse(ReaderMessage::of($fitted));
            }
            $path = $fitted->getValue();
            // The folder passed above, but a file's own name can make it one the move into place
            // refuses, such as a shell profile, so the person reads that before any byte is sent.
            $refusal = $boundary->refusal($path);
            if ($refusal !== null) {
                return $this->refuse($refusal);
            }
            $requestedName = $name;
            $name = basename($path);
            $program = ProgramFiles::isProgram($requestedName) ? $requestedName : (ProgramFiles::isProgram($name) ? $name : null);
            if ($program !== null && !$this->scriptTasks->isOn()) {
                return $this->refuse(sprintf(ScriptTaskMasterSwitch::OFF_PROGRAM_UPLOAD, $program));
            }
            $key = PathNormalizer::onDiskKey($path);
            if (isset($claimed[$key])) {
                return $this->refuse('Two of the chosen files are both named ' . $name . '.');
            }
            $claimed[$key] = true;

            if (file_exists($path)) {
                $existing[] = count($entries);
            }

            $mtime = Cast::toIntOrNull($file['mtime'] ?? null);
            $entries[] = ['name' => $name, 'path' => $path, 'size' => $size, 'mtime' => $mtime, 'requested_name' => $requestedName !== $name ? $requestedName : null];
            $bytes += $size;
        }

        $resolved = $this->resolveExisting($destination, $entries, $existing, $claimed, $onConflict, $trashReplaced);
        if (is_string($resolved)) {
            return $this->refuse($resolved);
        }

        if ($onConflict === UploadConflictPolicy::Replace) {
            $replaced = array_map(static fn(int $position): string => $entries[$position]['path'], $existing);
            $guarded = $this->titleTagPolicyService->guardReplace($replaced);
            if ($guarded->isFailure()) {
                return $guarded->isDatabaseFailure()
                    ? Result::databaseFailure('The title-tag safety policies could not be checked.')->withFailureReason(MessageAudience::Reader)
                        ->withCause($guarded)
                        ->withCategory(LogCategory::forClass(self::class))
                    : $this->refuse(ReaderMessage::of($guarded));
            }
        }

        $free = $this->freeSpace($destination);
        if ($free !== false && $bytes > $free) {
            return $this->refuse(sprintf(
                'The files need %s and the folder\'s disk has %s free.',
                $this->byteFormatter->format($bytes),
                $this->byteFormatter->format((int) $free),
            ));
        }

        $this->logger->debug(sprintf(
            'Upload of %s, %s into %s validated; %s already there, settled by %s.',
            CountFormatter::withNoun(count($resolved), 'file', 'files'),
            CountFormatter::withNoun($bytes, 'byte', 'bytes'),
            $destination,
            CountFormatter::format(count($existing)),
            $onConflict->value,
        ), LogCategory::forClass(self::class));

        return Result::successWithArray(
            [
                'plan'  => [
                    'version'              => 1,
                    'staging_id'           => bin2hex(random_bytes(8)),
                    'destination_dir'      => $destination,
                    'ask_connections_to_rescan' => $askConnections,
                    'on_conflict'          => $onConflict->value,
                    'trash_replaced'       => $trashReplaced,
                    'entries'              => $resolved,
                ],
                'files' => count($resolved),
                'bytes' => $bytes,
            ],
            'Upload plan built.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The chosen names already in `$destinationDir`, so the dialog can mark them before the
     * launch.
     *
     * `kept_as` is the name {@see build()} gives the file under `KeepBoth`, and `is_folder`
     * says the name belongs to a folder, which `Replace` refuses. A name that could never
     * be uploaded is left for the launch to refuse.
     *
     * @param list<mixed> $names
     * @return Result<list<array{index: int, name: string, kept_as: string, is_folder: bool}>>
     */
    public function conflicts(string $destinationDir, array $names): Result
    {
        $destination = PathNormalizer::normalize($destinationDir);
        $problem = $this->destinationProblem($destination);
        if ($problem !== '') {
            return Result::invalidArgumentFailure($problem, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $destinations = PlanDestinations::of(array_map(static fn(mixed $name): string => $destination . '/' . Cast::toString($name), $names));
        $valid = [];
        $claimed = [];
        foreach (array_slice($names, 0, SettingsRegistry::UPLOAD_MAX_FILES) as $index => $name) {
            $name = Cast::toString($name);
            if (UploadPlan::fileNameProblem($name, checkLength: false) !== '') {
                continue;
            }
            $fitted = $this->namePlanner->fit($destination . '/' . $name, $destinations)->log($this->resultHandler, __METHOD__);
            if ($fitted->isFailure()) {
                continue;
            }
            $name = basename($fitted->getValue());
            $valid[$index] = $name;
            $claimed[PathNormalizer::onDiskKey($destination . '/' . $name)] = true;
        }

        $entries = [];
        $existing = [];
        $indexes = [];
        foreach ($valid as $index => $name) {
            $path = $destination . '/' . $name;
            if (file_exists($path)) {
                $existing[] = count($entries);
            }
            $indexes[] = $index;
            $entries[] = ['name' => $name, 'path' => $path, 'size' => 0, 'mtime' => null];
        }
        $resolved = $this->resolveExisting($destination, $entries, $existing, $claimed, UploadConflictPolicy::KeepBoth, false);
        $conflicts = [];
        foreach ($existing as $position) {
            $conflicts[] = [
                'index'     => $indexes[$position],
                'name'      => $entries[$position]['name'],
                'kept_as'   => is_string($resolved) ? '' : $resolved[$position]['name'],
                'is_folder' => is_dir($entries[$position]['path']),
            ];
        }

        return Result::successWithArray($conflicts, 'Upload conflicts listed.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Why a file replaced in `$destinationDir` could not go to the trash, or '' when it
     * could. The dialog disables its trash box with this sentence.
     */
    public function trashRefusal(string $destinationDir): string
    {
        // The folder is asked first, a share from a child, so the trash checks run only on
        // storage that has just answered.
        $destination = PathNormalizer::normalize($destinationDir);
        if ($destination !== '' && $this->rootGuard->answer(DiskOps::IS_DIR, $destination) === null) {
            return 'The drive that holds this folder is not answering.';
        }

        return $this->trashFileMover->refusalFor($destination);
    }

    /**
     * The refusal of `$destinationDir` when no library holds it, read from its spelling alone,
     * or ''. It asks the disk nothing about the folder, so a folder a request names outside
     * every library is never reached. A library is matched as configured and as resolved.
     */
    public function outsideLibrariesRefusal(string $destinationDir): string
    {
        return $this->libraryPathGuard->spellsLibraryFolder($destinationDir) ? '' : self::OUTSIDE_LIBRARIES;
    }

    /** Why nothing can be uploaded into `$destination`, or '' when it can. */
    private function destinationProblem(string $destination): string
    {
        // Asked first, a share from a child, so the checks below run only on storage that
        // has just answered.
        if ($destination !== '' && $this->rootGuard->answer(DiskOps::IS_DIR, $destination) === null) {
            return 'The drive that holds this folder is not answering.';
        }
        if ($destination === '' || !is_dir($destination)) {
            return 'That folder does not exist.';
        }
        if (!$this->libraryPathGuard->reachesLibraryFolder($destination)) {
            return self::OUTSIDE_LIBRARIES;
        }
        $verdict = $this->writePolicy->verdictFor($destination);
        if ($verdict->isRefused()) {
            return $verdict->message;
        }

        // The policy reads the spelling, and a link in a library can lead to a folder it
        // refuses. The disk is asked here as the write itself asks it, so the person reads
        // the refusal now rather than a failed upload once its staging folder is refused.
        return AppFileBoundary::diskRefusal($destination, $this->config) ?? '';
    }

    /**
     * The entries once the names already in the folder are settled by `$onConflict`, or
     * the sentence refusing the upload.
     *
     * @param list<array{name: string, path: string, size: int, mtime: ?int}> $entries
     * @param list<int> $existing The positions of the entries whose name is taken.
     * @param array<string, true> $claimed The on-disk keys of every chosen name.
     * @return list<array{name: string, path: string, size: int, mtime: ?int, kept_both?: bool}>|string
     */
    private function resolveExisting(
        string               $destination,
        array                $entries,
        array                $existing,
        array                $claimed,
        UploadConflictPolicy $onConflict,
        bool                 $trashReplaced,
    ): array|string {
        if ($existing === []) {
            return $entries;
        }

        if ($onConflict === UploadConflictPolicy::Stop) {
            return count($existing) === 1
                ? NameMark::fromStars('One of the files is already in this folder. Choose *Replace Existing Files* or *Keep Both Files* to upload it.')
                : sprintf(
                    NameMark::fromStars('%s of the files are already in this folder. Choose *Replace Existing Files* or *Keep Both Files* to upload them.'),
                    CountFormatter::format(count($existing)),
                );
        }

        $settled = [];
        foreach ($existing as $position) {
            if (isset($settled[$position])) {
                continue;
            }
            $entry = $entries[$position];
            if ($onConflict === UploadConflictPolicy::Replace) {
                if (is_dir($entry['path'])) {
                    return 'A folder named ' . $entry['name'] . ' is already here, and a folder is never replaced.';
                }
                $refusal = $trashReplaced ? $this->trashFileMover->refusalFor($entry['path']) : '';
                if ($refusal !== '') {
                    return $refusal;
                }
                continue;
            }

            $positions = self::pairedPositions($position, $entries);
            $numbered = $this->numberedNames($destination, $entries, $positions, $claimed)->log($this->resultHandler, __METHOD__);
            if ($numbered->isFailure()) {
                return ReaderMessage::of($numbered);
            }
            foreach ($numbered->getValue() as $member => $name) {
                $entries[$member] = ['name' => $name, 'path' => $destination . '/' . $name, 'kept_both' => true] + $entries[$member];
                $settled[$member] = true;
            }
        }

        return $entries;
    }

    /**
     * The selected video and its sidecars, with the video first, or the one independent file.
     * @param list<array{name: string, path: string, size: int, mtime: ?int}> $entries
     * @return list<int>
     */
    private static function pairedPositions(int $position, array $entries): array
    {
        $names = array_column($entries, 'name');
        foreach ($names as $videoPosition => $video) {
            if (!SidecarFiles::isVideo($video)) {
                continue;
            }
            $sidecars = SidecarFiles::sidecarNames($video, $names);
            if ($position !== $videoPosition && !in_array($entries[$position]['name'], $sidecars, true)) {
                continue;
            }
            $positions = [$videoPosition];
            foreach ($names as $index => $name) {
                if (in_array($name, $sidecars, true)) {
                    $positions[] = $index;
                }
            }
            return $positions;
        }
        return [$position];
    }

    /**
     * A free numbered name for each selected file, keeping sidecars on their video's stem.
     * @param list<array{name: string, path: string, size: int, mtime: ?int}> $entries
     * @param list<int> $positions
     * @param array<string, true> $claimed
     * @return Result<array<int, string>>
     */
    private function numberedNames(string $destination, array $entries, array $positions, array &$claimed): Result
    {
        $first = $positions[0];
        $name = $entries[$first]['name'];
        $dot = strrpos($name, '.');
        [$stem, $extension] = $dot === false || $dot === 0
            ? [$name, '']
            : [substr($name, 0, $dot), substr($name, $dot)];

        // A subtitle's number goes before its language and flag tags, as Upload Subtitles puts it,
        // because a number after them hides the language from Plex and from Tabularr.
        $tags = $positions === [$first] && FileTypeService::getCategory(ltrim($extension, '.')) === FileTypeService::CATEGORY_SUBTITLE
            ? $this->subtitleNames->tagSuffix($name)
            : '';

        for ($counter = 1; ; $counter++) {
            $candidate = $tags !== ''
                ? SubtitleFileNamer::numbered($name, substr($stem, 0, -strlen($tags)), $counter)
                : $stem . ' (' . $counter . ')' . $extension;
            $paths = [$destination . '/' . $candidate];
            foreach (array_slice($positions, 1) as $position) {
                $paths[] = $destination . '/' . SidecarFiles::targetName($entries[$position]['name'], $name, $candidate);
            }
            $fitted = $this->namePlanner->fit($paths[0], PlanDestinations::of($paths))->log($this->resultHandler, __METHOD__);
            if ($fitted->isFailure()) {
                return $fitted;
            }
            $candidate = basename($fitted->getValue());
            $names = [$first => $candidate];
            foreach (array_slice($positions, 1) as $position) {
                $names[$position] = SidecarFiles::targetName($entries[$position]['name'], $name, $candidate);
            }
            foreach ($names as $numbered) {
                $path = $destination . '/' . $numbered;
                if (isset($claimed[PathNormalizer::onDiskKey($path)]) || file_exists($path)) {
                    continue 2;
                }
            }
            foreach ($names as $numbered) {
                $claimed[PathNormalizer::onDiskKey($destination . '/' . $numbered)] = true;
            }
            return Result::successWithArray($names);
        }
    }

    private function freeSpace(string $directory): float|false
    {
        if ($this->freeSpaceProbe !== null) {
            return ($this->freeSpaceProbe)($directory);
        }

        return @disk_free_space($directory);
    }

    /** @return Result<array{plan: array<string, mixed>, files: int, bytes: int}> */
    private function refuse(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
