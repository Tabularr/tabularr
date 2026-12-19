<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Config\Cli\RunOptions;
use App\Config\Registry\LibraryRegistry;
use App\Core\Files\FileTransfer;
use App\Core\Files\LongNamePolicy;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Files\TrashRecordHint;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;

/**
 * The one owner of moving a media file into the app trash.
 *
 * {@see \App\Tasks\User\Manage\MoveToTrash} takes one file at a time from whatever the selection
 * was, and {@see \App\Tasks\User\Manage\DeleteTitle} takes every file of one title. Both need the
 * same refusal guards and the same rename, and a guard that exists on one path and not its
 * sibling is not a guard.
 *
 * It moves to the trash and never deletes. The file keeps existing under the trash root, the
 * framework soft-deletes its `media_files` row as `OutputKind::Trash`, and
 * `TrashRetentionSweeper` reaps it later. Nothing here touches the durable identity chain,
 * whose only identity-removing path is the user-confirmed "Purge Scanned Data". See
 * docs/MEDIA_IDENTITY.md.
 *
 * It is split in two because the caller takes its per-file mutation claim between the halves,
 * after the guards have allowed the move and the dry-run gate has passed, and before anything
 * touches disk.
 */
class TrashFileMover
{
    public function __construct(
        private readonly RunOptions          $runOptions,
        private readonly LoggerInterface     $logger,
        private readonly ResultHandler       $resultHandler,
        private readonly TrashPathProvider   $trashPathProvider,
        private readonly TitlePathResolver   $titlePathResolver,
        private readonly MediaTypeClassifier $mediaTypeClassifier,
        private readonly LibraryRegistry     $libraryRegistry,
        private readonly FileTransfer        $fileTransfer,
    ) {}

    /**
     * Says why the media type refused this file, and where the media type comes from.
     *
     * Trash handles Movie, Series and Music paths, and the media type is not read off the
     * file. It is the Media Type dropdown on whichever configured library path covers the
     * file, and it defaults to `Unknown`. Naming the covering path and the page it is set on
     * is what a user acts on. A path no library covers and a work folder, which has no media
     * type to change, each get a sentence of their own.
     */
    private function explainMediaTypeRefusal(string $realPath): string
    {
        $libraryPath = $this->libraryRegistry->findLibraryPathForPath($realPath);

        if ($libraryPath === null && $this->libraryRegistry->findLibraryOrWorkFolderPathForPath($realPath) !== null) {
            return sprintf(
                NameMark::fromStars('Trash only handles files in *Movie*, *Series*, and *Music* libraries, and this file is in a work folder: %s'),
                $realPath,
            );
        }

        if ($libraryPath === null) {
            return sprintf(
                'No configured library path covers this file, so it has no media type and trash '
                . 'cannot place it. Add the folder under ' . NameMark::of(SettingsPath::Libraries->value) . ': %s',
                $realPath,
            );
        }

        return sprintf(
            NameMark::fromStars('Trash only handles *Movie*, *Series*, and *Music* paths, and the library path "%s" is set to ')
            . NameMark::fromStars('"%s". Change its *Media Type* on ') . NameMark::of(SettingsPath::Libraries->value) . ' to trash files under it: %s',
            $libraryPath->path,
            $this->mediaTypeClassifier->getMediaKind($realPath)?->label() ?? 'Unknown',
            $realPath,
        );
    }

    /**
     * Why a file under `$path` could not be moved to the trash, or '' when it could.
     *
     * It asks the trash directory and the covering library path's media type, and creates
     * nothing, so the upload dialog can ask when it opens. {@see resolveTarget()} still
     * decides for each file, because it also knows the run's configured directories.
     */
    public function refusalFor(string $path): string
    {
        $unavailable = $this->trashPathProvider->unavailableReason($path);
        if ($unavailable !== '') {
            return $unavailable;
        }

        return $this->mediaTypeClassifier->getMediaKind($path) !== null ? '' : $this->explainMediaTypeRefusal($path);
    }

