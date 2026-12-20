<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\SubtitleApply\SubtitleApplyRequest;
use App\Tasks\SubtitleApply\SubtitleApplyRouter;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;
use App\Tasks\SubtitleApply\UploadSubtitlesPreflight;
use App\Tasks\User\Subtitles\SubtitleSyncTaskOption;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\SubtitleManager\SubtitleAction;
use App\Web\Services\SubtitleManager\SubtitleChangedFiles;
use App\Web\Services\SubtitleManager\SubtitleEditFit;
use App\Web\Services\SubtitleManager\SubtitleTrashWaits;

/**
 * The Apply of Edit Subtitles step 2, split by file kind into one task each.
 *
 * `POST /ui/subtitles/apply/{action}/check` answers which tasks an Apply would launch and
 * which sources no task processes, with the reason. `POST /ui/subtitles/apply/{action}`
 * launches them. Name, Clean and Fix take a {@see SubtitleApplyRequest} body; Upload takes
 * the received file plan, which {@see UploadSubtitlesPreflight} checks against this
 * browser session. `GET /ui/subtitles/trash/waited` answers, once a Move to Trash run the
 * dialog started has ended, the sentence about the files it left because a program wrote them
 * too recently, and `GET /ui/subtitles/changed` answers, once a run of Edit, Clean, or Fix Subtitle
 * Files the dialog started has ended, the sentence about the files it left because they changed
 * after the dialog read them and the files it wrote. `AuthGuard` and the kernel's CSRF check cover every route.
 */
