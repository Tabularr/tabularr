<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Config\SettingsRegistry;
use App\Core\Files\FileExtension;
use App\Core\Files\FileRead;
use App\Core\Files\FileTransfer;
use App\Core\Files\LongNamePolicy;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRedactor;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\UnreadInput;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Services\FfmpegStreamMap;
use App\MediaProcessing\Pipeline\Services\MatroskaTrackProperties;
use App\MediaProcessing\Pipeline\Services\PartTimecode;

/**
 * Cuts a multi-episode media file into one file per episode, in the output temp directory.
 *
 * Given the cut points ({@see BlackScreenDetector} finds them) and the episodes
 * ({@see SplitEpisodeResolver} reads them off the identity chain), ffmpeg's segment muxer
 * cuts the file into `<source dir>/.tmp/` and each segment takes a temp name for its
 * episode. Nothing is installed here. The task moves the segments into place and archives
 * the original, at once or after the user accepts them, so a split that is held for review
 * and one that is not share every step up to the install.
 *
 * What the segment muxer leaves out of a part is added by {@see SplitPartWriter}, and the subtitle lines
 * that run across a cut are given to the parts on both sides of it by {@see KeyframePartLines}. FFmpeg gives
 * the timecode of a MOV to the first part alone and that of an MP4 to none, so each other part gets a {@see PartTimecode} of its own.
 *
 * A part that starts on a keyframe of an open group of pictures is cut without the pictures that keyframe shows
 * before itself, which {@see LeadingPictures} finds, because they would show broken.
 *
 * A stream copy starts each part on the first keyframe at or after its cut, so a part's start
 * and length come from the segment list ffmpeg writes beside the segments, which names where
 * each part really starts and ends. The cut time stands in only for a part the list misses.
 *
 * With an exact plan in {@see SplitOptions::$exact}, each part is written by itself instead, its
 * video from the pieces {@see ExactCutter} writes and every other track copied between its cuts,
 * so it starts and ends at them. An exact split that fails for a reason of its own, such as an
 * encoder that refuses the video, is logged and the file is cut as a stream copy cuts it, whose
 * segments carry no re-encoded seconds, so the caller tells the two apart. One that a time limit or a
 * Stop ended fails the split, because the cut that would follow would be stopped too.
 *
 * Holds no run state: everything that varies per run arrives in {@see SplitOptions}.
 *
 * It needs ffmpeg, located by {@see ToolPathResolver} from `tools.ffmpeg_path`, or off
 * $PATH when that is empty.
 */
final class MediaSplitter
{
    /** What the log says when the subtitle lines at the cuts could not be written. */
    private const string LINES_LOST = 'The subtitle lines that run across a cut could not be written, so each is whole in the part before the cut and missing from the part after it.';

    /** What the log says when a later part could not be given a timecode. */
    private const string TIMECODE_LOST = 'It has no timecode, because the copy that adds one could not be written.';

    /** What the log says when FFmpeg could not leave out the pictures a part cannot show. */
    private const string PICTURES_LEFT = 'The first pictures of a part can be broken, because FFmpeg could not leave out those that need a picture before the cut.';

    /** The segment list beside the segments, named after the same temp prefix. */
    private const string LIST_SUFFIX = '_segments.csv';

    /** The file of the source's subtitle packets beside the segments, named after the same temp prefix. */
    private const string LINES_SUFFIX = '_lines.mkv';

    public function __construct(
        private readonly SplitSegmentNamer      $splitSegmentNamer,
        private readonly CommandRunner          $execCommand,
        private readonly ResultHandler          $resultHandler,
        private readonly LoggerInterface        $logger,
        private readonly ToolPathResolver       $toolPaths,
        private readonly FileTransfer           $fileTransfer,
        private readonly OutputTempPathProvider $outputTemps,
        private readonly LongNamePolicy $namePolicy,
        private readonly SplitPartWriter $partWriter,
        private readonly ExactCutter $exactCutter,
        private readonly MatroskaTrackProperties $trackProperties,
        private readonly KeyframePartLines $partLines,
        private readonly LeadingPictures $leadingPictures,
    ) {}

