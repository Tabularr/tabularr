<?php

declare(strict_types=1);

namespace App\MediaProcessing\Joining;

use App\Config\SettingsRegistry;
use App\Core\Files\FileExtension;
use App\Core\Files\FileRead;
use App\Core\Files\FileTransfer;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Conversion\MkvConversionFailure;
use App\MediaProcessing\Conversion\Mp4VideoEnd;
use App\MediaProcessing\Conversion\TracksLeftOut;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\FfmpegStreamMap;
use App\MediaProcessing\Pipeline\Services\MatroskaTrackProperties;
use App\MediaProcessing\Pipeline\Services\MkvSourceTracks;
use App\MediaProcessing\Pipeline\Services\UnreadSource;
use App\MediaProcessing\Splitting\ExactCutFiles;
use App\MediaProcessing\Splitting\ExactCutPlan;
use App\MediaProcessing\Splitting\ExactCutPoint;
use App\MediaProcessing\Splitting\ExactCutSentence;
use App\MediaProcessing\Splitting\ExactCutter;
use App\MediaProcessing\Splitting\LeadingPictures;
use App\MediaProcessing\Splitting\LostFramesSentence;

/**
 * Joins the parts of one title end to end into one Matroska temp file with mkvmerge, and checks
 * the result before anything is installed.
 *
 * The tracks are copied, with the titles, languages, and flags of part 1, which
 * {@see MkvSourceTracks} reads where mkvmerge does not. mkvmerge marks each part's start with a chapter, which is the only
 * exact account of where a part begins, and {@see JoinedChapters} then writes the final list. The
 * chapter stands on the part's first picture, so the times in a part's own chapters and subtitles count from
 * as long before it as the part's video starts after its file does.
 * An output whose tracks, whose frames, or whose length do not add up is deleted and the join fails.
 */
class PartJoiner
{
    /** The joined file may be this much off the parts' lengths together, for each part. */
    private const float SECONDS_OFF_PER_PART = 1.0;

    /** How far after a mark its next keyframe is looked for first, in seconds. */
    private const float KEYFRAME_WINDOW_SECONDS = 30.0;

    /** The longest stretch of packets read at once for the next keyframe, in seconds, which bounds what FFprobe prints. */
    private const float KEYFRAME_WINDOW_MOST_SECONDS = 600.0;

    /**
     * The longest a trimmed file's picture may stand still where two stretches meet, past the time the
     * file has it stand, in seconds. The sound of a stretch ends with its last whole packet, which can
     * reach past the last picture by nearly its own length, and mkvmerge starts the next stretch there.
     * The longest such packet, 0.12 seconds of Opus, held the picture for 0.1 seconds on a lab guest.
     */
    private const float LONGEST_HOLD_SECONDS = 0.15;

    /** How far after the last picture of a stretch the next picture is looked for, in seconds. */
    private const float HOLD_WINDOW_SECONDS = 10.0;

    /** What the row of a join says when Exact Cuts could not cut the stretches at their marks. */
    private const string EXACT_FAILED = '*Exact Cuts* could not re-encode the video, so each stretch starts and ends on the first keyframe at or after its mark. The log of this run says why.';

    /** What the row says when the picture of the file Exact Cuts wrote stood still at a mark. */
    private const string EXACT_HELD = '*Exact Cuts* left the picture standing still at a mark, so each stretch starts and ends on the first keyframe at or after its mark. The log of this run says for how long.';

    /** What the row says when the file Exact Cuts wrote could not be checked, or is not as long as the stretches. */
    private const string EXACT_UNSOUND = '*Exact Cuts* wrote a file that did not pass its check, so each stretch starts and ends on the first keyframe at or after its mark. The log of this run says why.';

    /** The chapter file beside the temp output, named after it, see {@see TempDirectoryNames::besideWaiting()}. */
    private const string CHAPTER_FILE_SUFFIX = '.chapters.xml';

    private const string WARNING_LINE = '/^Warning:\s*(.+)$/m';

    private const string SUPPORT_SENTENCE = 'The author of this program will probably not give support for playback issues with the resulting file.';

    private const string UNREADABLE_LENGTH = 'Could not read the length of a part';

    private const array MATROSKA_EXTENSIONS = ['mkv', 'mk3d', 'webm'];

    public function __construct(
        private readonly MkvMergeProvider       $mkvMerge,
        private readonly FfprobeClient          $ffprobe,
        private readonly MkvSourceTracks        $sourceTracks,
        private readonly MediaInfoService       $mediaInfo,
        private readonly CommandRunner          $execCommand,
        private readonly ToolPathResolver       $toolPaths,
        private readonly OutputTempPathProvider $outputTemps,
        private readonly FileTransfer           $fileTransfer,
        private readonly ResultHandler          $resultHandler,
        private readonly LoggerInterface        $logger,
        private readonly UnreadSource           $unreadSource,
        private readonly ExactCutter            $exactCutter,
        private readonly MatroskaTrackProperties $trackProperties,
        private readonly StretchLineEnds        $lineEnds,
        private readonly Mp4VideoEnd $videoEnd,
        private readonly StretchLeadingPictures $leadingPictures,
        private readonly LeadingPictures $picturesAtKeyframes,
    ) {}

    /**
     * Each part as mkvmerge identifies it, by part number, with the titles, languages, and flags
     * of its tracks that mkvmerge does not read. A part that cannot be read is a failure that names
     * it.
     *
     * @param array<int, string> $paths
     * @return Result<array<int, array<array-key, mixed>>>
     */
    public function identify(array $paths): Result
    {
        $identified = [];
        foreach ($paths as $part => $path) {
            $read = $this->mkvMerge->readFresh($path)->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                return Result::commandFailure('Could not read part ' . $part . ' with mkvmerge')->withCause($read);
            }
            $container = $read->getValue()['container'] ?? null;
            if (!is_array($container) || !Cast::toBool($container['supported'] ?? false) || PartTrack::listFrom($read->getValue()) === []) {
                return Result::commandFailure('Could not read part ' . $part . " with mkvmerge\n" . LogText::path($path))
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $labeled = $this->sourceTracks->labeled($path, $read->getValue())->log($this->resultHandler, __METHOD__);
            if ($labeled->isFailure()) {
                return Result::commandFailure('Could not read the tracks of part ' . $part)->withCause($labeled);
            }
            $identified[$part] = $labeled->getValue();
        }

        return Result::successWithArray($identified, '', LogLevel::Debug);
    }

    /**
     * The latest each part can start in the joined file, in seconds, from the parts' lengths and
     * the most a join may be off them.
     *
     * @param list<string> $paths
     * @return Result<list<float>>
     */
    public function latestStarts(array $paths): Result
    {
        $records = $this->records($paths);
        if ($records->isFailure()) {
            return $records;
        }
        $starts = [];
        $next = 0.0;
        foreach ($records->getValue() as $index => $record) {
            $starts[] = $index === 0 ? 0.0 : $next + self::SECONDS_OFF_PER_PART * count($paths);
            $next += self::lengthOf($record);
        }

        return Result::successWithArray($starts, '', LogLevel::Debug);
    }

    /**
     * Each part as MediaInfo reads it. A part with no length is a failure that names it.
     *
     * @param list<string> $paths
     * @return Result<list<MediaInfoRecord>>
     */
    private function records(array $paths): Result
    {
        $records = [];
        foreach ($paths as $path) {
            $record = $this->recordOf($path);
            if ($record === null || self::lengthOf($record) <= 0.0) {
                return Result::invalidMetadataFailure(self::UNREADABLE_LENGTH . "\n" . LogText::path($path));
            }
            $records[] = $record;
        }

        return Result::successWithArray($records, '', LogLevel::Debug);
    }

