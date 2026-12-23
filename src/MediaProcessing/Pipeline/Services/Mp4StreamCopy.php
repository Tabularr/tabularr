<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;

/**
 * What an FFmpeg stream copy of or into an MP4, M4V, or MOV file needs beyond its own maps: the
 * chapter text streams left out and written again, the track titles, the languages, and the Dolby
 * Vision record kept, and an H.265 video tagged as Apple asks.
 */
class Mp4StreamCopy
{
    public function __construct(
        private readonly Mp4ChapterStreams $chapters,
        private readonly Mp4TrackTitles $titles,
        private readonly Mp4TrackLanguages $languages,
        private readonly Mp4DolbyVision $dolbyVision,
    ) {}

    /**
     * The command ready to run. Its output path must be its final argument.
     *
     * @param array<int, string> $newTitles titles that replace the source's own, by MediaInfo's stream order
     * @return Result<CommandLine>
     */
    public function prepare(CommandLine $command, string $sourcePath, string $outputContainer, array $newTitles = []): Result
    {
        $prepared = $this->chapters->prepare($command, $sourcePath, $outputContainer);

        if ($prepared->isSuccess()) {
            $prepared = $this->titles->prepare($prepared->getValue(), $sourcePath, $outputContainer, $newTitles);
        }

        if ($prepared->isSuccess()) {
            $prepared = $this->languages->prepare($prepared->getValue(), $sourcePath, $outputContainer);
        }

        return $prepared->isFailure() ? $prepared : $this->keepDolbyVision($prepared->getValue(), $sourcePath, $outputContainer);
    }

    /**
     * The command with the source's Dolby Vision record kept and its H.265 video tagged, for a writer
     * that places the chapters, the titles, and the languages of its copy itself, as the subtitle
     * track rewrite does from the tracks it planned. {@see prepare()} and {@see prepareSplit()} keep
     * the record with the rest.
     *
     * @return Result<CommandLine>
     */
    public function keepDolbyVision(CommandLine $command, string $sourcePath, string $outputContainer): Result
    {
        return $this->dolbyVision->prepare($command, $sourcePath, $outputContainer);
    }

    /**
     * The refusal {@see prepare()} would give the copy for a language a MOV cannot hold, asked
     * before anything is written, as a dry run asks it. See {@see Mp4TrackLanguages::checkBeforeTheCopy()}.
     *
     * @param \Closure(list<array<string, mixed>>): Result<CommandLine> $command the copy's command, built from the source's tracks
     * @return Result<null>
     */
    public function checkBeforeTheCopy(string $sourcePath, string $outputContainer, \Closure $command): Result
    {
        return $this->languages->checkBeforeTheCopy($sourcePath, $outputContainer, $command);
    }

    /**
     * The command that splits a file, with its chapter text left out and its titles, languages,
     * and Dolby Vision record kept, as {@see prepare()} keeps them, so a part of a MOV refuses a language QuickTime's table
     * lacks rather than lose it. The segment muxer writes no chapters.
     *
     * @return Result<CommandLine>
     */
    public function prepareSplit(CommandLine $command, string $sourcePath, string $outputContainer): Result
    {
        $exclusions = $this->chapters->exclusions($sourcePath, $outputContainer);
        if ($exclusions->isFailure()) {
            return Result::commandFailure('The chapter tracks could not be read')->withCause($exclusions);
        }
        $argv = $command->argv();
        $prepared = $command->withoutArguments()
            ->withAll(array_slice($argv, 1, -1))->withAll($exclusions->getValue())->with($argv[count($argv) - 1]);

        $titled = $this->titles->prepare($prepared, $sourcePath, $outputContainer);

        $spoken = $titled->isFailure() ? $titled : $this->languages->prepare($titled->getValue(), $sourcePath, $outputContainer);

        return $spoken->isFailure() ? $spoken : $this->dolbyVision->prepare($spoken->getValue(), $sourcePath, $outputContainer, part: true);
    }
}
