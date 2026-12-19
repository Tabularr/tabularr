<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Utils\NameMark;
use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\EpisodeTitles;
use App\Core\Files\LongNameMode;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Http\RequestJson;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Rename\BulkRenameMode;
use App\Library\Rename\FilenameTemplate;
use App\Library\Rename\FilenameTemplateEngine;
use App\Library\Rename\FilenameTemplateTokenTable;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Rename\RenameEditEngine;
use App\Library\Rename\RenameEditList;
use App\Library\Rename\RenameNumberingFile;
use App\Library\Rename\RenameRuleEngine;
use App\Library\Rename\RenameRules;
use App\Library\Rename\RenameTargetName;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarFolderListing;
use App\Library\Rename\SubtitleRenamePolicy;
use App\Library\Rename\TemplateContext;
use App\Library\Rename\TemplateContextLoader;
use App\Library\Rename\TemplateContextSource;
use App\MediaServer\Notify\AskConnectionsOptionsResolver;
use App\MediaTable\Presets\UiPresetRepository;
use App\MetadataProvider\SearchMatchHolds;
use App\Tasks\Execution\Models\LongNamesTaskOption;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Manage\RenameFiles;
use App\Web\Http\JsonResponseHeader;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\InlineStatus;
use App\Web\Security\CsrfService;
use App\Web\Services\CatalogTemplateFieldValueSource;
use App\Web\Services\FilterVocabularyProvider;
use App\Web\Services\PathActionPlanBuilder;
use App\Web\Services\SelectionCeiling;
use App\Web\Services\SelectionHash;
use App\Web\Templating\ViewRenderer;

/**
 * Bulk-rename dialog handler.
 *
 * The single-item file and folder rename and the move and copy dialogs live in
 * {@see PathActionController}, and bulk-rename stays here because it runs its own
 * preview flow. It launches the plan-driven Rename Files task in rules, explicit, template or edit
 * mode, the worker recomputes names authoritatively, and the reconciler and finalizer keep
 * the database in step. The names computed here are advisory and update the visible rows
 * optimistically.
 */
final class FileDialogController
{
    /** The keys of a catalog group that say whether it has what it needs, as the builders read them. */
    private const array SOURCE_AVAILABILITY = ['available' => true, 'required_connection' => true, 'needs_nfo_path' => true, 'unavailable_title' => true, 'unavailable_until' => true];

    public function __construct(
        private readonly MediaFileRepository $mediaFileRepository,
        private readonly MediaFileScopeRepository $mediaFileScopeRepository,
        private readonly CsrfService         $csrfService,
        private readonly ViewRenderer        $viewRenderer,
        private readonly LoggerInterface      $logger,
        private readonly RenameRuleEngine    $renameRuleEngine,
        private readonly TaskHandler         $taskHandler,
        private readonly ResultHandler       $resultHandler,
        private readonly UiPresetRepository  $uiPresetRepository,
        private readonly Config              $config,
        private readonly AskConnectionsOptionsResolver $askConnectionsOptions,
        private readonly UnreachableRootGuard $rootGuard,
        private readonly TemplateContextSource $templateContextSource,
        private readonly AppSettingsRepository $appSettingsRepository,
        private readonly FilterVocabularyProvider $vocabulary,
        private readonly SubtitleRenamePolicy $subtitleRenamePolicy,
        private readonly RenameEditEngine $renameEditEngine,
        private readonly SidecarFiles $sidecarFiles,
        private readonly TaskRegistry $taskRegistry,
        private readonly RenamedNameFitter $renamedNameFitter,
        private readonly SearchMatchHolds $searchMatchHolds,
    ) {}

    // Bulk Rename

    /** GET /partials/ctx-dialog/bulk-rename?file_ids[]=N&file_ids[]=M */
    public function bulkRenameDialogPartial(Request $request): Response
    {
        $resolved = $this->resolveRequestedFileIds($request)->log($this->resultHandler, __METHOD__);
        if ($resolved->isFailure()) {
            return Response::html(InlineStatus::error(ReaderMessage::of($resolved)));
        }
        $fileIds = $resolved->getValue();
        $this->logger->debug('bulkRenameDialogPartial: ' . count($fileIds) . ' files', LogCategory::forClass(self::class));

        $expectedHash = $request->getStringQuery('selection_hash', '');
        if ($request->getStringQuery('folder_path', '') !== '' && $expectedHash !== ''
            && !hash_equals($expectedHash, SelectionHash::ofIds($fileIds))) {
            return Response::html(InlineStatus::error(NameMark::fromStars('Open *Bulk Rename* again because the folder changed while the dialog was loading.')));
        }
        if (empty($fileIds)) {
            return Response::html(InlineStatus::error('No files selected.'));
        }
        // The dialog reads and draws every file, so a larger selection is refused before any read.
        $tooMany = (new SelectionCeiling('Bulk Rename', SettingsRegistry::BULK_RENAME_MAX_FILES, 'rename one season folder of a show at a time'))
            ->refusal(count($fileIds));
        if ($tooMany !== '') {
            return Response::html(InlineStatus::error($tooMany));
        }

        $loaded = $this->loadBulkFiles($fileIds)->log($this->resultHandler, __METHOD__);
        if ($loaded->isFailure()) {
            return Response::html(InlineStatus::error(ReaderMessage::of($loaded)));
        }
        $display = $this->displayFiles($loaded->getValue());
        if (empty($display)) {
            return Response::html(InlineStatus::error('None of the selected files is in the library.'));
        }
        if (count($display) !== count($fileIds)) {
            $missing = count($fileIds) - count($display);
            return Response::html(InlineStatus::error($this->unavailableSelectionMessage($missing)));
        }

        return $this->renderBulkRenameDialog($display, [], '');
    }

    /**
     * GET /partials/ctx-dialog/bulk-rename/folder-count?folder_path=...
     *
     * Preflight used by the folder "Bulk Rename Files…" menu item: resolves a folder
     * to the media-file IDs under it (the folder itself and every subfolder, so tree
     * view works) and reports the count so the client can gate a confirmation dialog
     * behind the configured threshold ({@see SettingsRegistry} key
     * `ui.bulk_rename_confirm_threshold`). The client re-requests the folder with a
     * selection hash, so a changed folder cannot add files after confirmation.
     */
    public function folderFileCount(Request $request): Response
    {
        $folderPath = trim($request->getStringQuery('folder_path', ''));
        if ($folderPath === '') {
            $this->logger->notice('folderFileCount called without a folder_path', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'A folder_path is required.'], 400);
        }

