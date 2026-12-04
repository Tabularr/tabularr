<?php

declare(strict_types=1);

namespace App\Web\Services\Files;

use App\Core\Files\LinkAtEnd;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Files\MediaFileRepository;
use App\Web\Http\ApiResponder;
use App\Web\Http\Response;

/**
 * Where the bytes of a file to download are, held to the rule Upload Files keeps for the
 * folder it writes into. See docs/SECURITY.md "Download File reaches what Upload reaches".
 *
 * The path comes from the `media_files` row, never from the request, and only a live row
 * downloads. Its folder must be spelled inside a library before the disk is asked anything,
 * so a row naming a share on another computer makes no connection. The folder must then land
 * inside a library, so a linked folder that leads out of every library is refused, and a file
 * that is itself a link must land in such a folder too. A work folder is not a library here,
 * as it is not for Upload.
 *
 * Every disk question goes through {@see UnreachableRootGuard}, so a share that gives no
 * answer is refused at once with a 503. The answer is the file's real path, which the caller
 * streams with {@see Response::serveFile()} given `resolved`, so a link swapped in after the
 * check sends nothing.
 */
final class DownloadFileLocator
{
    /** The refusal of a file outside every library folder. */
    public const string OUTSIDE_LIBRARIES = 'Files can only be downloaded from a library folder.';

    private readonly LibraryPathGuard $libraryPathGuard;

    public function __construct(
        private readonly MediaFileRepository $mediaFileRepository,
        LibraryPathGuard $libraryPathGuard,
        private readonly UnreachableRootGuard $rootGuard,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
    ) {
        $this->libraryPathGuard = $libraryPathGuard->bounded($rootGuard);
    }

    /**
     * The real path to stream for the file `$mediaFileId` names, with the name to save it
     * under, or the refusal to return.
     *
     * @return Response|array{path: non-empty-string, name: string}
     */
    public function locate(int $mediaFileId): Response|array
    {
        $read = $mediaFileId > 0 ? $this->mediaFileRepository->findFileById($mediaFileId)->log($this->resultHandler, __METHOD__) : null;
        if ($read?->isFailure() === true) {
            return $this->refuse('database_failed media_file_id=' . $mediaFileId, ReaderMessage::of($read), 503, 'db_error');
        }
        $file = $read?->getValue();
        if ($file === null || $file->deletedAt !== null || $file->filePath === ''
            || PathNormalizer::refuseNulByte($file->filePath, 'The stored path of media_file_id=' . $mediaFileId)->log($this->resultHandler, __METHOD__)->isFailure()) {
            return $this->refuse('file_not_found media_file_id=' . $mediaFileId, 'File not found', 404, 'not_found');
        }

        $path = $file->filePath;
        $folder = PathNormalizer::normalize(dirname($path));
        $subject = 'media_file_id=' . $mediaFileId . ' path=' . $path;
        if (!$this->libraryPathGuard->spellsLibraryFolder($folder)) {
            return $this->refuse('outside_libraries ' . $subject, self::OUTSIDE_LIBRARIES, 403, 'access_denied');
        }

        $answers = $this->rootGuard->ask(PlayableFileLocator::questionsFor($path));
        if (!array_key_exists(4, $answers)) {
            return $this->refuse('drive_not_answering ' . $subject, 'The drive that holds this file is not answering', 503, 'unavailable');
        }
        $realPath = $answers[2] ?? false;
        if (($answers[0] ?? false) !== true || ($answers[1] ?? false) !== true || !is_string($realPath) || $realPath === '') {
            return $this->refuse('file_not_accessible ' . $subject, 'File not accessible on disk', 404, 'not_found');
        }

        // The folder lands inside a library, and a file that is a link lands in such a folder too.
        $linked = LinkAtEnd::of($path, $realPath, $answers[3] ?? false);
        if (!$this->libraryPathGuard->reachesLibraryFolder($folder)
            || ($linked && !$this->libraryPathGuard->reachesLibraryFolder(PathNormalizer::normalize(dirname($realPath))))) {
            return $this->refuse('access_denied ' . $subject . ' real=' . $realPath, self::OUTSIDE_LIBRARIES, 403, 'access_denied');
        }

        return ['path' => $realPath, 'name' => $file->filename !== '' ? $file->filename : basename($path)];
    }

    /** Log the refusal where it happened, and build the response the caller returns. */
    private function refuse(string $logLine, string $message, int $status, string $code): Response
    {
        $this->logger->log($status === 403 || $status >= 500 ? LogLevel::Warning : LogLevel::Notice, 'Download refused: ' . $logLine, LogCategory::forClass(self::class));

        return ApiResponder::error($message, $status, $code);
    }
}
