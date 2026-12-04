<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Logging\LogCategory;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;

/**
 * The one rule for QuickTime chapter text streams in an FFmpeg stream copy.
 *
 * FFmpeg cannot copy a chapter text stream into an MP4, M4V or MOV output: an M4V or MOV
 * fails to write its header, and an MP4 gains a stray `gpmd` data stream on every pass. A
 * copy therefore leaves the stream out and writes it again from the input's chapter list.
 * Other data streams, such as a MOV timecode, keep their usual handling, and an MKV output
 * is never probed.
 */
class Mp4ChapterStreams
{
    public function __construct(
        private readonly FfprobeClient $ffprobe,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** Identifies the chapter text stream without excluding other data streams. */
    public static function isChapterText(mixed $stream): bool
    {
        return is_array($stream)
            && ($stream['codec_type'] ?? null) === 'data'
            && ($stream['codec_name'] ?? null) === 'bin_data'
            && ($stream['codec_tag_string'] ?? null) === 'text';
    }

    /**
     * The output options that follow the caller's stream maps: each chapter text stream left
     * out, then the chapters written again from the input. Empty when there is none.
     *
     * @return Result<list<string>>
     */
    public function copyArguments(string $sourcePath, string $outputContainer): Result
    {
        $exclusions = $this->exclusions($sourcePath, $outputContainer)->log($this->resultHandler, __METHOD__);
        if ($exclusions->isFailure() || $exclusions->getValue() === []) {
            return $exclusions;
        }
        return Result::successWithArray([...$exclusions->getValue(), '-map_chapters', '0']);
    }

    /**
     * The stream maps that leave each chapter text stream out, and nothing more. The segment
     * muxer writes no chapters, so a split uses these alone.
     *
     * @return Result<list<string>>
     */
    public function exclusions(string $sourcePath, string $outputContainer): Result
    {
        if (!in_array(strtolower($outputContainer), ['mp4', 'm4v', 'mov'], true)) {
            return Result::successWithArray([]);
        }
        $read = $this->ffprobe->streamData($sourcePath, true)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        $arguments = [];
        foreach ($read->getValue() as $stream) {
            if (!self::isChapterText($stream)) {
                continue;
            }
            $index = Cast::toIntOrNull($stream['index'] ?? null);
            if ($index === null || $index < 0) {
                return Result::invalidMetadataFailure('A chapter track has no valid stream ID')
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $arguments = [...$arguments, '-map', '-0:' . $index . '?'];
        }
        return Result::successWithArray($arguments);
    }

    /**
     * The command with the copy arguments placed before its output path, which must be its
     * final argument. A command for a source without chapter text comes back unchanged.
     *
     * @return Result<CommandLine>
     */
    public function prepare(CommandLine $command, string $sourcePath, string $outputContainer): Result
    {
        $options = $this->copyArguments($sourcePath, $outputContainer)->log($this->resultHandler, __METHOD__);
        if ($options->isFailure()) {
            return $options;
        }
        if ($options->getValue() === []) {
            return Result::successWithObject($command);
        }
        $argv = $command->argv();
        $output = $argv[count($argv) - 1];
        return Result::successWithObject($command->withoutArguments()
            ->withAll(array_slice($argv, 1, -1))->withAll($options->getValue())->with($output));
    }
}
