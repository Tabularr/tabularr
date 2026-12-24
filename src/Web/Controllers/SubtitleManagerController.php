<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Http\RequestJson;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentCheck;
use App\MediaProcessing\Subtitles\Facts\SubtitleFixChecks;
use App\MediaProcessing\Subtitles\Fixing\FixPreview;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameChange;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\MediaServer\Notify\AskConnectionsOptionsResolver;
use App\Tasks\Execution\EditorAdjustment;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\SubtitleApply\SubtitleApplyRequest;
use App\Tasks\SubtitleApply\SubtitleApplyRouter;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;
use App\Tasks\User\Subtitles\SubtitleSyncTaskOption;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\EditFileLimit;
use App\Web\Services\MixedEditSelectionResolver;
use App\Web\Services\NewSubtitleStrip;
use App\Web\Services\StagedOutputNote;
use App\Web\Services\SubtitleManager\SubtitleAction;
use App\Web\Services\SubtitleManager\SubtitleCleanStep;
use App\Web\Services\SubtitleManager\SubtitleConvertStep;
use App\Web\Services\SubtitleManager\SubtitleCoverStep;
use App\Web\Services\SubtitleManager\SubtitleEditFit;
use App\Web\Services\SubtitleManager\SubtitleEditStep;
use App\Web\Services\SubtitleManager\SubtitleFileActionStep;
use App\Web\Services\SubtitleManager\SubtitleFixStep;
use App\Web\Services\SubtitleManager\SubtitleLabelCues;
use App\Web\Services\SubtitleManager\SubtitleManagerScope;
use App\Web\Services\SubtitleManager\SubtitleSpeechSyncStep;
use App\Web\Services\SubtitleManager\SubtitleSpellingStep;
use App\Web\Services\SubtitleManager\SubtitleStepPresenter;
use App\Web\Services\SubtitleManager\SubtitleSyncStep;
use App\Web\Services\SubtitleManager\SubtitleTreeService;
use App\Web\Services\SubtitleManager\SubtitleUploadStepPresenter;
use App\Web\Services\SubtitleManager\SubtitleViewState;
use App\Web\Templating\ViewRenderer;

/**
 * HTTP adapter for Edit Subtitles: the modal, its tree, one file's rows with their text
 * read, what the modal remembers between openings, and step 2 of an action.
 *
 * The modal opens on files, one title folder, or a mixed file and folder selection.
 * A mixed selection resolves to file ids before the modal carries its scope into later requests.
 */
final class SubtitleManagerController
{
    public function __construct(
        private readonly SubtitleTreeService $treeService,
        private readonly SubtitleViewState $viewState,
        private readonly SubtitleInventoryService $inventory,
        private readonly SubtitleApplyRouter $router,
        private readonly SubtitleStepPresenter $stepPresenter,
        private readonly SubtitleCleanStep $cleanStep,
        private readonly SubtitleFixStep $fixStep,
        private readonly SubtitleEditStep $editStep,
        private readonly SubtitleSyncStep $syncStep,
        private readonly SubtitleSpeechSyncStep $speechStep,
        private readonly SubtitleConvertStep $convertStep,
        private readonly SubtitleCoverStep $coverStep,
        private readonly SubtitleFileActionStep $fileActionStep,
        private readonly SubtitleUploadStepPresenter $uploadStepPresenter,
        private readonly AskConnectionsOptionsResolver $askConnectionsOptions,
        private readonly Config $config,
        private readonly ViewRenderer $viewRenderer,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly MixedEditSelectionResolver $mixedEditSelectionResolver,
        private readonly StagedOutputNote $stagedOutputNote,
        private readonly NewSubtitleStrip $newSubtitleStrip,
        private readonly SubtitleLabelCues $labelCues,
        private readonly EditorAdjustment $editorAdjustment,
        private readonly SubtitleEditFit $editFit,
        private readonly SubtitleSpellingStep $spellingStep,
    ) {}

