<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\Cli\FinishedOutput;
use App\Core\Files\FileExtension;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Splitting\ExactCutEncoder;
use App\MediaProcessing\Splitting\ExactCutter;
use App\MediaProcessing\Splitting\LeadingPictures;
use App\MediaProcessing\Splitting\TimelineKeyframes;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\SplitOriginalInTrash;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputRepository;

/**
 * The Timeline kind of a staged output's adjustment, {@see StagedAdjustmentKind::Timeline}: the
 * dialog that shows a file's marks on its timeline with the places the task found for them, and
 * runs the task again with the marks a person set. Split Multi-Episode Files offers it as Adjust
 * Cuts on a staged split, and as Choose Where to Cut on a file it left whole because it found no
 * break for a cut. Join Video Parts offers it as Trim at the Joins, declared with `removes`, on
 * the joined file that waits, where a person marks the stretches to cut out and the dialog marks
 * each join, and nothing is found for the person.
 *
 * The task carries what the dialog draws in its file report as the adjustment, the timeline its
 * run read: the file's length, the marks it used, the marks it expected, each mark's search window,
 * and the black stretches and chapter marks in them. The dialog opens on the marks the task used,
 * and picks none of the places for the person. The keyframes near a mark are read when the dialog
 * asks, because a stream copy starts a part on the first keyframe at or after its cut.
 *
 * Apply runs the task with a plan of the person's marks in milliseconds and the episode each part
 * becomes, which the task's planClass reads. A staged output is replaced through
 * {@see StagedRerun}, so its old parts go to the trash only once the new parts exist. Beside Apply
 * the person chooses whether the new parts wait in Staged Files or are installed at once, which
 * the run takes as its Finished Output.
 */
class TimelineAdjustment
{
    /** How far on each side of a mark the dialog reads keyframes, in seconds. */
    public const float KEYFRAME_REACH_SECONDS = 15.0;

    /** Apply's choice that the new parts wait in Staged Files. */
    public const string THEN_WAIT = 'wait';

    /** Apply's choice that the new parts are installed at once. */
    public const string THEN_INSTALL = 'install';

    public function __construct(
        private readonly StagedOutputRepository    $stagedOutputs,
        private readonly TaskFileHistoryRepository $fileHistory,
        private readonly TaskJobRepository         $taskJobRepository,
        private readonly TaskRegistry              $taskRegistry,
        private readonly StagedRerun               $rerun,
        private readonly TaskHandler               $taskHandler,
        private readonly MediaFileRepository       $mediaFileRepository,
        private readonly FfprobeClient             $ffprobe,
        private readonly UnreachableRootGuard      $rootGuard,
        private readonly ResultHandler             $resultHandler,
        private readonly ExactCutter               $exactCutter,
        private readonly LeadingPictures           $leadingPictures,
    ) {}

