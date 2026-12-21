<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Paths\TitlePathResolver;
use App\Library\Release\ReleaseFacts;
use App\MediaManager\Models\MediaManagerReleaseSelection;
use App\Tasks\User\Rename\MediaManagerRenameLauncher;
use App\Web\Http\JsonResponseHeader;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\InlineStatus;
use App\Web\Security\CsrfService;
use App\Web\Services\EditFileLimit;
use App\Web\Services\MixedEditSelectionResolver;
use App\Web\Services\PathActionPlanBuilder;
use App\Web\Services\ReleaseEditOutcome;
use App\Web\Services\ReleaseEditService;
use App\Web\Services\ReleaseEditState;
use App\Web\Templating\ViewRenderer;

/** HTTP adapter for release edits.
 * @phpstan-import-type ReleasePatch from ReleaseFacts
 */
final class ReleaseInfoController
{
    private const int MAX_FOLDER_FILES = 250;

    /** @var list<string> */
    private const array TEXT_FIELDS = [
        'source',
        'quality_name',
        'streaming_service',
        'release_group',
        'edition',
        'version',
        'notes',
    ];

    /** @var list<string> */
    private const array BOOL_FIELDS = ['proper', 'repack'];

    /** The header whose event tells the page what was saved. */
    private const string SAVED_HEADER = 'HX-Trigger-After-Swap';

    public function __construct(
        private readonly MediaFileRepository $mediaFileRepository,
        private readonly MediaFileScopeRepository $mediaFileScopeRepository,
        private readonly ReleaseEditService $editor,
        private readonly TitlePathResolver $titlePathResolver,
        private readonly MixedEditSelectionResolver $mixedEditSelectionResolver,
        private readonly CsrfService $csrfService,
        private readonly ViewRenderer $viewRenderer,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly MediaManagerRenameLauncher $renameLauncher,
    ) {}

    /** GET /partials/ctx-dialog/release-info */
    public function dialogPartial(Request $request): Response
    {
        $idsResult = ($request->getQueryParam('folder_paths', []) !== []
            ? $this->mixedEditSelectionResolver->resolve($request, 'Release Info', EditFileLimit::anyFiles(self::MAX_FOLDER_FILES))
            : $this->resolveFileIdsFromQuery($request))->log($this->resultHandler, __METHOD__);
        if ($idsResult->isFailure()) {
            return $this->dialogError(ReaderMessage::of($idsResult));
        }

        return $this->renderDialog($idsResult->getValue(), '');
    }

