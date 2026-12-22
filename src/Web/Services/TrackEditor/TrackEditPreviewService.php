<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Core\Files\FileExtension;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoRecord;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\Compiler\TrackRecipeV2Compiler;
use App\Tasks\TrackEdit\Issues\TrackIssue;
use App\Tasks\TrackEdit\Issues\TrackIssueCode;
use App\Tasks\TrackEdit\Issues\TrackPresetIssueMapper;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Factory;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\TrackEditConversion;
use App\Tasks\TrackEdit\TrackPresetChain;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Tasks\User\Convert\EditTracks;
use App\Web\Services\PathActionPlanBuilder;

/**
 * Compiles the presets applied in Edit Tracks, saved and unsaved, against the selected files
 * with the compiler the launch uses.
 *
 * A file a preset skips stays out of the plan, and its reason is listed under `skipped` and
 * among the file's warnings so the editor shows it on the file.
 */
final class TrackEditPreviewService
{
    public function __construct(
        private readonly MediaFileRepository $mediaFileRepository,
        private readonly MediaInfoRepository $mediainfoRepository,
        private readonly TaskPresetRepository $taskPresetRepository,
        private readonly TrackSnapshotService $trackSnapshotService,
        private readonly TrackRecipeV2Parser $trackRecipeParser,
        private readonly TrackRecipeV2Compiler $trackRecipeCompiler,
        private readonly TrackEditorPresenter $presenter,
        private readonly LanguageUtils $languageUtils,
        private readonly ResultHandler $resultHandler,
        private readonly TaskRegistry $taskRegistry,
    ) {}

    /**
     * @param list<int> $fileIds
     * @return Result<array{plan:array{version:int,entries:list<array<string,mixed>>},issues:list<array<string,mixed>>,matchCounts:array<int,mixed>,skipped:list<array{media_file_id:int,reason:string}>}>
     */
    public function compile(array $fileIds, TrackPresetChain $chain): Result
    {
        $recipesResult = $this->recipes($chain);
        if ($recipesResult->isFailure()) {
            return $recipesResult;
        }
        $recipes = $recipesResult->getValue();
        $entries = [];
        $skipped = [];
        $issues = [];
        $matchCounts = [];
        foreach ($fileIds as $fileId) {
            $read = $this->mediaFileRepository->findFileById($fileId);
            if ($read->isFailure()) {
                return PathActionPlanBuilder::silentWhenFailed($read);
            }
            $file = $read->getValue();
            if ($file === null || $file->deletedAt !== null) {
                $skipped[] = ['media_file_id' => $fileId, 'reason' => 'The file is no longer in the library.'];
                continue;
            }
            $recordResult = $this->mediainfoRepository->findRecordByMediaFileId($fileId)
                ->log($this->resultHandler, __METHOD__);
            $record = $recordResult->isSuccess() ? $recordResult->getValue() : null;
            if (!$record instanceof MediaInfoRecord) {
                $skipped[] = ['media_file_id' => $fileId, 'reason' => NameMark::fromStars('The tracks of this file have not been read. Scan it, then open *Edit Tracks* again.')];
                continue;
            }
            $container = strtolower(FileExtension::of($file->filePath));
            $snapshot = $this->trackSnapshotService
                ->fromMediaInfo($record, $fileId, $file->filePath, $container, $file->originalLanguage)
                ->log($this->resultHandler, __METHOD__);
            if ($snapshot->isFailure()) {
                $skipped[] = ['media_file_id' => $fileId, 'reason' => ReaderMessage::of($snapshot)];
                continue;
            }
            // The dialog asks before it converts a video, so an edit only an MKV can hold is shown.
            [, $preview] = TrackEditConversion::compile($this->trackRecipeCompiler, $snapshot->getValue(), $recipes, $this->languageUtils->trackTitleNameMap(), TrackEditConversion::isConvertible($file->filePath));
            array_push($issues, ...TrackPresetIssueMapper::preview($preview));
            if ($preview->skipped) {
                $skipped[] = ['media_file_id' => $fileId, 'reason' => $preview->skipReason];
            } else {
                $entries[] = $this->presenter->entry($preview->toEntry());
            }
            $matchCounts[$fileId] = $preview->matchCounts;
        }
        foreach ($skipped as $skip) {
            if (!array_filter($issues, static fn(TrackIssue $issue): bool => $issue->mediaFileId === $skip['media_file_id'] && $issue->code === TrackIssueCode::PresetFileSkipped)) {
                $issues[] = new TrackIssue(TrackIssueCode::PresetFileSkipped, $skip['media_file_id'], [], $skip['reason']);
            }
        }
        if ($fileIds !== [] && $entries === [] && $skipped !== []) {
            $issues[] = new TrackIssue(TrackIssueCode::PresetAllSkipped, null, [], 'The selected presets skip every file, so nothing runs.');
        }
        return Result::successWithArray([
            'plan' => ['version' => 2, 'entries' => $entries],
            'issues' => TrackIssuePresenter::payload($issues),
            'matchCounts' => $matchCounts,
            'skipped' => $skipped,
        ]);
    }

    /**
     * Every applied preset's recipe, or why one of them cannot run.
     *
     * @return Result<list<TrackRecipeV2>>
     */
    public function recipes(TrackPresetChain $chain): Result
    {
        if ($chain->entries === []) {
            return Result::invalidArgumentFailure('Choose at least one preset.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $taskKey = $this->taskRegistry->keyFor(EditTracks::class);
        $stored = [];
        if ($chain->presetIds() !== []) {
            $found = $this->taskPresetRepository->getByIdsOrdered($chain->presetIds(), $taskKey)
                ->log($this->resultHandler, __METHOD__);
            if ($found->isFailure()) {
                return $found;
            }
            $stored = $found->getValue();
        }
        $recipes = [];
        foreach ($chain->presets($stored, $taskKey) as $preset) {
            $rawRecipe = $preset->options['track_recipe'] ?? null;
            if (!is_array($rawRecipe)) {
                return Result::invalidArgumentFailure('Selected preset has no valid track recipe.');
            }
            $appended = $this->appendRecipe($recipes, Cast::toStringKeyedArray($rawRecipe), $preset->presetName);
            if ($appended->isFailure()) {
                return $appended;
            }
            $recipes = $appended->getValue();
        }
        return Result::successWithArray($recipes);
    }

    /**
     * @param list<TrackRecipeV2> $recipes
     * @param array<string, mixed> $raw
     * @param string $label Preset Name, so a compiler warning can name its preset.
     * @return Result<list<TrackRecipeV2>>
     */
    private function appendRecipe(array $recipes, array $raw, string $label): Result
    {
        $parsed = $this->trackRecipeParser->parse($raw)->log($this->resultHandler, __METHOD__);
        if ($parsed->isFailure()) {
            return $parsed;
        }
        $recipes[] = TrackRecipeV2Factory::labeled($parsed->getValue(), $label);
        return Result::successWithArray($recipes);
    }

}
