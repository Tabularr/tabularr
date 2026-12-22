<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

use App\Core\Files\FileExtension;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;

/**
 * Reads the tags of a music file and writes a copy of it with its tags changed, for the tasks that
 * write ReplayGain tags and embed cover art. The container's first bytes choose how, through
 * {@see MusicTagFormat}, and the audio is copied byte for byte, never decoded.
 *
 * A write goes to an output path the caller was given, and the copy is read back before the write
 * says it succeeded: every field the edit sets must read back with its value, the cover must be
 * there, and in an MP4 file the first and last chunk of each track must hold the bytes they held in
 * the original, which proves the chunk offsets moved with the boxes.
 */
class MusicTagFiles
{
    /**
     * The format of a music file from its first bytes, or null for a file that holds no music
     * format Tabularr knows.
     *
     * @return Result<MusicTagFormat|null>
     */
    public function formatOf(string $path): Result
    {
        $in = @fopen(WindowsLongPath::forPhp($path), 'rb');
        if ($in === false) {
            return Result::fileSystemFailure('Could not open ' . LogText::path($path))->withCategory(LogCategory::forClass(self::class));
        }
        $head = (string) fread($in, MusicTagFormat::HEAD_BYTES);
        fclose($in);
        $format = MusicTagFormat::detect($head, FileExtension::of($path));

        return Result::successWithNullableObject($format, MusicTagFormat::class, '', LogLevel::Debug);
    }

    /**
     * The tags of a music file.
     *
     * @return Result<MusicTagContents>
     */
    public function read(string $path, MusicTagFormat $format): Result
    {
        $in = @fopen(WindowsLongPath::forPhp($path), 'rb');
        $size = $in === false ? false : @filesize(WindowsLongPath::forPhp($path));
        if ($in === false || $size === false) {
            return Result::fileSystemFailure('Could not open ' . LogText::path($path))->withCategory(LogCategory::forClass(self::class));
        }
        $contents = self::container($format)?->read($in, $size, $format) ?? 'Tabularr cannot read tags in ' . $format->label() . ' files';
        fclose($in);
        if (is_string($contents)) {
            return Result::parsingFailure('Could not read the tags of ' . LogText::path($path) . ', because ' . $contents, LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject($contents, '', LogLevel::Debug);
    }

    /**
     * Writes `$source` with the edit made to `$target`, a new file, and reads it back.
     *
     * @return Result<MusicTagContents> The tags of the new copy.
     */
    public function write(string $source, string $target, MusicTagFormat $format, MusicTagEdit $edit): Result
    {
        $container = self::container($format);
        if ($container === null) {
            return Result::invalidArgumentFailure('Tabularr cannot write tags in ' . $format->label() . ' files', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $in = @fopen(WindowsLongPath::forPhp($source), 'rb');
        $size = $in === false ? false : @filesize(WindowsLongPath::forPhp($source));
        if ($in === false || $size === false) {
            return Result::fileSystemFailure('Could not open ' . LogText::path($source))->withCategory(LogCategory::forClass(self::class));
        }
        $out = @fopen(WindowsLongPath::forPhp($target), 'xb');
        if ($out === false) {
            fclose($in);

            return Result::fileSystemFailure('Could not create ' . LogText::path($target))->withCategory(LogCategory::forClass(self::class));
        }
        $problem = $container->write($in, $size, $out, $format, $edit);
        $closed = fclose($out);
        fclose($in);
        if ($problem !== null || !$closed) {
            @unlink(WindowsLongPath::forPhp($target));

            return Result::fileSystemFailure('Could not write the tags of ' . LogText::path($source) . ', because ' . ($problem ?? 'the new copy could not be closed'), LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return $this->verify($source, $target, $format, $edit);
    }

    /**
     * Reads the new copy back and checks it holds what the edit wrote and, in an MP4 file, that its
     * audio is where its offsets say. A copy that fails is deleted.
     *
     * @return Result<MusicTagContents>
     */
    private function verify(string $source, string $target, MusicTagFormat $format, MusicTagEdit $edit): Result
    {
        $read = $this->read($target, $format);
        $problem = $read->isFailure() ? 'it cannot be read: ' . $read->getMessage() : null;
        if ($problem === null) {
            $contents = $read->getValue();
            foreach ($edit->set as $name => $value) {
                if ($contents->value((string) $name) !== $value) {
                    $problem = 'it does not hold ' . $name . ' as written';
                    break;
                }
            }
            if ($problem === null && $edit->cover !== null && !in_array($edit->cover->bytes, array_map(static fn(EmbeddedPicture $picture): string => $picture->bytes, $contents->covers()), true)) {
                $problem = 'it does not hold the cover as written';
            }
        }
        if ($problem === null && $format === MusicTagFormat::Mp4) {
            $problem = Mp4ChunkCheck::problem($source, $target);
        }
        if ($problem !== null) {
            @unlink(WindowsLongPath::forPhp($target));

            return Result::fileSystemFailure('The new copy of ' . LogText::path($source) . ' was not kept, because ' . $problem)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return $read;
    }

    private static function container(MusicTagFormat $format): ?MusicTagContainer
    {
        return match (true) {
            $format === MusicTagFormat::Flac => new FlacContainer(),
            $format->isOgg() => new OggContainer(),
            $format === MusicTagFormat::Mpeg => new MpegContainer(),
            $format === MusicTagFormat::Mp4 => new Mp4Container(),
            $format->keepsApeTag() => new ApeContainer(),
            $format === MusicTagFormat::Wave, $format === MusicTagFormat::Aiff => new ChunkContainer(),
            $format === MusicTagFormat::Asf => new AsfContainer(),
            $format === MusicTagFormat::Dsf => new DsfContainer(),
            default => null,
        };
    }
}
