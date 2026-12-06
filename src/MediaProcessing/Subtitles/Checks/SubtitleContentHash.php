<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;

/**
 * The hash a subtitle check keeps of a subtitle file, which reads the whole file.
 *
 * The edge hash reads only the first and the last 64 KB, so it covers the whole of a file up to
 * 128 KB, but a timing change in the middle of a larger subtitle keeps both edges and the size.
 * Subtitle files are small, so reading all of one costs little, and a check then belongs to the
 * exact content a person watched. The hash of a VobSub `.idx` reads its `.sub` after it, because
 * the pictures a person watched are in the `.sub`, so new pictures under the same index are new
 * content (see {@see VobSubPair}).
 */
final class SubtitleContentHash
{
    /** The algorithm, whose lowercase hexadecimal digest `subtitle_hash` stores. */
    public const string ALGORITHM = 'xxh128';

    /**
     * The hash of the file's whole content, and of a VobSub index's pictures after it, in
     * lowercase hexadecimal.
     *
     * @return Result<string>
     */
    public function ofFile(string $path): Result
    {
        error_clear_last();
        $pictures = VobSubPair::picturesOf($path);
        $context = hash_init(self::ALGORITHM);
        $read = @hash_update_file($context, WindowsLongPath::forPhp($path))
            && ($pictures === null || @hash_update_file($context, WindowsLongPath::forPhp($pictures)));
        if (!$read) {
            $last = error_get_last();

            return Result::fileSystemFailure(
                'Could not read the subtitle file to hash it: ' . LogText::path($path) . ($last === null ? '' : ': ' . $last['message']),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString(hash_final($context), 'Hashed a subtitle file.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** The hash of subtitle text held in memory, the same as {@see ofFile()} gives for a file of these bytes. */
    public static function ofBytes(string $bytes): string
    {
        return hash(self::ALGORITHM, $bytes);
    }
}
