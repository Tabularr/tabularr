<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;

/**
 * What an FFmpeg stream copy of or into an MP4, M4V, or MOV file needs beyond its own maps: the
 * chapter text streams left out and written again, the track titles, the languages, the Dolby
 * Vision record, and the tags of a camera kept, and an H.265 video tagged as Apple asks.
 *
 * Every command it prepares is followed by {@see finish()} once it ran, or by {@see finishPart()} for
 * each part of a split, because FFmpeg cannot write all of that into a MOV.
 */
class Mp4StreamCopy
{
    public function __construct(
        private readonly Mp4ChapterStreams $chapters,
        private readonly Mp4TrackTitles $titles,
        private readonly Mp4TrackLanguages $languages,
        private readonly Mp4DolbyVision $dolbyVision,
        private readonly MovCopyFinisher $finisher,
    ) {}

    /**
     * The command ready to run. Its output path must be its final argument.
     *
     * @param array<int, string> $newTitles titles that replace the source's own, by MediaInfo's stream order
     * @param bool $part whether the source is one part of a split, whose video can carry the timecode of the whole file
     * @return Result<CommandLine>
     */
    public function prepare(CommandLine $command, string $sourcePath, string $outputContainer, array $newTitles = [], bool $part = false): Result
    {
        $prepared = $this->chapters->prepare($command, $sourcePath, $outputContainer);

        if ($prepared->isSuccess()) {
            $prepared = $this->titles->prepare($prepared->getValue(), $sourcePath, $outputContainer, $newTitles);
        }

        if ($prepared->isSuccess()) {
            $prepared = $this->languages->prepare($prepared->getValue(), $sourcePath, $outputContainer);
        }

        return $prepared->isFailure() ? $prepared : $this->dolbyVision->prepare($prepared->getValue(), $sourcePath, $outputContainer, $part);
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
     * Puts into a MOV what FFmpeg left out of it, once the prepared command has written it and before
     * the copy is checked. A failure means that the copy must not be used.
     *
     * @param array<int, array<array-key, mixed>> $records the Dolby Vision record of a video the command took
     *                                                  from another input, by the number of its output stream
     * @param ?string $original the file whose row says what was lost, when it is not the source
     * @return Result<null>
     */
    public function finish(CommandLine $command, string $sourcePath, string $outputPath, string $outputContainer, array $records = [], ?string $original = null): Result
    {
        return $this->finisher->finish($command, $sourcePath, $outputPath, $outputContainer, $records, $original);
    }

    /**
     * What {@see finish()} does, for one part that a command of {@see prepareSplit()} wrote.
     *
     * @param CommandLine $command a command that maps the tracks the parts keep, chapter text included
     * @return Result<null>
     */
    public function finishPart(CommandLine $command, string $sourcePath, string $partPath, string $outputContainer): Result
    {
        if (strtolower($outputContainer) !== 'mov') {
            return Result::success();
        }
        $exclusions = $this->chapters->exclusions($sourcePath, $outputContainer);

        return $exclusions->isFailure()
            ? Result::commandFailure('The chapter tracks could not be read')->withCause($exclusions)
            : $this->finish($command->withAll($exclusions->getValue()), $sourcePath, $partPath, $outputContainer);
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
