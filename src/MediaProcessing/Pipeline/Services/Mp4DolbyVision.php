<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;

/**
 * Keeps the Dolby Vision configuration record of a video in every FFmpeg stream copy into an MP4 or
 * an M4V.
 *
 * A player reads the record to show Dolby Vision, and a profile 5 picture without it shows in wrong
 * colors. FFmpeg copies each frame's metadata, and writes the record into an MP4 only with
 * `-strict unofficial`, as a lab guest measured (the private
 * verify/exact-cuts-edit-lists-room-and-dolby-vision-copies-2026-12-22). Its MOV writer writes no
 * record with the option either, so a copy into a MOV is left as it is.
 */
class Mp4DolbyVision
{
    /** The side data FFprobe reports a stream's Dolby Vision configuration in. */
    public const string RECORD = 'DOVI configuration record';

    public function __construct(
        private readonly FfprobeClient $ffprobe,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The command with the option that keeps the record, for a source that has one. Its output path
     * must be its final argument. A command that sets the option itself, a copy into another
     * container, and a source without Dolby Vision come back unchanged.
     *
     * @return Result<CommandLine>
     */
    public function prepare(CommandLine $command, string $sourcePath, string $outputContainer): Result
    {
        if (!in_array(strtolower($outputContainer), ['mp4', 'm4v'], true) || in_array('-strict', $command->argv(), true)) {
            return Result::successWithObject($command);
        }
        $streams = $this->ffprobe->streamData($sourcePath, true)->log($this->resultHandler, __METHOD__);
        if ($streams->isFailure()) {
            return Result::commandFailure('The tracks could not be read')->withCause($streams);
        }

        if (!array_any($streams->getValue(), self::hasRecord(...))) {
            return Result::successWithObject($command);
        }
        // The segment muxer, which cuts a file into parts, hands the muxer of each part only the
        // options named for it, as the lab guest measured.
        $argv = $command->argv();
        $muxer = array_search('-f', $argv, true);
        $segments = $muxer !== false && ($argv[$muxer + 1] ?? '') === 'segment';

        return Result::successWithObject(FfmpegStreamMap::withOutputOptions($command, $segments ? ['-segment_format_options', 'strict=unofficial'] : ['-strict', 'unofficial']));
    }

    /** @param array<string, mixed> $stream A stream as FFprobe reports it. */
    private static function hasRecord(array $stream): bool
    {
        $sideData = $stream['side_data_list'] ?? null;

        return is_array($sideData) && array_any($sideData, static fn(mixed $item): bool => is_array($item) && ($item['side_data_type'] ?? null) === self::RECORD);
    }
}