    /**
     * Cut a media file at the given cut points, in seconds, into one temp file per episode.
     *
     * A split that cannot produce every episode produces none: the segments it did write are
     * deleted and the result says why.
     *
     * @param string $file Absolute path to the source file.
     * @param float[] $cutTimes Cut points in seconds, to the thousandth; zero values are skipped.
     * @param array<int|string, mixed> $episodes From SplitSegmentNamer::segmentsFor(), in episode order.
     * @param float $durationSeconds The source's runtime, which ends the last segment.
     * @param list<string> $sidecarSuffixes The suffixes of the subtitles each part gets beside it,
     *        such as `.en.srt`, which a long part name leaves room for.
     * @return Result<list<SplitSegment>>
     */
    public function cut(string $file, array $cutTimes, array $episodes, float $durationSeconds, SplitOptions $options, array $sidecarSuffixes = []): Result
    {
        if (!file_exists(WindowsLongPath::forPhp($file))) {
            return Result::fileNotFoundFailure('File not found: ' . LogText::path($file));
        }

        $finalPaths = [];
        $reserved = [];
        $ext = pathinfo($file, PATHINFO_EXTENSION);
        foreach ($episodes as $ep) {
            /** @var array<string, mixed> $ep */
            $requested = PathNormalizer::join(dirname($file), $this->splitSegmentNamer->epToString($ep) . '.' . $ext);
            $fitted = $this->namePolicy->fit($requested, $sidecarSuffixes)->log($this->resultHandler, __METHOD__);
            if ($fitted->isFailure()) {
                return $fitted;
            }
            $final = $fitted->getValue();
            $key = PathNormalizer::onDiskKey($final);
            if (isset($reserved[$key]) || PathNormalizer::equalsOnDisk($final, $file)) {
                return Result::fileSystemFailure('Split parts must have distinct names: ' . $final);
            }
            $reserved[$key] = true;
            $finalPaths[] = $final;
        }

        $read = $this->partWriter->read($file, $durationSeconds);
        if ($read->isFailure()) {
            return Result::commandFailure('Splitting failed: ' . $read->getMessage())->withCause($read);
        }
        $source = $read->getValue();
        try {
            return $this->cutSource($source, $cutTimes, $episodes, $finalPaths, $options, $sidecarSuffixes !== []);
        } finally {
            $this->partWriter->discard($source);
        }
    }

    /**
     * Asks, in a dry run, the question the cut asks before it writes the parts of a MOV, whether
     * they would lose a language QuickTime's table lacks, and writes nothing.
     *
     * @return Result<null>
     */
    public function checkInADryRun(string $file): Result
    {
        return $this->partWriter->checkInADryRun($file);
    }