    /** POST /partials/ctx-dialog/release-info */
    public function dialogPost(Request $request): Response
    {
        $fileIds = Cast::toPositiveIntList((array) $request->getBodyParam('file_ids', []));
        $this->logger->debug(NameMark::fromStars('*Release Info* dialogPost: ') . CountFormatter::withNoun(count($fileIds), 'file', 'files'), LogCategory::forClass(self::class));
        if ($fileIds === []) {
            return $this->dialogError('No files selected.');
        }

        $patchResult = $this->patchFromRequest($request)->log($this->resultHandler, __METHOD__);
        if ($patchResult->isFailure()) {
            return $this->renderDialog($fileIds, ReaderMessage::of($patchResult), $request);
        }
        $patch = $patchResult->getValue();
        $reset = $this->resetFields($request);
        if ($patch === [] && $reset === []) {
            return $this->savedResponse(0);
        }
        $stateResult = $this->loadState($fileIds)->log($this->resultHandler, __METHOD__);
        if ($stateResult->isFailure()) {
            return $this->dialogError(ReaderMessage::of($stateResult));
        }
        $state = $stateResult->getValue();
        $save = $this->editor->save($state, $patch, $reset, $request->getBoolInput('update_remote', false))
            ->log($this->resultHandler, __METHOD__);
        if ($save->isFailure()) {
            return $this->renderState($state, ReaderMessage::of($save), $request);
        }
        $outcome = $save->getValue();
        if ($outcome->failed !== []) {
            $retry = $this->loadState(array_keys($outcome->failed))->log($this->resultHandler, __METHOD__);
            if ($retry->isFailure()) {
                return $this->dialogError('Local release info was saved. ' . ReaderMessage::of($retry));
            }
            $rename = $this->queueRename($request, $state, $outcome);
            $saved = $this->savedResponse($outcome->saved, $outcome->remoteUpdated, $outcome->localOnly, $rename?->isSuccess() === true);
            $message = 'Local release info was saved. '
                . ($outcome->remoteUpdated > 0 ? CountFormatter::withNoun($outcome->remoteUpdated, 'file was', 'files were') . ' updated in Sonarr or Radarr. ' : '')
                . implode(' ', array_unique($outcome->failed))
                . ($rename?->isFailure() === true ? ' The rename was not queued. ' . ReaderMessage::of($rename) : '')
                . NameMark::fromStars(' *Retry Update* applies only to the files that failed.');

            return $this->renderState($retry->getValue(), $message, $request, true)
                ->withHeader(self::SAVED_HEADER, $saved->getHeaders()[self::SAVED_HEADER] ?? '');
        }
        $rename = $this->queueRename($request, $state, $outcome);
        $saved = $this->savedResponse($outcome->saved, $outcome->remoteUpdated, $outcome->localOnly, $rename?->isSuccess() === true);
        if ($rename === null || $rename->isSuccess()) {
            return $saved;
        }

        // The edit is saved, so the table refreshes as for any save, and the dialog stays open on
        // what it saved. Save then asks for the rename again.
        $current = $this->loadState(array_keys($state->paths))->log($this->resultHandler, __METHOD__);
        $message = 'Release info was saved, but the rename was not queued. ' . ReaderMessage::of($rename);
        $dialog = $current->isFailure()
            ? $this->dialogError($message)
            : $this->renderState($current->getValue(), $message, $request);

        return $dialog->withHeader(self::SAVED_HEADER, $saved->getHeaders()[self::SAVED_HEADER] ?? '');
    }

    /**
     * Queues the rename of the edited files when the dialog asked for it, or answers null when
     * there is none to queue. The names come from the Sonarr or Radarr record, so only an edit
     * that reached it is renamed. See docs/MEDIA_MANAGERS.md "Rescan and rename".
     *
     * @return Result<mixed>|null
     */
    private function queueRename(Request $request, ReleaseEditState $state, ReleaseEditOutcome $outcome): ?Result
    {
        if (!$request->getBoolInput('update_remote', false)
            || !$request->getBoolInput('rename_in_media_manager', false)
            || $outcome->remoteUpdated === 0) {
            return null;
        }

        return $this->renameLauncher
            ->launchAfterRecordEdit(array_values(array_diff_key(array_intersect_key($state->paths, $state->remote->targets), $outcome->failed)))
            ->log($this->resultHandler, __METHOD__);
    }

    /** @param list<int> $fileIds */
    private function renderDialog(array $fileIds, string $errorMessage, ?Request $submitted = null): Response
    {
        $state = $this->loadState($fileIds)->log($this->resultHandler, __METHOD__);
        if ($state->isFailure()) {
            return $this->dialogError(ReaderMessage::of($state));
        }
        return $this->renderState($state->getValue(), $errorMessage, $submitted);
    }

    /** @param list<int> $fileIds
     * @return Result<ReleaseEditState>
     */
    private function loadState(array $fileIds): Result
    {
        if ($fileIds === []) {
            return Result::invalidArgumentFailure('No files selected.');
        }
        if (count($fileIds) > self::MAX_FOLDER_FILES) {
            return Result::invalidArgumentFailure(NameMark::fromStars('*Release Info* supports at most ') . self::MAX_FOLDER_FILES . ' files at once.');
        }
        $read = PathActionPlanBuilder::silentWhenFailed($this->mediaFileRepository->findLiveFilePathsByIds($fileIds));
        if ($read->isFailure()) {
            return $read;
        }
        $paths = $read->getValue();
        if ($paths === []) {
            return Result::invalidArgumentFailure('None of the selected files is in the library.');
        }
        return $this->editor->load($paths);
    }