    /** GET /partials/subtitles */
    public function dialog(Request $request): Response
    {
        $scope = SubtitleManagerScope::fromRequest($request);
        // Opened from a staged output, the dialog opens on its original, on the step of the task
        // that staged it, with that run's options, and the run Apply starts replaces the output.
        $staged = null;
        $stagedId = $request->getIntQuery('staged_id');
        $stagedTrack = $request->getIntQueryOrNull('track');
        if ($stagedId > 0) {
            // A new subtitle file's own Edit Cues button names the file, which opens alone, and a
            // track a run wrote into the copy that waits names the track, which opens at the Edit
            // step on itself, where Apply writes into the copy.
            $opening = $stagedTrack !== null
                ? $this->editorAdjustment->forStagedTrack($stagedId, $stagedTrack)->log($this->resultHandler, __METHOD__)
                : $this->editorAdjustment->forStaged($stagedId, $request->getIntQueryOrNull('file'))->log($this->resultHandler, __METHOD__);
            if ($opening->isFailure()) {
                return $this->dialogError(ReaderMessage::of($opening));
            }
            $staged = $opening->getValue();
            $scope = SubtitleManagerScope::opening($staged['video_ids'], $staged['folder'], $staged['opened_ids'], $staged['opened_keys']);
        }
        if ($staged === null && $request->getQueryParam('folder_paths', []) !== []) {
            $resolved = $this->mixedEditSelectionResolver->resolve($request, 'Edit Subtitles', EditFileLimit::videoFiles(SettingsRegistry::SUBTITLE_MANAGER_MAX_VIDEOS), true)
                ->log($this->resultHandler, __METHOD__);
            if ($resolved->isFailure()) {
                return $this->dialogError(ReaderMessage::of($resolved));
            }
            $scope = SubtitleManagerScope::ofFiles(...$resolved->getValue())->openedOn($scope->fileIds);
        } elseif (!$scope->isFolder() && count($scope->fileIds) > SettingsRegistry::SUBTITLE_MANAGER_MAX_VIDEOS) {
            // The tree lists the first videos of the selection, which the scope's first ids need
            // not hold when the selection holds more files than the tree lists, as a selection of
            // the whole Media table, which starts with music, does.
            $videos = $this->treeService->firstVideos((array) $request->getQueryParam('file_ids', []))->log($this->resultHandler, __METHOD__);
            if ($videos->isFailure()) {
                return $this->dialogError(ReaderMessage::of($videos));
            }
            if ($videos->getValue() !== []) {
                $scope = $scope->withFiles($videos->getValue());
            }
        }
        $asked = self::newSubtitleIds($request);
        if ($asked !== []) {
            $scope = $scope->keepingOrder();
        }
        if ($scope->isEmpty()) {
            $this->logger->notice(NameMark::fromStars('*Edit Subtitles* opened with no files and no folder.'), LogChannel::SUBTITLE_MANAGER);

            return $this->dialogError('No files selected.');
        }

        $tree = $this->treeService->tree($scope)->log($this->resultHandler, __METHOD__);
        if ($tree->isFailure()) {
            return $this->dialogError(ReaderMessage::of($tree));
        }

        // A dialog opened from a New Subtitles row carries the row, whose strip says why the
        // subtitle asks for a look and offers Checked there. The dialog selects every subtitle
        // Review named and no other, so a step acts on all of them at once, and previews the
        // first subtitle of the walk through the subtitles that wait, from that row or from the
        // first row of a selection in the tree's order, which Checked moves on from.
        $walk = $asked === [] ? null : $this->newSubtitleStrip->walk($tree->getValue(), $asked);
        $selected = $walk?->selectedSources($asked) ?? [];
        $shown = $selected !== [] ? $tree->getValue()->withOpenedIds($selected) : $tree->getValue();
        $newSubtitle = $walk !== null && $walk->start() > 0 ? $walk->start() : ($asked[0] ?? 0);
        $speed = SubtitleSpeed::tryFrom($request->getStringQuery('speed'));
        // A click on an alert of New Subtitles names the step that fixes what the alert found,
        // which the dialog opens on once the tree has checked the subtitle.
        $asksFor = SubtitleAction::tryFrom($request->getStringQuery('step'));
        $step = $staged === null ? $asksFor : SubtitleAction::tryFrom($staged['step']);
        // Check Spelling of a waiting output opens the cues Edit Cues opens, on the step beside it.
        if ($step === SubtitleAction::Edit && $asksFor === SubtitleAction::Spelling) {
            $step = $asksFor;
        }
        // Text errors opens Fix with only the options that repair a text error, Long lines with
        // Wrap Long Lines alone, and every other way into Fix keeps its preset.
        $stepOptions = $step === SubtitleAction::Fix ? SubtitleFixChecks::fixOptionsFor(SubtitleContentCheck::tryFrom($request->getStringQuery('check'))) : [];
        // A detected language opens Label with the row's language set, and May be forced with its
        // role set to Forced, which nothing writes until Apply.
        $labelValues = $step === SubtitleAction::Label ? self::labelValues($request) : [];
        // A timing comparison names the offset that lines the subtitle up, which Basic Sync opens
        // with. An offset Basic Sync would refuse opens Basic Sync without one.
        $offset = $request->getIntQueryOrNull('offset');
        if ($offset !== null && abs($offset) > SubtitleSyncChange::MAX_OFFSET_MS) {
            $offset = null;
        }

        return Response::html($this->viewRenderer->render('partials/subtitle-manager.php', [
            'scopeQuery' => $scope->queryString(),
            'singleVideo' => count($shown->videos) === 1,
            'tree' => $shown,
            'viewState' => $this->viewState->read(),
            'newSubtitleStrip' => $newSubtitle > 0 ? $this->newSubtitleStrip->fields($newSubtitle, walk: $walk->ids ?? [], missing: count($walk->missing ?? [])) : null,
            'newSubtitleWalk' => $walk?->forDialog(),
            'openSpeed' => $speed === null ? ($offset === null ? '' : SubtitleSpeed::None->value) : $speed->value,
            'openOffset' => $offset,
            'openStep' => $step === null || !$step->hasStep() ? '' : $step->value,
            'openOptions' => $staged === null ? $stepOptions : $staged['options'],
            'replacesStaged' => $staged === null || ($staged['replaces'] ?? true) === false ? 0 : $staged['staged_id'],
            'openLabelValues' => $labelValues,
            'conversionsWait' => $this->stagedOutputNote->isOn(),
        ]));
    }

