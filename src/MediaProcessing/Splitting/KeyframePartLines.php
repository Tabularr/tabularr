<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Config\SettingsRegistry;
use App\Core\Files\FileExtension;
use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;

/**
 * Gives a part of a split on keyframes the subtitle lines at its cuts as an exact part has them: a line
 * that runs across a cut ends at it in the part before and starts at it in the part after, for as
 * long as it had left, and a PGS or a DVB picture on the screen at a cut is cleared there.
 *
 * FFmpeg's segment muxer puts each packet into one part, so such a line was whole in the part before the
 * cut and missing from the part after it. The command that cuts reads every subtitle packet in any case, so it writes
 * them to a file beside the parts, and {@see SubtitleLinesAtCuts} makes the lines of a part from it.
 * {@see SplitPartWriter::writePart()} then copies the part once more with those in the place of its own,
 * and only a part that has such a line is copied again.
 *
 * An MP4 holds its text in a kind of track Matroska cannot, and its index finds the line shown at any
 * time, so that text is copied from the source for the part alone, as {@see ExactCutter} does.
 *
 * The times are counted from the first picture of the part, which is the keyframe FFmpeg started it on.
 */
class KeyframePartLines
{
    /** The kinds of subtitle, by FFmpeg's names, that are read from a Matroska file. An ARIB caption is copied as it is. */
    private const array IN_MATROSKA = ['subrip', 'ass', 'ssa', 'webvtt', SubtitleLinesAtCuts::VOBSUB, SubtitleLinesAtCuts::PGS, SubtitleLinesAtCuts::DVB];

    private const string MP4_TEXT = 'mov_text';

    /** How far from the start of a file its first keyframe is looked for, in seconds. */
    private const float FIRST_KEYFRAME_WITHIN = 15.0;

    /**
     * How long before the time the segment list gives a part its keyframe can stand, in seconds. FFmpeg moves the
     * file by as long as its first packet is decoded before zero, which is a few frames and a packet of
     * sound, and the list counts that too.
     */
    private const float LISTED_LATE = 1.0;

    /** An empty line of an MP4's text, which fills the time between two lines, holds only its length, in two bytes. */
    private const int EMPTY_TEXT_BYTES = 2;

