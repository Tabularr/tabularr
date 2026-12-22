<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Config\Model\MediaKind;
use App\Core\Files\FileStamp;
use App\Core\Files\FileTransfer;
use App\Core\Files\FolderListing;
use App\Core\Files\TrashDirectoryNames;
use App\Core\Files\WrittenFile;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\RuntimeProcessContext;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\DirectoryTools;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\UniquePathBuilder;
use App\Library\Files\TrashCopyRole;
use App\Library\Files\TrashMoveRecords;
use App\Library\Files\TrashRecordHint;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;

/**
 * Computes where a file goes when it is trashed.
 *
 * The destination is `{root}/{process-name}` plus the file's own title-relative path, so a
 * trashed file keeps enough of its library layout to be recognizable and to be put back.
 * A Music file keeps every folder between its library root and its title, so an album lands
 * under its artist, as `{root}/{process-name}/Artist/Album/01 - Track.mp3.trashed`, because
 * album names repeat across artists.
 * The path is made unique before it is returned, so trashing two same-named files never
 * overwrites the first. Every stored name ends in {@see TrashDirectoryNames::SUFFIX}, which
 * keeps a trashed copy off every media server's extension list.
 *
 * The process name is the {@see TrashFolder} the caller passes, which names the task or
 * action that asked for the move. Every method that builds a path takes one, and a folder
 * with an empty or unusable name is refused, so no path is built at the top of the trash
 * where nobody could tell which task put the file there. A service that a batch run calls
 * passes {@see TrashFolder::ofTheRun()}, which this reads as the running task's name, and a
 * web request or a system task passes the task it acts for, such as the task that staged a
 * rejected output.
 *
 * {@see TrashLocations} decides the root. It is the configured `trash_dir` when one is set,
 * and otherwise a hidden `.trash` folder at the top of the library or work folder that owns
 * the file. A file behind a link to another device still uses its library's trash folder.
 * That move uses {@see FileTransfer::move()}'s verified copy across devices.
 * An unavailable root reaches every caller as a failure from {@see getTrashFile()}, so no
 * trash-dependent operation builds a path it cannot use. Every folder it creates goes through
 * {@see FileTransfer::createDirectory()}, so it takes the group and mode of its parent.
 *
 * Backup copies come through {@see getTrashVariantFile()}, which gives them the standard
 * layout with the variant marker in the filename:
 * `{root}/{task}/{title}/{name}.ORIGINAL.srt.trashed`. The marker is kept rather than left
 * to the ledger's `role`, because the trash is something a person opens in a file manager,
 * and which of three copies of one episode is the pre-clean one should be answerable
 * without a database.
 *
 * A destination it hands out is recorded as owed through {@see TrashMoveRecords} before the
 * caller moves anything there, so a run that ends at any point leaves no file in the trash
 * that no record names.
 */
class TrashPathProvider
{
    private readonly HostPlatform $platform;

