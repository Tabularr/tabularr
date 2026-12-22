<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\Files\FileExtension;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService;
use App\MediaProcessing\Subtitles\Inventory\WaitingVideoTracks;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\User\Subtitles\SubtitleSyncTaskOption;

/**
 * The Open Editor kind of a staged output's adjustment, {@see StagedAdjustmentKind::OpenEditor}:
 * what an editor Tabularr has opens on when a person adjusts a staged output in it, Edit Subtitles
 * on the step of the task that staged a subtitle, or Edit Tracks on a video with the presets of
 * the run and its plan for the video.
 *
 * The editor opens on the original, which stays in place while its output waits, with the options
 * of the run that staged it, so its preview shows what the task did and the choices it found, and
 * a person changes them there. The run the editor starts names the staged row it replaces, so
 * {@see \App\Tasks\Staging\StagedReplacement} sends the old output to the trash only once the new
 * one exists, and only for a run of the same task on the same file, as Run Again does. The new
 * output waits in Staged Files, because the person opened it from there and has not yet seen
 * the result.
 */
class EditorAdjustment
{
    public function __construct(
        private readonly StagedOutputRepository   $stagedOutputs,
        private readonly TaskJobRepository        $taskJobRepository,
        private readonly TaskRegistry             $taskRegistry,
        private readonly SubtitleInventoryService $subtitleInventory,
        private readonly EditDryRunOptions        $editDryRunOptions,
        private readonly ResultHandler            $resultHandler,
        private readonly WaitingVideoTracks       $waitingTracks,
    ) {}

    /** Why a track's Edit opens nothing, when the copy no longer lists the track. */
    public const string TRACK_GONE = 'This track is no longer in the copy that waits in *Staged Files*.';