    /**
     * The values Label's row of the subtitle opens with, which an alert of New Subtitles names: a
     * two-letter language code, and the Forced role. Any other value is left out.
     *
     * @return array<string, string>
     */
    private static function labelValues(Request $request): array
    {
        $values = [];
        $language = $request->getStringQuery('label_language');
        if (preg_match('/^[a-z]{2}$/', $language) === 1) {
            $values['language'] = $language;
        }
        if ($request->getStringQuery('label_role') === 'forced') {
            $values['role'] = 'forced';
        }

        return $values;
    }

    /**
     * GET /partials/subtitles/tree, which refreshes the tree region and the header's count.
     *
     * `unsaved_keys` names the subtitles whose edits the page still holds, and the answer says which
     * key each of them has now, because a run that wrote their video again gave it a new ID.
     */
    public function tree(Request $request): Response
    {
        $scope = SubtitleManagerScope::fromRequest($request);
        $tree = $this->treeService->tree($scope)->log($this->resultHandler, __METHOD__);
        if ($tree->isFailure()) {
            return Response::html(self::noteHtml(ReaderMessage::of($tree)), 400);
        }

        $unsaved = RequestJson::decodeValue($request->getStringQuery('unsaved_keys', '[]'), $unreadable);

        return Response::html($this->viewRenderer->render('partials/subtitle-manager-tree.php', [
            'tree' => $tree->getValue(),
            'renamedKeys' => $this->treeService->renamed(Cast::toNonEmptyStringList($unsaved)),
            'viewState' => $this->viewState->read(),
            'outOfBand' => true,
        ]));
    }

    /** GET /partials/subtitles/video, one file's rows with each subtitle's text read. */
    public function video(Request $request): Response
    {
        $videoId = $request->getIntQuery('video_id');
        if ($videoId < 1) {
            $this->logger->notice(NameMark::fromStars('*Edit Subtitles* asked for a file row with no video ID.'), LogChannel::SUBTITLE_MANAGER);

            return Response::html('', 400);
        }

        $video = $this->treeService->videoWithDetails($videoId, $request->getBoolQuery('open'))->log($this->resultHandler, __METHOD__);
        if ($video->isFailure()) {
            return Response::html('', 404);
        }

        return Response::html($this->viewRenderer->render('partials/_subtitle-manager-video.php', [
            'video' => $video->getValue(),
        ]));
    }