    /**
     * @param float[] $cutTimes
     * @param array<int|string, mixed> $episodes
     * @param list<string> $finalPaths
     * @param bool $hasSubtitleFiles Whether the parts get subtitle files beside them, whose lines count from the picture each part starts on.
     * @return Result<list<SplitSegment>>
     */
    private function cutSource(SplitSource $source, array $cutTimes, array $episodes, array $finalPaths, SplitOptions $options, bool $hasSubtitleFiles): Result
    {
        $file = $source->path;
        $durationSeconds = $source->durationSeconds;
        // The anchor path is never written. It reserves a temp name, checks the free space
        // for a copy of the whole source, and names the segment template. An exact split writes the
        // video of one part at a time as pieces beside the parts, so it needs room for its largest
        // part once more.
        $exact = $options->exact !== null && $options->exact->refusal === null ? $options->exact : null;
        $size = FileRead::size($file);
        $pieces = $exact === null || $size->isFailure() ? 0 : $exact->largestPartBytes($size->getValue());
        $anchorResult = $this->outputTemps->forSource($file, pieceBytes: $pieces)->log($this->resultHandler, __METHOD__);
        if ($anchorResult->isFailure()) {
            return $anchorResult;
        }
        $anchor = $anchorResult->getValue();
        $ext = pathinfo($file, PATHINFO_EXTENSION);
        $prefix = PathNormalizer::join(dirname($anchor), pathinfo(TempDirectoryNames::withoutWaitingEnding($anchor), PATHINFO_FILENAME));
        // The segment muxer reads the output name as a pattern, so a literal percent sign in
        // the path is doubled. Each part and the list wait unread, as the anchor's name does.
        $template = str_replace('%', '%%', $prefix) . '_%03d.' . $ext . TempDirectoryNames::WAITING_ENDING;
        $listPath = $prefix . self::LIST_SUFFIX . TempDirectoryNames::WAITING_ENDING;
        // A split stopped while ffmpeg cuts ends before it cleans up, so every name ffmpeg may
        // write is recorded as an output of the source first, which the stop and the next run on
        // the file remove. Each is given back once it is renamed or deleted.
        $this->outputTemps->recordWritten($listPath, $file);
        for ($i = 0; $i <= count($episodes); $i++) {
            $this->outputTemps->recordWritten(self::writtenSegment($prefix, $ext, $i), $file);
        }

        // Each cut to the thousandth, as ffmpeg is given it. The task rounds a cut it found itself
        // down to a whole second, and a cut a person set arrives as the person set it.
        $cuts = array_values(array_map(
            static fn(float $t): float => round($t, 3),
            array_filter($cutTimes, static fn(float $t): bool => $t > 0.0),
        ));
        sort($cuts);

        // The segment muxer cuts each part at a keyframe, which a per-part copy with a seek
        // cannot do without losing the frames up to the next keyframe.
        // Timestamp-reset flags and "-map 0" keep the subtitles and every audio track.
        // A file whose edit list hides its first frames keeps its own times, below zero for those
        // frames, so FFmpeg writes part 1 an edit list that hides them too, and the cuts and the
        // segment list are counted from the file's first picture. Moved to start at zero, as every
        // other file is, the hidden frames showed and each time was later by as long as they last.
        $cmd = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-fflags', '+genpts')
            ->with('-i', $file)
            ->with('-map', '0')
            ->with('-f', 'segment')
            ->with('-reset_timestamps', '1')
            ->with('-avoid_negative_ts', $source->hidesFirstFrames ? 'disabled' : 'make_zero')
            ->with('-segment_atclocktime', '1')
            ->with('-segment_times', implode(',', array_map(self::seconds(...), $cuts)))
            ->with('-segment_list', $listPath)
            ->with('-segment_list_type', 'csv')
            ->with('-c', 'copy', $template);
        $prepared = $this->partWriter->prepareCut($cmd, $source);
        if ($prepared->isFailure()) {
            $this->discardWritten($prefix, $ext, count($episodes));
            $this->outputTemps->release($anchor);
            // The cause keeps a refusal, such as a language a MOV cannot hold, where the batch reads it.
            return Result::commandFailure('Splitting failed: ' . $prepared->getMessage(), $prepared->getLogLevel())->withCause($prepared);
        }
        $cmd = $prepared->getValue();

        if ($exact !== null) {
            $cut = $this->cutExactly($source, $exact, $prefix, $ext, $episodes, $finalPaths, $hasSubtitleFiles);
            if ($cut->isSuccess()) {
                $this->discardWritten($prefix, $ext, count($episodes));
                $this->outputTemps->release($anchor);

                return $cut;
            }
            if (WorkStops::in($cut) !== null) {
                // The keyframe cut would be stopped too, and Exact Cuts did not fail.
                $this->logger->info(NameMark::fromStars('*Exact Cuts* was stopped before it had cut the file.'));
                $this->discardWritten($prefix, $ext, count($episodes));
                $this->outputTemps->release($anchor);

                return Result::commandFailure('Splitting failed: ' . $cut->getMessage())->withCause($cut);
            }
            $this->logger->warning(NameMark::fromStars('*Exact Cuts* could not cut the file, so each part starts on the first keyframe at or after its cut.') . "\n" . $cut->getMessage());
            // What the exact cut left under a segment's name would take the place of a segment the
            // muxer does not write, and needs the room its segments go to.
            $this->deleteWritten($prefix, $ext, count($episodes));
        }

        if ($options->debug) {
            $this->logger->debug(CommandRedactor::redact($cmd->render()), LogChannel::COMMAND);
        }

        $files = new ExactCutFiles(
            fn(string $path) => $this->outputTemps->recordWritten($path, $file),
            $this->discardWorkingFile(...),
        );
        $streams = $this->ffprobeStreams($file);
        $linesPath = $prefix . self::LINES_SUFFIX . TempDirectoryNames::WAITING_ENDING;
        $lineOptions = $streams->isFailure() ? [] : KeyframePartLines::options($streams->getValue(), $file, $linesPath);
        if ($lineOptions !== []) {
            $files->record($linesPath);
        }
        $broken = $this->brokenAt($file, $cuts);
        $leaveOut = LeadingPictures::leaveOut(array_merge(...array_column($broken, 'lost')), $source->videoStart);
        $execResult = $this->runCut(FfmpegStreamMap::withOutputOptions($cmd, $leaveOut)->withAll($lineOptions));
        if ($execResult->isFailure() && ($lineOptions !== [] || $leaveOut !== []) && WorkStops::in($execResult) === null) {
            // The split goes on without the lines at its cuts, as for a disk that has room for the parts alone, and
            // with every picture, as for an FFmpeg whose filter does not leave one out.
            $this->logger->warning(($lineOptions === [] ? self::PICTURES_LEFT : self::LINES_LOST) . "\n" . $execResult->getMessage());
            $files->discardAll();
            $this->deleteWritten($prefix, $ext, count($episodes));
            $lineOptions = [];
            $leaveOut = [];
            $execResult = $this->runCut($cmd);
        }

        // A cut counts from the start of the video, and the segment list from the start of the file.
        $requested = [0.0, ...array_map(static fn(float $cut): float => $cut + $source->videoStart, $cuts)];
        $listed = $execResult->isFailure() ? [] : $this->readSegmentList($listPath);
        $parts = array_map(static fn(int $part): string => self::writtenSegment($prefix, $ext, $part), range(0, count($episodes) - 1));
        $startsOf = fn(): Result => $this->partLines->starts($file, array_map(static fn(int $part): ?float => $listed[$part][0] ?? null, array_keys($parts)), $parts);
        $starts = $leaveOut === [] || $execResult->isFailure() ? null : $startsOf();
        if ($starts !== null && !self::startsWhereExpected($starts, $broken, $source->videoStart)) {
            // Pictures were left out before a keyframe no part starts on, or it is not known that none were.
            $this->logger->debug('The parts do not start on the keyframes that were read, so the file is cut again with every picture.');
            $this->deleteWritten($prefix, $ext, count($episodes));
            $leaveOut = [];
            $starts = null;
            $execResult = $this->runCut($cmd->withAll($lineOptions));
            $listed = $execResult->isFailure() ? [] : $this->readSegmentList($listPath);
        }
        if ($execResult->isFailure()) {
            $files->discardAll();
            $this->discardWritten($prefix, $ext, count($episodes));
            $this->outputTemps->release($anchor);
            return Result::commandFailure('Splitting failed: ' . $execResult->getMessage())->withCause($execResult);
        }

        $text = $streams->isFailure() ? $streams : $this->partLines->mp4Text($streams->getValue(), $file);
        $hasLines = $lineOptions !== [] || $text->isFailure() || $text->getValue() !== [];
        $starts ??= !$hasLines && !$hasSubtitleFiles && $source->timecode === null ? Result::successWithArray([], '', LogLevel::Debug) : $startsOf();
        if ($hasSubtitleFiles && $starts->isFailure()) {
            $this->logger->notice("The subtitle files beside the parts can stand a tenth of a second early, because the picture each part starts on is not known.\n" . $starts->getMessage());
        }
        if ($source->timecode !== null && $starts->isFailure()) {
            $this->logger->warning("The parts after the first have no timecode, because the picture each part starts on is not known.\n" . $starts->getMessage());
        }
        $linesOf = function (int $position, string $written) use ($file, $streams, $text, $starts, $hasLines, $lineOptions, $linesPath, $files, $episodes): ?SplitPartLines {
            if (!$hasLines) {
                return null;
            }
            $lines = match (true) {
                $text->isFailure() => $text,
                $starts->isFailure() => $starts,
                $position > 0 && ($starts->getValue()[$position] ?? null) === null,
                $position < count($episodes) - 1 && ($starts->getValue()[$position + 1] ?? null) === null => Result::commandFailure('Where the part starts or ends is not known'),
                default => $this->partLines->ofPart($file, $streams->getValue(), $lineOptions === [] ? null : $linesPath, $text->getValue(), $written, $starts->getValue()[$position] ?? null, $starts->getValue()[$position + 1] ?? null, $files),
            };
            if ($lines->isFailure()) {
                $this->logger->warning(sprintf('Part %d: ', $position + 1) . self::LINES_LOST . "\n" . $lines->getMessage());
            }

            return $lines->isFailure() ? null : $lines->getValue();
        };
        $segments = [];
        $position = 0;
        foreach ($episodes as $ep) {
            /** @var array<string, mixed> $ep */
            $written = self::writtenSegment($prefix, $ext, $position);
            $final = $finalPaths[$position];
            $start = $listed[$position][0] ?? $requested[$position] ?? null;
            $end = $listed[$position][1] ?? $requested[$position + 1] ?? $durationSeconds;
            if ($start !== null && $position > 0) {
                $this->logger->debug(sprintf(
                    'Part %d: cut asked for at %.3f s, starts at %.3f s, %.3f s later.',
                    $position + 1,
                    $requested[$position] ?? 0.0,
                    $start,
                    $start - ($requested[$position] ?? 0.0),
                ));
            }
            $startsFile = $position === 0;
            $position++;

            if ($start === null || !is_file(WindowsLongPath::forPhp($written))) {
                $files->discardAll();
                $this->discard($segments);
                $this->discardWritten($prefix, $ext, count($episodes));
                $this->outputTemps->release($anchor);
                return Result::commandFailure(sprintf(
                    'ffmpeg wrote no segment for %s, so nothing was split.',
                    basename($final),
                ));
            }

            $lines = $linesOf($position - 1, $written);
            $keyframe = $starts->isFailure() ? null : $starts->getValue()[$position - 1] ?? null;
            $pictureAt = match (true) {
                $source->timecode === null => null,
                $position === 1            => $source->keepsItsTimecodeInTheFirstPart() ? null : 0.0,
                default                    => $keyframe === null ? null : $keyframe - $source->videoStart,
            };
            // Finished once, before a copy with the lines or the timecode that can fail and be made again without them.
            $adds = $lines !== null || $pictureAt !== null;
            $finished = !$adds ? null : $this->partWriter->finishPart($source, $written);
            $tempResult = match (true) {
                $finished === null => null,
                $finished->isFailure() => Result::commandFailure('Splitting failed: ' . $finished->getMessage())->withCause($finished),
                default => $this->writtenAgain($source, $written, $final, $start, $end, lines: $lines, isFinished: true, pictureAt: $pictureAt),
            };
            if ($tempResult !== null && $tempResult->isFailure() && $finished?->isSuccess() === true && WorkStops::in($tempResult) === null) {
                $lost = [...$lines === null ? [] : [self::LINES_LOST], ...$pictureAt === null ? [] : [self::TIMECODE_LOST]];
                $this->logger->warning(sprintf('Part %d: ', $position) . implode(' ', $lost) . "\n" . $tempResult->getMessage());
                $tempResult = null;
            }
            $tempResult ??= $source->needsASecondPass()
                ? $this->writtenAgain($source, $written, $final, $start, $end, isFinished: $adds)
                : $this->segmentTempFor($source, $written, $final, isFinished: $adds);
            if ($lines !== null) {
                $files->discard(...array_values(array_unique(array_column([...$lines->tracks, ...$lines->added], 'path'))));
            }
            if ($tempResult->isFailure()) {
                $files->discardAll();
                $this->discard($segments);
                $this->discardWritten($prefix, $ext, count($episodes));
                $this->outputTemps->release($anchor);
                return $tempResult;
            }

            // The segment was renamed to its part's temp, or written again and deleted. One that
            // could not be deleted stays recorded, for the next run on the source to remove.
            if (!self::stillOnDisk($written)) {
                $this->outputTemps->release($written);
            }
            $restored = $this->restoreProperties($source, $tempResult->getValue());
            if ($restored->isFailure()) {
                $files->discardAll();
                $this->discard($segments);
                $this->discardWritten($prefix, $ext, count($episodes));
                $this->outputTemps->release($anchor);
                return $restored;
            }
            $segments[] = new SplitSegment(
                $tempResult->getValue(),
                $final,
                $startsFile ? $start : max(0.0, $start - $source->videoStart),
                max(0.0, $end - $start),
                videoStart: $source->videoStart,
                keyframeInFile: $hasSubtitleFiles ? $keyframe : null,
                pictureAt: $hasSubtitleFiles && $keyframe !== null ? $this->shownAt($tempResult->getValue()) : 0.0,
                lostBefore: $leaveOut === [] || $position < 2 ? 0 : count($broken[$position - 2]['lost'] ?? []),
            );
        }

        $files->discardAll();
        // The list goes, and so does the extra segment ffmpeg may write past the last episode.
        $this->discardWritten($prefix, $ext, count($episodes), from: count($episodes));
        $this->outputTemps->release($anchor);

        return Result::successWithArray(
            $segments,
            'Split produced ' . CountFormatter::withNoun(count($segments), 'segment', 'segments') . '.',
            LogLevel::Debug,
        );
    }