    /**
     * What Edit Subtitles opens on for track `$track` of the copy that waits in staged row
     * `$stagedId`: the track's video, with the track alone checked, at the Edit step, where Apply
     * writes the person's cues into the copy. `replaces` is false, because the Apply changes the
     * copy and starts no run whose output takes the row's place.
     *
     * @return Result<array{staged_id: int, editor: string, step: string, video_ids: list<int>, folder: string, opened_ids: list<int>, opened_keys: list<string>, options: array<string, mixed>, replaces: bool}>
     */
    public function forStagedTrack(int $stagedId, int $track): Result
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
        foreach ($this->waitingTracks->forVideos([$row->mediaFileId])[$row->mediaFileId] ?? [] as $waiting) {
            if ($waiting->stagedId === $row->id && $waiting->track === $track) {
                return Result::successWithArray([
                    'staged_id' => $row->id,
                    'editor' => 'edit-subtitles',
                    'step' => 'edit',
                    'video_ids' => [$row->mediaFileId],
                    'folder' => '',
                    'opened_ids' => [],
                    'opened_keys' => [$waiting->key()],
                    'options' => [],
                    'replaces' => false,
                ], 'Read what the editor opens on.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
        }

        return self::refusal(NameMark::fromStars(self::TRACK_GONE));
    }

    /**
     * What the editor opens on for staged row `$stagedId`: the editor and its step, the videos it
     * lists, the subtitle files or embedded tracks it checks, the folder that holds a subtitle
     * file, and the options of the run that staged the row, limited to the task's own options.
     * Edit Tracks also opens on the presets of the run, by their IDs, the run's plan for the
     * video, and a notice when a preset of the run was changed or deleted since. A row whose
     * new subtitle files open themselves opens only the file at `$fileIndex` in the row's files
     * when one is named, as that file's own Edit Cues button asks.
     *
     * @return Result<array{staged_id: int, editor: string, step: string, video_ids: list<int>, folder: string, opened_ids: list<int>, opened_keys: list<string>, options: array<string, mixed>, preset_ids: list<int>, plan_entry: array<string, mixed>, notice: string}>
     */
    public function forStaged(int $stagedId, ?int $fileIndex = null): Result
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
        $definition = $this->taskRegistry->get($row->taskKey);
        $declared = $definition?->stagedAdjustmentOf(StagedAdjustmentKind::OpenEditor);
        if ($definition === null || $declared === null) {
            return self::refusal(($definition?->getLabel() ?? 'This task') . ' opens no editor on its staged output.');
        }
        $job = $this->taskJobRepository->getById($row->jobId)->log($this->resultHandler, __METHOD__);
        if ($job->isFailure()) {
            return Result::fileNotFoundFailure('The run that staged this file, task run #' . $row->jobId . ', is no longer recorded, so its options are not known.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $taskOptions = [];
        foreach ($definition->getOptionsSchema() as $field) {
            $key = is_array($field) ? Cast::toString($field['key'] ?? '') : '';
            if ($key !== '' && array_key_exists($key, $job->getValue()->taskOptions())) {
                $taskOptions[$key] = $job->getValue()->taskOptions()[$key];
            }
        }
        // A retime against the audio is the step Sync to Audio, which the run's method names.
        $step = $declared->text('step') === 'sync' && ($taskOptions[SubtitleSyncTaskOption::METHOD] ?? null) === SubtitleSyncTaskOption::METHOD_SPEECH
            ? 'speech'
            : $declared->text('step');
        $opening = [
            'staged_id' => $row->id,
            'editor' => $declared->text('editor'),
            'step' => $step,
            'video_ids' => [],
            'folder' => '',
            'opened_ids' => [],
            'opened_keys' => [],
            'options' => $taskOptions,
            'preset_ids' => [],
            'plan_entry' => [],
            'notice' => '',
        ];
        if ($declared->text('editor') === 'track-editor') {
            return $this->tracksOpening($opening, $row, $job->getValue());
        }
        // A subtitle file opens in its folder, checked by its own ID, as the file menu opens it.
        if (!FileTypeService::isPrimaryMediaExtension(FileExtension::of($row->sourcePath))) {
            return Result::successWithArray(['folder' => PathNormalizer::normalize(dirname($row->sourcePath)), 'opened_ids' => [$row->mediaFileId]] + $opening, 'Read what the editor opens on.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        // New subtitle files beside the video, as Add SRT Files from Image-Based Subtitles
        // writes them, open themselves in the Edit step, where Edit Subtitles lists them as waiting.
        $waiting = [];
        foreach ($row->files as $index => $file) {
            if (self::opensWaitingFile($row, $file) && ($fileIndex === null || $fileIndex === $index)) {
                $waiting[] = 'external:' . $row->mediaFileId . ':' . $file->tempPath;
            }
        }
        if ($waiting !== []) {
            return Result::successWithArray(['video_ids' => [$row->mediaFileId], 'opened_keys' => $waiting] + $opening, 'Read what the editor opens on.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $tracks = $this->subtitleInventory->tracksOf([$row->mediaFileId])->log($this->resultHandler, __METHOD__);
        if ($tracks->isFailure()) {
            return $tracks;
        }
        $keys = [];
        foreach ($tracks->getValue()[$row->mediaFileId] ?? [] as $source) {
            if (!$source->isImageBased()) {
                $keys[] = $source->key();
            }
        }

        return Result::successWithArray(['video_ids' => [$row->mediaFileId], 'opened_keys' => $keys] + $opening, 'Read what the editor opens on.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether Edit Subtitles opens this staged file itself, in the Edit step, rather than the
     * original: a new subtitle file beside a video, as Convert Embedded Picture Subtitles to SRT
     * Files writes one, which Edit Subtitles lists as waiting in Staged Files.
     */
    public static function opensWaitingFile(StagedOutput $row, StagedFile $file): bool
    {
        return $file->role === StagedFileRole::Beside && FileTypeService::isPrimaryMediaExtension(FileExtension::of($row->sourcePath));
    }

    /**
     * Edit Tracks' opening of a staged video: the video, the presets the run applied that are
     * still saved as the run used them, and the run's plan entry for the video, which holds the
     * edit the output has whether it came from the presets or from a person's hand edits.
     *
     * @param array{staged_id: int, editor: string, step: string, video_ids: list<int>, folder: string, opened_ids: list<int>, opened_keys: list<string>, options: array<string, mixed>, preset_ids: list<int>, plan_entry: array<string, mixed>, notice: string} $opening
     * @return Result<array{staged_id: int, editor: string, step: string, video_ids: list<int>, folder: string, opened_ids: list<int>, opened_keys: list<string>, options: array<string, mixed>, preset_ids: list<int>, plan_entry: array<string, mixed>, notice: string}>
     */
    private function tracksOpening(array $opening, StagedOutput $row, TaskJob $job): Result
    {
        $presets = $this->editDryRunOptions->presetsOf($job)->log($this->resultHandler, __METHOD__);
        if ($presets->isFailure()) {
            return $presets;
        }
        $entry = [];
        $entries = $job->plan()['entries'] ?? [];
        foreach (is_array($entries) ? $entries : [] as $candidate) {
            if (is_array($candidate) && Cast::toInt($candidate['media_file_id'] ?? 0) === $row->mediaFileId) {
                $entry = Cast::toStringKeyedArray($candidate);
                break;
            }
        }

        return Result::successWithArray([
            'video_ids' => [$row->mediaFileId],
            'preset_ids' => $presets->getValue()['ids'],
            'plan_entry' => $entry,
            'notice' => $presets->getValue()['unmatched'] > 0 ? 'A preset the staging run used was changed or deleted since, so it is not chosen.' : '',
        ] + $opening, NameMark::fromStars('Read what *Edit Tracks* opens on.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<never> */
    private static function refusal(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
