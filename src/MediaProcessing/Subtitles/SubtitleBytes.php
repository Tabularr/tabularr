<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles;

use App\Config\SettingsRegistry;
use App\Core\Files\PhpErrorMessage;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ByteFormatter;

/**
 * Reads a subtitle file whole, unless it is larger than any subtitle is.
 *
 * Every reader of a subtitle holds its bytes in memory, and a file past the limit would end the
 * process that reads it. A file that is gone, locked, or not readable is a failure with the
 * system's reason, and never an empty subtitle. PHP answers a read of a locked file with an empty
 * string, so what was read is compared with the size of the open file.
 */
final class SubtitleBytes
{
    /** A subtitle of no more bytes than this holds a byte order mark at most. */
    private const int BYTE_ORDER_MARK = 4;

    private function __construct() {}

    /** {@see load()} for a reader that words its own failure: the file's bytes, or false. */
    public static function read(string $path): string|false
    {
        $loaded = self::load($path);

        return $loaded->isSuccess() ? $loaded->getValue() : false;
    }

    /** @return Result<string> every byte the file holds */
    public static function load(string $path): Result
    {
        error_clear_last();
        $handle = @fopen(WindowsLongPath::forPhp($path), 'rb');
        if ($handle === false) {
            return self::unreadable($path);
        }
        $bytes = @stream_get_contents($handle, SettingsRegistry::SUBTITLE_MAX_BYTES + 1);
        $size = fstat($handle)['size'] ?? null;
        fclose($handle);
        if ($bytes !== false && self::areTooMany($bytes)) {
            return self::unreadable($path, 'it is larger than ' . (new ByteFormatter())->format(SettingsRegistry::SUBTITLE_MAX_BYTES));
        }

        return $bytes === false || strlen($bytes) !== $size
            ? self::unreadable($path)
            : Result::successWithString($bytes, 'Subtitle read.', LogLevel::Debug);
    }

    /**
     * Whether the file holds no text.
     *
     * @return Result<bool>
     */
    public static function isEmpty(string $path): Result
    {
        $size = self::size($path);

        return $size->isFailure() ? $size : Result::successWithBool($size->getValue() <= self::BYTE_ORDER_MARK, 'Subtitle size read.', LogLevel::Debug);
    }

    /**
     * Whether the file holds no cue at all, as a file of no bytes and a file of text without one
     * timing line do. A cue of an SRT or a WebVTT file has a line with `-->`, and a cue of an ASS
     * file is a `Dialogue:` line. The zero bytes of UTF-16 text are passed over, so a file in
     * that encoding is read as any other.
     *
     * @return Result<bool>
     */
    public static function holdsNoCue(string $path): Result
    {
        $loaded = self::load($path);
        if ($loaded->isFailure()) {
            return $loaded;
        }

        return Result::successWithBool(self::textHoldsNoCue($loaded->getValue()), 'Subtitle read for a cue.', LogLevel::Debug);
    }

    /** {@see holdsNoCue()} for text already read, such as a track extracted from a video. */
    public static function textHoldsNoCue(string $text): bool
    {
        return preg_match('/-->|^\s*Dialogue\s*:/mi', str_replace("\0", '', $text)) !== 1;
    }

    /** @return Result<int> how many bytes the file holds */
    public static function size(string $path): Result
    {
        error_clear_last();
        $handle = @fopen(WindowsLongPath::forPhp($path), 'rb');
        $size = $handle === false ? null : (fstat($handle)['size'] ?? null);
        if ($handle !== false) {
            fclose($handle);
        }

        return $size === null ? self::unreadable($path) : Result::successWithInt($size, 'Subtitle size read.', LogLevel::Debug);
    }

    /** Whether text is past the limit, which a reader that has its own way to the bytes asks. */
    public static function areTooMany(string $bytes): bool
    {
        return strlen($bytes) > SettingsRegistry::SUBTITLE_MAX_BYTES;
    }

    /** @return Result<never> */
    private static function unreadable(string $path, string $reason = ''): Result
    {
        $reason = $reason === '' ? PhpErrorMessage::last('the system gave no reason') : $reason;

        return Result::fileSystemFailure("The subtitle could not be read\n" . LogText::path($path) . ': ' . $reason)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
