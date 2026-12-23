<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;

/**
 * Puts a new copy of a video in the place of the copy that waits in a Staged Files row, as Edit
 * Subtitle Tracks in Staged Files does once it has written a person's cues into a new copy.
 *
 * The row then names the new copy, with the probe and the size read from it, so Staged Files shows
 * the edited copy, Accept places it, and Reject removes it, while the video in the library is never
 * touched. The old copy is removed only once the row names the new one. A row that was decided, or
 * whose Accept started, while the edit ran is left as it is, and the new copy is removed, because
 * the person's decision was about the copy they had.
 */
class StagedCopyReplacer
{
    /** Why a new copy was not put in place of a copy whose row a decision already took. */
    public const string DECIDED = 'The copy no longer waits in *Staged Files*, because it was accepted or rejected while the edit ran, so the edit was not kept.';

    public function __construct(
        private readonly StagedOutputRepository $stagedOutputs,
        private readonly StagedOutputProber     $prober,
        private readonly StagedOutputNotifier   $notifier,
        private readonly OutputTempPathProvider $outputTemps,
        private readonly ResultHandler          $resultHandler,
        private readonly LoggerInterface        $logger,
    ) {}

    /**
     * Puts `$newCopy` in the place of the copy at `$oldCopy` in staged row `$stagedId`.
     *
     * @return Result<null>
     */
    public function replace(int $stagedId, string $oldCopy, string $newCopy): Result
    {
        $found = $this->stagedOutputs->find($stagedId)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return $this->discard($newCopy, $found);
        }
        $row = $found->getValue();
        $busy = $this->stagedOutputs->idsBeingAccepted()->log($this->resultHandler, __METHOD__);
        if ($busy->isFailure()) {
            return $this->discard($newCopy, $busy);
        }
        if (!$row instanceof StagedOutput || isset($busy->getValue()[$row->id])) {
            return $this->discard($newCopy, Result::fileNotFoundFailure(NameMark::fromStars(self::DECIDED), LogLevel::Notice));
        }

        clearstatcache(true, WindowsLongPath::forPhp($newCopy));
        $newSize = @filesize(WindowsLongPath::forPhp($newCopy));
        if ($newSize === false) {
            return Result::fileNotFoundFailure('The edited copy is missing: ' . LogText::path($newCopy))->withCategory(LogCategory::forClass(self::class));
        }
        $files = [];
        $bytes = $row->bytes;
        $replaced = false;
        foreach ($row->files as $file) {
            if (!$replaced && $file->role->holdsTemp() && PathNormalizer::equalsOnDisk($file->tempPath, $oldCopy)) {
                clearstatcache(true, WindowsLongPath::forPhp($oldCopy));
                $oldSize = @filesize(WindowsLongPath::forPhp($oldCopy));
                $bytes += $newSize - ($oldSize === false ? 0 : $oldSize);
                $files[] = new StagedFile(
                    $newCopy,
                    $file->finalPath,
                    $file->role,
                    $file->kind,
                    $file->startSeconds,
                    $file->lengthSeconds,
                    $file->probe === null ? null : $this->prober->probe($newCopy),
                    $file->sourceSize,
                    $file->sourceMtime,
                    $file->sourceIdentity,
                    $file->fromPath,
                    $file->sourceEdges,
                    $file->addedSubtitles,
                );
                $replaced = true;
                continue;
            }
            $files[] = $file;
        }
        if (!$replaced) {
            return $this->discard($newCopy, Result::fileNotFoundFailure(NameMark::fromStars(self::DECIDED), LogLevel::Notice));
        }

        $written = $this->stagedOutputs->replaceFiles($row->id, $files, max(0, $bytes))->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return $this->discard($newCopy, $written);
        }
        // The row names the new copy now, so the old one is no output of anything.
        if (is_file(WindowsLongPath::forPhp($oldCopy)) && !@unlink(WindowsLongPath::forPhp($oldCopy))) {
            $this->logger->warning('Could not remove the copy the edit replaced: ' . LogText::path($oldCopy), LogCategory::forClass(self::class));
        }
        $this->outputTemps->release($oldCopy);
        $this->notifier->changed([$row->id]);

        return Result::success(NameMark::fromStars('The edited copy waits in *Staged Files* in place of the copy it was made from.'));
    }

    /**
     * Removes a new copy that will not be kept and returns why.
     *
     * @param Result<mixed> $why
     * @return Result<null>
     */
    private function discard(string $newCopy, Result $why): Result
    {
        if (is_file(WindowsLongPath::forPhp($newCopy)) && !@unlink(WindowsLongPath::forPhp($newCopy))) {
            $this->logger->warning('Could not remove an edited copy that was not kept: ' . LogText::path($newCopy), LogCategory::forClass(self::class));
        }
        $this->outputTemps->release($newCopy);

        return Result::fileSystemFailure(ReaderMessage::of($why), $why->getLogLevel())->withCause($why)->withCategory(LogCategory::forClass(self::class));
    }
}
