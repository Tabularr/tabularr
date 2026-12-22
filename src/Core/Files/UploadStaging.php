<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;

/**
 * The staging files a browser upload writes into, one per uploaded file, and the rules for
 * appending a chunk to one.
 *
 * A staging file lives in the destination folder's {@see TempDirectoryNames::OUTPUT}
 * directory, which the walk, the scan and the watcher never see. Being beside the destination
 * also makes the install a same-device rename. The file never carries the real name or its
 * extension, and its name is a {@see TempDirectoryNames::waitingName()}, so no media server lists a
 * partial upload, although Plex reads a hidden folder that a library scan names.
 *
 * A chunk is written only at the offset where the staging file ends, and it is kept only
 * when its CRC-32 matches the one the sender computed. A chunk that fails either check is
 * cut back off, so the staging file only ever holds bytes that were verified in order.
 * The completion marker is written after the last chunk is flushed to disk, and it is the
 * only signal the upload task trusts. A size equal to the expected size is not enough,
 * because the last chunk's checksum is compared after its bytes are on disk.
 *
 * CRC-32 rather than a cryptographic hash, because the browser has to compute it too and
 * `crypto.subtle` exists only in a secure context. A plain-HTTP LAN install has none. The
 * check guards against transmission damage rather than an adversary, which already holds
 * the session this endpoint requires.
 */
final class UploadStaging
{
    /** The start of every staging file's name. */
    public const string FILE_PREFIX = 'upload-';

    /**
     * The extension staging files had before they took a {@see TempDirectoryNames::waitingName()}. An
     * upload that an earlier version began keeps its file under this name until it ends.
     */
    private const string EARLIER_EXTENSION = '.upload';

    /** Appended to a staging path to name its completion marker. */
    public const string COMPLETE_SUFFIX = '.complete';

