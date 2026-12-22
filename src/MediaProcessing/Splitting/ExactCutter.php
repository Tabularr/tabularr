<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Files\FileExtension;
use App\Core\Files\FileTransfer;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\UnreadInput;
use App\Core\Utils\Cast;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;

/**
 * Cuts a video exactly at its cuts: the video of each part is the frames between its cuts, and
 * only the few frames around each cut that a copy cannot start or end on are re-encoded.
 *
 * {@see plan()} reads the packets near each cut and works out each {@see ExactCutPoint}.
 * {@see writeVideo()} writes the video of one part as pieces in MPEG transport streams, which keep
 * the parameter sets of each piece in its own frames: the re-encoded frames from the part's cut to
 * the next keyframe, the copied frames from that keyframe, and the re-encoded frames at the end of
 * the part that need a frame past its end. The first part of an MP4 whose edit list hides the frames
 * before its first picture starts with re-encoded frames too, where that picture is no keyframe,
 * because a copy would need the hidden keyframe before it. {@see partCommand()} joins the pieces to
 * the part's other tracks, which are copied from the source between the two cuts.
 *
 * Every piece is written {@see OFFSET} seconds later than the source has it, so no time in a
 * transport stream is below zero, and each re-encoded piece takes its times from the copied piece
 * beside it, so the frames run on without a gap or an overlap. Measured on H.264 and H.265 in MKV
 * and MP4 with FFmpeg 7.1.6 (the private verify/exact-cuts-measured-then-built-2026-12-22): each
 * part starts on the frame at its cut and ends on the frame before the next, decodes with no error,
 * and keeps the sound within a thousandth of a second of the picture on both sides of each join.
 */
class ExactCutter
{
    /** How much later than in the source each piece is written, in seconds. */
    public const float OFFSET = 10.0;

    /** How far on each side of a cut its packets are read, in seconds. */
    public const float REACH_SECONDS = SplitCutFinder::KEYFRAME_REACH_SECONDS;

    /** @var array<string, string|null> Whether the FFmpeg each command names can cut exactly, or why not, by its command. */
    private array $support = [];

    public function __construct(
        private readonly FfprobeClient $ffprobe,
        private readonly CommandRunner $runner,
        private readonly ToolPathResolver $toolPaths,
        private readonly ResultHandler $resultHandler,
        private readonly FileTransfer $fileTransfer,
    ) {}

    /**
     * The exact cuts of the file at `$cuts`, in seconds from the start of its video, or why the file
     * keeps the cuts a stream copy makes, as {@see ExactCutPlan::$refusal} says. A failure is a file
     * that could not be read.
     *
     * @param list<float> $cuts
     * @return Result<ExactCutPlan>
     */
    public function plan(string $path, array $cuts): Result
    {
        $facts = $this->ffprobe->videoFacts($path)->log($this->resultHandler, __METHOD__);
        if ($facts->isFailure()) {
            return $facts;
        }
        ['stream' => $stream, 'sideData' => $sideData, 'formatStart' => $formatStart, 'streamCount' => $streamCount] = $facts->getValue();
        $refusal = ExactCutEncoder::refusal($stream, $sideData) ?? $this->unsupported(Cast::toString($stream['codec_name'] ?? ''), ExactCutEncoder::dolbyVisionProfile($sideData) !== null);
        if ($refusal !== null) {
            return Result::successWithObject(ExactCutPlan::refused($refusal), '', LogLevel::Debug);
        }
        $opened = $this->opening($path);
        if ($opened->isFailure()) {
            return $opened;
        }
        ['opening' => $opening, 'refusal' => $refusal] = $opened->getValue();
        if ($refusal !== null) {
            return Result::successWithObject(ExactCutPlan::refused($refusal), '', LogLevel::Debug);
        }
        $points = [];
        $places = [];
        $start = 0.0;
        foreach ($cuts as $cut) {
            $read = $this->ffprobe->videoPackets($path, $cut - self::REACH_SECONDS, $cut + self::REACH_SECONDS)->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                return $read;
            }
            $start = $read->getValue()['start'];
            $packets = $read->getValue()['packets'];
            // Packets that stop well short of the window's end are the end of the file.
            $last = $packets === [] ? $cut : max(array_map(static fn(array $packet): float => $packet[0], $packets));
            $point = ExactCutPoint::at($cut, $packets, $last < $cut + self::REACH_SECONDS - 1.0);
            if ($point === null) {
                return Result::successWithObject(ExactCutPlan::refused(ExactCutPoint::why($cut, $packets, (int) self::REACH_SECONDS, DurationFormatter::cutTenths($cut))), '', LogLevel::Debug);
            }
            $points[] = $point;
            $place = ExactCutPoint::placeOf($point->frame, $packets, $read->getValue()['places'], $streamCount);
            $places = $places === null || $place === null ? null : [...$places, $place];
        }

