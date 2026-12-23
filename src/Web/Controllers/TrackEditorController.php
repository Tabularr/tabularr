<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Core\Files\FileExtension;
use App\Core\Http\RequestJson;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaProcessing\Pipeline\Services\MovTrackLimits;
use App\MediaProcessing\Pipeline\Services\Mp4TrackDefaults;
use App\MediaServer\Notify\AskConnectionsOptionsResolver;
use App\MediaTable\Presets\UiPresetRepository;
use App\Tasks\Execution\EditorAdjustment;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Plans\TrackEditPlan;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackEditConversion;
use App\Tasks\TrackEdit\TrackEditDefaultProjection;
use App\Tasks\TrackEdit\TrackPresetChain;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Tasks\TrackEdit\TrackSourceMatcher;
use App\Tasks\User\Convert\EditTracks;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\InlineStatus;
use App\Web\Services\EditFileLimit;
use App\Web\Services\Files\CurrentFile;
use App\Web\Services\MixedEditSelectionResolver;
use App\Web\Services\PathActionPlanBuilder;
use App\Web\Services\StagedOutputNote;
use App\Web\Services\TrackEditor\TrackDetailedReads;
use App\Web\Services\TrackEditor\TrackEditorPresenter;
use App\Web\Services\TrackEditor\TrackEditorSelectionResolver;
use App\Web\Services\TrackEditor\TrackEditPreviewService;
use App\Web\Services\TrackEditor\TrackIssuePresenter;
use App\Web\Services\TrackEditor\TrackIssueRefreshService;
use App\Web\Templating\ViewRenderer;

/** HTTP adapter for Edit Tracks dialog, preview, and launch routes. */
final class TrackEditorController
{
    public function __construct(
        private readonly MediaFileRepository          $mediaFileRepository,
        private readonly MediaInfoRepository          $mediainfoRepository,
        private readonly ViewRenderer                 $viewRenderer,
        private readonly TaskHandler                  $taskHandler,
        private readonly LoggerInterface              $logger,
        private readonly ResultHandler                $resultHandler,
        private readonly TrackEditorSelectionResolver $selectionResolver,
        private readonly MixedEditSelectionResolver $mixedEditSelectionResolver,
        private readonly TrackEditorPresenter         $presenter,
        private readonly TrackEditPreviewService      $previewService,
        private readonly TrackSnapshotService         $trackSnapshotService,
        private readonly UiPresetRepository           $uiPresetRepository,
        private readonly Config                       $config,
        private readonly AskConnectionsOptionsResolver $askConnectionsOptions,
        private readonly TrackIssueRefreshService $issueService,
        private readonly TaskRegistry $taskRegistry,
        private readonly TrackSourceMatcher $sourceMatcher,
        private readonly StagedOutputNote $stagedOutputNote,
        private readonly EditorAdjustment $editorAdjustment,
        private readonly CurrentFile $currentFile,
        private readonly TrackDetailedReads $detailedReads,
    ) {}