    /**
     * What each of these cuts on keyframes leaves out of both parts beside it, as a dry run says it: how many
     * frames, and the time of the keyframe the later part starts on.
     *
     * @param list<float> $cuts
     * @return list<array{int, float}>
     */
    public function lostAt(string $file, array $cuts): array
    {
        return array_map(static fn(array $cut): array => [count($cut['lost']), $cut['keyframe'] ?? 0.0], $this->brokenAt($file, $cuts));
    }

    /**
     * The keyframe a copy starts the part after each cut on and the pictures that part cannot show. A file whose
     * packets could not be read, which the log says, is cut with every picture.
     *
     * @param list<float> $cuts
     * @return list<array{keyframe: float|null, lost: list<float>}>
     */
    private function brokenAt(string $file, array $cuts): array
    {
        $read = $this->leadingPictures->atCuts($file, $cuts)->log($this->resultHandler, __METHOD__);

        return $read->isFailure() ? [] : $read->getValue();
    }

    /**
     * Whether each part that lacks pictures before its first keyframe starts on the keyframe they stand before.
     *
     * @param Result<list<float|null>> $starts As {@see KeyframePartLines::starts()} gives them.
     * @param list<array{keyframe: float|null, lost: list<float>}> $broken
     */
    private static function startsWhereExpected(Result $starts, array $broken, float $videoStart): bool
    {
        return $starts->isSuccess() && array_all($broken, static fn(array $cut, int $position): bool => $cut['lost'] === []
            || abs(($starts->getValue()[$position + 1] ?? -INF) - ($cut['keyframe'] ?? 0.0) - $videoStart) <= 0.002);
    }