    /**
     * Why a file under `$realPath` would be refused by {@see resolveTarget()}, or '' when it
     * would not, asked before anything changes.
     *
     * It applies the same guards and creates nothing, so a task can refuse a file before it
     * asks a media manager to unmonitor or remove what the file belongs to.
     */
    public function refusalBeforeMove(string $realPath): string
    {
        $refusal = $this->refusalFor($realPath);
        if ($refusal !== '') {
            return $refusal;
        }
        $directory = $this->configuredDirectoryRefusal($realPath);

        return $directory === null ? '' : $directory->getMessage();
    }

    /**
     * The refusal for a run's folder that holds more than the file's title, or null. A folder
     * above the title path, such as a library root or an artist's folder, holds other titles,
     * and the trash takes one title at a time. The title's own folder, or a folder inside it,
     * is what a person points the trash at, so it is allowed.
     *
     * @return Result<never>|null
     */
    private function configuredDirectoryRefusal(string $realPath): ?Result
    {
        $titlePath = $this->titlePathResolver->getTitlePath($realPath);
        foreach ($this->runOptions->getDirectories() as $dir) {
            if ($dir === '' || $dir === null) {
                continue;
            }
            if (PathNormalizer::isAncestorOrEqualOnDisk($dir, $titlePath) && !PathNormalizer::equalsOnDisk($dir, $titlePath)) {
                return Result::fileSystemFailure(
                    'The folder ' . LogText::path($dir) . ' holds more than the title ' . LogText::name(basename($titlePath))
                    . ', so its files stay where they are. Choose the titles, or the folder of one title.',
                );
            }
        }

        return null;
    }

    /**
     * Resolves where $realPath would land in the trash, refusing anything that must not be
     * trashed. It creates nothing, so a dry run or a refusal leaves no folder behind.
     *
     * Every refusal is a returned per-file failure rather than a fatal one, because killing
     * the worker mid-batch would strand every other file in the job. `$folder` names the task
     * that moves the file, which names the trash folder the file lands in. A task that takes out
     * only the files it finds to be of its kind, as Remove Release Leftover Files does, passes
     * `$fromAnyFolder`, because a run on a whole library is what it is for and the run's folder
     * then holds many titles.
     *
     * @return Result<string> The absolute trash target path on success.
     */
    public function resolveTarget(string $realPath, TrashFolder $folder, bool $fromAnyFolder = false): Result
    {
        $trashFileResult = $this->trashPathProvider->planTrashFile($realPath, $folder)->log($this->resultHandler, __METHOD__);
        if ($trashFileResult->isFailure()) {
            return Result::invalidArgumentFailure($trashFileResult->getMessage(), LogLevel::Error);
        }

        // Only work in libraries whose media type is set. The message names the setting
        // rather than the classification, because the media type is a dropdown on the library
        // path that covers the file and defaults to Unknown.
        if ($this->mediaTypeClassifier->getMediaKind($realPath) === null) {
            return Result::invalidArgumentFailure($this->explainMediaTypeRefusal($realPath), LogLevel::Error);
        }

        $directory = $fromAnyFolder ? null : $this->configuredDirectoryRefusal($realPath);
        if ($directory !== null) {
            return $directory;
        }

        return Result::successWithString($trashFileResult->getValue());
    }

