<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Process\CommandLine;
use App\Core\Utils\Cast;

/**
 * Reads the `-map` options of an FFmpeg command the way FFmpeg does.
 *
 * Stream metadata is set by output index, and a title belongs to an input stream, so a copy
 * that drops or reorders streams needs one for the other.
 */
final class FfmpegStreamMap
{
    /** The letter of a `-map` value for each `codec_type` ffprobe reports. */
    private const array TYPES = ['v' => 'video', 'a' => 'audio', 's' => 'subtitle', 'd' => 'data', 't' => 'attachment'];

    /**
     * The first input's stream each output stream copies, or null for a stream of another
     * input or a filter.
     *
     * @param list<array<string, mixed>> $streams the first input's streams, as ffprobe reports them
     * @return list<?int>
     */
    public static function outputs(CommandLine $command, array $streams): array
    {
        $argv = $command->argv();
        $outputs = [];
        foreach ($argv as $position => $argument) {
            if ($argument !== '-map') {
                continue;
            }
            $value = $argv[$position + 1] ?? '';
            $understood = preg_match('/^(-?)(\d+)(?::([vasdt])(?::(\d+))?|:(\d+))?\??$/', $value, $match) === 1;
            if (!$understood || $match[2] !== '0') {
                $outputs[] = null;
                continue;
            }
            $named = self::named($match, $streams);
            $outputs = $match[1] === '-'
                ? array_values(array_filter($outputs, static fn(?int $index): bool => $index === null || !in_array($index, $named, true)))
                : [...$outputs, ...$named];
        }

        return $outputs;
    }

    /**
     * MediaInfo's stream order of each FFmpeg stream index. MediaInfo numbers the tracks of a file
     * alone, while FFmpeg counts a cover picture too, and lists it before the tracks of an MP4 that
     * stores it there.
     *
     * @param list<array<string, mixed>> $streams as ffprobe reports them, in the order of their indexes
     * @return array<int, int>
     */
    public static function ordersByIndex(array $streams): array
    {
        $orders = [];
        $pictures = 0;
        foreach ($streams as $stream) {
            $index = Cast::toIntOrNull($stream['index'] ?? null);
            if (self::isCover($stream)) {
                $pictures++;
            } elseif ($index !== null) {
                $orders[$index] = $index - $pictures;
            }
        }

        return $orders;
    }

    /**
     * Whether a stream is a cover picture, which is no track of its file. The pictures of an MP4's
     * chapters are a track, and FFmpeg marks them as timed thumbnails beside.
     *
     * @param array<array-key, mixed> $stream
     */
    public static function isCover(array $stream): bool
    {
        $disposition = $stream['disposition'] ?? null;

        return is_array($disposition)
            && Cast::toInt($disposition['attached_pic'] ?? 0) === 1
            && Cast::toInt($disposition['timed_thumbnails'] ?? 0) !== 1;
    }

    /**
     * The stream indexes of the cover art among tracks as ffprobe reports them.
     *
     * @param list<array<string, mixed>> $streams
     * @return list<int>
     */
    public static function coverIndexes(array $streams): array
    {
        $indexes = [];
        foreach ($streams as $stream) {
            $index = Cast::toInt($stream['index'] ?? -1, -1);
            if ($index >= 0 && self::isCover($stream)) {
                $indexes[] = $index;
            }
        }

        return $indexes;
    }

    /**
     * Places output options after the last input, so the command's own come after them.
     *
     * @param list<string> $arguments
     */
    public static function withOutputOptions(CommandLine $command, array $arguments): CommandLine
    {
        $argv = array_values(array_slice($command->argv(), 1));
        $inputs = array_keys($argv, '-i', true);
        $position = $inputs === [] ? 0 : max($inputs) + 2;

        return $command->withoutArguments()
            ->withAll([...array_slice($argv, 0, $position), ...$arguments, ...array_slice($argv, $position)]);
    }

    /**
     * The command with stream `$index` of its first input left out. An option that names an output
     * stream by its number names the number the stream has now, and one for the stream left out goes
     * with it.
     *
     * @param list<array<string, mixed>> $streams the first input's streams, as ffprobe reports them
     */
    public static function without(CommandLine $command, array $streams, int $index): CommandLine
    {
        $argv = $command->argv();
        $places = array_keys(self::outputs($command, $streams), $index, true);
        $arguments = [];
        for ($at = 1, $count = count($argv); $at < $count; $at++) {
            if (preg_match('/^(-[a-z_]+(?::s)?:)(\d+)$/', $argv[$at], $match) !== 1) {
                $arguments[] = $argv[$at];
                continue;
            }
            $value = $argv[++$at] ?? '';
            if (!in_array((int) $match[2], $places, true)) {
                $earlier = count(array_filter($places, static fn(int $place): bool => $place < (int) $match[2]));
                array_push($arguments, $match[1] . ((int) $match[2] - $earlier), $value);
            }
        }
        $output = array_pop($arguments);

        return $command->withoutArguments()->withAll([...$arguments, '-map', '-0:' . $index, (string) $output]);
    }

    /**
     * @param array<int, string> $match
     * @param list<array<string, mixed>> $streams
     * @return list<int>
     */
    private static function named(array $match, array $streams): array
    {
        $type = $match[3] ?? '';
        $ordinal = $match[4] ?? '';
        $index = $match[5] ?? '';
        $named = [];
        foreach ($streams as $stream) {
            $own = Cast::toIntOrNull($stream['index'] ?? null);
            if ($own === null
                || ($type !== '' && ($stream['codec_type'] ?? null) !== self::TYPES[$type])
                || ($index !== '' && $own !== (int) $index)) {
                continue;
            }
            $named[] = $own;
        }

        return $ordinal === '' ? $named : array_slice($named, (int) $ordinal, 1);
    }
}