    public function __construct(
        private readonly SubtitleLinesAtCuts $linesAtCuts,
        private readonly MatroskaVideoMerge $matroska,
        private readonly FfprobeClient $ffprobe,
        private readonly CommandRunner $runner,
        private readonly ToolPathResolver $toolPaths,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The options that have the command that cuts the file write its subtitles to `$output` too, or none
     * for a file without a track that is read from there.
     *
     * @param list<array<string, mixed>> $streams The source's streams, as ffprobe reports them.
     * @return list<string>
     */
    public static function options(array $streams, string $path, string $output): array
    {
        $tracks = self::inMatroska($streams, $path);

        // FFmpeg counts the times of the command that cuts from the start of the file.
        return $tracks === [] ? [] : SubtitleLinesAtCuts::fileOptions(array_map(static fn(array $track): array => ['index' => $track['index'], 'until' => null], $tracks), 0.0, $output);
    }

    /**
     * The times the source's MP4 text is shown at, by the index of its stream, which {@see ofPart()} takes.
     *
     * @param list<array<string, mixed>> $streams
     * @return Result<array<int, list<array{float, float}>>> The start and the end of each line, in seconds from the start of the file.
     */
    public function mp4Text(array $streams, string $path): Result
    {
        $tracks = self::textInMp4($streams, $path);
        if ($tracks === []) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $timing = $this->ffprobe->videoTiming($path)->log($this->resultHandler, __METHOD__);
        if ($timing->isFailure()) {
            return $timing;
        }
        $ran = $this->runner->run($this->toolPaths->commandLine(ExternalTool::Ffprobe)
            ->with('-v', 'error', '-select_streams', 's', '-show_entries', 'packet=stream_index,pts_time,duration_time,size', '-print_format', 'json', $path), timeoutSeconds: SettingsRegistry::TOOL_IDENTIFY_TIMEOUT_SECONDS)
            ->log($this->resultHandler, __METHOD__);
        $read = Json::decodeValue($this->runner->stdout(), $error);
        $this->runner->clearOutput();
        if ($ran->isFailure() || !is_array($read)) {
            return Result::commandFailure('ffprobe could not read the subtitle lines of ' . LogText::path($path))->withCause($ran);
        }
        $lines = array_fill_keys($tracks, []);
        foreach (is_array($read['packets'] ?? null) ? $read['packets'] : [] as $packet) {
            $index = is_array($packet) ? Cast::toIntOrNull($packet['stream_index'] ?? null) : null;
            if (is_array($packet) && $index !== null && isset($lines[$index]) && is_numeric($packet['pts_time'] ?? null) && is_numeric($packet['duration_time'] ?? null) && Cast::toInt($packet['size'] ?? 0) > self::EMPTY_TEXT_BYTES) {
                $start = (float) $packet['pts_time'] - $timing->getValue()['fileStart'];
                $lines[$index][] = [$start, $start + (float) $packet['duration_time']];
            }
        }

        return Result::successWithArray($lines, '', LogLevel::Debug);
    }

    /**
     * Where each part really starts in the source, in seconds from the start of the file, or null for the first
     * part and for one the list does not name.
     *
     * The segment list names a part's start a little late, 0.059 seconds in a file of H.264 with sound that a lab
     * guest measured, so the keyframe the part starts on is looked for in the source: the one with
     * as many bytes as the first picture of the part, or the last one before the time listed.
     *
     * @param list<float|null> $listed The start of each part as the list gives it.
     * @param list<string> $parts The files of the parts.
     * @return Result<list<float|null>>
     */
    public function starts(string $source, array $listed, array $parts): Result
    {
        $timing = $this->ffprobe->videoTiming($source)->log($this->resultHandler, __METHOD__);
        if ($timing->isFailure()) {
            return $timing;
        }
        $videoStart = $timing->getValue()['start'] - $timing->getValue()['fileStart'];
        $starts = [];
        foreach ($listed as $position => $time) {
            if ($position === 0 || $time === null || !isset($parts[$position])) {
                $starts[] = null;
                continue;
            }
            $at = $time - $videoStart;
            $near = $this->ffprobe->videoPackets($source, $at - self::LISTED_LATE, $at + 0.5)->log($this->resultHandler, __METHOD__);
            if ($near->isFailure()) {
                return Result::commandFailure('Could not read the keyframe a part starts on')->withCause($near);
            }
            $own = $this->ffprobe->videoPackets($parts[$position], null, 0.5)->log($this->resultHandler, __METHOD__);
            if ($own->isFailure()) {
                return Result::commandFailure('Could not read the first picture of a part')->withCause($own);
            }
            $bytes = $own->getValue()['places'][0][1] ?? null;
            $found = null;
            $same = null;
            foreach ($near->getValue()['packets'] as $index => [$shown, $isKeyframe]) {
                if ($isKeyframe && $shown <= $at + ExactCutPoint::SAME_FRAME && $shown >= $at - self::LISTED_LATE) {
                    $found = $shown;
                    $same = ($near->getValue()['places'][$index][1] ?? null) === $bytes ? $shown : $same;
                }
            }
            if ($found === null) {
                return Result::logicFailure('The keyframe a part starts on was not found in the file');
            }
            $starts[] = ($same ?? $found) + $videoStart;
        }

        return Result::successWithArray($starts, '', LogLevel::Debug);
    }

    /**
     * The subtitle tracks the part at `$part` takes from files of their own, or null when no line crosses
     * either of its cuts. The files are written beside it, and each name is recorded in `$files`.
     *
     * @param list<array<string, mixed>> $streams The source's streams, as ffprobe reports them.
     * @param string|null $lines The file {@see options()} had written, or null when there is none.
     * @param array<int, list<array{float, float}>> $mp4Text As {@see mp4Text()} gives it.
     * @param float|null $from Where the part starts in the source, in seconds from the start of the file, or null for the first part.
     * @param float|null $to Where the next part starts, or null for the last one.
     * @return Result<SplitPartLines|null>
     */
    public function ofPart(string $source, array $streams, ?string $lines, array $mp4Text, string $part, ?float $from, ?float $to, ExactCutFiles $files): Result
    {
        $crossesCut = static fn(array $line, ?float $cut): bool => $cut !== null && $line[0] < $cut - ExactCutPoint::SAME_FRAME && $line[1] > $cut + ExactCutPoint::SAME_FRAME;
        $textCrosses = array_any($mp4Text, static fn(array $track): bool => array_any($track, static fn(array $line): bool => $crossesCut($line, $from) || $crossesCut($line, $to)));
        $start = $from;
        if ($start === null) {
            $first = $this->firstPicture($source);
            if ($first->isFailure()) {
                return $first;
            }
            $start = $first->getValue()['after'];
        }
        $inMatroska = self::inMatroska($streams, $source);
        $read = array_map(
            static fn(array $track, int $position): array => ['number' => $position + 1, 'codec' => $track['codec'], 'from' => $from],
            $inMatroska,
            array_keys($inMatroska),
        );
        $crossed = $lines === null || $inMatroska === [] ? Result::successWithBool(false, '', LogLevel::Debug) : $this->linesAtCuts->isCrossed($lines, $read, $start, $to)->log($this->resultHandler, __METHOD__);
        if ($crossed->isFailure()) {
            return $crossed;
        }
        if (!$textCrosses && !$crossed->getValue()) {
            return Result::successWithNullableObject(null, SplitPartLines::class, '', LogLevel::Debug);
        }
        $written = $this->ffprobe->streamData($part, true)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return Result::commandFailure('Could not read the tracks of a part')->withCause($written);
        }
        $picture = $this->firstPicture($part);
        if ($picture->isFailure()) {
            return Result::commandFailure('Could not read the first picture of a part')->withCause($picture);
        }
        $placeOf = self::placesInPart($streams, $written->getValue());
        if ($placeOf === null) {
            return Result::logicFailure('A part does not hold the subtitle tracks of the file');
        }
        $taken = [];
        if ($lines !== null && $crossed->getValue()) {
            $path = TempDirectoryNames::besideWaiting($part, '-lines.mkv');
            $files->record($path);
            $saved = $this->matroska->withClusters($lines, $path, fn(\Closure $write): Result => $this->linesAtCuts->eachCluster($lines, $read, $start, $to, $write))->log($this->resultHandler, __METHOD__);
            if ($saved->isFailure()) {
                return $saved;
            }
            foreach ($inMatroska as $position => $track) {
                $taken[$track['index']] = ['path' => $path, 'stream' => $position];
            }
        }
        if ($textCrosses) {
            $path = TempDirectoryNames::besideWaiting($part, '-text.' . strtolower(FileExtension::of($source)));
            $files->record($path);
            $saved = $this->copyText($source, array_keys($mp4Text), $start, $to, $from === null, $path);
            if ($saved->isFailure()) {
                return $saved;
            }
            foreach (array_keys($mp4Text) as $position => $index) {
                $taken[$index] = ['path' => $path, 'stream' => $position];
            }
        }

        $tracks = [];
        $added = [];
        foreach ($streams as $stream) {
            $index = Cast::toInt($stream['index'] ?? 0);
            if (isset($taken[$index], $placeOf[$index])) {
                $tracks[$placeOf[$index]] = $taken[$index];
            } elseif (isset($taken[$index])) {
                $added[] = $taken[$index] + ['source' => $stream];
            }
        }

        return Result::successWithNullableObject(new SplitPartLines($tracks, max(0.0, $picture->getValue()['fileStart']), self::shownAt($picture->getValue()), $written->getValue(), $added), SplitPartLines::class, '', LogLevel::Debug);
    }

