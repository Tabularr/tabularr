<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\VisibleText;
use App\Library\Files\MediaFileRepository;
use App\Library\Rename\RenamedNameFitter;
use App\MediaServer\Notify\AskConnectionsOptionsResolver;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\PlanEntryDraft;
use App\Tasks\Plans\FileOperationNamePlanner;
use App\Tasks\Plans\PlanDestinations;
use App\Tasks\Plans\RenamePlan;
use App\Tasks\User\Manage\CopyFiles;
use App\Tasks\User\Manage\MoveFiles;
use App\Tasks\User\Manage\RenameFiles;
use App\Web\Http\JsonResponseHeader;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalArt;
use App\Web\Repositories\PathNavRepository;
use App\Web\Security\CsrfService;
use App\Web\Services\MediaTableService;
use App\Web\Services\PathActionPlanBuilder;
use App\Web\Services\SelectionCeiling;
use App\Web\Services\SelectionFolderCoverage;
use App\Web\Services\TitleModalArt;
use App\Web\Templating\ViewRenderer;

/**
 * The move, copy and rename dialogs, which handle a selection of files, a single folder,
 * or a mix of both.
 *
 * Everything launches as a plan-driven async task, Move Files, Copy Files or
 * Rename Files, through {@see TaskHandler}, and the reconciler and finalizer keep the
 * database in step. This controller moves nothing itself. {@see PathActionPlanBuilder}
 * resolves the selection into plan entries, and this controller hands them over.
 *
 * Move and Copy follow the Media Table's filters as the Delete dialog does. Files is exactly the
 * checked files the table shows, so a checked folder whose files the filters hide in part stands
 * for the files the table shows of it, and Folders is every file of the selected folders and of
 * the folders the selected files are in, the ones the filters hide included. The dialog is asked
 * with the table's filters, which its post carries back.
 *
 * @phpstan-import-type AskAnswer from AskConnectionsOptionsResolver
 */
final class PathActionController
{
    public function __construct(
        private readonly MediaFileRepository          $mediaFileRepository,
        private readonly PathActionPlanBuilder        $planBuilder,
        private readonly CsrfService                  $csrfService,
        private readonly ViewRenderer                 $viewRenderer,
        private readonly LoggerInterface              $logger,
        private readonly PathNavRepository            $pathNavRepository,
        private readonly Config                       $config,
        private readonly AskConnectionsOptionsResolver $askConnectionsOptions,
        private readonly TaskHandler                  $taskHandler,
        private readonly ResultHandler                $resultHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly RenamedNameFitter $renamedNameFitter,
        private readonly FileOperationNamePlanner $namePlanner,
        private readonly UnreachableRootGuard $rootGuard,
        private readonly TitleModalArt $titleArt,
        private readonly SelectionFolderCoverage $folderCoverage,
        private readonly MediaTableService $tableService,
        /** Where a move or a copy of whole folders writes its plan a page at a time, see {@see PathActionPlanBuilder::draftFolderEntries()}. Optional for the tests that build the controller without it, and the container names it. */
        private readonly ?PlanEntryDraft $planDraft = null,
    ) {}

    /**
     * The selection as the table shows it: the checked files it shows with the files it shows of
     * every checked folder it does not show whole, and the folders it shows whole. `shown` is the
     * files the filters show under Folders mode's folders, or null while the filters hide none.
     *
     * The table's filters are asked once, about the selected files and every folder Folders mode
     * can take, and the coverage and Folders mode read that one answer, because each question
     * reads the filter again. A Folders mode folder the question did not name, which only a
     * selection with a file above a title can have, is asked about on its own.
     *
     * @param list<int> $fileIds
     * @param list<string> $folderPaths
     * @return Result<array{files: list<int>, folders: list<string>, shown: list<int>|null}>
     */
    private function asTheTableShowsIt(Request $request, array $fileIds, array $folderPaths): Result
    {
        /** @var list<string> $asked */
        $asked = [];
        $answered = $this->tableService->fetchTaskSelectionOf($request, $fileIds, function () use ($fileIds, $folderPaths, &$asked): Result {
            $roots = $this->planBuilder->folderModeRootsToAskOf($fileIds, $folderPaths);
            $asked = $roots->isSuccess() ? $roots->getValue() : [];

            return $roots;
        })->log($this->resultHandler, __METHOD__);
        if ($answered->isFailure()) {
            return $answered;
        }
        $answer = $answered->getValue();
        if (!$answer['narrows']) {
            return Result::successWithArray(['files' => $fileIds, 'folders' => $folderPaths, 'shown' => null]);
        }
        $covered = $this->folderCoverage->cover($request, $fileIds, $folderPaths, $answer)->log($this->resultHandler, __METHOD__);
        if ($covered->isFailure()) {
            return $covered;
        }
        $coverage = $covered->getValue();
        $files = $coverage['ids'];
        $folders = $coverage['folders'];
        $rootsResult = $this->planBuilder->folderModeRootsOf($files, $folders)->log($this->resultHandler, __METHOD__);
        if ($rootsResult->isFailure()) {
            return $rootsResult;
        }
        $roots = $rootsResult->getValue();
        $unasked = array_values(array_filter($roots, static fn(string $root): bool => !array_any(
            $asked,
            static fn(string $folder): bool => PathNormalizer::isAncestorOrEqualOnDisk($folder, $root),
        )));
        if ($unasked !== []) {
            $more = $this->tableService->fetchTaskSelection($request, [], $unasked)->log($this->resultHandler, __METHOD__);
            if ($more->isFailure()) {
                return $more;
            }
            $answer['ids'] = [...$answer['ids'], ...$more->getValue()['ids']];
        }
        $shown = $this->folderCoverage->shownUnder($answer['ids'], $roots)->log($this->resultHandler, __METHOD__);
        if ($shown->isFailure()) {
            return $shown;
        }

        return Result::successWithArray(['files' => $files, 'folders' => $folders, 'shown' => $shown->getValue()]);
    }

