<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Auth\ApiCallSubject;
use App\Auth\ApiToken;
use App\Auth\ApiTokenService;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\MediaManager\MediaManagerWebhookReaders;
use App\MediaManager\OwedReadReopener;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\SavedTaskOptions;
use App\Tasks\Execution\TaskLaunchOptions;
use App\Tasks\Execution\TaskLifecycleService;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\SubtitleChecks\BazarrSubtitleArrivals;
use App\Tasks\System\CleanUpAfterUpgradesLauncher;
use App\Tasks\System\MediaManagerRescanLauncher;
use App\Tasks\System\RescanAsks;
use App\Tasks\Triggers\Trigger;
use App\Tasks\Triggers\TriggerHookPath;
use App\Tasks\Triggers\TriggerOutcome;
use App\Tasks\Triggers\TriggerReceiptRepository;
use App\Tasks\Triggers\TriggerRefusalCause;
use App\Tasks\Triggers\TriggerRepository;
use App\Tasks\Triggers\TriggerTargetFile;
use App\Tasks\Triggers\TriggerTaskRefusal;
use App\Tasks\Triggers\TriggerUid;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\AskConnectionsToRescan;
use App\Web\Api\ApiAuthGuard;
use App\Web\Api\ApiAuthResult;
use App\Web\Api\BazarrWebhookCall;
use App\Web\Api\CallerPathTranslator;
use App\Web\Api\LaunchScope;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Api\V1\V1Auth;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\TriggerSources;
use App\Web\Security\OversizedBodyGuard;
use App\Web\Security\TriggerCallerReader;
use App\Web\Services\NewSubtitlesPage;
use App\Web\Setup\AddressCheckCode;

/**
 * The inbound webhooks under `/hooks/`, where Sonarr, Radarr, Lidarr, Bazarr and scripts
 * fire stored triggers. docs/API.md describes the contract.
 *
 * Another app defines each payload and a user pastes each URL, so these routes sit outside
 * the versioned API and never change. They answer in v1's shapes, `{"data": …}` and problem
 * details. Every launch goes to {@see TaskLifecycleService}, so the UI and a hook share one
 * code path, and the worker it starts runs as the database's one owning user.
 */
final class TriggerHookController
{
    /** What the Events row of a refused call adds when it carries a token and a trigger this installation never had. */
    public const string EARLIER_INSTALLATION_ADVICE = "Another app still calls a trigger of an earlier installation. Remove that webhook in the calling app's Connect settings.";

    /** What a request to a trigger's URL from before the URLs named a uid is answered. */
    public const string OLD_URL = 'Trigger URLs changed in this version. Copy this trigger\'s URL again from ' . NameMark::OPEN . SettingsPath::Triggers->value . NameMark::CLOSE . ' into the webhook that calls it.';

    public function __construct(
        private readonly ApiAuthGuard $apiAuthGuard,
        private readonly TaskLifecycleService $taskLifecycleService,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskPresetRepository $taskPresetRepository,
        private readonly ResultHandler $resultHandler,
        private readonly CallerPathTranslator $callerPathTranslator,
        private readonly LoggerInterface $logger,
        private readonly EventRecorder $eventRecorder,
        private readonly MediaManagerWebhookReaders $webhookReaders,
        private readonly CleanUpAfterUpgradesLauncher $upgradeLauncher,
        private readonly TriggerRepository $triggerRepository,
        private readonly TriggerReceiptRepository $triggerReceiptRepository,
        private readonly TriggerTargetFile $triggerTargetFile,
        private readonly UnreachableRootGuard $rootGuard,
        private readonly OwedReadReopener $owedReadReopener,
        private readonly MediaManagerRescanLauncher $rescanLauncher,
        private readonly AddressCheckCode $addressCheckCode,
        private readonly TriggerCallerReader $callerReader,
        private readonly BazarrSubtitleArrivals $bazarrArrivals,
        private readonly NewSubtitlesPage $newSubtitles,
    ) {}

    /**
     * Whether a refused call carries a token this installation never issued, at a trigger it
     * does not have: neither a uid of its own nor the old URL a settings file held. An app
     * set up for an earlier installation on the same address calls like that. A lookup that
     * failed answers false, because nothing is known then.
     *
     * @param Result<Trigger>|null $known the lookup of the uid, or null when it is no uid
     */
    private function isOfAnEarlierInstallation(string $uid, ApiAuthResult $auth, ?Result $known): bool
    {
        return $auth->status === 401 && $auth->error === ApiAuthGuard::INVALID_TOKEN && $this->namesNoTriggerOfOurs($uid, $known);
    }

    /**
     * Whether a trigger address names no trigger of this installation: neither a uid of its own
     * nor the old URL a settings file held. A lookup that failed answers false, because nothing
     * is known then.
     *
     * @param Result<Trigger>|null $known the lookup of the uid, or null when it is no uid
     */
    private function namesNoTriggerOfOurs(string $uid, ?Result $known): bool
    {
        if ($uid === '' || str_contains($uid, '/')) {
            return false;
        }
        if ($known !== null && !$known->isFileNotFoundFailure()) {
            return false;
        }

        return $this->triggerRepository->getByRetiredHookPath(TriggerHookPath::of($uid))
            ->log($this->resultHandler, __METHOD__)
            ->isFileNotFoundFailure();
    }

