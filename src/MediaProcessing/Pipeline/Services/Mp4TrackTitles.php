<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Config\SettingsRegistry;
use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Worker\MediaFileReferences;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;

/**
 * Keeps the track titles of an MP4, M4V, or MOV file through an FFmpeg stream copy.
 *
 * FFmpeg 7 reads no track title from these containers, so a copy clears every one. MediaInfo
 * reads them, and each is written again. MediaInfo joins a track's name and its handler name
 * into one title, so the handler name is cleared, or the next read would find it twice.
 */
class Mp4TrackTitles
{
    private readonly HostPlatform $platform;

    public function __construct(
        private readonly CommandRunner $commandRunner,
        private readonly ToolPathResolver $toolPaths,
        private readonly FfprobeClient $ffprobe,
        private readonly ResultHandler $resultHandler,
        ?HostPlatform $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /** Whether a path's extension names a container whose titles FFmpeg does not read. */
    public static function concerns(string $path): bool
    {
        return in_array(strtolower(TempDirectoryNames::extensionOf($path)), ['mp4', 'm4v', 'mov'], true);
    }

    /**
     * The title of each track that has one, by MediaInfo's stream order, which
     * {@see FfmpegStreamMap::ordersByIndex()} gives for each FFmpeg index.
     *
     * @return Result<array<int, string>>
     */
    public function read(string $path): Result
    {
        $described = $this->describe($path);
        if ($described->isFailure()) {
            return $described;
        }
        $titles = array_map(static fn(array $track): string => $track['title'], $described->getValue());

        return Result::successWithArray(array_filter($titles, static fn(string $title): bool => trim($title) !== ''));
    }

    /**
     * Each video, audio, and text track by MediaInfo's stream order, with its title or an empty
     * one. A text track is forced by its role or by the display flags of its samples, and FFmpeg
     * reads the role alone.
     *
     * @return Result<array<int, array{title: string, forced: bool}>>
     */
    public function describe(string $path): Result
    {
        $refusal = MediaFileReferences::reasonOn($this->platform, $path);
        if ($refusal !== null) {
            return Result::invalidMetadataFailure('MediaInfo is not run on ' . LogText::path($path) . '. ' . $refusal)->withCategory(LogCategory::forClass(self::class));
        }
        $command = $this->toolPaths->commandLine(ExternalTool::MediaInfo)
            ->with('--Output=JSON', WindowsLongPath::forToolArgument($path));
        $run = $this->commandRunner->run(
            $command,
            timeoutSeconds: SettingsRegistry::TOOL_IDENTIFY_TIMEOUT_SECONDS,
            maxOutputBytes: SettingsRegistry::MEDIAINFO_OUTPUT_MAX_BYTES,
        )->log($this->resultHandler, __METHOD__);
        $output = $this->commandRunner->stdout();
        $this->commandRunner->clearOutput();
        if ($run->isFailure()) {
            return Result::commandFailure('MediaInfo could not read the track titles of ' . LogText::path($path))->withCause($run)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $json = Json::decodeValue($output, $jsonError, true, 512, JSON_BIGINT_AS_STRING);
        $media = is_array($json) ? ($json['media'] ?? null) : null;
        $tracks = is_array($media) ? ($media['track'] ?? null) : null;
        if (!is_array($tracks)) {
            return Result::invalidJsonFailure('MediaInfo listed no tracks of ' . LogText::path($path))
                ->withCategory(LogCategory::forClass(self::class));
        }

        $described = [];
        foreach ($tracks as $track) {
            if (!is_array($track) || !in_array($track['@type'] ?? null, ['Video', 'Audio', 'Text'], true)) {
                continue;
            }
            $index = Cast::toIntOrNull($track['StreamOrder'] ?? null);
            if ($index !== null) {
                $described[$index] = [
                    'title' => Cast::toString($track['Title'] ?? ''),
                    'forced' => str_contains(Cast::toString($track['Forced'] ?? ''), 'Yes'),
                ];
            }
        }

        return Result::successWithArray($described);
    }

    /**
     * The command with every title the copy would clear set again. A title the command sets
     * itself still wins, because FFmpeg takes the last value of a tag.
     *
     * FFmpeg's muxer for an `.m4v` name writes no track title, so a command that names no muxer
     * gets the MP4 one, which is the one the other tasks name.
     *
     * @param array<int, string> $newTitles titles that replace the file's own, by MediaInfo's stream order
     * @return Result<CommandLine>
     */
    public function prepare(CommandLine $command, string $sourcePath, string $outputContainer, array $newTitles = []): Result
    {
        if (!self::concerns($sourcePath)) {
            return Result::successWithObject($command);
        }
        $read = $this->read($sourcePath);
        if ($read->isFailure()) {
            return Result::invalidMetadataFailure('The track titles could not be read')->withCause($read);
        }
        $titles = $newTitles + $read->getValue();
        if ($titles === []) {
            return Result::successWithObject($command);
        }
        $streams = $this->ffprobe->streamData($sourcePath, true);
        if ($streams->isFailure()) {
            return Result::commandFailure('The tracks could not be read')->withCause($streams);
        }

        $orders = FfmpegStreamMap::ordersByIndex($streams->getValue());
        $arguments = [];
        foreach (FfmpegStreamMap::outputs($command, $streams->getValue()) as $output => $index) {
            $title = $titles[$orders[$index ?? -1] ?? -1] ?? null;
            if ($title === null) {
                continue;
            }
            array_push($arguments, '-metadata:s:' . $output, 'title=' . $title);
            array_push($arguments, '-metadata:s:' . $output, 'handler_name=');
        }

        if ($arguments !== [] && strtolower($outputContainer) === 'm4v') {
            $muxer = array_search('-f', $command->argv(), true);
            $arguments = match (true) {
                $muxer === false => [...$arguments, '-f', 'mp4'],
                ($command->argv()[(int) $muxer + 1] ?? '') === 'segment' => [...$arguments, '-segment_format', 'mp4'],
                default => $arguments,
            };
        }

        return Result::successWithObject(FfmpegStreamMap::withOutputOptions($command, $arguments));
    }
}