    /**
     * Performs the move, after {@see resolveTarget()} succeeded, the dry-run gate passed and
     * the caller claimed the file for mutation.
     *
     * It creates the trash folders the move needs and removes them again when the move fails,
     * so a refused file leaves the trash as it was. The value is the folders it created, which
     * a caller that later puts the file back hands to {@see removeFolders()}.
     *
     * `$options` is how a batch task hands in a progress callback. The trash hop crosses
     * drives most often, because there is one configured trash root and the libraries it
     * serves sit on any number of disks, so it is the hop most worth narrating while it runs.
     * Omitted, the move behaves identically and reports nothing.
     *
     * The move is recorded as owed before it starts and taken back when it fails, so a run
     * ended in the middle of it leaves the file findable. `$hint` carries what the record
     * cannot read from the paths, such as the title a Delete Title run holds the file for.
     *
     * @return Result<list<string>>
     */
    public function moveToTrash(string $realPath, string $trashFile, ?TransferOptions $options = null, ?TrashRecordHint $hint = null): Result
    {
        $trashDir = dirname($trashFile);
        $folder = $this->trashPathProvider->prepareFolder($realPath, $trashFile, $hint)->log($this->resultHandler, __METHOD__);
        if ($folder->isFailure()) {
            return Result::fileSystemFailure('Failed to create trash folder: ' . LogText::path($trashDir))->withCause($folder);
        }
        $created = $folder->getValue();

        // Through the engine, because the trash hop crosses a device most often: the trash
        // root is one configured directory while the libraries it serves sit on any number of
        // disks. A bare rename() here would leave PHP to perform the EXDEV fallback itself,
        // an unverified and unretried copy of the whole file that leaves a partial one behind
        // on a failure.
        // The mtime goes with the file, so a restore from another device puts back the file
        // its row describes, and the next scan does not see it as changed.
        $options = ($options ?? TransferOptions::labeled('trash'))->preservingMtime();
        $moved = $this->fileTransfer->move($realPath, $trashFile, $options)
            ->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure()) {
            // A failed move leaves nothing at the destination, so the record is taken back. A
            // copy that did land there is recorded later from the disk.
            if (!file_exists(WindowsLongPath::forPhp($trashFile))) {
                $this->trashPathProvider->forgetMove($trashFile);
            }
            $this->removeFolders($created);
            return Result::fileSystemFailure('Failed to move the file to trash: ' . $moved->getMessage());
        }

        $this->logger->info('Moved to: ' . LogText::path($trashFile));

        return Result::successWithArray($created, '', LogLevel::Debug);
    }

    /**
     * Removes trash folders {@see moveToTrash()} created that hold nothing now, deepest first.
     * A folder another file reached stays.
     *
     * @param list<string> $folders
     */
    public function removeFolders(array $folders): void
    {
        foreach ($this->fileTransfer->removeCreatedFolders($folders) as $removed) {
            $this->logger->info('Removed the trash folder this run created: ' . $removed);
        }
    }

    /**
     * Moves a file this run trashed back to where it was, before the run records the trash.
     *
     * It is the undo of {@see moveToTrash()} for a delete that cannot finish, and it refuses
     * to replace anything that took the original path in the meantime.
     *
     * @return Result<null>
     */
    public function putBack(string $trashFile, string $realPath): Result
    {
        // The original name comes back exactly, so it is checked against the name limit alone.
        $overlong = LongNamePolicy::exactNameRefusal($realPath);
        if ($overlong !== '') {
            return Result::fileSystemFailure($overlong . ' The file stays at ' . LogText::path($trashFile) . '.');
        }
        if (file_exists(WindowsLongPath::forPhp($realPath))) {
            return Result::fileSystemFailure('Something else is at ' . LogText::path($realPath) . ' now, so the file stays at ' . LogText::path($trashFile) . '.');
        }
        $folder = $this->fileTransfer->createDirectory(dirname($realPath))->log($this->resultHandler, __METHOD__);
        if ($folder->isFailure()) {
            return Result::fileSystemFailure('Could not recreate the folder ' . LogText::path(dirname($realPath)) . ', so the file stays at ' . LogText::path($trashFile) . '.')
                ->withCause($folder);
        }
        $moved = $this->fileTransfer->move($trashFile, $realPath, TransferOptions::labeled('put back'))
            ->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure()) {
            return Result::fileSystemFailure('Could not move the file back from ' . LogText::path($trashFile) . ': ' . $moved->getMessage());
        }

        $this->trashPathProvider->forgetMove($trashFile);
        $this->logger->info('Put back: ' . LogText::path($realPath));

        return Result::success();
    }
}