    /**
     * Runs the command that cuts the file into its segments.
     *
     * @return Result<mixed>
     */
    private function runCut(CommandLine $command): Result
    {
        // CommandRunner merges stdout and stderr, so the command needs no shell-level
        // '2>&1'.
        $ran = $this->execCommand->run($command)->log($this->resultHandler, __METHOD__);

        return $ran->isFailure() ? $ran : UnreadInput::failure($this->execCommand->output()) ?? $ran;
    }

    /**
     * Writes each part by itself at its exact cuts, under the name the segment muxer would give it,
     * and copies it once more under its own, as {@see ExactCutter::writePart()} asks. A part that fails
     * leaves none, nor any file it was made from.
     *
     * @param array<int|string, mixed> $episodes
     * @param list<string> $finalPaths
     * @param bool $hasSubtitleFiles As {@see cutSource()} takes it.
     * @return Result<list<SplitSegment>>
     */
    private function cutExactly(SplitSource $source, ExactCutPlan $plan, string $prefix, string $ext, array $episodes, array $finalPaths, bool $hasSubtitleFiles): Result
    {
        $streams = $this->ffprobeStreams($source->path);
        if ($streams->isFailure()) {
            return $streams;
        }
        $count = count($episodes);
        $reencoded = $plan->reencodedSeconds();
        $segments = [];
        for ($position = 0; $position < $count; $position++) {
            $from = $position === 0 ? null : $position - 1;
            $to = $position === $count - 1 ? null : $position;
            if (($from !== null && !isset($plan->points[$from])) || ($to !== null && !isset($plan->points[$to]))) {
                $this->discard($segments);
                return Result::logicFailure('The exact plan has fewer cuts than the file has parts');
            }
            $written = self::writtenSegment($prefix, $ext, $position);
            $files = new ExactCutFiles(
                fn(string $path) => $this->outputTemps->recordWritten($path, $source->path),
                $this->discardWorkingFile(...),
            );
            $cut = $this->exactCutter->writePart(
                $source->path,
                $plan,
                $from,
                $to,
                $streams->getValue(),
                $written,
                $files,
                fn(CommandLine $command): Result => $this->partWriter->prepareCut($command, $source, segments: false),
            );
            $files->discardAll();
            if ($cut->isFailure() || !is_file(WindowsLongPath::forPhp($written))) {
                $this->discard($segments);
                return $cut->isFailure() ? $cut : Result::commandFailure('ffmpeg wrote no part: ' . basename($written));
            }
            $start = $from === null ? 0.0 : $plan->points[$from]->frame;
            $startInFile = $from === null ? 0.0 : $start + $source->videoStart;
            $endInFile = $to === null ? $source->durationSeconds : $plan->points[$to]->frame + $source->videoStart;
            $final = $finalPaths[$position];
            $tempResult = $this->writtenAgain($source, $written, $final, $startInFile, $endInFile, exactly: true, pictureAt: $from === null && $source->keepsItsTimecodeInTheFirstPart() ? null : $start);
            if ($tempResult->isFailure()) {
                $this->discard($segments);
                return $tempResult;
            }
            if (!self::stillOnDisk($written)) {
                $this->outputTemps->release($written);
            }
            $restored = $this->restoreProperties($source, $tempResult->getValue());
            if ($restored->isFailure()) {
                $this->discard($segments);
                return $restored;
            }
            $segments[] = new SplitSegment(
                $tempResult->getValue(),
                $final,
                $start,
                max(0.0, $endInFile - $startInFile),
                $from === null ? $plan->openingSeconds($to) : $reencoded[$from],
                $source->videoStart,
                pictureAt: $hasSubtitleFiles && $from !== null ? $this->shownAt($tempResult->getValue()) : 0.0,
            );
        }

        return Result::successWithArray($segments, 'Split produced ' . CountFormatter::withNoun(count($segments), 'segment', 'segments') . ' at exact cuts.', LogLevel::Debug);
    }

