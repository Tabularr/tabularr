<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Processors;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;

/**
 * Thin adapter around `ffprobe`, run through the sanctioned {@see CommandRunner} exec
 * adapter, which spawns through `proc_open` and merges stdout and stderr, so no
 * hand-written `2>&1` is needed.
 *
 * It is the one place that builds the command and decodes and validates the JSON, and
 * callers get a typed {@see Result} rather than a raw `string|false|null`. The JSON is
 * read from stdout alone, because ffprobe exits 0 with valid JSON while printing decoder
 * warnings such as `[eac3] exponent 25 is out-of-range` to stderr.
 */
class FfprobeClient
{
    public function __construct(
        private readonly CommandRunner   $execCommand,
        private readonly ResultHandler $resultHandler,
        private readonly ToolPathResolver $toolPaths,
    ) {}

    /**
     * Raw `-show_streams` probe text for $path, optionally including `-show_format`.
     *
     * It returns whatever ffprobe printed, so the caller can pattern-match it for
     * `codec_type=audio` or `sample_rate=`, and reports a failure only when the process
     * could not run at all.
     *
     * @return Result<string>
     */
    public function showStreams(string $path, bool $withFormat = false): Result
    {
        $command = $this->toolPaths->commandLine(ExternalTool::Ffprobe)
            ->with('-v', 'error', '-show_streams')
            ->withWhen($withFormat, '-show_format')
            ->with($path);

        $execResult = $this->execCommand->run($command, timeoutSeconds: SettingsRegistry::TOOL_IDENTIFY_TIMEOUT_SECONDS);
        $output = $this->execCommand->output();
        $this->execCommand->clearOutput();

        // A non-zero ffprobe exit with no output means the process failed to run, through a
        // bad path or a missing ffprobe, and that is reported. Otherwise the probe text
        // goes back to the caller, which validates the content.
        if ($execResult->isFailure() && $output === '') {
            $this->resultHandler->log($execResult, __METHOD__);
            return Result::commandFailure('ffprobe produced no output for: ' . LogText::path($path));
        }

        return Result::successWithString($output, 'showStreams', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The start of each chapter in $path, in seconds and ascending, through `-show_chapters`.
     * A file with no chapters answers an empty list.
     *
     * @return Result<list<float>>
     */
    public function chapterStarts(string $path): Result
    {
        $read = $this->chapters($path);
        if ($read->isFailure()) {
            return $read;
        }
        $starts = array_column($read->getValue(), 'start');

        return Result::successWithArray($starts, 'chapterStarts', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Each chapter in $path with its start in seconds and its title, ascending. A chapter with
     * no title has an empty one.
     *
     * @return Result<list<array{start: float, title: string}>>
     */
    public function chapters(string $path): Result
    {
        $command = $this->toolPaths->commandLine(ExternalTool::Ffprobe)
            ->with('-v', 'error', '-show_chapters', '-print_format', 'json', $path);

        $execResult = $this->execCommand->run($command, timeoutSeconds: SettingsRegistry::TOOL_IDENTIFY_TIMEOUT_SECONDS);
        $stdout = $this->execCommand->stdout();
        $this->execCommand->clearOutput();
        if ($execResult->isFailure()) {
            $this->resultHandler->log($execResult, __METHOD__);
            return Result::commandFailure('ffprobe could not read the chapters of: ' . LogText::path($path));
        }

        /** @var array{chapters?: array<int, array<string, mixed>>}|null $decoded */
        $decoded = Json::decodeValue($stdout, $jsonError);
        if (!is_array($decoded) || !is_array($decoded['chapters'] ?? null)) {
            return Result::invalidJsonFailure('ffprobe returned invalid chapter data for: ' . LogText::path($path));
        }

        $chapters = [];
        foreach ($decoded['chapters'] as $chapter) {
            $start = is_array($chapter) && is_numeric($chapter['start_time'] ?? null) ? (float) $chapter['start_time'] : null;
            if ($start === null) {
                continue;
            }
            $tags = is_array($chapter['tags'] ?? null) ? $chapter['tags'] : [];
            $chapters[] = ['start' => $start, 'title' => Cast::toString($tags['title'] ?? null)];
        }
        usort($chapters, static fn(array $a, array $b): int => $a['start'] <=> $b['start']);

        return Result::successWithArray($chapters, 'chapters', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Audio streams for $path as decoded objects, through
     * `-select_streams a -print_format json`.
     *
     * @return Result<list<array<string, mixed>>>
     */
    public function audioStreams(string $path): Result
    {
        $command = $this->toolPaths->commandLine(ExternalTool::Ffprobe)
            ->with('-v', 'error', '-show_streams', '-select_streams', 'a', '-print_format', 'json', $path);

        $execResult = $this->execCommand->run($command, timeoutSeconds: SettingsRegistry::TOOL_IDENTIFY_TIMEOUT_SECONDS);
        $output = $this->execCommand->output();
        $stdout = $this->execCommand->stdout();
        $this->execCommand->clearOutput();

        if ($execResult->isFailure() && $output === '') {
            $this->resultHandler->log($execResult, __METHOD__);
            return Result::commandFailure('ffprobe (json) produced no output for: ' . LogText::path($path));
        }

        /** @var array{streams?: array<int, array<string, mixed>>}|null $decoded */
        $decoded = Json::decodeValue($stdout, $jsonError);
        if (!is_array($decoded) || !isset($decoded['streams']) || !is_array($decoded['streams'])) {
            return Result::commandFailure('ffprobe returned no audio streams for: ' . LogText::path($path));
        }

        return Result::successWithArray(array_values($decoded['streams']), 'audioStreams', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The subtitle streams of $path in their order, through `-select_streams s`, which is the
     * order `-map 0:s:N` counts. A file with none answers an empty list.
     *
     * @return Result<list<array<string, mixed>>>
     */
    public function subtitleStreams(string $path): Result
    {
        $command = $this->toolPaths->commandLine(ExternalTool::Ffprobe)
            ->with('-v', 'error', '-show_streams', '-select_streams', 's', '-print_format', 'json', $path);

        $execResult = $this->execCommand->run($command, timeoutSeconds: SettingsRegistry::TOOL_IDENTIFY_TIMEOUT_SECONDS);
        $stdout = $this->execCommand->stdout();
        $this->execCommand->clearOutput();
        if ($execResult->isFailure()) {
            $this->resultHandler->log($execResult, __METHOD__);
            return Result::commandFailure('ffprobe could not read the subtitle streams of: ' . LogText::path($path));
        }

        /** @var array{streams?: array<int, array<string, mixed>>}|null $decoded */
        $decoded = Json::decodeValue($stdout, $jsonError);
        if (!is_array($decoded) || !is_array($decoded['streams'] ?? null)) {
            return Result::invalidJsonFailure('ffprobe returned invalid subtitle stream data for: ' . LogText::path($path));
        }

        return Result::successWithArray(array_values($decoded['streams']), 'subtitleStreams', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Return every ffprobe stream with dispositions and tags intact. Track-edit snapshots
     * need the complete stream inventory rather than the audio streams alone.
     *
     * @return Result<list<array<string, mixed>>>
     */
    public function streamData(string $path, bool $requireSuccessfulExit = false): Result
    {
        $container = $this->container($path, $requireSuccessfulExit);

        return $container->isFailure() ? $container
            : Result::successWithArray($container->getValue()['streams'], 'streamData', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What {@see streamData()} returns, with the title of the file, or an empty one.
     *
     * @return Result<array{streams: list<array<string, mixed>>, title: string}>
     */
    public function container(string $path, bool $requireSuccessfulExit = false): Result
    {
        $command = $this->toolPaths->commandLine(ExternalTool::Ffprobe)
            ->with('-v', 'error', '-show_streams', '-show_format', '-print_format', 'json', $path);
        $execResult = $this->execCommand->run($command, timeoutSeconds: SettingsRegistry::TOOL_IDENTIFY_TIMEOUT_SECONDS);
        $output = $this->execCommand->output();
        $stdout = $this->execCommand->stdout();
        $this->execCommand->clearOutput();
        if ($requireSuccessfulExit && $execResult->isFailure()) {
            $this->resultHandler->log($execResult, __METHOD__);
            return Result::commandFailure('ffprobe could not verify the stream data of ' . LogText::path($path) . ': ' . $execResult->getMessage())->withCause($execResult);
        }
        if ($execResult->isFailure() && $output === '') {
            $this->resultHandler->log($execResult, __METHOD__);
            return Result::commandFailure('ffprobe produced no stream data for: ' . LogText::path($path))->withCause($execResult);
        }

        /** @var array{streams?: array<int, array<string, mixed>>, format?: array<string, mixed>}|null $decoded */
        $decoded = Json::decodeValue($stdout, $jsonError);
        if (!is_array($decoded) || !is_array($decoded['streams'] ?? null)) {
            return Result::invalidJsonFailure('ffprobe returned invalid stream data for: ' . LogText::path($path));
        }
        $tags = is_array($decoded['format']['tags'] ?? null) ? $decoded['format']['tags'] : [];

        return Result::successWithArray(
            ['streams' => array_values($decoded['streams']), 'title' => Cast::toString($tags['title'] ?? null)],
            'container',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }
}