    /**
     * Join the parts, in order, into a temp file beside part 1.
     *
     * mkvmerge can leave out the end of an MP4's video where another track of the file ends before it, as
     * {@see Mp4VideoEnd} says, and it then marks the start of the next part too late as well. Such parts are
     * joined again from an MKV of each that holds its whole video, which is deleted once they are joined.
     *
     * @param non-empty-list<string> $paths
     * @param list<array<array-key, mixed>> $identified From {@see identify()}, in the same order.
     * @return Result<JoinedParts>
     */
    public function join(array $paths, array $identified): Result
    {
        $joined = $this->joinFrom($paths, $identified, $paths, $identified);
        if ($joined->getFailureReason() !== MkvConversionFailure::FramesMissing) {
            return $joined;
        }
        $this->logger->info('mkvmerge left out the end of a part, so the parts are joined again from an MKV of each: ' . LogText::path($paths[0]), LogCategory::forClass(self::class));
        $copies = [];
        try {
            $sources = [];
            foreach ($paths as $path) {
                if (!$this->videoEnd->concerns($path)) {
                    $sources[] = $path;
                    continue;
                }
                $copy = $this->wholeCopy($path);
                if ($copy->isFailure()) {
                    return WorkStops::in($copy) === null ? $joined->withCause($copy) : $copy;
                }
                $sources[] = $copies[] = $copy->getValue();
            }
            $read = $this->identify(array_combine(range(1, count($sources)), $sources));

            return $read->isFailure() ? $read : $this->joinFrom($paths, $identified, $sources, array_values($read->getValue()));
        } finally {
            array_walk($copies, $this->discard(...));
        }
    }

    /**
     * An MKV of one part with every frame of its video, in a temp file beside the part.
     *
     * @return Result<string>
     */
    private function wholeCopy(string $path): Result
    {
        $options = $this->sourceTracks->options($path)->log($this->resultHandler, __METHOD__);
        $issued = $options->isFailure() ? $options : $this->outputTemps->forSource($path, 'mkv')->log($this->resultHandler, __METHOD__);
        if ($issued->isFailure()) {
            return $issued;
        }
        $temp = $issued->getValue();
        $ran = $this->execCommand->run($this->toolPaths->commandLine(ExternalTool::MkvMerge)->with('-o', $temp)->withAll($options->getValue())->with($path))
            ->log($this->resultHandler, __METHOD__);
        $kept = $ran->isFailureOrNoOp()
            ? Result::commandFailure('mkvmerge could not write an MKV of a part')->withCause($ran)
            : $this->unreadSource->failure($this->execCommand->output(), [$path], $temp) ?? $this->videoEnd->kept($path, $temp)->log($this->resultHandler, __METHOD__);
        if ($kept->isFailure()) {
            $this->discard($temp);
        }

        return $kept;
    }

    /**
     * Joins the parts from `$sources`, which are the parts themselves or an MKV of each.
     *
     * @param non-empty-list<string> $paths
     * @param list<array<array-key, mixed>> $identified
     * @param non-empty-list<string> $sources
     * @param list<array<array-key, mixed>> $identifiedSources
     * @return Result<JoinedParts>
     */
    private function joinFrom(array $paths, array $identified, array $sources, array $identifiedSources): Result
    {
        $records = $this->records($paths);
        if ($records->isFailure()) {
            return $records;
        }
        // mkvmerge gives an appended track what it gives the one it follows.
        $options = $this->sourceTracks->options($sources[0])->log($this->resultHandler, __METHOD__);
        if ($options->isFailure()) {
            return Result::commandFailure('Could not read the tracks of part 1')->withCause($options);
        }

        $tempResult = $this->outputTemps->forSources($paths, 'mkv')->log($this->resultHandler, __METHOD__);
        if ($tempResult->isFailure()) {
            return $tempResult;
        }
        $temp = $tempResult->getValue();
        $timings = array_map($this->timingOf(...), $sources);
        $startsOfSources = array_column($timings, 'fileStart');
        if ($sources !== $paths) {
            // The chapters are read from the parts, so they count from where each part starts.
            $timings = array_map(fn(string $path, array $timing): array => ['fileStart' => $this->timingOf($path)['fileStart'], 'videoAfter' => $timing['videoAfter']], $paths, $timings);
        }

        $command = $this->toolPaths->commandLine(ExternalTool::MkvMerge)
            ->with('-o', $temp, '--generate-chapters', 'when-appending', '--generate-chapters-name-template', 'Part <NUM>');
        $attachments = self::attachmentOptions($identifiedSources);
        foreach ($sources as $index => $source) {
            $command = $command->withWhen($index > 0, '+')
                ->withAll($index === 0 ? [...$options->getValue(), ...self::startAtZero($identifiedSources[0] ?? [], $startsOfSources[0] ?? 0.0)] : $attachments[$index] ?? [])
                ->with('--no-chapters', $source);
        }
        $execResult = $this->execCommand->run($command)->log($this->resultHandler, __METHOD__);
        // mkvmerge exits 1 when it finished with warnings, which the runner counts as success.
        $toolOutput = $this->execCommand->output();
        $warnings = $execResult->isSuccess() && $this->execCommand->returnCode() === 1 ? self::warningsIn(str_replace($sources, $paths, $toolOutput), $paths) : [];
        if ($execResult->isFailureOrNoOp()) {
            $this->discard($temp);
            return Result::commandFailure('mkvmerge could not join the parts')->withCause($execResult);
        }
        $unread = $this->unreadSource->failure($toolOutput, $sources, $temp);
        if ($unread !== null) {
            $this->discard($temp);
            return $unread;
        }
        $whole = $this->videoEnd->ofParts($paths, $identified, $temp)->log($this->resultHandler, __METHOD__);
        if ($whole->isFailure()) {
            $this->discard($temp);
            return $whole;
        }

        $checked = $this->checkedOutput($temp, $paths, $identified, $records->getValue(), $warnings, $timings);
        if ($checked->isFailure()) {
            $this->discard($temp);
        }

        return $checked;
    }

