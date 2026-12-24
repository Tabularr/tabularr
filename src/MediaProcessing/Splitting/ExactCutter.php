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

    /** How far before the end of a part its last packets are read, in seconds, in the part and in the source. */
    private const float READ_BEFORE_END = 2.0;

    /**
     * How far past a cut the source is read for the sound before it, in seconds, because a transport
     * stream can store the sound of a moment well after its picture.
     */
    private const float READ_PAST_END = 3.0;

    /** How long each read of the start of a file may take while a person waits for the dialog, in seconds. */
    private const int OPENING_READ_SECONDS = 3;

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
        private readonly SubtitleLinesAtCuts $linesAtCuts,
        private readonly Hdr10PlusFrames $hdr10Plus,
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
        ['stream' => $stream, 'sideData' => $sideData, 'formatStart' => $formatStart, 'formatEnd' => $formatEnd, 'streamCount' => $streamCount, 'format' => $format] = $facts->getValue();
        $refusal = ExactCutEncoder::refusal($stream, $sideData, $format) ?? $this->unsupported(Cast::toString($stream['codec_name'] ?? ''), $sideData);
        if ($refusal !== null) {
            return Result::successWithObject(ExactCutPlan::refused($refusal), '', LogLevel::Debug);
        }
        $tracks = $this->tracksRefusal($path, $format);
        if ($tracks->isFailure()) {
            return $tracks;
        }
        if ($tracks->getValue()['refusal'] !== null) {
            return Result::successWithObject(ExactCutPlan::refused($tracks->getValue()['refusal']), '', LogLevel::Debug);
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

        return Result::successWithObject(new ExactCutPlan($stream, $sideData, $start, $formatStart, $points, null, $opening, $places, $formatEnd), '', LogLevel::Debug);
    }

    /**
     * Where the first part starts when the file's edit list hides the frames before its first picture
     * and that picture is no keyframe, so the frames from it to the next keyframe are re-encoded. A
     * file that hides nothing, or whose first picture is a keyframe, needs none. A file with no
     * keyframe within reach of its first picture keeps the cuts a stream copy makes, as `refusal` says.
     * `$withinSeconds` is how long each read may take, or null for a run, which waits.
     *
     * @return Result<array{opening: ?ExactCutPoint, refusal: ?string}>
     */
    private function opening(string $path, ?int $withinSeconds = null): Result
    {
        $hides = $this->ffprobe->hidesFirstFrames($path, $withinSeconds)->log($this->resultHandler, __METHOD__);
        if ($hides->isFailure()) {
            return $hides;
        }
        if (!$hides->getValue()) {
            return Result::successWithArray(['opening' => null, 'refusal' => null], '', LogLevel::Debug);
        }
        $read = $this->ffprobe->videoPackets($path, null, self::REACH_SECONDS, $withinSeconds)->log($this->resultHandler, __METHOD__);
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

        $refusal = ExactCutEncoder::refusal($stream, $sideData, $format) ?? $this->unsupported(Cast::toString($stream['codec_name'] ?? ''), $sideData);
        $tracks = $refusal === null ? $this->tracksRefusal($path, $format) : null;

        return $tracks === null || $tracks->isFailure() ? $refusal : $tracks->getValue()['refusal'];
    }

    /**
     * Why the start of an MP4, M4V, or MOV keeps the whole file from being cut exactly, as {@see plan()} finds it
     * before a run, or null when it does not. A person waits for this answer, so a read that fails or takes longer than
     * {@see OPENING_READ_SECONDS} gives null too, and the run then says it.
     */
    public function openingRefusal(string $path): ?string
    {
        // No other container has an edit list, which hides the first frames.
        if (!in_array(strtolower(FileExtension::of($path)), VideoContainers::MP4_FAMILY, true)) {
            return null;
        }
        $opened = $this->opening($path, self::OPENING_READ_SECONDS);

        return $opened->isFailure() ? null : $opened->getValue()['refusal'];
    }

    /**
     * Why a track of the file at `$path` keeps the whole file from being cut exactly, as {@see ExactCutTracks}
     * says, or null when none does. The parts of an MP4 are not written through Matroska, and a Matroska
     * file's own tracks can be.
     *
     * @return Result<array{refusal: ?string}>
     */
    private function tracksRefusal(string $path, string $format): Result
    {
        if (str_contains($format, 'matroska') || in_array(strtolower(FileExtension::of($path)), VideoContainers::MP4_FAMILY, true)) {
            return Result::successWithArray(['refusal' => null], '', LogLevel::Debug);
        }
        $streams = $this->ffprobe->streamData($path, true)->log($this->resultHandler, __METHOD__);

        return $streams->isFailure() ? $streams : Result::successWithArray(['refusal' => ExactCutTracks::refusal($streams->getValue())], '', LogLevel::Debug);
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
     * A subtitle line that runs into the part from before its cut starts at the cut, and a PGS picture on
     * the screen where the part ends is cleared there, as a DVB page is, as {@see SubtitleLinesAtCuts} explains.
     * The start and the end of `$output` are read once it is written, as {@see startsAsPlanned()} and
     * {@see endsAsPlanned()} say.
     *
     * @param list<array<string, mixed>> $streams The source's streams, as ffprobe reports them.
     * @param (callable(CommandLine): Result<CommandLine>)|null $prepare
     * @return Result<null>
     */
    public function writePart(string $source, ExactCutPlan $plan, ?int $from, ?int $to, array $streams, string $output, ExactCutFiles $files, ?callable $prepare = null): Result
    {
        $isMp4 = in_array(strtolower(FileExtension::of($output)), VideoContainers::MP4_FAMILY, true);
        $crossed = self::tracksWithLinesAtCuts($streams, $from, $to, $isMp4);
        $lines = TempDirectoryNames::besideWaiting($output, '-lines.mkv');
        if ($crossed !== []) {
            $files->record($lines);
        }
        $video = $this->writeVideo($source, $plan, $from, $to, $output, $files->record(...), $crossed === [] ? [] : self::linesOutput($plan, $from, $to, $crossed, $lines));
        if ($video->isFailure()) {
            return $video;
        }
        ['list' => $list, 'pieces' => $pieces, 'early' => $early, 'shift' => $shift] = $video->getValue();
        $tracks = $isMp4 ? $output : TempDirectoryNames::besideWaiting($output, '-tracks.mkv');
        $pictures = $isMp4 && $crossed !== [] ? $this->linesAtCuts->vobSubPictures($lines, self::linesFrom($plan, $from, $early, $crossed))->log($this->resultHandler, __METHOD__) : Result::successWithArray([]);
        if ($pictures->isFailure()) {
            return $pictures;
        }
        $shown = [];
        foreach ($pictures->getValue() as $position => $picture) {
            $shown[$crossed[$position]['place']] = $picture;
        }
        $command = $isMp4
            ? $this->partCommand($source, $plan, $from, $to, $streams, $list, $output, $early, array_keys($shown))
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
            $files->discard($list, $lines, ...$pieces);
            $drawn = $copied->isFailure() ? $copied : $this->drawnFromTheCut($output, $shown);

            $starts = $drawn->isFailure() ? $drawn : $this->startsAsPlanned($output, $plan, $from, $to);

            return $starts->isFailure() ? $starts : $this->mp4EndsAsPlanned($source, $output, $plan, $from, $to);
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
        $atCuts = $crossed === [] ? Result::successWithArray([]) : $this->linesAtCuts($plan, $from, $to, $crossed, $lines, $tracks, $early);
        if ($atCuts->isFailure()) {
            return $atCuts;
        }
        $setsFromTheFrames = in_array(strtolower(FileExtension::of($output)), VideoContainers::TRANSPORT_STREAM, true);
        $merged = $this->merge->merge($tracks, $picture, $number->getValue(), $output, $setsFromTheFrames, $atCuts->getValue())->log($this->resultHandler, __METHOD__);
        $files->discard($tracks, $picture, $lines);

        $starts = $merged->isFailure() ? $merged : $this->startsAsPlanned($output, $plan, $from, $to);
        if ($starts->isFailure() || $merged->isFailure()) {
            return $starts;
        }
        $end = $this->merge->packetsFrom($output, $merged->getValue())->log($this->resultHandler, __METHOD__);
        if ($end->isFailure()) {
            return Result::commandFailure('Could not read the end of a part')->withCause($end);
        }
        ['video' => $pictures, 'audio' => $sound, 'lines' => $shownLines] = $end->getValue();
        $begin = self::beginning($plan, $from, $early);
        $length = $to === null ? null : $plan->points[$to]->frame + $plan->start - $begin;
        foreach ($length === null ? [] : $shownLines as [$time, $lasts]) {
            if ($time + ($lasts ?? 0.0) > $length + self::SAME_TIME) {
                return Result::commandFailure(sprintf('A subtitle line of the part that starts at %.3F seconds runs past its end', $plan->startOf($from)->frame ?? 0.0));
            }
        }
        foreach ($atCuts->getValue() as ['time' => $time]) {
            if ($time > 0 && !array_any($shownLines, static fn(array $line): bool => abs($line[0] - $time / 1000) < 0.0005)) {
                return Result::commandFailure(sprintf('The part that starts at %.3F seconds lacks the packet that clears a subtitle picture at its end', $plan->startOf($from)->frame ?? 0.0));
            }
        }

        // The times of the video in the pieces are `$shift` from the source's, as writeVideo() says.
        return $this->endsAsPlanned(
            $source,
            $plan,
            $from,
            $to,
            array_map(static fn(float $time): float => $time + $begin - $shift, $pictures),
            array_map(static fn(array $times): array => array_map(static fn(float $time): float => $time + $begin, $times), $sound),
        );
    }

    /**
     * The subtitle tracks whose lines at the part's cuts are written by {@see SubtitleLinesAtCuts}, each with
     * its place among the subtitle tracks of the part. A line of text or a VobSub picture can run into the
     * part from before the cut that starts it, and a PGS or a DVB picture can also stay on the screen at the cut that
     * ends it. An ARIB caption is drawn from the packets before it in a way of its own, so that track is
     * copied as it is. FFmpeg starts the lines of an MP4 at the
     * cut itself, as {@see mp4Lines()} says, but for VobSub pictures.
     *
     * @param list<array<string, mixed>> $streams
     * @return list<array{index: int, place: int, codec: string, tick: float}>
     */
    private static function tracksWithLinesAtCuts(array $streams, ?int $from, ?int $to, bool $isMp4): array
    {
        $tracks = [];
        $place = 0;
        foreach ($streams as $position => $stream) {
            if (($stream['codec_type'] ?? null) !== 'subtitle') {
                continue;
            }
            $codec = Cast::toString($stream['codec_name'] ?? '');
            $isCrossed = match (true) {
                $isMp4 => $from !== null && $codec === SubtitleLinesAtCuts::VOBSUB,
                in_array($codec, SubtitleLinesAtCuts::WITHOUT_LENGTH, true) => $from !== null || $to !== null,
                default => $from !== null && $codec !== 'arib_caption',
            };
            if ($isCrossed) {
                $tick = preg_match('~^([1-9]\d*)/([1-9]\d*)$~', Cast::toString($stream['time_base'] ?? ''), $parts) === 1 ? (int) $parts[1] / (int) $parts[2] : 0.001;
                $tracks[] = ['index' => Cast::toIntOrNull($stream['index'] ?? null) ?? $position, 'place' => $place, 'codec' => $codec, 'tick' => $tick];
            }
            $place++;
        }

        return $tracks;
    }

    /**
     * The options that write those tracks to `$output` beside the copy of the video, which reads the whole
     * file, with the times {@see SubtitleLinesAtCuts} reads. A track of text or of VobSub pictures is
     * written up to the cut that starts the part, and a PGS or a DVB track up to the one that ends it.
     *
     * @param list<array{index: int, place: int, codec: string, tick: float}> $tracks
     * @return list<string>
     */
    private static function linesOutput(ExactCutPlan $plan, ?int $from, ?int $to, array $tracks, string $output): array
    {
        $cutAt = static fn(?int $cut): ?float => $cut === null ? null : $plan->points[$cut]->frame + $plan->start + self::SAME_TIME;

        // A little past the cut, because the times written tell which packet starts before it.
        return SubtitleLinesAtCuts::fileOptions(array_map(static fn(array $track): array => [
            'index' => $track['index'],
            'until' => $cutAt(in_array($track['codec'], SubtitleLinesAtCuts::WITHOUT_LENGTH, true) ? $to : $from),
        ], $tracks), $plan->formatStart, $output);
    }

    /**
     * The clusters with the lines at the part's cuts, for the tracks as `$tracksPath` numbers them.
     *
     * @param list<array{index: int, place: int, codec: string, tick: float}> $crossed
     * @return Result<list<array{time: int, bytes: string}>>
     */
    private function linesAtCuts(ExactCutPlan $plan, ?int $from, ?int $to, array $crossed, string $lines, string $tracksPath, float $early): Result
    {
        $numbers = $this->merge->subtitleTrackNumbers($tracksPath)->log($this->resultHandler, __METHOD__);
        if ($numbers->isFailure()) {
            return $numbers;
        }
        $tracks = [];
        foreach (self::linesFrom($plan, $from, $early, $crossed) as $track) {
            $number = $numbers->getValue()[$track['number'] - 1] ?? null;
            if ($number === null) {
                return Result::logicFailure('The working file of a part lacks a subtitle track of the source');
            }
            $tracks[] = ['number' => $number, 'codec' => $track['codec'], 'from' => $track['from']];
        }

        return $this->linesAtCuts->clusters(
            $lines,
            $tracks,
            self::beginning($plan, $from, $early) - $plan->formatStart,
            $to === null ? null : $plan->points[$to]->frame + $plan->start - $plan->formatStart,
        )->log($this->resultHandler, __METHOD__);
    }

    /**
     * Those tracks with the time the part takes their packets from, in seconds from the start of the file.
     * FFmpeg leaves out what starts before the cut, which it rounds to a tick of the track. A track's
     * number is its place among the subtitle tracks, from 1.
     *
     * @param list<array{index: int, place: int, codec: string, tick: float}> $crossed
     * @return list<array{number: int, codec: string, from: float|null}>
     */
    private static function linesFrom(ExactCutPlan $plan, ?int $from, float $early, array $crossed): array
    {
        $begin = self::beginning($plan, $from, $early);

        return array_map(static fn(array $track): array => [
            'number' => $track['place'] + 1,
            'codec' => $track['codec'],
            'from' => $from === null ? null : round($begin / $track['tick']) * $track['tick'] - $plan->formatStart,
        ], $crossed);
    }

    /**
     * Gives each VobSub picture an MP4 part starts with, by the place of its track among the subtitle
     * tracks, the time it is cleared at counted from the cut. The part holds it as the source does,
     * in as many bytes, so it is changed where it stands.
     *
     * @param array<int, array{was: string, becomes: string}> $pictures
     * @return Result<null>
     */
    private function drawnFromTheCut(string $path, array $pictures): Result
    {
        foreach ($pictures as $place => ['was' => $was, 'becomes' => $becomes]) {
            $ran = $this->runner->run($this->toolPaths->commandLine(ExternalTool::Ffprobe)
                ->with('-v', 'error', '-select_streams', 's:' . $place, '-read_intervals', '%+#1', '-show_entries', 'packet=pos', '-of', 'csv=p=0', $path), logDebug: false)
                ->log($this->resultHandler, __METHOD__);
            $at = Cast::toIntOrNull(rtrim(trim($this->runner->stdout()), ','));
            $this->runner->clearOutput();
            if ($ran->isFailure()) {
                return Result::commandFailure('Could not read the subtitle picture at the cut in a part')->withCause($ran);
            }
            if ($at === null) {
                return Result::commandFailure('FFprobe named no place of the subtitle picture at the cut in a part');
            }
            $replaced = $this->linesAtCuts->replace($path, $at, $was, $becomes)->log($this->resultHandler, __METHOD__);
            if ($replaced->isFailure()) {
                return $replaced;
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * Fails when the part at `$path` does not start with the frames re-encoded from its cut to the next
     * keyframe and then that keyframe. FFmpeg ends with no error when it leaves a packet out, and the
     * part then lacks the seconds after the cut, so its first packets are read before it is kept.
     *
     * @return Result<null>
     */
    private function startsAsPlanned(string $path, ExactCutPlan $plan, ?int $from, ?int $to): Result
    {
        $start = $plan->startOf($from);
        if ($start === null) {
            return Result::success('', LogLevel::Debug);
        }
        $head = $plan->headSeconds($from, $to);
        $wanted = $plan->headFrames($from, $to) ?? 0;
        $read = $this->ffprobe->videoPackets($path, null, $head + self::READ_PAST_HEAD)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::commandFailure('Could not read the start of a part')->withCause($read);
        }
        // FFprobe gives a video of a frame or two the start of the whole file, which is that of its sound, so
        // the times are counted from the first picture itself.
        $packets = $read->getValue()['packets'];
        $first = self::latest(array_map(static fn(array $packet): float => -$packet[0], $packets)) ?? 0.0;
        $packets = array_map(static fn(array $packet): array => [$packet[0] + $first, $packet[1]], $packets);
        $frames = count(array_filter($packets, static fn(array $packet): bool => $packet[0] < $head - self::BEFORE_FRAME));
        $keyframes = array_map(static fn(array $packet): float => $packet[0], array_filter($packets, static fn(array $packet): bool => $packet[1]));
        $startsOn = array_any($keyframes, static fn(float $time): bool => abs($time) <= self::SAME_TIME);
        $goesOnFrom = $plan->isReencodedWhole($from, $to) || array_any($keyframes, static fn(float $time): bool => abs($time - $head) <= self::SAME_TIME);
        if ($frames === $wanted && $startsOn && $goesOnFrom) {
            return Result::success('', LogLevel::Debug);
        }

        return Result::commandFailure(sprintf(
            'The part that starts at %.3F seconds holds %s before its next keyframe in place of %s',
            $start->frame,
            $goesOnFrom ? CountFormatter::withNoun($frames, 'frame', 'frames') : 'no such keyframe and ' . CountFormatter::withNoun($frames, 'frame', 'frames'),
            CountFormatter::format($wanted),
        ));
    }

    /**
     * Whether an MP4 part ends as planned. Its first picture tells how far its times are from the source's,
     * because FFmpeg moves the tracks of a part that starts at a cut together, so that none starts below
     * zero. The first part keeps the source's times.
     *
     * @return Result<null>
     */
    private function mp4EndsAsPlanned(string $source, string $path, ExactCutPlan $plan, ?int $from, ?int $to): Result
    {
        $timing = $this->ffprobe->videoTiming($path)->log($this->resultHandler, __METHOD__);
        if ($timing->isFailure()) {
            return Result::commandFailure('Could not read the end of a part')->withCause($timing);
        }
        $begin = $from === null ? self::beginning($plan, null, 0.0) : $plan->points[$from]->frame + $plan->start - $timing->getValue()['start'];
        $end = $to === null ? $plan->formatEnd : $plan->points[$to]->frame + $plan->start;
        if ($end === null) {
            return Result::success('', LogLevel::Debug);
        }
        $read = $this->ffprobe->pictureAndSoundPackets($path, max(0.0, $end - $begin - 2 * self::READ_BEFORE_END))->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::commandFailure('Could not read the end of a part')->withCause($read);
        }
        ['video' => $video, 'audio' => $audio] = $read->getValue();

        return $this->endsAsPlanned(
            $source,
            $plan,
            $from,
            $to,
            self::timesOf($video, $read->getValue()['packets'], $begin),
            array_map(static fn(int $track): array => self::timesOf($track, $read->getValue()['packets'], $begin), $audio),
        );
    }

    /**
     * Fails when a part does not end as the plan says. A part that ends at a cut ends with the frames of the
     * last second before it, the re-encoded ones included, and with none past it. The last part shows as late a
     * picture as the source does. In both, each sound track has a packet as late as the source has one there, and none
     * starts past the cut. FFmpeg ends with no error when it leaves a packet out, so the pictures before the
     * next cut would go missing unnoticed.
     *
     * The source is read near the end of the part alone, and a track it holds no packet of there is not compared.
     *
     * @param list<float> $pictures The times of the part's last pictures, in the source's own times.
     * @param list<list<float>> $sound Those of the last packets of each of its sound tracks.
     * @return Result<null>
     */
    private function endsAsPlanned(string $source, ExactCutPlan $plan, ?int $from, ?int $to, array $pictures, array $sound): Result
    {
        $point = $to === null ? null : $plan->points[$to];
        $end = $point === null ? $plan->formatEnd : $point->frame + $plan->start;
        if ($end === null) {
            return Result::success('', LogLevel::Debug);
        }
        $startsAt = $plan->startOf($from)->frame ?? 0.0;
        if ($point !== null && $point->lastFrames !== []) {
            $wanted = array_values(array_filter($point->lastFrames, static fn(float $time): bool => $from === null || $time >= $startsAt - self::BEFORE_FRAME));
            $held = array_values(array_filter(array_map(static fn(float $time): float => $time - $plan->start, $pictures), static fn(float $time): bool => $time >= ($wanted[0] ?? $startsAt) - self::SAME_TIME));
            sort($held);
            $isSame = count($held) === count($wanted) && array_all($wanted, static fn(float $time, int $position): bool => abs($held[$position] - $time) <= self::SAME_TIME);
            if (!$isSame) {
                return Result::commandFailure(sprintf(
                    'The part that starts at %.3F seconds holds %s in place of the %s of its last second, up to the cut at %.3F seconds',
                    $startsAt,
                    CountFormatter::withNoun(count($held), 'frame', 'frames'),
                    CountFormatter::format(count($wanted)),
                    $point->frame,
                ));
            }
        }
        $read = $this->ffprobe->pictureAndSoundPackets($source, max($plan->formatStart, $end - self::READ_BEFORE_END), $point === null ? null : $end + self::READ_PAST_END)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::commandFailure('Could not read the end of a part in the source')->withCause($read);
        }
        ['video' => $video, 'audio' => $audio, 'packets' => $packets] = $read->getValue();
        $lastPicture = $point === null ? self::latest(self::timesOf($video, $packets)) : null;
        if ($lastPicture !== null && (self::latest($pictures) ?? 0.0) < $lastPicture - self::SAME_TIME) {
            return Result::commandFailure(sprintf('The part that starts at %.3F seconds ends before the last picture of the file, at %.3F seconds', $startsAt, $lastPicture - $plan->start));
        }
        foreach ($audio as $position => $track) {
            // A packet that starts within a thousandth or two of the cut can be on either side of it.
            $before = self::latest(array_filter(self::timesOf($track, $packets), static fn(float $time): bool => $point === null || $time < $end - self::BEFORE_FRAME));
            $last = self::latest($sound[$position] ?? []);
            if (($before !== null && ($last ?? -INF) < $before - self::SAME_TIME) || ($point !== null && $last !== null && $last > $end + self::SAME_TIME)) {
                return Result::commandFailure(sprintf(
                    'The sound of audio track %d in the part that starts at %.3F seconds ends %s, in place of %.3F seconds',
                    $position + 1,
                    $startsAt,
                    $last === null ? 'before its last seconds' : sprintf('at %.3F seconds', $last - $plan->start),
                    ($before ?? $end) - $plan->start,
                ));
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * The times of the packets of one track, `$moved` seconds later than they are.
     *
     * @param list<array{int, float, bool}> $packets
     * @return list<float>
     */
    private static function timesOf(?int $track, array $packets, float $moved = 0.0): array
    {
        $times = [];
        foreach ($packets as [$index, $time]) {
            if ($index === $track) {
                $times[] = $time + $moved;
            }
        }

        return $times;
    }

    /** @param array<int, float> $times */
    private static function latest(array $times): ?float
    {
        return $times === [] ? null : max($times);
    }

    /**
     * Writes the video of the part between cut `$from` and cut `$to` of the plan, where null is the
     * start or the end of the file, as pieces named beside the waiting name `$beside`, and the list of
     * the pieces in order, which FFmpeg's `concatf` protocol reads. Each name written is given to `$written`
     * before FFmpeg writes it, so a stopped run cleans it up. `early` is how far before its cut the first
     * frame stands in the pieces, in seconds and below zero, or 0, because a cut is known to the
     * thousandth and a frame of a rate such as 23.976 stands between two of them. `shift` is how far the
     * times of the video in the pieces are from FFprobe's.
     *
     * A part between two keyframes, or after the last one, holds no frame a copy can start on, so it is
     * re-encoded whole, as the frames after a cut are.
     *
     * `$besides` holds the options of one more output, which is written with the copy of the video, or by
     * a command of its own for a part of which nothing is copied.
     *
     * @param callable(string): void $written
     * @param list<string> $besides
     * @return Result<array{list: string, pieces: list<string>, early: float, shift: float}>
     */
    public function writeVideo(string $source, ExactCutPlan $plan, ?int $from, ?int $to, string $beside, callable $written, array $besides = []): Result
    {
        $start = $plan->startOf($from);
        $end = $to === null ? null : $plan->points[$to];
        $copyFrom = $start?->nextKeyframe;
        $whole = $plan->isReencodedWhole($from, $to);
        $headFrames = $plan->headFrames($from, $to);
        if ($headFrames === null) {
            return Result::logicFailure('The part holds no keyframe, and how many frames it holds is not known');
        }
        $pieces = [];
        $copy = null;
        $shift = 0.0;
        if (!$whole) {
            $copy = TempDirectoryNames::besideWaiting($beside, '-copy.ts');
            $written($copy);
            $copied = $this->run($this->copyCommand($source, $plan, $copyFrom, $end?->tailFrom, $copy)->withAll($besides), 'Could not copy the video between the cuts');
            if ($copied->isFailure()) {
                return $copied;
            }
            // FFmpeg's copy can read a file's times a little apart from ffprobe's, so each re-encoded
            // piece takes its times from the copied piece beside it. The copy of the first part starts
            // on the file's first packet, whose time is the file's own.
            $expected = ($copyFrom ?? ($this->firstPacketTime($source) ?? $plan->start) - $plan->start) + self::OFFSET;
            $shown = $this->firstPacketTime($copy);
            $shift = $shown === null ? 0.0 : $shown - $expected;
        } elseif ($besides !== []) {
            $read = $this->run($this->toolPaths->commandLine(ExternalTool::Ffmpeg)->with('-y', '-copyts', '-i', $source)->withAll($besides), 'Could not copy the subtitle lines at the cuts');
            if ($read->isFailure()) {
                return $read;
            }
        }
        if ($start !== null && $headFrames > 0) {
            $head = TempDirectoryNames::besideWaiting($beside, '-head.ts');
            $written($head);
            $encoded = $this->encode($source, $plan, $start->frame, $whole && $end !== null ? $end->frame : $start->nextKeyframe, $headFrames, $start->keyframeBefore, $shift, $head, $whole ? 'Could not re-encode the video of a part that holds no keyframe' : 'Could not re-encode the video from the cut to the next keyframe');
            if ($encoded->isFailure()) {
                return $encoded;
            }
            $pieces[] = $head;
        }
        if ($copy !== null) {
            $pieces[] = $copy;
        }
        if ($end !== null && $end->tailFrames > 0 && !$whole) {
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

        return Result::successWithArray(['list' => $list, 'pieces' => $pieces, 'early' => min(0.0, $shift), 'shift' => $shift]);
    }

    /**
     * The command that writes an MP4, M4V, or MOV part to `$output`: every track of the source but its
     * video copied between the two cuts, and the video from the pieces in `$list`, each track where the
     * source has it. The output stays the last argument, so the caller can add what a part needs besides.
     *
     * An encoder can write the first sound packet of a file a little before zero, and the file's edit list
     * then hides only what of it stands there. The first part keeps such a packet at its own time, so its
     * edit list hides as much, and leaves out a packet that is hidden whole. A subtitle line that is shown
     * at the cut starts at it, for as long as it had left. FFmpeg reads that line whatever its length,
     * because it seeks each track of an MP4 to the sample shown at the time it is asked for.
     *
     * @param list<array<string, mixed>> $streams The source's streams, as ffprobe reports them.
     * @param float $early How far before the cut the part starts, as {@see writeVideo()} gives it.
     * @param list<int> $shownPictures The places, among the subtitle tracks, of the VobSub tracks with a picture shown at the cut.
     */
    public function partCommand(string $source, ExactCutPlan $plan, ?int $from, ?int $to, array $streams, string $list, string $output, float $early = 0.0, array $shownPictures = []): CommandLine
    {
        $videoIndex = Cast::toInt($plan->stream['index'] ?? 0);
        $command = $this->withSource($this->toolPaths->commandLine(ExternalTool::Ffmpeg)->with('-y', '-copyts'), $source, $plan, $from, $early);
        $command = $this->withPieces($command, $plan, $from, $list, $early);
        foreach (self::indexes($streams) as $index) {
            $command = $command->with('-map', $index === $videoIndex ? '1:v:0' : '0:' . $index);
        }
        $command = $command->withAll(self::tagsOf($streams, $videoIndex, 'v:0'))->with('-map_chapters', '-1', '-c', 'copy')->withAll(self::FROM_THE_CUT_ON)
            ->withWhen($from === null && self::has('audio', $streams), '-copypriorss:a', '1', '-bsf:a', "noise=drop='lt(pts\,0)*lte(pts+duration\,0)'");
        // The re-encoded pictures and the copied ones each carry the settings they are decoded with. FFmpeg 9.1
        // takes those out of an H.265 video tagged `hvc1` as it writes the pieces into an MP4, and every copied picture then broke, as
        // a lab guest measured. This tag keeps them, and the copy the caller makes gives the part its own.
        if (Cast::toString($plan->stream['codec_name'] ?? '') === 'hevc') {
            $command = $command->with('-tag:v', 'hev1');
        }
        // FFmpeg writes the Dolby Vision record into an MP4 only when told to, as a lab guest measured.
        if (ExactCutEncoder::dolbyVisionProfile($plan->sideData) !== null) {
            $command = $command->with('-bsf:v', self::DOLBY_VISION_RECORD, '-strict', 'unofficial');
        }

        return $command->withAll(self::mp4Lines($plan, $from, $to, $streams, $early, $shownPictures))->with('-avoid_negative_ts', $from === null ? 'disabled' : 'make_zero', $output);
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
            ->withAll(self::tagsOf($streams, $videoIndex, $last))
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
     * start at zero together, and a packet of the other tracks before the cut is left out, but for a
     * subtitle line that is still shown at it. The first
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
        $end = self::endOf($plan, $from, $to, $early);

        return [...(self::has('subtitle', $streams) ? ['-bsf:s', sprintf("setts=duration='min(DURATION\,max(0\,%s/TB-PTS))'", $end)] : []), '-t', $end];
    }

    /**
     * The options that end an MP4 part at its next cut, as {@see length()} does, and that start a line
     * shown at the cut that starts the part at that cut. A VobSub picture whose sample reaches past the
     * cut can have been cleared before it, and is then left out.
     *
     * @param list<array<string, mixed>> $streams The source's streams, as ffprobe reports them.
     * @param list<int> $shownPictures
     * @return list<string>
     */
    private static function mp4Lines(ExactCutPlan $plan, ?int $from, ?int $to, array $streams, float $early, array $shownPictures): array
    {
        if ($from === null || !self::has('subtitle', $streams)) {
            return self::length($plan, $from, $to, $streams, $early);
        }
        $cleared = [];
        foreach (self::tracksWithLinesAtCuts($streams, $from, $to, true) as $track) {
            if (!in_array($track['place'], $shownPictures, true)) {
                array_push($cleared, '-copypriorss:s:' . $track['place'], '0');
            }
        }
        $end = $to === null ? null : self::endOf($plan, $from, $to, $early);

        return [
            '-copypriorss:s', '1', ...$cleared,
            '-bsf:s', SubtitleLinesAtCuts::mp4TextFilter($end),
            ...($end === null ? [] : ['-t', $end]),
        ];
    }

    /** How long the part from cut `$from` to cut `$to` is, in seconds as FFmpeg is given them. */
    private static function endOf(ExactCutPlan $plan, ?int $from, int $to, float $early): string
    {
        return self::seconds($plan->points[$to]->frame + $plan->start - self::beginning($plan, $from, $early));
    }

    /** @param list<array<string, mixed>> $streams */
    private static function has(string $type, array $streams): bool
    {
        return array_any($streams, static fn(array $stream): bool => ($stream['codec_type'] ?? null) === $type);
    }

    /**
     * The options that give the stream at `$track` of the output the tags of the source's stream `$index`, such as
     * its language and its title, but for those mkvmerge measured over the whole file.
     *
     * Each tag is said on its own, because one stream metadata map, even for the video alone, stops
     * FFmpeg copying the tags of every other stream. The sound and the subtitles of a part then lost
     * their languages and titles, and a font lost the type an MKV needs, so the part was refused.
     *
     * @param list<array<string, mixed>> $streams
     * @return list<string>
     */
    public static function tagsOf(array $streams, int $index, string $track): array
    {
        $options = [];
        foreach ($streams as $stream) {
            if (Cast::toIntOrNull($stream['index'] ?? null) !== $index || !is_array($stream['tags'] ?? null)) {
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
     * encoder of the file's codec, for Dolby Vision a libx265 that writes
     * it and the `dovi_rpu` filter, as FFmpeg 7.1 has, and for HDR10+ a libx265 that was built with it. The answer is kept for the FFmpeg it came from.
     * A time limit or a Stop that ends the question gives no answer about FFmpeg, so none is kept, and
     * the file's next command says what stopped it.
     *
     * @param array<string, array<string, mixed>> $sideData The HDR side data of the video by type.
     */
    private function unsupported(string $codec, array $sideData = []): ?string
    {
        $dolbyVision = ExactCutEncoder::dolbyVisionProfile($sideData) !== null;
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

        return $this->support[$key] ?? (isset($sideData[ExactCutEncoder::HDR10_PLUS]) && $this->hdr10Plus->isWritten() === false
            ? 'because the FFmpeg Tabularr runs cannot keep the HDR10+ metadata of this file in the seconds it re-encodes'
            : null);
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
        $metadata = $this->hdr10PlusOf($source, $plan, $from, $until, $frames, $keyframeBefore);
        if ($metadata->isFailure()) {
            return Result::commandFailure($failure)->withCause($metadata);
        }
        ['frames' => $originals, 'file' => $file] = $metadata->getValue();
        $ran = $this->run($this->encodeCommand($source, $plan, $from, $frames, $keyframeBefore, $shift, $output, $file), $failure);
        if ($file !== null) {
            $this->hdr10Plus->delete($file);
        }
        if ($ran->isFailure()) {
            return $ran;
        }
        $shown = self::shownTimes($this->runner->output());
        if ($file !== null) {
            $written = $this->hdr10Plus->readAll($output);
            $difference = $written->isFailure() ? 'their metadata could not be read' : Hdr10PlusFrames::difference($originals, $written->getValue());
            if ($difference !== null) {
                return Result::commandFailure($failure . ' with its HDR10+ metadata: ' . $difference);
            }
        }
        $times = array_map(static fn(float $time): float => $time - $plan->start, $shown);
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
     * The HDR10+ metadata of the frames {@see encode()} re-encodes and the file x265 reads it from, or none for a
     * video without it.
     *
     * @return Result<array{frames: list<array<string, list<string>>>, file: string|null}>
     */
    private function hdr10PlusOf(string $source, ExactCutPlan $plan, float $from, float $until, int $frames, float $keyframeBefore): Result
    {
        if (!isset($plan->sideData[ExactCutEncoder::HDR10_PLUS])) {
            return Result::successWithArray(['frames' => [], 'file' => null], '', LogLevel::Debug);
        }
        $seek = $keyframeBefore + $plan->start - self::SEEK_BEFORE_KEYFRAME;
        $read = $this->hdr10Plus->read($source, $seek <= $plan->formatStart ? null : $seek, $from + $plan->start, $until + $plan->start);
        if ($read->isFailure()) {
            return $read;
        }
        if (count($read->getValue()) !== $frames) {
            return Result::logicFailure(sprintf('FFprobe read the HDR10+ metadata of %d frames in place of %d', count($read->getValue()), $frames));
        }
        $file = $this->hdr10Plus->write($read->getValue());

        return $file->isFailure() ? $file : Result::successWithArray(['frames' => $read->getValue(), 'file' => $file->getValue()], '', LogLevel::Debug);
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
    private function encodeCommand(string $source, ExactCutPlan $plan, float $from, int $frames, float $keyframeBefore, float $shift, string $output, ?string $hdr10Plus = null): CommandLine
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
            ->withAll(ExactCutEncoder::arguments($plan->stream, $plan->sideData, $frames, $hdr10Plus))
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