    /**
     * POST or GET /hooks/triggers/{uid} fires a stored trigger, which supplies the task and its
     * presets. A trailing `/{name}` segment is for the reader and is never read. The token
     * must be the trigger's own and hold `triggers:fire`, so a leaked URL fires only its own
     * trigger. It may arrive as a Bearer header or as Basic credentials with the username
     * `token`, because the Servarr apps and Bazarr send only Basic credentials.
     *
     * Every request that resolves to a trigger writes one receipt. A disabled trigger answers
     * 200 with `ignored`, so the caller does not retry. A request the token check refuses
     * never resolves to a trigger, and it replaces the trigger's stored refusal instead.
     */
    public function fire(Request $request): Response
    {
        $uid = $request->getStringRoute('uid');
        // Read once, and only after the token was refused or the throttle answered. The answer
        // is the same whether the uid names a trigger, so reading it maps nothing.
        $lookedUp = false;
        $known = null;
        $lookUp = function () use ($uid, &$lookedUp, &$known): ?Result {
            if (!$lookedUp) {
                $lookedUp = true;
                $known = TriggerUid::isValid($uid) ? $this->triggerRepository->getByUid($uid)->log($this->resultHandler, __METHOD__) : null;
            }

            return $known;
        };
        $auth = $this->apiAuthGuard->authenticate(
            $request,
            ApiTokenService::SCOPE_TRIGGERS_FIRE,
            allowBasicToken: true,
            subject: fn(): ApiCallSubject => $this->namesNoTriggerOfOurs($uid, $lookUp()) ? ApiCallSubject::UnknownTrigger : ApiCallSubject::Trigger,
        );
        if (!$auth->ok() || $auth->token === null) {
            $known = $lookUp();
            $refused = $known !== null && $known->isSuccess() ? $known->getValue() : null;
            // A valid token without the scope reached a trigger, so the trigger keeps the receipt.
            if ($auth->status === 403 && $refused !== null) {
                $this->reject($refused, null, 0, 'its token lacks the ' . ApiTokenService::SCOPE_TRIGGERS_FIRE . ' scope');
                $this->countRefusal($refused->id, TriggerRefusalCause::MissingScope);
            }
            // A throttled request writes nothing, so the throttle stays free of database work.
            if ($auth->status === 401 && $refused !== null) {
                $this->triggerReceiptRepository
                    ->recordRefusal($refused->id, ApiAuthGuard::refusalReason($auth), ApiAuthGuard::refusalCause($auth), $this->callerReader->read($request))
                    ->log($this->resultHandler, __METHOD__);
            }
            $this->apiAuthGuard->logRefusal($request, $auth, $this->isOfAnEarlierInstallation($uid, $auth, $known) ? self::EARLIER_INSTALLATION_ADVICE : '');
            return V1Responder::problem($request, V1Auth::problemFor($auth, ApiTokenService::SCOPE_TRIGGERS_FIRE));
        }
        $token = $auth->token;

        $found = TriggerUid::isValid($uid)
            ? $this->triggerRepository->getByUid($uid)->log($this->resultHandler, __METHOD__)
            : Result::fileNotFoundFailure('Not a trigger uid: ' . $uid, LogLevel::Debug);
        if ($found->isFileNotFoundFailure()) {
            return $this->unknownTrigger($request, $uid, $token);
        }
        if ($found->isFailure()) {
            $this->logger->warning('A hook could not read trigger ' . $uid . ': ' . $found->getMessage(), LogCategory::forClass(self::class));
            return V1Responder::problem($request, new Problem(ErrorCode::Unavailable, 'The trigger could not be read.'));
        }
        $trigger = $found->getValue();
        $id = $trigger->id;

        if ($trigger->tokenId !== $token->id) {
            $this->logger->notice('A hook refused trigger id=' . $id . ' for token "' . LogText::name($token->label) . '"', LogCategory::forClass(self::class));
            $this->reject($trigger, null, 0, 'the request carried another token');
            $this->countRefusal($id, TriggerRefusalCause::OtherToken);
            return V1Responder::problem($request, new Problem(ErrorCode::Forbidden, 'This token cannot fire this trigger.'));
        }
        if ($request->getMethod() !== $trigger->httpMethod()) {
            $this->logger->notice('A hook refused ' . $request->getMethod() . ' for trigger id=' . $id, LogCategory::forClass(self::class));
            $this->reject($trigger, null, 0, 'it takes ' . $trigger->httpMethod() . ' and the request used ' . $request->getMethod());
            $this->countRefusal($id, TriggerRefusalCause::WrongMethod);
            return V1Responder::problem($request, new Problem(ErrorCode::MethodNotAllowed, sprintf('This trigger takes %s.', $trigger->httpMethod())))
                ->withHeader('Allow', $trigger->httpMethod());
        }
        $this->recordAccepted($request, $trigger);
        if (!$trigger->isEnabled) {
            $this->recordReceipt($trigger, TriggerOutcome::Ignored, null, 0, 'The trigger is disabled.');
            return V1Responder::data($request, ['ignored' => true, 'reason' => 'Trigger "' . $trigger->name . '" is disabled.']);
        }
        // A trigger saved for a task that a trigger can no longer start, as Retime Subtitle Files
        // became, is turned off at its first request, and its Activity says why.
        $offReason = TriggerTaskRefusal::forTask($this->taskRegistry, $trigger->taskKey);
        if ($offReason !== '') {
            $this->triggerRepository->setEnabled($trigger->id, false)->log($this->resultHandler, __METHOD__);
            $this->logger->warning('Trigger "' . LogText::name($trigger->name) . '" was turned off. ' . $offReason, LogCategory::forClass(self::class));
            $this->recordReceipt($trigger, TriggerOutcome::Ignored, null, 0, $offReason);
            return V1Responder::data($request, ['ignored' => true, 'reason' => NameMark::plain($offReason)]);
        }
        // A preset whose option takes or adds something more at each call, as a removal by
        // track position alone or a blank forced track over a forced one does, starts nothing,
        // because the app calls again for the same video. The trigger stays on, so it runs again
        // once the person changes its preset, and both its Activity and the Events page say why.
        $optionReason = $this->optionRefusal($trigger);
        if ($optionReason !== '') {
            $this->eventRecorder->record(EventType::WebhookRejected, sprintf(
                'Trigger "%s" started nothing for a %s request. %s',
                $trigger->name,
                $trigger->source === Trigger::SOURCE_SCRIPT ? 'script' : ConnectionTypeCatalog::label($trigger->source),
                $optionReason,
            ));
            $this->recordReceipt($trigger, TriggerOutcome::Ignored, null, 0, $optionReason);
            return V1Responder::data($request, ['ignored' => true, 'reason' => NameMark::plain($optionReason)]);
        }

        $bodyRefusal = $request->bodyRefusal();
        if ($bodyRefusal !== null) {
            $this->logger->notice('A hook body was not read, trigger id=' . $id, LogCategory::forClass(self::class));
            $problem = OversizedBodyGuard::problemFor($bodyRefusal);
            $this->reject($trigger, null, 0, 'its body could not be read', $problem->detail);

            return V1Responder::problem($request, $problem);
        }

        return match ($trigger->source) {
            Trigger::SOURCE_BAZARR => $this->bazarrWebhook($request, $trigger, $token),
            Trigger::SOURCE_SCRIPT => $this->scriptTrigger($request, $trigger, $token),
            default => $this->servarrWebhook($request, $trigger, $token),
        };
    }