    /**
     * Copies the MP4 text shown between two times of the source, a line that crosses either cut from there or to there.
     *
     * @param list<int> $indexes
     * @return Result<null>
     */
    private function copyText(string $source, array $indexes, float $start, ?float $to, bool $isFirst, string $output): Result
    {
        $timing = $this->ffprobe->videoTiming($source)->log($this->resultHandler, __METHOD__);
        if ($timing->isFailure()) {
            return $timing;
        }
        $begin = $start + $timing->getValue()['fileStart'];
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)->with('-y', '-copyts')
            ->withAll($isFirst ? [] : ['-seek_timestamp', '1', '-ss', sprintf('%.6F', $begin)])->with('-itsoffset', sprintf('%.6F', -$begin), '-i', $source);
        foreach ($indexes as $index) {
            $command = $command->with('-map', '0:' . $index);
        }
        $end = $to === null ? null : sprintf('%.6F', $to - $start);
        $command = $command->with('-map_chapters', '-1', '-c', 'copy', '-copypriorss', '1', '-bsf:s', SubtitleLinesAtCuts::mp4TextFilter($end))
            ->withWhen($end !== null, '-t', (string) $end)->with('-avoid_negative_ts', 'disabled', $output);
        $ran = $this->runner->run($command)->log($this->resultHandler, __METHOD__);

