<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding\Rewrite;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\MkvMergeIdentifyProblem;
use App\MediaProcessing\Pipeline\Services\Mp4TrackTitles;

/**
 * Reads a container's track layout from the file itself, with `mkvmerge -J` for Matroska,
 * and ffprobe for the MP4 family, whose track titles only MediaInfo reads.
 *
 * It never reads a cache, because it reads a temp output a moment after the mux wrote it.
 */
class ContainerLayoutReader
{
    public function __construct(
        private readonly CommandRunner $commandRunner,
        private readonly ToolPathResolver $toolPaths,
        private readonly ResultHandler $resultHandler,
        private readonly Mp4TrackTitles $mp4TrackTitles,
    ) {}

    /** @return Result<ContainerLayout> */
    public function read(string $path, ContainerFormat $format): Result
    {
        $command = $format === ContainerFormat::Matroska
            ? $this->toolPaths->commandLine(ExternalTool::MkvMerge)->with('-J', $path)
            : $this->toolPaths->commandLine(ExternalTool::Ffprobe)
                ->with('-v', 'error', '-show_streams', '-show_chapters', '-of', 'json', $path);

        $run = $this->commandRunner->run($command, logDebug: $format !== ContainerFormat::Matroska, timeoutSeconds: SettingsRegistry::TOOL_IDENTIFY_TIMEOUT_SECONDS)
            ->log($this->resultHandler, __METHOD__);
        $output = $this->commandRunner->output();
        if ($run->isFailure()) {
            return Result::commandFailure('Could not read the tracks of ' . LogText::path($path) . ': ' . ($format === ContainerFormat::Matroska ? MkvMergeIdentifyProblem::fromOutput($output, $run->getMessage()) : $run->getMessage()))
                ->withCategory(LogCategory::forClass(self::class))->withCause($run);
        }

        $json = Json::decodeValue($output, $jsonError, true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($json)) {
            return Result::invalidJsonFailure('The track listing of ' . LogText::path($path) . ' is not JSON: ' . $jsonError)
                ->withCategory(LogCategory::forClass(self::class));
        }

        if ($format === ContainerFormat::Matroska) {
            return ContainerLayout::fromMkvMergeJson($json);
        }
        $titles = $this->mp4TrackTitles->read($path)->log($this->resultHandler, __METHOD__);
        if ($titles->isFailure()) {
            return Result::invalidMetadataFailure('Could not read the tracks of ' . LogText::path($path) . ': ' . $titles->getMessage())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return ContainerLayout::fromFfprobeJson($json, $titles->getValue());
    }
}