    /**
     * What the dialog draws for staged row `$stagedId`, which opens on the marks the row was cut at.
     *
     * @return Result<array<string, mixed>>
     */
    public function forStaged(int $stagedId): Result
    {
        $staged = $this->stagedRow($stagedId);
        if ($staged->isFailure()) {
            return $staged;
        }
        ['row' => $row, 'definition' => $definition, 'adjustment' => $declared] = $staged->getValue();
        $timeline = self::timelineOf($row->report);
        if ($timeline === null) {
            return self::refusal('This output was staged before ' . $definition->getLabel() . ' kept its timeline, so its ' . $declared->text('marks') . NameMark::fromStars(' cannot be adjusted here. *Run Again with Other Options* runs it again.'));
        }
        // A timeline of stretches to cut out is the output's, so it plays the output that waits.
        $output = $declared->flag('removes') ? self::replacementIndex($row) : null;
        $exact = $this->exactCutsOf($definition, $this->jobOptions($row->jobId));
        if ($output !== null) {
            return Result::successWithArray(self::dialog($definition, $declared, $declared->text('label'), $timeline) + $exact + [
                'source' => 'staged',
                'staged_id' => $row->id,
                'file_name' => PathNormalizer::baseName($row->files[$output]->finalPath),
                'play' => ['file_id' => 0, 'staged_id' => $row->id, 'index' => $output, 'ext' => strtolower(FileExtension::of($row->files[$output]->finalPath))],
            ], 'Read the timeline of the staged output.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $inTrash = $this->originalInTrash($row);

        return Result::successWithArray(self::dialog($definition, $declared, $declared->text('label'), $timeline) + $exact + [
            'source' => 'staged',
            'staged_id' => $row->id,
            'file_name' => PathNormalizer::baseName($row->sourcePath),
            'play' => ['file_id' => $inTrash === null ? $row->mediaFileId : 0, 'staged_id' => $row->id, 'index' => $inTrash, 'ext' => strtolower(FileExtension::of($row->sourcePath))],
        ], 'Read the timeline of the staged output.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What the dialog draws for the file `$mediaFileId` that run `$jobId` skipped, which opens on
     * the marks the run found, and where it found none, the place it expected. With `$jobId` 0, as
     * the file's menu asks, the run is the last one that left a timeline for the file.
     *
     * @return Result<array<string, mixed>>
     */
    public function forSkipped(int $jobId, int $mediaFileId): Result
    {
        // A file whose split waits in Staged Files now opens on the cuts of that output, from the
        // file menu and from the row of an earlier run that skipped it alike, so Apply replaces
        // the output rather than meeting the staging skip.
        $waiting = $mediaFileId > 0 ? $this->waitingTimelineRow($mediaFileId) : Result::successWithNullableInt(null);
        if ($waiting->isFailure() || $waiting->getValue() !== null) {
            return $waiting->isFailure() ? $waiting : $this->forStaged(Cast::toInt($waiting->getValue()));
        }
        if ($jobId < 1 && $mediaFileId > 0) {
            $latest = $this->fileHistory->findLatestTimelineJob($mediaFileId)->log($this->resultHandler, __METHOD__);
            if ($latest->isFailure()) {
                return $latest;
            }
            $jobId = $latest->getValue();
            if ($jobId < 1) {
                return self::refusal(NameMark::fromStars('No run of *Split Multi-Episode Files* has left cuts to choose from for this file yet. Run the task on it, and a file it leaves whole because it finds no break opens here.'));
            }
        }
        $skipped = $this->skippedFile($jobId, $mediaFileId);
        if ($skipped->isFailure()) {
            return $skipped;
        }
        ['path' => $path, 'definition' => $definition, 'adjustment' => $declared, 'timeline' => $timeline, 'options' => $options] = $skipped->getValue();

        return Result::successWithArray(self::dialog($definition, $declared, Cast::toString($timeline['label'] ?? $declared->text('label')), $timeline) + $this->exactCutsOf($definition, $options) + [
            'source' => 'skipped',
            'job_id' => $jobId,
            'media_file_id' => $mediaFileId,
            'file_name' => PathNormalizer::baseName($path),
            'play' => ['file_id' => $mediaFileId, 'staged_id' => 0, 'index' => null, 'ext' => strtolower(FileExtension::of($path))],
        ], 'Read the timeline of the skipped file.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the file menu offers Episode Cuts on library file `$mediaFileId`: its split waits in
     * Staged Files, or the last run that left a timeline for it skipped it because it
     * found no break for a cut. The menu asks when it opens, so the Media Table reads nothing for it.
     *
     * @return Result<bool>
     */
    public function offeredFor(int $mediaFileId): Result
    {
        if ($mediaFileId < 1) {
            return Result::successWithBool(false);
        }
        $waiting = $this->waitingTimelineRow($mediaFileId);
        if ($waiting->isFailure() || $waiting->getValue() !== null) {
            return $waiting->isFailure() ? $waiting : Result::successWithBool(true);
        }

        return $this->fileHistory->latestTimelineSkipped($mediaFileId)->log($this->resultHandler, __METHOD__);
    }

    /**
     * The id of the staged row of library file `$mediaFileId` that waits with a timeline to adjust,
     * or null when none does.
     *
     * @return Result<int|null>
     */
    private function waitingTimelineRow(int $mediaFileId): Result
    {
        // Each task that offers a timeline is asked for the file's own row, because the menu asks
        // on every open, and reading every waiting row took 0.9 s with 20,000 rows waiting. Only a
        // task whose first adjustment is a timeline is asked, because Episode Cuts belongs to a
        // split, while a join, whose Trim at the Joins comes after Choose Parts, has no place here.
        foreach ($this->taskRegistry->all() as $definition) {
            if (($definition->stagedAdjustments()[0] ?? null)?->kind !== StagedAdjustmentKind::Timeline) {
                continue;
            }
            $found = $this->stagedOutputs->findWaitingFor($definition->getKey(), $mediaFileId)->log($this->resultHandler, __METHOD__);
            if ($found->isFailure()) {
                return $found;
            }
            $row = $found->getValue();
            if ($row instanceof StagedOutput && ($row->report?->adjustment['kind'] ?? null) === StagedAdjustmentKind::Timeline->value) {
                return Result::successWithNullableInt($row->id);
            }
        }

        return Result::successWithNullableInt(null);
    }

    /**
     * The keyframes within {@see KEYFRAME_REACH_SECONDS} of `$at` in the original of staged row
     * `$stagedId`, or, with `$stagedId` 0, in library file `$mediaFileId`, the length of one frame,
     * which the dialog's arrow keys step by, how long after the start of the file its video starts,
     * why the file keeps the cuts a copy makes with Exact Cuts on, and for a file Exact Cuts cuts, how
     * far back a cut at each frame there re-encodes and whether the run cuts at each place there exactly, as
     * {@see TimelineKeyframes::places()} says, all from one read of the packets.
     *
     * With `$wide` the packets are read from twice as far, for a place an earlier read could not tell, and
     * `$indexed` is what that read told of how the file is read. `$opens` says that the dialog opens with this read,
     * which then also reads the start of an MP4, M4V, or MOV once, because it can keep the whole file from being cut exactly.
     *
     * `lost_before` holds each keyframe there that is shown after pictures stored behind it, with how many of those a
     * cut on it leaves out, as {@see LeadingPictures} says. Whether they need the pictures before the keyframe is asked of the
     * one nearest `$at` alone, because an encoder writes the groups of a file alike.
     *
     * @return Result<array{times: list<float>, frame: float, video_start: float, exact_refusal: ?string, lost_before: list<array{float, int}>, reencoded_from: list<array{float, float}>, exact_places: list<array{float, float, ?string, ?float}>, indexed: ?bool}>
     */
    public function keyframes(int $stagedId, int $mediaFileId, float $at, bool $wide = false, ?bool $indexed = null, bool $opens = false): Result
    {
        $removes = false;
        if ($stagedId > 0) {
            $staged = $this->stagedRow($stagedId);
            if ($staged->isFailure()) {
                return $staged;
            }
            $row = $staged->getValue()['row'];
            $removes = $staged->getValue()['adjustment']->flag('removes');
            $output = $removes ? self::replacementIndex($row) : null;
            $inTrash = $output === null ? $this->originalInTrash($row) : null;
            $path = match (true) {
                $output !== null => $row->files[$output]->tempPath,
                $inTrash !== null => $row->files[$inTrash]->finalPath,
                default => $row->sourcePath,
            };
        } else {
            $paths = $this->mediaFileRepository->findLiveFilePathsByIds([$mediaFileId])->log($this->resultHandler, __METHOD__);
            if ($paths->isFailure()) {
                return $paths;
            }
            $path = $paths->getValue()[$mediaFileId] ?? '';
            if ($path === '') {
                return Result::fileNotFoundFailure('The file is no longer in the library.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
        }

        // The start of a file is read with no seek, as the run reads it.
        $reach = $wide ? 2 * self::KEYFRAME_REACH_SECONDS : self::KEYFRAME_REACH_SECONDS;
        $from = $at <= $reach ? null : $at - $reach;
        $to = $at + $reach;
        $read = $this->ffprobe->videoPackets($path, $from, $to)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        ['start' => $start, 'fileStart' => $fileStart, 'frame' => $frame, 'packets' => $packets, 'untimed' => $untimed] = $read->getValue();
        // Why the file keeps the cuts a stream copy makes with Exact Cuts on, which the dialog says
        // under the strips, or null when it is cut exactly.
        $refusal = $this->exactCutter->refusal($path) ?? ($untimed > 0 ? ExactCutEncoder::untimed() : null) ?? ($opens ? $this->exactCutter->openingRefusal($path) : null);

        return Result::successWithArray([
            'times' => TimelineKeyframes::times($packets, $from ?? 0.0, $to),
            'frame' => $frame,
            'video_start' => round($start - $fileStart, 6),
            'exact_refusal' => $refusal,
            'lost_before' => $this->lostBefore($path, $packets, $at, $start - $fileStart, $removes),
            'reencoded_from' => $refusal === null ? TimelineKeyframes::reencodedFrom($packets, $from ?? 0.0, $to) : [],
            'exact_places' => $refusal === null
                ? TimelineKeyframes::places($packets, $from, $to, max(0.0, $at - self::KEYFRAME_REACH_SECONDS), $at + self::KEYFRAME_REACH_SECONDS, $wide ? null : $at, $indexed)
                : [],
            'indexed' => $indexed ?? TimelineKeyframes::startsOnAKeyframe($packets, $from),
        ], 'keyframes', LogLevel::Debug);
    }

    /**
     * How many pictures a cut on each keyframe among `$packets` leaves out, as {@see keyframes()} gives it. A trim
     * leaves out every one the keyframe shows before itself, because what follows the mark is cut out.
     *
     * @param list<array{float, bool}> $packets
     * @return list<array{float, int}>
     */
    private function lostBefore(string $path, array $packets, float $at, float $videoStart, bool $removes): array
    {
        $leading = [];
        $nearest = null;
        foreach ($packets as [$time, $isKeyframe]) {
            $before = $isKeyframe ? LeadingPictures::of($packets, $time) : [];
            if ($before !== []) {
                $leading[] = [$time, $before];
                $nearest = $nearest === null || abs($time - $at) < abs($nearest[0] - $at) ? [$time, $before] : $nearest;
            }
        }
        if ($nearest !== null && !$removes) {
            $need = $this->leadingPictures->needEarlier($path, $nearest[0], $nearest[1], $videoStart)->log($this->resultHandler, __METHOD__);
            if ($need->isFailure() || !in_array(true, $need->getValue(), true)) {
                return [];
            }
        }

        return array_map(static fn(array $keyframe): array => [$keyframe[0], count($keyframe[1])], $leading);
    }

    /**
     * The dialog's Exact Cuts switch for a task that declares the option, at the value the run had,
     * or nothing for a task that does not.
     *
     * @param array<string, mixed> $options The run's options.
     * @return array{exact_cuts?: bool}
     */
    private function exactCutsOf(TaskDefinition $definition, array $options): array
    {
        $defaults = $definition->getDefaultOptions();
        if (!array_key_exists(ExactCutsOption::KEY, $defaults)) {
            return [];
        }

        return ['exact_cuts' => Cast::toBool($options[ExactCutsOption::KEY] ?? $defaults[ExactCutsOption::KEY], ExactCutsOption::DEFAULT)];
    }

    /**
     * The options of run `$jobId`, or none when the run is gone, which the task's defaults then answer for.
     *
     * @return array<string, mixed>
     */
    private function jobOptions(int $jobId): array
    {
        if ($jobId < 1) {
            return [];
        }
        $job = $this->taskJobRepository->getById($jobId)->log($this->resultHandler, __METHOD__);

        return $job->isFailure() ? [] : $job->getValue()->taskOptions();
    }

    /**
     * The options Apply runs with besides Finished Output: Exact Cuts as the dialog's switch set it,
     * or nothing when the dialog sent none.
     *
     * @return array<string, mixed>
     */
    private static function exactOption(?bool $exactCuts): array
    {
        return $exactCuts === null ? [] : [ExactCutsOption::KEY => $exactCuts];
    }

    /**
     * Runs the task again for staged row `$stagedId` with the person's marks, and the old output
     * goes to the trash once the new one exists. A timeline of stretches to cut out takes
     * `$trimsMs`, each stretch's start and end in the output's own time.
     *
     * @param list<int> $cutsMs
     * @param list<int> $episodes
     * @param list<array{int, int}> $trimsMs
     * @return Result<mixed>
     */
    public function applyStaged(int $stagedId, array $cutsMs, array $episodes, string $then, array $trimsMs = [], ?bool $exactCuts = null): Result
    {
        $staged = $this->stagedRow($stagedId);
        if ($staged->isFailure()) {
            return $staged;
        }
        $row = $staged->getValue()['row'];
        if ($staged->getValue()['adjustment']->flag('removes')) {
            return $this->applyTrims($row, $staged->getValue()['definition'], $trimsMs, $then, $exactCuts);
        }
        $plan = self::plan($row->mediaFileId, $row->sourcePath, $cutsMs, $episodes, self::timelineOf($row->report) ?? []);

        return $this->rerun->launch([$row->id], [FinishedOutput::OPTION => self::finishedOutput($then)] + self::exactOption($exactCuts), [], $plan);
    }

    /**
     * Runs the task on the file run `$jobId` skipped, with the person's marks.
     *
     * @param list<int> $cutsMs
     * @param list<int> $episodes
     * @return Result<mixed>
     */
    public function applySkipped(int $jobId, int $mediaFileId, array $cutsMs, array $episodes, string $then, ?bool $exactCuts = null): Result
    {
        $skipped = $this->skippedFile($jobId, $mediaFileId);
        if ($skipped->isFailure()) {
            return $skipped;
        }
        ['path' => $path, 'definition' => $definition, 'timeline' => $timeline, 'options' => $options] = $skipped->getValue();

        return $this->taskHandler->launch([
            'task_key' => $definition->getKey(),
            'target_paths' => [$path],
            'trigger_source' => TaskLifecycleService::PERSON,
            'origin' => TaskLifecycleService::PERSON,
            'options' => array_replace($options, ['dry_run' => false, FinishedOutput::OPTION => self::finishedOutput($then)] + self::exactOption($exactCuts)),
            'plan' => self::plan($mediaFileId, $path, $cutsMs, $episodes, $timeline),
        ])->asAnswer()->log($this->resultHandler, __METHOD__);
    }

    /**
     * The staged row, its task, and the task's Timeline declaration, or the refusal of a row that
     * is gone, being installed, or of a task that offers no timeline.
     *
     * @return Result<array{row: StagedOutput, definition: TaskDefinition, adjustment: StagedAdjustment}>
     */
    private function stagedRow(int $stagedId): Result
    {
        $found = $this->stagedOutputs->find($stagedId)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return $found;
        }
        $row = $found->getValue();
        if (!$row instanceof StagedOutput) {
            return Result::fileNotFoundFailure(NameMark::fromStars('This file no longer waits in *Staged Files*, because it was accepted or rejected.'), LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $busy = $this->stagedOutputs->idsBeingAccepted()->log($this->resultHandler, __METHOD__);
        if ($busy->isFailure()) {
            return $busy;
        }
        if (isset($busy->getValue()[$row->id])) {
            return self::refusal(PathNormalizer::baseName($row->sourcePath) . ' is being installed now, so it cannot be adjusted.');
        }
        $declared = $this->timelineTask($row->taskKey);
        if ($declared->isFailure()) {
            return $declared;
        }

        return Result::successWithArray(['row' => $row] + $declared->getValue());
    }

    /**
     * The file a run skipped with a timeline, its path now, its task and declaration, the timeline,
     * and the run's options.
     *
     * @return Result<array{path: string, definition: TaskDefinition, adjustment: StagedAdjustment, timeline: array<string, mixed>, options: array<string, mixed>}>
     */
    private function skippedFile(int $jobId, int $mediaFileId): Result
    {
        if ($jobId < 1 || $mediaFileId < 1) {
            return self::refusal('Invalid task run or file ID.');
        }
        $job = $this->taskJobRepository->getById($jobId)->log($this->resultHandler, __METHOD__);
        if ($job->isFailure()) {
            return Result::fileNotFoundFailure('Task not found: #' . $jobId, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $declared = $this->timelineTask($job->getValue()->taskKey);
        if ($declared->isFailure()) {
            return $declared;
        }
        $read = $this->fileHistory->findFileReport($jobId, $mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        $timeline = self::timelineOf($read->getValue()['report'] ?? null);
        if ($timeline === null) {
            return self::refusal('Task run #' . $jobId . ' left no timeline for this file, so its cuts cannot be set here.');
        }
        $paths = $this->mediaFileRepository->findLiveFilePathsByIds([$mediaFileId])->log($this->resultHandler, __METHOD__);
        if ($paths->isFailure()) {
            return $paths;
        }
        $path = $paths->getValue()[$mediaFileId] ?? '';
        if ($path === '') {
            return Result::fileNotFoundFailure('The file is no longer in the library.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $options = $job->getValue()->taskOptions();

        return Result::successWithArray(['path' => $path, 'timeline' => $timeline, 'options' => $options] + $declared->getValue());
    }

    /**
     * The task and its Timeline declaration, or the refusal of a task that offers none.
     *
     * @return Result<array{definition: TaskDefinition, adjustment: StagedAdjustment}>
     */
    private function timelineTask(string $taskKey): Result
    {
        $definition = $this->taskRegistry->get($taskKey);
        $declared = $definition?->stagedAdjustmentOf(StagedAdjustmentKind::Timeline);
        if ($definition === null || $declared === null) {
            return self::refusal(($definition?->getLabel() ?? 'This task') . ' offers no timeline to adjust.');
        }

        return Result::successWithArray(['definition' => $definition, 'adjustment' => $declared]);
    }

    /**
     * The timeline a report carries, or null for a report that carries none.
     *
     * @return array<string, mixed>|null
     */
    private static function timelineOf(?FileReport $report): ?array
    {
        $timeline = $report === null ? [] : $report->adjustmentOf(StagedAdjustmentKind::Timeline->value);

        return is_numeric($timeline['duration'] ?? null) ? $timeline : null;
    }

    /**
     * Runs the task again for staged row `$row` with its items as the output has them and every
     * stretch to cut out, in the time of the items joined whole: the stretches the output already
     * lost, and the person's, each moved past the stretches cut out before it.
     *
     * @param list<array{int, int}> $trimsMs Each stretch's start and end in the output's own time.
     * @return Result<mixed>
     */
    private function applyTrims(StagedOutput $row, TaskDefinition $definition, array $trimsMs, string $then, ?bool $exactCuts): Result
    {
        $timeline = self::timelineOf($row->report) ?? [];
        $durationMs = (int) round(Cast::toFloat($timeline['duration'] ?? 0) * 1000);
        $refusal = self::trimRefusal($trimsMs, $durationMs, $definition->getLabel());
        if ($refusal !== null) {
            return self::refusal($refusal);
        }
        $kept = self::pairs($timeline['kept'] ?? []);
        $whole = array_map(static fn(array $trim): array => [self::wholeTime($trim[0], $kept), self::wholeTime($trim[1], $kept)], $trimsMs);
        $earlier = [];
        foreach (is_array($timeline['trims'] ?? null) ? $timeline['trims'] : [] as $trim) {
            if (is_array($trim) && is_numeric($trim[0] ?? null) && is_numeric($trim[1] ?? null)) {
                $earlier[] = [Cast::toInt($trim[0]), Cast::toInt($trim[1])];
            }
        }
        $items = array_map(
            static fn(array $item): array => ['id' => $item['id'], 'kept' => $item['kept']],
            ItemsAdjustment::itemsOf($row->report === null ? [] : $row->report->adjustmentOf(StagedAdjustmentKind::ChooseItems->value)),
        );

        return $this->rerun->launch([$row->id], [FinishedOutput::OPTION => self::finishedOutput($then)] + self::exactOption($exactCuts), [], [
            'version' => 1,
            'entries' => [['media_file_id' => $row->mediaFileId, 'path' => $row->sourcePath, 'items' => $items, 'trims_ms' => self::merged([...$earlier, ...$whole])]],
        ]);
    }

    /**
     * Why the stretches to cut out cannot run, or null when they can: none is marked, one is
     * shorter than a second or reaches past the end, or together they cut out the whole file.
     *
     * @param list<array{int, int}> $trimsMs
     */
    private static function trimRefusal(array $trimsMs, int $durationMs, string $taskLabel): ?string
    {
        if ($trimsMs === []) {
            return 'Mark a stretch to cut out, so ' . $taskLabel . ' has something to trim.';
        }
        foreach ($trimsMs as [$from, $to]) {
            if ($to > $durationMs + 500 || $from < 0) {
                return 'A stretch to cut out ends within the joined file, which is ' . DurationFormatter::position($durationMs / 1000) . ' long.';
            }
            if ($to - $from < 1000) {
                return 'A stretch to cut out is at least a second long, and the one at ' . self::hundredths($from) . ' is shorter.';
            }
        }
        $cut = 0;
        foreach (self::merged($trimsMs) as [$from, $to]) {
            $cut += min($to, $durationMs) - $from;
        }

        return $cut >= $durationMs - 1000 ? 'Keep some of the joined file, because cutting out all of it leaves nothing.' : null;
    }

    /**
     * The time in the whole file of a time `$outputMs` in an output that keeps only the stretches
     * `$kept`, each a start and an end in seconds of the whole file, or the time itself for an
     * output that keeps everything.
     *
     * @param list<array{float, float}> $kept
     */
    private static function wholeTime(int $outputMs, array $kept): int
    {
        $before = 0.0;
        foreach ($kept as [$from, $to]) {
            $length = $to - $from;
            if ($outputMs / 1000 <= $before + $length + 0.0005) {
                return (int) round(($from + ($outputMs / 1000 - $before)) * 1000);
            }
            $before += $length;
        }

        return $kept === [] ? $outputMs : (int) round(($kept[array_key_last($kept)][1] + ($outputMs / 1000 - $before)) * 1000);
    }

    /**
     * The stretches in order with each overlap or touch joined into one.
     *
     * @param list<array{int, int}> $stretches
     * @return list<array{int, int}>
     */
    private static function merged(array $stretches): array
    {
        usort($stretches, static fn(array $left, array $right): int => $left[0] <=> $right[0]);
        /** @var list<array{int, int}> $merged */
        $merged = [];
        foreach ($stretches as [$from, $to]) {
            $last = array_key_last($merged);
            if ($last !== null && $from <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $to);
                continue;
            }
            $merged[] = [$from, $to];
        }

        return $merged;
    }

    /** A time in milliseconds as the dialog writes it, such as "10:00.00". */
    private static function hundredths(int $ms): string
    {
        return DurationFormatter::position($ms / 1000) . '.' . str_pad((string) (intdiv($ms, 10) % 100), 2, '0', STR_PAD_LEFT);
    }

    /** The index of the output that takes the original's place, such as a join's joined file, or null when there is none. */
    private static function replacementIndex(StagedOutput $row): ?int
    {
        foreach ($row->files as $index => $file) {
            if ($file->role->replaces()) {
                return $index;
            }
        }

        return null;
    }

    /**
     * The dialog's data the timeline and the declaration give.
     *
     * @param array<string, mixed> $timeline
     * @return array<string, mixed>
     */
    private static function dialog(TaskDefinition $definition, StagedAdjustment $declared, string $title, array $timeline): array
    {
        return [
            'title' => $title,
            'task_label' => $definition->getLabel(),
            'mark' => $declared->text('mark'),
            'marks' => $declared->text('marks'),
            'adds' => $declared->flag('adds'),
            'keyframes' => $declared->flag('keyframes'),
            'removes' => $declared->flag('removes'),
            'joins' => self::floats($timeline['joins'] ?? []),
            'duration' => Cast::toFloat($timeline['duration'] ?? 0),
            'cuts' => self::floats($timeline['cuts'] ?? []),
            'expected' => self::floats($timeline['expected'] ?? []),
            'windows' => self::pairs($timeline['windows'] ?? []),
            'blacks' => self::pairs($timeline['blacks'] ?? []),
            'chapters' => self::floats($timeline['chapters'] ?? []),
            'faint' => self::pairs($timeline['faint'] ?? []),
            'scenes' => self::floats($timeline['scenes'] ?? []),
            'season' => Cast::toInt($timeline['season'] ?? 0),
            'parts' => array_map(Cast::toInt(...), is_array($timeline['parts'] ?? null) ? array_values($timeline['parts']) : []),
            'episodes' => array_values(array_filter(array_map(
                static fn(mixed $episode): ?array => is_array($episode) ? ['number' => Cast::toInt($episode['number'] ?? 0), 'title' => Cast::toString($episode['title'] ?? '')] : null,
                is_array($timeline['episodes'] ?? null) ? array_values($timeline['episodes']) : [],
            ))),
        ];
    }

    /**
     * The plan of one file, with the timeline's places as its hints so the new output keeps them.
     *
     * @param list<int> $cutsMs
     * @param list<int> $episodes
     * @param array<string, mixed> $timeline
     * @return array<string, mixed>
     */
    private static function plan(int $mediaFileId, string $path, array $cutsMs, array $episodes, array $timeline): array
    {
        return [
            'version' => 1,
            'entries' => [[
                'media_file_id' => $mediaFileId,
                'path' => $path,
                'cuts_ms' => array_values($cutsMs),
                'episodes' => array_values($episodes),
                'hints' => [
                    'expected' => self::floats($timeline['expected'] ?? []),
                    'windows' => self::pairs($timeline['windows'] ?? []),
                    'blacks' => self::pairs($timeline['blacks'] ?? []),
                    'chapters' => self::floats($timeline['chapters'] ?? []),
                    'faint' => self::pairs($timeline['faint'] ?? []),
                    'scenes' => self::floats($timeline['scenes'] ?? []),
                ],
            ]],
        ];
    }

    /** The Finished Output Apply's choice runs with. */
    private static function finishedOutput(string $then): string
    {
        return $then === self::THEN_INSTALL ? FinishedOutput::Install->value : FinishedOutput::AlwaysWait->value;
    }

    /**
     * The index of the entry the original of a stopped split is at in the trash, or null when the
     * original is in its folder, as the Staged Files page decides it.
     */
    private function originalInTrash(StagedOutput $row): ?int
    {
        $index = SplitOriginalInTrash::archiveIndexOf($row);
        if ($index === null) {
            return null;
        }

        return $this->rootGuard->fileExists($row->sourcePath) === false && $this->rootGuard->fileExists($row->files[$index]->finalPath) === true ? $index : null;
    }

    /** @return list<float> */
    private static function floats(mixed $value): array
    {
        return is_array($value) ? array_values(array_map(Cast::toFloat(...), array_filter($value, is_numeric(...)))) : [];
    }

    /** @return list<array{float, float}> */
    private static function pairs(mixed $value): array
    {
        $pairs = [];
        foreach (is_array($value) ? $value : [] as $pair) {
            if (is_array($pair) && is_numeric($pair[0] ?? null) && is_numeric($pair[1] ?? null)) {
                $pairs[] = [Cast::toFloat($pair[0]), Cast::toFloat($pair[1])];
            }
        }

        return $pairs;
    }

    /** @return Result<never> */
    private static function refusal(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