    /**
     * POST /partials/subtitles/step/{action}, step 2 of an action for the posted subtitles.
     *
     * The body is an Apply request, per {@see SubtitleApplyRequest}, plus `excluded`, the
     * subtitles unchecked on the left, `selected`, the rows selected in the panel, and for a
     * previewed action `focus`, the subtitle the panel previews, and `preset`, the preset
     * the options came from. Edit also sends `held_cues`, the text of each subtitle whose cues the page
     * holds, as `fingerprint.text` tells it, and the cues are left out of the answer while it is the
     * subtitle's text. The answer names each subtitle whose edits fit its file no longer, which
     * {@see SubtitleEditFit} finds and the page then shows apart, and the new key of each subtitle whose
     * video was replaced, which the page goes on with. It holds three parts the modal places: the
     * header's line, the body and the footer.
     */
    public function step(Request $request): Response
    {
        $name = $request->getStringRoute('action');
        if ($name === SubtitleApplyAction::Upload->value) {
            return $this->uploadStep($request);
        }
        $stepAction = SubtitleAction::tryFrom($name);
        // Sync to Audio runs Basic Sync's tasks with the method Against the Audio, and Spelling saves
        // the cues it shares with Edit through Edit's tasks.
        $action = match ($stepAction) {
            SubtitleAction::SpeechSync => SubtitleApplyAction::Sync,
            SubtitleAction::Spelling => SubtitleApplyAction::Edit,
            default => SubtitleApplyAction::tryFrom($name),
        };
        if ($stepAction === null || $action === null || !$stepAction->hasStep()) {
            $this->logger->notice(NameMark::fromStars('*Edit Subtitles* asked for a step 2 that does not exist: ') . LogText::name($name), LogChannel::SUBTITLE_MANAGER);

            return $this->stepError('This action is not available yet.', 404);
        }

        $body = $request->getBodyParams();
        $parsed = SubtitleApplyRequest::fromArray($body)->log($this->resultHandler, __METHOD__);
        if ($parsed->isFailure()) {
            $this->logger->notice(NameMark::fromStars('*Edit Subtitles* refused a step 2 request: ') . $parsed->getMessage(), LogChannel::SUBTITLE_MANAGER);

            return $this->stepError(ReaderMessage::of($parsed), 400);
        }
        $all = $stepAction === SubtitleAction::SpeechSync
            ? $parsed->getValue()->withOptions([SubtitleSyncTaskOption::METHOD => SubtitleSyncTaskOption::METHOD_SPEECH])
            : $parsed->getValue();
        $excluded = Cast::toNonEmptyStringList($body['excluded'] ?? []);
        $inventory = $this->inventory->forVideos($all->videoIds())->log($this->resultHandler, __METHOD__);
        if ($inventory->isFailure()) {
            return $this->stepError('The selected subtitles could not be listed.', 500);
        }
        $fitted = $this->editFit->bring($all, $inventory->getValue(), applies: false);
        $all = $fitted['request'];
        // What else the page names its subtitles by has their keys of now too.
        $keyNow = $inventory->getValue()->keyNow(...);
        $excluded = array_map($keyNow, $excluded);
        $selected = array_map($keyNow, Cast::toNonEmptyStringList($body['selected'] ?? []));
        $heldCues = [];
        foreach (Cast::toStringKeyedArray($body['held_cues'] ?? []) as $key => $text) {
            $heldCues[$keyNow($key)] = Cast::toString($text);
        }
        $focus = $keyNow(Cast::toString($body['focus'] ?? ''));

        $included = array_values(array_filter($all->selections, static fn($selection): bool => !in_array($selection->key, $excluded, true)));
        $routing = new SubtitleApplyRouting([], [], inventory: $inventory->getValue());
        if ($included !== []) {
            $routed = $this->router->route(
                $action,
                new SubtitleApplyRequest($included, $all->options, $all->askConnections, $all->checkFileUse),
                $inventory->getValue(),
            )->log($this->resultHandler, __METHOD__);
            if ($routed->isFailure()) {
                $this->logger->error(NameMark::fromStars('*Edit Subtitles* could not route a ') . $action->value . ': ' . $routed->getMessage(), LogChannel::SUBTITLE_MANAGER);

                return $this->stepError('The selected subtitles could not be read.', 500);
            }
            $routing = $routed->getValue();
        }

        $nameChanges = [];
        foreach ($all->selections as $selection) {
            $nameChanges[$selection->key] = $selection->nameChange ?? new SubtitleNameChange();
        }
        $clean = $action === SubtitleApplyAction::Clean
            ? $this->cleanStep->panel($all, $routing, $inventory->getValue(), $excluded, $focus, Cast::toString($body['preset'] ?? ''))
            : null;
        $fix = $action === SubtitleApplyAction::Fix
            ? $this->fixStep->panel($all, $routing, $inventory->getValue(), $excluded, $focus, Cast::toString($body['preset'] ?? ''))
            : null;
        $edit = match (true) {
            $stepAction === SubtitleAction::Spelling => $this->spellingStep->panel($all, $routing, $inventory->getValue(), $excluded, $focus, $heldCues),
            $action === SubtitleApplyAction::Edit => $this->editStep->panel($all, $routing, $inventory->getValue(), $excluded, $focus, $heldCues),
            default => null,
        };
        $sync = $action === SubtitleApplyAction::Sync && $stepAction !== SubtitleAction::SpeechSync
            ? $this->syncStep->panel($all, $routing, $inventory->getValue(), $excluded, $focus, Cast::toString($body['preset'] ?? ''))
            : null;
        $convert = $action === SubtitleApplyAction::Convert
            ? $this->convertStep->panel($all, $routing, $inventory->getValue(), $excluded, $focus, Cast::toString($body['preset'] ?? ''))
            : null;
        $cover = $action === SubtitleApplyAction::Cover
            ? $this->coverStep->panel($all, $routing, $inventory->getValue(), $excluded, $focus, Cast::toString($body['preset'] ?? ''))
            : null;
        $speech = $stepAction === SubtitleAction::SpeechSync
            ? $this->speechStep->panel($all, $routing, $inventory->getValue(), $excluded, $focus, Cast::toString($body['preset'] ?? ''))
            : null;
        $actionPanel = $clean ?? $fix ?? $sync ?? $convert ?? $cover;
        // Sync to Audio and Edit draw panels of their own shape, so each is passed apart.
        $ownPanel = $speech ?? $edit;
        $filePanel = SubtitleFileActionStep::handles($action)
            ? $this->fileActionStep->panel($action, $all, $routing, $inventory->getValue(), Cast::toString($body['preset'] ?? ''))
            : null;
        $previewRefused = [];
        if ($action === SubtitleApplyAction::Fix && is_array($body['preview_refused'] ?? null)) {
            foreach ($body['preview_refused'] as $key => $reason) {
                if (is_string($key) && $reason === FixPreview::REFUSED_EMPTY && $inventory->getValue()->find($key) !== null) {
                    $previewRefused[$keyNow($key)] = $reason;
                }
            }
        }
        if ($fix !== null && $fix['panel']['state'] === 'ready') {
            $focused = $fix['focus'];
            if ($fix['panel']['reason'] === '') {
                unset($previewRefused[$focused]);
            } else {
                $previewRefused[$focused] = $fix['panel']['reason'];
            }
        }
        $videoPaths = array_map(static fn($video): string => $video->path, $inventory->getValue()->videos);
        $answers = $this->askConnectionsOptions->resolveWithRename($videoPaths);

        // A step opened by Open in Edit Subtitles runs the task again for an output waiting in
        // Staged Files, and its new output takes that one's place.
        $replacesStaged = TaskJob::replacedStagedIdsOf($body) !== [];
        $presented = $this->stepPresenter->present(
            $action,
            $routing,
            $inventory->getValue(),
            array_map(static fn($selection): string => $selection->key, $all->selections),
            $excluded,
            $selected,
            $nameChanges,
            $ownPanel !== null ? $ownPanel['panel'] : $actionPanel['panel'] ?? $filePanel,
            $ownPanel !== null ? $ownPanel['results'] : $actionPanel['results'] ?? [],
            $ownPanel !== null ? $ownPanel['focus'] : $actionPanel['focus'] ?? '',
            $previewRefused,
            $this->stagedOutputNote->noun($action, $routing->routes, $replacesStaged),
            $replacesStaged,
            $this->stagedOutputNote->labelCounts($action, $routing->routes, $replacesStaged),
        );
        if (in_array($stepAction, [SubtitleAction::SpeechSync, SubtitleAction::Spelling], true)) {
            $presented['action'] = $stepAction->value;
        }
        if ($action === SubtitleApplyAction::Name && is_array($presented['panel'] ?? null)) {
            // Label lists the cues of the row a person picked, the first row until one is picked,
            // so the text is read before it is labeled.
            $presented['panel']['cues'] = $this->labelCues->of(
                $inventory->getValue(),
                array_column($presented['panel']['rows'] ?? [], 'key'),
                $focus,
            );
        }

        return Response::html($this->viewRenderer->render('partials/subtitle-step.php', [
            'step' => $presented,
            'stepAction' => $stepAction,
            'lostEdits' => $fitted['lost'],
            'renamedKeys' => $fitted['renamed'],
            'askConnectionsData' => $answers['ask'],
            'askConnectionsDefaultChecked' => $answers['ask']['enabled'] && ($all->askConnections ?? true),
            'askConnectionsContext' => 'rename',
            'mediaManagerRenameData' => $answers['rename'],
            'mediaManagerRenameDefaultChecked' => $all->renameInMediaManager
                ?? $this->config->settingBool('tasks.default_rename_in_media_manager'),
            'fileUseDefaultChecked' => $all->checkFileUse ?? $this->config->settingBool('tasks.default_check_file_use'),
        ]));
    }