    public function __construct(
        private readonly TrashLocations        $locations,
        private readonly RuntimeProcessContext $runtimeProcessContext,
        private readonly TitlePathResolver     $titlePathResolver,
        private readonly MediaTypeClassifier   $mediaTypeClassifier,
        private readonly UniquePathBuilder     $uniquePathBuilder,
        private readonly FileTransfer          $fileTransfer,
        private readonly CommandRunner         $commandRunner,
        private readonly ResultHandler         $resultHandler,
        private readonly TrashMoveRecords      $moves,
        ?HostPlatform                          $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /**
     * The trash root for this file plus the task's folder, or a failure saying why trash is
     * unavailable or that the caller named no task. It creates nothing.
     *
     * @return Result<string>
     */
    private function trashRoot(string $realPath, TrashFolder $folder): Result
    {
        $folder = $folder->inRun($this->runtimeProcessContext);
        if (!$folder->isUsable()) {
            return Result::logicFailure(
                'A move to the trash named no task folder, or one that is not a plain name ("' . LogText::name($folder->name) . '"), '
                . 'so the file stays where it is rather than land at the top of the trash.',
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }
        $rootResult = $this->locations->rootFor($realPath)->log($this->resultHandler, __METHOD__);
        if ($rootResult->isFailure()) {
            return $rootResult;
        }

        return Result::successWithString($rootResult->getValue() . '/' . $folder->name, '', LogLevel::Debug);
    }

    /**
     * Creates the default `.trash` folder of this file's library when it does not exist yet,
     * and nothing above it. The value is the folders it created.
     *
     * @return Result<list<string>>
     */
    private function ensureDefaultRoot(string $realPath): Result
    {
        if ($this->locations->configuredRoot() !== '') {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $rootResult = $this->locations->rootFor($realPath)->log($this->resultHandler, __METHOD__);
        if ($rootResult->isFailure()) {
            return $rootResult;
        }
        $root = $rootResult->getValue();
        if (is_dir(WindowsLongPath::forPhp($root))) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }

        return $this->createTrashFolder($root);
    }

    /**
     * Creates a library's `.trash` folder, hidden on Windows, where a leading dot hides nothing.
     *
     * A library folder with nothing in it is refused. That is what an unmounted share looks
     * like on Linux, where the mount point stays behind as an empty directory on the system
     * disk. A `.trash` created there hides under the share once it is mounted again and
     * reappears whenever the share drops. {@see \App\Tasks\Housekeeping\TrashRetentionSweeper}
     * would then find a reachable root holding none of the recorded copies, and mark every
     * due row missing. A library holding the file being trashed is never empty, so the
     * refusal costs nothing.
     *
     * @return Result<list<string>> The folders it created.
     */
    private function createTrashFolder(string $root): Result
    {
        $library = dirname($root);
        if (!$this->holdsAnything($library)) {
            return Result::fileSystemFailure(
                'The library folder ' . LogText::name($library) . ' is empty, which is how an unmounted drive looks, '
                . 'so no trash folder was created in it. Nothing was moved to the trash.',
            )->withCategory(LogCategory::forClass(self::class));
        }
        $created = $this->fileTransfer->createDirectory($root)->log($this->resultHandler, __METHOD__);
        if ($created->isFailure()) {
            return Result::fileSystemFailure('Could not create the trash folder: ' . $root)
                ->withCause($created)->withCategory(LogCategory::forClass(self::class));
        }
        $folders = $created->getValue();
        if ($this->platform->isPosix()) {
            return Result::successWithArray($folders, '', LogLevel::Debug);
        }

        // PHP quotes every Windows argv element, and attrib reads a quoted +h as a filename
        // while still exiting 0. PowerShell passes the switch unquoted, and the path travels
        // as base64, so no character in it is ever parsed as syntax.
        $path = base64_encode(str_replace('/', '\\', $root));
        $script = '$path = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String(\'' . $path
            . '\')); & attrib +h $path; exit $LASTEXITCODE';
        $command = CommandLine::create('powershell.exe')->with(
            '-NoProfile',
            '-NonInteractive',
            '-EncodedCommand',
            base64_encode(mb_convert_encoding($script, 'UTF-16LE', 'UTF-8')),
        );
        $hidden = $this->commandRunner->run($command);
        if ($hidden->isFailure()) {
            // A visible trash folder still works, so the move goes ahead.
            Result::noOp('Could not hide the trash folder: ' . $root, LogLevel::Notice)
                ->withCause($hidden)->log($this->resultHandler, __METHOD__);
        } else {
            $hidden->log($this->resultHandler, __METHOD__);
        }

        return Result::successWithArray($folders, '', LogLevel::Debug);
    }

    /** Whether a directory has at least one entry, read without listing the rest. */
    private function holdsAnything(string $directory): bool
    {
        $handle = @opendir(WindowsLongPath::forPhp($directory));
        if ($handle === false) {
            return false;
        }
        try {
            while (($entry = FolderListing::read($handle)) !== false) {
                if ($entry !== '.' && $entry !== '..') {
                    return true;
                }
            }
            return false;
        } finally {
            closedir($handle);
        }
    }

    /**
     * Why this file cannot be moved to the trash, or '' when it can.
     *
     * It creates nothing and logs nothing, so a dialog can ask before any file is chosen and
     * a decision can ask once per file. The operation that acts on the answer logs its own
     * refusal.
     */
    public function unavailableReason(string $realPath): string
    {
        $root = $this->locations->rootFor($realPath);
        return $root->isFailure() ? $root->getMessage() : '';
    }

    /**
     * The folder {@see unavailableReason()} reads for this file, found without reading the
     * disk. A share whose server went silent holds the first call that opens it, so a page
     * asks this folder through {@see \App\Core\Files\UnreachableRootGuard} before it asks why.
     */
    public function decidingFolder(string $realPath): string
    {
        return $this->locations->folderFor($realPath);
    }

    /**
     * The unique trash destination for a file, whose parent directory is created, or a
     * failure when its trash root is unavailable. A second file of the same name takes its
     * counter before the original extension, as `a_1.mkv.trashed`.
     *
     * @return Result<string>
     */
    public function getTrashFile(string $realPath, TrashFolder $folder, ?TrashRecordHint $hint = null): Result
    {
        $planned = $this->planTrashFile($realPath, $folder);
        if ($planned->isFailure()) {
            return $planned;
        }
        $prepared = $this->prepareFolder($realPath, $planned->getValue(), $hint);
        if ($prepared->isFailure()) {
            return $prepared;
        }

        return $planned;
    }

    /**
     * The unique trash destination {@see getTrashFile()} gives, or why trash is unavailable,
     * creating nothing.
     *
     * A move that plans first and creates the folder only when it moves leaves no folder
     * behind for a dry run or a file it refuses.
     *
     * @return Result<string>
     */
    public function planTrashFile(string $realPath, TrashFolder $folder): Result
    {
        $rootResult = $this->trashRoot($realPath, $folder);
        if ($rootResult->isFailure()) {
            return $rootResult;
        }

        $relativePath = $this->getTrashRelativePath($realPath);

        return Result::successWithString(
            $this->uniquePathBuilder->buildUniquePathWithSuffix($rootResult->getValue() . '/' . $relativePath, TrashDirectoryNames::SUFFIX),
            '',
            LogLevel::Debug,
        );
    }

    /**
     * Creates the folder a planned trash destination lands in, with the library's default
     * `.trash` when that is the root. The value is the folders it created, parents first,
     * so a move that then fails can remove them. A folder that cannot be created is a failure
     * carrying {@see TrashFailure::FolderRefused}.
     *
     * The move of `$realPath` to `$trashFile` is recorded as owed before this returns, so the
     * caller moves the file next. A record that cannot be written refuses the move.
     *
     * @return Result<list<string>>
     */
    public function prepareFolder(string $realPath, string $trashFile, ?TrashRecordHint $hint = null): Result
    {
        $root = $this->ensureDefaultRoot($realPath);
        if ($root->isFailure()) {
            return $root;
        }
        $folder = $this->fileTransfer->createDirectory(dirname($trashFile), 'trash folder')->log($this->resultHandler, __METHOD__);
        if ($folder->isFailure()) {
            $this->fileTransfer->removeCreatedFolders($root->getValue());
            return Result::fileSystemFailure($folder->getMessage())->withCause($folder)
                ->withFailureReason(TrashFailure::FolderRefused)->withCategory(LogCategory::forClass(self::class));
        }
        $created = array_merge($root->getValue(), $folder->getValue());
        $owed = $this->moves->owe($trashFile, $realPath, $hint->takenBy ?? $realPath, $hint)->log($this->resultHandler, __METHOD__);
        if ($owed->isFailure()) {
            $this->fileTransfer->removeCreatedFolders($created);
            return Result::databaseFailure('Could not record the move to the trash before it, so the file stays where it is.')
                ->withCause($owed)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray($created, '', LogLevel::Debug);
    }

    /**
     * Takes back the owed record of a move to `$trashFile` that did not happen, or of a file
     * that left the trash again before any ledger recorded it. A record that cannot be taken
     * back is settled from the disk later, so its failure is logged and goes no further.
     */
    public function forgetMove(string $trashFile): void
    {
        $this->moves->forget($trashFile)->log($this->resultHandler, __METHOD__);
    }

    /**
     * The unique trash destination for a backup copy of a file that stays live.
     *
     * The layout is {@see getTrashFile()}'s, with `$variant` inserted before the extension,
     * so `Show - S01E01.en.srt` becomes `Show - S01E01.en.ORIGINAL.srt.trashed`. That keeps the
     * three copies a single Clean Subtitle Files run can produce, `ORIGINAL`, `CLEANED` and
     * `CONVERTED`, distinguishable in a file manager, where uniquification alone would
     * produce `… (1).srt` and `… (2).srt` and leave the reader guessing.
     *
     * There are two paths, because the bytes are usually not where the file belongs.
     * `$anchorRealPath` is the media file the backup belongs to, either the container the
     * track came out of or the sidecar itself when the backup is of a live library file,
     * and it decides the folder and only the folder. `$backedUpRealPath` is where the bytes
     * are now, and it decides the filename and only the filename.
     *
     * They are the same path only for a sidecar rewrite. Every other caller backs up a
     * track this app extracted first, so what it holds is
     * {@see \App\Core\Utils\TempPathProvider::extractedTrackPath()}, which is a path in no library. Deriving the folder from it finds no title, and
     * {@see getTrashRelativePath()}'s fallback is the whole absolute path, so backups land
     * under a mirrored copy of the temp tree inside the trash. On Windows the first
     * component is then a drive letter, `C:` is not a legal NTFS directory name, and the
     * destination cannot be created at all, so the copy produces nothing. Taking the anchor
     * explicitly makes that unrepresentable.
     *
     * A single leading dot on the backed-up name is dropped. It is this app's own temp-file
     * convention ({@see \App\Core\Utils\TempPathProvider}), and carrying it into the trash
     * would hide every backup from a file manager's default listing.
     *
     * `$variant` is upper-cased and stripped to `A-Z0-9_`. It is a fixed vocabulary chosen
     * by the caller rather than user input, and this keeps it that way.
     *
     * A copy names itself in `$copy`, and the trash disk is asked for the room of a copy of
     * `$backedUpRealPath` before any folder is made for it, the library's `.trash` included, or
     * the copy is recorded, so a disk without the room keeps no empty folder behind. A file that
     * moves into the trash rather than being copied passes no `$copy`, because a move asks
     * nothing of the disk.
     *
     * @return Result<string>
     */
    public function getTrashVariantFile(string $anchorRealPath, string $backedUpRealPath, string $variant, TrashFolder $folder, ?TrashRecordHint $hint = null, ?WrittenFile $copy = null): Result
    {
        $destination = $this->variantDestination($anchorRealPath, $backedUpRealPath, $variant, $folder, $hint, false, $copy);

        return $destination->isFailure() ? $destination : Result::successWithString($destination->getValue()->path, '', LogLevel::Debug);
    }

    /**
     * {@see getTrashVariantFile()} for a copy of a file that stays where it is, as the original of
     * a subtitle a task rewrites. A copy of the same name that holds the same bytes with the same
     * modified time is answered as already there, so a run that stopped after its copy and before
     * its change leaves one copy and not a second one, `ORIGINAL_1`, at the next run. Only a
     * copy whose record names this file is taken, and a copy that is already there needs no
     * record before it, because it has one from the run that made it, and needs no room.
     *
     * @return Result<TrashCopyDestination>
     */
    public function getTrashVariantFileReusing(string $anchorRealPath, string $backedUpRealPath, string $variant, TrashFolder $folder, ?TrashRecordHint $hint = null, ?WrittenFile $copy = null): Result
    {
        return $this->variantDestination($anchorRealPath, $backedUpRealPath, $variant, $folder, $hint, true, $copy);
    }

    /** @return Result<TrashCopyDestination> */
    private function variantDestination(string $anchorRealPath, string $backedUpRealPath, string $variant, TrashFolder $folder, ?TrashRecordHint $hint, bool $reuse, ?WrittenFile $copy): Result
    {
        $marker = strtoupper((string) preg_replace('/[^A-Za-z0-9_]/', '', $variant));
        if ($marker === '') {
            return Result::invalidArgumentFailure(
                'A trash variant marker cannot be empty: ' . $variant,
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $rootResult = $this->trashRoot($anchorRealPath, $folder);
        if ($rootResult->isFailure()) {
            return $rootResult;
        }
        $trashRoot = $rootResult->getValue();

        // The folder comes from the anchor. dirname() answers "." for a bare filename, and
        // anything else is a real directory and must survive verbatim. Trimming dots here
        // would rename a folder that starts with one, turning ".hidden" into "hidden", and
        // file the backup elsewhere.
        $directory = dirname($this->getTrashRelativePath($anchorRealPath));
        $directory = ($directory === '.' || $directory === '/' || $directory === DIRECTORY_SEPARATOR)
            ? ''
            : trim($directory, '/');

        // The name comes from the file being copied.
        $basename = basename(PathNormalizer::toUnix($backedUpRealPath));
        if (str_starts_with($basename, '.')) {
            $basename = substr($basename, 1);
        }
        $extension = pathinfo($basename, PATHINFO_EXTENSION);
        $stem = pathinfo($basename, PATHINFO_FILENAME);

        $name = $stem . '.' . $marker . ($extension === '' ? '' : '.' . $extension);
        $candidate = $trashRoot . '/' . ($directory === '' ? '' : $directory . '/') . $name;

        if ($reuse) {
            [$trashFile, $alreadyThere] = $this->uniquePathBuilder->buildUniquePathWithSuffixReusing(
                $candidate,
                TrashDirectoryNames::SUFFIX,
                fn(string $copy): bool => self::holdsTheSameFile($copy, $backedUpRealPath) && $this->recordsCopyOf($copy, $backedUpRealPath),
            );
            if ($alreadyThere) {
                return Result::successWithObject(new TrashCopyDestination($trashFile, true), '', LogLevel::Debug);
            }
        } else {
            $trashFile = $this->uniquePathBuilder->buildUniquePathWithSuffix($candidate, TrashDirectoryNames::SUFFIX);
        }
        if ($copy !== null) {
            $room = $this->fileTransfer->roomToCopy($backedUpRealPath, $trashFile, $copy);
            if ($room->isFailure()) {
                return Result::fileSystemFailure($room->getMessage())->withCause($room)
                    ->withFailureReason(TrashFailure::NoRoom)->withCategory(LogCategory::forClass(self::class));
            }
        }
        $defaultRoot = $this->ensureDefaultRoot($anchorRealPath);
        if ($defaultRoot->isFailure()) {
            return $defaultRoot;
        }
        $prepared = $this->withFolder($trashFile);
        if ($prepared->isFailure()) {
            return $prepared;
        }
        $owed = $this->moves->owe(
            $trashFile,
            $backedUpRealPath,
            $anchorRealPath,
            $hint ?? new TrashRecordHint(role: self::roleOfMarker($marker)),
        )->log($this->resultHandler, __METHOD__);
        if ($owed->isFailure()) {
            return Result::databaseFailure('Could not record the copy in the trash before it, so nothing was kept.')
                ->withCause($owed)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(new TrashCopyDestination($prepared->getValue(), false), '', LogLevel::Debug);
    }

    /**
     * Whether the record of the copy names the file, because two files can share a name in the
     * trash, such as the same episode's subtitle in an SD and an HD folder of one library, and a
     * copy of the other one is never this file's although its bytes and time match. A record that
     * cannot be read takes no copy, so the run makes its own.
     */
    private function recordsCopyOf(string $copy, string $file): bool
    {
        $named = $this->moves->recordsCopyOf($copy, $file)->log($this->resultHandler, __METHOD__);

        return $named->isSuccess() && $named->getValue() === true;
    }

    /**
     * Whether the copy in the trash holds the file's bytes with its size and modified time, which
     * a copy into the trash keeps. A copy that only looks the same is never taken for the file.
     */
    private static function holdsTheSameFile(string $copy, string $file): bool
    {
        $copyStamp = FileStamp::ofWithoutEdges($copy);
        $fileStamp = FileStamp::ofWithoutEdges($file);
        if ($copyStamp === null || $fileStamp === null || $copyStamp->size !== $fileStamp->size || $copyStamp->mtime !== $fileStamp->mtime) {
            return false;
        }
        $copyHash = @hash_file('xxh128', WindowsLongPath::forPhp($copy));
        $fileHash = @hash_file('xxh128', WindowsLongPath::forPhp($file));

        return $copyHash !== false && $copyHash === $fileHash;
    }

    /** The backup role a variant marker names, or '' for one with no role of its own. */
    private static function roleOfMarker(string $marker): string
    {
        return match ($marker) {
            'ORIGINAL' => TrashCopyRole::ORIGINAL_SUBTITLE,
            'CLEANED' => TrashCopyRole::CLEANED_SUBTITLE,
            'CONVERTED' => TrashCopyRole::CONVERTED_SUBTITLE,
            'FIXED' => TrashCopyRole::FIXED_AUDIO,
            'REJECTED' => TrashCopyRole::REJECTED,
            'FAILED' => TrashCopyRole::FAILED_OUTPUT,
            default => '',
        };
    }

    /**
     * The trash destination, once the folder that will hold it exists. A folder that cannot be
     * created is a failure carrying {@see TrashFailure::FolderRefused}.
     *
     * @return Result<string>
     */
    private function withFolder(string $trashFile): Result
    {
        $folder = $this->fileTransfer->createDirectory(dirname($trashFile), 'trash folder')->log($this->resultHandler, __METHOD__);
        if ($folder->isFailure()) {
            return Result::fileSystemFailure($folder->getMessage())->withCause($folder)
                ->withFailureReason(TrashFailure::FolderRefused)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString($trashFile, '', LogLevel::Debug);
    }

    /**
     * Deletes a copy this run kept in the trash and takes back, named by the entry
     * {@see toTrashRelative()} gave, with the empty folders it leaves below its trash. A copy that is
     * gone already counts as taken back. False when the entry names no file inside a trash or the
     * delete failed, so the copy and its record stay.
     */
    public function takeBackCopy(string $entry): bool
    {
        $path = $this->locations->recordedPath($entry);
        $root = $path === null ? null : $this->locations->rootOf($path);
        if ($path === null || $root === null) {
            return false;
        }
        if (!file_exists(WindowsLongPath::forPhp($path))) {
            return true;
        }
        $resolved = $this->locations->resolveEntry($entry);
        if ($resolved === null || !@unlink(WindowsLongPath::forPhp($resolved))) {
            return false;
        }
        DirectoryTools::pruneEmptyParentsBelow($path, $root);

        return true;
    }

    /**
     * An absolute trash path expressed relative to the configured trash root, which is the
     * form a run's `__trash_files` entry and its `media_file_events` row record.
     *
     * Recording the relative path rather than the bare basename is what keeps restore
     * unambiguous once backups live in per-title subfolders. A recursive basename search
     * works only while the names are globally unique, and plain `Show - S01E01.en.srt`
     * under two different titles is not, so such a search returns whichever the iterator
     * reaches first and the restore writes the wrong episode's subtitle.
     *
     * The input is returned unchanged when it is not under the trash root. There is nothing
     * to relativize then, and inventing a relationship would be worse than saying so. Every
     * copy in a library's `.trash` is in that case, so those are recorded as absolute paths,
     * which {@see TrashLocations::resolveEntry()} accepts.
     */
    public function toTrashRelative(string $absolutePath): string
    {
        $trashDir = $this->locations->configuredRoot();
        if ($trashDir === '') {
            return $absolutePath;
        }

        $normalizedRoot = PathNormalizer::toUnix($trashDir);
        $normalizedPath = PathNormalizer::toUnix($absolutePath);

        if (!str_starts_with($normalizedPath, $normalizedRoot . '/')) {
            return $absolutePath;
        }

        return substr($normalizedPath, strlen($normalizedRoot) + 1);
    }

    /**
     * Where a file sits under the trash root: its title folder's name and the path below it.
     *
     * A Music file's title folder is named by its whole path below the library root, as
     * `Artist/Album`, so two artists' albums of one name stay apart. A loose file at title
     * depth is its own title, so it lands under its own name. That is every file of a work
     * folder of loose subtitles. A path owned by no library or work folder contributes its
     * basename with the default root and its absolute path with the leading separator
     * and a drive's colon stripped with a configured root.
     */
    public function getTrashRelativePath(string $realPath): string
    {
        $normalizedRealPath = PathNormalizer::toUnix($realPath);
        $normalizedTitlePath = PathNormalizer::normalize($this->titlePathResolver->getTitlePath($realPath));
        $titleFolderName = $this->mediaTypeClassifier->getMediaKind($realPath) === MediaKind::Music
            ? $this->titlePathResolver->getTitlePathBelowRoot($realPath)
            : $this->titlePathResolver->getTitleFolderName($realPath);

        if ($normalizedTitlePath !== '' && PathNormalizer::equalsOnDisk($normalizedTitlePath, PathNormalizer::normalize($realPath))) {
            return $titleFolderName;
        }

        // An empty title path would make the prefix a bare "/", which every absolute POSIX
        // path starts with, so a file in no library is left to the fallback below.
        if ($normalizedTitlePath !== '' && str_starts_with($normalizedRealPath, $normalizedTitlePath . '/')) {
            return ltrim($titleFolderName . '/' . $this->titlePathResolver->getRelativePath($realPath), '/');
        }

        // A drive's colon is no part of a folder name on Windows, so `D:/x` becomes `D/x`.
        return $this->locations->configuredRoot() === '' && $normalizedTitlePath === ''
            ? basename($normalizedRealPath)
            : (string) preg_replace('#^([A-Za-z]):/#', '$1/', ltrim($normalizedRealPath, '/'));
    }
}