    /**
     * When the part at `$path` shows the picture it starts on, in seconds from its own start, or 0 when that could
     * not be read, which the log says.
     */
    private function shownAt(string $path): float
    {
        $shown = $this->partLines->pictureAt($path)->log($this->resultHandler, __METHOD__);

        return $shown->isFailure() ? 0.0 : $shown->getValue();
    }

    /**
     * The source's streams, as ffprobe reports them, which an exact part maps one by one.
     *
     * @return Result<list<array<string, mixed>>>
     */
    private function ffprobeStreams(string $path): Result
    {
        return $this->partWriter->streams($path);
    }

    /**
     * Gives the tracks of a Matroska part what FFmpeg leaves out of each copy, both ways of cutting
     * alike. A part the edit broke is deleted, and the failure says so.
     *
     * @return Result<null>
     */
    private function restoreProperties(SplitSource $source, string $part): Result
    {
        if (!in_array(strtolower(FileExtension::of($source->path)), VideoContainers::MATROSKA_FAMILY, true)) {
            return Result::success('', LogLevel::Debug);
        }
        $restored = $this->trackProperties->restore($source->path, $part);
        if ($restored->isSuccess()) {
            return $restored;
        }
        $this->discardWorkingFile($part);

        return Result::commandFailure('Splitting failed: ' . $restored->getMessage())->withCause($restored);
    }