    private function renderState(ReleaseEditState $state, string $errorMessage, ?Request $submitted = null, bool $retry = false): Response
    {
        $rows = [];
        foreach (array_keys($state->paths) as $id) {
            $rows[] = $state->effective($id);
        }
        $fields = $this->aggregateFields($rows, $state->remote);
        $choices = $state->remote->choices();
        if ($choices !== [] && !$fields['quality_name']['mixed']) {
            $fields['quality_name']['value'] = $state->remote->qualityKey(Cast::toString($fields['quality_name']['value']));
        }
        $dirty = $submitted === null ? [] : array_values(array_filter((array) $submitted->getBodyParam('changed', []), is_string(...)));
        foreach ($dirty as $field) {
            if (!isset($fields[$field]) || $submitted === null) {
                continue;
            }
            $fields[$field] = ['mixed' => false, 'value' => in_array($field, self::BOOL_FIELDS, true)
                ? $submitted->getBoolInput($field, false) : $submitted->getStringInput($field, '')];
        }
        $remoteRows = array_map(static fn($target): ReleaseFacts => $target->facts(), array_values($state->remote->targets));
        $remoteFields = $remoteRows === [] ? [] : $this->aggregateFields($remoteRows, $state->remote);
        $overrides = [];
        foreach ($state->local as $row) {
            foreach ($row['facts']->overrides as $field) {
                $overrides[$field] = ($overrides[$field] ?? 0) + 1;
            }
        }
        $names = [];
        $editionIsRemote = false;
        $resettable = [];
        foreach ($state->remote->targets as $target) {
            $names[$target->connectionName()] = true;
            $editionIsRemote = $editionIsRemote || in_array('edition', $target->fields(), true);
        }
        foreach (ReleaseFacts::FIELDS as $field) {
            $count = 0;
            foreach ($state->remote->targets as $target) {
                $count += in_array($field, $target->fields(), true) ? 1 : 0;
            }
            if ($count === count($state->paths)) {
                $resettable[] = $field;
            }
        }
        return Response::html($this->viewRenderer->render('partials/ctx-dialog-release-info.php', [
            'fileIds' => array_keys($state->paths),
            'filePaths' => array_values($state->paths),
            'heading' => CountFormatter::withNoun(count($state->paths), 'file selected', 'files selected'),
            'editionIsLocal' => !$editionIsRemote,
            'fields' => $fields, 'remoteFields' => $remoteFields, 'overrides' => $overrides, 'qualityChoices' => $choices,
            'remoteCount' => count($state->remote->targets), 'connectionNames' => array_keys($names),
            'connectedCount' => count($state->remote->connectedIds),
            'unavailable' => array_values(array_unique($state->remote->unavailable)),
            'resetFields' => $submitted === null ? [] : $this->resetFields($submitted),
            'resettable' => $resettable,
            'dirtyFields' => $dirty, 'retry' => $retry,
            'updateRemote' => $submitted === null || $submitted->getBoolInput('update_remote', false),
            'renameInMediaManager' => $submitted !== null && $submitted->getBoolInput('rename_in_media_manager', false),
            'errorMessage' => $errorMessage, 'csrfToken' => $this->csrfService->ensureSessionToken(),
        ]));
    }

    /** @return list<string> */
    private function resetFields(Request $request): array
    {
        return array_values(array_intersect(array_filter((array) $request->getBodyParam('reset', []), is_string(...)), ReleaseFacts::FIELDS));
    }

