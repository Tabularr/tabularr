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
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\MkvMergeIdentifyProblem;
use App\MediaProcessing\Pipeline\Services\Mp4TrackTitles;

/**
 * Reads a container's track layout from the file itself, with `mkvmerge -J` for Matroska,
 * and ffprobe for the MP4 family, whose track titles only MediaInfo reads.
 *
 * mkvmerge leaves a track it cannot read out of its list and says so only in a warning, such as a
 * DVB track whose codec data has no headers, which is how ffmpeg writes one. A mux it writes from
 * that list would lose the track, and the proof that compares the output with the list would not
 * see it, so the streams of a Matroska file are also counted with ffprobe, and a layout that lists
 * fewer video, audio, or subtitle tracks than ffprobe finds is refused. A cover picture and an
 * attached font are no tracks, because mkvmerge lists them as attachments. A caller that writes
 * with ffmpeg when mkvmerge cannot read the file whole passes `ffmpegWrites`, and gets the layout
 * ffprobe reads in place of the refusal, which {@see readWithFfprobe()} also reads for its output.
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
    public function read(string $path, ContainerFormat $format, bool $ffmpegWrites = false): Result
    {
        $command = $format === ContainerFormat::Matroska
            ? $this->toolPaths->commandLine(ExternalTool::MkvMerge)->with('-J', $path)
            : $this->toolPaths->commandLine(ExternalTool::Ffprobe)
                ->with('-v', 'error', '-show_streams', '-show_chapters', '-of', 'json', $path);

        $run = $this->commandRunner->run($command, logDebug: $format !== ContainerFormat::Matroska, timeoutSeconds: SettingsRegistry::TOOL_IDENTIFY_TIMEOUT_SECONDS)
            ->log($this->resultHandler, __METHOD__);
        if ($run->isFailure()) {
            return Result::commandFailure('Could not read the tracks of ' . LogText::path($path) . ': ' . ($format === ContainerFormat::Matroska ? MkvMergeIdentifyProblem::fromOutput($this->commandRunner->output(), $run->getMessage()) : $run->getMessage()))
                ->withCategory(LogCategory::forClass(self::class))->withCause($run);
        }

        // ffprobe also says what is wrong with a file, such as a chapter track it cannot find, beside
        // the listing, so the listing is read from stdout alone.
        $json = Json::decodeValue($this->commandRunner->stdout(), $jsonError, true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($json)) {
            return Result::invalidJsonFailure('The track listing of ' . LogText::path($path) . ' is not JSON: ' . $jsonError)
                ->withCategory(LogCategory::forClass(self::class));
        }

        if ($format === ContainerFormat::Matroska) {
            $layout = ContainerLayout::fromMkvMergeJson($json);

            return $layout->isFailure() ? $layout : $this->withEveryTrack($path, $layout->getValue(), $ffmpegWrites);
        }
        $titles = $this->mp4TrackTitles->read($path)->log($this->resultHandler, __METHOD__);
        if ($titles->isFailure()) {
            return Result::invalidMetadataFailure('Could not read the tracks of ' . LogText::path($path) . ': ' . $titles->getMessage())
                ->withCategory(LogCategory::forClass(self::class))->withCause($titles);
        }

        return ContainerLayout::fromFfprobeJson($json, $titles->getValue());
    }

    /**
     * The layout ffprobe reads of a Matroska file, with every track, attachment, chapter, and tag,
     * for a file mkvmerge cannot read whole, which ffmpeg writes.
     *
     * @return Result<ContainerLayout>
     */
    public function readWithFfprobe(string $path): Result
    {
        $command = $this->toolPaths->commandLine(ExternalTool::Ffprobe)
            ->with('-v', 'error', '-show_streams', '-show_chapters', '-show_format', '-of', 'json', $path);
        $run = $this->commandRunner->run($command, logDebug: true, timeoutSeconds: SettingsRegistry::TOOL_IDENTIFY_TIMEOUT_SECONDS)
            ->log($this->resultHandler, __METHOD__);
        if ($run->isFailure()) {
            return Result::commandFailure('Could not read the tracks of ' . LogText::path($path) . ' with ffprobe: ' . $run->getMessage())
                ->withCategory(LogCategory::forClass(self::class))->withCause($run);
        }
        $json = Json::decodeValue($this->commandRunner->stdout(), $jsonError, true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($json)) {
            return Result::invalidJsonFailure('The track listing of ' . LogText::path($path) . ' is not JSON: ' . $jsonError)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return ContainerLayout::fromFfprobeMatroskaJson($json);
    }

    /**
     * The Matroska layout, or when ffprobe finds a video, audio, or subtitle track that mkvmerge
     * does not list, the layout ffprobe reads for a caller that writes with ffmpeg, and a failure
     * for any other.
     *
     * @return Result<ContainerLayout>
     */
    private function withEveryTrack(string $path, ContainerLayout $layout, bool $ffmpegWrites): Result
    {
        $command = $this->toolPaths->commandLine(ExternalTool::Ffprobe)
            ->with('-v', 'error', '-show_entries', 'stream=codec_type:stream_disposition=attached_pic', '-of', 'json', $path);
        $run = $this->commandRunner->run($command, logDebug: true, timeoutSeconds: SettingsRegistry::TOOL_IDENTIFY_TIMEOUT_SECONDS)
            ->log($this->resultHandler, __METHOD__);
        $json = $run->isFailure() ? null : Json::decodeValue($this->commandRunner->stdout(), $jsonError, true);
        if (!is_array($json) || !is_array($json['streams'] ?? null)) {
            return Result::commandFailure("Could not count the tracks of the MKV with ffprobe, so nothing was changed\n"
                . ($run->isFailure() ? $run->getMessage() : 'ffprobe printed no stream list') . ': ' . LogText::path($path))
                ->withCategory(LogCategory::forClass(self::class))->withCause($run);
        }

        $found = [TrackKind::Video->value => 0, TrackKind::Audio->value => 0, TrackKind::Subtitles->value => 0];
        foreach ($json['streams'] as $stream) {
            $disposition = is_array($stream) && is_array($stream['disposition'] ?? null) ? $stream['disposition'] : [];
            $kind = is_array($stream) ? TrackKind::fromToolType(Cast::toString($stream['codec_type'] ?? '')) : TrackKind::Data;
            if (isset($found[$kind->value]) && Cast::toInt($disposition['attached_pic'] ?? 0) === 0) {
                $found[$kind->value]++;
            }
        }
        $missing = [];
        foreach ($found as $kind => $count) {
            $listed = count(array_filter($layout->tracks, static fn(ContainerTrack $track): bool => $track->kind->value === $kind));
            if ($count > $listed) {
                $noun = TrackKind::from($kind) === TrackKind::Subtitles ? 'subtitle' : $kind;
                $missing[] = CountFormatter::withNoun($count - $listed, $noun . ' track', $noun . ' tracks');
            }
        }

        if ($missing !== [] && $ffmpegWrites) {
            return $this->readWithFfprobe($path);
        }

        return $missing === []
            ? Result::successWithObject($layout)
            : Result::commandFailure("The MKV would lose a track mkvmerge cannot read, so nothing was changed\nmkvmerge does not list "
                . implode(' and ', $missing) . ' of the video that ffprobe finds: ' . LogText::path($path))
                ->withCategory(LogCategory::forClass(self::class));
    }
}
