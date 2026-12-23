<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Process\CommandLine;
use App\Core\Utils\Cast;

/**
 * Names the kind of an H.265 video in a copy into an MP4, M4V, or MOV, where FFmpeg would name
 * another.
 *
 * FFmpeg tags H.265 from a container with no such tag, such as an MKV, as `hev1`, which says that the
 * video's parameter sets can stand among its frames. Apple's HLS Authoring Specification asks for
 * `hvc1`, and for `dvh1` for Dolby Vision profile 5, which say that they stand in the file's header, and
 * advises against `hev1` and `dvhe`. FFmpeg writes them into the header either way, as a lab guest
 * measured (the private verify/video-writers-and-the-search-for-breaks-2026-12-22). A copy of a video
 * that has one of the four tags keeps it, except `dvh1` in a MOV, which FFmpeg's MOV writer refuses and
 * would replace with `hev1`.
 */
final class Mp4VideoTags
{
    private const array TAGS = ['hvc1', 'hev1', 'dvh1', 'dvhe'];

    /**
     * The size of a header that holds no parameter set: the fixed fields of an `hvcC` box and nothing
     * more. A video with such a header has them among its frames alone, so it is not tagged `hvc1`.
     */
    private const int EMPTY_HEADER_BYTES = 23;

    private function __construct() {}

    /**
     * The output options that tag each copied H.265 video, or none when the command names a tag itself.
     *
     * @param list<array<string, mixed>> $streams the source's streams, as ffprobe reports them
     * @param bool $movWriter whether FFmpeg's MOV writer writes the copy, which refuses `dvh1`
     * @return list<string>
     */
    public static function options(CommandLine $command, array $streams, bool $movWriter): array
    {
        if (array_any($command->argv(), static fn(string $argument): bool => str_starts_with($argument, '-tag'))) {
            return [];
        }
        $byIndex = array_column($streams, null, 'index');
        $options = [];
        foreach (FfmpegStreamMap::outputs($command, $streams) as $output => $index) {
            $tag = self::tagOf($byIndex[$index ?? -1] ?? [], $movWriter);
            if ($tag !== null) {
                array_push($options, '-tag:' . $output, $tag);
            }
        }

        return $options;
    }

    /**
     * The tag to name for a stream, or null for one FFmpeg tags as it should.
     *
     * @param array<string, mixed> $stream
     */
    private static function tagOf(array $stream, bool $movWriter): ?string
    {
        if (($stream['codec_name'] ?? null) !== 'hevc') {
            return null;
        }
        $tag = Cast::toString($stream['codec_tag_string'] ?? '');
        if (in_array($tag, self::TAGS, true)) {
            return $movWriter && $tag === 'dvh1' ? 'hvc1' : null;
        }
        $header = Cast::toIntOrNull($stream['extradata_size'] ?? null);
        if ($header !== null && $header <= self::EMPTY_HEADER_BYTES) {
            return null;
        }

        return !$movWriter && Mp4DolbyVision::profileOf($stream) === 5 ? 'dvh1' : 'hvc1';
    }
}