    /**
     * The table's filters a dialog was asked with, which its post carries back, without the
     * selection and the dialog's own parameters.
     */
    private static function filterQuery(Request $request): string
    {
        $filters = $request->getQueryParams();
        unset($filters['file_ids'], $filters['folder_paths'], $filters['prefill_path'], $filters['note_text'], $filters['operation_mode'], $filters['title_locked']);

        return http_build_query($filters);
    }

    /**
     * Each mode's button names what it acts on, "Move 15 Files" or "Move 5 Folders (66 Files)",
     * and the Folders button is red, because it takes the files the filters hide too.
     *
     * @param array<string, mixed> $modeData
     * @return array<string, mixed>
     */
    private static function withSubmitLabels(array $modeData, string $verb): array
    {
        $options = [];
        foreach ((array) ($modeData['options'] ?? []) as $option) {
            $option = (array) $option;
            $value = Cast::toString($option['value'] ?? '');
            $files = CountFormatter::withNoun(Cast::toInt($option['fileCount'] ?? 0), 'File', 'Files');
            $count = Cast::toInt($option['resultCount'] ?? 0);
            $option['submitLabel'] = $verb . ' ' . match ($value) {
                'folders' => CountFormatter::withNoun($count, 'Folder', 'Folders') . ' (' . $files . ')',
                'titles' => CountFormatter::withNoun($count, 'Title', 'Titles') . ' (' . $files . ')',
                default => $files,
            };
            $option['submitTone'] = $value === 'folders' ? 'danger' : 'primary';
            $options[] = $option;
        }
        $modeData['options'] = $options;

        return $modeData;
    }

    /**
     * The most files Move or Copy opens on, which is the most paths a copy, cut, or drag out of
     * the media table carries, because the dialog lists every file it moves.
     */
    private static function selectionCeiling(string $action, string $verb): SelectionCeiling
    {
        return new SelectionCeiling($action, SettingsRegistry::SELECTION_PATHS_MAX, 'select their folders, which ' . $verb . ' whole');
    }

    /** GET /partials/ctx-dialog/move?file_ids[]=N&folder_paths[]=...&prefill_path=...&note_text=... */
    public function moveDialogPartial(Request $request): Response
    {
        $fileIds = Cast::toPositiveIntList((array) $request->getQueryParam('file_ids', []));
        $folderPaths = $this->extractStringList($request->getQueryParam('folder_paths', []));

        $this->logger->debug(sprintf(
            'moveDialogPartial: %s, %s',
            CountFormatter::withNoun(count($fileIds), 'file', 'files'),
            CountFormatter::withNoun(count($folderPaths), 'folder', 'folders'),
        ), LogCategory::forClass(self::class));

        if ($fileIds === [] && $folderPaths === []) {
            return Response::html(InlineStatus::error('No files or folders are selected.'));
        }
        $tooMany = self::selectionCeiling('Move', 'move')->refusal(count($fileIds));
        if ($tooMany !== '') {
            return Response::html(InlineStatus::error($tooMany));
        }

        $prefillPath = trim($request->getStringQuery('prefill_path'));
        $noteText = trim($request->getStringQuery('note_text'));
        $operationMode = $this->planBuilder->normalizeOperationMode($request->getStringQuery('operation_mode'));

        $titleLocked = $request->getBoolQuery('title_locked');
        // A title moves whole, whatever the table shows of it.
        $selection = $titleLocked
            ? Result::successWithArray(['files' => $fileIds, 'folders' => $folderPaths, 'shown' => null])
            : $this->asTheTableShowsIt($request, $fileIds, $folderPaths);
        if ($selection->isFailure()) {
            return Response::html(InlineStatus::error(ReaderMessage::of($selection)));
        }
        ['files' => $fileIds, 'folders' => $folderPaths, 'shown' => $shown] = $selection->getValue();

        return $this->renderMoveDialog($fileIds, $folderPaths, $prefillPath, $noteText, '', $titleLocked ? 'titles' : $operationMode, titleLocked: $titleLocked, shown: $shown, filterQuery: self::filterQuery($request));
    }

