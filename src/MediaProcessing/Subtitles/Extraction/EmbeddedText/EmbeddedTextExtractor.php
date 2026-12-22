<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\Config\SettingsRegistry;
use App\Core\Files\FileExtension;
use App\Core\Files\FolderListing;
use App\Core\Files\PageReadEnd;
use App\Core\Files\PageReads;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\MkvMergeIdentifyProblem;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\FfmpegStreamMap;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedSubtitleReader;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetimer;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\Streaming\SourceFacts;
use App\Streaming\SourceProbe;

/**
 * Extracts every subtitle track of one video in one read of the file.
 *
 * It follows the tool choice of {@see \App\MediaProcessing\Subtitles\SubtitlesWorkflow}, so a
 * preview reads the bytes a task would process: what mkvextract writes for an `.mkv`, which
 * {@see EmbeddedSubtitleReader} reads by the MKV's index where it holds every block, with ffmpeg for
 * the WebVTT codec mkvextract refuses, and ffmpeg for every other container. PGS tracks are
 * read for their timing, and the stream is kept for the player when it is small enough.
 * Codecs with neither text nor readable timing are listed without a file.
 *
 * Every time in what it writes is one of the clock the player shows the video on, which counts
 * from 0. For nearly every MKV those are the times the file holds, which mkvextract writes, and
 * which ffmpeg writes with `-copyts`. The clock of an MKV cut out of a longer recording starts far
 * from 0, as {@see SourceFacts} tells, so {@see SubtitleRetimer} takes that start off what
 * mkvextract wrote, and ffmpeg takes it off with `-start_at_zero`.
 *
 * {@see extractTrack()} writes one track by the same choices, on that clock or on the file's own, so
 * what a person edits in the Edit step and what a task reads to write the edit are the same text.
 *
 * It is non-final so a test of {@see EmbeddedTextExtractionRunner} can replace the tools.
 */
class EmbeddedTextExtractor
{
    /** The WebVTT codec id ffmpeg writes into Matroska, which mkvextract refuses to extract. */
    private const string FFMPEG_WEBVTT_CODEC = 'D_WEBVTT/SUBTITLES';

    /** ffprobe codec names outside Matroska, with the extension and ffmpeg codec each is written as. */
    private const array FFMPEG_TEXT_CODECS = [
        'subrip'   => ['srt', 'srt'],
        'srt'      => ['srt', 'srt'],
        'text'     => ['srt', 'srt'],
        'mov_text' => ['srt', 'srt'],
        'ass'      => ['ass', 'copy'],
        'ssa'      => ['ass', 'copy'],
        'webvtt'   => ['vtt', 'copy'],
    ];

    private const string FFMPEG_PGS_CODEC = 'hdmv_pgs_subtitle';

    /** @param int $maxImageBytes A seam for tests. Production takes the registry value. */
    public function __construct(
        private readonly CommandRunner    $runner,
        private readonly FfprobeClient    $ffprobe,
        private readonly PgsTimingReader  $pgsTimingReader,
        private readonly ToolPathResolver $toolPaths,
        private readonly ResultHandler    $resultHandler,
        private readonly LoggerInterface  $logger,
        private readonly SourceProbe      $sourceProbe,
        private readonly SubtitleRetimer  $retimer,
        private readonly PageReads        $pageReads,
        private readonly EmbeddedSubtitleReader $reader,
        private readonly int              $maxImageBytes = SettingsRegistry::EMBEDDED_TEXT_CACHE_MAX_IMAGE_TRACK_BYTES,
        private readonly int              $maxBytes = SettingsRegistry::EMBEDDED_TEXT_EXTRACTION_MAX_BYTES,
    ) {}

