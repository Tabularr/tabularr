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
use App\Core\Models\WorkStops;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\UnreadInput;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\FfmpegStreamMap;

/**
 * Cuts a video exactly at its cuts: the video of each part is the frames between its cuts, and
 * only the few frames around each cut that a copy cannot start or end on are re-encoded.
 *
 * {@see plan()} reads the packets near each cut and works out each {@see ExactCutPoint}.
 * {@see writePart()} writes one part. {@see writeVideo()} first writes its video as pieces in MPEG
 * transport streams, which keep the parameter sets of each piece in its own frames: the re-encoded
 * frames from the part's cut to the next keyframe, the copied frames from that keyframe, and the
 * re-encoded frames at the end of the part that need a frame past its end. The pieces are then joined
 * to the part's other tracks, which are copied from the source between the two cuts.
 *
 * Every piece counts its times from {@see OFFSET} seconds before the start of the video, whatever
 * times the source has, because the clock of a transport stream has no time below zero and starts
 * again at zero after 26.5 hours, and a recording from a television tuner can start anywhere on it.
 * Each re-encoded piece takes its times from the copied piece
 * beside it, so the frames run on without a gap or an overlap. Measured on H.264 and H.265 in MKV
 * and MP4 with FFmpeg 7.1.6 (the private verify/exact-cuts-measured-then-built-2026-12-22): each
 * part starts on the frame at its cut and ends on the frame before the next, decodes with no error,
 * and keeps the sound within a thousandth of a second of the picture on both sides of each join.
 */
class ExactCutter
{
    /** The time the first picture of the video has in a piece, in seconds. */
    public const float OFFSET = 10.0;

    /** How far on each side of a cut its packets are read, in seconds. */
    public const float REACH_SECONDS = SplitCutFinder::KEYFRAME_REACH_SECONDS;

    /**
     * How long before the keyframe before a cut the re-encode is sought, in seconds. FFmpeg finds a place
     * in an MPEG transport stream by the decoding times of its packets, which come before the time a
     * keyframe is shown at by as long as the frames shown out of order take, 16 frames at most.
     */
    private const float SEEK_BEFORE_KEYFRAME = 1.0;

    /** How far FFmpeg's time of a frame may be from FFprobe's, in seconds, which is less than half a frame at 120 frames a second. */
    private const float SAME_TIME = 0.004;

    /**
     * How far before a frame's time FFmpeg is told to tell it from the frame before it, in seconds. A
     * frame's time is known to the thousandth, so the frame can stand half a thousandth before it, and
     * at 240 frames a second the frame before it stands four thousandths earlier. With a margin of
     * half a thousandth, one keyframe in a hundred of an MP4 of 23.976 frames a second was taken for
     * the frame before it and left out of the copy, so its pictures broke up to the next keyframe.
     */
    private const float BEFORE_FRAME = 0.002;

    /**
     * The options that leave out what the source's other tracks have before the cut, and nothing of the
     * video. The pieces hold only the part's own frames, and the first of them can stand half a
     * thousandth of a second before the cut, because a cut is known to the thousandth. FFmpeg then
     * left that frame out, and with it every frame up to the next keyframe.
     */
    private const array FROM_THE_CUT_ON = ['-copypriorss', '0', '-copypriorss:v:0', '1'];

    /** How far past its re-encoded frames the start of a part is read, in seconds. */
    private const float READ_PAST_HEAD = 1.0;

    /** The bitstream filter that takes every packet out of a track and leaves the track. */
    private const string NO_BLOCKS = 'noise=drop=1';

    /**
     * The filter that writes Dolby Vision's configuration record. The pieces keep the metadata in every
     * frame, but a transport stream drops the record a player reads to show Dolby Vision, so the filter
     * writes it again from the stream and leaves each frame's metadata as it is.
     */
    private const string DOLBY_VISION_RECORD = 'dovi_rpu=compression=none';

    /** @var array<string, string|null> Whether the FFmpeg each command names can cut exactly, or why not, by its command. */
    private array $support = [];

