<?php

declare(strict_types=1);

namespace App\Library\Services;

use App\Core\Files\FileTransfer;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\ReturnedTitle;
use App\Library\Models\MediaFile;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\EdgeHashReader;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;

/**
 * Takes a file that a task moved out of every library back as the file it was.
 *
 * The library closed the file's record when it left, with its size and its edge hash, and keeps it.
 * A file whose bytes are still those comes back under that record, so its line of versions, its
 * episodes, its MediaInfo, its history, and its File Added date are the ones it had. It is the
 * record {@see MediaFileLifecycleRepository::tryRestoreDeletedFile()} opens again for a library scan
 * that finds such a file, so a file comes back by one rule whoever put it there. A file whose record
 * does not come back, because another one took its place, is registered as a new file.
 *
 * The line goes back to the file where another file continued it meanwhile, as
 * {@see \App\Library\Identity\MediaIdentityRepository::fileCameBack()} does, and a subtitle that was checked
 * on a video that is back is checked again.
 */
final readonly class ReturningFiles
{
    public function __construct(
        private MediaFileRepository          $mediaFileRepository,
        private MediaFileLifecycleRepository $lifecycleRepository,
        private LiveFileRegistrar            $registrar,
        private ReturnedTitle                $returnedTitle,
        private TitlePathResolver            $titlePathResolver,
        private EdgeHashReader               $edgeHashReader,
        private FileTransfer                 $fileTransfer,
        private ResultHandler                $resultHandler,
        private LoggerInterface              $logger,
        private MediaWriteTransaction        $writeTransaction,
        private ?SubtitleChecks              $subtitleChecks = null,
    ) {}

    /** Whether no library holds the folder of the file, so a move to it takes the file out of the library. */
    public function isOutsideEveryLibrary(string $path): bool
    {
        return $this->titlePathResolver->getTitlePath($path) === '';
    }

    /**
     * Closes the row of a file that moved out of every library, which keeps its line, so the file can
     * come back as itself, and says whether it did.
     */
    public function close(int $mediaFileId): bool
    {
        return $this->lifecycleRepository->softDeleteFile($mediaFileId, DbClock::now(), DeleteReason::MOVED)->log($this->resultHandler, __METHOD__)->isSuccess();
    }

    /**
     * The modified time the library held for the file now at `$path` when a move took it from
     * `$libraryPath`, or null when the library never held a file of these bytes there, as when the
     * file was changed or replaced since. A read the database did not answer is a failure.
     *
     * @return Result<int|null>
     */
    public function heldMtime(string $path, string $libraryPath): Result
    {
        $phpPath = WindowsLongPath::forPhp($path);
        clearstatcache(true, $phpPath);
        $size = @filesize($phpPath);
        $hash = $size === false ? null : $this->edgeHashReader->forFile($path);
        if ($size === false || $hash === null) {
            return Result::success('The file could not be read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->mediaFileRepository->findMtimeOfMovedFile(PathNormalizer::normalize($libraryPath), $size, $hash);
    }

    /**
     * Takes the file now at `$path` back into the library and returns its row, or 0 when it could not.
     *
     * A drive that keeps times to two seconds, such as an exFAT disk, can hand the file back with
     * another modified time, so the file gets `$heldMtime`, the one its record holds, first. Its bytes
     * are the same, and with another time the next scan would take it for a changed file.
     */
    public function takeBack(string $path, int $heldMtime): int
    {
        $path = PathNormalizer::normalize($path);
        $phpPath = WindowsLongPath::forPhp($path);
        clearstatcache(true, $phpPath);
        // A link hands on the time of the file it points to, which is another file's to keep.
        if (!is_link($phpPath) && @filemtime($phpPath) !== $heldMtime && !$this->fileTransfer->setModifiedTime($path, $heldMtime)) {
            $this->logger->notice('The modified time that the library held could not be set on ' . LogText::path($path) . ', so the file is registered as a new one.', LogCategory::forClass(self::class));
        }
        $titlePath = $this->titlePathResolver->getTitlePath($path);
        $size = @filesize($phpPath);
        $mtime = @filemtime($phpPath);
        $hash = $this->edgeHashReader->forFile($path);
        $restored = $size === false || $mtime === false || $hash === null
            ? Result::success('', LogLevel::Debug)
            : $this->lifecycleRepository->tryRestoreDeletedFile($path, $size, $mtime, $hash)->log($this->resultHandler, __METHOD__);
        $mediaFileId = $restored->isSuccess() ? (int) $restored->getValue() : 0;
        if ($mediaFileId < 1) {
            return RowCast::int($this->registrar->register($path, $titlePath)['media_file_id'] ?? 0);
        }
        $row = $this->mediaFileRepository->findFileById($mediaFileId)->log($this->resultHandler, __METHOD__);
        $file = $row->isSuccess() ? $row->getValue() : null;
        if ($file !== null) {
            $this->returnedTitle->follow($file->mediaItemId, $titlePath);
            $this->linkToItsTitle($file, $titlePath);
        }
        $this->subtitleChecks?->videoCameBack($mediaFileId)->log($this->resultHandler, __METHOD__);
        $this->logger->verbose('Taken back as the file it was: ' . LogText::path($path), LogCategory::forClass(self::class));

        return $mediaFileId;
    }

    /** Puts the file on the line that {@see LiveFileRegistrar::lineOfReturnedFile()} gives it in the title of its folder. */
    private function linkToItsTitle(MediaFile $file, string $titlePath): void
    {
        $this->writeTransaction->run(function () use ($file, $titlePath): Result {
            $line = $this->registrar->lineOfReturnedFile($file, $titlePath);

            return $line < 1 || $line === $file->mediaItemId
                ? Result::success('', LogLevel::Debug)
                : $this->lifecycleRepository->relinkMediaFileItem($file->id, $line);
        })?->log($this->resultHandler, __METHOD__);
    }
}