        return $ran->isFailure() ? Result::commandFailure('Could not copy the subtitle lines of a part')->withCause($ran) : Result::success('', LogLevel::Debug);
    }

    /**
     * When the part at `$part` shows the picture it starts on, in seconds from its own start, which is where the
     * lines of a subtitle file beside it count from.
     *
     * @return Result<float>
     */
    public function pictureAt(string $part): Result
    {
        $picture = $this->firstPicture($part);

        return $picture->isFailure()
            ? Result::commandFailure('Could not read the first picture of a part')->withCause($picture)
            : Result::successWithFloat(self::shownAt($picture->getValue()), '', LogLevel::Debug);
    }

    /**
     * The time a part shows its first picture once it is moved to start at zero. The lead-in an encoder writes
     * before its sound gives a Matroska part a start below zero, which FFmpeg writes again as it is, so only a
     * part that starts later, as in a transport stream, is moved.
     *
     * @param array{fileStart: float, after: float} $picture As {@see firstPicture()} gives it.
     */
    private static function shownAt(array $picture): float
    {
        return $picture['fileStart'] + $picture['after'] - max(0.0, $picture['fileStart']);
    }

    /**
     * The start time of the file at `$path` in its own times, and how long after it its first keyframe is
     * shown, in seconds. A part starts on that keyframe, though a picture it shows before itself can come first.
     *
     * @return Result<array{fileStart: float, after: float}>
     */
    private function firstPicture(string $path): Result
    {
        $read = $this->ffprobe->videoPackets($path, null, self::FIRST_KEYFRAME_WITHIN)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        ['packets' => $packets, 'start' => $start, 'fileStart' => $fileStart] = $read->getValue();
        $keyframe = array_find($packets, static fn(array $packet): bool => $packet[1]);

        return $keyframe === null
            ? Result::logicFailure('No keyframe lies near the start of ' . LogText::path($path))
            : Result::successWithArray(['fileStart' => $fileStart, 'after' => $start + $keyframe[0] - $fileStart], '', LogLevel::Debug);
    }

    /**
     * The index in the part of each subtitle track of the source, by its index there, without those the part
     * lacks, or null when the part holds another. The part has them in the source's order, so each is
     * the next one of the same kind and language.
     *
     * @param list<array<string, mixed>> $streams
     * @param list<array<string, mixed>> $inPart
     * @return array<int, int>|null
     */
    private static function placesInPart(array $streams, array $inPart): ?array
    {
        $subtitles = static fn(array $of): array => array_values(array_filter($of, static fn(mixed $stream): bool => is_array($stream) && ($stream['codec_type'] ?? null) === 'subtitle'));
        $kind = static function (mixed $stream): string {
            $tags = is_array($stream) && is_array($stream['tags'] ?? null) ? $stream['tags'] : [];

            return Cast::toString(is_array($stream) ? $stream['codec_name'] ?? '' : '') . ' ' . Cast::toString($tags['language'] ?? 'und');
        };
        $left = $subtitles($inPart);
        $places = [];
        foreach ($subtitles($streams) as $stream) {
            if ($left !== [] && $kind($left[0]) === $kind($stream)) {
                $places[Cast::toInt(is_array($stream) ? $stream['index'] ?? 0 : 0)] = Cast::toInt(is_array($left[0]) ? $left[0]['index'] ?? 0 : 0);
                array_shift($left);
            }
        }

        return $left === [] ? $places : null;
    }

    /**
     * @param list<array<string, mixed>> $streams
     * @return list<array{index: int, codec: string}>
     */
    private static function inMatroska(array $streams, string $path): array
    {
        $tracks = [];
        foreach ($streams as $stream) {
            $codec = Cast::toString($stream['codec_name'] ?? '');
            if (($stream['codec_type'] ?? null) === 'subtitle' && in_array($codec, self::isMp4($path) ? [SubtitleLinesAtCuts::VOBSUB] : self::IN_MATROSKA, true)) {
                $tracks[] = ['index' => Cast::toInt($stream['index'] ?? 0), 'codec' => $codec];
            }
        }

        return $tracks;
    }

    /**
     * @param list<array<string, mixed>> $streams
     * @return list<int>
     */
    private static function textInMp4(array $streams, string $path): array
    {
        $indexes = [];
        foreach (self::isMp4($path) ? $streams : [] as $stream) {
            if (($stream['codec_type'] ?? null) === 'subtitle' && ($stream['codec_name'] ?? null) === self::MP4_TEXT) {
                $indexes[] = Cast::toInt($stream['index'] ?? 0);
            }
        }

        return $indexes;
    }

    private static function isMp4(string $path): bool
    {
        return in_array(strtolower(FileExtension::of($path)), VideoContainers::MP4_FAMILY, true);
    }
}