    /** POST /partials/ctx-dialog/move */
    public function moveDialogPost(Request $request): Response
    {
        $fileIds = Cast::toPositiveIntList((array) $request->getBodyParam('file_ids', []));
        $folderPaths = $this->extractStringList($request->getBodyParam('folder_paths', []));
        $destinationPath = trim($request->getStringInput('destination_path'));
        $noteText = trim($request->getStringInput('note_text'));
        $postedMode = $request->getStringInput('operation_mode');
        if ($postedMode === '') {
            $postedMode = $request->getStringInput('move_scope');
        }
        $titleLocked = $request->getBoolInput('title_locked', false);
        $operationMode = $titleLocked ? 'titles' : $this->planBuilder->normalizeOperationMode($postedMode);
        $shown = null;
        if (!$titleLocked) {
            $selection = $this->asTheTableShowsIt($request, $fileIds, $folderPaths);
            if ($selection->isFailure()) {
                return Response::html(InlineStatus::error(ReaderMessage::of($selection)));
            }
            ['files' => $fileIds, 'folders' => $folderPaths, 'shown' => $shown] = $selection->getValue();
        }

        $askConnections = $request->getBoolInput('ask_connections_to_rescan', false);
        $checkFileUse = $this->postedFileUseChoice($request);
        $again = fn(string $error, string $mode): Response => $this->renderMoveDialog(
            $fileIds,
            $folderPaths,
            $destinationPath,
            $noteText,
            $error,
            $mode,
            $askConnections,
            $checkFileUse,
            $titleLocked,
            $shown,
            self::filterQuery($request),
        );

        if ($fileIds === [] && $folderPaths === []) {
            return $again('No files or folders are selected.', $operationMode);
        }

        if ($destinationPath === '') {
            return $again(NameMark::fromStars('*Destination Path* is required.'), $operationMode);
        }

        $resolvedMode = $this->planBuilder->resolveOperationMode($fileIds, $folderPaths, $operationMode);
        if ($resolvedMode['error'] !== '') {
            return $again($resolvedMode['error'], $titleLocked ? 'titles' : $resolvedMode['fallbackMode']);
        }
        $operationMode = $resolvedMode['mode'];
        $operationFolders = $resolvedMode['folderPaths'];

        // Before the entries are built: a folder bound for its own subtree produces entries
        // that pass every collision test there is. See the method.
        $insideItself = $this->planBuilder->destinationInsideItselfMessage($operationFolders, $destinationPath, $operationMode);
        if ($insideItself !== '') {
            return $again($insideItself, $operationMode);
        }

        $this->logger->debug(sprintf(
            'moveDialogPost: mode=%s %s, %s to destination=%s askConnections=%s',
            $operationMode,
            CountFormatter::withNoun(count($fileIds), 'file', 'files'),
            CountFormatter::withNoun(count($operationFolders), 'folder', 'folders'),
            LogText::path($destinationPath),
            $askConnections ? 'true' : 'false',
        ), LogCategory::forClass(self::class));

        $plan = [
            'version'         => 1,
            'destination_dir' => $destinationPath,
            'ask_connections_to_rescan' => $askConnections,
            'prune_roots'     => $operationFolders,
        ];
        // A move of whole folders writes its entries a page at a time into the draft of this request,
        // and its run reads them a page at a time, so a move of 200,000 files never holds them all.
        // Its folders are what it works on, so they are the run's list.
        $inPages = $operationMode !== 'files' && $this->planDraft !== null;
        if ($inPages) {
            $drafted = $this->planBuilder->draftFolderEntries($operationFolders, $destinationPath, $this->planDraft)->log($this->resultHandler, __METHOD__);
            if ($drafted->isFailure()) {
                return Response::html(InlineStatus::error(ReaderMessage::of($drafted)));
            }
            $entryCount = $this->planDraft->count();
            $collisionMessage = $drafted->getValue();
            $launchInput = ['plan' => $plan, 'plan_from_draft' => true, 'target_paths' => $operationFolders];
        } else {
            $built = $this->planBuilder->buildOperationEntries(
                $fileIds,
                $operationFolders,
                $destinationPath,
                $operationMode,
            )->log($this->resultHandler, __METHOD__);
            if ($built->isFailure()) {
                return Response::html(InlineStatus::error(ReaderMessage::of($built)));
            }
            $entries = $built->getValue();
            $entryCount = count($entries);
            $collisionMessage = $entries === [] ? '' : $this->planBuilder->destinationCollisionMessage($entries);
            $launchInput = ['plan' => array_slice($plan, 0, 3, true) + ['entries' => $entries] + array_slice($plan, 3, null, true)];
        }

        if ($entryCount === 0) {
            $this->logger->notice('moveDialogPost: nothing resolved to move.', LogCategory::forClass(self::class));
            return $again('The library holds no file of this selection.', $operationMode);
        }

        if ($collisionMessage !== '') {
            $this->planDraft?->discard()->log($this->resultHandler, __METHOD__);
            return $again($collisionMessage, $operationMode);
        }

        $launch = $this->taskHandler->launch([
            'task_key'        => $this->taskRegistry->keyFor(MoveFiles::class),
            ...$launchInput,
            ...($checkFileUse === null ? [] : ['options' => ['check_file_use' => $checkFileUse]]),
            'trigger_source' => 'manual',
        ])->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($launch->isFailureOrNoOp()) {
            if ($inPages) {
                $this->planDraft?->discard()->log($this->resultHandler, __METHOD__);
            }
            return $again(ReaderMessage::of($launch), $operationMode);
        }

        $this->pathNavRepository->addRecentPath($destinationPath)->log($this->resultHandler, __METHOD__);

        $this->logger->info('Queued moving of ' . CountFormatter::withNoun($entryCount, 'file', 'files') . '.', LogCategory::forClass(self::class));

        // This counts entries rather than the selection, because an id that no longer
        // resolves is not moving and a folder is one selection but however many files it
        // expands into. fileIds and folderPaths still carry the selection, because the front
        // end removes those rows and a row whose record did not resolve should not be on
        // screen either way.
        return $this->successResponse('ctx:pathMoved', $entryCount, [
            'jobId'       => Cast::toInt(((array) $launch->getValue())['job_id'] ?? 0),
            'destinationPath' => $destinationPath,
        ], [
            'fileIds'     => $fileIds,
            'folderPaths' => $operationFolders,
        ]);
    }