    /**
     * Writes each track into `$outputDirectory` and returns them in stream order. A copy in the
     * trash is read as the container its name had.
     *
     * @return Result<list<EmbeddedTextTrack>>
     */
    public function extract(string $videoPath, string $outputDirectory): Result
    {
        $isMatroska = strtolower(FileExtension::of($videoPath)) === 'mkv';
        $shift = $isMatroska ? $this->sourceProbe->read($videoPath)->shift() : 0.0;
        $planned = $isMatroska ? $this->planMatroska($videoPath, $shift) : $this->planOther($videoPath);
        if ($planned->isFailure()) {
            return self::failed($planned->getMessage(), $planned)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var list<array{track: EmbeddedTextTrack, tool: string, codec: string, index: int}> $plan */
        $plan = $planned->getValue();
        $this->logger->debug('Extracting ' . CountFormatter::withNoun(count($plan), 'subtitle track', 'subtitle tracks') . ' from ' . LogText::path($videoPath), LogCategory::forClass(self::class));

        $ran = $isMatroska ? $this->runMatroska($videoPath, $outputDirectory, $plan, $shift) : $this->runFfmpeg($videoPath, $outputDirectory, $plan, [], 'it is not a Matroska file');
        if ($ran->isFailure()) {
            return self::failed($ran->getMessage(), $ran)->withCategory(LogCategory::forClass(self::class));
        }

        $tracks = [];
        foreach ($plan as $step) {
            $track = $this->finish($step['track'], $outputDirectory);
            if ($track === null) {
                return Result::commandFailure('Subtitle track ' . $step['track']->streamOrder . ' produced no readable output.')
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $tracks[] = $track;
        }

        return Result::successWithArray($tracks, CountFormatter::withNoun(count($tracks), 'subtitle track', 'subtitle tracks') . ' extracted.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes one text track of an MKV into `$outputDirectory`, the track named by its place among the
     * video's subtitle tracks, counted from 0, and returns the path it wrote. With `$onFileClock` the
     * times are the ones the file holds.
     *
     * @return Result<string>
     */
    public function extractTrack(string $videoPath, int $ordinal, string $outputDirectory, bool $onFileClock = false): Result
    {
        $shift = $this->sourceProbe->read($videoPath)->shift();
        $planned = $this->planMatroska($videoPath, $shift);
        if ($planned->isFailure()) {
            return self::failed($planned->getMessage(), $planned)->withCategory(LogCategory::forClass(self::class));
        }
        $step = $planned->getValue()[$ordinal] ?? null;
        if ($step === null || $step['track']->kind !== EmbeddedTextTrackKind::Text) {
            return Result::commandFailure('Subtitle track ' . ($ordinal + 1) . ' of the video holds no text.')->withCategory(LogCategory::forClass(self::class));
        }
        $ran = $this->runMatroska($videoPath, $outputDirectory, [$step], $onFileClock ? 0.0 : $shift);
        if ($ran->isFailure()) {
            return self::failed($ran->getMessage(), $ran)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString($outputDirectory . DIRECTORY_SEPARATOR . $step['track']->fileName)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A failure that says which tool is not installed, or that a task moved the video, when that is
     * why the one it comes from, or one of its causes, failed, so the caller can tell it from a video
     * no tool can read.
     *
     * @param Result<mixed> $from
     * @return Result<never>
     */
    private static function failed(string $message, Result $from): Result
    {
        for ($cause = $from; $cause !== null; $cause = $cause->getCause()) {
            $reason = $cause->getFailureReason();
            if ($reason instanceof ExternalTool || $reason instanceof PageReadEnd) {
                return Result::commandFailure($message)->withFailureReason($reason)->withCause($from);
            }
        }

        return Result::commandFailure($message)->withCause($from);
    }

    /**
     * Lists the subtitle tracks of an `.mkv` from `mkvmerge -J`.
     *
     * The UID is read as a string, because a Matroska UID is an unsigned 64-bit number that
     * a PHP integer cannot hold.
     *
     * @return Result<list<array{track: EmbeddedTextTrack, tool: string, codec: string, index: int}>>
     */
    private function planMatroska(string $videoPath, float $shift = 0.0): Result
    {
        $command = $this->toolPaths->commandLine(ExternalTool::MkvMerge)->with('-J', $videoPath);
        $identified = $this->runner->run($command, logDebug: false, timeoutSeconds: SettingsRegistry::TOOL_IDENTIFY_TIMEOUT_SECONDS)->log($this->resultHandler, __METHOD__);
        $data = Json::decodeValue($this->runner->output(), $jsonError, true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($data) || !is_array($data['tracks'] ?? null)) {
            return self::failed('mkvmerge could not identify ' . LogText::path($videoPath) . ': ' . MkvMergeIdentifyProblem::fromOutput($this->runner->output(), 'its output has no track list.'), $identified);
        }

        $plan = [];
        foreach ($data['tracks'] as $row) {
            if (!is_array($row) || ($row['type'] ?? null) !== 'subtitles' || !is_int($row['id'] ?? null)) {
                continue;
            }
            $properties = is_array($row['properties'] ?? null) ? $row['properties'] : [];
            $codec = Cast::toString($properties['codec_id'] ?? '');
            $uid = $properties['uid'] ?? null;
            $uniqueId = is_int($uid) || is_string($uid) ? (string) $uid : null;

            $extension = SubtitleFormat::resolveExtension($codec);
            $tool = match (true) {
                strtoupper($codec) === self::FFMPEG_WEBVTT_CODEC => 'ffmpeg',
                SubtitleFormat::fromExtension($extension)->canCacheText() => 'mkvextract',
                $extension === 'sup' => $shift === 0.0 ? 'mkvextract' : 'ffmpeg',
                default => '',
            };

            $plan[] = ['track' => $this->plannedTrack($row['id'], $uniqueId, $codec, $tool === '' ? '' : $extension), 'tool' => $tool, 'codec' => 'copy', 'index' => $row['id']];
        }

        return Result::successWithArray($plan, 'Planned', LogLevel::Debug);
    }

    /**
     * Lists the subtitle streams of any other container from ffprobe, under MediaInfo's stream
     * order, which counts no cover picture.
     *
     * @return Result<list<array{track: EmbeddedTextTrack, tool: string, codec: string, index: int}>>
     */
    private function planOther(string $videoPath): Result
    {
        $streams = $this->ffprobe->streamData($videoPath)->log($this->resultHandler, __METHOD__);
        if ($streams->isFailure()) {
            return self::failed('ffprobe could not read ' . LogText::path($videoPath), $streams);
        }

        $plan = [];
        $orders = FfmpegStreamMap::ordersByIndex(array_values(array_filter($streams->getValue(), is_array(...))));
        foreach ($streams->getValue() as $stream) {
            if (!is_array($stream) || ($stream['codec_type'] ?? null) !== 'subtitle' || !is_int($stream['index'] ?? null)) {
                continue;
            }
            $codec = strtolower(Cast::toString($stream['codec_name'] ?? ''));
            [$extension, $ffmpegCodec] = self::FFMPEG_TEXT_CODECS[$codec]
                ?? ($codec === self::FFMPEG_PGS_CODEC ? ['sup', 'copy'] : ['', '']);

            $plan[] = [
                'track' => $this->plannedTrack($orders[$stream['index']] ?? $stream['index'], null, $codec, $extension),
                'tool'  => $extension === '' ? '' : 'ffmpeg',
                'codec' => $ffmpegCodec,
                'index' => $stream['index'],
            ];
        }

        return Result::successWithArray($plan, 'Planned', LogLevel::Debug);
    }

    /** A track before extraction. Its file is the one the tool writes, and '' means the track is skipped. */
    private function plannedTrack(int $streamOrder, ?string $uniqueId, string $codec, string $extension): EmbeddedTextTrack
    {
        return match (true) {
            $extension === '' => new EmbeddedTextTrack($streamOrder, $uniqueId, $codec, EmbeddedTextTrackKind::Unsupported),
            $extension === 'sup' => new EmbeddedTextTrack($streamOrder, $uniqueId, $codec, EmbeddedTextTrackKind::Timing, 't' . $streamOrder . '.sup', 'sup'),
            default => new EmbeddedTextTrack($streamOrder, $uniqueId, $codec, EmbeddedTextTrackKind::Text, 't' . $streamOrder . '.' . $extension, $extension),
        };
    }

    /**
     * @param list<array{track: EmbeddedTextTrack, tool: string, codec: string, index: int}> $plan
     * @param float $shift The seconds to take off every time.
     * @return Result<null>
     */
    private function runMatroska(string $videoPath, string $outputDirectory, array $plan, float $shift): Result
    {
        $mkvextract = array_values(array_filter($plan, static fn(array $step): bool => $step['tool'] === 'mkvextract'));
        if ($mkvextract !== []) {
            $files = [];
            foreach ($mkvextract as $step) {
                $files[$step['track']->streamOrder] = $outputDirectory . DIRECTORY_SEPARATOR . $step['track']->fileName;
            }

            $result = $this->reader->extractMatroskaTracks(
                $videoPath,
                $files,
                fn(CommandLine $command): Result => $this->runInto($videoPath, $outputDirectory, $command),
                $this->maxBytes,
            );
            if ($result->isFailure()) {
                $result->log($this->resultHandler, __METHOD__);

                return self::failed('mkvextract failed: ' . $result->getMessage(), $result);
            }
            $retimed = $this->takeStartOff($outputDirectory, array_map(static fn(array $step): EmbeddedTextTrack => $step['track'], $mkvextract), $shift);
            if ($retimed->isFailure()) {
                return $retimed;
            }
        }

        $ffmpeg = array_values(array_filter($plan, static fn(array $step): bool => $step['tool'] === 'ffmpeg'));

        return $ffmpeg === [] ? Result::success() : $this->runFfmpeg(
            $videoPath,
            $outputDirectory,
            $ffmpeg,
            $shift === 0.0 ? ['-copyts'] : ['-copyts', '-start_at_zero'],
            'mkvextract does not write the WebVTT codec ffmpeg puts in an MKV, nor a PGS track on a clock that starts far from 0',
        );
    }

    /**
     * Takes `$shift` seconds off the times mkvextract wrote. A track with no cue timing stays as it is.
     *
     * @param list<EmbeddedTextTrack> $tracks
     * @return Result<null>
     */
    private function takeStartOff(string $outputDirectory, array $tracks, float $shift): Result
    {
        if ($shift === 0.0) {
            return Result::success();
        }
        foreach ($tracks as $track) {
            $path = $outputDirectory . DIRECTORY_SEPARATOR . $track->fileName;
            $text = is_file($path) ? @file_get_contents($path) : false;
            $retimed = $text === false ? null : $this->retimer->retime($text, $track->format, SubtitleSyncChange::window((int) round($shift * 1000), null));
            if ($retimed?->isParsingFailure() === true) {
                continue;
            }
            if ($retimed === null || $retimed->isFailure() || @file_put_contents($path, $retimed->getValue()->text) === false) {
                return Result::commandFailure('Subtitle track ' . $track->streamOrder . ' could not be put on the clock the video plays on.')
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success();
    }

    /**
     * Runs a tool that writes into `$outputDirectory`, and stops it once what it wrote is past
     * {@see SettingsRegistry::EMBEDDED_TEXT_EXTRACTION_MAX_BYTES}. A track stored compressed can
     * be a thousand times larger than the video it comes from. It stops for a task that moves the
     * video on Windows too, which {@see PageReadEnd::FileMoves} says.
     *
     * @return Result<null>
     */
    private function runInto(string $videoPath, string $outputDirectory, CommandLine $command): Result
    {
        $wroteTooMuch = false;
        $moved = false;
        $result = $this->pageReads->during($videoPath, function (\Closure $moves) use ($command, $outputDirectory, &$wroteTooMuch, &$moved): Result {
            return $this->runner->runWatched(
                $command,
                SettingsRegistry::EMBEDDED_TEXT_EXTRACTION_TIMEOUT_SECONDS,
                static function (string $stdout, string $stderr): void {},
                function () use ($outputDirectory, $moves, &$wroteTooMuch, &$moved): bool {
                    return ($moved = $moves()) || ($wroteTooMuch = $this->bytesIn($outputDirectory) > $this->maxBytes);
                },
            );
        });
        if ($moved) {
            return Result::fileSystemFailure('a task moved the video while its subtitles were read.', LogLevel::Notice)->withFailureReason(PageReadEnd::FileMoves)
                ->withCategory(LogCategory::forClass(self::class));
        }

        if ($wroteTooMuch || $result->isFailureOrNoOp()) {
            return $wroteTooMuch
                ? Result::commandFailure('it wrote more than ' . (new ByteFormatter())->format($this->maxBytes) . ', so it was stopped.')
                    ->withCategory(LogCategory::forClass(self::class))->withCause($result)
                : $result;
        }

        return $result;
    }

    private function bytesIn(string $directory): int
    {
        $bytes = 0;
        foreach (@FolderListing::scan($directory) ?: [] as $name) {
            $path = $directory . DIRECTORY_SEPARATOR . $name;
            clearstatcache(true, $path);
            $bytes += is_file($path) ? (int) @filesize($path) : 0;
        }

        return $bytes;
    }

    /**
     * Writes every planned ffmpeg track in one ffmpeg run, one output per track.
     *
     * @param list<array{track: EmbeddedTextTrack, tool: string, codec: string, index: int}> $plan
     * @param list<string> $clock The options that say which clock the times are on.
     * @param string $because Why ffmpeg reads these tracks, a clause that follows "because".
     * @return Result<null>
     */
    private function runFfmpeg(string $videoPath, string $outputDirectory, array $plan, array $clock, string $because): Result
    {
        $steps = array_values(array_filter($plan, static fn(array $step): bool => $step['tool'] === 'ffmpeg'));
        if ($steps === []) {
            return Result::success();
        }

        $outputs = [];
        foreach ($steps as $step) {
            $outputs[] = ['map' => '0:' . $step['index'], 'codec' => $step['codec'], 'file' => $outputDirectory . DIRECTORY_SEPARATOR . $step['track']->fileName];
        }

        $result = $this->reader->extractWithFfmpeg(
            $videoPath,
            ['-nostdin', '-v', 'error', '-y', ...$clock],
            $outputs,
            $because,
            fn(CommandLine $command): Result => $this->runInto($videoPath, $outputDirectory, $command),
        );
        if ($result->isFailure()) {
            $result->log($this->resultHandler, __METHOD__);

            return self::failed('ffmpeg failed: ' . $result->getMessage(), $result);
        }

        return Result::success();
    }

    /**
     * The track as the manifest lists it: a text file as written, or a PGS stream with its
     * timing beside it. A stream over {@see SettingsRegistry::EMBEDDED_TEXT_CACHE_MAX_IMAGE_TRACK_BYTES}
     * keeps its timing alone. A PGS stream whose timing cannot be read is listed as
     * unsupported, so it does not cost the other tracks. Returns null when a file the tool
     * should have written is missing.
     */
    private function finish(EmbeddedTextTrack $track, string $outputDirectory): ?EmbeddedTextTrack
    {
        if ($track->kind === EmbeddedTextTrackKind::Unsupported) {
            return $track;
        }

        $path = $outputDirectory . DIRECTORY_SEPARATOR . $track->fileName;
        if (!is_file($path)) {
            return null;
        }
        if ($track->kind === EmbeddedTextTrackKind::Text) {
            return $track;
        }

        $timing = $this->pgsTimingReader->read($path)->log($this->resultHandler, __METHOD__);
        $timingFile = 't' . $track->streamOrder . '.timing.json';
        $encoded = $timing->isFailure() ? null : Json::encodeValue($timing->getValue());
        if ($timing->isSuccess() && $encoded === null) {
            Result::invalidJsonFailure('Could not encode embedded subtitle timing for storage.')->log($this->resultHandler, __METHOD__);
        }
        if ($encoded === null
            || @file_put_contents($outputDirectory . DIRECTORY_SEPARATOR . $timingFile, $encoded) === false
        ) {
            @unlink($path);

            return new EmbeddedTextTrack($track->streamOrder, $track->uniqueId, $track->codec, EmbeddedTextTrackKind::Unsupported);
        }

        $imageFile = $track->fileName;
        $imageBytes = @filesize($path);
        if ($imageBytes === false || $imageBytes > $this->maxImageBytes) {
            @unlink($path);
            $imageFile = '';
        }

        return new EmbeddedTextTrack($track->streamOrder, $track->uniqueId, $track->codec, EmbeddedTextTrackKind::Timing, $timingFile, 'sup', $imageFile);
    }
}
