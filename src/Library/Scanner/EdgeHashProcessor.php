<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Files\EdgeHash;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;

/**
 * Computes a file's edge hash, with every filesystem call `@`-suppressed and branched on.
 *
 * The rule this class keeps is that an unreadable file yields a Result and never a diagnostic.
 * It runs inside the task worker, whose bootstrap installs a `set_error_handler` that turns any
 * unsuppressed warning or notice into a captured BootError and `exit(1)`, so a warning raised here is
 * the whole scan dying mid-file. Google Drive for Desktop synthesizes `.gsheet` and `.gdoc`
 * shortcuts that `stat()` as 180 bytes and refuse every read with `errno=22 Invalid argument`,
 * and a scan of such a folder stopped 30 files in with the earlier files already committed, so
 * the library looked like it had gained files and reported an error. The unreadable file is
 * not the problem, because `calculate()` returning a failure Result degrades it to a NULL edge
 * hash.
 *
 * Every failure here is minted at {@see LogLevel::Warning} rather than the factory default
 * Error. A file this class cannot fingerprint is not fatal, because the callers carry on
 * without one, and an Error line for each of the 19 Drive shortcuts in one folder would train
 * the reader to ignore the log.
 */
class EdgeHashProcessor
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Returns a 16-byte binary hash, `xxh3_64` of the first 64 KB followed by `xxh3_64` of
     * the last 64 KB, as {@see EdgeHash} defines it.
     *
     * @return Result<string>
     */
    public function calculate(string $filePath): Result
    {
        $this->logger->debug('Calculating edge hash for: ' . LogText::path($filePath), LogCategory::forClass(self::class));

        error_clear_last();

        $phpPath = WindowsLongPath::forPhp($filePath);
        $handle = @fopen($phpPath, 'rb');
        if ($handle === false) {
            return Result::fileSystemFailure(
                'Failed to open file for edge hash: ' . LogText::path($filePath) . $this->lastErrorSuffix(),
                LogLevel::Warning,
            );
        }

        error_clear_last();

        $size = @filesize($phpPath);
        if ($size === false) {
            fclose($handle);
            return Result::fileSystemFailure(
                'Failed to get file size for edge hash: ' . LogText::path($filePath) . $this->lastErrorSuffix(),
                LogLevel::Warning,
            );
        }

        // Each chunk comes back at its full requested length or is not hashed.
        //
        // A short read is a different edge hash rather than a smaller one, because the same
        // file read healthily later yields another digest, so a genuine rename or move fails
        // the edge-hash equality guard in FileChangeClassifier and degrades to a new file,
        // keeping its bytes and losing its history. Zero bytes is the worst case of the same
        // defect, and the one that corrupts identity rather than missing a match: the digest
        // of the empty string is one constant, so every file that read back empty would share
        // a signature at a non-zero size and pass the `fileSize === 0` guard written to stop
        // indistinguishable files inheriting each other's rows.
        //
        // Refusing costs nothing, because each later scan that finds the file unchanged tries an
        // empty edge hash again. A genuinely empty file is unaffected, because its
        // requested length is 0 and the 0 bytes it returns is full.
        $firstLength = min(65536, $size);
        $first = $this->readFromOffset($handle, 0, $firstLength);
        if ($first === null || strlen($first) !== $firstLength) {
            fclose($handle);
            return $this->chunkFailure('first', $first, $firstLength, $filePath);
        }

        if ($size <= 65536) {
            $this->logger->debug('File is <= 64 KB, first and last chunk are identical.', LogCategory::forClass(self::class));
            $last = $first;
        } else {
            $last = $this->readFromOffset($handle, max(0, $size - 65536), 65536);
            if ($last === null || strlen($last) !== 65536) {
                fclose($handle);
                return $this->chunkFailure('last', $last, 65536, $filePath);
            }
        }

        fclose($handle);

        $hash = EdgeHash::of($first, $last);
        $this->logger->debug('Edge hash computed (' . strlen($hash) . ' bytes) for: ' . LogText::name(basename($filePath)), LogCategory::forClass(self::class));

        return Result::successWithString($hash, 'Hash computed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param resource $handle
     * @param int $offset
     * @param int $length
     * @return string|null null on failure
     */
    private function readFromOffset($handle, int $offset, int $length): ?string
    {
        if ($length <= 0) {
            return '';
        }

        error_clear_last();

        if (@fseek($handle, $offset) !== 0) {
            return null;
        }

        $data = @fread($handle, $length);
        if ($data === false) {
            return null;
        }

        return $data;
    }

    /**
     * The failure for a chunk that could not be read, or came back short.
     *
     * Both are the same defect to the caller, which has no trustworthy digest, and they are
     * worded apart because they point at different things. A null read is the filesystem
     * refusing, and a short read is the file disagreeing with the size it reported.
     *
     * @param string|null $data     null when the read itself failed; otherwise the short read
     * @param int         $expected the full length the chunk was asked for
     * @return Result<never>
     */
    private function chunkFailure(string $label, ?string $data, int $expected, string $filePath): Result
    {
        $suffix = $this->lastErrorSuffix();

        if ($data === null) {
            return Result::runtimeFailure(
                'Failed to read the ' . LogText::name($label) . ' chunk for edge hash: ' . LogText::path($filePath) . $suffix,
                LogLevel::Warning,
            );
        }

        return Result::runtimeFailure(
            sprintf(
                'Read %s of %s bytes for the %s chunk for edge hash: %s%s',
                CountFormatter::format(strlen($data)),
                CountFormatter::format($expected),
                LogText::name($label),
                LogText::path($filePath),
                $suffix,
            ),
            LogLevel::Warning,
        );
    }

    /**
     * The PHP-level reason for the failure, appended to the Result message.
     *
     * Without it the log says only that a read failed, which does not distinguish a permission
     * denial from a dropped network mount or a virtual-filesystem placeholder. The calls above
     * are suppressed, so this is the only place the reason survives.
     */
    private function lastErrorSuffix(): string
    {
        $last = error_get_last();
        if ($last === null || $last['message'] === '') {
            return '';
        }

        return ': ' . $last['message'];
    }
}