    /** POST /partials/ctx-dialog/edit-tracks/title-formats */
    public function saveTitleFormat(Request $request): Response
    {
        $name = Cast::toString($request->getBodyParam('name', ''));
        $template = Cast::toString($request->getBodyParam('template', ''));
        $presetIdRaw = $request->getBodyParam('id', null);
        $presetId = is_scalar($presetIdRaw) && (string) $presetIdRaw !== '' ? (string) $presetIdRaw : null;
        $result = $this->uiPresetRepository->saveTrackTitleFormat($name, $template, $presetId)
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }
        $value = $result->getValue();
        return Response::json(['ok' => true, 'saved_preset_id' => $value['saved_preset_id'], 'formats' => $value['formats']]);
    }

    /** DELETE /partials/ctx-dialog/edit-tracks/title-formats/{id} */
    public function deleteTitleFormat(Request $request): Response
    {
        $presetId = $request->getRouteId();
        if ($presetId === null) {
            $this->logger->notice('deleteTitleFormat missing ID', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'A title format ID is required.'], 400);
        }
        $result = $this->uiPresetRepository->deleteTrackTitleFormat((string) $presetId)
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }
        return Response::json(['ok' => true, 'formats' => $result->getValue()['formats']]);
    }

    /**
     * GET /partials/ctx-dialog/edit-tracks, with `file_ids[]` and `folder_paths[]`, or with
     * `staged_id`, which opens the dialog on the original of an output that waits in Staged Files
     * with the presets of the run that staged it and its plan for the video, and Apply then
     * replaces that output.
     */
    public function editTracksDialogPartial(Request $request): Response
    {
        $staged = null;
        $stagedId = $request->getIntQuery('staged_id');
        if ($stagedId > 0) {
            $opening = $this->editorAdjustment->forStaged($stagedId)->log($this->resultHandler, __METHOD__);
            if ($opening->isFailure()) {
                return $this->dialogError(ReaderMessage::of($opening));
            }
            $staged = $opening->getValue();
            if ($staged['editor'] !== 'track-editor') {
                return $this->dialogError(NameMark::fromStars('This output opens in *Edit Subtitles*, not *Edit Tracks*.'));
            }
            $fileIds = $staged['video_ids'];
        } else {
            $selection = $this->mixedEditSelectionResolver->resolve($request, 'Edit Tracks', EditFileLimit::trackFiles())
                ->log($this->resultHandler, __METHOD__);
            if ($selection->isFailure()) {
                return $this->dialogError(ReaderMessage::of($selection));
            }
            $fileIds = $selection->getValue();
        }
        $this->logger->debug('editTracksDialogPartial: ' . CountFormatter::withNoun(count($fileIds), 'file', 'files'), LogCategory::forClass(self::class));
        if ($fileIds === []) {
            return $this->dialogError('No files selected.');
        }
        $views = $this->presenter->fileViews($fileIds)->log($this->resultHandler, __METHOD__);
        if ($views->isFailure()) {
            return $this->dialogError(ReaderMessage::of($views));
        }
        $files = $views->getValue();
        if ($files === []) {
            return $this->dialogError('None of the selected files is in the library.');
        }
        // The rescan starts checked when available. Rename keeps its own run default.
        $answers = $this->askConnectionsOptions->resolveWithRename(
            array_map(static fn(array $f): string => Cast::toString($f['path'] ?? ''), $files),
        );
        return Response::html($this->viewRenderer->render('partials/ctx-dialog-edit-tracks.php', [
            'files' => $files,
            'languageOptions' => $this->presenter->languageOptions(),
            'presetOptions' => $this->presenter->presetOptions(),
            'titleFormatConfig' => $this->presenter->titleFormatConfig(),
            'selectorShown' => $this->config->settingBool('ui.edit_tracks_selector_shown'),
            'fileUseDefaultChecked' => $this->config->settingBool('tasks.default_check_file_use'),
            'askConnectionsData' => $answers['ask'],
            'askConnectionsDefaultChecked' => $answers['ask']['enabled'],
            'askConnectionsContext' => 'edit-tracks',
            'mediaManagerRenameData' => $answers['rename'],
            'mediaManagerRenameDefaultChecked' => $this->config->settingBool('tasks.default_rename_in_media_manager'),
            'stagesOutput' => $staged !== null || $this->stagedOutputNote->isOn(),
            'replacesStaged' => $staged === null ? 0 : $staged['staged_id'],
            'opening' => $staged === null ? null : ['preset_ids' => array_map(strval(...), $staged['preset_ids']), 'plan_entry' => $staged['plan_entry'], 'notice' => $staged['notice']],
        ]));
    }

    /** POST /partials/ctx-dialog/edit-tracks/preview */
    public function editTracksPreview(Request $request): Response
    {
        $body = $this->previewRequest($request);
        $fileIds = $this->selectionResolver->extractIds($body['file_ids'] ?? $request->getBodyParam('file_ids', []));
        if ($fileIds === []) {
            return $this->previewError('No files selected.', 400);
        }
        $chain = TrackPresetChain::fromRequest($body['presets'] ?? $request->getBodyParam('presets', []));
        // The dialog goes on with a file that was replaced since it opened, and knows it by its old ID.
        $live = $opened = [];
        foreach ($fileIds as $fileId) {
            $live[] = $now = $this->currentFile->idOf($fileId);
            $opened[$now] = $fileId;
        }
        $compiled = $this->previewService->compile($live, $chain)->log($this->resultHandler, __METHOD__);
        if ($compiled->isFailure()) {
            return $this->previewError(ReaderMessage::of($compiled), 400);
        }
        $preview = $compiled->getValue();
        $preview['plan']['entries'] = CurrentFile::asOpened($preview['plan']['entries'], $opened);
        $preview['issues'] = CurrentFile::asOpened($preview['issues'], $opened);
        $preview['skipped'] = CurrentFile::asOpened($preview['skipped'], $opened);
        $preview['matchCounts'] = CurrentFile::byOpened($preview['matchCounts'], $opened);
        $preview['regions'] = $this->issueRegions($preview['issues']);
        return Response::html($this->viewRenderer->render('partials/track-edit-preview.php', $preview));
    }

    /**
     * POST /partials/ctx-dialog/edit-tracks/read-detailed, with `file_ids` as a JSON list: reads the Detailed
     * MediaInfo of these files, at most {@see TrackDetailedReads::FILES_AT_A_TIME}, and gives their tracks.
     */
    public function readDetailed(Request $request): Response
    {
        $fileIds = $this->selectionResolver->extractIds(RequestJson::decodeArrayOrEmpty(Cast::toString($request->getBodyParam('file_ids', ''))));
        if ($fileIds === []) {
            $this->logger->notice('A detailed read from the track editor names no file', LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => 'No files selected.'], 400);
        }
        $read = $this->detailedReads->read($fileIds)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($read)], 400);
        }

        return Response::json(['ok' => true, 'files' => $read->getValue()]);
    }

    /** POST /partials/ctx-dialog/edit-tracks/issues */
    public function editTracksIssues(Request $request, bool $analyze = false): Response
    {
        $raw = $request->getBodyParam('issue_request', '');
        $body = is_string($raw) ? RequestJson::decodeObjectOrEmpty($raw) : [];
        $rawPlan = $body['plan'] ?? null;
        if (!is_array($rawPlan)) {
            $this->logger->notice('Issue refresh has no projection', LogCategory::forClass(self::class));
            return Response::html(InlineStatus::error('A track-edit projection is required.'), 400);
        }
        ['plan' => $plan, 'opened' => $opened] = $this->currentFile->planned(Cast::toStringKeyedArray($rawPlan));
        $analyzeFileId = isset($body['analyze_file_id']) ? $this->currentFile->idOf(Cast::toInt($body['analyze_file_id'])) : null;
        $result = $this->issueService->evaluate($plan, $analyze, $analyzeFileId)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Response::html(InlineStatus::error(ReaderMessage::of($result)), 400);
        }
        $issues = CurrentFile::asOpened(TrackIssuePresenter::payload($result->getValue()->issues), $opened);
        $analysis = CurrentFile::byOpened($result->getValue()->analysis, $opened);
        return Response::html($this->viewRenderer->render('partials/track-issues-response.php', [
            'issuePayload' => ['revision' => Cast::toInt($body['revision'] ?? 0), 'issues' => $issues, 'regions' => $this->issueRegions($issues), 'analysis' => $analysis, 'analysis_regions' => $this->analysisRegions($analysis)],
        ]));
    }

    /**
     * @param list<array<string,mixed>> $issues
     * @return array<int,string>
     */
    private function issueRegions(array $issues): array
    {
        $regions = [];
        foreach ($issues as $issue) {
            $regions[Cast::toInt($issue['media_file_id'])][] = $issue;
        }
        $html = [];
        foreach ($regions as $fileId => $fileIssues) {
            $html[$fileId] = $this->viewRenderer->render('partials/track-issues.php', ['issues' => $fileIssues]);
        }
        return $html;
    }

    /**
     * @param array<int,list<array<string,mixed>>> $analysis
     * @return array<int,string>
     */
    private function analysisRegions(array $analysis): array
    {
        $html = [];
        foreach ($analysis as $fileId => $tracks) {
            $html[$fileId] = $this->viewRenderer->render('partials/track-analysis.php', ['analysis' => $tracks]);
        }
        return $html;
    }

    /** POST /partials/ctx-dialog/edit-tracks */
    public function editTracksLaunch(Request $request): Response
    {
        $planRaw = $request->getBodyParam('plan', []);
        if (!is_array($planRaw) || $planRaw === []) {
            $this->logger->notice('Refused a track-edit launch: no plan', LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => 'A track-edit plan is required.'], 400);
        }
        $chain = TrackPresetChain::fromRequest($request->getBodyParam('presets', []));
        $recipes = $chain->entries === [] ? Result::success() : $this->previewService->recipes($chain)->log($this->resultHandler, __METHOD__);
        if ($recipes->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($recipes)], 400);
        }
        ['plan' => $plan] = $this->currentFile->planned(Cast::toStringKeyedArray($planRaw));
        // The dialog's check, or a person's yes to its question, which is the task's own option.
        $converts = Cast::toBool($request->getBodyParam(TrackEditConversion::OPTION, TrackEditConversion::DEFAULT));
        $authorization = $this->authorizePlanAgainstCurrentFiles($plan, $converts);
        if ($authorization->isFailure()) {
            $authorization->log($this->resultHandler, __METHOD__);
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($authorization)], 400);
        }
        $rawFileUse = $request->getBodyParam('check_file_use', null);
        $fileUseChoice = $rawFileUse === null ? null : Cast::toBool($rawFileUse);
        // The dialog's Ask Connections to Rescan checkbox. Same absence rule as
        // check_file_use: a body that omits the key sends no option and rides the
        // task's tier-3 default, which is true and keeps the always-rescan behavior,
        // rather than opting out.
        $rawAskConnections = $request->getBodyParam('ask_connections_to_rescan', null);
        $askConnectionsChoice = $rawAskConnections === null ? null : Cast::toBool($rawAskConnections);
        $rawRenameInMediaManager = $request->getBodyParam('rename_in_media_manager', null);
        $renameInMediaManagerChoice = $rawRenameInMediaManager === null ? null : Cast::toBool($rawRenameInMediaManager);

        // edit-tracks mutates in place through mkvpropedit, so the checkbox that skips files
        // still being written is the flow where a concurrent writer does the most damage,
        // and equally where a user acting on a file they just added needs to proceed
        // anyway. Absence sends no option and rides the settings default.
        $options = [TrackEditConversion::OPTION => $converts];
        if ($fileUseChoice !== null) {
            $options['check_file_use'] = $fileUseChoice;
        }
        if ($askConnectionsChoice !== null) {
            $options['ask_connections_to_rescan'] = $askConnectionsChoice;
        }
        if ($renameInMediaManagerChoice !== null) {
            $options['rename_in_media_manager'] = $renameInMediaManagerChoice;
        }

        // Opened from an output that waits in Staged Files, the run replaces it once its new output
        // exists, and that output waits in Staged Files beside the others the person is reviewing.
        $replaces = Cast::toInt($request->getBodyParam('replaces_staged', 0));
        if ($replaces > 0) {
            $options[FinishedOutput::OPTION] = FinishedOutput::AlwaysWait->value;
        }

        $launch = $this->taskHandler->launch([
            'task_key' => $this->taskRegistry->keyFor(EditTracks::class),
            'preset_ids' => $chain->presetIds(),
            // Names the presets the plan came from in the run's record, an unsaved one with
            // the recipe it was applied with.
            'applied_presets' => $chain,
            'plan' => $plan,
            'options' => $options,
            'trigger_source' => 'manual',
            ...($replaces > 0 ? [TaskJob::REPLACES_STAGED_OPTION => [$replaces]] : []),
        ])->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($launch->isFailureOrNoOp()) {
            $this->logger->notice('editTracksLaunch failed: ' . $launch->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($launch)], 400);
        }
        return Response::json(['ok' => true, 'job' => $launch->getValue()]);
    }

    /**
     * Checks each entry against the file's current tracks, and that a file with video or
     * audio keeps at least one track of each. Subtitles have no minimum.
     *
     * @param array<string, mixed> $rawPlan
     * @param bool $converts Whether the run converts a video whose container cannot hold its edit.
     * @return Result<null>
     */
    private function authorizePlanAgainstCurrentFiles(array $rawPlan, bool $converts): Result
    {
        $parsed = TrackEditPlan::fromArray($rawPlan)->log($this->resultHandler, __METHOD__);
        if ($parsed->isFailure()) {
            return $parsed;
        }
        foreach ($parsed->getValue()->entries() as $entry) {
            $read = $this->mediaFileRepository->findFileById($entry->mediaFileId);
            if ($read->isFailure()) {
                return PathActionPlanBuilder::silentWhenFailed($read);
            }
            $file = $read->getValue();
            if ($file === null || $file->deletedAt !== null || !PathNormalizer::equalsOnDisk($file->filePath, $entry->path)) {
                return Result::invalidArgumentFailure(NameMark::fromStars('The file changed after *Edit Tracks* opened. Close it and open it again.'))->withCategory(LogCategory::forClass(self::class));
            }
            $recordResult = $this->mediainfoRepository->findRecordByMediaFileId($entry->mediaFileId)
                ->log($this->resultHandler, __METHOD__);
            $record = $recordResult->isSuccess() ? $recordResult->getValue() : null;
            if (!$record instanceof MediaInfoRecord) {
                return Result::invalidMetadataFailure(NameMark::fromStars('The tracks of this file have not been read. Scan it, then open *Edit Tracks* again.'))->withCategory(LogCategory::forClass(self::class));
            }
            $snapshotResult = $this->trackSnapshotService
                ->fromMediaInfo(
                    $record,
                    $entry->mediaFileId,
                    $file->filePath,
                    $entry->container,
                    $file->originalLanguage,
                )
                ->log($this->resultHandler, __METHOD__);
            if ($snapshotResult->isFailure()) {
                return $snapshotResult;
            }
            $inventory = [];
            $sourceCounts = $this->emptyKindCounts();
            foreach ($snapshotResult->getValue()->tracks as $track) {
                if (isset($inventory[$track->streamOrder])) {
                    return Result::invalidMetadataFailure(NameMark::fromStars('Two tracks of this file share one position, so it cannot be edited. Scan it, then open *Edit Tracks* again.'))->withCategory(LogCategory::forClass(self::class));
                }
                $inventory[$track->streamOrder] = ['uid' => $track->uid, 'kind' => $track->streamKind];
                $sourceCounts[$track->streamKind->value]++;
            }
            $mismatch = $this->sourceMatcher->mismatch($entry->source, $snapshotResult->getValue()->sourceRefs());
            if ($mismatch !== null) {
                return Result::invalidArgumentFailure($mismatch)->withCategory(LogCategory::forClass(self::class));
            }
            $keptCounts = $this->emptyKindCounts();
            foreach ($entry->tracks as $spec) {
                $source = $inventory[$spec->sourceStreamOrder] ?? null;
                if ($source === null || $source['kind'] !== $spec->streamKind) {
                    return Result::invalidArgumentFailure(NameMark::fromStars('The tracks of this file changed after *Edit Tracks* opened. Close it and open it again.'))->withCategory(LogCategory::forClass(self::class));
                }
                if ($spec->uid !== null && $spec->uid !== '' && $source['uid'] !== '' && $spec->uid !== $source['uid']) {
                    return Result::invalidArgumentFailure(NameMark::fromStars('The tracks of this file changed after *Edit Tracks* opened. Close it and open it again.'))->withCategory(LogCategory::forClass(self::class));
                }
                $keptCounts[$spec->streamKind->value]++;
            }
            $minimums = ['video' => 1, 'audio' => 1, 'text' => 0];
            foreach (StreamKind::ordered() as $kind) {
                if ($sourceCounts[$kind->value] > 0 && $keptCounts[$kind->value] < $minimums[$kind->value]) {
                    return Result::invalidArgumentFailure(sprintf(
                        'A file keeps at least one %s track. To keep only the %s, run Extract %s.',
                        $kind->value,
                        $kind === StreamKind::Audio ? 'video' : 'audio',
                        $kind === StreamKind::Audio ? 'Video' : 'Audio',
                    ))->withCategory(LogCategory::forClass(self::class));
                }
            }
            $container = strtolower(FileExtension::of($file->filePath));
            $refusal = $converts ? null : (Mp4TrackDefaults::refusalReason($container, TrackEditDefaultProjection::streams($entry, $record))
                ?? MovTrackLimits::refusalReason($container, TrackEditDefaultProjection::written($entry)));
            if ($refusal !== null) {
                return Result::invalidArgumentFailure($refusal)->withCategory(LogCategory::forClass(self::class));
            }
        }
        return Result::success();
    }

    /** @return array{video:int,audio:int,text:int} */
    private function emptyKindCounts(): array
    {
        return ['video' => 0, 'audio' => 0, 'text' => 0];
    }

    /** @return array<string, mixed> */
    private function previewRequest(Request $request): array
    {
        $encoded = $request->getBodyParam('preview_request', null);
        if (!is_string($encoded)) {
            return [];
        }
        $decoded = RequestJson::decodeValue($encoded, $jsonError);
        return is_array($decoded) ? Cast::toStringKeyedArray($decoded) : [];
    }

    private function previewError(string $message, int $status): Response
    {
        return Response::html($this->viewRenderer->render('partials/track-edit-preview.php', [
            'error' => $message,
        ]), $status);
    }

    private function dialogError(string $message): Response
    {
        return Response::html(InlineStatus::error($message));
    }

}