        return Result::successWithObject(new ExactCutPlan($stream, $sideData, $start, $formatStart, $points, null, $opening, $places), '', LogLevel::Debug);
    }

    /**
     * Where the first part starts when the file's edit list hides the frames before its first picture
     * and that picture is no keyframe, so the frames from it to the next keyframe are re-encoded. A
     * file that hides nothing, or whose first picture is a keyframe, needs none. A file with no
     * keyframe within reach of its first picture keeps the cuts a stream copy makes, as `refusal` says.
     *
     * @return Result<array{opening: ?ExactCutPoint, refusal: ?string}>
     */
    private function opening(string $path): Result
    {
        $hides = $this->ffprobe->hidesFirstFrames($path)->log($this->resultHandler, __METHOD__);
        if ($hides->isFailure()) {
            return $hides;
        }
        if (!$hides->getValue()) {
            return Result::successWithArray(['opening' => null, 'refusal' => null], '', LogLevel::Debug);
        }
        $read = $this->ffprobe->videoPackets($path, null, self::REACH_SECONDS)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        $point = ExactCutPoint::at(0.0, $read->getValue()['packets']);

        return Result::successWithArray([
            'opening' => $point === null || $point->headFrames === 0 ? null : $point,
            'refusal' => $point === null ? sprintf('because no keyframe lies within the first %d seconds of the file', (int) self::REACH_SECONDS) : null,
        ], '', LogLevel::Debug);
    }

    /**
     * Why the file at `$path` keeps the cuts a stream copy makes with Exact Cuts on, as the end of a
     * sentence, or null when it is cut exactly or its video could not be read, which the log says.
     */
    public function refusal(string $path): ?string
    {
        $facts = $this->ffprobe->videoFacts($path)->log($this->resultHandler, __METHOD__);
        if ($facts->isFailure()) {
            return null;
        }
        ['stream' => $stream, 'sideData' => $sideData] = $facts->getValue();

        return ExactCutEncoder::refusal($stream, $sideData) ?? $this->unsupported(Cast::toString($stream['codec_name'] ?? ''), ExactCutEncoder::dolbyVisionProfile($sideData) !== null);
    }

    /**
     * Writes the video of the part between cut `$from` and cut `$to` of the plan, where null is the
     * start or the end of the file, as pieces named beside the waiting name `$beside`, and the list of
     * the pieces in order, which {@see partCommand()} reads. Each name written is given to `$written`
     * before FFmpeg writes it, so a stopped run cleans it up.
     *
     * @param callable(string): void $written
     * @return Result<array{list: string, pieces: list<string>}>
     */
    public function writeVideo(string $source, ExactCutPlan $plan, ?int $from, ?int $to, string $beside, callable $written): Result
    {
        $start = $from === null ? $plan->opening : $plan->points[$from];
        $end = $to === null ? null : $plan->points[$to];
        $copyFrom = $start?->nextKeyframe;
        $copyTo = $end?->tailFrom;
        $toTheEnd = $start !== null && $start->toTheEnd;
        if (!$toTheEnd && $copyFrom !== null && $copyTo !== null && $copyFrom >= $copyTo - ExactCutPoint::SAME_FRAME) {
            return Result::logicFailure('The part is shorter than the stretch between its keyframes, so no frame of it is copied');
        }
        $pieces = [];
        $copy = null;
        $shift = 0.0;
        // A part that starts after the file's last keyframe is re-encoded to the end, and nothing of
        // it is copied.
        if (!$toTheEnd) {
            $copy = TempDirectoryNames::besideWaiting($beside, '-copy.ts');
            $written($copy);
            $copied = $this->run($this->copyCommand($source, $plan, $copyFrom, $copyTo, $copy), 'Could not copy the video between the cuts');
            if ($copied->isFailure()) {
                return $copied;
            }
            // FFmpeg's copy can read a file's times a little apart from ffprobe's, so each re-encoded
            // piece takes its times from the copied piece beside it. The copy of the first part starts
            // on the file's first packet, whose time is the file's own.
            $expected = ($copyFrom === null ? $this->firstPacketTime($source) ?? $plan->start : $copyFrom + $plan->start) + self::OFFSET;
            $shown = $this->firstPacketTime($copy);
            $shift = $shown === null ? 0.0 : $shown - $expected;
        }
        if ($start !== null && $start->headFrames > 0) {
            $head = TempDirectoryNames::besideWaiting($beside, '-head.ts');
            $written($head);
            $encoded = $this->run($this->encodeCommand($source, $plan, $start->frame, $start->headFrames, $shift, $head), 'Could not re-encode the video from the cut to the next keyframe');
            if ($encoded->isFailure()) {
                return $encoded;
            }
            $pieces[] = $head;
        }
        if ($copy !== null) {
            $pieces[] = $copy;
        }
        if ($end !== null && $end->tailFrames > 0) {
            $tail = TempDirectoryNames::besideWaiting($beside, '-tail.ts');
            $written($tail);
            $encoded = $this->run($this->encodeCommand($source, $plan, $end->tailFrom, $end->tailFrames, $shift, $tail), 'Could not re-encode the video before the cut');
            if ($encoded->isFailure()) {
                return $encoded;
            }
            $pieces[] = $tail;
        }
        $list = TempDirectoryNames::besideWaiting($beside, '-pieces.txt');
        $written($list);
        $saved = $this->fileTransfer->writeFile($list, implode("\n", $pieces) . "\n", TransferOptions::labeled('exact-cut-pieces'))->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return Result::fileSystemFailure('Could not write the list of the video pieces: ' . LogText::path($list))->withCause($saved);
        }

        return Result::successWithArray(['list' => $list, 'pieces' => $pieces]);
    }

    /**
     * The command that writes the part between cut `$from` and cut `$to` to `$output`: every track
     * of the source but its video copied between the two cuts, and the video from the pieces in
     * `$list`, each track where the source has it. The caller adds what a part needs besides, and
     * the output stays the last argument.
     *
     * @param list<array<string, mixed>> $streams The source's streams, as ffprobe reports them.
     */
    public function partCommand(string $source, ExactCutPlan $plan, ?int $from, ?int $to, array $streams, string $list, string $output): CommandLine
    {
        $begin = $from === null ? null : $plan->points[$from]->frame + $plan->start;
        $finish = $to === null ? null : $plan->points[$to]->frame + $plan->start;
        $videoIndex = Cast::toInt($plan->stream['index'] ?? 0);
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)->with('-y', '-copyts');
        // The other tracks are read from the frame at the cut, in the file's own times, which a seek
        // by timestamp takes as they are, so a file that starts before or after zero is read from the
        // same place. Every track, the pieces of the video included, is moved back by as much, so all
        // of them start at zero together, and a packet of the other tracks before the cut is left out.
        if ($begin !== null) {
            $command = $command->with('-seek_timestamp', '1', '-itsoffset', self::seconds(-$begin), '-ss', self::seconds($begin));
        }
        $command = $command->with('-i', $source)
            ->with('-itsoffset', self::seconds(-(($begin ?? 0.0) + self::OFFSET)), '-i', 'concatf:' . $list);
        foreach ($streams as $position => $stream) {
            $index = Cast::toIntOrNull($stream['index'] ?? null) ?? $position;
            $command = $command->with('-map', $index === $videoIndex ? '1:v:0' : '0:' . $index);
        }
        // The video takes the tags of the source's video, such as its language and its title.
        $command = $command->with('-map_metadata:s:v:0', '0:s:' . $videoIndex, '-map_chapters', '-1', '-c', 'copy', '-copypriorss', '0');
        if (Cast::toString($plan->stream['codec_tag_string'] ?? '') === 'hvc1') {
            $command = $command->with('-tag:v', 'hvc1');
        }
        // The pieces keep Dolby Vision's metadata in every frame, but a transport stream drops the
        // configuration record a player reads to show Dolby Vision, so the dovi_rpu filter writes it
        // again from the stream, leaving each frame's metadata as it is, and FFmpeg writes it into an
        // MP4 only when told to, as a lab guest measured.
        if (ExactCutEncoder::dolbyVisionProfile($plan->sideData) !== null) {
            $command = $command->with('-bsf:v', 'dovi_rpu=compression=none');
            if (in_array(strtolower(FileExtension::of($output)), ['mp4', 'm4v', 'mov'], true)) {
                $command = $command->with('-strict', 'unofficial');
            }
        }

        // The part ends at the next cut, measured on the output's own times, which start at the cut.
        // An input's length counted from a seek with the times kept was not kept to: a part between
        // two cuts held the sound to the end of the file, as a lab guest measured.
        if ($finish !== null) {
            $command = $command->with('-t', self::seconds($finish - ($begin ?? 0.0)));
        }

        return $command->with('-avoid_negative_ts', 'make_zero', $output);
    }

    /**
     * Why the FFmpeg Tabularr runs cannot cut exactly, as the end of a sentence, or null when it
     * can: it needs the `noise` and `setts` bitstream filters, the `concatf` protocol, and the
     * encoder of the file's codec, and for Dolby Vision, with `$dolbyVision`, a libx265 that writes
     * it and the `dovi_rpu` filter, as FFmpeg 7.1 has. The answer is kept for the FFmpeg it came from.
     */
    private function unsupported(string $codec, bool $dolbyVision = false): ?string
    {
        $encoder = $codec === 'hevc' ? 'libx265' : 'libx264';
        $probe = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)->with('-hide_banner');
        $key = $probe->render() . ' ' . $encoder . ($dolbyVision ? ' dolby-vision' : '');
        if (!array_key_exists($key, $this->support)) {
            $have = static function (string $output, string $name): bool {
                return preg_match('/^\s*(?:[A-Z.]{6}\s+)?' . preg_quote($name, '/') . '\b/m', $output) === 1;
            };
            $bsfs = $this->listed($probe->with('-bsfs'));
            $protocols = $this->listed($probe->with('-protocols'));
            $encoders = $this->listed($probe->with('-encoders'));
            $this->support[$key] = match (true) {
                !$have($bsfs, 'noise') || !$have($bsfs, 'setts') || !$have($protocols, 'concatf') => 'because the FFmpeg Tabularr runs cannot join re-encoded video to copied video, which FFmpeg 7.1 can',
                !$have($encoders, $encoder) => sprintf('because the FFmpeg Tabularr runs has no %s encoder, %s', ExactCutEncoder::CODECS[$codec] ?? $codec, $encoder),
                $dolbyVision && (!$have($bsfs, 'dovi_rpu') || !str_contains($this->listed($probe->with('-h', 'encoder=' . $encoder)), '-dolbyvision'))
                    => 'because the FFmpeg Tabularr runs cannot keep the Dolby Vision metadata of this file in the seconds it re-encodes, which FFmpeg 7.1 can',
                default => null,
            };
        }

        return $this->support[$key];
    }

    /** What an FFmpeg listing command prints, or "" when it does not run. */
    private function listed(CommandLine $command): string
    {
        $ran = $this->runner->run($command, logDebug: false)->log($this->resultHandler, __METHOD__);

        return $ran->isSuccess() ? $this->runner->stdout() : '';
    }

    /**
     * The copy of the video packets shown from `$from` up to `$to`, in seconds from the start of
     * the video, where null is the start or the end. Packets are chosen by the time they are shown,
     * which leaves out the leading pictures a keyframe shows before itself and the frames at the end
     * that the re-encoded tail shows, and keeps every packet between in decoding order.
     */
    private function copyCommand(string $source, ExactCutPlan $plan, ?float $from, ?float $to, string $output): CommandLine
    {
        $drop = [];
        if ($from !== null) {
            $drop[] = sprintf('lt(pts*tb\,%.6F)', $from + $plan->start - ExactCutPoint::SAME_FRAME);
        }
        if ($to !== null) {
            $drop[] = sprintf('gte(pts*tb\,%.6F)', $to + $plan->start - ExactCutPoint::SAME_FRAME);
        }
        $filters = [...($drop === [] ? [] : ["noise=drop='" . implode('+', $drop) . "'"]), sprintf('setts=pts=PTS+%1$d/TB:dts=DTS+%1$d/TB', (int) self::OFFSET)];

        return $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-y', '-copyts', '-i', $source, '-map', '0:v:0', '-c', 'copy', '-bsf:v', implode(',', $filters))
            ->withAll(self::transportStream($output));
    }

    /**
     * The re-encode of `$frames` frames from the frame shown at `$from`, in seconds from the start of
     * the video, with the times the source gives them, moved by `$shift`.
     */
    private function encodeCommand(string $source, ExactCutPlan $plan, float $from, int $frames, float $shift, string $output): CommandLine
    {
        $raw = $from + $plan->start;
        $half = 0.0005;
        $anchor = $raw + self::OFFSET + $shift;
        // The first picture is read from the file's first packet with no seek, because a seek to the
        // start of an MP4 passes over the hidden keyframe it is decoded from.
        $seek = $from <= ExactCutPoint::SAME_FRAME ? [] : ['-ss', self::seconds(max(0.0, $raw - $plan->formatStart - $half))];

        return $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            // FFmpeg seeks and drops the frames decoded before the seek counting from the file's own
            // start, so a file that starts at 0.08 seconds is sought that much less far. A seek by
            // timestamp still dropped the frames to 0.08 seconds past the time, two frames, as a lab
            // guest measured.
            ->with('-y', '-copyts')->withAll($seek)->with('-i', $source, '-map', '0:v:0')
            ->with('-vf', sprintf("select='gte(t\\,%.6F)'", $raw - $half), '-fps_mode', 'passthrough', '-frames:v', (string) $frames)
            ->withAll(ExactCutEncoder::arguments($plan->stream, $plan->sideData, $frames))
            // A fine time base keeps the first frame's time to the microsecond, where the frame rate's would round it.
            ->with('-enc_time_base:v', '1/90000', '-bsf:v', sprintf('setts=pts=PTS-STARTPTS+%1$.6F/TB:dts=DTS-STARTPTS+%1$.6F/TB', $anchor))
            ->withAll(self::transportStream($output));
    }

    /**
     * @return list<string> The options that write `$output` as an MPEG transport stream with the
     *                      times as they are.
     */
    private static function transportStream(string $output): array
    {
        return ['-avoid_negative_ts', 'disabled', '-f', 'mpegts', '-mpegts_copyts', '1', '-muxdelay', '0', '-muxpreload', '0', $output];
    }

    /** The time of the first packet FFmpeg shows of the video of `$path`, in its own times, or null when none is read. */
    private function firstPacketTime(string $path): ?float
    {
        $ran = $this->runner->run($this->toolPaths->commandLine(ExternalTool::Ffprobe)
            ->with('-v', 'error', '-select_streams', 'v:0', '-read_intervals', '%+#8', '-show_entries', 'packet=pts_time', '-of', 'csv=p=0', $path), logDebug: false)
            ->log($this->resultHandler, __METHOD__);
        if ($ran->isFailure()) {
            return null;
        }
        $times = [];
        foreach (preg_split('/\R/', $this->runner->stdout()) ?: [] as $line) {
            $value = explode(',', trim($line))[0];
            if (is_numeric($value)) {
                $times[] = (float) $value;
            }
        }
        $this->runner->clearOutput();

        return $times === [] ? null : min($times);
    }

    /** @return Result<null> */
    private function run(CommandLine $command, string $failure): Result
    {
        $ran = $this->runner->run($command)->log($this->resultHandler, __METHOD__);
        $ran = $ran->isFailure() ? $ran : UnreadInput::failure($this->runner->output()) ?? $ran;
        if ($ran->isFailure()) {
            return Result::commandFailure($failure)->withCause($ran);
        }

        return Result::success('', LogLevel::Debug);
    }

    private static function seconds(float $seconds): string
    {
        return sprintf('%.6F', $seconds);
    }
}