    public function __construct(
        private readonly FfprobeClient $ffprobe,
        private readonly CommandRunner $runner,
        private readonly ToolPathResolver $toolPaths,
        private readonly ResultHandler $resultHandler,
        private readonly FileTransfer $fileTransfer,
        private readonly MatroskaVideoMerge $merge,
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
        ['stream' => $stream, 'sideData' => $sideData, 'formatStart' => $formatStart, 'streamCount' => $streamCount, 'format' => $format] = $facts->getValue();
        $refusal = ExactCutEncoder::refusal($stream, $sideData, $format) ?? $this->unsupported(Cast::toString($stream['codec_name'] ?? ''), ExactCutEncoder::dolbyVisionProfile($sideData) !== null);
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
            // A cut near the start is read from the file's first packet with no seek, because a seek to the
            // start of an MPEG transport stream lands past its first keyframe.
            $from = $cut <= self::REACH_SECONDS ? null : $cut - self::REACH_SECONDS;
            $read = $this->ffprobe->videoPackets($path, $from, $cut + self::REACH_SECONDS)->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                return $read;
            }
            if ($read->getValue()['untimed'] > 0) {
                return Result::successWithObject(ExactCutPlan::refused(ExactCutEncoder::untimed()), '', LogLevel::Debug);
            }
            $start = $read->getValue()['start'];
            $packets = $read->getValue()['packets'];
            $point = ExactCutPoint::inRead($cut, $packets, self::REACH_SECONDS);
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
        ['stream' => $stream, 'sideData' => $sideData, 'format' => $format] = $facts->getValue();

