<?php

declare(strict_types=1);

namespace App\MediaProcessing\Conversion;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Services\UnreadSource;
use App\Streaming\Mp4VideoFrames;

/**
 * Makes sure that an MKV mkvmerge wrote of an MP4, M4V, or MOV file holds every frame of its video.
 *
 * mkvmerge 92 leaves out the frames of an H.265 video from its last keyframe on where another track of the
 * file, a subtitle or an audio track, ends before that keyframe, as the subtitles of a film do before its credits. It
 * ends with 0 and says nothing, and the audio keeps the length of the file right. It loses nothing of a video it
 * reads with no other track beside it, so a video that lacks frames is read again by itself and
 * takes the place of the short one, while every other track, the chapters, the tags, and the attachments stay
 * as mkvmerge wrote them. The frames are counted from the index of the source and from what mkvmerge
 * states of its own output, so no file is read whole for it.
 *
 * @phpstan-type WrittenVideo array{id: int, frames: ?int, start: ?int, properties: array<array-key, mixed>}
 */
class Mp4VideoEnd
{
    /** How far the first frame may stand from where it stood, in nanoseconds. A Matroska file holds its times in milliseconds. */
    private const int START_TOLERANCE_NS = 2_000_000;

    /** mkvmerge's option for each flag of a track, by the property it lists the flag as. */
    private const array FLAGS = [
        'default_track' => '--default-track-flag',
        'forced_track' => '--forced-display-flag',
        'enabled_track' => '--track-enabled-flag',
        'flag_hearing_impaired' => '--hearing-impaired-flag',
        'flag_visual_impaired' => '--visual-impaired-flag',
        'flag_original' => '--original-flag',
        'flag_commentary' => '--commentary-flag',
    ];