        $resolved = $this->fileIdsUnderFolder($folderPath)->log($this->resultHandler, __METHOD__);
        if ($resolved->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($resolved)], 503);
        }
        $fileIds = $resolved->getValue();
        $count = count($fileIds);
        $threshold = $this->config->settingInt('ui.bulk_rename_confirm_threshold');
        $this->logger->debug('folderFileCount folder=' . LogText::path($folderPath)
            . ' files=' . $count . ' threshold=' . $threshold, LogCategory::forClass(self::class));

        if ($count === 0) {
            return Response::json([
                'ok'       => true,
                'count'    => 0,
                'selection_hash' => SelectionHash::ofIds([]),
                'confirm'  => false,
            ]);
        }

        return Response::json([
            'ok'         => true,
            'count'      => $count,
            'selection_hash' => SelectionHash::ofIds($fileIds),
            // Past the dialog's ceiling the dialog says why it does not open, so nothing is asked.
            'confirm'    => $count > $threshold && $count <= SettingsRegistry::BULK_RENAME_MAX_FILES,
            'threshold'  => $threshold,
            'tree_mode'  => true,
        ]);
    }

    /**
     * POST /partials/ctx-dialog/bulk-rename
     *
     * Launches a rename plan for the selected files in the chosen mode.
     * Rules and templates are computed by the worker. Name lists carry explicit filenames.
     * The `edits` field holds the preview's direct edits as JSON, which the worker replays
     * on the current name in Edit mode.
     */
    public function bulkRenameDialogPost(Request $request): Response
    {
        $requestedMode = $this->requestedRenameMode($request);
        if ($requestedMode === null) {
            $this->logger->notice('Unknown bulk rename mode.', LogCategory::forClass(self::class));
            return Response::html(InlineStatus::error('Unknown rename mode.'), 400);
        }
        $mode = $requestedMode->value;
        $rulesInput = $this->collectRuleInput($request);
        $preserveSubtitleTags = $request->getBoolInput('preserve_subtitle_tags', false);
        $rulesInput['preserve_subtitle_tags'] = $preserveSubtitleTags;
        $renameSidecars = $request->getBoolInput('rename_sidecars', false);
        $rulesInput['rename_sidecars'] = $renameSidecars;
        $template = $request->getStringInput('template', '');
        $nameList = $request->getStringInput('name_list', '');
        $keepOriginalExtension = $request->getBoolInput('keep_original_extension', false);
        $numberConflicts = $mode === BulkRenameMode::List->value && $request->getBoolInput('number_conflicts', false);
        // Normalize a raw file_ids input into a list of positive ints, preserving order.
        $fileIds = Cast::toPositiveIntList((array) $request->getBodyParam('file_ids', []));
        $orderedIds = $mode === BulkRenameMode::List->value
            ? Cast::toPositiveIntList((array) $request->getBodyParam('ordered_file_ids', []))
            : [];
        $askConnections = $request->getBoolInput('ask_connections_to_rescan', false);
        // Every mode posts the edit list so a refused launch keeps it, and only Edit mode reads it.
        $editsJson = $request->getStringInput('edits', '');
        // It rides in the rule input so a refused launch shows the dialog with the choice kept.
        $longNames = $this->requestedLongNames($request);
        $rulesInput[LongNamesTaskOption::KEY] = $longNames;

        $this->logger->debug('bulkRenameDialogPost: ' . count($fileIds) . ' files mode=' . $mode, LogCategory::forClass(self::class));

        if (empty($fileIds)) {
            $this->logger->notice('bulkRenameDialogPost no file IDs', LogCategory::forClass(self::class));
            return $this->renderBulkRenameError($fileIds, $rulesInput, 'No files selected.', $askConnections, $mode, $nameList, $orderedIds, $keepOriginalExtension, $numberConflicts, $editsJson);
        }

        $editsResult = RenameEditList::fromJson($requestedMode === BulkRenameMode::Edit ? $editsJson : '')->log($this->resultHandler, __METHOD__);
        if ($editsResult->isFailure()) {
            return $this->renderBulkRenameError($fileIds, $rulesInput, ReaderMessage::of($editsResult), $askConnections, $mode, $nameList, $orderedIds, $keepOriginalExtension, $numberConflicts, '');
        }
        $edits = $editsResult->getValue();

        if ($mode === BulkRenameMode::Template->value) {
            if (trim($template) === '') {
                return $this->renderBulkRenameError($fileIds, $rulesInput, 'No template is set, so there is nothing to do.', $askConnections, $mode, $nameList, $orderedIds, $keepOriginalExtension, $numberConflicts, $editsJson);
            }
        } elseif ($mode === BulkRenameMode::Rules->value) {
            $rules = RenameRules::fromArray($rulesInput);
            $regexError = $this->renameRuleEngine->validate($rules);
            if ($regexError !== null) {
                return $this->renderBulkRenameError($fileIds, $rulesInput, $regexError, $askConnections, $mode, $nameList, $orderedIds, $keepOriginalExtension, $numberConflicts, $editsJson);
            }
            if ($rules->isNoop()) {
                return $this->renderBulkRenameError($fileIds, $rulesInput, 'No rename rules are set, so there is nothing to do.', $askConnections, $mode, $nameList, $orderedIds, $keepOriginalExtension, $numberConflicts, $editsJson);
            }
        }

        if ($requestedMode === BulkRenameMode::Edit && $edits->isEmpty()) {
            return $this->renderBulkRenameError($fileIds, $rulesInput, 'No direct edits are set, so there is nothing to do.', $askConnections, $mode, $nameList, $orderedIds, $keepOriginalExtension, $numberConflicts, $editsJson);
        }

        // Build plan entries in submitted order, which numbering depends on.
        $loaded = $this->loadBulkFiles($fileIds)->log($this->resultHandler, __METHOD__);
        if ($loaded->isFailure()) {
            return Response::html(InlineStatus::error(ReaderMessage::of($loaded)));
        }
        $files = $loaded->getValue();
        $missing = count($files) - count($this->displayFiles($files));
        if ($missing > 0) {
            return $this->renderBulkRenameError($fileIds, $rulesInput, $this->unavailableSelectionMessage($missing), $askConnections, $mode, $nameList, $orderedIds, $keepOriginalExtension, $numberConflicts, $editsJson);
        }
        $entries = [];
        $lines = $mode === BulkRenameMode::List->value ? $this->nameListLines($nameList) : [];
        $lineById = [];
        foreach ($orderedIds as $index => $id) {
            $lineById[$id] = $index;
        }
        foreach ($files as $f) {
            $entry = ['media_file_id' => $f['id'], 'path' => $f['path']];
            if ($mode === BulkRenameMode::List->value) {
                $lineIndex = $lineById[$f['id']] ?? null;
                $newName = $lineIndex !== null ? trim($lines[$lineIndex] ?? '') : '';
                if ($newName === '') {
                    continue;
                }
                if (PathNormalizer::holdsASeparator($newName) || str_contains($newName, "\0")
                    || $newName === '.' || $newName === '..') {
                    return $this->renderBulkRenameError($fileIds, $rulesInput, 'Line ' . ($lineIndex + 1) . ' must contain a filename without a path.', $askConnections, $mode, $nameList, $orderedIds, $keepOriginalExtension, $numberConflicts, $editsJson);
                }
                if ($keepOriginalExtension) {
                    $newName = $this->nameWithOriginalExtension($newName, basename($f['path']));
                }
                $newName = $this->subtitleRenamePolicy->restore($newName, basename($f['path']), $preserveSubtitleTags);
                if ($newName === basename($f['path'])) {
                    continue;
                }
                $entry['new_name'] = $newName;
            }
            $entries[] = $entry;
        }
        if ($entries !== [] && $mode === BulkRenameMode::Rules->value) {
            $numbered = $this->withNumberIndexes($entries, $files, RenameRules::fromArray($rulesInput));
            if ($numbered === null) {
                return $this->renderBulkRenameError($fileIds, $rulesInput, 'The episode numbers could not be read, so the files cannot be numbered in episode order.', $askConnections, $mode, $nameList, $orderedIds, $keepOriginalExtension, $numberConflicts, $editsJson);
            }
            $entries = $numbered;
        }
        if ($entries === []) {
            $this->logger->notice('bulkRenameDialogPost no valid files to rename', LogCategory::forClass(self::class));
            $message = $mode === BulkRenameMode::List->value ? 'No selected files have a new filename.' : 'None of the selected files gets a new name.';
            return $this->renderBulkRenameError($fileIds, $rulesInput, $message, $askConnections, $mode, $nameList, $orderedIds, $keepOriginalExtension, $numberConflicts, $editsJson);
        }

        $plan = [
            'version'        => 1,
            'mode'           => $requestedMode->planMode(),
            'ask_connections_to_rescan' => $askConnections,
            'preserve_subtitle_tags' => $preserveSubtitleTags,
            'rename_sidecars' => $renameSidecars,
            'entries'        => $entries,
        ];
        if ($renameSidecars) {
            $plan['held_paths'] = $this->heldPaths($files, $entries);
        }
        if ($mode === BulkRenameMode::List->value) {
            $plan['number_conflicts'] = $numberConflicts;
        }
        if ($mode === BulkRenameMode::Template->value) {
            $plan['template'] = $template;
            $plan['rules'] = $rulesInput;
        } elseif ($mode === BulkRenameMode::Rules->value) {
            $plan['rules'] = $rulesInput;
        }
        if (isset($plan['rules'])) {
            unset($plan['rules']['preserve_subtitle_tags'], $plan['rules']['rename_sidecars'], $plan['rules'][LongNamesTaskOption::KEY]);
        }
        if ($requestedMode === BulkRenameMode::Edit) {
            $plan['edits'] = $edits->toArray();
        }

        $launch = $this->taskHandler->launch([
            'task_key'        => $this->taskRegistry->keyFor(RenameFiles::class),
            'plan'           => $plan,
            'options'        => [LongNamesTaskOption::KEY => $longNames],
            'trigger_source' => 'manual',
        ])->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($launch->isFailureOrNoOp()) {
            return $this->renderBulkRenameError($fileIds, $rulesInput, ReaderMessage::of($launch), $askConnections, $mode, $nameList, $orderedIds, $keepOriginalExtension, $numberConflicts, $editsJson);
        }

        $this->rememberLastMode($mode);
        $this->appSettingsRepository->upsertRaw('ui.bulk_rename_sidecars', $renameSidecars ? '1' : '0')
            ->log($this->resultHandler, __METHOD__);

        $renamed = match ($requestedMode) {
            BulkRenameMode::Edit => $this->optimisticEditNames($entries, $edits, $preserveSubtitleTags),
            BulkRenameMode::Template => $this->optimisticTemplateNames($entries, $template, RenameRules::fromArray($rulesInput), $preserveSubtitleTags),
            BulkRenameMode::List => $numberConflicts ? [] : $this->optimisticExplicitNames($entries),
            default => $this->optimisticRuleNames($entries, RenameRules::fromArray($rulesInput), $preserveSubtitleTags),
        };
        $renamed = $this->fittedOptimisticNames($renamed, $files, $renameSidecars, LongNamesTaskOption::parse($longNames));

        $this->logger->info('Queued renaming of ' . count($entries) . ' file(s).', LogCategory::forClass(self::class));

        return JsonResponseHeader::apply(Response::html(''), [
            'ctx:filesRenamed' => [
                'renamed' => $renamed,
                'fileIds' => array_column($entries, 'media_file_id'),
                'taskKey' => $this->taskRegistry->keyFor(RenameFiles::class),
                'jobId' => Cast::toInt(((array) $launch->getValue())['job_id'] ?? 0),
            ],
        ], $this->logger, 'HX-Trigger-After-Swap');
    }

    /**
     * POST /partials/ctx-dialog/bulk-rename/fitted-names
     *
     * The names a rename writes for the preview's new names, fitted through the
     * {@see RenamedNameFitter} the run uses, so a shortened or refused row shows before
     * Apply. `names` holds `[{id, name}]` as JSON, and each answer keeps the order asked. A
     * preview of a template sends `template`, so each name is cut by the titles of its file's
     * episodes, as the run cuts a name its template wrote.
     */
    public function bulkRenameFittedNames(Request $request): Response
    {
        $override = LongNamesTaskOption::parse($this->requestedLongNames($request));
        $renameSidecars = $request->getBoolInput('rename_sidecars', false);
        $decoded = RequestJson::decodeValue($request->getStringInput('names', ''), $jsonError);
        if (!is_array($decoded)) {
            $this->logger->notice('bulkRenameFittedNames could not read the names: ' . ($jsonError ?? 'not a list'), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'The new names could not be read.'], 400);
        }
        $titles = [];
        if ($request->getBoolInput('template', false)) {
            $ids = array_values(array_unique(array_filter(array_map(static fn(mixed $item): int => is_array($item) ? Cast::toInt($item['id'] ?? 0) : 0, $decoded), static fn(int $id): bool => $id > 0)));
            $loaded = $ids === [] ? Result::successWithArray([]) : $this->templateContextSource->load($ids, [])->log($this->resultHandler, __METHOD__);
            if ($loaded->isFailure()) {
                return Response::json(['ok' => false, 'error' => ReaderMessage::of($loaded)], 503);
            }
            foreach ($loaded->getValue() as $id => $context) {
                $titles[$id] = $context->episodeTitles;
            }
        }

        $paths = [];
        $listing = new SidecarFolderListing();
        $names = [];
        foreach ($decoded as $item) {
            $id = is_array($item) ? Cast::toInt($item['id'] ?? 0) : 0;
            $name = is_array($item) ? Cast::toString($item['name'] ?? '') : '';
            if ($id < 1 || $name === '' || PathNormalizer::holdsASeparator($name) || str_contains($name, "\0")) {
                continue;
            }
            if (!isset($paths[$id])) {
                $read = PathActionPlanBuilder::silentWhenFailed($this->mediaFileRepository->findFileById($id))->log($this->resultHandler, __METHOD__);
                if ($read->isFailure()) {
                    return Response::json(['ok' => false, 'error' => ReaderMessage::of($read)], 503);
                }
                $file = $read->getValue();
                $paths[$id] = $file !== null && $file->deletedAt === null ? $file->filePath : '';
            }
            if ($paths[$id] === '') {
                continue;
            }
            $fitted = $this->renamedNameFitter->fit($paths[$id], dirname($paths[$id]) . '/' . $name, $renameSidecars, $override, $listing, episodeTitles: $titles[$id] ?? null);
            $names[] = $fitted->isFailure()
                ? ['id' => $id, 'name' => $name, 'fitted' => '', 'refusal' => ReaderMessage::of($fitted)]
                : ['id' => $id, 'name' => $name, 'fitted' => basename($fitted->getValue()), 'refusal' => ''];
        }

        return Response::json(['ok' => true, 'data' => ['names' => $names, 'reason' => RenameTargetName::TOO_LONG_REASON]]);
    }

    /**
     * The values of the library fields `fields` names for the files `file_ids` names, which the
     * dialog's preview asks for once its template names a field the dialog did not load. A field
     * a template may not name, such as a path, is never read.
     */
    public function bulkRenameFieldValues(Request $request): Response
    {
        $ids = RequestJson::decodeValue($request->getStringInput('file_ids', ''), $idsError);
        $fields = RequestJson::decodeValue($request->getStringInput('fields', ''), $fieldsError);
        if (!is_array($ids) || !is_array($fields)) {
            $this->logger->notice('bulkRenameFieldValues could not read its request: ' . ($idsError ?? $fieldsError ?? 'not a list'), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'The fields to read could not be read.'], 400);
        }
        $ids = array_values(array_unique(array_filter(array_map(static fn(mixed $id): int => is_int($id) ? $id : 0, $ids), static fn(int $id): bool => $id > 0)));
        $keys = array_values(array_intersect(
            CatalogTemplateFieldValueSource::enabledFieldKeys(),
            array_filter($fields, is_string(...)),
        ));
        if ($ids === [] || $keys === []) {
            return Response::json(['ok' => true, 'data' => ['values' => []]]);
        }

        $loaded = $this->templateContextSource->load($ids, $keys)->log($this->resultHandler, __METHOD__);
        if ($loaded->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($loaded)], 503);
        }
        $values = [];
        foreach ($loaded->getValue() as $id => $context) {
            $all = $context->toArray()['values'];
            foreach ($keys as $key) {
                $values[(string) $id][$key] = $all[$key] ?? null;
            }
        }

        return Response::json(['ok' => true, 'data' => ['values' => $values]]);
    }

    /** The dialog's Long Name Handling choice, or File Naming Setting for a missing or unknown one. */
    private function requestedLongNames(Request $request): string
    {
        $choice = $request->getStringInput(LongNamesTaskOption::KEY, LongNamesTaskOption::APP_SETTING);

        $mode = LongNamesTaskOption::parse($choice);

        return $mode === null ? LongNamesTaskOption::APP_SETTING : $mode->value;
    }

    /**
     * The optimistic names as the run writes them, fitted under the dialog's Long Name Handling
     * choice. A name the choice refuses is left out, because the run skips that file.
     *
     * @param list<array{fileId: int, newFilename: string, episodeTitles?: EpisodeTitles|null}> $renamed
     * @param list<array{id: int, path: string, filename: string, dir: string, modified: int, valid: bool}> $files
     * @return list<array{fileId: int, newFilename: string}>
     */
    private function fittedOptimisticNames(array $renamed, array $files, bool $renameSidecars, ?LongNameMode $override): array
    {
        $paths = array_column($files, 'path', 'id');
        $listing = new SidecarFolderListing();
        $fitted = [];
        foreach ($renamed as $item) {
            $path = $paths[$item['fileId']] ?? '';
            if ($path === '') {
                continue;
            }
            $fit = $this->renamedNameFitter->fit($path, dirname($path) . '/' . $item['newFilename'], $renameSidecars, $override, $listing, episodeTitles: $item['episodeTitles'] ?? null);
            if ($fit->isSuccess()) {
                $fitted[] = ['fileId' => $item['fileId'], 'newFilename' => basename($fit->getValue())];
            }
        }

        return $fitted;
    }

    /**
     * @param list<array{id: int, filename: string, dir: string, modified: int}> $files
     * @param array<string, mixed> $rulesInput
     * @param array<int>|null $selectedFileIds
     */
    private function renderBulkRenameDialog(
        array $files,
        array $rulesInput,
        string $errorMessage,
        ?bool $askChecked = null,
        ?string $mode = null,
        string $nameList = '',
        ?array $selectedFileIds = null,
        bool $keepOriginalExtension = true,
        bool $numberConflicts = false,
        string $edits = '',
    ): Response {
        $csrfToken = $this->csrfService->ensureSessionToken();

        // Rename presets (ui_presets type='rename') for the dialog's preset bar. A load
        // failure is not fatal, because the dialog works without saved presets.
        $presetsResult = $this->uiPresetRepository->getRenamePresets()->log($this->resultHandler, __METHOD__);
        $renamePresets = [];
        if ($presetsResult->isSuccess()) {
            /** @var array{presets?: mixed} $state */
            $state = $presetsResult->getValue();
            $renamePresets = (array) ($state['presets'] ?? []);
        }

        $html = $this->viewRenderer->render('partials/ctx-dialog-bulk-rename.php', [
            'files'         => $files,
            'rules'         => $rulesInput,
            'errorMessage'  => $errorMessage,
            'csrfToken'     => $csrfToken,
            'renamePresets' => $renamePresets,
            'lastMode'      => $mode ?? $this->lastRenameMode(),
            'nameList'      => $nameList,
            'keepOriginalExtension' => $keepOriginalExtension,
            'numberConflicts' => $numberConflicts,
            'edits'         => $edits,
            'selectedFileIds' => $selectedFileIds,
            'episodes'      => $this->dialogEpisodeNumbers($files),
            'templateContexts' => $this->templateContextsFor($files),
            'loadedFields'  => TemplateContextLoader::SUPPORTED_FIELDS,
            'fieldGroups'   => $this->filenameFieldGroups(),
            'tokenScopes'   => FilenameTemplateTokenTable::builderScopes(),
            'subtitleNaming' => $this->subtitleRenamePolicy->previewVocabulary(),
            'caseVocabulary' => RenameRuleEngine::caseVocabulary(),
            'renameSidecars' => $this->config->settingBool('ui.bulk_rename_sidecars'),
            ...$this->dialogSidecars($files),
            ...$this->notificationToggleData($files, $askChecked),
        ]);
        return Response::html($html);
    }

    /**
     * @param list<array{id: int, filename: string, dir: string, modified: int}> $files
     * @return array<string, mixed>
     */
    private function notificationToggleData(
        array $files,
        ?bool $askChecked = null,
    ): array {
        $paths = array_map(
            static fn(array $file): string => PathNormalizer::join($file['dir'], $file['filename']),
            $files,
        );
        $askConnectionsData = $this->askConnectionsOptions->resolve($paths);

        return [
            'askConnectionsData' => $askConnectionsData,
            'askConnectionsDefaultChecked' => $askConnectionsData['enabled'] && ($askChecked ?? true),
            'askConnectionsContext' => 'rename',
        ];
    }

    /**
     * Re-render the bulk-rename dialog with an inline error, reloading the file
     * list from the given IDs and preserving the submitted rule values and edits.
     *
     * @param array<int> $fileIds
     * @param array<string, mixed> $rulesInput
     * @param list<int> $orderedIds
     */
    private function renderBulkRenameError(
        array $fileIds,
        array $rulesInput,
        string $errorMessage,
        bool $askChecked,
        string $mode = 'current_name',
        string $nameList = '',
        array $orderedIds = [],
        bool $keepOriginalExtension = false,
        bool $numberConflicts = false,
        string $edits = '',
    ): Response {
        $displayIds = $mode === BulkRenameMode::List->value && $orderedIds !== [] ? $orderedIds : $fileIds;
        $loaded = $this->loadBulkFiles($displayIds)->log($this->resultHandler, __METHOD__);
        if ($loaded->isFailure()) {
            return Response::html(InlineStatus::error(ReaderMessage::of($loaded)));
        }
        $files = $this->displayFiles($loaded->getValue());
        $selectedIds = $mode === BulkRenameMode::List->value ? $fileIds : null;
        return $this->renderBulkRenameDialog($files, $rulesInput, $errorMessage, $askChecked, $mode, $nameList, $selectedIds, $keepOriginalExtension, $numberConflicts, $edits);
    }

    /**
     * Load every selected file in request order, flagging validity so callers
     * can enforce all-or-nothing.
     *
     * A read that fails is {@see PathActionPlanBuilder::DATABASE_SILENT} for the whole
     * selection, because a file the database did not answer about is not a file the library
     * lost, and a selection with one unread file has nothing to rename.
     *
     * @param int[] $fileIds
     * @return Result<list<array{id: int, path: string, filename: string, dir: string, modified: int, valid: bool}>>
     */
    private function loadBulkFiles(array $fileIds): Result
    {
        $out = [];
        foreach ($fileIds as $id) {
            $read = $this->mediaFileRepository->findFileById($id);
            if ($read->isFailure()) {
                return PathActionPlanBuilder::silentWhenFailed($read);
            }
            $file = $read->getValue();
            $path = $file !== null ? $file->filePath : '';
            // One probe per selected file, through the guard, because a selection that
            // spans a share which is down otherwise costs one network timeout per id. A
            // skipped probe answers null, and the file counts as valid, which is what the
            // database already said about it.
            $onDisk = $path === '' ? false : $this->rootGuard->fileExists($path) ?? true;
            $valid = $file !== null && $file->deletedAt === null && $path !== '' && $onDisk;
            $out[] = [
                'id'       => $id,
                'path'     => $path,
                'filename' => $path !== '' ? basename($path) : '',
                'dir'      => $path !== '' ? dirname($path) : '',
                'modified' => $file !== null ? $file->fileMtime : 0,
                'valid'    => $valid,
            ];
        }
        return Result::successWithArray($out);
    }

    /**
     * Project loaded files down to the fields the view needs, dropping invalid ones.
     *
     * @param list<array{id: int, path: string, filename: string, dir: string, modified: int, valid: bool}> $files
     * @return list<array{id: int, filename: string, dir: string, modified: int}>
     */
    private function displayFiles(array $files): array
    {
        $out = [];
        foreach ($files as $f) {
            if (!$f['valid']) {
                continue;
            }
            $out[] = ['id' => $f['id'], 'filename' => $f['filename'], 'dir' => $f['dir'], 'modified' => $f['modified']];
        }
        return $out;
    }

    /** @return list<string> */
    private function nameListLines(string $value): array
    {
        if ($value === '') {
            return [];
        }
        $lines = preg_split('/\r\n|\n|\r/', $value);
        if ($lines === false) {
            return [];
        }
        if (end($lines) === '') {
            array_pop($lines);
        }
        return $lines;
    }

    private function nameWithOriginalExtension(string $name, string $original): string
    {
        $newDot = strrpos($name, '.');
        $oldDot = strrpos($original, '.');
        $stem = $newDot !== false && $newDot > 0 ? substr($name, 0, $newDot) : $name;
        $extension = $oldDot !== false && $oldDot > 0 ? substr($original, $oldDot) : '';
        return $stem . $extension;
    }

    /**
     * Resolve the file IDs for the bulk-rename dialog from the request: an explicit
     * `file_ids[]` list when present, otherwise every live media file under a
     * `folder_path` (the folder itself and all subfolders, so tree view works).
     *
     * @return Result<list<int>>
     */
    private function resolveRequestedFileIds(Request $request): Result
    {
        $folderPath = trim($request->getStringQuery('folder_path', ''));
        if ($folderPath !== '') {
            return $this->fileIdsUnderFolder($folderPath);
        }
        return Result::successWithArray(Cast::toPositiveIntList((array) $request->getQueryParam('file_ids', [])));
    }

    /**
     * The media-file IDs of every live (non-deleted) file inside $folderPath at any
     * depth. It uses the recursive predicate of
     * {@see \App\Library\Files\MediaFileScopeRepository::findLiveFileIdsByFolderPath()}, which the
     * Edit dialogs reach through {@see \App\Web\Services\MixedEditSelectionResolver}, so a
     * tree-view folder fans out to its whole subtree. A failed read is
     * {@see PathActionPlanBuilder::DATABASE_SILENT}, because a folder it did not reach is not empty.
     *
     * @return Result<list<int>>
     */
    private function fileIdsUnderFolder(string $folderPath): Result
    {
        return PathActionPlanBuilder::silentWhenFailed($this->mediaFileScopeRepository->findLiveFileIdsByFolderPath($folderPath));
    }

    /** Names the unavailable selection that stops a batch rename. */
    private function unavailableSelectionMessage(int $count): string
    {
        return CountFormatter::withNoun($count, 'selected file is', 'selected files are') . ' unavailable, so refresh the selection before renaming.';
    }

    /**
     * Collect the bulk-rename rule fields from the request into an array keyed
     * for both {@see RenameRules::fromArray()} and view repopulation.
     *
     * @return array<string, mixed>
     */
    private function collectRuleInput(Request $request): array
    {
        $templateThen = $this->requestedRenameMode($request) === BulkRenameMode::Template;

        return [
            'find'                    => $templateThen ? '' : $request->getStringInput('find', ''),
            'replace_with'            => $templateThen ? '' : $request->getStringInput('replace_with', ''),
            'case_sensitive'          => $templateThen ? false : $request->getBoolInput('case_sensitive', false),
            'match_mode'              => $templateThen ? 'literal' : $request->getStringInput('match_mode', 'literal'),
            'occurrence'              => $templateThen ? 'all' : $request->getStringInput('occurrence', 'all'),
            'remove_position'         => $templateThen ? 0 : $request->getIntInput('remove_position', 0),
            'remove_count'            => $templateThen ? 0 : $request->getIntInput('remove_count', 0),
            'remove_from'             => $templateThen ? 'start' : $request->getStringInput('remove_from', 'start'),
            'prefix'                  => $templateThen ? '' : $request->getStringInput('prefix', ''),
            'suffix'                  => $templateThen ? '' : $request->getStringInput('suffix', ''),
            'insert_text'             => $templateThen ? '' : $request->getStringInput('insert_text', ''),
            'insert_pos'              => $templateThen ? 0 : $request->getIntInput('insert_pos', 0),
            'insert_from'             => $templateThen ? 'start' : $request->getStringInput('insert_from', 'start'),
            'cleanup_problematic_chars' => $request->getBoolInput(
                $templateThen ? 'then_cleanup_problematic_chars' : 'cleanup_problematic_chars',
                false,
            ),
            'cleanup_problematic_replacement' => $request->getStringInput('cleanup_problematic_replacement', '-'),
            'cleanup_empty_brackets'  => $templateThen ? false : $request->getBoolInput('cleanup_empty_brackets', false),
            'cleanup_collapse_spaces' => $request->getBoolInput(
                $templateThen ? 'then_cleanup_collapse_spaces' : 'cleanup_collapse_spaces',
                false,
            ),
            'cleanup_trim'            => $templateThen ? false : $request->getBoolInput('cleanup_trim', false),
            'normalize_diacritics'    => $request->getBoolInput(
                $templateThen ? 'then_normalize_diacritics' : 'normalize_diacritics',
                false,
            ),
            'replace_symbols'         => $templateThen ? false : $request->getBoolInput('replace_symbols', false),
            'symbol_replacement'      => $request->getStringInput('symbol_replacement', '-'),
            'case_transform'          => $templateThen ? 'keep' : $request->getStringInput('case_transform', 'keep'),
            'number_enabled'          => $templateThen ? false : $request->getBoolInput('number_enabled', false),
            'number_start'            => $request->getIntInput('number_start', 1),
            'number_increment'        => $request->getIntInput('number_increment', 1),
            'number_padding'          => $request->getIntInput('number_padding', 1),
            'number_separator'        => $request->getStringInput('number_separator', ''),
            'number_placement'        => $request->getStringInput('number_placement', 'suffix'),
            'number_pos'              => $request->getIntInput('number_pos', 0),
            'number_pos_from'         => $request->getStringInput('number_pos_from', 'start'),
            'number_restart_per_folder' => $templateThen ? false : $request->getBoolInput('number_restart_per_folder', false),
            'number_order'            => $templateThen ? 'selection' : $request->getStringInput('number_order', 'selection'),
            'pad_numbers'             => $templateThen ? false : $request->getBoolInput('pad_numbers', false),
            'pad_numbers_width'       => $request->getIntInput('pad_numbers_width', 2),
            'include_extension'       => $request->getBoolInput(
                $templateThen ? 'then_include_extension' : 'include_extension',
                false,
            ),
            'ext_transform'           => $templateThen ? 'keep' : $request->getStringInput('ext_transform', 'keep'),
            'ext_replace'             => $templateThen ? '' : $request->getStringInput('ext_replace', ''),
        ];
    }

    private function requestedRenameMode(Request $request): ?BulkRenameMode
    {
        return BulkRenameMode::tryFrom(trim($request->getStringInput('mode', BulkRenameMode::Rules->value)));
    }

    private function lastRenameMode(): string
    {
        return (BulkRenameMode::tryFrom(trim($this->config->settingString('ui.bulk_rename_last_mode'))) ?? BulkRenameMode::Rules)->value;
    }

    private function rememberLastMode(string $mode): void
    {
        $this->appSettingsRepository->upsertRaw(
            'ui.bulk_rename_last_mode',
            $mode,
        )->log($this->resultHandler, __METHOD__);
    }

    /**
     * The season and episode of each dialog file that has them, which the preview's Episode
     * order reads. A failed read is logged and leaves every file without an episode.
     *
     * @param list<array{id: int, filename: string, dir: string, modified: int}> $files
     * @return array<int, array{season: int, episode: int}>
     */
    private function dialogEpisodeNumbers(array $files): array
    {
        $ids = array_map(static fn(array $file): int => $file['id'], $files);
        $loaded = $this->mediaFileRepository->findPrimaryEpisodeNumbersByIds($ids)->log($this->resultHandler, __METHOD__);
        if ($loaded->isFailure()) {
            return [];
        }
        return $loaded->getValue();
    }

    /**
     * The checked files no plan entry names, which keep their names when a video's sidecars
     * follow it. A List mode row whose line is empty or unchanged is one.
     *
     * @param list<array{id: int, path: string, filename: string, dir: string, modified: int, valid: bool}> $files
     * @param list<array<string, mixed>> $entries
     * @return list<string>
     */
    private function heldPaths(array $files, array $entries): array
    {
        $planned = array_fill_keys(array_map(static fn(array $entry): int => Cast::toInt($entry['media_file_id'] ?? 0), $entries), true);
        $held = [];
        foreach ($files as $file) {
            if (!isset($planned[$file['id']])) {
                $held[] = $file['path'];
            }
        }

        return $held;
    }

    /**
     * Each video row's sidecars, read from its folder now, and the names in each folder that
     * holds them, which the preview's conflict check reads. A folder that cannot be listed
     * gives its videos no sidecars, and so does one whose share gives no answer, asked first
     * from a child.
     *
     * @param list<array{id: int, filename: string, dir: string, modified: int}> $files
     * @return array{sidecars: array<int, list<string>>, folderNames: array<string, list<string>>}
     */
    private function dialogSidecars(array $files): array
    {
        $listed = [];
        $sidecars = [];
        $folderNames = [];
        foreach ($files as $file) {
            if (!SidecarFiles::isVideo($file['filename'])) {
                continue;
            }
            if (!array_key_exists($file['dir'], $listed)) {
                $names = $this->rootGuard->directoryExists($file['dir']) === true
                    ? $this->sidecarFiles->folderNames($file['dir'])->log($this->resultHandler, __METHOD__)
                    : null;
                $listed[$file['dir']] = $names !== null && $names->isSuccess() ? $names->getValue() : [];
            }
            $names = SidecarFiles::sidecarNames($file['filename'], $listed[$file['dir']]);
            if ($names !== []) {
                $sidecars[$file['id']] = $names;
                $folderNames[$file['dir']] = $listed[$file['dir']];
            }
        }

        return ['sidecars' => $sidecars, 'folderNames' => $folderNames];
    }

    /**
     * Puts each rules mode entry's number index into its plan entry, from the order and the
     * folder restart the rules choose, as the preview's numberIndexes() computes it.
     *
     * Null means the Episode Order could not read the episode numbers.
     *
     * @param list<array{media_file_id: int, path: string}> $entries
     * @param list<array{id: int, path: string, filename: string, dir: string, modified: int, valid: bool}> $files
     * @return list<array{media_file_id: int, path: string, number_index: int}>|null
     */
    private function withNumberIndexes(array $entries, array $files, RenameRules $rules): ?array
    {
        $modified = array_column($files, 'modified', 'id');
        $ids = array_map(static fn(array $entry): int => $entry['media_file_id'], $entries);
        $episodes = [];
        if ($rules->numberEnabled && $rules->numberOrder === 'season_episode') {
            $loaded = $this->mediaFileRepository->findPrimaryEpisodeNumbersByIds($ids)->log($this->resultHandler, __METHOD__);
            if ($loaded->isFailure()) {
                return null;
            }
            $episodes = $loaded->getValue();
        }
        $numbering = array_map(static fn(array $entry): RenameNumberingFile => new RenameNumberingFile(
            basename($entry['path']),
            dirname($entry['path']),
            $modified[$entry['media_file_id']] ?? 0,
            $episodes[$entry['media_file_id']]['season'] ?? null,
            $episodes[$entry['media_file_id']]['episode'] ?? null,
        ), $entries);
        $indexes = $this->renameRuleEngine->numberIndexes($numbering, $rules);
        $numbered = [];
        foreach ($entries as $i => $entry) {
            $numbered[] = $entry + ['number_index' => $indexes[$i]];
        }
        return $numbered;
    }

    /**
     * The contexts the dialog's preview renders, with every library field for the first file,
     * whose values the token builder shows, and the core values alone for the others, because
     * every field of 1,000 files takes seconds to read. The script asks
     * {@see bulkRenameFieldValues()} for a field once the template names it.
     *
     * A file whose title's only match is a search match nobody confirmed carries `held`, the
     * sentence the preview shows in place of a new name, because the template mode names no file
     * from that guess and the run skips it. See {@see \App\MetadataProvider\Support\SearchMatchHold}.
     *
     * @param list<array{id: int, filename: string, dir: string, modified: int}> $files
     * @return array<string, array{scope: string|null, values: array<string, bool|float|int|string|null>, held?: string}>
     */
    private function templateContextsFor(array $files): array
    {
        if ($files === []) {
            return [];
        }
        $ids = array_map(static fn(array $file): int => $file['id'], $files);
        $loaded = $this->templateContextSource->load($ids, [])->log($this->resultHandler, __METHOD__);
        if ($loaded->isFailure()) {
            return [];
        }
        $first = $this->templateContextSource->load([$ids[0]])->log($this->resultHandler, __METHOD__);
        $contexts = $loaded->getValue();
        if ($first->isSuccess()) {
            $contexts = array_replace($contexts, $first->getValue());
        }
        $out = [];
        foreach ($contexts as $id => $context) {
            if (!$context instanceof TemplateContext) {
                continue;
            }
            $out[(string) $id] = $context->toArray();
        }
        $held = $this->searchMatchHolds->heldFiles($ids)->log($this->resultHandler, __METHOD__);
        foreach ($held->isSuccess() ? $held->getValue() : [] as $id => $names) {
            if (isset($out[(string) $id])) {
                $out[(string) $id]['held'] = SearchMatchHolds::reasonText($names);
            }
        }

        /** @var array<string, array{scope: string|null, values: array<string, bool|float|int|string|null>, held?: string}> $out */
        return $out;
    }

    /**
     * Catalog groups for the `{group.field}` token list, from the catalog the column builder
     * reads, so each group carries the same availability and the list draws the same sources.
     *
     * @return list<array<string, mixed>>
     */
    private function filenameFieldGroups(): array
    {
        $groups = [];
        foreach ($this->vocabulary->columnGroups() as $group) {
            $rawOptions = $group['options'] ?? [];
            if (!is_array($rawOptions)) {
                continue;
            }
            $options = [];
            foreach ($rawOptions as $option) {
                if (!is_array($option)) {
                    continue;
                }
                $columnKey = Cast::toString($option['column_key'] ?? '');
                if ($columnKey === '') {
                    continue;
                }
                $blocked = FilenameTemplateTokenTable::isBlockedField($columnKey);
                $options[] = [
                    'value'      => Cast::toString($option['key'] ?? ''),
                    'label'      => Cast::toString($option['label'] ?? ''),
                    'column_key' => $columnKey,
                    'disabled'   => $blocked,
                    'disabled_reason' => $blocked
                        ? FilenameTemplateTokenTable::blockedSkipReason($columnKey)
                        : '',
                ];
            }
            if ($options === []) {
                continue;
            }
            $groups[] = [
                'key'     => Cast::toString($group['key'] ?? ''),
                'label'   => Cast::toString($group['label'] ?? ''),
                'options' => $options,
            ] + array_intersect_key($group, self::SOURCE_AVAILABILITY);
        }

        return $groups;
    }

    /**
     * @param list<array{media_file_id: int, path: string, number_index?: int}> $entries
     * @return list<array{fileId: int, newFilename: string}>
     */
    private function optimisticRuleNames(array $entries, RenameRules $rules, bool $preserveSubtitleTags): array
    {
        $filenames = array_map(static fn(array $e): string => basename($e['path']), $entries);
        $renamed = [];
        foreach ($entries as $i => $entry) {
            $newName = $this->subtitleRenamePolicy->computeName($filenames[$i], $rules, $entry['number_index'] ?? $i, $preserveSubtitleTags);
            if (self::isOptimisticRename($newName, $filenames[$i])) {
                $renamed[] = ['fileId' => $entry['media_file_id'], 'newFilename' => $newName];
            }
        }

        return $renamed;
    }

    /**
     * @param list<array{media_file_id: int, path: string, new_name?: string}> $entries
     * @return list<array{fileId: int, newFilename: string}>
     */
    private function optimisticExplicitNames(array $entries): array
    {
        $renamed = [];
        foreach ($entries as $entry) {
            $newName = $entry['new_name'] ?? '';
            if (self::isOptimisticRename($newName, basename($entry['path']))) {
                $renamed[] = ['fileId' => $entry['media_file_id'], 'newFilename' => $newName];
            }
        }
        return $renamed;
    }

    /**
     * @param list<array{media_file_id: int, path: string}> $entries
     * @return list<array{fileId: int, newFilename: string, episodeTitles: EpisodeTitles|null}>
     */
    private function optimisticTemplateNames(array $entries, string $template, RenameRules $rules, bool $preserveSubtitleTags): array
    {
        $ids = array_map(static fn(array $e): int => $e['media_file_id'], $entries);
        $loaded = $this->templateContextSource->load($ids, FilenameTemplate::parse($template)->fieldKeys())->log($this->resultHandler, __METHOD__);
        if ($loaded->isFailure()) {
            return [];
        }
        /** @var array<int, TemplateContext> $contexts */
        $contexts = $loaded->getValue();
        $heldFiles = $this->searchMatchHolds->heldFiles($ids)->log($this->resultHandler, __METHOD__);
        $held = $heldFiles->isSuccess() ? $heldFiles->getValue() : array_fill_keys($ids, ['']);
        $renamed = [];
        foreach ($entries as $index => $entry) {
            // The loader returns only the ids it found. An id it did not find would
            // render every token empty, so the row is skipped rather than renamed.
            $context = $contexts[$entry['media_file_id']] ?? null;
            if ($context === null || isset($held[$entry['media_file_id']])) {
                continue;
            }
            $render = FilenameTemplateEngine::render($template, $context);
            if ($render->isSkip()) {
                continue;
            }
            $filename = basename($entry['path']);
            $dot = strrpos($filename, '.');
            $extension = ($dot !== false && $dot > 0) ? substr($filename, $dot) : '';
            $newName = $this->subtitleRenamePolicy->restore(($render->stem ?? '') . $extension, $filename, $preserveSubtitleTags);
            if (!$rules->isNoop()) {
                $newName = $this->subtitleRenamePolicy->computeName($newName, $rules, $index, $preserveSubtitleTags);
            }
            if (self::isOptimisticRename($newName, $filename)) {
                $renamed[] = ['fileId' => $entry['media_file_id'], 'newFilename' => $newName, 'episodeTitles' => $context->episodeTitles];
            }
        }

        return $renamed;
    }

    /**
     * The Edit mode names, excluding files whose edits leave no usable name.
     *
     * @param list<array{media_file_id: int, path: string}> $entries
     * @return list<array{fileId: int, newFilename: string}>
     */
    private function optimisticEditNames(array $entries, RenameEditList $edits, bool $preserveSubtitleTags): array
    {
        $renamed = [];
        foreach ($entries as $entry) {
            $current = basename($entry['path']);
            $name = $this->editedName($current, $edits, $preserveSubtitleTags);
            if (self::isOptimisticRename($name, $current)) {
                $renamed[] = ['fileId' => $entry['media_file_id'], 'newFilename' => $name];
            }
        }
        return $renamed;
    }

    /** Whether the worker renames the file to this name rather than skipping it or leaving it. */
    private static function isOptimisticRename(string $newName, string $currentName): bool
    {
        return $newName !== '' && $newName !== $currentName
            && !PathNormalizer::holdsASeparator($newName)
            && !RenameTargetName::leavesNoName($newName, $currentName);
    }

    /** The name after the direct edits, or an empty string when they leave no name. */
    private function editedName(string $name, RenameEditList $edits, bool $preserveSubtitleTags): string
    {
        $edited = $this->renameEditEngine->apply($name, $edits, $preserveSubtitleTags);

        return $edited['empty'] ? '' : $edited['name'];
    }
}