    /**
     * Deletes a file an exact cut worked with and gives its name back. One that could not be deleted
     * stays recorded, for the next run on the source to remove.
     */
    private function discardWorkingFile(string $path): void
    {
        if (is_file(WindowsLongPath::forPhp($path)) && !@unlink(WindowsLongPath::forPhp($path))) {
            $this->logger->warning('Could not remove a working file of an exact cut: ' . LogText::path($path));

            return;
        }
        $this->outputTemps->release($path);
    }

    /**
     * Delete segments that will not be installed and drop their ledger rows.
     *
     * @param list<SplitSegment> $segments
     */
    public function discard(array $segments): void
    {
        foreach ($segments as $segment) {
            if (is_file(WindowsLongPath::forPhp($segment->tempPath)) && !@unlink(WindowsLongPath::forPhp($segment->tempPath))) {
                $this->logger->warning('Could not remove a split segment: ' . LogText::path($segment->tempPath));
            }
            $this->outputTemps->release($segment->tempPath);
        }
    }

    /**
     * Give a segment ffmpeg wrote the ledgered temp name of the episode it becomes.
     *
     * The episode's final path does not exist yet, so the provider skips its free-space
     * check, which the anchor already made for the whole source.
     *
     * @return Result<string>
     */
    private function segmentTempFor(SplitSource $source, string $written, string $final, bool $isFinished): Result
    {
        $finished = $isFinished ? Result::success('', LogLevel::Debug) : $this->partWriter->finishPart($source, $written);
        if ($finished->isFailure()) {
            return Result::commandFailure('Splitting failed: ' . $finished->getMessage())->withCause($finished);
        }
        $tempResult = $this->outputTemps->forSource($final)->log($this->resultHandler, __METHOD__);
        if ($tempResult->isFailure()) {
            return $tempResult;
        }
        $temp = $tempResult->getValue();

        // Both names sit in the one output temp directory, so this is a same-folder rename,
        // and rename() refuses a cross-device answer rather than copying.
        $renamed = $this->fileTransfer->rename($written, $temp)->log($this->resultHandler, __METHOD__);
        if ($renamed->isFailure()) {
            $this->outputTemps->release($temp);
            return Result::fileSystemFailure('Could not name the split segment for ' . basename($final) . ': ' . $renamed->getMessage());
        }

        return Result::successWithString($temp);
    }