    /**
     * POST /partials/ctx-dialog/path-operation/fitted-name
     *
     * The destination a move or copy of one file writes, fitted through the
     * {@see FileOperationNamePlanner} the run uses, so the dialog shows a shortened or refused
     * name before the run. `source_path` must name a live library file.
     */
    public function fittedDestinationName(Request $request): Response
    {
        $source = $request->getStringInput('source_path');
        $destination = trim($request->getStringInput('destination_path'));
        $live = $source === '' ? null : PathActionPlanBuilder::silentWhenFailed($this->mediaFileRepository->findLiveFileByPath($source))->log($this->resultHandler, __METHOD__);
        if ($live?->isFailure() === true) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($live)], 503);
        }
        if ($source === '' || $destination === '' || $live?->getValue() === null) {
            $this->logger->notice('fittedDestinationName: no live file at ' . $source, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'The file could not be found.'], 404);
        }

        $requested = PathNormalizer::join($destination, basename($source));
        // The run skips a file already in place, so its name is never fitted.
        $fitted = PathNormalizer::equalsOnDisk($requested, $source)
            ? Result::successWithString($requested)
            : $this->namePlanner->fit($requested, PlanDestinations::of([$requested]), $source);

        return Response::json(['ok' => true, 'data' => [
            'requested' => $requested,
            'path'      => $fitted->isFailure() ? $requested : $fitted->getValue(),
            'refusal'   => $fitted->isFailure() ? ReaderMessage::of($fitted) : '',
        ]]);
    }

    /** GET /partials/ctx-dialog/copy?file_ids[]=N&folder_paths[]=...&prefill_path=...&note_text=... */
    public function copyDialogPartial(Request $request): Response
    {
        $fileIds = Cast::toPositiveIntList((array) $request->getQueryParam('file_ids', []));
        $folderPaths = $this->extractStringList($request->getQueryParam('folder_paths', []));

        $this->logger->debug(sprintf(
            'copyDialogPartial: %s, %s',
            CountFormatter::withNoun(count($fileIds), 'file', 'files'),
            CountFormatter::withNoun(count($folderPaths), 'folder', 'folders'),
        ), LogCategory::forClass(self::class));

        if ($fileIds === [] && $folderPaths === []) {
            return Response::html(InlineStatus::error('No files or folders are selected.'));
        }
        $tooMany = self::selectionCeiling('Copy', 'copy')->refusal(count($fileIds));
        if ($tooMany !== '') {
            return Response::html(InlineStatus::error($tooMany));
        }

        $prefillPath = trim($request->getStringQuery('prefill_path'));
        $noteText = trim($request->getStringQuery('note_text'));
        $operationMode = $this->planBuilder->normalizeOperationMode($request->getStringQuery('operation_mode'));
        $selection = $this->asTheTableShowsIt($request, $fileIds, $folderPaths);
        if ($selection->isFailure()) {
            return Response::html(InlineStatus::error(ReaderMessage::of($selection)));
        }
        ['files' => $fileIds, 'folders' => $folderPaths, 'shown' => $shown] = $selection->getValue();

        return $this->renderCopyDialog($fileIds, $folderPaths, $prefillPath, $noteText, '', $operationMode, shown: $shown, filterQuery: self::filterQuery($request));
    }

    /** POST /partials/ctx-dialog/copy */
    public function copyDialogPost(Request $request): Response
    {
        $fileIds = Cast::toPositiveIntList((array) $request->getBodyParam('file_ids', []));
        $folderPaths = $this->extractStringList($request->getBodyParam('folder_paths', []));
        $destinationPath = trim($request->getStringInput('destination_path'));
        $noteText = trim($request->getStringInput('note_text'));
        $operationMode = $this->planBuilder->normalizeOperationMode($request->getStringInput('operation_mode'));
        $selection = $this->asTheTableShowsIt($request, $fileIds, $folderPaths);
        if ($selection->isFailure()) {
            return Response::html(InlineStatus::error(ReaderMessage::of($selection)));
        }
        ['files' => $fileIds, 'folders' => $folderPaths, 'shown' => $shown] = $selection->getValue();

        $askConnections = $request->getBoolInput('ask_connections_to_rescan', false);
        $checkFileUse = $this->postedFileUseChoice($request);

        $again = fn(string $error, string $mode): Response => $this->renderCopyDialog(
            $fileIds,
            $folderPaths,
            $destinationPath,
            $noteText,
            $error,
            $mode,
            $askConnections,
            $checkFileUse,
            $shown,
            self::filterQuery($request),
        );

        if ($fileIds === [] && $folderPaths === []) {
            return $again('No files or folders are selected.', $operationMode);
        }

        if ($destinationPath === '') {
            return $again(NameMark::fromStars('*Destination Path* is required.'), $operationMode);
        }

        $resolvedMode = $this->planBuilder->resolveOperationMode($fileIds, $folderPaths, $operationMode);
        if ($resolvedMode['error'] !== '') {
            return $again($resolvedMode['error'], $resolvedMode['fallbackMode']);
        }
        $operationMode = $resolvedMode['mode'];
        $operationFolders = $resolvedMode['folderPaths'];

        // The same refusal as the move. A copy into its own subtree does not lose the original,
        // but it does write a second copy of the folder INSIDE the folder being read.
        $insideItself = $this->planBuilder->destinationInsideItselfMessage($operationFolders, $destinationPath, $operationMode);
        if ($insideItself !== '') {
            return $again($insideItself, $operationMode);
        }

        $this->logger->debug(sprintf(
            'copyDialogPost: mode=%s %s, %s to destination=%s askConnections=%s',
            $operationMode,
            CountFormatter::withNoun(count($fileIds), 'file', 'files'),
            CountFormatter::withNoun(count($operationFolders), 'folder', 'folders'),
            LogText::path($destinationPath),
            $askConnections ? 'true' : 'false',
        ), LogCategory::forClass(self::class));

        $plan = [
            'version' => 1,
            'destination_dir' => $destinationPath,
            'ask_connections_to_rescan' => $askConnections,
        ];
        // A copy of whole folders writes its entries a page at a time into the draft of this request, and
        // its run reads them a page at a time, as a move of whole folders does, so a copy of 200,000 files
        // never holds them all. Its folders are what it works on, so they are the run's list.
        $inPages = $operationMode !== 'files' && $this->planDraft !== null;
        if ($inPages) {
            $drafted = $this->planBuilder->draftFolderEntries($operationFolders, $destinationPath, $this->planDraft)->log($this->resultHandler, __METHOD__);
            if ($drafted->isFailure()) {
                return Response::html(InlineStatus::error(ReaderMessage::of($drafted)));
            }
            $entryCount = $this->planDraft->count();
            $collisionMessage = $drafted->getValue();
            $launchInput = ['plan' => $plan, 'plan_from_draft' => true, 'target_paths' => $operationFolders];
        } else {
            $built = $this->planBuilder->buildOperationEntries(
                $fileIds,
                $operationFolders,
                $destinationPath,
                $operationMode,
            )->log($this->resultHandler, __METHOD__);
            if ($built->isFailure()) {
                return Response::html(InlineStatus::error(ReaderMessage::of($built)));
            }
            $entries = $built->getValue();
            $entryCount = count($entries);
            $collisionMessage = $entries === [] ? '' : $this->planBuilder->destinationCollisionMessage($entries);
            $launchInput = ['plan' => $plan + ['entries' => $entries]];
        }

        if ($entryCount === 0) {
            $this->logger->notice('copyDialogPost: nothing resolved to copy.', LogCategory::forClass(self::class));
            return $again('The library holds no file of this selection.', $operationMode);
        }

        if ($collisionMessage !== '') {
            $this->planDraft?->discard()->log($this->resultHandler, __METHOD__);
            return $again($collisionMessage, $operationMode);
        }

        $launch = $this->taskHandler->launch([
            'task_key'        => $this->taskRegistry->keyFor(CopyFiles::class),
            ...$launchInput,
            ...($checkFileUse === null ? [] : ['options' => ['check_file_use' => $checkFileUse]]),
            'trigger_source' => 'manual',
        ])->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($launch->isFailureOrNoOp()) {
            if ($inPages) {
                $this->planDraft?->discard()->log($this->resultHandler, __METHOD__);
            }
            return $again(ReaderMessage::of($launch), $operationMode);
        }

        $this->pathNavRepository->addRecentPath($destinationPath)->log($this->resultHandler, __METHOD__);

        $this->logger->info('Queued copying of ' . CountFormatter::withNoun($entryCount, 'file', 'files') . '.', LogCategory::forClass(self::class));

        return $this->successResponse('ctx:pathCopied', $entryCount, []);
    }

    /** GET /partials/ctx-dialog/rename?kind=file&file_id=N  or  ?kind=folder&folder_path=... */
    public function renameDialogPartial(Request $request): Response
    {
        $kind = $request->getStringQuery('kind') === 'folder' ? 'folder' : 'file';

        if ($kind === 'folder') {
            // A path names a folder on disk, which may end in a space, so it is never trimmed.
            $folderPath = $request->getStringQuery('folder_path');
            if (PathNormalizer::isBlank($folderPath)) {
                return Response::html(InlineStatus::error('Invalid folder path.'));
            }
            // A rename moves the folder's library files, so a folder with none has nothing to do.
            $count = $this->planBuilder->liveFileCountUnder([$folderPath])->log($this->resultHandler, __METHOD__);
            if ($count->isFailure()) {
                return Response::html(InlineStatus::error(ReaderMessage::of($count)));
            }
            if ($count->getValue() === 0) {
                return Response::html(InlineStatus::error('The library holds no file in this folder, so there is nothing to rename.'));
            }
            return $this->renderRenameDialog('folder', 0, $folderPath, basename($folderPath), '');
        }

        $fileId = $request->getIntQuery('file_id');
        if ($fileId < 1) {
            return Response::html(InlineStatus::error('Invalid file ID.'));
        }
        $read = PathActionPlanBuilder::silentWhenFailed($this->mediaFileRepository->findFileById($fileId))->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Response::html(InlineStatus::error(ReaderMessage::of($read)));
        }
        $file = $read->getValue();
        if ($file === null || $file->deletedAt !== null) {
            return Response::html(InlineStatus::error('File not found.'));
        }
        $currentFilename = $file->filename !== '' ? $file->filename : basename($file->filePath);

        return $this->renderRenameDialog('file', $fileId, '', $currentFilename, '');
    }

    /** POST /partials/ctx-dialog/rename */
    public function renameDialogPost(Request $request): Response
    {
        $kind = $request->getStringInput('kind') === 'folder' ? 'folder' : 'file';
        $fileId = $request->getIntInput('file_id');
        $folderPath = $request->getStringInput('folder_path');
        $newName = trim($request->getStringInput('new_name'));
        $askConnections = $request->getBoolInput('ask_connections_to_rescan', false);
        $checkFileUse = $this->postedFileUseChoice($request);

        $this->logger->debug(sprintf('renameDialogPost: kind=%s fileId=%d folderPath=%s newName=%s', $kind, $fileId, LogText::path($folderPath), LogText::name($newName)), LogCategory::forClass(self::class));

        if ($kind === 'folder') {
            if (PathNormalizer::isBlank($folderPath)) {
                return $this->renderRenameDialog($kind, $fileId, $folderPath, $newName, 'Folder path is required.', $askConnections, $checkFileUse);
            }
            $folderExists = $this->rootGuard->directoryExists($folderPath);
            if ($folderExists === null) {
                return $this->renderRenameDialog($kind, $fileId, $folderPath, $newName, 'The drive that holds this folder is not answering.', $askConnections, $checkFileUse);
            }
            if (!$folderExists) {
                return $this->renderRenameDialog($kind, $fileId, $folderPath, $newName, 'Folder not found.', $askConnections, $checkFileUse);
            }
            if ($newName === $this->planBuilder->folderBasename($folderPath)) {
                return new Response('', 200, ['Content-Type' => 'text/html; charset=UTF-8']);
            }
            if (PathNormalizer::holdsASeparator($newName) || $newName === '' || $newName === '.' || $newName === '..') {
                return $this->renderRenameDialog($kind, $fileId, $folderPath, $newName, NameMark::fromStars('*New Name* must be a bare folder name, with no slashes, and not "." or "..".'), $askConnections, $checkFileUse);
            }

            // A folder rename is a folder move into a same-parent, renamed directory:
            // expand its files to structure-preserving move entries and prune the old
            // (now empty) folder afterwards.
            $newFolderPath = PathNormalizer::join(dirname($folderPath), $newName);
            $expanded = $this->planBuilder->expandFolderToEntries($folderPath, $newFolderPath)->log($this->resultHandler, __METHOD__);
            if ($expanded->isFailure()) {
                return Response::html(InlineStatus::error(ReaderMessage::of($expanded)));
            }
            $entries = $expanded->getValue();
            if ($entries === []) {
                return $this->renderRenameDialog($kind, $fileId, $folderPath, $newName, 'The library holds no file in this folder, so there is nothing to rename.', $askConnections, $checkFileUse);
            }
            $launch = $this->taskHandler->launch([
                'task_key'        => $this->taskRegistry->keyFor(MoveFiles::class),
                'plan'           => [
                    'version'         => 1,
                    'destination_dir' => dirname($folderPath),
                    'ask_connections_to_rescan' => $askConnections,
                    'entries'         => $entries,
                    'prune_roots'     => [$folderPath],
                ],
                ...($checkFileUse === null ? [] : ['options' => ['check_file_use' => $checkFileUse]]),
                'trigger_source' => 'manual',
            ])->asAnswer()->log($this->resultHandler, __METHOD__);
            if ($launch->isFailureOrNoOp()) {
                return $this->renderRenameDialog($kind, $fileId, $folderPath, $newName, ReaderMessage::of($launch), $askConnections, $checkFileUse);
            }
        } else {
            if ($fileId < 1) {
                return $this->renderRenameDialog($kind, $fileId, $folderPath, $newName, 'Invalid file ID.', $askConnections, $checkFileUse);
            }
            // The empty-path check matches buildPlanEntries(), because a record with no
            // path is not a usable target. It also keeps the plan's verdict below about the
            // name alone, because with the path guarded here the plan refuses only the name.
            $read = PathActionPlanBuilder::silentWhenFailed($this->mediaFileRepository->findFileById($fileId))->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                return Response::html(InlineStatus::error(ReaderMessage::of($read)));
            }
            $file = $read->getValue();
            if ($file === null || $file->deletedAt !== null || $file->filePath === '') {
                return $this->renderRenameDialog($kind, $fileId, $folderPath, $newName, 'The file is no longer in the library.', $askConnections, $checkFileUse);
            }
            $currentFilename = $file->filename !== '' ? $file->filename : basename($file->filePath);
            // A name that is not UTF-8 reached the field with U+FFFD in it, so that is the name unchanged.
            if ($newName === $currentFilename || $newName === VisibleText::validUtf8($currentFilename)) {
                return new Response('', 200, ['Content-Type' => 'text/html; charset=UTF-8']);
            }

            // The run fits the name under the Long Name Handling setting, so a name it would refuse
            // is refused here, and the library shows the name it would write.
            if (!PathNormalizer::holdsASeparator($newName)) {
                $fitted = $this->renamedNameFitter->fit($file->filePath, dirname($file->filePath) . '/' . $newName, false);
                if ($fitted->isFailure()) {
                    return $this->renderRenameDialog($kind, $fileId, $folderPath, $newName, ReaderMessage::of($fitted), $askConnections, $checkFileUse);
                }
                $writtenName = basename($fitted->getValue());
            }

            // A file becomes a plan-driven async rename-files task, in explicit mode with
            // one entry. The plan owns the name rule, so its verdict on the name is asked
            // before the launch and read as a sentence, because its own message is written
            // for a log. Any other refusal, such as a title tag's safety policy or a queue
            // refusal, is shown as the launch words it, because the name was not the problem.
            $plan = [
                'version'        => 1,
                'mode'           => 'explicit',
                'ask_connections_to_rescan' => $askConnections,
                'entries'        => [['media_file_id' => $fileId, 'path' => $file->filePath, 'new_name' => $newName]],
            ];
            if (RenamePlan::fromArray($plan)->isFailure()) {
                return $this->renderRenameDialog($kind, $fileId, $folderPath, $newName, NameMark::fromStars('*New Name* must be a bare file name, with no slashes, and not "." or "..".'), $askConnections, $checkFileUse);
            }
            $launch = $this->taskHandler->launch([
                'task_key'        => $this->taskRegistry->keyFor(RenameFiles::class),
                'plan'           => $plan,
                ...($checkFileUse === null ? [] : ['options' => ['check_file_use' => $checkFileUse]]),
                'trigger_source' => 'manual',
            ])->asAnswer()->log($this->resultHandler, __METHOD__);
            if ($launch->isFailureOrNoOp()) {
                return $this->renderRenameDialog($kind, $fileId, $folderPath, $newName, ReaderMessage::of($launch), $askConnections, $checkFileUse);
            }
        }

        $this->logger->info(sprintf('Queued renaming of the %s to "%s".', $kind, LogText::name($newName)), LogCategory::forClass(self::class));

        return JsonResponseHeader::apply(Response::html(''), [
            'ctx:pathRenamed' => [
                'taskKey' => $this->taskRegistry->keyFor($kind === 'folder' ? MoveFiles::class : RenameFiles::class),
                'jobId' => Cast::toInt(((array) $launch->getValue())['job_id'] ?? 0),
                'kind'       => $kind,
                'fileId'     => $kind === 'file' ? $fileId : null,
                'folderPath' => $kind === 'folder' ? $folderPath : null,
                'newName'    => $writtenName ?? $newName,
            ],
        ], $this->logger, 'HX-Trigger-After-Swap');
    }

    /**
     * The dialog's "skip files still being written" checkbox, or null when this
     * request never carried the field.
     *
     * An unchecked checkbox posts nothing, so absence alone cannot mean off. That lets any
     * caller unaware of the option disable the safety check for its run. The dialog posts
     * an always-present marker alongside it, and only a request carrying that marker may
     * answer the question. Everything else returns null and rides the
     * `tasks.default_check_file_use` setting, which is the safe default.
     */
    private function postedFileUseChoice(Request $request): ?bool
    {
        if (!$request->getBoolInput('check_file_use_present', false)) {
            return null;
        }

        return $request->getBoolInput('check_file_use', false);
    }

    /**
     * @param list<int> $fileIds
     * @param list<string> $folderPaths
     * @param list<int>|null $shown The files the table's filters show under Folders mode's folders, or null.
     */
    private function renderMoveDialog(
        array $fileIds,
        array $folderPaths,
        string $prefillPath,
        string $noteText,
        string $errorMessage,
        string $operationMode,
        ?bool $askChecked = null,
        ?bool $fileUseChecked = null,
        bool $titleLocked = false,
        ?array $shown = null,
        string $filterQuery = '',
    ): Response {
        $described = $this->buildDialogPresentationData($fileIds, $folderPaths, $prefillPath, $operationMode, $shown);
        if ($described->isFailure()) {
            return Response::html(InlineStatus::error(ReaderMessage::of($described)));
        }
        $dialogData = $described->getValue();
        $modeData = self::withSubmitLabels($dialogData['operationModeData'], 'Move');
        if ($titleLocked) {
            // Move Title moves the title or nothing, so a folder no title holds is refused here
            // rather than moved as a folder.
            if ($modeData['mode'] !== 'titles' && $errorMessage === '') {
                $errorMessage = 'Cannot continue: this folder is in no title.';
            }
            $modeData = ['mode' => 'titles', 'locked' => true] + $modeData;
        }
        $affectedByMode = $dialogData['affectedByMode'];
        $askConnectionsData = $dialogData['askConnectionsData'];
        $html = $this->viewRenderer->render('partials/ctx-dialog-path-move.php', [
            'filterQuery'            => $filterQuery,
            'fileIds'                => $fileIds,
            'folderPaths'            => $folderPaths,
            'prefillPath'            => $prefillPath,
            'noteText'               => $noteText,
            'errorMessage'           => $errorMessage,
            'operationModeData'       => $modeData,
            'csrfToken'              => $this->csrfService->ensureSessionToken(),
            'affectedByMode'         => $affectedByMode,
            'askConnectionsData' => $askConnectionsData,
            'askConnectionsDefaultChecked' => $askConnectionsData['enabled'] && ($askChecked ?? true),
            'fileUseDefaultChecked'  => $fileUseChecked ?? $this->config->settingBool('tasks.default_check_file_use'),
            'art' => $this->selectionArt($fileIds, $modeData),
            'favoritePaths' => array_column($this->pathNavRepository->loadFavorites(), 'path'),
        ]);
        return Response::html($html);
    }

    /**
     * Everything the move and copy dialogs show about a selection.
     *
     * {@see PathActionPlanBuilder::describeSelection()} resolves the selection once, and the two
     * toggles reuse its resolved entries rather than looking each file up again. A read that
     * failed is logged here and comes back as the failure the dialog shows in its place.
     *
     * @param list<int> $fileIds
     * @param list<string> $folderPaths
     * @param list<int>|null $shown The files the table's filters show under Folders mode's folders, or null.
     * @return Result<array{
     *     operationModeData: array<string, mixed>,
     *     affectedByMode: array<string, array{
     *         affectedFiles: list<array{id: int, filename: string, dir: string}>,
     *         affectedFolders: list<array{path: string, name: string, fileCount: int, files: list<string>}>
     *     }>,
     *     askConnectionsData: AskAnswer
     * }>
     */
    private function buildDialogPresentationData(
        array $fileIds,
        array $folderPaths,
        string $prefillPath,
        string $operationMode,
        ?array $shown = null,
    ): Result {
        $described = $this->planBuilder->describeSelection($fileIds, $folderPaths, $prefillPath, $operationMode, $shown)
            ->log($this->resultHandler, __METHOD__);
        if ($described->isFailure()) {
            return $described;
        }
        $selection = $described->getValue();

        return Result::successWithArray([
            'operationModeData'      => $selection['operationModeData'],
            'affectedByMode'         => $selection['affectedByMode'],
            'askConnectionsData'     => $this->resolveAskConnections(
                $selection['selectedFileEntries'],
                $selection['folderRoots'],
            ),
        ]);
    }

    /**
     * @param list<int> $fileIds
     * @param list<string> $folderPaths
     * @param list<int>|null $shown The files the table's filters show under Folders mode's folders, or null.
     */
    private function renderCopyDialog(
        array $fileIds,
        array $folderPaths,
        string $prefillPath,
        string $noteText,
        string $errorMessage,
        string $operationMode,
        ?bool $askChecked = null,
        ?bool $fileUseChecked = null,
        ?array $shown = null,
        string $filterQuery = '',
    ): Response {
        $described = $this->buildDialogPresentationData($fileIds, $folderPaths, $prefillPath, $operationMode, $shown);
        if ($described->isFailure()) {
            return Response::html(InlineStatus::error(ReaderMessage::of($described)));
        }
        $dialogData = $described->getValue();
        $modeData = self::withSubmitLabels($dialogData['operationModeData'], 'Copy');
        $affectedByMode = $dialogData['affectedByMode'];
        $askConnectionsData = $dialogData['askConnectionsData'];
        $html = $this->viewRenderer->render('partials/ctx-dialog-path-copy.php', [
            'filterQuery'            => $filterQuery,
            'fileIds'                => $fileIds,
            'folderPaths'            => $folderPaths,
            'prefillPath'            => $prefillPath,
            'noteText'               => $noteText,
            'errorMessage'           => $errorMessage,
            'operationModeData'       => $modeData,
            'csrfToken'              => $this->csrfService->ensureSessionToken(),
            'affectedByMode'         => $affectedByMode,
            'askConnectionsData' => $askConnectionsData,
            'askConnectionsDefaultChecked' => $askConnectionsData['enabled'] && ($askChecked ?? true),
            'fileUseDefaultChecked'  => $fileUseChecked ?? $this->config->settingBool('tasks.default_check_file_use'),
            'art' => $this->selectionArt($fileIds, $modeData),
            'favoritePaths' => array_column($this->pathNavRepository->loadFavorites(), 'path'),
        ]);
        return Response::html($html);
    }

    /**
     * The artwork header of a selection that is one title's own folder, else null. A folder
     * inside a title is a part of it, so its dialog keeps the plain header.
     *
     * @param list<int> $fileIds
     * @param array<string, mixed> $modeData From {@see PathActionPlanBuilder::describeSelection()}.
     */
    private function selectionArt(array $fileIds, array $modeData): ?ModalArt
    {
        $titles = Cast::toStringList($modeData['titlePaths'] ?? []);

        return $fileIds === [] && count($titles) === 1 && (bool) ($modeData['movingTitle'] ?? false)
            ? $this->titleArt->forFolder($titles[0])
            : null;
    }

    private function renderRenameDialog(
        string $kind,
        int $fileId,
        string $folderPath,
        string $currentName,
        string $errorMessage,
        ?bool $askChecked = null,
        ?bool $fileUseChecked = null,
    ): Response {
        $paths = $kind === 'folder' ? [$folderPath] : [];
        $fileIds = $kind === 'file' && $fileId > 0 ? [$fileId] : [];
        $planned = $this->planBuilder->buildPlanEntries($fileIds)->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            return Response::html(InlineStatus::error(ReaderMessage::of($planned)));
        }
        $askConnectionsData = $this->resolveAskConnections($planned->getValue(), $paths);
        $html = $this->viewRenderer->render('partials/ctx-dialog-path-rename.php', [
            'art'                    => $kind === 'folder' ? $this->titleArt->forFolder($folderPath) : null,
            'kind'                   => $kind,
            'fileId'                 => $fileId,
            'folderPath'             => $folderPath,
            'currentName'            => $currentName,
            'errorMessage'           => $errorMessage,
            'csrfToken'              => $this->csrfService->ensureSessionToken(),
            'askConnectionsData' => $askConnectionsData,
            'askConnectionsDefaultChecked' => $askConnectionsData['enabled'] && ($askChecked ?? true),
            'fileUseDefaultChecked'  => $fileUseChecked ?? $this->config->settingBool('tasks.default_check_file_use'),
        ]);
        return Response::html($html);
    }

    /**
     * Announce a launched plan to the front-end.
     *
     * `succeeded` is the number of plan entries, which are the files that will be acted
     * on, rather than the size of the selection a folder expands from. Nothing has happened
     * when this fires, because the task is async and the reconciler owns the outcome, so
     * the front end words this as work in progress rather than work done.
     *
     * There is no `failed` counterpart. Both callers would pass it a hardcoded 0, which
     * leaves an unreachable branch in the front end formatting a failure count that never
     * arrives.
     *
     * `$rows` names the files and folders the run acts on, which go in the body, so the header
     * stays one size however many files the selection holds.
     *
     * @param array<string, mixed> $extraPayload
     * @param array<string, mixed> $rows
     */
    private function successResponse(string $eventName, int $entryCount, array $extraPayload, array $rows = []): Response
    {
        $run = ['succeeded' => $entryCount] + $extraPayload;
        if ($rows === []) {
            return JsonResponseHeader::apply(Response::html(''), [$eventName => $run], $this->logger, 'HX-Trigger-After-Swap');
        }

        return JsonResponseHeader::withRowsInBody($eventName, $run, $rows, $this->logger);
    }

    /**
     * Resolve the Ask Connections to Rescan box for this selection, by flattening it to one
     * path list for the resolver every dialog uses.
     *
     * @param list<array{media_file_id: int, path: string}> $selectedFileEntries
     * @param list<string> $folderPaths
     * @return AskAnswer
     */
    private function resolveAskConnections(array $selectedFileEntries, array $folderPaths): array
    {
        return $this->askConnectionsOptions->resolve([...$folderPaths, ...array_column($selectedFileEntries, 'path')]);
    }

    /**
     * The folder paths a dialog posted, as given, because a folder on disk may end in a space.
     *
     * @return list<string>
     */
    private function extractStringList(mixed $raw): array
    {
        return array_values(array_filter(
            Cast::toStringList((array) $raw),
            static fn(string $path): bool => !PathNormalizer::isBlank($path),
        ));
    }
}