    /**
     * Cuts the stretches `$trimsMs` out of the joined file, for Trim at the Joins, into a new temp
     * file beside the parts, and discards the old one. Each stretch is a start and an end in
     * milliseconds of the parts joined whole. mkvmerge copies the streams and cuts only before a
     * keyframe, so each stretch kept starts and ends on the first keyframe at or after the time
     * asked, which ffprobe reads first and the join keeps in {@see JoinedParts::$kept}, and the
     * joined subtitles are cut at the same times. The pictures the keyframe that starts a stretch shows before
     * itself are left out of it, and those before the one that ends it are lost, which the join's note says. The chapters move with the stretches, a chapter
     * in a stretch cut out to where the next stretch kept starts, and both are placed by the first
     * picture of each stretch, read from the trimmed file. A trim that fails, or whose times step back
     * where two stretches meet, leaves the join as it was and its temp file in place.
     *
     * With `$exactCuts`, each stretch kept starts and ends at its marks instead: {@see ExactCutter}
     * writes each one by itself, re-encoding only the frames between a mark and the next keyframe,
     * and mkvmerge appends them. A file Exact Cuts does not cut, and a stretch it could
     * not write, is cut on keyframes as above, and the join's note says which and why.
     *
     * @param non-empty-list<string> $paths The parts, for where the new temp file goes.
     * @param list<array{int, int}> $trimsMs
     * @return Result<JoinedParts>
     */
    public function trim(JoinedParts $joined, array $paths, array $trimsMs, bool $exactCuts = false): Result
    {
        $kept = [];
        $at = 0.0;
        foreach ($trimsMs as [$fromMs, $toMs]) {
            if ($fromMs / 1000 > $at) {
                $kept[] = [$at, $fromMs / 1000];
            }
            $at = max($at, $toMs / 1000);
        }
        if ($at < $joined->durationSeconds) {
            $kept[] = [$at, $joined->durationSeconds];
        }
        $note = '';
        if ($exactCuts) {
            $exact = $this->trimExactly($joined, $paths, $kept);
            if ($exact->isSuccess() || WorkStops::in($exact) !== null) {
                return $exact;
            }
            $note = $exact->getMessage();
        }
        /** @var list<array{float, float, list<string>}> $landed Each stretch kept, with what the join's row says of where it moved. */
        $landed = [];
        foreach ($kept as [$from, $to]) {
            $start = $this->keyframeAtOrAfter($joined->tempPath, $from, $joined->durationSeconds);
            $end = $this->keyframeAtOrAfter($joined->tempPath, $to, $joined->durationSeconds);
            if ($start->isFailure() || $end->isFailure()) {
                return Result::commandFailure('Could not read the keyframes of the joined file')->withCause($start->isFailure() ? $start : $end);
            }
            // mkvmerge starts a stretch only on a keyframe, so one that starts after the last keyframe
            // starts on it, which keeps a little more, and one that ends after it runs on to the end of
            // the file, where mkvmerge ends it.
            $said = [];
            $startAt = $start->getValue();
            if ($startAt === null) {
                $before = $this->keyframeBefore($joined->tempPath, $from);
                if ($before->isFailure()) {
                    return Result::commandFailure('Could not read the keyframes of the joined file')->withCause($before);
                }
                $startAt = $before->getValue();
                $earlier = rtrim(rtrim(number_format(max(0.0, $from - $startAt), 2, '.', ''), '0'), '.');
                $said[] = sprintf('The stretch kept from %s starts %s %s earlier, on the last keyframe before it, because no keyframe follows it.', DurationFormatter::cutTenths($from), $earlier, $earlier === '1' ? 'second' : 'seconds');
            }
            $endAt = $end->getValue();
            if ($endAt === null) {
                $endAt = $joined->durationSeconds;
                $said[] = sprintf('The stretch kept up to %s runs on to the end of the file, because no keyframe follows it.', DurationFormatter::cutTenths($to));
            }
            if ($endAt - $startAt <= 0.0005) {
                continue;
            }
            // A stretch that runs on to the end of the file holds every stretch after it, whose own start goes unsaid.
            $last = array_key_last($landed);
            if ($last !== null && $startAt < $landed[$last][1] - 0.0005) {
                $landed[$last][1] = max($landed[$last][1], $endAt);
                continue;
            }
            $landed[] = [$startAt, $endAt, $said];
        }
        $moved = array_merge(...array_map(static fn(array $stretch): array => $stretch[2], $landed));
        if ($moved !== []) {
            $note = trim($note . ' ' . implode(' ', $moved));
        }
        $landed = array_map(static fn(array $stretch): array => [$stretch[0], $stretch[1]], $landed);
        $lost = $this->lostAtEnds($joined, $landed);
        if (array_sum(array_column($lost, 0)) > 0) {
            // Exact Cuts is named only for a file it can cut.
            $note = trim($note . ' ' . LostFramesSentence::ofStretches($lost, !$exactCuts && $this->exactCutter->refusal($joined->tempPath) === null));
        }
        if ($landed === []) {
            return Result::invalidArgumentFailure('Every stretch of the joined file would be cut out, so nothing is left to keep.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $timing = $this->ffprobe->videoTiming($joined->tempPath)->log($this->resultHandler, __METHOD__);
        if ($timing->isFailure()) {
            return Result::commandFailure('Could not read where the video of the joined file starts')->withCause($timing);
        }
        $videoStart = $timing->getValue()['start'];
        $chapters = $this->chapterXmlOf($joined->tempPath, $joined->tempPath)->log($this->resultHandler, __METHOD__);
        if ($chapters->isFailure()) {
            return $chapters;
        }
        // A keyframe counts from the start of the video, and mkvmerge from the start of the file.
        $written = $this->stretchesOnKeyframes($joined, $paths, $landed, $joined->trimmedTo('', $landed, 0.0, videoStart: $videoStart)->keptInFile());
        if ($written->isFailure()) {
            return $written;
        }
        $temp = $written->getValue();

        $expected = array_sum(array_map(static fn(array $stretch): float => $stretch[1] - $stretch[0], $landed));
        $output = $this->recordOf($temp);
        $duration = $output === null ? 0.0 : self::lengthOf($output);
        if ($output === null || abs($duration - $expected) > self::SECONDS_OFF_PER_PART * count($landed)) {
            $this->discard($temp);
            return Result::logicFailure(sprintf(
                'The trimmed file is %s long and the stretches kept are %s together',
                DurationFormatter::position($duration),
                DurationFormatter::position($expected),
            ))->withCategory(LogCategory::forClass(self::class));
        }
        $placed = $this->placesOnKeyframes($joined->tempPath, $temp, $landed);
        if ($placed->isFailure()) {
            $this->discard($temp);

            return $placed;
        }
        $trimmed = $joined->trimmedTo($temp, $landed, $duration, $note, $videoStart, $placed->getValue());
        $chaptered = $this->withChapters($trimmed, $chapters->getValue());
        if ($chaptered->isFailure()) {
            return $chaptered;
        }
        $this->discard($joined->tempPath);

        return Result::successWithObject($trimmed, 'Cut ' . count($trimsMs) . ' stretches out of the joined file.', LogLevel::Debug);
    }

    /**
     * Writes the chapters `$xml` into the trimmed file, each moved with its stretch, and discards the
     * trimmed file when they cannot be written.
     *
     * @return Result<null>
     */
    private function withChapters(JoinedParts $trimmed, string $xml): Result
    {
        $temp = $trimmed->tempPath;
        if (trim($xml) !== '') {
            $file = TempDirectoryNames::besideWaiting($temp, self::CHAPTER_FILE_SUFFIX);
            $saved = $this->fileTransfer->writeFile($file, JoinedChapters::moved($xml, $trimmed->outputTime(...)), TransferOptions::labeled('joined-chapters'))
                ->log($this->resultHandler, __METHOD__);
            $edited = $saved->isFailure() ? $saved : $this->execCommand
                ->run($this->toolPaths->commandLine(ExternalTool::MkvPropEdit)->with($temp, '--chapters', $file))
                ->log($this->resultHandler, __METHOD__);
            $this->delete($file);
            if ($edited->isFailureOrNoOp()) {
                $this->discard($temp);
                return Result::commandFailure('Could not write the chapters of the trimmed file')->withCause($edited);
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * The join with the stretches `$kept` cut exactly at their marks, or a failure whose message is
     * the sentence the join's row gives for cutting them on keyframes instead. A failure that a time limit
     * or a Stop caused has it as its cause, and the join then ends, because keyframe cuts would be stopped too.
     *
     * @param non-empty-list<string> $paths
     * @param list<array{float, float}> $kept Each stretch kept, a start and an end in seconds.
     * @return Result<JoinedParts>
     */
    private function trimExactly(JoinedParts $joined, array $paths, array $kept): Result
    {
        $marks = [];
        foreach ($kept as [$from, $to]) {
            foreach ([$from, $to] as $mark) {
                if ($mark > ExactCutPoint::SAME_FRAME && $mark < $joined->durationSeconds - ExactCutPoint::SAME_FRAME) {
                    $marks[sprintf('%.3F', $mark)] = round($mark, 3);
                }
            }
        }
        ksort($marks, SORT_NUMERIC);
        $marks = array_values($marks);
        $planned = $this->exactCutter->plan($joined->tempPath, $marks)->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure() && WorkStops::in($planned) !== null) {
            return $this->stopped($planned);
        }
        if ($planned->isFailure() || $planned->getValue()->refusal !== null) {
            return Result::logicFailure(sprintf(
                'Each stretch starts and ends on a keyframe, %s.',
                $planned->isFailure() ? 'because its keyframes could not be read' : $planned->getValue()->refusal,
            ));
        }
        $plan = $planned->getValue();
        $chapters = $this->chapterXmlOf($joined->tempPath, $joined->tempPath)->log($this->resultHandler, __METHOD__);
        $streams = $this->ffprobe->streamData($joined->tempPath, true)->log($this->resultHandler, __METHOD__);
        if ($chapters->isFailure() || $streams->isFailure()) {
            return $this->cutOnKeyframes(NameMark::fromStars('*Exact Cuts* could not read the chapters or the tracks of the joined file, so the stretches are cut on keyframes.'), self::EXACT_FAILED, $chapters->isFailure() ? $chapters : $streams);
        }
        $written = $this->exactStretches($joined, $paths, $plan, $marks, $kept, $streams->getValue());
        if ($written->isFailure()) {
            return $this->cutOnKeyframes(NameMark::fromStars('*Exact Cuts* could not write the stretches at their marks, so they are cut on keyframes: ') . $written->getMessage(), self::EXACT_FAILED, $written);
        }
        ['temp' => $temp, 'landed' => $landed] = $written->getValue();
        $placed = $this->placesOfStretches($temp, $landed, array_map(static fn(array $stretch): ?float
            => array_find($plan->points, static fn(ExactCutPoint $point): bool => abs($point->frame - $stretch[1]) <= ExactCutPoint::SAME_FRAME)?->frameBefore, $landed), exactly: true);
        if ($placed->isFailure()) {
            $this->discard($temp);

            return $this->cutOnKeyframes(sprintf(NameMark::fromStars('*Exact Cuts* %s, so the stretches are cut on keyframes.'), $placed->getMessage()), $placed->isLogicFailure() ? self::EXACT_HELD : self::EXACT_UNSOUND, $placed);
        }
        $read = $this->mediaInfo->getMediaInfoForPathInMemory($temp)->log($this->resultHandler, __METHOD__);
        $output = $read->isFailure() ? null : $read->getValue();
        $duration = $output === null ? 0.0 : self::lengthOf($output);
        $expected = array_sum(array_map(static fn(array $stretch): float => $stretch[1] - $stretch[0], $landed));
        if ($output === null || abs($duration - $expected) > self::SECONDS_OFF_PER_PART * count($landed)) {
            $this->discard($temp);

            return $this->cutOnKeyframes(sprintf(
                NameMark::fromStars('*Exact Cuts* wrote a trimmed file %s long, while the stretches kept are %s together, so the stretches are cut on keyframes.'),
                DurationFormatter::position($duration),
                DurationFormatter::position($expected),
            ), self::EXACT_UNSOUND, $read);
        }
        // A mark that starts a stretch kept re-encodes the seconds after it, up to the stretch's end where it
        // holds no keyframe, and one that ends a stretch kept the frames before it that need a frame past
        // it. A mark that re-encoded nothing goes unsaid.
        $seconds = array_fill(0, count($plan->points), 0.0);
        $each = [];
        foreach ($kept as $stretch) {
            [$from, $to] = array_map(static fn(float $time): ?int => ($index = array_search(round($time, 3), $marks, true)) === false ? null : $index, $stretch);
            if ($from !== null) {
                $seconds[$from] += $plan->headSeconds($from, $to);
            } elseif ($plan->openingSeconds($to) >= 0.05) {
                $each[] = self::secondsWords($plan->openingSeconds($to)) . ' at the start of the file';
            }
            if ($to !== null) {
                $seconds[$to] += $plan->tailSeconds($from, $to);
            }
        }
        foreach ($plan->points as $position => $point) {
            if ($seconds[$position] >= 0.05) {
                $each[] = sprintf('%s at %s', self::secondsWords($seconds[$position]), DurationFormatter::cutTenths($point->frame));
            }
        }
        $trimmed = $joined->trimmedTo($temp, $landed, $duration, $each === [] ? '' : ExactCutSentence::of($each), $plan->start, $placed->getValue());
        $chaptered = $this->withChapters($trimmed, $chapters->getValue());
        if ($chaptered->isFailure()) {
            return $this->cutOnKeyframes(NameMark::fromStars('*Exact Cuts* could not write the chapters of the trimmed file, so the stretches are cut on keyframes.'), self::EXACT_FAILED, $chaptered);
        }
        $this->discard($joined->tempPath);

        return Result::successWithObject($trimmed, 'Cut the stretches out of the joined file at their marks.', LogLevel::Debug);
    }

    /**
     * The failure that has the stretches cut on keyframes, which the log says with `$warning` and the join's row
     * with `$note`, or, where a time limit or a Stop caused it, the failure that ends the join.
     *
     * @param Result<mixed> $cause
     * @return Result<never>
     */
    private function cutOnKeyframes(string $warning, string $note, Result $cause): Result
    {
        if ($cause->isFailure() && WorkStops::in($cause) !== null) {
            return $this->stopped($cause);
        }
        $this->logger->warning($warning, LogCategory::forClass(self::class));

        return Result::logicFailure(NameMark::fromStars($note));
    }

    /**
     * The failure of an exact cut that a time limit or a Stop ended, which the log says at Info, because
     * Exact Cuts did not fail.
     *
     * @param Result<mixed> $cause
     * @return Result<never>
     */
    private function stopped(Result $cause): Result
    {
        $this->logger->info(NameMark::fromStars('*Exact Cuts* was stopped before it had cut the stretches at their marks.'), LogCategory::forClass(self::class));

        return Result::commandFailure(NameMark::fromStars('*Exact Cuts* was stopped'))->withCause($cause);
    }

    /**
     * Writes each stretch kept at its exact marks and joins them into a new temp file.
     *
     * @param non-empty-list<string> $paths
     * @param list<float> $marks
     * @param list<array{float, float}> $kept
     * @param list<array<string, mixed>> $streams
     * @return Result<array{temp: string, landed: list<array{float, float}>}>
     */
    private function exactStretches(JoinedParts $joined, array $paths, ExactCutPlan $plan, array $marks, array $kept, array $streams): Result
    {
        $markAt = static fn(float $time): ?int => ($index = array_search(round($time, 3), $marks, true)) === false ? null : $index;
        // Every stretch is on the disk, beside the joined file it was cut from, while mkvmerge joins
        // them, so the trim needs room for the stretches and for the trimmed file.
        $size = FileRead::size($joined->tempPath);
        $bytes = $size->isFailure() ? 0 : $size->getValue();
        $stretchBytes = array_sum(array_map(static fn(array $stretch): int => $plan->bytesBetween($markAt($stretch[0]), $markAt($stretch[1]), $bytes) ?? $bytes, $kept));
        $tempResult = $this->outputTemps->forSources($paths, 'mkv', min($bytes, $stretchBytes))->log($this->resultHandler, __METHOD__);
        if ($tempResult->isFailure()) {
            return $tempResult;
        }
        $temp = $tempResult->getValue();
        $files = new ExactCutFiles(
            fn(string $path) => $this->outputTemps->recordWritten($path, $paths[0]),
            function (string $path): void {
                $this->delete($path);
                $this->outputTemps->release($path);
            },
        );
        $stretches = [];
        $landed = [];
        foreach ($kept as $position => [$from, $to]) {
            $fromIndex = $markAt($from);
            $toIndex = $markAt($to);
            $stretch = TempDirectoryNames::besideWaiting($temp, '-stretch' . $position . '.mkv');
            $files->record($stretch);
            $stretches[] = $stretch;
            $ran = $this->exactCutter->writePart($joined->tempPath, $plan, $fromIndex, $toIndex, $streams, $stretch, $files);
            if ($ran->isFailure() || !is_file(WindowsLongPath::forPhp($stretch))) {
                $files->discardAll();
                $this->discard($temp);

                return $ran->isFailure() ? $ran : Result::commandFailure('FFmpeg could not write a stretch at its marks');
            }
            $landed[] = [$fromIndex === null ? $from : $plan->points[$fromIndex]->frame, $toIndex === null ? $to : $plan->points[$toIndex]->frame];
        }
        // mkvmerge appends each stretch where the one before it ends, so the frames and the sound run
        // on across each mark. FFmpeg's concat demuxer dropped the first frames of a later stretch,
        // whose video starts a few hundredths after its sound, as a lab guest measured. The attachments,
        // the covers among them, come from the joined file, because a stretch holds no cover.
        $command = $this->toolPaths->commandLine(ExternalTool::MkvMerge)->with('-o', $temp);
        foreach ($stretches as $position => $stretch) {
            $command = $command->withWhen($position > 0, '+')->with('--no-attachments', '--no-chapters', $stretch);
        }
        if (array_any($streams, static fn(array $stream): bool => ($stream['codec_type'] ?? null) === 'attachment' || FfmpegStreamMap::isCover($stream))) {
            $command = $command->with('--no-audio', '--no-video', '--no-subtitles', '--no-buttons', '--no-track-tags', '--no-global-tags', '--no-chapters', $joined->tempPath);
        }
        $joinedStretches = $this->execCommand->run($command)->log($this->resultHandler, __METHOD__);
        $files->discardAll();
        if ($joinedStretches->isFailureOrNoOp() || !is_file(WindowsLongPath::forPhp($temp))) {
            $this->discard($temp);

            return Result::commandFailure('mkvmerge could not join the stretches cut at their marks')->withCause($joinedStretches);
        }
        $restored = $this->trackProperties->restore($joined->tempPath, $temp);
        if ($restored->isFailure()) {
            $this->discard($temp);

            return $restored;
        }

        return Result::successWithArray(['temp' => $temp, 'landed' => $landed]);
    }

    /**
     * How many frames each stretch lacks before the keyframe it ends on, which mkvmerge stores after that
     * keyframe, and when that keyframe is shown. One whose packets cannot be read, which the log says, goes unsaid.
     *
     * @param list<array{float, float}> $landed
     * @return list<array{int, float}>
     */
    private function lostAtEnds(JoinedParts $joined, array $landed): array
    {
        $lost = [];
        foreach ($landed as $position => [, $to]) {
            $goesOn = isset($landed[$position + 1]) && $landed[$position + 1][0] <= $to + ExactCutPoint::SAME_FRAME;
            $read = $goesOn || $to >= $joined->durationSeconds - ExactCutPoint::SAME_FRAME ? null : $this->picturesAtKeyframes->before($joined->tempPath, $to)->log($this->resultHandler, __METHOD__);
            if ($read?->isSuccess() === true) {
                $lost[] = [count($read->getValue()), $to];
            }
        }

        return $lost;
    }

    /**
     * Cuts the stretches `$landed`, which start and end on keyframes, out of the joined file into a new
     * temp file with mkvmerge, and returns its path.
     *
     * Each stretch is written to a file of its own, and mkvmerge appends the files. Told to append the
     * stretches of one file to each other, it moves each one back by what it left out before it, and counts
     * that up to the end of the last packet it left out. A subtitle line that runs over the start of a stretch
     * then moved that stretch back by as long as the line had left, so its pictures and its sound lay over
     * those of the stretch before it, and without such a line its sound still lay over it by part of a packet.
     * Stretches that nothing was cut out between are one file.
     *
     * @param non-empty-list<string> $paths
     * @param list<array{float, float}> $landed Each stretch, in seconds from the start of the video.
     * @param list<array{float, float}> $inFile The same stretches, in seconds from the start of the file.
     * @return Result<string>
     */
    private function stretchesOnKeyframes(JoinedParts $joined, array $paths, array $landed, array $inFile): Result
    {
        $ranges = '';
        /** @var non-empty-list<array{float, float}> $pieces Where each file starts and ends in the joined file's video. */
        $pieces = [[$landed[0][0] ?? 0.0, $landed[0][0] ?? 0.0]];
        foreach ($landed as $index => [$from, $to]) {
            $last = count($pieces) - 1;
            $follows = $from <= $pieces[$last][1] + 0.0005;
            $ranges .= ($index === 0 ? '' : ($follows ? ',+' : ',')) . self::clock($inFile[$index][0]) . '-' . self::clock($inFile[$index][1]);
            if ($follows) {
                $pieces[$last][1] = $to;
            } else {
                $pieces[] = [$from, $to];
            }
        }
        // Several files stand beside the trimmed one while mkvmerge appends them, as in an exact trim.
        $size = FileRead::size($joined->tempPath);
        $kept = array_sum(array_map(static fn(array $piece): float => $piece[1] - $piece[0], $pieces));
        $pieceBytes = count($pieces) === 1 || $size->isFailure() ? 0 : (int) ($size->getValue() * min(1.0, $kept / max(0.001, $joined->durationSeconds)));
        $tempResult = $this->outputTemps->forSources($paths, 'mkv', $pieceBytes)->log($this->resultHandler, __METHOD__);
        if ($tempResult->isFailure()) {
            return $tempResult;
        }
        $temp = $tempResult->getValue();
        $files = new ExactCutFiles(
            fn(string $path) => $this->outputTemps->recordWritten($path, $paths[0]),
            function (string $path): void {
                $this->delete($path);
                $this->outputTemps->release($path);
            },
        );
        // mkvmerge puts the number of each file before the last dot of the name it is given.
        $output = count($pieces) === 1 ? $temp : TempDirectoryNames::besideWaiting($temp, '-stretch.mkv');
        $written = count($pieces) === 1 ? [$temp] : array_map(
            static fn(int $piece): string => TempDirectoryNames::besideWaiting($temp, sprintf('-stretch.mkv-%03d', $piece + 1)),
            array_keys($pieces),
        );
        if (count($pieces) > 1) {
            array_map($files->record(...), $written);
        }
        $cut = $this->execCommand->run($this->toolPaths->commandLine(ExternalTool::MkvMerge)
            ->with('-o', $output, '--split', 'parts:' . $ranges, '--no-chapters', $joined->tempPath))->log($this->resultHandler, __METHOD__);
        $problem = $cut->isFailureOrNoOp() || !array_all($written, static fn(string $path): bool => is_file(WindowsLongPath::forPhp($path)))
            ? Result::commandFailure('mkvmerge could not cut the stretches out of the joined file')->withCause($cut)
            : null;
        foreach ($problem === null ? $written : [] as $piece => $path) {
            // The file's own start is as it was, whatever its first keyframe shows before itself.
            $taken = $pieces[$piece][0] <= ExactCutPoint::SAME_FRAME ? null : $this->leadingPictures->takeOut($path)->log($this->resultHandler, __METHOD__);
            if ($taken?->isFailure() === true) {
                $this->logger->warning('A stretch can start with broken pictures, because those its first keyframe shows before itself could not be taken out.');
            }
        }
        if ($problem === null && count($pieces) > 1) {
            $appended = $this->appendedStretches($temp, $written, $pieces);
            $problem = $appended->isFailure() ? $appended : null;
        }
        $files->discardAll();
        if ($problem !== null) {
            $this->discard($temp);

            return $problem;
        }

        return Result::successWithString($temp, '', LogLevel::Debug);
    }

    /**
     * Appends the files of the stretches into `$temp`, each subtitle line that runs past the end of its
     * stretch ended there first, as {@see StretchLineEnds} explains.
     *
     * @param list<string> $written
     * @param list<array{float, float}> $pieces Where each file starts and ends in the joined file's video.
     * @return Result<null>
     */
    private function appendedStretches(string $temp, array $written, array $pieces): Result
    {
        $command = $this->toolPaths->commandLine(ExternalTool::MkvMerge)->with('-o', $temp);
        foreach ($written as $position => $stretch) {
            if ($position < count($written) - 1) {
                $first = $this->firstPicture($stretch, $pieces[$position][0]);
                $ended = $first->isFailure() ? $first : $this->lineEnds->endAt($stretch, $first->getValue()['inFile'] + $pieces[$position][1] - $pieces[$position][0])->log($this->resultHandler, __METHOD__);
                if ($ended->isFailure()) {
                    return Result::commandFailure('Could not end the subtitle lines at the end of a stretch')->withCause($ended);
                }
            }
            // The first stretch holds the attachments and the tags of the joined file, as each of them does.
            $command = $position === 0 ? $command->with($stretch) : $command->with('+', '--no-attachments', '--no-global-tags', $stretch);
        }
        $appended = $this->execCommand->run($command)->log($this->resultHandler, __METHOD__);

        return $appended->isFailureOrNoOp() || !is_file(WindowsLongPath::forPhp($temp))
            ? Result::commandFailure('mkvmerge could not join the stretches cut out of the joined file')->withCause($appended)
            : Result::success('', LogLevel::Debug);
    }

    /**
     * Where the picture a stretch starts on is in the file at `$path`, which starts with that stretch, in
     * seconds from the start of the file and from that of its video. A stretch that starts on a keyframe
     * can hold pictures the keyframe shows before itself, so the first picture of the video is not always it.
     *
     * @return Result<array{inFile: float, inVideo: float}>
     */
    private function firstPicture(string $path, float $from): Result
    {
        $timing = $this->ffprobe->videoTiming($path)->log($this->resultHandler, __METHOD__);
        if ($timing->isFailure()) {
            return Result::commandFailure('could not read where the video of the trimmed file starts')->withCause($timing);
        }
        $start = $timing->getValue()['start'];
        if ($from <= ExactCutPoint::SAME_FRAME) {
            return Result::successWithArray(['inFile' => $start, 'inVideo' => 0.0], '', LogLevel::Debug);
        }
        $read = $this->ffprobe->videoPackets($path, null, 1.0)->log($this->resultHandler, __METHOD__);
        $keyframe = $read->isFailure() ? null : array_find($read->getValue()['packets'], static fn(array $packet): bool => $packet[1]);
        if ($keyframe === null) {
            return Result::commandFailure('could not read the first keyframe of the trimmed file')->withCause($read);
        }

        return Result::successWithArray(['inFile' => $start + $keyframe[0], 'inVideo' => $keyframe[0]], '', LogLevel::Debug);
    }

    /**
     * Where each stretch cut on keyframes starts in the trimmed file at `$path`, as {@see placesOfStretches()} says.
     *
     * @param list<array{float, float}> $landed
     * @return Result<list<float>>
     */
    private function placesOnKeyframes(string $joinedPath, string $path, array $landed): Result
    {
        $lastShown = [];
        foreach (array_slice($landed, 0, -1) as [, $to]) {
            $read = $this->ffprobe->videoPackets($joinedPath, $to - 1.0, $to + 0.001)->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                return Result::commandFailure('Could not read the pictures of the joined file')->withCause($read);
            }
            // mkvmerge ends the stretch before the keyframe in the order the packets are stored, and
            // the pictures that keyframe shows before itself come after it.
            $before = [];
            foreach ($read->getValue()['packets'] as [$time, $isKeyframe]) {
                if ($isKeyframe && $time >= $to - ExactCutPoint::SAME_FRAME) {
                    break;
                }
                $before[] = $time;
            }
            $lastShown[] = $before === [] ? null : max($before);
        }
        $placed = $this->placesOfStretches($path, $landed, $lastShown, exactly: false);

        return $placed->isSuccess() ? $placed : Result::commandFailure('The trim ' . $placed->getMessage())->withCause($placed)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Where each stretch kept starts in the trimmed file at `$path`, in seconds from its start, or a failure
     * when the file does not play on from one stretch to the next: its picture stands still in an exact trim, or its
     * picture or its sound steps back. The length of the file does not tell, because a picture that stands
     * still for a second adds no more to it than the sound past the last picture may.
     *
     * The packets near each place two stretches meet are read. The last picture of the
     * stretch stands as far after the stretch's first as in the joined file, the next keyframe stored after
     * it starts the next stretch, and that one is due once the last picture was shown for as long as in the
     * joined file. Each stretch is timed from its own first
     * picture as it was found, so the sound past one mark is not counted at the next. A stretch from the
     * first picture on holds what the file has before it too, so it starts with the file.
     *
     * @param list<array{float, float}> $landed Each stretch kept, a start and an end in seconds from the start of the joined file's video.
     * @param list<float|null> $lastShown The time of the last picture of each stretch there, or null where it is not known.
     * @return Result<list<float>> The message of a failure is the rest of a sentence that starts with what cut the file.
     */
    private function placesOfStretches(string $path, array $landed, array $lastShown, bool $exactly): Result
    {
        // The first frame of an exact stretch was read before the stretches were joined.
        $begins = $this->firstPicture($path, $exactly ? 0.0 : $landed[0][0] ?? 0.0);
        if ($begins->isFailure()) {
            return $begins;
        }
        ['inFile' => $inFile, 'inVideo' => $first] = $begins->getValue();
        $videoStart = $inFile - $first;
        $placed = [($landed[0][0] ?? 0.0) <= ExactCutPoint::SAME_FRAME ? 0.0 : $inFile];
        foreach (array_slice($landed, 0, -1) as $position => [$from, $to]) {
            $mark = DurationFormatter::cutTenths($to);
            $before = $lastShown[$position] ?? null;
            $last = $first + ($before ?? $to) - $from;
            $read = $before === null ? null : $this->ffprobe->videoPackets($path, $last - 1.0, $last + self::HOLD_WINDOW_SECONDS)->log($this->resultHandler, __METHOD__);
            $packets = $read === null || $read->isFailure() ? [] : $read->getValue()['packets'];
            // Both files hold a time to the thousandth, so the last picture can stand a thousandth or two off.
            $lastAt = array_find_key($packets, static fn(array $packet): bool => abs($packet[0] - $last) <= 0.0025);
            if ($before === null || $read === null || $lastAt === null) {
                return Result::commandFailure('could not read the pictures of the trimmed file at the mark at ' . $mark)->withCause($read ?? Result::logicFailure('The frame before the mark is not known'));
            }
            $after = array_slice($packets, $lastAt + 1);
            $nextAt = array_find_key($after, static fn(array $packet): bool => $packet[1]);
            $next = $nextAt === null ? $last + self::HOLD_WINDOW_SECONDS : $after[$nextAt][0];
            $stepsBack = $nextAt === null ? -INF : $last - min($next, ...array_map(static fn(array $packet): float => $packet[0], array_slice($after, $nextAt)));
            if ($stepsBack > -ExactCutPoint::SAME_FRAME) {
                return Result::commandFailure(sprintf('wrote a file whose picture steps back by %s at the mark at %s', DurationFormatter::preciseSeconds(max(0.001, $stepsBack)), $mark));
            }
            $held = $next - $last - ($to - $before);
            if ($held > self::LONGEST_HOLD_SECONDS && $exactly) {
                return Result::logicFailure(sprintf(
                    'wrote a trimmed file whose picture stands still for %s%s at the mark at %s',
                    $nextAt === null ? 'at least ' : '',
                    DurationFormatter::preciseSeconds($held),
                    $mark,
                ));
            }
            $sound = $this->soundStepsBack($path, $videoStart + $last, $videoStart + $next);
            if ($sound->isFailure()) {
                return Result::commandFailure('could not read the sound of the trimmed file at the mark at ' . $mark)->withCause($sound);
            }
            if ($sound->getValue() > 0.0) {
                return Result::commandFailure(sprintf('wrote a file whose sound steps back by %s at the mark at %s', DurationFormatter::preciseSeconds($sound->getValue()), $mark));
            }
            $first = $next;
            $placed[] = $videoStart + $next;
        }

        return Result::successWithArray($placed, '', LogLevel::Debug);
    }

    /**
     * How far the sound of the file at `$path` steps back where a stretch starts with the picture at
     * `$next`, after one whose last picture is at `$last`, in seconds in the file's own times, or 0. The packets a track stores after that
     * picture are compared with those it stores before it, so a step a part itself holds is not counted.
     *
     * @return Result<float>
     */
    private function soundStepsBack(string $path, float $last, float $next): Result
    {
        $read = $this->ffprobe->pictureAndSoundPackets($path, $last - 1.0, $next + 1.0)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        ['video' => $video, 'packets' => $packets] = $read->getValue();
        $latest = [];
        $starts = false;
        $steps = 0.0;
        foreach ($packets as [$track, $time, $isKeyframe]) {
            if ($track === $video) {
                $starts = $starts || ($isKeyframe && abs($time - $next) <= 0.0025);
            } elseif (!$starts) {
                $latest[$track] = max($latest[$track] ?? $time, $time);
            } elseif (isset($latest[$track])) {
                $steps = max($steps, $latest[$track] - $time);
            }
        }

        return Result::successWithFloat($steps > ExactCutPoint::SAME_FRAME ? $steps : 0.0, '', LogLevel::Debug);
    }

    /** Seconds re-encoded at a mark in words, to the tenth, such as "1.2 seconds" or "1 second". */
    private static function secondsWords(float $seconds): string
    {
        $tenths = number_format($seconds, 1, '.', '');

        return $tenths === '1.0' ? '1 second' : rtrim(rtrim($tenths, '0'), '.') . ' seconds';
    }

    /**
     * The first keyframe at or after `$seconds` in the video of `$path`, or `$seconds` itself at the
     * start or the end of the file, where the stream begins or ends, or null when no keyframe follows
     * `$seconds` to the end of the file.
     *
     * The packets are read a window at a time, the first {@see KEYFRAME_WINDOW_SECONDS} long and each
     * later one twice as long up to {@see KEYFRAME_WINDOW_MOST_SECONDS}, so a keyframe that stands
     * near is found without a read of the rest of the file, and one that stands far is found too.
     *
     * @return Result<float|null>
     */
    private function keyframeAtOrAfter(string $path, float $seconds, float $duration): Result
    {
        if ($seconds <= 0.0005 || $seconds >= $duration - 0.0005) {
            return Result::successWithFloat($seconds <= 0.0005 ? 0.0 : $duration);
        }
        $window = self::KEYFRAME_WINDOW_SECONDS;
        for ($from = $seconds; $from < $duration; $from += $window, $window = min(self::KEYFRAME_WINDOW_MOST_SECONDS, $window * 2)) {
            $read = $this->ffprobe->keyframeTimes($path, $from - 1.0, $from + $window)->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                return $read;
            }
            $found = array_find($read->getValue()['times'], static fn(float $time): bool => $time >= $seconds - 0.0005);
            if ($found !== null) {
                return Result::successWithFloat(min($duration, $found));
            }
        }

        return Result::success('No keyframe follows', LogLevel::Debug);
    }

    /**
     * The last keyframe before `$seconds` in the video of `$path`, which ffprobe reads from the
     * keyframe at or before a second earlier, or 0 when it reads none.
     *
     * @return Result<float>
     */
    private function keyframeBefore(string $path, float $seconds): Result
    {
        $read = $this->ffprobe->videoPackets($path, $seconds - 1.0, $seconds)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        $before = array_filter($read->getValue()['packets'], static fn(array $packet): bool => $packet[1] && $packet[0] < $seconds - 0.0005);

        return Result::successWithFloat($before === [] ? 0.0 : max(array_map(static fn(array $packet): float => $packet[0], $before)));
    }

    /** A time as mkvmerge reads it in a split, in whole milliseconds, such as "600000ms". */
    private static function clock(float $seconds): string
    {
        return (int) round($seconds * 1000) . 'ms';
    }

    /**
     * Where a part starts in its own times, in seconds, or 0 for one that starts before zero, and how long
     * after that its video starts. Both are 0 for a part whose start cannot be read, which the log says.
     *
     * @return array{fileStart: float, videoAfter: float}
     */
    private function timingOf(string $path): array
    {
        $timing = $this->ffprobe->videoTiming($path)->log($this->resultHandler, __METHOD__);
        if ($timing->isFailure()) {
            return ['fileStart' => 0.0, 'videoAfter' => 0.0];
        }
        ['start' => $start, 'fileStart' => $fileStart] = $timing->getValue();
        $fileStart = max(0.0, $fileStart);

        return ['fileStart' => $fileStart, 'videoAfter' => max(0.0, round($start - $fileStart, 6))];
    }

    /**
     * The options that move part 1 to start at zero when its own times start later. mkvmerge does so for
     * every other container and for each part it appends, but it keeps the times of a Matroska file it
     * reads first, which a copy of a recording can start hours from zero. The starts of the later parts,
     * which their subtitles and chapters are placed by, then counted those hours too.
     *
     * @param array<array-key, mixed> $identified Part 1 as mkvmerge identifies it.
     * @return list<string>
     */
    private static function startAtZero(array $identified, float $fileStart): array
    {
        $milliseconds = (int) round($fileStart * 1000);
        // What mkvmerge found in the file, because another container can carry a Matroska file's extension.
        $container = is_array($identified['container'] ?? null) ? $identified['container'] : [];
        if ($milliseconds < 1 || Cast::toString($container['type'] ?? null) !== 'Matroska') {
            return [];
        }
        $options = [];
        foreach (PartTrack::listFrom($identified) as $track) {
            if ($track->id !== null) {
                array_push($options, '--sync', $track->id . ':-' . $milliseconds);
            }
        }

        return $options;
    }

    /**
     * The options that leave out of each later part the attachments an earlier part has too, such as
     * the cover of every part of an MP4. mkvmerge itself drops only one with the same UID.
     *
     * @param list<array<array-key, mixed>> $identified
     * @return list<list<string>>
     */
    private static function attachmentOptions(array $identified): array
    {
        $options = [];
        $seen = [];
        foreach ($identified as $part) {
            $kept = [];
            $repeated = false;
            foreach (is_array($part['attachments'] ?? null) ? $part['attachments'] : [] as $attachment) {
                $id = is_array($attachment) ? Cast::toIntOrNull($attachment['id'] ?? null) : null;
                if (!is_array($attachment) || $id === null) {
                    continue;
                }
                $key = implode("\0", array_map(
                    static fn(string $name): string => Cast::toString($attachment[$name] ?? null),
                    ['file_name', 'content_type', 'description', 'size'],
                ));
                if (isset($seen[$key])) {
                    $repeated = true;
                    continue;
                }
                $seen[$key] = true;
                $kept[] = (string) $id;
            }
            $options[] = match (true) {
                !$repeated    => [],
                $kept === []  => ['--no-attachments'],
                default       => ['--attachments', implode(',', $kept)],
            };
        }

        return $options;
    }

    /** Deletes a temp output that will not be installed and drops its ledger row. */
    public function discard(string $temp): void
    {
        $this->delete($temp);
        $this->outputTemps->release($temp);
    }

    private function delete(string $path): void
    {
        if (is_file(WindowsLongPath::forPhp($path)) && !@unlink(WindowsLongPath::forPhp($path))) {
            $this->logger->warning('Could not remove a temporary file: ' . LogText::path($path), LogCategory::forClass(self::class));
        }
    }

    /**
     * The joined output with its chapters written, once its tracks, its part starts, and its
     * length add up.
     *
     * @param non-empty-list<string> $paths
     * @param list<array<array-key, mixed>> $identified
     * @param list<MediaInfoRecord> $records
     * @param list<string> $warnings
     * @param list<array{fileStart: float, videoAfter: float}> $timings Each part's, as {@see timingOf()} reads them.
     * @return Result<JoinedParts>
     */
    private function checkedOutput(string $temp, array $paths, array $identified, array $records, array $warnings, array $timings): Result
    {
        $written = $this->mkvMerge->readFresh($temp)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return Result::commandFailure('Could not read the joined file')->withCause($written);
        }
        if (self::trackTypes($written->getValue()) !== self::trackTypes($identified[0] ?? [])) {
            return Result::logicFailure('The joined file does not have the tracks of part 1')->withCategory(LogCategory::forClass(self::class));
        }

        $markedResult = $this->chapterXmlOf($temp, $temp)->log($this->resultHandler, __METHOD__);
        if ($markedResult->isFailure()) {
            return $markedResult;
        }
        $starts = JoinedChapters::startsIn($markedResult->getValue());
        if (count($starts) !== count($paths)) {
            return Result::logicFailure(sprintf('mkvmerge marked %d part starts for %d parts', count($starts), count($paths)))
                ->withCategory(LogCategory::forClass(self::class));
        }
        $starts[0] = 0.0;
        // mkvmerge marks a part at its first picture, and the part's own times count from its file's start.
        $zeros = array_map(static fn(float $start, int $index): float => $index === 0 ? 0.0 : max(0.0, $start - ($timings[$index]['videoAfter'] ?? 0.0)), $starts, array_keys($starts));

        $output = $this->recordOf($temp);
        $duration = $output === null ? 0.0 : self::lengthOf($output);
        $expected = array_sum(array_map(self::lengthOf(...), $records));
        if ($output === null || abs($duration - $expected) > self::SECONDS_OFF_PER_PART * count($paths)) {
            return Result::logicFailure(sprintf(
                'The joined file is %s long and the parts are %s together',
                DurationFormatter::position($duration),
                DurationFormatter::position($expected),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        $chapters = $this->writeChapters($temp, $paths, $identified, $starts, $zeros, array_column($timings, 'fileStart'));
        if ($chapters->isFailure()) {
            return $chapters;
        }

        $leftOut = array_filter(array_map(static fn(MediaInfoRecord $record): string => TracksLeftOut::between($record, $output), $records));

        return Result::successWithObject(new JoinedParts($temp, $starts, $duration, $warnings, array_first($leftOut) ?? '', zeros: $zeros), 'Joined ' . count($paths) . ' parts.', LogLevel::Debug);
    }

    /**
     * Writes the parts' own chapters into the output. Parts with no chapters keep the `Part N`
     * chapters mkvmerge wrote.
     *
     * @param non-empty-list<string> $paths
     * @param list<array<array-key, mixed>> $identified
     * @param list<float> $starts Where the first picture of each part is in the joined file, in seconds.
     * @param list<float> $zeros Where the start of each part's own file is there, in seconds.
     * @param list<float> $fileStarts Where each part starts in its own times, in seconds, which its chapters are in.
     * @return Result<null>
     */
    private function writeChapters(string $temp, array $paths, array $identified, array $starts, array $zeros, array $fileStarts): Result
    {
        $byPart = [];
        foreach ($paths as $index => $path) {
            $chapters = $this->chaptersOf($path, $identified[$index] ?? [], $temp);
            if ($chapters->isFailure()) {
                return $chapters;
            }
            $byPart[] = JoinedChapters::earlier($chapters->getValue(), $fileStarts[$index] ?? 0.0);
        }
        if (array_all($byPart, static fn(array $chapters): bool => $chapters === [])) {
            return Result::success('No part has chapters of its own.', LogLevel::Debug);
        }

        $file = TempDirectoryNames::besideWaiting($temp, self::CHAPTER_FILE_SUFFIX);
        $saved = $this->fileTransfer->writeFile($file, JoinedChapters::xml($byPart, $zeros, $starts), TransferOptions::labeled('joined-chapters'))
            ->log($this->resultHandler, __METHOD__);
        $edited = $saved->isFailure() ? $saved : $this->execCommand
            ->run($this->toolPaths->commandLine(ExternalTool::MkvPropEdit)->with($temp, '--chapters', $file))
            ->log($this->resultHandler, __METHOD__);
        $this->delete($file);
        if ($edited->isFailureOrNoOp()) {
            return Result::commandFailure('Could not write the chapters of the joined file')->withCause($edited);
        }

        return Result::success();
    }

    /**
     * One part's own chapters, or none for a part mkvmerge lists none in.
     *
     * @param array<array-key, mixed> $identified
     * @return Result<list<PartChapter>>
     */
    private function chaptersOf(string $path, array $identified, string $temp): Result
    {
        if (!is_array($identified['chapters'] ?? null) || $identified['chapters'] === []) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        if (in_array(strtolower(FileExtension::of($path)), self::MATROSKA_EXTENSIONS, true)) {
            $xml = $this->chapterXmlOf($path, $temp)->log($this->resultHandler, __METHOD__);

            return $xml->isFailure() ? $xml : Result::successWithArray(JoinedChapters::fromXml($xml->getValue()), '', LogLevel::Debug);
        }
        $named = $this->ffprobe->chapters($path)->log($this->resultHandler, __METHOD__);

        return $named->isFailure()
            ? Result::commandFailure('Could not read the chapters of a part')->withCause($named)
            : Result::successWithArray(JoinedChapters::fromNames($named->getValue()), '', LogLevel::Debug);
    }

    /**
     * A Matroska file's chapters as XML. mkvextract writes them to a file beside the temp
     * output, because what it prints on Windows is in the console's encoding.
     *
     * @return Result<string>
     */
    private function chapterXmlOf(string $path, string $temp): Result
    {
        $file = TempDirectoryNames::besideWaiting($temp, self::CHAPTER_FILE_SUFFIX);
        $extracted = $this->execCommand
            ->run($this->toolPaths->commandLine(ExternalTool::MkvExtract)->with($path, 'chapters', $file))
            ->log($this->resultHandler, __METHOD__);
        $size = FileRead::size($file);
        $xml = FileRead::contents($file, SettingsRegistry::TOOL_OUTPUT_MAX_BYTES);
        $this->delete($file);
        if ($size->isSuccess() && $size->getValue() > SettingsRegistry::TOOL_OUTPUT_MAX_BYTES) {
            return Result::invalidMetadataFailure("The chapters are too large to read\n" . LogText::path($path))->withCategory(LogCategory::forClass(self::class));
        }
        if ($extracted->isFailureOrNoOp() || $xml->isFailure()) {
            return Result::commandFailure("Could not read the chapters\n" . LogText::path($path))->withCause($extracted->isFailureOrNoOp() ? $extracted : $xml);
        }

        return Result::successWithString($xml->getValue(), '', LogLevel::Debug);
    }

    /**
     * @param array<array-key, mixed> $identified
     * @return list<string>
     */
    private static function trackTypes(array $identified): array
    {
        return array_map(static fn(PartTrack $track): string => $track->type, PartTrack::listFrom($identified));
    }

    private function recordOf(string $path): ?MediaInfoRecord
    {
        $read = $this->mediaInfo->getMediaInfoForPathInMemory($path)->log($this->resultHandler, __METHOD__);

        return $read->isFailure() ? null : $read->getValue();
    }

    /** The file's length in seconds, or 0 when it has none. */
    private static function lengthOf(MediaInfoRecord $record): float
    {
        return $record->general->duration ?? 0.0;
    }

    /**
     * mkvmerge's warnings with each part named by its file name, without its closing sentence
     * about support. A warning in another language has no such line, and is said in general.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    private static function warningsIn(string $output, array $paths): array
    {
        $lines = str_replace($paths, array_map(basename(...), $paths), preg_replace('/\r\n?/', "\n", $output) ?? '');
        preg_match_all(self::WARNING_LINE, $lines, $matches);

        return $matches[1] === []
            ? ['mkvmerge finished with warnings.']
            : array_map(static fn(string $line): string => trim(str_replace(self::SUPPORT_SENTENCE, '', $line)), $matches[1]);
    }
}
