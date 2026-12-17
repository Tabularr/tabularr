<?php

declare(strict_types=1);

namespace App\Web\Services\Files;

use App\Core\Files\DiskOps;
use App\Core\Files\LinkAtEnd;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LinkedFileRoots;
use App\Library\Access\LinkedFileRule;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileRepository;
use App\Library\Models\MediaFile;
use App\Library\Restore\TrashSourceResolver;
use App\Library\Scanner\ShareMountPoints;
use App\Web\Http\ApiResponder;
use App\Web\Http\Response;

/**
 * Where the bytes behind a `media_files.id` are, for any endpoint that has to open the
 * file itself: HLS transcoding, direct streaming, embedded-subtitle extraction.
 *
 * A soft-deleted row resolves through {@see TrashSourceResolver}, the same authority
 * {@see \App\Web\Controllers\FileServeController::serveTrashedVersion()} uses. That
 * resolver is the security boundary for the trashed branch. It answers only with the
 * absolute path the app recorded when it moved the file, or, for a row predating that
 * column, with a hit from a search rooted at the configured trash directory. Neither can
 * name a path the user did not already reach byte for byte through
 * `/ui/files/{id}/trashed-serve`, so this widens no exposure.
 *
 * Refusing a trashed row instead would leave the raw byte serve as the only reader, so
 * the preview modal would fall back to direct play, and a trashed MKV carrying E-AC-3 or
 * DTS audio, which no browser decodes, would play its video in silence.
 *
 * A live row's stored path, with traversal collapsed, must sit inside a library or work folder,
 * and so must a file found beside one, such as an external subtitle, given to {@see locatePath()}.
 * A linked folder may point outside those roots. A file that is itself a symbolic link must also
 * resolve inside a root, and so must a trashed copy that is one. The path must open as a
 * readable regular file.
 *
 * A file ends in a link when its real path is not its folder's real path and its own name. Both
 * real paths are single answers, so a link swapped in or out between two questions cannot make
 * a file outside every root read as a plain file. Asking `is_link()` beside `realpath()` did
 * that: measured on Debian 13 on 2026-11-11, 143 of 400 serves of a file swapped in a loop for a
 * link to a file outside every library resolved to the outside file. The caller streams the
 * path with {@see Response::serveFile()} given `resolved`, which refuses a link found there.
 *
 * Every question about the file goes through {@see UnreachableRootGuard}, which asks a share
 * from a child, so a file on a share that gives no answer is refused at once with a 503
 * rather than holding the request for the mount's timeout. A file that is not there, under a
 * folder where {@see ShareMountPoints} places a share that is away, is refused with the same
 * 503, because its share is not mounted and nothing says the file is gone.
 *
 * The refusal comes back as a ready-made {@see Response} rather than a reason code, so
 * the status, the client-facing wording and the server log line for each case are
 * written once and next to each other.
 */
