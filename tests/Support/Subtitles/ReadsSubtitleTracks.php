<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractor;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\PgsTimingReader;
use App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetimer;
use Tests\Support\FileTransferFactory;
use Tests\Support\PageReadsFactory;
use Tests\Support\Streaming\AnswersSourceProbes;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolPaths;
use Tests\Support\Subtitles\EmbeddedSubtitleReaderFactory;

/**
 * A {@see SubtitleTrackText} whose tools give set texts: each subtitle track of every video is a
 * pair of its Matroska codec and its text, and `$trackCommands` records every command line but mkvmerge's
 * listing of the tracks.
 */
trait ReadsSubtitleTracks
{
    use AnswersSourceProbes;

    /** @var list<list<string>> */
    private array $trackCommands = [];

    /** @param array<string, list<array{string, string}>>|list<array{string, string}> $tracks The tracks of every video, or of each video by its path. */
    private function trackText(array $tracks, string $folder, string $start = '0.000000'): SubtitleTrackText
    {
        $of = self::tracksOf($tracks);
        $listed = '';
        $stdout = '';
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(function (CommandLine $command) use ($of, &$listed, &$stdout): Result {
            $argv = $command->argv();
            if (($argv[1] ?? '') === '-J') {
                $rows = [];
                foreach ($of($argv[2]) as $index => [$codec]) {
                    $rows[] = ['id' => $index + 1, 'type' => 'subtitles', 'properties' => ['codec_id' => $codec, 'uid' => $index + 100]];
                }
                $listed = (string) json_encode(['tracks' => [['id' => 0, 'type' => 'video', 'properties' => []], ...$rows]]);

                return Result::success();
            }
            $this->trackCommands[] = $argv;
            $path = $argv[(int) array_search('-i', $argv, true) + 1];
            $stdout = $of($path)[(int) substr($argv[(int) array_search('-map', $argv, true) + 1], 4)][1] ?? '';

            return Result::success();
        });
        $runner->method('runWatched')->willReturnCallback(function (CommandLine $command) use ($of): Result {
            $argv = $command->argv();
            $this->trackCommands[] = $argv;
            if (($argv[1] ?? '') === 'tracks') {
                foreach (array_slice($argv, 3) as $output) {
                    [$id, $path] = explode(':', $output, 2);
                    file_put_contents($path, $of($argv[2])[(int) $id - 1][1]);
                }

                return Result::success();
            }
            $video = $argv[(int) array_search('-i', $argv, true) + 1];
            file_put_contents((string) end($argv), $of($video)[(int) substr($argv[(int) array_search('-map', $argv, true) + 1], 2) - 1][1]);

            return Result::success();
        });
        $runner->method('output')->willReturnCallback(static function () use (&$listed): string {
            return $listed;
        });
        $runner->method('stdout')->willReturnCallback(static function () use (&$stdout): string {
            return $stdout;
        });
        $probe = self::sourceProbe('{"format":{"start_time":"' . $start . '"},"streams":[{"codec_type":"video","codec_name":"h264"}]}');
        $logger = FileTransferFactory::silentLogger();
        $handler = new ResultHandler($logger);

        $reader = EmbeddedSubtitleReaderFactory::with($runner, $logger);

        return new SubtitleTrackText(
            $reader,
            $handler,
            $probe,
            new EmbeddedTextExtractor($runner, self::createStub(FfprobeClient::class), new PgsTimingReader(), ToolPaths::offPath(), $handler, $logger, $probe, new SubtitleRetimer(), PageReadsFactory::none(), $reader),
            TempPathProviderFactory::under($folder),
        );
    }

    /**
     * @param array<string, list<array{string, string}>>|list<array{string, string}> $tracks
     * @return \Closure(string): list<array{string, string}>
     */
    private static function tracksOf(array $tracks): \Closure
    {
        return static function (string $path) use ($tracks): array {
            $found = [];
            foreach (array_is_list($tracks) ? $tracks : ($tracks[$path] ?? []) as $track) {
                if (is_string($track[0]) && is_string($track[1] ?? null)) {
                    $found[] = [$track[0], $track[1]];
                }
            }

            return $found;
        };
    }
}
