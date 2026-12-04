<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;

/**
 * What an FFmpeg stream copy of or into an MP4, M4V, or MOV file needs beyond its own maps: the
 * chapter text streams left out and written again, and the track titles and languages kept.
 */
class Mp4StreamCopy
{
    public function __construct(
        private readonly Mp4ChapterStreams $chapters,
        private readonly Mp4TrackTitles $titles,
        private readonly Mp4TrackLanguages $languages,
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

        return $prepared->isFailure() ? $prepared : $this->languages->prepare($prepared->getValue(), $sourcePath, $outputContainer);
    }

    /**
     * The command that splits a file, with its chapter text left out and its titles kept. The
     * segment muxer writes no chapters.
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

        return $this->titles->prepare($prepared, $sourcePath, $outputContainer);
    }
}
