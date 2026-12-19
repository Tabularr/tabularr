<?php

declare(strict_types=1);

namespace App\Web\Services\Files;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Database\MediaInfoRepository;
use App\Streaming\HlsSubject;
use App\Tasks\Execution\History\TrashCompanionLocator;
use App\Tasks\Staging\StagedOutputLocator;
use App\Tasks\Staging\StagedOutputRepository;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * Turns a player's route into the file it converts or reads a subtitle from, for the three
 * kinds of file a player opens: a library file, a staged output, and a trash copy.
 *
 * Each kind is found by the authority its own serve route uses, so a player route reaches no
 * file its serve route would not send byte for byte. A library file goes through
 * {@see PlayableFileLocator}, a staged output through {@see StagedOutputLocator}, which serves
 * only an output its row names, and a trash copy through {@see TrashCompanionLocator}, which
 * serves only a path inside a trash folder. The request never carries a path.
 *
 * A refusal comes back as the response to send, with the same status and wording the serve
 * route gives for the same case.
 */
class PlaybackSubjects
{
    public function __construct(
        private readonly PlayableFileLocator    $playableFiles,
        private readonly MediaInfoRepository    $mediainfoRepository,
        private readonly StagedOutputLocator    $stagedOutputLocator,
        private readonly StagedOutputRepository $stagedOutputs,
        private readonly TrashCompanionLocator  $trashCopies,
        private readonly MediaInfoVersionReader $versions,
        private readonly ResultHandler          $resultHandler,
        private readonly LoggerInterface        $logger,
    ) {}

    /**
     * The key of the file the route names, without looking for the file, or a 400 for a route
     * whose ids are not ids. Stopping a session uses it, because a session ends after its file
     * is gone too.
     *
     * @return non-empty-string|Response
     */
    public function keyFor(Request $request, PlaybackSource $source): string|Response
    {
        return match ($source) {
            PlaybackSource::LibraryFile => $request->getIntRoute('mediaFileId', 0) > 0
                ? HlsSubject::mediaFileKey($request->getIntRoute('mediaFileId', 0))
                : $this->invalid('Invalid media_file_id', 'media_file_id=' . $request->getIntRoute('mediaFileId', 0)),
            PlaybackSource::StagedOutput => $request->getIntRoute('id', 0) > 0 && $request->getIntRoute('index', -1) >= 0
                ? HlsSubject::stagedOutputKey($request->getIntRoute('id', 0), $request->getIntRoute('index', -1))
                : $this->invalid('Invalid staged output', 'staged_id=' . $request->getIntRoute('id', 0) . ' index=' . $request->getIntRoute('index', -1)),
            PlaybackSource::TrashCopy => $request->getIntRoute('id', 0) > 0
                ? HlsSubject::trashCopyKey($request->getIntRoute('id', 0))
                : $this->invalid('Invalid trash copy', 'copy_id=' . $request->getIntRoute('id', 0)),
        };
    }

    /**
     * The file the route names, or the refusal to send.
     *
     * @param string $context The caller, for the log line of a refusal.
     */
    public function resolve(Request $request, PlaybackSource $source, string $context): HlsSubject|Response
    {
        $key = $this->keyFor($request, $source);
        if ($key instanceof Response) {
            return $key;
        }

        return match ($source) {
            PlaybackSource::LibraryFile => $this->libraryFile($request->getIntRoute('mediaFileId', 0), $context),
            PlaybackSource::StagedOutput => $this->stagedOutput($request->getIntRoute('id', 0), $request->getIntRoute('index', -1), $context),
            PlaybackSource::TrashCopy => $this->trashCopy($request->getIntRoute('id', 0), $context),
        };
    }

    /**
     * Library file `$mediaFileId`, or the trashed copy of its row, found as its serve route finds
     * it, or the refusal to send.
     *
     * @param string $context The caller, for the log line of a refusal.
     */
    public function libraryFile(int $mediaFileId, string $context): HlsSubject|Response
    {
        $located = $this->playableFiles->locate($mediaFileId, $context);
        if ($located instanceof Response) {
            return $located;
        }

        // A trashed version keeps no MediaInfo record, and neither does a file no scan has read,
        // so the length of such a file is read from the file itself, because a session with no
        // length writes no playlist and its player waits for one that never comes.
        return HlsSubject::mediaFile($mediaFileId, $located, function () use ($mediaFileId, $located): ?float {
            $read = $this->mediainfoRepository->findRecordByMediaFileId($mediaFileId)->log($this->resultHandler, __METHOD__);
            $stored = $read->isFailure() ? null : $read->getValue()?->general?->duration;

            return $stored !== null && $stored > 0 ? $stored : $this->probedLength($located, 'media_file_id=' . $mediaFileId);
        });
    }

    private function stagedOutput(int $stagedId, int $index, string $context): HlsSubject|Response
    {
        $path = $this->stagedOutputLocator->playablePath($stagedId, $index);
        if ($path === false) {
            $this->logger->warning($context . ' found the drive not answering staged_id=' . $stagedId . ' index=' . $index, LogCategory::forClass(self::class));
            return ApiResponder::error('The drive that holds this staged output is not answering.', 503, 'unavailable');
        }
        if ($path === null || $path === '') {
            $this->logger->notice($context . ' not found staged_id=' . $stagedId . ' index=' . $index, LogCategory::forClass(self::class));
            return ApiResponder::error('This staged output is no longer waiting.', 404, 'not_found');
        }

        // The length read when the output was staged, and MediaInfo's answer for an output
        // that was staged without one.
        return HlsSubject::stagedOutput($stagedId, $index, $path, function () use ($stagedId, $index, $path): ?float {
            $found = $this->stagedOutputs->find($stagedId)->log($this->resultHandler, __METHOD__);
            $file = $found->isFailure() ? null : ($found->getValue()?->files[$index] ?? null);

            return $file?->probe->durationSeconds ?? $this->probedLength($path, 'staged_id=' . $stagedId . ' index=' . $index);
        });
    }

    private function trashCopy(int $copyId, string $context): HlsSubject|Response
    {
        $located = $this->trashCopies->path($copyId)->log($this->resultHandler, __METHOD__);
        if ($located->isFileSystemFailure()) {
            return ApiResponder::error('The drive that holds the trashed copy is not answering.', 503, 'unavailable');
        }
        if ($located->isFailure()) {
            return ApiResponder::error('Unable to read the trash record', 500, 'db_error');
        }
        $path = $located->getValue();
        if ($path === '') {
            $this->logger->notice($context . ' found trash copy unavailable copy_id=' . $copyId, LogCategory::forClass(self::class));
            return ApiResponder::error('The trashed copy is no longer available', 404, 'not_found');
        }

        return HlsSubject::trashCopy($copyId, $path, fn(): ?float => $this->probedLength($path, 'copy_id=' . $copyId));
    }

    /** MediaInfo's length of a file that has no row to read it from. */
    private function probedLength(string $path, string $context): ?float
    {
        $probed = $this->versions->probe($path, 0, $context)->log($this->resultHandler, __METHOD__);

        return $probed->isFailure() ? null : $probed->getValue()->general?->duration;
    }

    private function invalid(string $message, string $subject): Response
    {
        $this->logger->notice('Player route refused: ' . $subject, LogCategory::forClass(self::class));

        return ApiResponder::error($message, 400, 'validation_error');
    }
}