final readonly class SubtitleApplyController
{
    private const string CATEGORY = self::class;

    public function __construct(
        private SubtitleApplyRouter      $router,
        private UploadSubtitlesPreflight $uploadPreflight,
        private ResultHandler            $resultHandler,
        private LoggerInterface          $logger,
        private SubtitleTrashWaits       $trashWaits,
        private SubtitleChangedFiles     $changedFiles,
        private SubtitleInventoryService $inventory,
        private SubtitleEditFit          $editFit,
    ) {}

    /**
     * GET /ui/subtitles/changed?job=ID: `sentence`, empty when the run left no file that changed, and
     * `saved`, the ID and path of each file the run wrote.
     */
    public function changedFiles(Request $request): Response
    {
        $jobId = $request->getIntQuery('job');
        if ($jobId < 1) {
            $this->logger->notice(NameMark::fromStars('The files that changed after *Edit Subtitles* read them were asked for without a run.'), LogCategory::forClass(self::CATEGORY));
            return ApiResponder::error('A run is needed.', 400, 'validation_error');
        }
        $sentence = $this->changedFiles->sentence($jobId)->log($this->resultHandler, __METHOD__);
        if ($sentence->isFailure()) {
            $this->logger->error('Could not read the files that changed in run ' . $jobId . ': ' . $sentence->getMessage(), LogCategory::forClass(self::CATEGORY));
            return ApiResponder::error('The files that changed could not be read.', 500, 'read_failed');
        }

        $saved = $this->changedFiles->saved($jobId)->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            $this->logger->error('Could not read the files that run ' . $jobId . ' wrote: ' . $saved->getMessage(), LogCategory::forClass(self::CATEGORY));
            return ApiResponder::error('The files the run wrote could not be read.', 500, 'read_failed');
        }

        return ApiResponder::ok(['sentence' => $sentence->getValue(), 'saved' => $saved->getValue()]);
    }

    /** GET /ui/subtitles/trash/waited?job=ID: `sentence`, empty when the run left no file it waited for. */
    public function trashWaited(Request $request): Response
    {
        $jobId = $request->getIntQuery('job');
        if ($jobId < 1) {
            $this->logger->notice(NameMark::fromStars('The files *Move to Trash* left were asked for without a run.'), LogCategory::forClass(self::CATEGORY));
            return ApiResponder::error('A run is needed.', 400, 'validation_error');
        }
        $sentence = $this->trashWaits->sentence($jobId, time())->log($this->resultHandler, __METHOD__);
        if ($sentence->isFailure()) {
            $this->logger->error(NameMark::fromStars('Could not read the files *Move to Trash* left in run ') . $jobId . ': ' . $sentence->getMessage(), LogCategory::forClass(self::CATEGORY));
            return ApiResponder::error(NameMark::fromStars('The files *Move to Trash* left could not be read.'), 500, 'read_failed');
        }

        return ApiResponder::ok(['sentence' => $sentence->getValue()]);
    }

    /** POST /ui/subtitles/apply/{action}/check */
    public function check(Request $request): Response
    {
        if ($request->getStringRoute('action') === SubtitleApplyAction::Upload->value) {
            $routing = $this->uploadPreflight->route($request->getBodyParams(), self::sessionId())->log($this->resultHandler, __METHOD__);
            if ($routing->isFailure()) {
                $this->logger->notice('Received subtitle upload check refused: ' . $routing->getMessage(), LogCategory::forClass(self::CATEGORY));
                return ApiResponder::error(ReaderMessage::of($routing), 422, 'validation_error');
            }

            return ApiResponder::ok($routing->getValue()->toArray());
        }
        $parsed = $this->parse($request);
        if ($parsed instanceof Response) {
            return $parsed;
        }
        [$action, $applyRequest] = $parsed;

        $routing = $this->router->route($action, $applyRequest)->log($this->resultHandler, __METHOD__);
        if ($routing->isFailure()) {
            $this->logger->error('Could not route a ' . $action->value . ': ' . $routing->getMessage(), LogCategory::forClass(self::CATEGORY));
            return ApiResponder::error('The selected subtitles could not be read.', 500, 'routing_failed');
        }

        return ApiResponder::ok($routing->getValue()->toArray());
    }

    /** POST /ui/subtitles/apply/{action} */
    public function apply(Request $request): Response
    {
        if ($request->getStringRoute('action') === SubtitleApplyAction::Upload->value) {
            $applied = $this->uploadPreflight->apply($request->getBodyParams(), self::sessionId())->log($this->resultHandler, __METHOD__);
            if ($applied->isFailure()) {
                $this->logger->notice('Received subtitle upload refused: ' . $applied->getMessage(), LogCategory::forClass(self::CATEGORY));
                return ApiResponder::error(ReaderMessage::of($applied), 422, 'validation_error');
            }

            $reasons = array_unique(array_column($applied->getValue()->refused, 'reason'));

            return $this->launched(SubtitleApplyAction::Upload, $applied->getValue(), count($reasons) === 1 ? $reasons[0] : 'None of the received subtitles can be uploaded.');
        }
        $parsed = $this->parse($request);
        if ($parsed instanceof Response) {
            return $parsed;
        }
        [$action, $applyRequest] = $parsed;

        $inventory = $this->inventory->forVideos($applyRequest->videoIds())->log($this->resultHandler, __METHOD__);
        if ($inventory->isFailure()) {
            $this->logger->error('Could not list the subtitles of a ' . $action->value . ': ' . $inventory->getMessage(), LogCategory::forClass(self::CATEGORY));
            return ApiResponder::error('The selected subtitles could not be read.', 500, 'routing_failed');
        }
        // No task starts while an edit fits its file no longer, so the person sees it before anything is saved.
        $fitted = $this->editFit->bring($applyRequest, $inventory->getValue(), applies: true);
        if ($fitted['waits'] || $fitted['lost'] !== []) {
            $this->logger->notice('Apply ' . $action->value . ' did not start, because ' . ($fitted['waits'] ? 'an edited track is still being read.' : 'a subtitle changed after a person edited it.'), LogCategory::forClass(self::CATEGORY));
            return ApiResponder::error($fitted['waits'] ? SubtitleEditFit::BEING_READ : implode(' ', array_column($fitted['lost'], 'reason')), 409, $fitted['waits'] ? 'still_read' : 'edits_do_not_fit');
        }

        $applied = $this->router->apply($action, $fitted['request'], $inventory->getValue())->log($this->resultHandler, __METHOD__);
        if ($applied->isFailure()) {
            $this->logger->error('Could not apply a ' . $action->value . ': ' . $applied->getMessage(), LogCategory::forClass(self::CATEGORY));
            return ApiResponder::error('The selected subtitles could not be read.', 500, 'routing_failed');
        }

        return $this->launched($action, $applied->getValue(), 'None of the selected subtitles can be processed.', $fitted['renamed']);
    }

    /**
     * The launched routing, or 422 with it in `error.meta` when no job started, and the new key of each
     * subtitle whose video was replaced, so the page finds its own subtitles in the routes.
     *
     * @param array<string, string> $renamed
     */
    private function launched(SubtitleApplyAction $action, SubtitleApplyRouting $routing, string $nothingMessage, array $renamed = []): Response
    {
        if ($routing->launchedAny()) {
            return ApiResponder::ok($routing->toArray() + ['renamed' => $renamed]);
        }

        $message = $routing->routes === []
            ? $nothingMessage
            : ($routing->routes[0]->error !== '' ? $routing->routes[0]->error : 'No task could be started.');
        $this->logger->notice('Apply ' . $action->value . ' launched nothing: ' . $message, LogCategory::forClass(self::CATEGORY));

        return ApiResponder::error($message, 422, 'not_launched', $routing->toArray());
    }

    /** @return array{SubtitleApplyAction, SubtitleApplyRequest}|Response */
    private function parse(Request $request): array|Response
    {
        $actionName = $request->getStringRoute('action');
        // Sync to Audio runs Basic Sync's tasks with the method Against the Audio.
        $speech = $actionName === SubtitleAction::SpeechSync->value;
        $action = $speech ? SubtitleApplyAction::Sync : SubtitleApplyAction::tryFrom($actionName);
        if ($action === null) {
            $this->logger->notice('Apply refused an unknown action: ' . LogText::name($actionName), LogCategory::forClass(self::CATEGORY));
            return ApiResponder::error('Unknown action: ' . $actionName, 404, 'not_found');
        }

        $applyRequest = SubtitleApplyRequest::fromArray($request->getBodyParams())->log($this->resultHandler, __METHOD__);
        if ($applyRequest->isFailure()) {
            $this->logger->notice('Apply refused a ' . $action->value . ' request: ' . $applyRequest->getMessage(), LogCategory::forClass(self::CATEGORY));
            return ApiResponder::error(ReaderMessage::of($applyRequest), 400, 'validation_error');
        }

        return [$action, $speech ? $applyRequest->getValue()->withOptions([SubtitleSyncTaskOption::METHOD => SubtitleSyncTaskOption::METHOD_SPEECH]) : $applyRequest->getValue()];
    }

    private static function sessionId(): string
    {
        return session_id() ?: '';
    }
}