    /** Draws Upload from the received files and the same preflight used by Apply. */
    private function uploadStep(Request $request): Response
    {
        $body = $request->getBodyParams();
        $presented = $this->uploadStepPresenter->present($body, session_id() ?: '')->log($this->resultHandler, __METHOD__);
        if ($presented->isFailure()) {
            $this->logger->notice(NameMark::fromStars('*Edit Subtitles* refused an *Upload* step: ') . $presented->getMessage(), LogChannel::SUBTITLE_MANAGER);

            return $this->stepError(ReaderMessage::of($presented), 400);
        }
        $view = $presented->getValue();
        $videoPaths = $view['videoPaths'];
        $ask = $this->askConnectionsOptions->resolve($videoPaths);

        return Response::html($this->viewRenderer->render('partials/subtitle-step.php', [
            'step' => $view['step'],
            'stepAction' => null,
            'askConnectionsData' => $ask,
            'askConnectionsDefaultChecked' => $ask['enabled'] && ($body['ask_connections_to_rescan'] ?? true),
            'askConnectionsContext' => 'upload',
            'fileUseDefaultChecked' => false,
        ]));
    }

    /** POST /ui/subtitles/view, which remembers one filter, the columns, the preview's fold, a video size, or Auto Scroll. */
    public function saveView(Request $request): Response
    {
        $field = $request->getStringInput('field');
        $saved = $this->viewState->write($field, $request->getStringInput('value'))->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            $this->logger->notice(NameMark::fromStars('*Edit Subtitles* could not remember ') . $field . ': ' . $saved->getMessage(), LogChannel::SUBTITLE_MANAGER);

            return Response::json(['ok' => false, 'error' => ReaderMessage::of($saved)], 400);
        }

        return Response::json(['ok' => true]);
    }

    /**
     * The New Subtitles rows Review opened the dialog on: `new_subtitles[]` for a Review of a
     * selection, in the order the page lists them, or the one `new_subtitle`.
     *
     * @return list<int>
     */
    private static function newSubtitleIds(Request $request): array
    {
        $ids = [];
        foreach ((array) $request->getQueryParam('new_subtitles', []) as $id) {
            $ids[] = Cast::toInt($id, 0);
        }
        $ids[] = $request->getIntQuery('new_subtitle');

        return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
    }

    private function dialogError(string $message): Response
    {
        return Response::html(InlineStatus::error($message));
    }

    private function stepError(string $message, int $status): Response
    {
        return Response::html(self::noteHtml($message), $status);
    }

    /** A step's failure, as the danger note the step's panel shows. */
    private static function noteHtml(string $message): string
    {
        return Callout::html(
            ViewEscape::escape($message),
            CalloutTone::Danger,
            small: true,
            attributes: ['role' => 'alert'],
            extra: 'sm-note',
            tag: 'p',
            bodyTag: '',
        );
    }

}
