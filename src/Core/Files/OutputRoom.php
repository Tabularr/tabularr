<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ByteFormatter;

/**
 * Whether the disk of a folder has room for a file Tabularr is about to write there, by the one
 * rule every output keeps: a file of a hundredth of
 * {@see SettingsRegistry::TEMP_FREE_SPACE_MARGIN_BYTES} or more leaves the margin free beside it,
 * and a smaller file, such as a subtitle, needs only its own size, because it cannot fill a disk
 * and a disk that is nearly full is where a person most needs a small file written.
 *
 * {@see OutputTempPathProvider} asks it for an output waiting in its temp folder, {@see FileTransfer}
 * for the text a task writes into a file, and a task for the copy of an original it keeps in the
 * trash and for a track it copies into the temp folder. A disk whose free space cannot be read is
 * no refusal, because a share that does not answer the question has not said no.
 */
class OutputRoom
{
    /** @var \Closure(string): (float|false) */
    private readonly \Closure $freeSpace;

    /**
     * @param null|callable(string): (float|false) $freeSpace Reads a folder's free bytes, which a
     *     test gives, because a development disk has hundreds of gigabytes free.
     */
    public function __construct(?callable $freeSpace = null)
    {
        $this->freeSpace = $freeSpace === null
            ? static fn(string $folder): float|false => @disk_free_space(WindowsLongPath::forPhp($folder))
            : \Closure::fromCallable($freeSpace);
    }

    /**
     * Succeeds when the disk of `$folder`, or of the nearest folder above it that exists, has room
     * for `$bytes`, and fails with the refusal every output gives when it does not.
     *
     * @param string $what What is written, as the refusal names it, such as "the output of
     *     Movie.srt" from {@see outputOf()}.
     * @return Result<null>
     */
    public function check(string $folder, int $bytes, string $what): Result
    {
        $existing = self::existingFolder($folder);
        $free = $existing === null ? false : ($this->freeSpace)($existing);
        if ($free === false) {
            return Result::success('Free space unknown; no space check.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $refusal = self::refusal($free, $bytes, $existing ?? $folder, $what);

        return $refusal === null
            ? Result::success('Enough free space.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : Result::fileSystemFailure($refusal)->withCategory(LogCategory::forClass(self::class));
    }

    /** "the output of" a file, as the refusal names an output that replaces or sits beside it. */
    public static function outputOf(string $path): string
    {
        return 'the output of ' . LogText::path($path);
    }

    /**
     * "the copy of" a file, as the refusal names a copy a task writes elsewhere, with the number of
     * files that go with it, such as a video's subtitles, when there are any.
     */
    public static function copyOf(string $path, int $alongside = 0): string
    {
        return 'the copy of ' . LogText::path($path) . match (true) {
            $alongside === 1 => ' and of the file that goes with it',
            $alongside > 1   => ' and of the ' . $alongside . ' files that go with it',
            default          => '',
        };
    }

    /** The copy of an original that Tabularr keeps in the trash, as the refusal names it. */
    public static function trashCopyOf(string $path): string
    {
        return 'the copy of ' . LogText::path($path) . ' that Tabularr keeps in the trash';
    }

    /**
     * The copy of a track of `$video` that Tabularr keeps in the trash, as the refusal names it,
     * `$kind` being the kind of track, such as subtitle or audio. A track is copied from the file a
     * run extracted it into, whose temporary name tells a person nothing, so the video is named.
     */
    public static function trashCopyOfTrack(string $kind, string $video): string
    {
        return 'the copy of ' . (preg_match('/^[aeiou]/i', $kind) === 1 ? 'an ' : 'a ') . $kind . ' track of ' . LogText::path($video) . ' that Tabularr keeps in the trash';
    }

    /**
     * The sentence that refuses `$needed` bytes on a disk with `$free` free, or null when they fit.
     * A file under a hundredth of the margin needs its own size, and any other the margin besides.
     */
    public static function refusal(float $free, int $needed, string $folder, string $what): ?string
    {
        $margin = $needed * 100 < SettingsRegistry::TEMP_FREE_SPACE_MARGIN_BYTES ? 0 : SettingsRegistry::TEMP_FREE_SPACE_MARGIN_BYTES;
        if ($free >= (float) $needed + (float) $margin) {
            return null;
        }
        $size = new ByteFormatter();

        return $margin === 0
            ? sprintf('The disk of %s has %s free, less than the %s %s needs, so it was not written.', LogText::path($folder), ...[...self::apart($size, (int) $free, $needed), $what])
            : sprintf(
                'The disk of %s has %s free, and Tabularr keeps %s free beside each output it writes, so %s, about %s, was not written.',
                LogText::path($folder),
                $size->formatStaged((int) $free),
                $size->formatStaged($margin),
                $what,
                $size->formatStaged($needed),
            );
    }

    /**
     * The free space and the size as the sentence writes them: in whole units, or with two decimals
     * when those round alike, or in bytes when the decimals match too, so a disk is never said to
     * have less than the same figure.
     *
     * @return array{0: string, 1: string}
     */
    private static function apart(ByteFormatter $size, int $free, int $needed): array
    {
        foreach ([$size->formatStaged(...), $size->format(...)] as $format) {
            if ($format($free) !== $format($needed)) {
                return [$format($free), $format($needed)];
            }
        }

        return [number_format($free) . ' bytes', number_format($needed) . ' bytes'];
    }

    /** The folder, or the nearest folder above it that exists, such as a trash folder not made yet. */
    private static function existingFolder(string $folder): ?string
    {
        for ($at = $folder, $steps = 0; $at !== '' && $steps < 64; $steps++) {
            if (is_dir(WindowsLongPath::forPhp($at))) {
                return $at;
            }
            $up = dirname($at);
            if ($up === $at) {
                return null;
            }
            $at = $up;
        }

        return null;
    }
}
