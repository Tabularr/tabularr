<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Process\CommandLine;
use App\Core\Utils\Cast;

/**
 * Keeps the timecode of an MP4, an M4V, or a MOV in a stream copy, which a camera writes as a track of its own and an
 * editing program places the picture by.
 *
 * FFmpeg does not copy such a track into an MP4. Its MP4 writer refuses it, so the copy failed. The writer makes the track itself
 * from a tag of the video, so the track is left out of the copy and the video is given its timecode as that
 * tag, at the rate the track counts at, as {@see PartTimecode::options()} says it. A copy into a MOV that leaves the track out
 * gets it the same way, because FFmpeg would count it at the rate of the video. The parts of a split are written
 * without one, because each starts at another number, which {@see PartTimecode} gives it afterwards.
 *
 * A MOV that takes the track holds it as it is, and {@see MovCopyFinisher} puts back what FFmpeg leaves out of it.
 */
final class Mp4Timecode
{
    /** FFmpeg's name of a timecode track. */
    private const string TRACK = 'tmcd';

    private function __construct() {}

    /**
     * The command that gives its MP4, M4V, or MOV the timecode of its first input.
     *
     * @param list<array<string, mixed>> $streams the first input's streams, as FFprobe reports them
     * @param bool $intoMov whether FFmpeg's MOV writer writes the copy, which copies the track
     * @param bool $part whether the command writes a part of a split, which names its own timecode where it has one
     */
    public static function prepare(CommandLine $command, array $streams, bool $intoMov, bool $part): CommandLine
    {
        $tracks = array_column(array_filter($streams, self::isTimecode(...)), 'index');
        $copied = FfmpegStreamMap::outputs($command, $streams);
        $mapped = array_values(array_unique(array_filter($copied, static fn(?int $index): bool => $index !== null && in_array($index, $tracks, true))));
        if ($tracks === [] || ($intoMov && ($mapped !== [] || $part))) {
            return $command;
        }
        // The last track first, so each earlier one keeps its number until it is left out itself.
        rsort($mapped);
        foreach ($mapped as $index) {
            $command = FfmpegStreamMap::without($command, $streams, $index);
        }
        $byIndex = array_column($streams, null, 'index');
        $holdsVideo = $mapped !== [] || array_any($copied, static fn(?int $index): bool => ($byIndex[$index ?? -1]['codec_type'] ?? null) === 'video');
        $namesOne = array_any($command->argv(), static fn(string $argument): bool => str_starts_with($argument, 'timecode='));

        return match (true) {
            $namesOne, !$holdsVideo => $command,
            $part                   => FfmpegStreamMap::withOutputOptions($command, ['-metadata', 'timecode=', '-metadata:s:v:0', 'timecode=']),
            default                 => FfmpegStreamMap::withOutputOptions($command, PartTimecode::of($streams)?->options(0.0) ?? []),
        };
    }

    /** @param array<array-key, mixed> $stream */
    public static function isTimecode(array $stream): bool
    {
        return ($stream['codec_tag_string'] ?? null) === self::TRACK;
    }

    /**
     * The name of the reel a timecode track holds, or an empty text.
     *
     * @param array<array-key, mixed> $stream
     */
    public static function reelOf(array $stream): string
    {
        return Cast::toString(is_array($stream['tags'] ?? null) ? $stream['tags']['reel_name'] ?? '' : '');
    }
}