    /** @return Result<list<int>> */
    private function resolveFileIdsFromQuery(Request $request): Result
    {
        $folderPath = trim($request->getStringQuery('folder_path', ''));
        if ($folderPath === '') {
            return Result::successWithArray(Cast::toPositiveIntList((array) $request->getQueryParam('file_ids', [])));
        }
        if (!$this->titlePathResolver->isTitleOrBelowPath($folderPath)) {
            return Result::invalidArgumentFailure(
                NameMark::fromStars('*Release Info* is only available for a title folder or a season folder within it.'),
            );
        }

        $read = PathActionPlanBuilder::silentWhenFailed($this->mediaFileScopeRepository->findLiveFileIdsByFolderPath($folderPath));
        if ($read->isFailure()) {
            return $read;
        }
        $ids = $read->getValue();
        if (count($ids) > self::MAX_FOLDER_FILES) {
            return Result::invalidArgumentFailure(
                'This folder has ' . count($ids) . ' files. The limit is '
                . self::MAX_FOLDER_FILES . ' files at once. Open a season or a more specific folder.',
            );
        }

        return Result::successWithArray($ids);
    }

    /**
     * @param list<ReleaseFacts> $rows
     * @return array<string, array{mixed: bool, value: string|int|bool|null}>
     */
    private function aggregateFields(array $rows, MediaManagerReleaseSelection $remote): array
    {
        $fields = [];
        foreach (ReleaseFacts::FIELDS as $name) {
            $values = [];
            foreach ($rows as $facts) {
                $values[] = $this->fieldKey($facts, $name, $remote);
            }
            $unique = array_values(array_unique($values));
            $fields[$name] = [
                'mixed' => count($unique) > 1,
                'value' => count($unique) === 1 ? $this->fieldValue($rows[0], $name) : null,
            ];
        }

        return $fields;
    }

    private function fieldKey(ReleaseFacts $facts, string $name, MediaManagerReleaseSelection $remote): string
    {
        $value = $this->fieldValue($facts, $name);
        if ($name === 'quality_name' && is_string($value)) {
            return $remote->qualityKey($value);
        }
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return (string) $value;
    }

    private function fieldValue(ReleaseFacts $facts, string $name): string|int|bool|null
    {
        return $facts->value($name);
    }

    /** @return Result<ReleasePatch> */
    private function patchFromRequest(Request $request): Result
    {
        $rawChanged = $request->getBodyParam('changed', []);
        $names = [];
        foreach (is_array($rawChanged) ? $rawChanged : [$rawChanged] as $name) {
            $field = Cast::toString($name);
            if ($field !== '') {
                $names[$field] = true;
            }
        }

        $patch = [];
        foreach (self::TEXT_FIELDS as $field) {
            if (!isset($names[$field])) {
                continue;
            }
            $value = trim($request->getStringInput($field, ''));
            $patch[$field] = $value === '' ? null : $value;
        }
        foreach (['resolution', 'revision_real'] as $field) {
            if (!isset($names[$field])) {
                continue;
            }
            $raw = trim($request->getStringInput($field, ''));
            if ($raw !== '' && (preg_match('/^\d{1,9}$/D', $raw) !== 1)) {
                return Result::invalidArgumentFailure(($field === 'resolution' ? 'Resolution' : 'Real revision') . ' must be a whole number of 0 or more, or blank.');
            }
            $patch[$field] = $raw === '' ? null : Cast::toInt($raw);
        }
        foreach (self::BOOL_FIELDS as $field) {
            if (!isset($names[$field])) {
                continue;
            }
            $patch[$field] = $request->getBoolInput($field, false);
        }

        return Result::successWithArray($patch);
    }

    private function savedResponse(int $count, int $remoteUpdated = 0, int $localOnly = 0, bool $renameQueued = false): Response
    {
        return JsonResponseHeader::apply(Response::html(''), [
            'ctx:releaseEdited' => ['count' => $count, 'remoteUpdated' => $remoteUpdated, 'localOnly' => $localOnly, 'renameQueued' => $renameQueued],
        ], $this->logger, self::SAVED_HEADER);
    }

    private function dialogError(string $message): Response
    {
        return Response::html(InlineStatus::error($message));
    }
}