    /**
     * The part written again with what the segment muxer left out, or in order for an exact cut, under
     * the ledgered temp name of its episode. The muxer's own file goes, so one part at a time is on the disk twice.
     *
     * @return Result<string>
     */
    private function writtenAgain(SplitSource $source, string $written, string $final, float $start, float $end, bool $exactly = false, ?SplitPartLines $lines = null, bool $isFinished = false, ?float $pictureAt = null): Result
    {
        $tempResult = $this->outputTemps->forSource($final)->log($this->resultHandler, __METHOD__);
        if ($tempResult->isFailure()) {
            return $tempResult;
        }
        $temp = $tempResult->getValue();
        $result = $this->partWriter->writePart($source, $written, $temp, $start, $end, $exactly, $lines, $isFinished, $pictureAt);
        if ($result->isFailure()) {
            if (is_file(WindowsLongPath::forPhp($temp)) && !@unlink(WindowsLongPath::forPhp($temp))) {
                $this->logger->warning('Could not remove a split segment: ' . $temp);
            }
            $this->outputTemps->release($temp);

            return Result::commandFailure('Splitting failed: ' . $result->getMessage())->withCause($result);
        }
        if (!@unlink(WindowsLongPath::forPhp($written))) {
            $this->logger->warning('Could not remove a split segment: ' . $written);
        }

        return Result::successWithString($temp);
    }

    /**
     * Each part's start and end in the source, in seconds, from the segment list ffmpeg
     * writes as `file,start,end` lines in part order. A missing or unreadable list answers
     * none, and the caller falls back to the cut times.
     *
     * @return list<array{float, float}>
     */
    private function readSegmentList(string $listPath): array
    {
        $list = FileRead::contents($listPath, SettingsRegistry::TOOL_OUTPUT_MAX_BYTES);
        if ($list->isFailure()) {
            $this->logger->warning("The segment list could not be read, so each part takes its cut time as its start.\n" . $list->getMessage());

            return [];
        }

        $parts = [];
        foreach (preg_split('/\R/', $list->getValue(), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
            $fields = str_getcsv($line, ',', '"', '');
            $count = count($fields);
            if ($count < 3 || !is_numeric($fields[$count - 2]) || !is_numeric($fields[$count - 1])) {
                continue;
            }
            $parts[] = [(float) $fields[$count - 2], (float) $fields[$count - 1]];
        }

        return $parts;
    }

    /** Deletes the segment list, and answers whether it is gone. */
    private function deleteSegmentList(string $listPath): bool
    {
        if (is_file(WindowsLongPath::forPhp($listPath)) && !@unlink(WindowsLongPath::forPhp($listPath))) {
            $this->logger->warning('Could not remove the split segment list: ' . LogText::path($listPath));

            return false;
        }

        return true;
    }

    /** A cut as ffmpeg reads it, in seconds with no trailing zeros, such as 1325.4 or 1349. */
    private static function seconds(float $cut): string
    {
        return rtrim(rtrim(sprintf('%.3F', $cut), '0'), '.');
    }

    /** Whether `$path` is on the disk now, asked again after a rename or a delete of it. */
    private static function stillOnDisk(string $path): bool
    {
        clearstatcache(true, WindowsLongPath::forPhp($path));

        return is_file(WindowsLongPath::forPhp($path));
    }

    /** The path ffmpeg writes the segment at `$index` to. */
    private static function writtenSegment(string $prefix, string $ext, int $index): string
    {
        return $prefix . '_' . str_pad((string) $index, 3, '0', STR_PAD_LEFT) . '.' . $ext . TempDirectoryNames::WAITING_ENDING;
    }

    /**
     * Deletes the segment list and whatever ffmpeg wrote under the segment template from segment
     * `$from` on, and gives each name back to the ledger. A name whose file cannot be deleted stays
     * recorded, so the next run on the source or the daily sweep removes it.
     */
    private function discardWritten(string $prefix, string $ext, int $episodeCount, int $from = 0): void
    {
        $listPath = $prefix . self::LIST_SUFFIX . TempDirectoryNames::WAITING_ENDING;
        if ($this->deleteSegmentList($listPath)) {
            $this->outputTemps->release($listPath);
        }
        foreach ($this->deleteWritten($prefix, $ext, $episodeCount, $from) as $gone) {
            $this->outputTemps->release($gone);
        }
    }

    /**
     * Deletes whatever stands under the segment template from segment `$from` on, and returns the
     * names that hold no file now, which stay recorded.
     *
     * @return list<string>
     */
    private function deleteWritten(string $prefix, string $ext, int $episodeCount, int $from = 0): array
    {
        $gone = [];
        // ffmpeg can write one more segment than there are episodes when a cut lands short
        // of the end, so the sweep looks one past the last.
        for ($i = $from; $i <= $episodeCount; $i++) {
            $written = self::writtenSegment($prefix, $ext, $i);
            if (is_file(WindowsLongPath::forPhp($written)) && !@unlink(WindowsLongPath::forPhp($written))) {
                $this->logger->warning('Could not remove a split segment: ' . $written);
                continue;
            }
            $gone[] = $written;
        }

        return $gone;
    }
}
