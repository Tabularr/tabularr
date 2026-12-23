<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;

/**
 * Keeps the Dolby Vision configuration record of a video in every FFmpeg stream copy into an MP4, an
 * M4V, or a MOV, and has {@see Mp4VideoTags} name the kind of an H.265 video from the same read.
 *
 * A player reads the record to show Dolby Vision, and a profile 5 picture without it shows in wrong
 * colors. FFmpeg copies each frame's metadata, and writes the record into an MP4 only with
 * `-strict unofficial`, as a lab guest measured (the private
 * verify/exact-cuts-edit-lists-room-and-dolby-vision-copies-2026-12-22). Its MOV writer writes no
 * record with the option either, so a Dolby Vision MOV is written by the MP4 writer under its own name,
 * which keeps the tracks, languages, titles, chapters, timecode, and QuickTime tags, as a guest measured
 * too (the private verify/video-writers-and-the-search-for-breaks-2026-12-22). The MP4 writer needs two
 * things for that. It refuses to copy a timecode track, and makes one itself from the timecode the video
 * carries, so the track is left out. It writes QuickTime's own tags, such as the camera of a phone's
 * video, only when told to, and then writes no cover, as the MOV writer never does.
 *
 * A MOV that holds something the MP4 writer cannot write as it is keeps the MOV writer and loses the
 * record, which {@see LostDolbyVisionRecords} notes for the file's row.
 */
class Mp4DolbyVision
{
    /** The side data FFprobe reports a stream's Dolby Vision configuration in. */
    public const string RECORD = 'DOVI configuration record';

    /**
     * The codecs both writers write alike, by the kind of the stream. PCM sound is left out, because the
     * MP4 writer gives it another form than QuickTime's own and refuses it before FFmpeg 6.1.
     */
    private const array ALIKE = [
        'video' => ['hevc', 'h264', 'av1'],
        'audio' => ['aac', 'ac3', 'eac3', 'alac'],
    ];

    /** How QuickTime's own tags start, such as `com.apple.quicktime.make`. */
    private const string QUICKTIME_TAG = 'com.apple.quicktime.';

    /** The option that has the MP4 writer write QuickTime's own tags. */
    private const string WRITE_QUICKTIME_TAGS = '+use_metadata_tags';

    /** The tags of the source's kind, which the MP4 writer would write with QuickTime's own. */
    private const array NO_BRAND_TAGS = ['-metadata', 'major_brand=', '-metadata', 'minor_version=', '-metadata', 'compatible_brands='];

    public function __construct(
        private readonly FfprobeClient $ffprobe,
        private readonly ResultHandler $resultHandler,
        private readonly LostDolbyVisionRecords $lost,
    ) {}

    /**
     * The command with the options that keep the record, for a source that has one, and with the tag of
     * an H.265 video. Its output path must be its final argument. A command that says how strictly
     * FFmpeg writes an MP4 keeps what it says, and one that asks for no record gets none in a MOV
     * either. A copy into another container comes back unchanged.
     *
     * @param bool $part whether the command writes parts of the source, whose later ones start at
     *                   another timecode than the one the video carries
     * @return Result<CommandLine>
     */
    public function prepare(CommandLine $command, string $sourcePath, string $outputContainer, bool $part = false): Result
    {
        $container = strtolower($outputContainer);
        if (!in_array($container, ['mp4', 'm4v', 'mov'], true)) {
            return Result::successWithObject($command);
        }
        $read = $this->ffprobe->container($sourcePath, true)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::commandFailure('The tracks could not be read')->withCause($read);
        }
        ['streams' => $streams, 'tags' => $tags] = $read->getValue();

        $strict = self::after($command, '-strict');
        $keeps = $strict !== 'normal' && array_any($streams, static fn(array $stream): bool => self::profileOf($stream) !== null);
        $writtenAsMp4 = null;
        if ($container === 'mov' && $keeps) {
            $writtenAsMp4 = self::writtenAsMp4($command, $streams, $part);
            if ($writtenAsMp4 === null) {
                $this->lost->note($sourcePath);
            }
        }
        $movWriter = $container === 'mov' && $writtenAsMp4 === null;
        $command = $writtenAsMp4 ?? $command;
        $options = Mp4VideoTags::options($command, $streams, $movWriter);
        if ($keeps && !$movWriter) {
            $quickTime = $container === 'mov' && array_any(array_keys($tags), static fn(int|string $tag): bool => str_starts_with((string) $tag, self::QUICKTIME_TAG));
            // The segment muxer, which cuts a file into parts, hands the muxer of each part only the
            // options named for it, as the lab guest measured.
            $options = [
                ...(self::after($command, '-f') === 'segment'
                    ? ['-segment_format_options', 'strict=unofficial' . ($quickTime ? ':movflags=' . self::WRITE_QUICKTIME_TAGS : '')]
                    : [...($strict === null ? ['-strict', 'unofficial'] : []), ...($quickTime ? ['-movflags', self::WRITE_QUICKTIME_TAGS] : [])]),
                ...($quickTime ? self::NO_BRAND_TAGS : []),
                ...$options,
            ];
        }