    /** How much of a chunk is read from the request at a time. */
    private const int READ_BYTES = 1048576;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly FileTransfer    $fileTransfer,
    ) {}

    /**
     * The staging path for entry `$index` of the upload identified by `$stagingId`.
     *
     * The name carries the staging id and the index rather than the uploaded file's name, so a
     * long file name cannot push the staging path past a filesystem limit. A staging file that an
     * earlier version began under its own name keeps that name, so its upload goes on into it.
     */
    public static function pathFor(string $destinationDir, string $stagingId, int $index): string
    {
        $folder = rtrim($destinationDir, '/\\') . '/' . TempDirectoryNames::OUTPUT . '/';
        $name = sprintf('%s%s-%04d', self::FILE_PREFIX, $stagingId, $index);
        $earlier = $folder . $name . self::EARLIER_EXTENSION;

        return is_file(WindowsLongPath::forPhp($earlier)) ? $earlier : $folder . TempDirectoryNames::waitingName($name, '');
    }

    /**
     * The staging id of an upload's staging file or completion marker named `$name`, or null
     * when the name is neither, so a sweep can tell the files of one upload apart from a
     * person's file. A name an earlier version gave is one too.
     */
    public static function stagingIdOf(string $name): ?string
    {
        $pattern = '/^\\.?' . preg_quote(self::FILE_PREFIX, '/') . '([0-9a-f]{16}|[0-9a-f]{32})-[0-9]{4,}'
            . '(?:' . preg_quote(self::EARLIER_EXTENSION, '/') . '|' . preg_quote(TempDirectoryNames::WAITING_ENDING, '/') . ')'
            . '(?:' . preg_quote(self::COMPLETE_SUFFIX, '/') . ')?$/D';

        return preg_match($pattern, $name, $match) === 1 ? $match[1] : null;
    }

    /** The marker that says every byte of `$stagingPath` arrived and was verified. */
    public static function markerPathFor(string $stagingPath): string
    {
        return $stagingPath . self::COMPLETE_SUFFIX;
    }

    /**
     * Create the empty staging file, and its `.tmp/` directory when that is missing.
     *
     * A file of zero bytes is complete as soon as it exists, so its marker is written here
     * and the sender has nothing to send.
     *
     * @return Result<null>
     */
    public function create(string $stagingPath, int $expectedSize): Result
    {
        $directory = dirname($stagingPath);
        $created = $this->fileTransfer->createDirectory($directory);
        if ($created->isFailure()) {
            return Result::fileSystemFailure('Could not create the upload staging folder: ' . LogText::path($directory))
                ->withCause($created)->withCategory(LogCategory::forClass(self::class));
        }

        // `x` fails when the file exists, so two uploads can never share a staging file.
        $handle = @fopen($stagingPath, 'xb');
        if ($handle === false) {
            return Result::fileSystemFailure('Could not create the upload staging file: ' . LogText::path($stagingPath))
                ->withCategory(LogCategory::forClass(self::class));
        }
        fclose($handle);

        if ($expectedSize === 0 && @file_put_contents(self::markerPathFor($stagingPath), '') === false) {
            $this->discard($stagingPath);

            return Result::fileSystemFailure('Could not mark an empty upload complete: ' . LogText::path($stagingPath))
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Staging file created.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** How many bytes the staging file holds, or null when it is gone. */
    public function receivedBytes(string $stagingPath): ?int
    {
        clearstatcache(true, $stagingPath);
        if (!is_file($stagingPath)) {
            return null;
        }

        $size = @filesize($stagingPath);

        return $size === false ? null : $size;
    }

    /** True once the last chunk was verified and flushed. */
    public function isComplete(string $stagingPath): bool
    {
        $marker = self::markerPathFor($stagingPath);
        clearstatcache(true, $marker);

        return is_file($marker);
    }

    /**
     * Append one chunk read from `$input` at `$offset`, and keep it only when it is intact.
     *
     * A refusal the sender can recover from is a success carrying the status and the byte
     * count to resume from. A failure means the upload cannot continue: the staging file is
     * gone, the chunk overruns the file, or the disk refused the write.
     *
     * @param resource    $input          The request body.
     * @param string      $checksum       The sender's CRC-32 of this chunk, as 8 hex digits.
     * @param int|null    $declaredLength The request's Content-Length, when it sent one.
     * @return Result<ChunkReceipt>
     */
    public function append(
        string $stagingPath,
        int    $expectedSize,
        int    $offset,
        mixed  $input,
        string $checksum,
        ?int   $declaredLength,
    ): Result {
        if (!is_file($stagingPath)) {
            return Result::fileNotFoundFailure('This upload was canceled or has expired.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if ($this->isComplete($stagingPath)) {
            // A retry of the last chunk whose answer was lost on the way back.
            return $this->receipt(ChunkStatus::OffsetMismatch, $expectedSize, true);
        }
        if (!is_resource($input)) {
            return Result::invalidArgumentFailure('The chunk has no body.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $handle = @fopen($stagingPath, 'r+b');
        if ($handle === false) {
            return Result::fileSystemFailure('Could not open the upload staging file: ' . LogText::path($stagingPath))
                ->withCategory(LogCategory::forClass(self::class));
        }

        try {
            // A second request for the same file, from a retry that overtook its original,
            // waits its turn by resyncing rather than blocking a PHP thread.
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                return $this->receipt(ChunkStatus::OffsetMismatch, $this->sizeOf($handle), false);
            }

            $size = $this->sizeOf($handle);
            if ($size !== $offset) {
                return $this->receipt(ChunkStatus::OffsetMismatch, $size, false);
            }

            return $this->writeChunk($handle, $stagingPath, $expectedSize, $offset, $input, $checksum, $declaredLength);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Delete a staging file and its marker, and the `.tmp/` directory when nothing else is
     * using it.
     *
     * It is also how a finished upload clears its marker, because the install renamed the
     * staging file away and leaves the marker behind.
     */
    public function discard(string $stagingPath): void
    {
        foreach ([$stagingPath, self::markerPathFor($stagingPath)] as $path) {
            if (is_file($path) && !@unlink($path)) {
                $this->logger->warning('Could not delete the upload staging file ' . LogText::path($path), LogCategory::forClass(self::class));
            }
        }

        // A directory that still holds another job's file stays, which is the intended outcome.
        $directory = dirname($stagingPath);
        if (TempDirectoryNames::isOutputTempDirectory($directory)) {
            $this->fileTransfer->removeEmptyWaitingFolder($directory);
        }
    }

    /**
     * @param resource $handle
     * @param resource $input
     * @return Result<ChunkReceipt>
     */
    private function writeChunk(
        mixed  $handle,
        string $stagingPath,
        int    $expectedSize,
        int    $offset,
        mixed  $input,
        string $checksum,
        ?int   $declaredLength,
    ): Result {
        if (fseek($handle, $offset) !== 0) {
            return Result::fileSystemFailure('Could not seek in the upload staging file: ' . LogText::path($stagingPath))
                ->withCategory(LogCategory::forClass(self::class));
        }

        $room = $expectedSize - $offset;
        $context = hash_init('crc32b');
        $written = 0;

        while (!feof($input)) {
            $buffer = fread($input, self::READ_BYTES);
            if ($buffer === false) {
                break;
            }
            if ($buffer === '') {
                continue;
            }
            if ($written + strlen($buffer) > $room) {
                $this->cutBack($handle, $offset);

                return Result::invalidArgumentFailure(sprintf(
                    'The chunk at byte %d runs past the end of a %d byte file.',
                    $offset,
                    $expectedSize,
                ), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }

            hash_update($context, $buffer);
            if (!$this->writeAll($handle, $buffer)) {
                $this->cutBack($handle, $offset);

                return Result::fileSystemFailure(
                    'Could not write to the upload staging file, which usually means the disk is full: ' . LogText::path($stagingPath),
                )->withCategory(LogCategory::forClass(self::class));
            }
            $written += strlen($buffer);
        }

        $intact = hash_equals(strtolower(trim($checksum)), hash_final($context))
            && ($declaredLength === null || $declaredLength === $written);
        if (!$intact) {
            $this->cutBack($handle, $offset);
            $this->logger->notice(sprintf(
                'Discarded a damaged chunk of %s at offset %d of %s.',
                CountFormatter::withNoun($written, 'byte', 'bytes'),
                $offset,
                LogText::path($stagingPath),
            ), LogCategory::forClass(self::class));

            return $this->receipt(ChunkStatus::ChecksumMismatch, $offset, false);
        }

        $received = $offset + $written;
        if ($received < $expectedSize) {
            fflush($handle);

            return $this->receipt(ChunkStatus::Accepted, $received, false);
        }

        // The last chunk. It reaches the disk before the marker says it did.
        fflush($handle);
        if (!fsync($handle) || @file_put_contents(self::markerPathFor($stagingPath), '') === false) {
            return Result::fileSystemFailure('Could not finish the upload staging file: ' . LogText::path($stagingPath))
                ->withCategory(LogCategory::forClass(self::class));
        }

        return $this->receipt(ChunkStatus::Accepted, $received, true);
    }

    /** @param resource $handle */
    private function writeAll(mixed $handle, string $buffer): bool
    {
        $remaining = $buffer;
        while ($remaining !== '') {
            $count = fwrite($handle, $remaining);
            if ($count === false || $count === 0) {
                return false;
            }
            $remaining = substr($remaining, $count);
        }

        return true;
    }

    /** @param resource $handle */
    private function cutBack(mixed $handle, int $offset): void
    {
        if (!ftruncate($handle, max(0, $offset))) {
            $this->logger->warning('Could not cut a rejected chunk back off an upload staging file.', LogCategory::forClass(self::class));
        }
    }

    /** @param resource $handle */
    private function sizeOf(mixed $handle): int
    {
        $stat = fstat($handle);

        return is_array($stat) ? $stat['size'] : 0;
    }

    /** @return Result<ChunkReceipt> */
    private function receipt(ChunkStatus $status, int $received, bool $complete): Result
    {
        return Result::successWithObject(
            new ChunkReceipt($status, $received, $complete),
            'Chunk ' . $status->value . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }
}