    public function __construct(
        private readonly Mp4VideoFrames $frames,
        private readonly MkvMergeProvider $mkvMerge,
        private readonly CommandRunner $runner,
        private readonly ToolPathResolver $toolPaths,
        private readonly OutputTempPathProvider $tempPaths,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The path of the MKV that holds every frame of the source: `$output`, or a second temp file that took its
     * place, and then `$output` is deleted. A source that is no MP4 is not checked. When frames
     * are missing that could not be put back, the failure has
     * {@see MkvConversionFailure::FramesMissing} as its reason and `$output` is still there.
     *
     * @param list<string> $trackOrder the `--track-order` the output was written with, as `0:2`, or none
     * @return Result<string>
     */
    public function kept(string $source, string $output, array $trackOrder = []): Result
    {
        $stated = $this->stated($source);
        if ($stated === []) {
            return Result::successWithString($output, '', LogLevel::Debug);
        }
        $written = $this->videosOf($output);
        if ($written->isFailure()) {
            return $written;
        }
        $videos = $written->getValue();
        $ids = null;
        if (count($stated) > 1) {
            $ids = $this->sourceIds($source, $trackOrder);
            if ($ids->isFailure()) {
                return $ids;
            }
            if (count($ids->getValue()) !== count($stated)) {
                return Result::successWithString($output, '', LogLevel::Debug);
            }
            $stated = array_map(static fn(int $place): array => $stated[$place], array_keys($ids->getValue()));
        }
        $short = self::shortVideos($stated, $videos);
        if ($short === []) {
            return Result::successWithString($output, '', LogLevel::Debug);
        }

        $ids ??= $this->sourceIds($source, $trackOrder);
        $rewritten = $ids->isFailure() ? $ids : $this->rewrite($source, $output, $videos, array_values($ids->getValue()), $short, $stated);
        if ($rewritten->isSuccess()) {
            $this->discard($output);

            return $rewritten;
        }
        $stop = WorkStops::in($rewritten);
        if ($stop !== null) {
            return WorkStops::mark($rewritten, $stop);
        }
        // An edit list that plays several parts leaves frames out on purpose, so the lengths decide there.
        $lost = array_filter($short, static fn(int $place): bool => !$stated[$place]['plays_parts']);

        return $lost === []
            ? Result::successWithString($output, '', LogLevel::Debug)
            : self::framesMissing(
                array_sum(array_map(static fn(int $place): int => $videos[$place]['frames'] ?? 0, $lost)),
                array_sum(array_map(static fn(int $place): int => $stated[$place]['frames'], $lost)),
            )->withCause($rewritten);
    }

    /**
     * How many seconds the edit list of an MP4 hides at the start of its video, which mkvmerge writes into an MKV
     * all the same, or 0 for a file that hides none and for one of another kind.
     */
    public function hiddenSeconds(string $path): float
    {
        return max([0.0, ...array_column($this->stated($path), 'hidden')]);
    }

    /**
     * How many frames of an H.265 video in an MP4 stand before its first keyframe, which no player shows and mkvmerge
     * leaves out of an MKV, or 0 for a file that starts on a keyframe and for one of another kind.
     */
    public function framesBeforeAKeyframe(string $path): int
    {
        return array_sum(array_column($this->stated($path), 'lead'));
    }

    /** What the row of an MKV made from the file says of those frames, or '' for a file without any. */
    public function leadNote(string $path): string
    {
        $frames = $this->framesBeforeAKeyframe($path);

        return $frames === 0 ? '' : sprintf(
            'The original does not start on a keyframe, so the MKV leaves out its first %s, which no player can show.',
            CountFormatter::withNoun($frames, 'frame', 'frames'),
        );
    }

    /** Whether the file is an MP4, M4V, or MOV with a video, whose frames {@see kept()} compares. */
    public function concerns(string $path): bool
    {
        return $this->stated($path) !== [];
    }

    /**
     * Whether a file joined from parts holds the frames of every part's video. The failure has
     * {@see MkvConversionFailure::FramesMissing} as its reason. A join of no MP4 is not checked here, and
     * neither is one with a part whose count is not known.
     *
     * @param list<string> $parts
     * @param list<array<array-key, mixed>> $identified mkvmerge's identification of each part
     * @return Result<null>
     */
    public function ofParts(array $parts, array $identified, string $joined): Result
    {
        $total = [];
        $hasMp4 = false;
        foreach ($parts as $index => $part) {
            $stated = $this->stated($part);
            $hasMp4 = $hasMp4 || $stated !== [];
            if (array_any($stated, static fn(array $video): bool => $video['plays_parts'])) {
                return Result::success('', LogLevel::Debug);
            }
            $frames = $stated === [] ? UnreadSource::videoFrames($identified[$index] ?? []) : array_column($stated, 'frames');
            if ($frames === [] || ($index > 0 && count($frames) !== count($total))) {
                return Result::success('', LogLevel::Debug);
            }
            foreach ($frames as $place => $count) {
                $total[$place] = ($total[$place] ?? 0) + $count;
            }
        }
        if (!$hasMp4) {
            return Result::success('', LogLevel::Debug);
        }
        $written = $this->videosOf($joined);
        if ($written->isFailure()) {
            return $written;
        }
        $videos = $written->getValue();
        if (count($videos) !== count($total) || array_any($videos, static fn(array $video): bool => $video['frames'] === null)) {
            return Result::success('', LogLevel::Debug);
        }
        $lost = array_filter(array_keys($videos), static fn(int $place): bool => $videos[$place]['frames'] < $total[$place]);

        return $lost === [] ? Result::success('', LogLevel::Debug) : self::framesMissing(
            array_sum(array_map(static fn(int $place): int => $videos[$place]['frames'] ?? 0, $lost)),
            array_sum(array_map(static fn(int $place): int => $total[$place], $lost)),
            ofParts: true,
        );
    }

    /**
     * The failure of a new file that lacks frames, whose second line says how many.
     *
     * @return Result<never>
     */
    private static function framesMissing(int $written, int $stated, bool $ofParts = false): Result
    {
        return Result::commandFailure(sprintf(
            "The new MKV does not hold the whole video\n%s missing. %s %s, and the new MKV has %s. %s",
            CountFormatter::withNoun($stated - $written, 'frame is', 'frames are'),
            $ofParts ? 'The parts together have' : 'The original has',
            CountFormatter::withNoun($stated, 'frame', 'frames'),
            CountFormatter::format($written),
            $ofParts ? 'The parts stay where they were.' : 'The original stays where it was.',
        ))->withFailureReason(MkvConversionFailure::FramesMissing)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The frames of each video track the source states, or none for a source that is no MP4 and for one
     * whose index cannot be read, which the log says.
     *
     * @return list<array{frames: int, plays_parts: bool, hidden: float, lead: int}>
     */
    private function stated(string $source): array
    {
        $read = $this->frames->of($source)->log($this->resultHandler, __METHOD__);

        return $read->isFailure() ? [] : array_values(array_filter($read->getValue(), static fn(array $video): bool => $video['frames'] > 0));
    }

    /**
     * The places of the videos that hold fewer frames than the source states. There is none where the
     * tracks do not line up, or where mkvmerge states no count.
     *
     * @param list<array{frames: int, plays_parts: bool, hidden: float, lead: int}> $stated
     * @param list<WrittenVideo> $videos
     * @return list<int>
     */
    private static function shortVideos(array $stated, array $videos): array
    {
        return count($stated) !== count($videos)
            ? []
            : array_values(array_filter(array_keys($videos), static fn(int $place): bool => $videos[$place]['frames'] !== null && $videos[$place]['frames'] < $stated[$place]['frames']));
    }

    /**
     * A new MKV with the videos at `$short` read from the source, each by itself, and all else from
     * `$output`. mkvmerge starts a file it reads at its own first frame, so each video is moved to where
     * `$output` has it, and a file whose video then stands anywhere else is not kept.
     *
     * @param list<WrittenVideo> $videos
     * @param list<int> $sourceIds
     * @param list<int> $short
     * @param list<array{frames: int, plays_parts: bool, hidden: float, lead: int}> $stated
     * @return Result<string>
     */
    private function rewrite(string $source, string $output, array $videos, array $sourceIds, array $short, array $stated): Result
    {
        $tracks = $this->trackIds($output);
        if ($tracks->isFailure()) {
            return $tracks;
        }
        $issued = $this->tempPaths->forSource($source, 'mkv')->log($this->resultHandler, __METHOD__);
        if ($issued->isFailure()) {
            return $issued;
        }
        $temp = $issued->getValue();
        $this->logger->info(
            'mkvmerge left out the end of the video, so the video is read again by itself: ' . LogText::path($source),
            LogCategory::forClass(self::class),
        );
        $replaced = array_map(static fn(int $place): int => $videos[$place]['id'], $short);
        $command = $this->toolPaths->commandLine(ExternalTool::MkvMerge)
            ->with('-o', $temp, '--video-tracks', '!' . implode(',', $replaced), $output);
        foreach ($short as $place) {
            $command = self::withVideo($command, $videos[$place], $sourceIds[$place] ?? 0)->with($source);
        }
        $order = array_map(static function (int $id) use ($replaced, $short, $sourceIds): string {
            $file = array_search($id, $replaced, true);

            return $file === false ? '0:' . $id : ($file + 1) . ':' . ($sourceIds[$short[$file]] ?? 0);
        }, $tracks->getValue());
        $ran = $this->runner->run($command->with('--track-order', implode(',', $order)))->log($this->resultHandler, __METHOD__);
        $checked = $ran->isFailureOrNoOp()
            ? Result::commandFailure('mkvmerge could not write the video again')->withCause($ran)
            : $this->checked($temp, $videos, $short, $stated, count($tracks->getValue()));
        if ($checked->isFailure()) {
            $this->discard($temp);

            return $checked;
        }

        return Result::successWithString($temp, 'The video was read again by itself.', LogLevel::Debug);
    }

    /**
     * The options that give a video read from the source again the time, title, language, and flags the
     * first MKV gave it, and that leave every other part of the source out.
     *
     * @param WrittenVideo $video
     */
    private static function withVideo(CommandLine $command, array $video, int $id): CommandLine
    {
        $properties = $video['properties'];
        $language = Cast::toString($properties['language_ietf'] ?? '');
        $language = $language === '' ? Cast::toString($properties['language'] ?? '') : $language;
        $command = $command
            ->with('--video-tracks', (string) $id, '--no-audio', '--no-subtitles', '--no-buttons', '--no-attachments', '--no-chapters', '--no-global-tags')
            ->with('--sync', $id . ':' . (int) round(($video['start'] ?? 0) / 1_000_000))
            ->with('--track-name', $id . ':' . Cast::toString($properties['track_name'] ?? ''))
            ->withWhen($language !== '', '--language', $id . ':' . $language);
        foreach (self::FLAGS as $property => $option) {
            if (isset($properties[$property])) {
                $command = $command->with($option, $id . ':' . (Cast::toBool($properties[$property]) ? '1' : '0'));
            }
        }

        return $command;
    }

    /**
     * Whether the second MKV has as many tracks as the first, each video starts where it did, and the
     * videos read again hold every frame, or more than before where the source's edit list plays parts.
     *
     * @param list<WrittenVideo> $before
     * @param list<int> $short
     * @param list<array{frames: int, plays_parts: bool, hidden: float, lead: int}> $stated
     * @return Result<null>
     */
    private function checked(string $temp, array $before, array $short, array $stated, int $trackCount): Result
    {
        $tracks = $this->trackIds($temp);
        $read = $tracks->isFailure() ? $tracks : $this->videosOf($temp);
        if ($read->isFailure()) {
            return $read;
        }
        $after = $read->getValue();
        if (count($tracks->getValue()) !== $trackCount || count($after) !== count($before)) {
            return Result::logicFailure('The video read again by itself did not go in with every track beside it.');
        }
        foreach ($short as $place) {
            $wanted = $stated[$place]['plays_parts'] ? ($before[$place]['frames'] ?? 0) + 1 : $stated[$place]['frames'];
            if (($after[$place]['frames'] ?? 0) < $wanted) {
                return Result::logicFailure('The video read again by itself holds ' . CountFormatter::withNoun($after[$place]['frames'] ?? 0, 'frame', 'frames') . '.');
            }
            if (abs(($after[$place]['start'] ?? 0) - ($before[$place]['start'] ?? 0)) > self::START_TOLERANCE_NS) {
                return Result::logicFailure('The video read again by itself does not start where it did.');
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * The videos of an MKV in its own order, with the frames and the first time mkvmerge states of each.
     *
     * @return Result<list<WrittenVideo>>
     */
    private function videosOf(string $path): Result
    {
        $read = $this->tracksOf($path);
        if ($read->isFailure()) {
            return $read;
        }
        $videos = [];
        foreach ($read->getValue() as $track) {
            if ($track['type'] === 'video') {
                $videos[] = [
                    'id' => $track['id'],
                    'frames' => Cast::toIntOrNull($track['properties']['tag_number_of_frames'] ?? null),
                    'start' => Cast::toIntOrNull($track['properties']['minimum_timestamp'] ?? null),
                    'properties' => $track['properties'],
                ];
            }
        }

        return Result::successWithArray($videos, '', LogLevel::Debug);
    }

    /** @return Result<list<int>> */
    private function trackIds(string $path): Result
    {
        $read = $this->tracksOf($path);

        return $read->isFailure() ? $read : Result::successWithArray(array_column($read->getValue(), 'id'), '', LogLevel::Debug);
    }

    /**
     * The id mkvmerge gives each video of the source, by its place in the source and in the order the
     * output holds them.
     *
     * @param list<string> $trackOrder
     * @return Result<array<int, int>>
     */
    private function sourceIds(string $source, array $trackOrder): Result
    {
        $read = $this->tracksOf($source);
        if ($read->isFailure()) {
            return $read;
        }
        $ids = array_column(array_filter($read->getValue(), static fn(array $track): bool => $track['type'] === 'video'), 'id');
        $placed = array_flip(array_map(static fn(string $selector): int => (int) substr((string) strrchr($selector, ':'), 1), $trackOrder));
        uasort($ids, static fn(int $a, int $b): int => ($placed[$a] ?? PHP_INT_MAX) <=> ($placed[$b] ?? PHP_INT_MAX));

        return Result::successWithArray($ids, '', LogLevel::Debug);
    }

    /** @return Result<list<array{id: int, type: string, properties: array<array-key, mixed>}>> */
    private function tracksOf(string $path): Result
    {
        $read = $this->mkvMerge->readFresh($path)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::commandFailure('Could not check whether the new MKV holds every frame of the video')->withCause($read);
        }
        $tracks = [];
        foreach (Cast::toList($read->getValue()['tracks'] ?? null) as $track) {
            $id = is_array($track) ? Cast::toIntOrNull($track['id'] ?? null) : null;
            if (is_array($track) && $id !== null) {
                $tracks[] = [
                    'id' => $id,
                    'type' => Cast::toString($track['type'] ?? ''),
                    'properties' => is_array($track['properties'] ?? null) ? $track['properties'] : [],
                ];
            }
        }

        return Result::successWithArray($tracks, '', LogLevel::Debug);
    }

    private function discard(string $temp): void
    {
        if (is_file(WindowsLongPath::forPhp($temp)) && !@unlink(WindowsLongPath::forPhp($temp))) {
            $this->logger->warning('Could not remove a temporary file: ' . LogText::path($temp), LogCategory::forClass(self::class));
        }
        $this->tempPaths->release($temp);
    }
}