        return Result::successWithObject($options === [] ? $command : FfmpegStreamMap::withOutputOptions($command, $options));
    }

    /**
     * The Dolby Vision profile a stream's record names, 0 for a record that names none, or null for a
     * stream with no record.
     *
     * @param array<string, mixed> $stream A stream as FFprobe reports it.
     */
    public static function profileOf(array $stream): ?int
    {
        foreach (is_array($stream['side_data_list'] ?? null) ? $stream['side_data_list'] : [] as $item) {
            if (is_array($item) && ($item['side_data_type'] ?? null) === self::RECORD) {
                return Cast::toInt($item['dv_profile'] ?? 0);
            }
        }

        return null;
    }

    /**
     * The command that writes the MOV with the MP4 writer, or null when that would lose something: a
     * track it cannot write as it is, or a timecode the video does not carry.
     *
     * @param list<array<string, mixed>> $streams
     */
    private static function writtenAsMp4(CommandLine $command, array $streams, bool $part): ?CommandLine
    {
        $byIndex = array_column($streams, null, 'index');
        $timecodes = [];
        $carried = [];
        // A stream of another input is a new subtitle or a video written again, which every MP4 holds.
        foreach (array_filter(FfmpegStreamMap::outputs($command, $streams), is_int(...)) as $index) {
            $stream = $byIndex[$index];
            if (($stream['codec_tag_string'] ?? null) === 'tmcd') {
                $timecodes[$index] = self::timecodeOf($stream);
                continue;
            }
            if (FfmpegStreamMap::isCover($stream)) {
                continue;
            }
            if (!self::isAlike($stream)) {
                return null;
            }
            if (($stream['codec_type'] ?? null) === 'video') {
                $carried[] = self::timecodeOf($stream);
            }
        }
        if ($timecodes !== [] && ($part || $carried === [] || array_unique([...$timecodes, ...$carried]) !== [array_first($carried)])) {
            return null;
        }
        // The last track first, so each earlier one keeps its number until it is left out itself.
        krsort($timecodes);
        foreach (array_keys($timecodes) as $index) {
            $command = FfmpegStreamMap::without($command, $streams, $index);
        }
        $segments = self::after($command, '-f') === 'segment';

        return FfmpegStreamMap::withOutputOptions(self::withoutMuxer($command, $segments), [$segments ? '-segment_format' : '-f', 'mp4']);
    }

    /**
     * Whether both writers write a stream alike. A subtitle counts when it is already the timed text of
     * an MP4, because QuickTime's own text has another header under the same codec name.
     *
     * @param array<string, mixed> $stream
     */
    private static function isAlike(array $stream): bool
    {
        $kind = Cast::toString($stream['codec_type'] ?? '');

        return $kind === 'subtitle'
            ? ($stream['codec_tag_string'] ?? null) === 'tx3g'
            : in_array($stream['codec_name'] ?? null, self::ALIKE[$kind] ?? [], true);
    }

    /** @param array<string, mixed> $stream */
    private static function timecodeOf(array $stream): string
    {
        return Cast::toString(is_array($stream['tags'] ?? null) ? $stream['tags']['timecode'] ?? '' : '');
    }

    /** The command without the MOV writer it names, or named for its parts. */
    private static function withoutMuxer(CommandLine $command, bool $segments): CommandLine
    {
        $argv = $command->argv();
        $at = self::place($command, $segments ? '-segment_format' : '-f');
        if ($at === null) {
            return $command;
        }
        array_splice($argv, $at, 2);

        return $command->withoutArguments()->withAll(array_slice($argv, 1));
    }

    /** The value the command gives an option of its output, or null when it does not name it. */
    private static function after(CommandLine $command, string $option): ?string
    {
        $at = self::place($command, $option);

        return $at === null ? null : $command->argv()[$at + 1] ?? null;
    }

    /** Where an option of the output stands, past the last input, whose own `-f` names the kind of that input. */
    private static function place(CommandLine $command, string $option): ?int
    {
        $argv = $command->argv();
        $inputs = array_keys($argv, '-i', true);
        $output = $inputs === [] ? 1 : max($inputs) + 2;
        $at = array_search($option, array_slice($argv, $output), true);

        return $at === false ? null : $output + (int) $at;
    }
}