final class PlayableFileLocator
{
    public function __construct(
        private readonly MediaFileRepository $mediaFileRepository,
        private readonly LinkedFileRule      $linkedFileRule,
        private readonly TrashSourceResolver $trashSourceResolver,
        private readonly LoggerInterface     $logger,
        private readonly UnreachableRootGuard $rootGuard,
        private readonly ShareMountPoints $shareMounts,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * @param string $context Caller tag for the log line, such as '[FileStreamController] hlsAsset'.
     * @param bool $allowTrashedCopy Set false for an endpoint that must only ever open a live file.
     * @return Response|non-empty-string The canonical path to open, or the refusal to return.
     */
    public function locate(int $mediaFileId, string $context, bool $allowTrashedCopy = true): Response|string
    {
        $read = $this->mediaFileRepository->findFileById($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $this->refuse($context, 'database_failed media_file_id=' . $mediaFileId, ReaderMessage::of($read), 503, 'db_error');
        }
        $file = $read->getValue();
        if ($file === null) {
            return $this->refuse($context, 'file_not_found media_file_id=' . $mediaFileId, 'File not found', 404, 'not_found');
        }

        return $this->locateFile($file, $context, $allowTrashedCopy);
    }

    /**
     * The path to open for an already loaded row, or the same refusal as {@see locate()}.
     *
     * @return Response|non-empty-string
     */
    public function locateFile(MediaFile $file, string $context, bool $allowTrashedCopy = true): Response|string
    {
        $mediaFileId = $file->id;
        if ($file->deletedAt !== null) {
            if (!$allowTrashedCopy) {
                return $this->refuse($context, 'file_not_found media_file_id=' . $mediaFileId, 'File not found', 404, 'not_found');
            }
            if ($this->refusesNulByte($file->trashedPath ?? '', 'The trashed path of media_file_id=' . $mediaFileId)) {
                return $this->refuse($context, 'file_not_accessible media_file_id=' . $mediaFileId, 'File not accessible on disk', 404, 'not_found');
            }

            $source = $this->trashSourceResolver->resolve($file, null, $this->rootGuard);
            if ($source === null && $file->trashedPath !== null && $file->trashedPath !== '' && $this->rootGuard->isMarked($file->trashedPath)) {
                return $this->silent($context, 'media_file_id=' . $mediaFileId, $file->trashedPath);
            }
            $answers = $source === null ? [] : $this->rootGuard->ask([
                [DiskOps::READABLE, $source->path],
                [UnreachableRootGuard::landingOp(), $source->path],
                [UnreachableRootGuard::landingOp(), dirname($source->path)],
                [DiskOps::READ, $source->path, 1],
            ]);
            if ($source !== null && !array_key_exists(3, $answers)) {
                return $this->silent($context, 'media_file_id=' . $mediaFileId, $source->path);
            }
            $gone = $source === null ? self::whatHappenedTo($file) : null;
            if ($gone !== null) {
                return $this->refuse($context, 'library_file_retired media_file_id=' . $mediaFileId . ' reason=' . $file->deletedReason, $gone, 404, 'not_found');
            }
            if ($source === null || ($answers[0] ?? false) !== true) {
                return $this->refuse(
                    $context,
                    'trashed_copy_unavailable media_file_id=' . $mediaFileId,
                    'The trashed copy is no longer available',
                    404,
                    'not_found',
                );
            }

            $realTrashedPath = $answers[1] ?? false;
            if (!is_string($realTrashedPath) || $realTrashedPath === '') {
                return $this->refuse(
                    $context,
                    'realpath_failed media_file_id=' . $mediaFileId . ' path=' . $source->path,
                    'Unable to resolve file path',
                    404,
                    'not_found',
                );
            }

            if (LinkAtEnd::of($source->path, $realTrashedPath, $answers[2] ?? false)) {
                $roots = $this->roots();
                if ($roots === null || !$roots->hold($realTrashedPath)) {
                    return $this->refuse(
                        $context,
                        'access_denied media_file_id=' . $mediaFileId . ' path=' . $realTrashedPath,
                        'Access denied: file is outside all library paths',
                        403,
                        'access_denied',
                    );
                }
            }

            return $realTrashedPath;
        }

        return $this->locateLive($file->filePath, $context, 'media_file_id=' . $mediaFileId);
    }

    /**
     * What happened to a library file whose row was retired without a copy in the trash, or null
     * for a row a task trashed. A player open on the file reads it, because the row it opened on
     * is gone while the file may still be on disk under a new row, as after a copy over it.
     */
    private static function whatHappenedTo(MediaFile $file): ?string
    {
        return match (strtolower(trim((string) $file->deletedReason))) {
            DeleteReason::CHANGED => 'The file changed on disk after the player opened it. Open it again to play it as it is now.',
            DeleteReason::RENAMED => 'The file was renamed after the player opened it. Open it again under its new name.',
            DeleteReason::MOVED => 'The file moved to another folder after the player opened it. Open it again in its new folder.',
            DeleteReason::MISSING => 'The file is no longer on disk.',
            DeleteReason::MEDIA_MANAGER_UPGRADED => 'A media manager replaced the file with an upgrade after the player opened it.',
            DeleteReason::EXCLUDED => 'An exclusion rule now hides the file from its library.',
            DeleteReason::LIBRARY_DELETED => 'The library that held the file was deleted.',
            DeleteReason::LIBRARY_PATH_DELETED => 'The library folder that held the file was removed from its library.',
            DeleteReason::DUPLICATE_LIVE_PATH => 'The file is listed under another row now. Open it again to play it.',
            default => null,
        };
    }

    /**
     * The real path to open for a file the app found beside a library file, such as an
     * external subtitle, held to the same rule as a live row: inside a root, and a link only
     * when it resolves inside one.
     *
     * @return Response|non-empty-string
     */
    public function locatePath(string $path, string $context): Response|string
    {
        return $this->locateLive($path, $context, 'sidecar');
    }

    /**
     * The questions {@see locatePath()} asks of `$path`. A caller asks them first in its own
     * {@see UnreachableRootGuard::ask()}, so one child answers its questions and these, and
     * hands the answers to {@see locateAnswered()}.
     *
     * The file's first byte is asked last, so the child opens it before this process does. A
     * Mac's SMB client answers a stat from its cache after the server goes silent, and an open
     * then waits for the server. Measured on macOS 27 on 2026-11-11, a request whose child
     * stat()ed the file of a dropped share waited 150 s in its own open().
     *
     * @return list<array{0: string, 1: string, 2?: int}>
     */
    public static function questionsFor(string $path): array
    {
        return [
            [DiskOps::IS_FILE, $path],
            [DiskOps::READABLE, $path],
            [UnreachableRootGuard::landingOp(), $path],
            [UnreachableRootGuard::landingOp(), dirname($path)],
            [DiskOps::READ, $path, 1],
        ];
    }

    /**
     * {@see locatePath()}'s answer from the guard's answers to questions that began with
     * {@see questionsFor()} of `$path`. A link still asks for the real paths of the roots.
     *
     * @param array<int, mixed> $answers
     * @return Response|non-empty-string
     */
    public function locateAnswered(string $path, array $answers, string $context): Response|string
    {
        return $this->judgeLive($path, $answers, $context, 'sidecar');
    }

    /**
     * @param string $subject What the log line names, such as `media_file_id=5` or `sidecar`.
     * @return Response|non-empty-string
     */
    private function locateLive(string $filePath, string $context, string $subject): Response|string
    {
        $asked = $filePath === '' || PathNormalizer::holdsNulByte($filePath) ? [] : $this->rootGuard->ask(self::questionsFor($filePath));

        return $this->judgeLive($filePath, $asked, $context, $subject);
    }

    /**
     * Whether a stored path holds a NUL byte, which names no file, logging the refusal at
     * Warning with the byte shown as `\0`, so no refusal line written after it carries the path.
     */
    private function refusesNulByte(string $path, string $whose): bool
    {
        return PathNormalizer::refuseNulByte($path, $whose)->log($this->resultHandler, __METHOD__)->isFailure();
    }

    /**
     * @param array<int, mixed> $answers The guard's answers to {@see questionsFor()}.
     * @return Response|non-empty-string
     */
    private function judgeLive(string $filePath, array $answers, string $context, string $subject): Response|string
    {
        if ($this->refusesNulByte($filePath, 'A path to play (' . $subject . ')')) {
            return $this->refuse($context, 'file_not_accessible ' . $subject, 'File not accessible on disk', 404, 'not_found');
        }
        if ($filePath !== '' && !array_key_exists(4, $answers)) {
            return $this->silent($context, $subject, $filePath);
        }
        if ($filePath !== '' && ($answers[0] ?? false) !== true && $this->shareMounts->unmountedHolding([$filePath], false) !== []) {
            return $this->refuse(
                $context,
                'share_not_mounted ' . $subject . ' path=' . $filePath,
                'The share that holds this file is not mounted',
                503,
                'unavailable',
            );
        }
        if ($filePath === '' || ($answers[0] ?? false) !== true || ($answers[1] ?? false) !== true) {
            return $this->refuse(
                $context,
                'file_not_accessible ' . $subject . ' path=' . $filePath,
                'File not accessible on disk',
                404,
                'not_found',
            );
        }

        $roots = $this->roots();
        if ($roots === null) {
            return $this->refuse(
                $context,
                'library_paths_unreadable ' . $subject,
                'Unable to verify file path security',
                500,
                'server_error',
            );
        }

        $realFilePath = $answers[2] ?? false;
        if (!is_string($realFilePath) || $realFilePath === '') {
            return $this->refuse(
                $context,
                'realpath_failed ' . $subject . ' path=' . $filePath,
                'Unable to resolve file path',
                404,
                'not_found',
            );
        }

        if ($roots->allows(PathNormalizer::collapseTraversal($filePath), $realFilePath, $answers[3] ?? false)) {
            return $realFilePath;
        }

        return $this->refuse(
            $context,
            'access_denied ' . $subject . ' path=' . $realFilePath,
            'Access denied: file is outside all library paths',
            403,
            'access_denied',
        );
    }

    /** The roots a link is held to, with their landings asked through the guard, or null when they cannot be read. */
    private function roots(): ?LinkedFileRoots
    {
        return $this->linkedFileRule->roots(
            fn(array $roots): array => $this->rootGuard->ask(array_map(static fn(string $root): array => [UnreachableRootGuard::landingOp(), $root], $roots)),
        );
    }

    /** The refusal of a file whose share gave no answer, which a later try may not meet. */
    private function silent(string $context, string $subject, string $path): Response
    {
        return $this->refuse(
            $context,
            'drive_not_answering ' . $subject . ' path=' . $path,
            'The drive that holds this file is not answering',
            503,
            'unavailable',
        );
    }

    /** Log the refusal where it happened, and build the response the caller returns. */
    private function refuse(string $context, string $logLine, string $message, int $status, string $code): Response
    {
        $this->logger->log($status === 403 || $status >= 500 ? LogLevel::Warning : LogLevel::Notice, $context . ' ' . $logLine, LogCategory::forClass(self::class));

        return ApiResponder::error($message, $status, $code);
    }
}