        return ExactCutEncoder::refusal($stream, $sideData, $format) ?? $this->unsupported(Cast::toString($stream['codec_name'] ?? ''), ExactCutEncoder::dolbyVisionProfile($sideData) !== null);
    }

    /**
     * Writes the part between cut `$from` and cut `$to` of the plan, where null is the start or the end
     * of the file, to `$output`, a waiting name, with every track of the source but its covers, each where
     * the source has it. `$prepare` gives the command that copies the source's tracks what the caller's parts need besides.
     *
     * The caller copies `$output` once more, because only a copy from one input stores the picture and
     * the sound of one moment together, as {@see MatroskaVideoMerge} explains. An MP4, M4V, or MOV part
     * is such a file for that copy to read: its video is stored apart from its sound, and FFmpeg reads
     * an MP4 by its index, in the order of time. Every other part is written as Matroska, with its
     * tracks stored in the order of time, because FFmpeg reads that and the other containers as stored.
     * A part the caller copies into a transport stream takes the settings of its video from the frames
     * alone, as {@see MatroskaVideoMerge::merge()} says.
     * The start of `$output` is read once it is written, as {@see startsAsPlanned()} says.
     *
     * @param list<array<string, mixed>> $streams The source's streams, as ffprobe reports them.
     * @param (callable(CommandLine): Result<CommandLine>)|null $prepare
     * @return Result<null>
     */
    public function writePart(string $source, ExactCutPlan $plan, ?int $from, ?int $to, array $streams, string $output, ExactCutFiles $files, ?callable $prepare = null): Result
    {
        $video = $this->writeVideo($source, $plan, $from, $to, $output, $files->record(...));
        if ($video->isFailure()) {
            return $video;
        }
        ['list' => $list, 'pieces' => $pieces, 'early' => $early] = $video->getValue();
        $isMp4 = in_array(strtolower(FileExtension::of($output)), VideoContainers::MP4_FAMILY, true);
        $tracks = $isMp4 ? $output : TempDirectoryNames::besideWaiting($output, '-tracks.mkv');
        $command = $isMp4
            ? $this->partCommand($source, $plan, $from, $to, $streams, $list, $output, $early)
            : $this->tracksCommand($source, $plan, $from, $to, $streams, $tracks, $early);
        $prepared = $prepare === null ? Result::successWithObject($command) : $prepare($command);
        if ($prepared->isFailure()) {
            return $prepared;
        }
        if (!$isMp4) {
            $files->record($tracks);
        }
        $copied = $this->run($prepared->getValue(), 'Could not copy the tracks between the cuts');
        if ($copied->isFailure() || $isMp4) {
            $files->discard($list, ...$pieces);

            return $copied->isFailure() ? $copied : $this->startsAsPlanned($output, $plan, $from);
        }
        $number = $this->merge->videoTrackNumber($tracks)->log($this->resultHandler, __METHOD__);
        if ($number->isFailure()) {
            return $number;
        }
        $picture = TempDirectoryNames::besideWaiting($output, '-video.mkv');
        $files->record($picture);
        $joined = $this->run($this->videoCommand($plan, $from, $streams, $list, $number->getValue(), $picture, $early), 'Could not join the pieces of the video');
        $files->discard($list, ...$pieces);
        if ($joined->isFailure()) {
            return $joined;
        }
        $setsFromTheFrames = in_array(strtolower(FileExtension::of($output)), VideoContainers::TRANSPORT_STREAM, true);
        $merged = $this->merge->merge($tracks, $picture, $number->getValue(), $output, $setsFromTheFrames)->log($this->resultHandler, __METHOD__);
        $files->discard($tracks, $picture);

        return $merged->isFailure() ? $merged : $this->startsAsPlanned($output, $plan, $from);
    }

    /**
     * Fails when the part at `$path` does not start with the frames re-encoded from its cut to the next
     * keyframe and then that keyframe. FFmpeg ends with no error when it leaves a packet out, and the
     * part then lacks the seconds after the cut, so its first packets are read before it is kept.
     *
     * @return Result<null>
     */
    private function startsAsPlanned(string $path, ExactCutPlan $plan, ?int $from): Result
    {
        $start = $from === null ? $plan->opening : $plan->points[$from];
        if ($start === null) {
            return Result::success('', LogLevel::Debug);
        }
        $head = $start->headSeconds();
        $read = $this->ffprobe->videoPackets($path, null, $head + self::READ_PAST_HEAD)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::commandFailure('Could not read the start of a part')->withCause($read);
        }
        $packets = $read->getValue()['packets'];
        $frames = count(array_filter($packets, static fn(array $packet): bool => $packet[0] < $head - self::BEFORE_FRAME));
        $keyframes = array_map(static fn(array $packet): float => $packet[0], array_filter($packets, static fn(array $packet): bool => $packet[1]));
        $startsOn = array_any($keyframes, static fn(float $time): bool => abs($time) <= self::SAME_TIME);
        $goesOnFrom = $start->toTheEnd || array_any($keyframes, static fn(float $time): bool => abs($time - $head) <= self::SAME_TIME);
        if ($frames === $start->headFrames && $startsOn && $goesOnFrom) {
            return Result::success('', LogLevel::Debug);
        }

        return Result::commandFailure(sprintf(
            'The part that starts at %.3F seconds holds %s before its next keyframe in place of %s',
            $start->frame,
            $goesOnFrom ? CountFormatter::withNoun($frames, 'frame', 'frames') : 'no such keyframe and ' . CountFormatter::withNoun($frames, 'frame', 'frames'),
            CountFormatter::format($start->headFrames),
        ));
    }

    /**
     * Writes the video of the part between cut `$from` and cut `$to` of the plan, where null is the
     * start or the end of the file, as pieces named beside the waiting name `$beside`, and the list of
     * the pieces in order, which FFmpeg's `concatf` protocol reads. Each name written is given to `$written`
     * before FFmpeg writes it, so a stopped run cleans it up. `early` is how far before its cut the first
     * frame stands in the pieces, in seconds and below zero, or 0, because a cut is known to the
     * thousandth and a frame of a rate such as 23.976 stands between two of them.
     *
     * @param callable(string): void $written
     * @return Result<array{list: string, pieces: list<string>, early: float}>
     */
    public function writeVideo(string $source, ExactCutPlan $plan, ?int $from, ?int $to, string $beside, callable $written): Result
    {
        $start = $from === null ? $plan->opening : $plan->points[$from];
        $end = $to === null ? null : $plan->points[$to];
        $copyFrom = $start?->nextKeyframe;
        $copyTo = $end?->tailFrom;
        $toTheEnd = $start !== null && $start->toTheEnd;
        if ($copyFrom !== null && $copyTo !== null && $copyFrom >= $copyTo - ExactCutPoint::SAME_FRAME) {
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
            $expected = ($copyFrom ?? ($this->firstPacketTime($source) ?? $plan->start) - $plan->start) + self::OFFSET;
            $shown = $this->firstPacketTime($copy);
            $shift = $shown === null ? 0.0 : $shown - $expected;
        }
        if ($start !== null && $start->headFrames > 0) {
            $head = TempDirectoryNames::besideWaiting($beside, '-head.ts');
            $written($head);
            $encoded = $this->encode($source, $plan, $start->frame, $start->nextKeyframe, $start->headFrames, $start->keyframeBefore, $shift, $head, 'Could not re-encode the video from the cut to the next keyframe');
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
            $encoded = $this->encode($source, $plan, $end->tailFrom, $end->frame, $end->tailFrames, $end->keyframeBefore, $shift, $tail, 'Could not re-encode the video before the cut');
            if ($encoded->isFailure()) {
                return $encoded;
            }
            $pieces[] = $tail;
        }
        $list = TempDirectoryNames::besideWaiting($beside, '-pieces.txt');
        $written($list);
        $saved = $this->fileTransfer->writeFile($list, implode("\n", array_map(self::listed(...), $pieces)) . "\n", TransferOptions::labeled('exact-cut-pieces'))->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return Result::fileSystemFailure('Could not write the list of the video pieces: ' . LogText::path($list))->withCause($saved);
        }

        return Result::successWithArray(['list' => $list, 'pieces' => $pieces, 'early' => min(0.0, $shift)]);
    }

    /**
     * The command that writes an MP4, M4V, or MOV part to `$output`: every track of the source but its
     * video copied between the two cuts, and the video from the pieces in `$list`, each track where the
     * source has it. The output stays the last argument, so the caller can add what a part needs besides.
     *
     * @param list<array<string, mixed>> $streams The source's streams, as ffprobe reports them.
     * @param float $early How far before the cut the part starts, as {@see writeVideo()} gives it.
     */
    public function partCommand(string $source, ExactCutPlan $plan, ?int $from, ?int $to, array $streams, string $list, string $output, float $early = 0.0): CommandLine
    {
        $videoIndex = Cast::toInt($plan->stream['index'] ?? 0);
        $command = $this->withSource($this->toolPaths->commandLine(ExternalTool::Ffmpeg)->with('-y', '-copyts'), $source, $plan, $from, $early);
        $command = $this->withPieces($command, $plan, $from, $list, $early);
        foreach (self::indexes($streams) as $index) {
            $command = $command->with('-map', $index === $videoIndex ? '1:v:0' : '0:' . $index);
        }
        $command = $command->withAll(self::videoTags($streams, $videoIndex, 'v:0'))->with('-map_chapters', '-1', '-c', 'copy')->withAll(self::FROM_THE_CUT_ON);
        if (Cast::toString($plan->stream['codec_tag_string'] ?? '') === 'hvc1') {
            $command = $command->with('-tag:v', 'hvc1');
        }
        // FFmpeg writes the Dolby Vision record into an MP4 only when told to, as a lab guest measured.
        if (ExactCutEncoder::dolbyVisionProfile($plan->sideData) !== null) {
            $command = $command->with('-bsf:v', self::DOLBY_VISION_RECORD, '-strict', 'unofficial');
        }

        return $command->withAll(self::length($plan, $from, $to, $streams, $early))->with('-avoid_negative_ts', 'make_zero', $output);
    }

    /**
     * The command that copies every track of the source between the two cuts into a Matroska file in the
     * order the source stores them. The video's track is there without a block, so each track keeps its
     * place and its number, and {@see MatroskaVideoMerge} puts the video in.
     *
     * @param list<array<string, mixed>> $streams
     */
    private function tracksCommand(string $source, ExactCutPlan $plan, ?int $from, ?int $to, array $streams, string $output, float $early): CommandLine
    {
        $command = $this->withSource($this->toolPaths->commandLine(ExternalTool::Ffmpeg)->with('-y', '-copyts'), $source, $plan, $from, $early);
        foreach (self::indexes($streams) as $index) {
            $command = $command->with('-map', '0:' . $index);
        }

        return $command
            ->with('-map_chapters', '-1', '-c', 'copy', '-copypriorss', '0', '-bsf:v:0', self::NO_BLOCKS)
            ->withAll(self::length($plan, $from, $to, $streams, $early))
            ->withAll(MatroskaVideoMerge::CLUSTERS)
            ->with('-avoid_negative_ts', 'disabled', $output);
    }

    /**
     * The command that joins the pieces in `$list` into a Matroska file whose video is track `$number`,
     * at the times the part has. FFmpeg numbers the tracks of a file in order, so the tracks before it
     * are the same video without a block.
     *
     * @param list<array<string, mixed>> $streams
     */
    private function videoCommand(ExactCutPlan $plan, ?int $from, array $streams, string $list, int $number, string $output, float $early): CommandLine
    {
        $videoIndex = Cast::toInt($plan->stream['index'] ?? 0);
        $command = $this->withPieces($this->toolPaths->commandLine(ExternalTool::Ffmpeg)->with('-y', '-copyts'), $plan, $from, $list, $early);
        for ($track = 1; $track <= $number; $track++) {
            $command = $command->with('-map', '0:v:0');
        }
        for ($track = 1; $track < $number; $track++) {
            $command = $command->with('-bsf:v:' . ($track - 1), self::NO_BLOCKS);
        }
        $flags = [];
        foreach ($streams as $stream) {
            if (Cast::toIntOrNull($stream['index'] ?? null) === $videoIndex) {
                $flags = array_keys(array_filter(is_array($stream['disposition'] ?? null) ? $stream['disposition'] : [], Cast::toBool(...)));
            }
        }
        $last = 'v:' . ($number - 1);

        return $command
            ->withAll(self::videoTags($streams, $videoIndex, $last))
            ->with('-map_chapters', '-1', '-c', 'copy', '-disposition:' . $last, $flags === [] ? '0' : implode('+', $flags))
            ->withWhen(ExactCutEncoder::dolbyVisionProfile($plan->sideData) !== null, '-bsf:' . $last, self::DOLBY_VISION_RECORD)
            // The tracks without a block give FFmpeg nothing to wait for.
            ->with('-max_interleave_delta', '1')
            ->withAll(MatroskaVideoMerge::CLUSTERS)
            ->with('-avoid_negative_ts', 'disabled', $output);
    }

    /**
     * The source as an input read from the part's cut.
     *
     * The other tracks are read from the frame at the cut, in the file's own times, which a seek by
     * timestamp takes as they are, so a file that starts before or after zero is read from the same
     * place. Every track, the pieces of the video included, is moved back by as much, so all of them
     * start at zero together, and a packet of the other tracks before the cut is left out. The first
     * part is read from the file's first packet, and a file that starts below zero, as a transport
     * stream does whose clock starts again within its first minute, is moved to start at zero, because
     * Matroska holds no time below it.
     */
    private function withSource(CommandLine $command, string $source, ExactCutPlan $plan, ?int $from, float $early): CommandLine
    {
        $begin = self::beginning($plan, $from, $early);

        return $command
            ->withWhen($from !== null, '-seek_timestamp', '1')
            ->withWhen($from !== null || $begin !== 0.0, '-itsoffset', self::seconds(-$begin))
            ->withWhen($from !== null, '-ss', self::seconds($begin))
            ->with('-i', $source);
    }

    /**
     * The time in the source's own times that is zero in the part from cut `$from`. The first part keeps
     * the source's times, which the chapters and the subtitles of a trimmed join count in, but for a
     * file that starts below zero, whose first part starts at zero. Every other part starts on its first
     * frame, `$early` from the time of its cut, because Matroska gives a frame below zero no time.
     */
    private static function beginning(ExactCutPlan $plan, ?int $from, float $early): float
    {
        return $from === null ? min(0.0, $plan->formatStart) : $plan->points[$from]->frame + $plan->start + $early;
    }

    /** The pieces in `$list` as an input at the times the part has. */
    private function withPieces(CommandLine $command, ExactCutPlan $plan, ?int $from, string $list, float $early): CommandLine
    {
        $intoTheVideo = self::beginning($plan, $from, $early) - $plan->start;

        return $command->with('-itsoffset', self::seconds(-($intoTheVideo + self::OFFSET)), '-i', 'concatf:' . WindowsLongPath::forToolArgument($list));
    }

    /**
     * The options that end a part at its next cut, measured on the output's own times, which start at
     * the cut. An input's length counted from a seek with the times kept was not kept to: a part between
     * two cuts held the sound to the end of the file, as a lab guest measured.
     *
     * The length drops a packet that starts after the cut and keeps the whole of one that starts before
     * it. A subtitle line is one packet and can last for seconds, and mkvmerge appends a stretch only
     * where the longest track of the one before it ends, so the last picture stood still until the line
     * ended. Each line that runs past the cut is therefore ended at it. A track whose lines carry no
     * length, such as PGS, holds nothing past the cut and is left as it is.
     *
     * @param list<array<string, mixed>> $streams The source's streams, as ffprobe reports them.
     * @return list<string>
     */
    private static function length(ExactCutPlan $plan, ?int $from, ?int $to, array $streams, float $early): array
    {
        if ($to === null) {
            return [];
        }
        $end = self::seconds($plan->points[$to]->frame + $plan->start - self::beginning($plan, $from, $early));
        $hasLines = array_any($streams, static fn(array $stream): bool => ($stream['codec_type'] ?? null) === 'subtitle');

        return [...($hasLines ? ['-bsf:s', sprintf("setts=duration='min(DURATION\,max(0\,%s/TB-PTS))'", $end)] : []), '-t', $end];
    }

    /**
     * The options that give the video at `$track` of the output the tags of the source's video, such as
     * its language and its title, but for those mkvmerge measured over the whole file.
     *
     * Each tag is said on its own, because one stream metadata map, even for the video alone, stops
     * FFmpeg copying the tags of every other stream. The sound and the subtitles of a part then lost
     * their languages and titles, and a font lost the type an MKV needs, so the part was refused.
     *
     * @param list<array<string, mixed>> $streams
     * @return list<string>
     */
    private static function videoTags(array $streams, int $videoIndex, string $track): array
    {
        $options = [];
        foreach ($streams as $stream) {
            if (Cast::toIntOrNull($stream['index'] ?? null) !== $videoIndex || !is_array($stream['tags'] ?? null)) {
                continue;
            }
            $left = ['DURATION', ...SplitPartWriter::measuredTags($stream)];
            foreach ($stream['tags'] as $tag => $value) {
                if (!in_array((string) $tag, $left, true)) {
                    array_push($options, '-metadata:s:' . $track, $tag . '=' . Cast::toString($value));
                }
            }
        }

        return $options;
    }

    /**
     * The index of each stream a part takes from the source. A cover is no track, and FFmpeg writes one
     * into a Matroska file as a video track, so the caller gives its parts their covers.
     *
     * @param list<array<string, mixed>> $streams
     * @return list<int>
     */
    private static function indexes(array $streams): array
    {
        $indexes = [];
        foreach ($streams as $position => $stream) {
            if (!FfmpegStreamMap::isCover($stream)) {
                $indexes[] = Cast::toIntOrNull($stream['index'] ?? null) ?? $position;
            }
        }

        return $indexes;
    }

    /**
     * A path as a line of the list of pieces, which FFmpeg reads with its own quoting. Within single
     * quotes every character is itself, a backslash and a space at the end included, and an apostrophe
     * ends the quotes, is escaped, and opens them again.
     */
    private static function listed(string $path): string
    {
        return "'" . str_replace("'", "'\\''", WindowsLongPath::forToolArgument($path)) . "'";
    }

    /**
     * Why the FFmpeg Tabularr runs cannot cut exactly, as the end of a sentence, or null when it
     * can: it needs the `noise` and `setts` bitstream filters, the `concatf` protocol, and the
     * encoder of the file's codec, and for Dolby Vision, with `$dolbyVision`, a libx265 that writes
     * it and the `dovi_rpu` filter, as FFmpeg 7.1 has. The answer is kept for the FFmpeg it came from.
     * A time limit or a Stop that ends the question gives no answer about FFmpeg, so none is kept, and
     * the file's next command says what stopped it.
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
            $bsfs = $this->listing($probe->with('-bsfs'));
            $protocols = $this->listing($probe->with('-protocols'));
            $encoders = $this->listing($probe->with('-encoders'));
            $options = $dolbyVision ? $this->listing($probe->with('-h', 'encoder=' . $encoder)) : '';
            if ($bsfs === null || $protocols === null || $encoders === null || $options === null) {
                return null;
            }
            $this->support[$key] = match (true) {
                !$have($bsfs, 'noise') || !$have($bsfs, 'setts') || !$have($protocols, 'concatf') => 'because the FFmpeg Tabularr runs cannot join re-encoded video to copied video, which FFmpeg 7.1 can',
                !$have($encoders, $encoder) => sprintf('because the FFmpeg Tabularr runs has no %s encoder, %s', ExactCutEncoder::CODECS[$codec] ?? $codec, $encoder),
                $dolbyVision && (!$have($bsfs, 'dovi_rpu') || !str_contains($options, '-dolbyvision'))
                    => 'because the FFmpeg Tabularr runs cannot keep the Dolby Vision metadata of this file in the seconds it re-encodes, which FFmpeg 7.1 can',
                default => null,
            };
        }

        return $this->support[$key];
    }

    /** What an FFmpeg listing command prints, "" when it does not run, or null when a time limit or a Stop ended it. */
    private function listing(CommandLine $command): ?string
    {
        $ran = $this->runner->run($command, logDebug: false)->log($this->resultHandler, __METHOD__);
        if ($ran->isSuccess()) {
            return $this->runner->stdout();
        }

        return WorkStops::in($ran) === null ? '' : null;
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
            $drop[] = sprintf('lt(pts*tb\,%.6F)', $from + $plan->start - self::BEFORE_FRAME);
        }
        if ($to !== null) {
            $drop[] = sprintf('gte(pts*tb\,%.6F)', $to + $plan->start - self::BEFORE_FRAME);
        }
        $filters = [...($drop === [] ? [] : ["noise=drop='" . implode('+', $drop) . "'"]), sprintf('setts=pts=PTS%1$+.6F/TB:dts=DTS%1$+.6F/TB', self::OFFSET - $plan->start)];

        return $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-y', '-copyts', '-i', $source, '-map', '0:v:0', '-c', 'copy', '-bsf:v', implode(',', $filters))
            ->withAll(self::transportStream($output));
    }

    /**
     * Re-encodes the `$frames` frames shown from `$from` up to `$until`, in seconds from the start of the
     * video, and fails when FFmpeg re-encoded others, such as those after a keyframe its seek landed
     * on past `$from`. FFmpeg names the time of the first and the last frame it re-encoded, so a
     * first frame shown at `$from` and a last one shown before `$until` are the frames asked for.
     *
     * @return Result<null>
     */
    private function encode(string $source, ExactCutPlan $plan, float $from, float $until, int $frames, float $keyframeBefore, float $shift, string $output, string $failure): Result
    {
        $ran = $this->run($this->encodeCommand($source, $plan, $from, $frames, $keyframeBefore, $shift, $output), $failure);
        if ($ran->isFailure()) {
            return $ran;
        }
        $times = array_map(static fn(float $time): float => $time - $plan->start, self::shownTimes($this->runner->output()));
        if (count($times) === min(2, $frames) && abs($times[0] - $from) <= self::SAME_TIME && $times[count($times) - 1] < $until - self::SAME_TIME) {
            return $ran;
        }

        return Result::commandFailure(sprintf(
            '%s: FFmpeg re-encoded %s in place of the %s from %.3F to %.3F seconds',
            $failure,
            $times === [] ? 'no frame it named' : sprintf('frames from %.3F to %.3F seconds', $times[0], $times[count($times) - 1]),
            CountFormatter::withNoun($frames, 'frame', 'frames'),
            $from,
            $until,
        ));
    }

    /**
     * The times of the frames FFmpeg's `showinfo` filter names, in seconds in the file's own times, worked
     * out from the time base it prints, because FFmpeg before 7 prints a time to six digits alone.
     *
     * @return list<float>
     */
    private static function shownTimes(string $output): array
    {
        if (preg_match('/\] config in time_base: (\d+)\/(\d+)/', $output, $base) !== 1 || (int) $base[2] === 0) {
            return [];
        }
        preg_match_all('/\] n:\s*\d+ pts:\s*(-?\d+) /', $output, $frames);

        return array_map(static fn(string $pts): float => (int) $pts * (int) $base[1] / (int) $base[2], $frames[1]);
    }

    /**
     * The re-encode of `$frames` frames from the frame shown at `$from`, in seconds from the start of
     * the video, with the times the source gives them, moved by `$shift`.
     *
     * The seek goes to before the keyframe the frames are decoded from, and the filter drops what comes
     * earlier. A seek to the frame itself lands on the keyframe after it in an MPEG transport stream,
     * which has no index of its keyframes, and in a fragmented MP4 it can land there too, so the frames
     * from the cut to that keyframe were lost, as a lab guest measured (the private
     * verify/exact-cuts-in-ts-files-and-cuts-counted-from-the-video-2026-12-22). Every file is sought
     * this way, because its container's name does not tell where a seek lands.
     */
    private function encodeCommand(string $source, ExactCutPlan $plan, float $from, int $frames, float $keyframeBefore, float $shift, string $output): CommandLine
    {
        $raw = $from + $plan->start;
        $anchor = $from + self::OFFSET + $shift;
        // Frames decoded from the start of the file are read from its first packet with no seek, because
        // a seek to the start of an MP4 passes over the keyframe its edit list hides.
        $before = $keyframeBefore + $plan->start - $plan->formatStart - self::SEEK_BEFORE_KEYFRAME;
        $seek = $before <= 0.0 ? [] : ['-ss', self::seconds($before)];
        // The first and the last frame go through showinfo, which prints their times.
        $told = sprintf("split[kept][told];[told]select='eq(n\\,0)+eq(n\\,%d)',showinfo,nullsink;[kept]null", $frames - 1);

        return $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            // FFmpeg seeks and drops the frames decoded before the seek counting from the file's own
            // start, so a file that starts at 0.08 seconds is sought that much less far. A seek by
            // timestamp still dropped the frames to 0.08 seconds past the time, two frames, as a lab
            // guest measured.
            ->with('-y', '-copyts')->withAll($seek)->with('-i', $source, '-map', '0:v:0')
            ->with('-vf', sprintf("select='gte(t\\,%.6F)',%s", $raw - self::BEFORE_FRAME, $told), '-fps_mode', 'passthrough', '-frames:v', (string) $frames)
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
