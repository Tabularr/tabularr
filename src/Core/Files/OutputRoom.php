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
 * rule every file keeps, which {@see RoomKind} holds: a video, an audio file, or a disc image
 * leaves {@see SettingsRegistry::TEMP_FREE_SPACE_MARGIN_BYTES} free beside it, and a subtitle, an
 * NFO or other text file, or a picture needs only its own size. The copy of an original that
 * Tabularr keeps in the trash is sized by the kind of the file it copies, as that file's output is,
 * so a 3 MB subtitle and its copy are written on a disk with 8 MB free.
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
     * @param WrittenFile $file What is written, as the refusal names it and its kind sizes it,
     *     such as "the output of Movie.srt" from {@see outputOf()}.
     * @return Result<null>
     */
    public function check(string $folder, int $bytes, WrittenFile $file): Result
    {
        $existing = self::existingFolder($folder);
        $free = $existing === null ? false : ($this->freeSpace)($existing);
        if ($free === false) {
            return Result::success('Free space unknown; no space check.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $refusal = self::refusal($free, $bytes, $existing ?? $folder, $file);

        return $refusal === null
            ? Result::success('Enough free space.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : Result::fileSystemFailure($refusal)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * "the output of" a file, as the refusal names an output that replaces or sits beside it, of
     * the kind of `$path`, or of a file with the extension `$extension` when the output is written
     * in another format, as a subtitle file read from a video's image-based track is.
     */
    public static function outputOf(string $path, ?string $extension = null): WrittenFile
    {
        return new WrittenFile('the output of ' . LogText::path($path), RoomKind::ofPath($extension === null ? $path : 'output.' . $extension));
    }

    /** The output with the pieces a task writes beside it and joins it from, as an exact cut does. */
    public static function withPieces(WrittenFile $output): WrittenFile
    {
        return new WrittenFile($output->what . ' with the pieces it is joined from', $output->kind);
    }

    /**
     * "the copy of" a file, as the refusal names a copy a task writes elsewhere, with the number of
     * files that go with it, such as a video's subtitles, when there are any. It is of the kind of
     * the file, and the files that go with it are counted in its bytes.
     */
    public static function copyOf(string $path, int $alongside = 0): WrittenFile
    {
        return new WrittenFile('the copy of ' . LogText::path($path) . match (true) {
            $alongside === 1 => ' and of the file that goes with it',
            $alongside > 1   => ' and of the ' . $alongside . ' files that go with it',
            default          => '',
        }, RoomKind::ofPath($path));
    }

    /** The copy of an original that Tabularr keeps in the trash, of the kind of the original. */
    public static function trashCopyOf(string $path): WrittenFile
    {
        return new WrittenFile('the copy of ' . LogText::path($path) . ' that Tabularr keeps in the trash', RoomKind::ofPath($path));
    }

    /**
     * The copy of a track of `$video` that Tabularr keeps in the trash, as the refusal names it,
     * `$kind` being the kind of track, subtitle or audio, which sizes it. A track is copied from the
     * file a run extracted it into, whose temporary name tells a person nothing, so the video is
     * named.
     */
    public static function trashCopyOfTrack(string $kind, string $video): WrittenFile
    {
        return new WrittenFile(
            'the copy of ' . (preg_match('/^[aeiou]/i', $kind) === 1 ? 'an ' : 'a ') . $kind . ' track of ' . LogText::path($video) . ' that Tabularr keeps in the trash',
            match ($kind) {
                'subtitle' => RoomKind::Small,
                'audio'    => RoomKind::Media,
                default    => RoomKind::Unknown,
            },
        );
    }

    /** The copy of a video's image-based subtitle tracks that a task reads, which are subtitles. */
    public static function pictureSubtitlesOf(string $video): WrittenFile
    {
        return new WrittenFile('the copy of the image-based subtitles of ' . LogText::path($video), RoomKind::Small);
    }

    /** The folder of the cue pictures Tesseract reads for a video's subtitles, which are pictures. */
    public static function picturesTesseractReadsFor(string $source): WrittenFile
    {
        return new WrittenFile('the folder of pictures that Tesseract reads for ' . LogText::path($source), RoomKind::Small);
    }

    /**
     * The sentence that refuses `$needed` bytes on a disk with `$free` free, or null when they fit,
     * with the margin the kind of `$file` keeps beside it.
     */
    public static function refusal(float $free, int $needed, string $folder, WrittenFile $file): ?string
    {
        $what = $file->what;
        $margin = $file->kind->margin($needed);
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
