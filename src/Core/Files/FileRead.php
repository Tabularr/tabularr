<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;

/**
 * A file's size and bytes as a Result, so one file that cannot be read fails alone.
 *
 * PHP's own calls raise a diagnostic, which ends a task worker, and answer a failed read of an
 * open file with the bytes before it. Windows refuses a locked range that way, and so does a disk
 * with a bad sector. Nothing here takes such a file for an empty or a shorter one.
 */
final class FileRead
{
    private function __construct() {}

    /** @return Result<int> how many bytes the file holds */
    public static function size(string $path): Result
    {
        $phpPath = WindowsLongPath::forPhp($path);
        clearstatcache(true, $phpPath);
        error_clear_last();
        $size = @filesize($phpPath);

        return $size === false
            ? self::failure('The size of the file could not be read', $path, PhpErrorMessage::last('the system gave no reason'))
            : Result::successWithInt($size, 'File size read.', LogLevel::Debug);
    }

    /**
     * The whole file, which is refused when it is over `$maxBytes`.
     *
     * @return Result<string>
     */
    public static function contents(string $path, int $maxBytes): Result
    {
        error_clear_last();
        $handle = @fopen(WindowsLongPath::forPhp($path), 'rb');
        if ($handle === false) {
            return self::failure('The file could not be read', $path, PhpErrorMessage::last('the system gave no reason'));
        }
        $bytes = self::bytes($handle, $maxBytes + 1);
        $reason = $bytes === null ? PhpErrorMessage::last('the system gave no reason') : 'it is too large';
        fclose($handle);

        return $bytes === null || strlen($bytes) > $maxBytes
            ? self::failure('The file could not be read', $path, $reason)
            : Result::successWithString($bytes, 'File read.', LogLevel::Debug);
    }

    /**
     * Up to `$length` bytes from where an open file stands, fewer at its end, and null when a read
     * fails. After a null, the last PHP error names the reason.
     *
     * @param resource $handle
     */
    public static function bytes($handle, int $length): ?string
    {
        error_clear_last();
        $bytes = '';
        while (($left = $length - strlen($bytes)) > 0) {
            $chunk = @fread($handle, min($left, 1_048_576));
            if ($chunk === false) {
                return null;
            }
            if ($chunk === '') {
                break;
            }
            $bytes .= $chunk;
        }

        return $bytes;
    }

    /** @return Result<never> */
    private static function failure(string $message, string $path, string $reason): Result
    {
        return Result::fileSystemFailure($message . "\n" . LogText::path($path) . ': ' . $reason)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
