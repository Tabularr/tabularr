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
    /** The end of a read that goes on to the end of the file, in seconds after its start, which no file is as long as. */
    private const float PAST_EVERY_END = 10_000_000.0;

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
            return Result::commandFailure('ffprobe produced no output for: ' . LogText::path($path))->withCause($execResult);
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
            return Result::commandFailure('ffprobe could not read the chapters of: ' . LogText::path($path))->withCause($execResult);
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
     * The times of the keyframes of the first video stream in $path from `$from` to `$to`
     * seconds, ascending, and the length of one frame of that stream in seconds, or 0 when its
     * frame rate is not known. A keyframe is a packet flagged as one, which is where the split's
     * segment muxer can start a part. ffprobe reads the packets from the keyframe at or before
     * `$from`, through `-read_intervals`, and decodes none, so a window of half a minute reads in a
     * moment even in a long file. Decoding only the keyframes is not the same, because an HEVC
     * decoder told to skip every other frame also skips some packets flagged as keyframes, and a
     * part would then start on a keyframe farther from its cut.
     *
     * The times are counted from the video stream's own start time, as the split's stream copy
     * counts them when it compares a keyframe with a cut. A video stream that starts at 0.04
     * seconds has a keyframe ffprobe reads at 150.04 that the split starts a part on for a cut at
     * 150 and not for a cut at 150.04, so the keyframe is at 150 here.
     *
     * The start time and the frame rate come from a read of the stream alone, made first, because
     * the window is read in the file's own timestamps, which begin at that start time. A transport
     * stream recorded from a television tuner can start hours from zero, and a window read as if
     * its timestamps started at zero holds no keyframe of it.
     *
     * `video_start` is how far after the start of the whole file its video starts, in seconds, which
     * a browser counts its times from, so the timeline dialog's preview shows the frame at a time
     * counted from the video's start that much later in the browser's own times.
     *
     * @return Result<array{times: list<float>, frame: float, video_start: float}>
     */
    public function keyframeTimes(string $path, float $from, float $to): Result
    {
        $read = $this->videoPackets($path, $from, $to);
        if ($read->isFailure()) {
            return $read;
        }
        ['frame' => $frame, 'packets' => $packets, 'start' => $start, 'fileStart' => $fileStart] = $read->getValue();
        $times = [];
        foreach ($packets as [$time, $key]) {
            if ($key && $time >= max(0.0, $from) && $time <= $to) {
                $times[] = $time;
            }
        }
        sort($times);

        return Result::successWithArray(['times' => array_values(array_unique($times, SORT_REGULAR)), 'frame' => $frame, 'video_start' => round($start - $fileStart, 6)], 'keyframeTimes', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every packet of the first video stream in $path from the keyframe at or before `$from` to
     * `$to` seconds, in decoding order, each with its time and whether it is a keyframe, the
     * stream's start time, the start time of the whole file, and the length of one of the stream's
     * frames, as {@see keyframeTimes()} reads them. A time is counted from the stream's start, to the thousandth, and a packet with no
     * time is left out. An exact cut reads which frames need which from the order. `untimed` counts the
     * packets that name no time to show their frame at, as in an AVI and in parts of an MPEG program
     * stream, whose time here is that of their decoding, or none.
     *
     * With `$from` null the packets are read from the first one the file holds, with no seek, which
     * is the only read that lists the frames an MP4's edit list hides before its first picture, at
     * times below zero, because a seek to the start passes over them. `places` gives the byte
     * place and the size of each packet, in the same order, or null where FFprobe names none.
     *
     * `$withinSeconds` is for a caller that goes on without the answer: a read that takes longer ends, and its failure
     * is no warning.
     *
     * @return Result<array{start: float, fileStart: float, frame: float, packets: list<array{float, bool}>, places: list<array{int, int}|null>, untimed: int}>
     */
    public function videoPackets(string $path, ?float $from, float $to, ?int $withinSeconds = null): Result
    {
        $stream = $this->videoTiming($path, $withinSeconds);
        if ($stream->isFailure()) {
            return $stream;
        }
        ['start' => $start, 'fileStart' => $fileStart, 'frame' => $frame] = $stream->getValue();

        $command = $this->toolPaths->commandLine(ExternalTool::Ffprobe)
            ->with(
                '-v',
                'error',
                '-select_streams',
                'v:0',
                '-show_entries',
                'packet=pts_time,dts_time,flags,pos,size',
                '-read_intervals',
                ($from === null ? '' : sprintf('%.3F', $start + max(0.0, $from))) . sprintf('%%%.3F', $start + $to),
                '-print_format',
                'json',
                $path,
            );

        $execResult = $this->execCommand->run($command, timeoutSeconds: $withinSeconds ?? SettingsRegistry::TOOL_IDENTIFY_TIMEOUT_SECONDS);
        $stdout = $this->execCommand->stdout();
        $this->execCommand->clearOutput();
        if ($execResult->isFailure()) {
            $execResult = self::asExpected($execResult, $withinSeconds)->log($this->resultHandler, __METHOD__);
            return Result::commandFailure('ffprobe could not read the keyframes of: ' . LogText::path($path), $execResult->getLogLevel())->withCause($execResult);
        }

        /** @var array{packets?: array<int, array<string, mixed>>}|null $decoded */
        $decoded = Json::decodeValue($stdout, $jsonError);
        if (!is_array($decoded) || !is_array($decoded['packets'] ?? null)) {
            return Result::invalidJsonFailure('ffprobe returned invalid packet data for: ' . LogText::path($path));
        }
        $packets = [];
        $places = [];
        $untimed = 0;
        foreach ($decoded['packets'] as $packet) {
            if (!is_array($packet)) {
                continue;
            }
            $untimed += is_numeric($packet['pts_time'] ?? null) ? 0 : 1;
            $time = $packet['pts_time'] ?? $packet['dts_time'] ?? null;
            if (is_numeric($time)) {
                $packets[] = [round((float) $time - $start, 3), str_contains(Cast::toString($packet['flags'] ?? ''), 'K')];
                $places[] = is_numeric($packet['pos'] ?? null) && is_numeric($packet['size'] ?? null) ? [(int) $packet['pos'], (int) $packet['size']] : null;
            }
        }

        return Result::successWithArray(['start' => $start, 'fileStart' => $fileStart, 'frame' => $frame, 'packets' => $packets, 'places' => $places, 'untimed' => $untimed], 'videoPackets', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The packets of the first video track and of every audio track of $path from `$from` up to `$to`, in
     * the order the file stores them, each with its track's index, its time, and whether it is a keyframe. A
     * packet that names no time to be shown at is left out.
     * The times are the file's own, not counted from the start of the video. The read starts on the
     * video's keyframe at or before `$from` in a file with an index, and with `$to` null it goes on to the
     * end of the file. `video` is the index of the video track, or null for a file without one, and
     * `audio` those of the audio tracks, in order. A cover is no video track.
     *
     * @return Result<array{video: int|null, audio: list<int>, packets: list<array{int, float, bool}>}>
     */
    public function pictureAndSoundPackets(string $path, float $from, ?float $to = null): Result
    {
        $command = $this->toolPaths->commandLine(ExternalTool::Ffprobe)
            ->with('-v', 'error', '-show_entries', 'packet=stream_index,pts_time,flags:stream=index,codec_type:stream_disposition=attached_pic')
            // FFprobe reads an interval that names no end up to a place it takes from memory it never set, so
            // it stopped before the first packet of some files, as a lab guest measured. An end is always named.
            ->with('-read_intervals', sprintf('%.3F%%%.3F', $from, $to ?? $from + self::PAST_EVERY_END), '-print_format', 'json', $path);
        $execResult = $this->execCommand->run($command, timeoutSeconds: SettingsRegistry::TOOL_IDENTIFY_TIMEOUT_SECONDS);
        $stdout = $this->execCommand->stdout();
        $this->execCommand->clearOutput();
        if ($execResult->isFailure()) {
            $this->resultHandler->log($execResult, __METHOD__);
            return Result::commandFailure('ffprobe could not read the pictures and the sound of: ' . LogText::path($path))->withCause($execResult);
        }
        $decoded = Json::decodeValue($stdout, $jsonError);
        if (!is_array($decoded) || !is_array($decoded['streams'] ?? null)) {
            return Result::invalidJsonFailure('ffprobe returned invalid packet data for: ' . LogText::path($path));
        }
        $video = null;
        $audio = [];
        foreach ($decoded['streams'] as $stream) {
            $index = is_array($stream) ? Cast::toIntOrNull($stream['index'] ?? null) : null;
            if (!is_array($stream) || $index === null) {
                continue;
            }
            $isCover = is_array($stream['disposition'] ?? null) && Cast::toBool($stream['disposition']['attached_pic'] ?? false);
            if (($stream['codec_type'] ?? null) === 'video' && !$isCover) {
                $video ??= $index;
            } elseif (($stream['codec_type'] ?? null) === 'audio') {
                $audio[] = $index;
            }
        }
        $packets = [];
        foreach (is_array($decoded['packets'] ?? null) ? $decoded['packets'] : [] as $packet) {
            $index = is_array($packet) ? Cast::toIntOrNull($packet['stream_index'] ?? null) : null;
            $time = is_array($packet) ? $packet['pts_time'] ?? null : null;
            if ($index !== null && is_numeric($time) && ($index === $video || in_array($index, $audio, true))) {
                $packets[] = [$index, (float) $time, str_contains(Cast::toString($packet['flags'] ?? ''), 'K')];
            }
        }

        return Result::successWithArray(['video' => $video, 'audio' => $audio, 'packets' => $packets], 'pictureAndSoundPackets', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether $path hides the first frames of its first video stream, as an MP4 cut by a stream copy
     * at no keyframe does with an edit list: the file holds the frames from the keyframe before its
     * first picture, which a player decodes and does not show. FFprobe gives those packets times
     * before the stream's own start, so the first packet alone tells. `$withinSeconds` is as in {@see videoPackets()}.
     *
     * @return Result<bool>
     */
    public function hidesFirstFrames(string $path, ?int $withinSeconds = null): Result
    {
        $command = $this->toolPaths->commandLine(ExternalTool::Ffprobe)
            ->with('-v', 'error', '-select_streams', 'v:0', '-read_intervals', '%+#1', '-show_entries', 'packet=pts_time:stream=start_time', '-print_format', 'json', $path);
        $execResult = $this->execCommand->run($command, timeoutSeconds: $withinSeconds ?? SettingsRegistry::TOOL_IDENTIFY_TIMEOUT_SECONDS);
        $stdout = $this->execCommand->stdout();
        $this->execCommand->clearOutput();
        if ($execResult->isFailure()) {
            $execResult = self::asExpected($execResult, $withinSeconds)->log($this->resultHandler, __METHOD__);
            return Result::commandFailure('ffprobe could not read the first packet of: ' . LogText::path($path), $execResult->getLogLevel())->withCause($execResult);
        }
        /** @var array{streams?: array<int, array<string, mixed>>, packets?: array<int, array<string, mixed>>}|null $decoded */
        $decoded = Json::decodeValue($stdout, $jsonError);
        $first = is_array($decoded) ? $decoded['packets'][0]['pts_time'] ?? null : null;
        $start = is_array($decoded) ? $decoded['streams'][0]['start_time'] ?? null : null;

        return Result::successWithBool(is_numeric($first) && is_numeric($start) && (float) $first < (float) $start - 0.0005, 'hidesFirstFrames', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The first video stream of $path as ffprobe reports it, with its side data, the side data of
     * its first frame, the start and the end time of the whole file, how many streams it holds, and FFmpeg's name
     * of its container, which an exact cut reads to re-encode as the stream is set, to seek the other tracks, and to tell what
     * the byte places of the packets say of a part's size.
     *
     * @return Result<array{stream: array<string, mixed>, sideData: array<string, array<string, mixed>>, formatStart: float, formatEnd: float|null, streamCount: int, format: string}>
     */
    public function videoFacts(string $path): Result
    {
        $command = $this->toolPaths->commandLine(ExternalTool::Ffprobe)
            ->with('-v', 'error', '-select_streams', 'v:0', '-read_intervals', '%+#1', '-show_streams', '-show_format', '-show_frames', '-print_format', 'json', $path);
        $execResult = $this->execCommand->run($command, timeoutSeconds: SettingsRegistry::TOOL_IDENTIFY_TIMEOUT_SECONDS);
        $stdout = $this->execCommand->stdout();
        $this->execCommand->clearOutput();
        if ($execResult->isFailure()) {
            $this->resultHandler->log($execResult, __METHOD__);
            return Result::commandFailure('ffprobe could not read the video stream of: ' . LogText::path($path))->withCause($execResult);
        }
        $decoded = Json::decodeValue($stdout, $jsonError);
        $decoded = is_array($decoded) ? $decoded : [];
        $streams = is_array($decoded['streams'] ?? null) ? $decoded['streams'] : [];
        $frames = is_array($decoded['frames'] ?? null) ? $decoded['frames'] : [];
        $stream = is_array($streams[0] ?? null) ? Cast::toStringKeyedArray($streams[0]) : null;
        if ($stream === null) {
            return Result::invalidJsonFailure('ffprobe found no video stream in: ' . LogText::path($path));
        }
        $sideData = [];
        $frame = is_array($frames[0] ?? null) ? $frames[0] : [];
        foreach ([...(is_array($stream['side_data_list'] ?? null) ? $stream['side_data_list'] : []), ...(is_array($frame['side_data_list'] ?? null) ? $frame['side_data_list'] : [])] as $item) {
            if (is_array($item) && is_string($item['side_data_type'] ?? null)) {
                $sideData[$item['side_data_type']] ??= Cast::toStringKeyedArray($item);
            }
        }
        $format = is_array($decoded['format'] ?? null) ? $decoded['format'] : [];
        $formatStart = is_numeric($format['start_time'] ?? null) ? (float) $format['start_time'] : 0.0;

        return Result::successWithArray([
            'stream' => $stream,
            'sideData' => $sideData,
            'formatStart' => $formatStart,
            'formatEnd' => is_numeric($format['duration'] ?? null) ? $formatStart + (float) $format['duration'] : null,
            'streamCount' => Cast::toInt($format['nb_streams'] ?? 0),
            'format' => Cast::toString($format['format_name'] ?? ''),
        ], 'videoFacts', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The start time of the first video stream in $path, in its own timestamps, the start time of
     * the whole file, and the length of one of the stream's frames from its frame rate, or 0 when
     * the rate is not known. A stream with no start time starts with the file, a file with none starts
     * with its video, and where neither has one both start at 0.
     *
     * A cut counts from the start of the video. FFmpeg's filters, a player, and a subtitle file count
     * from the start of the whole file, which a sound that starts first makes earlier, and
     * {@see chapterStarts()} gives the file's own timestamps, which can start hours from zero.
     * `$withinSeconds` is as in {@see videoPackets()}.
     *
     * @return Result<array{start: float, fileStart: float, frame: float}>
     */
    public function videoTiming(string $path, ?int $withinSeconds = null): Result
    {
        $command = $this->toolPaths->commandLine(ExternalTool::Ffprobe)
            ->with('-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=r_frame_rate,start_time:format=start_time', '-print_format', 'json', $path);

        $execResult = $this->execCommand->run($command, timeoutSeconds: $withinSeconds ?? SettingsRegistry::TOOL_IDENTIFY_TIMEOUT_SECONDS);
        $stdout = $this->execCommand->stdout();
        $this->execCommand->clearOutput();
        if ($execResult->isFailure()) {
            $execResult = self::asExpected($execResult, $withinSeconds)->log($this->resultHandler, __METHOD__);
            return Result::commandFailure('ffprobe could not read the video stream of: ' . LogText::path($path), $execResult->getLogLevel())->withCause($execResult);
        }

        /** @var array{streams?: array<int, array<string, mixed>>, format?: array<string, mixed>}|null $decoded */
        $decoded = Json::decodeValue($stdout, $jsonError);
        $stream = is_array($decoded) && is_array($decoded['streams'][0] ?? null) ? $decoded['streams'][0] : null;
        if ($stream === null) {
            return Result::invalidJsonFailure('ffprobe found no video stream in: ' . LogText::path($path));
        }
        $rate = Cast::toString($stream['r_frame_rate'] ?? '');
        $frame = 0.0;
        if (preg_match('~^(\d+)/(\d+)$~', $rate, $parts) === 1 && (int) $parts[1] > 0) {
            $frame = round((int) $parts[2] / (int) $parts[1], 6);
        }
        $format = is_array($decoded['format'] ?? null) ? $decoded['format'] : [];
        $ofVideo = is_numeric($stream['start_time'] ?? null) ? (float) $stream['start_time'] : null;
        $ofFile = is_numeric($format['start_time'] ?? null) ? (float) $format['start_time'] : null;
        $start = $ofVideo ?? $ofFile ?? 0.0;
        $fileStart = $ofFile ?? $start;

        return Result::successWithArray(['start' => $start, 'fileStart' => $fileStart, 'frame' => $frame], 'videoTiming', LogLevel::Debug);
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
            return Result::commandFailure('ffprobe (json) produced no output for: ' . LogText::path($path))->withCause($execResult);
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
            return Result::commandFailure('ffprobe could not read the subtitle streams of: ' . LogText::path($path))->withCause($execResult);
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
     * What {@see streamData()} returns, with the title of the file, or an empty one, and every tag of
     * the file itself.
     *
     * @return Result<array{streams: list<array<string, mixed>>, title: string, tags: array<array-key, mixed>}>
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
            ['streams' => array_values($decoded['streams']), 'title' => Cast::toString($tags['title'] ?? null), 'tags' => $tags],
            'container',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The failure of a read that was given `$withinSeconds`, whose caller goes on without it, for the log alone.
     *
     * @param Result<mixed> $read
     * @return Result<mixed>
     */
    private static function asExpected(Result $read, ?int $withinSeconds): Result
    {
        return $withinSeconds === null ? $read : $read->withLogLevel(LogLevel::Debug);
    }
}