    /**
     * The sentence for a trigger whose presets set an option its task refuses on a trigger, or
     * an empty string. It reads the presets only for a task that refuses an option, and presets
     * that cannot be read give no sentence, because the launch refuses those on its own.
     */
    private function optionRefusal(Trigger $trigger): string
    {
        $definition = $this->taskRegistry->get($trigger->taskKey);
        if ($definition === null || !TriggerTaskRefusal::guardsOptions($definition)) {
            return '';
        }
        $presets = $this->taskPresetRepository->getByIdsOrdered($trigger->presetIds)->log($this->resultHandler, __METHOD__);

        return $presets->isSuccess() ? TriggerTaskRefusal::ofOptions($definition, $presets->getValue()) : '';
    }

    /**
     * The answer to a URL that names no trigger. A URL a trigger answered at before its URL named
     * its uid fires nothing, and the trigger's Activity and the answer both say to copy its URL
     * again. The token must be that trigger's own, so another caller learns nothing.
     */
    private function unknownTrigger(Request $request, string $uid, #[\SensitiveParameter] ApiToken $token): Response
    {
        $retired = $uid !== '' && !str_contains($uid, '/') ? $this->triggerRepository->getByRetiredHookPath(TriggerHookPath::of($uid))->log($this->resultHandler, __METHOD__) : null;
        if ($retired !== null && $retired->isSuccess() && $retired->getValue()->tokenId === $token->id) {
            $this->logger->notice('A hook was called at the old URL of trigger id=' . $retired->getValue()->id, LogCategory::forClass(self::class));
            $this->reject($retired->getValue(), null, 0, 'it was called at its old URL, which no longer fires it', self::OLD_URL);
            $this->countRefusal($retired->getValue()->id, TriggerRefusalCause::OldUrl);

            return V1Responder::problem($request, new Problem(ErrorCode::NotFound, self::OLD_URL));
        }
        $this->logger->notice('A hook named no trigger: ' . $uid, LogCategory::forClass(self::class));
        $this->eventRecorder->record(EventType::WebhookRejected, sprintf('Incoming webhook rejected because no trigger has the uid %s.', $uid));

        return V1Responder::problem($request, new Problem(ErrorCode::NotFound, sprintf('No trigger has the uid %s.', $uid)));
    }

    /**
     * GET /hooks/stats answers Bazarr's Test button. Bazarr tests a webhook URL containing
     * `/triggers/` by requesting the part before it with `/stats` appended, so the trigger's
     * own URL never sees the test. It answers 200 when the token fires at least one trigger
     * and records a `test` receipt on each, and 404 when it fires none. It ends the refused
     * calls of Bazarr's own triggers alone, because it says nothing about another app's.
     */
    public function stats(Request $request): Response
    {
        $auth = $this->apiAuthGuard->authenticate(
            $request,
            ApiTokenService::SCOPE_TRIGGERS_FIRE,
            allowBasicToken: true,
        );
        if (!$auth->ok() || $auth->token === null) {
            $this->apiAuthGuard->logRefusal($request, $auth);
            return V1Responder::problem($request, V1Auth::problemFor($auth, ApiTokenService::SCOPE_TRIGGERS_FIRE));
        }
        $token = $auth->token;

        $all = $this->triggerRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($all->isFailure()) {
            $this->logger->warning('The hook test could not read the triggers: ' . $all->getMessage(), LogCategory::forClass(self::class));
            return V1Responder::problem($request, new Problem(ErrorCode::Unavailable, 'The triggers could not be read.'));
        }
        $fired = array_values(array_filter($all->getValue(), static fn(Trigger $trigger): bool => $trigger->tokenId === $token->id));
        if ($fired === []) {
            $this->logger->notice('The hook test found no trigger for token "' . LogText::name($token->label) . '"', LogCategory::forClass(self::class));
            $this->eventRecorder->record(EventType::WebhookRejected, sprintf('Incoming webhook test rejected because the token "%s" fires no trigger.', $token->label));
            return V1Responder::problem($request, new Problem(ErrorCode::NotFound, 'This token fires no trigger.'));
        }

        foreach ($fired as $trigger) {
            if ($trigger->source === Trigger::SOURCE_BAZARR) {
                $this->recordAccepted($request, $trigger);
            }
            $this->recordReceipt($trigger, TriggerOutcome::Test, null, 0, 'The test request reached the trigger.');
        }

        return V1Responder::data($request, ['event' => 'test', 'message' => 'Webhook reachable.', 'triggers' => count($fired)]);
    }

    /**
     * POST /hooks/check answers the test message Setup's address check asks a media manager
     * to send, and starts nothing. The request carries an {@see AddressCheckCode} where a
     * trigger's request carries its token, so the test passes only when the address leads to
     * this install. Anything else answers 401.
     */
    public function check(Request $request): Response
    {
        $presented = $request->bearerToken();
        if ($presented === '') {
            $presented = ApiAuthGuard::basicToken($request);
        }
        if (!$this->addressCheckCode->accept($presented)) {
            $this->logger->notice('The address check hook refused a request without a valid check code.', LogCategory::forClass(self::class));

            return V1Responder::problem($request, new Problem(ErrorCode::Unauthenticated, 'This request carries no valid address check code.'));
        }
        $this->logger->verbose('The address check hook answered a test message.', LogCategory::forClass(self::class));

        return V1Responder::data($request, ['event' => 'test', 'message' => 'Tabularr answered the address check.']);
    }

    /**
     * Reads a media manager's native Webhook payload through its
     * {@see MediaManagerWebhookReaders} entry, and launches the trigger's task. The Test event
     * validates the task selection without launching work. A file reported missing from disk
     * queues a rescan instead, in {@see rescanTitlesOfMissingFiles()}. A payload with no file
     * path answers 200, because a non-2xx makes the media manager retry and mark the
     * connection failed.
     */
    private function servarrWebhook(Request $request, Trigger $trigger, #[\SensitiveParameter] ApiToken $token): Response
    {
        $arr = $trigger->source;
        $reader = $this->webhookReaders->forType($arr);
        if ($reader === null) {
            $this->logger->notice('A hook has no webhook reader for "' . $arr . '"', LogCategory::forClass(self::class));
            $this->reject($trigger, null, 0, 'no installed connection type reads its source');
            return V1Responder::problem($request, new Problem(ErrorCode::BadRequest, 'No webhook reader serves "' . $arr . '".'));
        }

        $body = $request->getBodyParams();
        $event = trim(Cast::toString($body['eventType'] ?? ''));
        $eventType = strtolower($event);

        if ($eventType === 'test') {
            $selectionError = $this->webhookSelectionError($trigger->taskKey, $trigger->presetIds);
            if ($selectionError !== null) {
                $this->logger->notice('A hook test was rejected: ' . $selectionError, LogCategory::forClass(self::class));
                $this->reject($trigger, $event, 0, 'its task selection is invalid', $selectionError);
                return V1Responder::problem($request, new Problem(ErrorCode::ValidationFailed, $selectionError));
            }
            $this->recordReceipt($trigger, TriggerOutcome::Test, $event, 0, 'The test request reached the trigger.');
            return V1Responder::data($request, ['event' => 'test', 'message' => 'Webhook reachable.']);
        }

        // A rename moves a file the library already holds, which a library scan finds under its new
        // name and a task has no reason to process again. A webhook added before task triggers left
        // the rename event unchecked still sends it, so the trigger says how to stop it.
        if ($eventType === 'rename' && !$this->taskRegistry->isScanFamily($trigger->taskKey)) {
            $label = TriggerSources::label($arr);
            $this->recordReceipt($trigger, TriggerOutcome::Ignored, $event, 0, sprintf(
                'The %s event started nothing, because only a trigger that starts a library scan acts on a renamed file. Uncheck %s in this webhook in %s to stop it.',
                $event,
                $reader->renameEventName($arr),
                $label,
            ));
            return V1Responder::data($request, ['ignored' => true, 'reason' => 'Only a trigger that starts a library scan acts on a rename.']);
        }

        $missing = $reader->missingFiles($arr, $body);
        if ($missing !== []) {
            return $this->rescanTitlesOfMissingFiles($request, $trigger, $event, $missing, $token);
        }

        $paths = $this->callerPathTranslator->toServer($reader->filePaths($arr, $body), $token);
        if ($paths === []) {
            // An event the hook does not act on, such as a file deleted for an upgrade, is
            // routine. Only a payload naming no event is worth a rejection.
            if ($eventType === '') {
                $this->logger->notice('A hook payload named no event and no file path', LogCategory::forClass(self::class));
                $this->reject($trigger, null, 0, 'the payload did not identify an event or file');
            } else {
                $this->logger->verbose('A hook ignored event ' . $eventType . ', which names no file to process', LogCategory::forClass(self::class));
                $this->recordReceipt($trigger, TriggerOutcome::Ignored, $event, 0, 'The ' . $event . ' event names no file to process.');
            }
            return V1Responder::data($request, ['ignored' => true, 'reason' => 'No file path in payload for event "' . $eventType . '".']);
        }

        // The event says the media manager changed these titles, so each is read once more,
        // whatever task the trigger runs and even after its owed reads settled.
        $this->owedReadReopener->reopenTitlesOf($paths);

        $upgrades = [];
        foreach ($reader->upgrades($arr, $body) as $upgrade) {
            [$old, $title, $new] = $this->callerPathTranslator->toServer([$upgrade['file'], $upgrade['title'], $upgrade['upgrade']], $token);
            $upgrades[] = ['type' => $arr, 'file' => $old, 'title' => $title, 'upgrade' => $new, 'id' => $upgrade['id']];
        }
        if ($upgrades !== []) {
            $this->upgradeLauncher->queue($upgrades)->log($this->resultHandler, __METHOD__);
        }

        $result = $this->taskLifecycleService->launch([
            'task_key' => $trigger->taskKey,
            'preset_ids' => $trigger->presetIds,
            'target_paths' => $paths,
            'trigger_source' => $arr,
            // Every event this adapter accepts that carries a file path, which is import and
            // upgrade, and rename for a library scan, fires after the app has finished moving
            // the file into the library, because that is what the event means.
            'writer_handover' => true,
            // The trigger's presets are its only options, but for a default kept from a version
            // before it changed.
            'options' => $this->triggerOptions($trigger),
        ]);

        return $this->launchResponse($request, $trigger, $event, count($paths), $result, 202);
    }

    /**
     * Reads Bazarr's external webhook, a GET to which Bazarr appends `?path=<media folder>`,
     * so the trigger's URL carries no query of its own. Bazarr 1.6.2 and later also send
     * `action_type`, `subtitle_path` and `media_path`. A missing path is an older Bazarr's
     * connection test and succeeds without launching work. Accepted launches answer 200,
     * which is the only success status Bazarr recognizes.
     *
     * A deleted subtitle starts nothing. A request naming the subtitle and its video runs at
     * once on the one file {@see TriggerTargetFile} chooses, with a writer handover, because
     * Bazarr calls after it has finished both, and the subtitle is reported to the New Subtitles
     * page through {@see BazarrSubtitleArrivals}, which registers it first when it is at a new
     * path, whatever task the trigger runs. A request naming the folder alone waits
     * {@see SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS}, because the folder cannot
     * vouch for the file Bazarr just wrote. The wait is recorded on the `jobs` row, and a
     * repeat for the same folder extends the waiting job rather than queueing a second one.
     */
    private function bazarrWebhook(Request $request, Trigger $trigger, #[\SensitiveParameter] ApiToken $token): Response
    {
        $call = BazarrWebhookCall::fromRequest($request);
        $path = $call->folder;
        if ($call->isTest()) {
            $this->recordReceipt($trigger, TriggerOutcome::Test, null, 0, 'The test request reached the trigger.');
            return V1Responder::data($request, ['event' => 'test', 'message' => 'Webhook reachable.']);
        }

        $event = $call->action !== '' ? $call->action : null;
        if ($call->isDeletion()) {
            $this->logger->verbose('A Bazarr hook ignored a deleted subtitle in ' . LogText::path($path), LogCategory::forClass(self::class));
            $this->recordReceipt($trigger, TriggerOutcome::Ignored, $event, 0, 'Bazarr deleted a subtitle, which starts no task.');
            return V1Responder::data($request, ['ignored' => true, 'reason' => 'Bazarr reported a deleted subtitle.']);
        }

        $subtitlePath = $call->subtitlePath;
        $mediaPath = $call->mediaPath;
        $placeholder = $this->refusePlaceholder($request, $trigger, $event, [
            'path'          => [$path],
            'subtitle_path' => [$subtitlePath],
            'media_path'    => [$mediaPath],
        ]);
        if ($placeholder !== null) {
            return $placeholder;
        }
        if ($subtitlePath !== '' && $mediaPath !== '') {
            [$subtitle, $media] = $this->callerPathTranslator->toServer([$subtitlePath, $mediaPath], $token);
            $file = $this->triggerTargetFile->choose($trigger, $subtitle, $media);
            // This stat is the app's first look at the file before the launch is recorded. An
            // NFS server granting the writer a delegation sets the mtime at that first look,
            // so it must fall before `queued_at` for the handover to hold. A share is asked
            // from a child, and a silent one leaves the launch to the folder's settle wait.
            if ($this->rootGuard->fileExists($file) === true) {
                // The subtitle is reported to New Subtitles here, and registered first when it is
                // at a new path, because a run on the video never registers it and no run
                // registers a file Tabularr already holds.
                $waiting = $this->bazarrArrivals->waitingFile($subtitle);
                if ($waiting !== null) {
                    $this->newSubtitles->askSpeechForBazarr($waiting)->log($this->resultHandler, __METHOD__);
                }
                $result = $this->taskLifecycleService->launch([
                    'task_key' => $trigger->taskKey,
                    'preset_ids' => $trigger->presetIds,
                    'target_paths' => [$file],
                    'trigger_source' => Trigger::SOURCE_BAZARR,
                    'writer_handover' => true,
                    'options' => $this->triggerOptions($trigger),
                ]);

                return $this->launchResponse($request, $trigger, $event, 1, $result, 200);
            }
            $this->logger->notice('A Bazarr hook found no file at ' . LogText::path($file) . ', so the task runs on its folder after the settle wait', LogCategory::forClass(self::class));
        }

        $paths = $this->callerPathTranslator->toServer([$path], $token);
        $result = $this->taskLifecycleService->launchDelayed([
            'task_key' => $trigger->taskKey,
            'preset_ids' => $trigger->presetIds,
            'target_paths' => $paths,
            'trigger_source' => Trigger::SOURCE_BAZARR,
            // Bazarr names the parent folder here, not the subtitle. The writer handover
            // applies only to exact named paths, so this folder cannot vouch for the files
            // the task finds beneath it. The settle wait is what lets the run reach the file.
            'writer_handover' => false,
            'options' => $this->triggerOptions($trigger),
        ], SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS);

        return $this->launchResponse($request, $trigger, $event, count($paths), $result, 200, [
            'startsInSeconds' => SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS,
        ]);
    }

    /**
     * Reads a script's POST and launches the trigger's task on the `targetPaths` it names, as
     * repeated form fields, one field or a JSON array, or over its whole scope with `runAll`.
     * A task that needs a target is refused when the request sends neither, and a request
     * that sends both is refused, see {@see LaunchScope}.
     *
     * Named paths declare a writer handover, because a script calls when it has finished a
     * file. The declaration is withdrawn when the file changes after the launch.
     */
    private function scriptTrigger(Request $request, Trigger $trigger, #[\SensitiveParameter] ApiToken $token): Response
    {
        $named = CallerPathTranslator::namedPaths($request->getBodyParam('targetPaths'));
        if ($named === null) {
            $this->logger->notice('A script hook named targetPaths without a path, trigger id=' . $trigger->id, LogCategory::forClass(self::class));
            $this->reject($trigger, null, 0, 'its targetPaths named no file');
            return V1Responder::problem($request, Problem::invalidField('targetPaths', 'empty', LaunchScope::EMPTY_PATHS));
        }
        $runAll = LaunchScope::runAllFromField(
            $request->getBodyParam('runAll'),
            Request::isJsonBody((string) $request->getHeader('Content-Type', '')),
        );
        if ($runAll === null) {
            $this->logger->notice('A script hook sent a runAll that is not true or false, trigger id=' . $trigger->id, LogCategory::forClass(self::class));
            $this->reject($trigger, null, count($named), 'its runAll was not true or false');
            return V1Responder::problem($request, Problem::invalidField('runAll', 'invalid', 'runAll is true or false.'));
        }
        // The trigger's presets are its options, so a request's options are not read. One naming
        // a launch key is refused all the same, because its sender expects it to take effect.
        $options = $request->getBodyParam('options');
        $optionRefusal = is_array($options) ? LaunchScope::optionRefusal($options, '') : null;
        if ($optionRefusal !== null) {
            $this->logger->notice('A script hook sent a launch key in its options, trigger id=' . $trigger->id, LogCategory::forClass(self::class));
            $this->reject($trigger, null, count($named), 'its options set a key the launch takes elsewhere', $optionRefusal->detail);
            return V1Responder::problem($request, $optionRefusal);
        }
        $scopeRefusal = LaunchScope::refusal(
            $this->taskRegistry->get($trigger->taskKey),
            $named !== [],
            $runAll,
            '',
            $named === [] && !$runAll ? $this->scopePresets($trigger) : [],
        );
        if ($scopeRefusal !== null) {
            $this->logger->notice('A script hook named no target or two, trigger id=' . $trigger->id, LogCategory::forClass(self::class));
            $this->reject($trigger, null, count($named), $named !== [] ? 'it sent both targetPaths and runAll' : 'it named no targetPaths and did not send runAll', $scopeRefusal->detail);
            return V1Responder::problem($request, $scopeRefusal);
        }
        $placeholder = $this->refusePlaceholder($request, $trigger, null, ['targetPaths' => $named]);
        if ($placeholder !== null) {
            return $placeholder;
        }
        $paths = $this->callerPathTranslator->toServer($named, $token);
        $result = $this->taskLifecycleService->launch([
            'task_key' => $trigger->taskKey,
            'preset_ids' => $trigger->presetIds,
            'target_paths' => $paths,
            'run_all' => $runAll,
            'trigger_source' => Trigger::SOURCE_SCRIPT,
            'origin' => Trigger::SOURCE_SCRIPT,
            'writer_handover' => $paths !== [],
            'options' => $this->triggerOptions($trigger),
        ]);

        return $this->launchResponse($request, $trigger, null, count($paths), $result, 202);
    }

    /**
     * Refuses a request naming a placeholder its sender left in place, before any path check
     * reads it, or answers null when every path is a path. A placeholder outside every library
     * would otherwise be reported as a path the library does not hold. The problem names the
     * field that carried the placeholder.
     *
     * @param array<string, list<string>> $pathsByField the paths the request names under each field, blanks included
     */
    private function refusePlaceholder(Request $request, Trigger $trigger, ?string $event, array $pathsByField): ?Response
    {
        foreach ($pathsByField as $field => $paths) {
            $placeholder = CallerPathTranslator::unreplacedPlaceholder($paths);
            if ($placeholder === null) {
                continue;
            }
            $named = count(array_filter(array_merge(...array_values($pathsByField)), static fn(string $path): bool => $path !== ''));
            $message = 'The request named ' . $placeholder . ' rather than a file, because the calling app left its placeholder in place.';
            $this->logger->notice('A hook named the placeholder ' . $placeholder . ' rather than a path, trigger id=' . $trigger->id, LogCategory::forClass(self::class));
            $this->reject($trigger, $event, $named, 'it named a placeholder rather than a path', $message);

            return V1Responder::problem($request, Problem::invalidField($field, 'placeholder', $message));
        }

        return null;
    }

    /**
     * Logs a trigger's launch and answers it, writing its receipt. A soft refusal, such as the
     * same task already running for the path, answers 200 so the caller does not retry. A hard
     * failure answers 400 and records one rejection carrying the launch's own reason.
     *
     * @param Result<mixed> $result the launch, not yet logged
     * @param array<string, mixed> $extra fields added to a successful answer
     */
    private function launchResponse(Request $request, Trigger $trigger, ?string $event, int $pathCount, Result $result, int $status, array $extra = []): Response
    {
        $this->logLaunch($result);
        if ($result->isFailureOrNoOp()) {
            $skipped = $result->getStatus() === ResultStatus::NoOp;
            $message = ReaderMessage::of($result);
            $this->logger->log($skipped ? LogLevel::Info : LogLevel::Notice, 'A hook launch was ' . ($skipped ? 'skipped' : 'refused') . ': ' . $message, LogCategory::forClass(self::class));
            if ($skipped) {
                $this->recordReceipt($trigger, TriggerOutcome::Skipped, $event, $pathCount, $message);
                return V1Responder::data($request, ['skipped' => true, 'reason' => NameMark::plain($message)]);
            }
            $this->reject($trigger, $event, $pathCount, 'its task could not be started', $message);
            return V1Responder::problem($request, new Problem(ErrorCode::TaskLaunchFailed, $message));
        }

        $payload = Cast::toStringKeyedArray($result->getValue(), castIntegerKeys: true);
        $jobId = Cast::toInt($payload['job_id'] ?? 0);
        $this->recordReceipt($trigger, TriggerOutcome::Queued, $event, $pathCount, null, $jobId);

        return V1Responder::data($request, ['jobId' => $jobId, 'status' => Cast::toString($payload['status'] ?? '')] + $extra, $status);
    }

    /**
     * Queues one Ask Connections to Rescan for each title whose reportedly missing file is still
     * on disk, whatever task the trigger names.
     *
     * Sonarr's scheduled refresh rescans each series from the path it read when the pass
     * began. A series moved during the pass is scanned at its old folder, and every file is
     * reported missing while it sits in the new one. Sonarr then downloads replacements and
     * the originals stay on disk untracked. The rescan waits
     * {@see SettingsRegistry::MEDIA_MANAGER_RELINK_SETTLE_SECONDS} after the latest report for
     * the title, because a rescan running while the reports still arrive loses to the scan
     * sending them. It runs with the options of a rescan the app starts by itself, so a title a
     * move is still copying waits until the copy settles. A title a run already waits for, because
     * a file of it is in use, joins that run, as a scan's ask does, so one wait stays one run. A
     * file that is gone from disk was really deleted and asks for nothing.
     *
     * @param list<array{file: string, title: string}> $missing
     */
    private function rescanTitlesOfMissingFiles(Request $request, Trigger $trigger, string $event, array $missing, #[\SensitiveParameter] ApiToken $token): Response
    {
        $arr = $trigger->source;
        $titles = [];
        foreach ($missing as $report) {
            [$file, $title] = $this->callerPathTranslator->toServer([$report['file'], $report['title']], $token);
            $file = PathNormalizer::collapseTraversal($file);
            if (PathNormalizer::isAncestorOrEqualOnDisk($title, $file) && $this->rootGuard->fileExists($file) === true) {
                $titles[PathNormalizer::onDiskKey($title)] = $title;
            }
        }
        if ($titles === []) {
            $this->logger->verbose('A hook: the file ' . $arr . ' reported missing is gone from disk', LogCategory::forClass(self::class));
            $this->recordReceipt($trigger, TriggerOutcome::Ignored, $event, count($missing), 'The file reported missing is not on disk.');
            return V1Responder::data($request, ['ignored' => true, 'reason' => 'The file reported missing is not on disk.']);
        }

        $jobIds = [];
        $starts = [];
        $asks = RescanAsks::fromOptions($this->rescanLauncher->runOptions());
        foreach ($titles as $title) {
            $waiting = $this->rescanLauncher->runWaitingFor($title, $asks);
            if ($waiting !== null) {
                $jobIds[] = $waiting;
                $starts[] = $this->rescanLauncher->startsIn($waiting);
                $this->logger->verbose(ConnectionTypeCatalog::label($arr) . ' reported a file of ' . LogText::name($title) . ' missing while it is on disk, so its rescan joins task run #' . $waiting . ', which already waits for the title.', LogCategory::forClass(self::class));
                continue;
            }
            $result = $this->taskLifecycleService->launchDelayed([
                'task_key' => $this->taskRegistry->keyFor(AskConnectionsToRescan::class),
                'target_paths' => [$title],
                'trigger_source' => $arr,
                'writer_handover' => false,
                'options' => $this->rescanLauncher->runOptions(),
            ], SettingsRegistry::MEDIA_MANAGER_RELINK_SETTLE_SECONDS);
            $this->logLaunch($result);
            if ($result->isFailure()) {
                $this->logger->notice('A hook could not queue the rescan of ' . LogText::name($title) . ': ' . $result->getMessage(), LogCategory::forClass(self::class));
                $this->reject($trigger, $event, count($missing), 'the rescan of a title it reported missing could not be queued', ReaderMessage::of($result));
                return V1Responder::problem($request, new Problem(ErrorCode::TaskLaunchFailed, ReaderMessage::of($result)));
            }
            $jobId = Cast::toInt(Cast::toStringKeyedArray($result->getValue())['job_id'] ?? 0);
            $this->rescanLauncher->queued([$title], $jobId);
            $jobIds[] = $jobId;
            $starts[] = SettingsRegistry::MEDIA_MANAGER_RELINK_SETTLE_SECONDS;
            // Verbose, because a title's reports arrive one per file and all extend one job,
            // which the task list shows.
            $this->logger->verbose(ConnectionTypeCatalog::label($arr) . ' reported a file of ' . LogText::name($title) . ' missing while it is on disk, so a rescan is queued.', LogCategory::forClass(self::class));
        }
        $this->recordReceipt($trigger, TriggerOutcome::Queued, $event, count($missing), null, $jobIds[0]);

        // The soonest set start of the runs the answer names. A joined run starts when it looks
        // again, not in the settle time a new rescan waits, and one running now holds no set time.
        $starts = array_values(array_filter($starts, is_int(...)));

        return V1Responder::data($request, ['jobIds' => $jobIds] + ($starts === [] ? [] : ['startsInSeconds' => min($starts)]), 202);
    }

    /**
     * Records a refused request on the trigger's receipts and as one coalescing Events row.
     * Accepted requests add no Events row, because a notable task result records its own
     * outcome when the task finishes. A caller logs its refusal at notice, because a warning
     * line would add a second, technical row under Health.
     *
     * @param string $because a clause completing "rejected a request because"
     * @param string|null $detail the refusing component's own sentences, which become the
     *                            receipt's reason and follow the clause on Events
     */
    private function reject(Trigger $trigger, ?string $event, int $pathCount, string $because, ?string $detail = null): void
    {
        $detail = $detail !== null ? $this->sentence($detail) : '';
        $this->recordReceipt($trigger, TriggerOutcome::Rejected, $event, $pathCount, $detail !== '' ? $detail : ucfirst($because) . '.');
        $this->eventRecorder->record(EventType::WebhookRejected, sprintf(
            'Trigger "%s" rejected a %s request because %s.%s',
            $trigger->name,
            $trigger->source === Trigger::SOURCE_SCRIPT ? 'script' : ConnectionTypeCatalog::label($trigger->source),
            $because,
            $detail !== '' ? ' ' . $detail : '',
        ));
    }

    /**
     * Logs a trigger's launch Result. A refusal the launch returns at warning drops to notice,
     * because the trigger's rejection is the refusal's one Events row and carries its reason.
     * An error keeps its level, since it is a fault rather than a refusal.
     *
     * @param Result<mixed> $result
     */
    private function logLaunch(Result $result): void
    {
        if ($result->isFailure() && $result->getLogLevel() === LogLevel::Warning) {
            $result = $result->withLogLevel(LogLevel::Notice);
        }
        $result->log($this->resultHandler, __METHOD__);
    }

    /** The text trimmed and ending in a full stop, so it reads as a sentence after another. */
    private function sentence(string $text): string
    {
        $text = trim($text);

        return $text === '' || preg_match('/[.!?]$/', $text) === 1 ? $text : $text . '.';
    }

    /** Counts a refused request that holds a token, as best-effort side work that never changes the answer. */
    private function countRefusal(int $triggerId, TriggerRefusalCause $cause): void
    {
        $this->triggerReceiptRepository->countRefusal($triggerId, $cause)->log($this->resultHandler, __METHOD__);
    }

    /** Ends the trigger's run of refused calls, as best-effort side work that never changes the answer. */
    private function recordAccepted(Request $request, Trigger $trigger): void
    {
        $this->triggerReceiptRepository->recordAccepted($trigger->id, $this->callerReader->read($request))->log($this->resultHandler, __METHOD__);
    }

    /** Writes one receipt, as best-effort side work that never changes the answer. */
    private function recordReceipt(Trigger $trigger, TriggerOutcome $outcome, ?string $event, int $pathCount, ?string $reason = null, ?int $jobId = null): void
    {
        $this->triggerReceiptRepository
            ->record($trigger->id, $outcome, $event, $pathCount, $reason, $jobId)
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * The trigger's presets, whose options may give a scan its scope, or none when they
     * cannot be read. The launch then reads them again and refuses on the same failure.
     *
     * @return list<TaskPreset>
     */
    private function scopePresets(Trigger $trigger): array
    {
        if ($trigger->presetIds === []) {
            return [];
        }
        $presets = $this->taskPresetRepository->getByIdsOrdered($trigger->presetIds, $trigger->taskKey)
            ->log($this->resultHandler, __METHOD__);

        return $presets->isSuccess() ? $presets->getValue() : [];
    }

    /**
     * Validates a connection test's task selection without launching work.
     *
     * @param list<int> $presetIds
     */
    private function webhookSelectionError(string $taskKey, array $presetIds): ?string
    {
        $selectedPresets = [];
        if ($presetIds !== []) {
            $presets = $this->taskPresetRepository->getByIdsOrdered($presetIds, $taskKey)
                ->log($this->resultHandler, __METHOD__);
            if ($presets->isFailure()) {
                return ReaderMessage::of($presets);
            }
            $selectedPresets = $presets->getValue();
            $taskKey = $selectedPresets[0]->taskKey;
        }
        $definition = $this->taskRegistry->get($taskKey);
        if ($definition === null) {
            return 'Unknown task key: ' . $taskKey;
        }
        $triggerRefusal = $definition->triggerRefusal();
        if ($triggerRefusal !== null) {
            return $triggerRefusal;
        }
        if ($taskKey !== $this->taskRegistry->keyFor(EditTracks::class) && count($presetIds) > 1) {
            return 'Generic tasks accept at most one preset.';
        }

        return TaskLaunchOptions::resolve($definition, $selectedPresets)->refusal;
    }

    /**
     * The options a trigger's run takes besides its presets. A trigger holds none of its own, so
     * only a trigger with no preset takes any: a default that changed after the version it was
     * saved in and that saved runs keep. See {@see SavedTaskOptions::forRun()}.
     *
     * @return array<string, mixed>
     */
    private function triggerOptions(Trigger $trigger): array
    {
        return $trigger->presetIds !== [] || $trigger->optionsVersion === null
            ? []
            : SavedTaskOptions::forRun($this->taskRegistry->get($trigger->taskKey), [], $trigger->optionsVersion);
    }
}
