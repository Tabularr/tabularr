<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Config\SettingsRegistry;
use App\Core\Files\FileExtension;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoRecord;
use App\Tasks\Plans\TrackEditPlan;
use App\Tasks\TrackEdit\Issues\TrackIssue;
use App\Tasks\TrackEdit\Issues\TrackIssueCode;
use App\Tasks\TrackEdit\Issues\TrackIssueSource;
use App\Tasks\TrackEdit\Issues\TrackOutputProjectionFactory;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Web\Services\PathActionPlanBuilder;

/** Diagnoses submitted edits against current server-owned metadata and source identities. */
final class TrackIssueRefreshService
{
    public function __construct(
        private readonly MediaFileRepository $files,
        private readonly MediaInfoRepository $records,
        private readonly TrackSnapshotService $snapshots,
        private readonly TrackIssueEvaluationService $evaluator,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * @param array<string,mixed> $raw
     * @return Result<TrackIssueReport>
     */
    public function evaluate(array $raw, bool $analyze = false, ?int $analyzeFileId = null): Result
    {
        $plan = TrackEditPlan::forDiagnosis($raw)->log($this->resultHandler, __METHOD__);
        if ($plan->isFailure()) {
            return $plan;
        }
        // The checks take every file the dialog opens, because a dialog whose checks cannot run
        // leaves a person editing files it says nothing about.
        if (count($plan->getValue()->entries()) > SettingsRegistry::TRACK_EDITOR_DIALOG_MAX_FILES) {
            return Result::invalidArgumentFailure(
                'The track checks take at most ' . CountFormatter::format(SettingsRegistry::TRACK_EDITOR_DIALOG_MAX_FILES) . ' files at once.',
            );
        }
        $issues = [];
        $projections = [];
        $availability = [];
        $seen = [];
        foreach ($plan->getValue()->entries() as $entry) {
            $read = $this->files->findFileById($entry->mediaFileId);
            if ($read->isFailure()) {
                return PathActionPlanBuilder::silentWhenFailed($read);
            }
            $file = $read->getValue();
            if (isset($seen[$entry->mediaFileId]) || $file === null || $file->deletedAt !== null
                || !PathNormalizer::equalsOnDisk($file->filePath, $entry->path)) {
                return Result::successWithObject(new TrackIssueReport([new TrackIssue(TrackIssueCode::StaleIdentity, $entry->mediaFileId, [], NameMark::fromStars('This file changed after *Edit Tracks* opened. Close it and open it again.'), sources: [new TrackIssueSource('track_check')])]));
            }
            $seen[$entry->mediaFileId] = true;
            $record = $this->records->findRecordByMediaFileId($entry->mediaFileId)->log($this->resultHandler, __METHOD__);
            $metadata = $record->isSuccess() ? $record->getValue() : null;
            if (!$metadata instanceof MediaInfoRecord) {
                $issues[] = new TrackIssue(TrackIssueCode::ProjectionUnavailable, $entry->mediaFileId, [], NameMark::fromStars('The tracks of this file have not been read. Scan it, then open *Edit Tracks* again.'), sources: [new TrackIssueSource('track_check')]);
                continue;
            }
            $snapshot = $this->snapshots->fromMediaInfo(
                $metadata,
                $entry->mediaFileId,
                $file->filePath,
                strtolower(FileExtension::of($file->filePath)),
                $file->originalLanguage,
            )->log($this->resultHandler, __METHOD__);
            if ($snapshot->isFailure()) {
                $issues[] = new TrackIssue(TrackIssueCode::ProjectionUnavailable, $entry->mediaFileId, [], 'The tracks of this file could not be checked.', sources: [new TrackIssueSource('track_check')]);
                continue;
            }
            $projection = TrackOutputProjectionFactory::entry($snapshot->getValue()->asEdited(), $entry)->log($this->resultHandler, __METHOD__);
            if ($projection->isFailure()) {
                return Result::successWithObject(new TrackIssueReport([new TrackIssue(TrackIssueCode::StaleIdentity, $entry->mediaFileId, [], NameMark::fromStars('The tracks of this file changed after *Edit Tracks* opened. Close it and open it again.'), sources: [new TrackIssueSource('track_check')])]));
            }
            $projections[] = $projection->getValue();
        }
        foreach ($projections as $projection) {
            if ($analyze && ($analyzeFileId === null || $analyzeFileId === $projection->source->mediaFileId)) {
                $this->evaluator->start($projection->source->mediaFileId, $projection->source->path);
            }
            $report = $this->evaluator->evaluate($projection);
            array_push($issues, ...$report->issues);
            $availability += $report->analysis;
        }
        return Result::successWithObject(new TrackIssueReport($issues, $availability));
    }
}
