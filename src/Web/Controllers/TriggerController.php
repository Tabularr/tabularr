<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Auth\ApiToken;
use App\Auth\ApiTokenRepository;
use App\Auth\ApiTokenService;
use App\Core\AppAddress;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerWebhookReaders;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskLaunchOptions;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Triggers\Trigger;
use App\Tasks\Triggers\TriggerReceipt;
use App\Tasks\Triggers\TriggerReceiptRepository;
use App\Tasks\Triggers\TriggerRepository;
use App\Tasks\Triggers\TriggerTaskRefusal;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\TaskPresetMenuOption;
use App\Web\Presenters\TriggerSources;
use App\Web\Routing\HookRoutes;
use App\Web\Security\CsrfService;
use App\Web\Security\PlainHttpVisitor;
use App\Web\Services\MediaManagerTriggerWebhook;
use App\Web\Services\SubtitleManagerTriggerWebhook;
use App\Web\Templating\ViewRenderer;

/**
 * The Triggers settings page, its activity view and the JSON writes behind its wizard.
 *
 * The page holds no form. The wizard and the row actions write through
 * `/ui/settings/triggers*`, and `app/settings-triggers` then asks {@see listPartial()} for
 * the list again. Every write goes through {@see TriggerRepository}, which validates it.
 */
final class TriggerController
{
    /** The receipts the activity view lists, newest first. */
    private const int ACTIVITY_ROWS = 50;

    public function __construct(
        private readonly TriggerRepository          $triggerRepository,
        private readonly TriggerReceiptRepository   $receiptRepository,
        private readonly TaskRegistry               $taskRegistry,
        private readonly TaskPresetRepository       $taskPresetRepository,
        private readonly ApiTokenRepository         $apiTokenRepository,
        private readonly MediaManagerWebhookReaders $webhookReaders,
        private readonly ViewRenderer               $viewRenderer,
        private readonly CsrfService                $csrfService,
        private readonly ResultHandler              $resultHandler,
        private readonly LoggerInterface            $logger,
        private readonly MercureSettings            $mercureSettings,
        private readonly SubtitleManagerTriggerWebhook $subtitleWebhook,
        private readonly MediaManagerTriggerWebhook $appWebhook,
        private readonly AppAddress                 $appAddress,
        private readonly PlainHttpVisitor           $plainHttpVisitor,
    ) {}

    /** GET /settings/triggers renders the page with its list and the wizard. */
    public function index(Request $request): Response
    {
        $content = $this->viewRenderer->render('pages/settings/triggers.php', [
            ...$this->listData(),
            ...$this->wizardData(),
            // Every trigger URL the wizard shows starts with the address the apps call.
            'appAddress' => $this->appAddress->forApps($this->plainHttpVisitor->browserAddress($request)),
        ]);

        return Response::html($this->viewRenderer->render('layout.php', [
            'pageTitle'   => 'Triggers',
            'activeNav'   => 'triggers',
            'contentHtml' => $content,
            'csrfToken'   => $this->csrfService->ensureSessionToken(),
            'mercureUrl'  => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]));
    }

    /** GET /settings/triggers/list renders the list section again. */
    public function listPartial(Request $request): Response
    {
        return Response::html($this->viewRenderer->render('partials/settings/triggers/trigger-list.php', $this->listData()));
    }

    /** GET /settings/triggers/{id}/activity renders the trigger's newest receipts. */
    public function activity(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $trigger = $this->triggerRepository->getById($id)->log($this->resultHandler, __METHOD__);
        $receipts = $trigger->isSuccess()
            ? $this->receiptRepository->listForTrigger($id, self::ACTIVITY_ROWS)->log($this->resultHandler, __METHOD__)
            : null;

        return Response::html($this->viewRenderer->render('partials/settings/triggers/activity.php', [
            'trigger'  => $trigger->isSuccess() ? $trigger->getValue() : null,
            'receipts' => $receipts !== null && $receipts->isSuccess() ? $receipts->getValue() : [],
            'error'    => $trigger->isFailure()
                ? 'This trigger no longer exists.'
                : ($receipts !== null && $receipts->isFailure() ? ReaderMessage::of($receipts) : ''),
        ]));
    }

    /** POST /ui/settings/triggers stores a new, enabled trigger and answers its id. */
    public function create(Request $request): Response
    {
        $fields = $this->readFields($request);
        $created = $this->triggerRepository
            ->create($fields['name'], $fields['source'], $fields['taskKey'], $fields['presetIds'], $fields['tokenId'], true)
            ->log($this->resultHandler, __METHOD__);
        if ($created->isFailure()) {
            return $this->writeRefusal('create', $created);
        }

        return ApiResponder::ok(['id' => $created->getValue(), 'uid' => $this->uidOf($created->getValue())], 201);
    }

    /**
     * POST /ui/settings/triggers/{id}/url-copied records that the trigger's app holds its current
     * URL, so the row stops naming the old one.
     */
    public function urlCopied(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $written = $this->triggerRepository->forgetRetiredHookPath($id)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return $this->writeRefusal('urlCopied id=' . $id, $written);
        }

        return ApiResponder::ok(['id' => $id]);
    }

    /** The uid of a trigger just written, which the wizard builds its URL from, or '' when it cannot be read. */
    private function uidOf(int $id): string
    {
        $found = $this->triggerRepository->getById($id)->log($this->resultHandler, __METHOD__);

        return $found->isSuccess() ? $found->getValue()->uid : '';
    }

    /** POST /ui/settings/triggers/{id} replaces a trigger's fields, keeping whether it is enabled. */
    public function update(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $fields = $this->readFields($request);
        $updated = $this->triggerRepository
            ->update($id, $fields['name'], $fields['source'], $fields['taskKey'], $fields['presetIds'], $fields['tokenId'])
            ->log($this->resultHandler, __METHOD__);
        if ($updated->isFailure()) {
            return $this->writeRefusal('update id=' . $id, $updated);
        }

        return ApiResponder::ok(['id' => $id, 'uid' => $this->uidOf($id)]);
    }

    /**
     * POST /ui/settings/triggers/{id}/subtitle-manager-webhook saves a Bazarr trigger's URL and
     * token in the webhook of the Bazarr connection the body names. While that webhook calls
     * another address and the body does not say `replace`, it answers that address and writes
     * nothing, so the wizard asks the person first.
     */
    public function writeSubtitleManagerWebhook(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $written = $this->subtitleWebhook->write(
            $id,
            Cast::toString($request->getBodyParam('connection', '')),
            Cast::toString($request->getBodyParam('url', '')),
            (bool) $request->getBodyParam('replace', false),
        )->log($this->resultHandler, __METHOD__);
        if ($written->isFailure() && !$written->isInvalidArgumentFailure()) {
            return ApiResponder::error(ReaderMessage::of($written), 502, 'service_unanswered');
        }
        if ($written->isFailure()) {
            return $this->writeRefusal('writeSubtitleManagerWebhook id=' . $id, $written);
        }

        return ApiResponder::ok($written->getValue());
    }

    /**
     * POST /ui/settings/triggers/{id}/app-webhook/check asks each connection of a Sonarr, Radarr, or
     * Lidarr trigger's app whether it reaches Tabularr at the address the trigger's URL starts with,
     * and whether it holds the webhook Tabularr added for the trigger.
     */
    public function checkAppWebhook(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $checked = $this->appWebhook->check($id, $this->plainHttpVisitor->browserAddress($request))->log($this->resultHandler, __METHOD__);
        if ($checked->isFailure()) {
            return $this->writeRefusal('checkAppWebhook id=' . $id, $checked);
        }

        return ApiResponder::ok($checked->getValue());
    }

    /**
     * POST /ui/settings/triggers/{id}/app-webhook adds the trigger's own webhook to each connection
     * the body's `connections` names, and answers a line for each.
     */
    public function addAppWebhook(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $raw = $request->getBodyParam('connections', []);
        $connections = [];
        foreach (is_array($raw) ? $raw : [$raw] as $value) {
            $connection = trim(Cast::toString($value));
            if ($connection !== '' && !in_array($connection, $connections, true)) {
                $connections[] = $connection;
            }
        }
        $added = $this->appWebhook->add($id, $connections, $this->plainHttpVisitor->browserAddress($request))->log($this->resultHandler, __METHOD__);
        if ($added->isFailure()) {
            return $this->writeRefusal('addAppWebhook id=' . $id, $added);
        }

        return ApiResponder::ok($added->getValue());
    }

    /** POST /ui/settings/triggers/{id}/enabled turns a trigger on or off. */
    public function setEnabled(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $enabled = $request->getBoolInput('enabled');
        $written = $this->triggerRepository->setEnabled($id, $enabled)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return $this->writeRefusal('setEnabled id=' . $id, $written);
        }

        return ApiResponder::ok(['id' => $id, 'enabled' => $enabled]);
    }

    /**
     * POST /ui/settings/triggers/{id}/delete deletes a trigger and its activity, then removes each
     * webhook Tabularr added for it from Sonarr, Radarr, or Lidarr, and answers a line for each
     * removal and for each app that did not answer, whose webhook stays until a person removes it.
     * Bazarr's one webhook is left as it is, so a line says when it still calls the deleted trigger.
     */
    public function delete(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $found = $this->triggerRepository->getById($id)->log($this->resultHandler, __METHOD__);
        $deleted = $this->triggerRepository->delete($id)->log($this->resultHandler, __METHOD__);
        if ($deleted->isFailure()) {
            return $this->writeRefusal('delete id=' . $id, $deleted);
        }
        $webhooks = $found->isSuccess() ? [...$this->appWebhook->removeFor($found->getValue()), ...$this->subtitleWebhook->linesAfterDelete($found->getValue())] : [];

        return ApiResponder::ok(['id' => $id, 'deleted' => true, 'webhooks' => $webhooks]);
    }

    /**
     * The fields the wizard posts. A token id below 1 is no token.
     *
     * @return array{name: string, source: string, taskKey: string, presetIds: list<int>, tokenId: ?int}
     */
    private function readFields(Request $request): array
    {
        $presetIds = [];
        $raw = $request->getBodyParam('preset_ids', []);
        foreach (is_array($raw) ? $raw : [$raw] as $value) {
            $presetId = Cast::toInt($value);
            if ($presetId > 0 && !in_array($presetId, $presetIds, true)) {
                $presetIds[] = $presetId;
            }
        }
        $tokenId = $request->getIntInput('token_id');

        return [
            'name'      => trim($request->getStringInput('name')),
            'source'    => trim($request->getStringInput('source')),
            'taskKey'   => trim($request->getStringInput('task_key')),
            'presetIds' => $presetIds,
            'tokenId'   => $tokenId > 0 ? $tokenId : null,
        ];
    }

    /**
     * Answers a refused write: 400 for an invalid field, 404 for a missing trigger and 500
     * for a database failure.
     *
     * @param Result<mixed> $result
     */
    private function writeRefusal(string $operation, Result $result): Response
    {
        if ($result->isInvalidArgumentFailure()) {
            $this->logger->notice($operation . ' refused: ' . $result->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error(ReaderMessage::of($result), 400, 'validation_error');
        }
        if ($result->isFileNotFoundFailure()) {
            $this->logger->notice($operation . ' found no trigger: ' . $result->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error('This trigger no longer exists.', 404, 'not_found');
        }
        $this->logger->error($operation . ' failed: ' . $result->getMessage(), LogCategory::forClass(self::class));

        return ApiResponder::error(ReaderMessage::of($result), 500, 'trigger_write_failed');
    }

    /**
     * The list section's rows and read failure, which the page includes it with too.
     *
     * A trigger whose task a trigger can no longer start shows as off with the reason, whatever
     * its stored switch says, and its row names no other problem.
     *
     * @return array{rows: list<array{trigger: Trigger, sourceLabel: string, taskLabel: string, presetNames: list<string>, removesTracks: bool, offReason: string, tokenProblem: string, optionProblem: string, latest: ?TriggerReceipt}>, error: string}
     */
    private function listData(): array
    {
        $triggers = $this->triggerRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($triggers->isFailure()) {
            return ['rows' => [], 'error' => ReaderMessage::of($triggers)];
        }
        $latest = $this->receiptRepository->latestByTrigger()->log($this->resultHandler, __METHOD__);
        $presets = $this->presetsById();
        $tokens = $this->tokensById();

        $rows = [];
        foreach ($triggers->getValue() as $trigger) {
            $offReason = TriggerTaskRefusal::forTask($this->taskRegistry, $trigger->taskKey);
            $rows[] = [
                'trigger'      => $trigger,
                'sourceLabel'  => TriggerSources::label($trigger->source),
                'taskLabel'    => $this->taskRegistry->labelFor($trigger->taskKey),
                'removesTracks' => array_any($trigger->presetIds, static fn(int $id): bool => isset($presets[$id]) && $presets[$id]->removesTracks()),
                'presetNames'  => array_map(static fn(int $id): string => $presets[$id]->presetName ?? ('#' . $id), $trigger->presetIds),
                'offReason'    => $offReason,
                'tokenProblem' => $offReason === '' ? $this->tokenProblem($trigger, $tokens) : '',
                'optionProblem' => $offReason === '' ? $this->optionProblem($trigger, $presets) : '',
                'latest'       => $latest->isSuccess() ? ($latest->getValue()[$trigger->id] ?? null) : null,
            ];
        }

        return ['rows' => $rows, 'error' => $latest->isFailure() ? ReaderMessage::of($latest) : ''];
    }

    /**
     * Why the trigger cannot fire for want of a token, or '' when its token is usable.
     *
     * The token's own row decides, because a request with a revoked, expired or deleted
     * token answers 401 before the trigger is read, and the trigger keeps only its refusal.
     *
     * @param array<int, ApiToken> $tokens
     */
    private function tokenProblem(Trigger $trigger, array $tokens): string
    {
        $token = $trigger->tokenId === null ? null : ($tokens[$trigger->tokenId] ?? null);
        if ($token === null) {
            return 'Needs a token. Edit it to choose one.';
        }
        if ($token->isRevoked()) {
            return 'Needs a token. Its token "' . $token->label . '" is revoked.';
        }
        if ($token->isExpired()) {
            return 'Needs a token. Its token "' . $token->label . '" expired.';
        }
        if (!$token->hasScope(ApiTokenService::SCOPE_TRIGGERS_FIRE)) {
            return 'Needs a token. Its token "' . $token->label . '" may not fire triggers.';
        }

        return '';
    }

    /**
     * Rechecks current presets and task requirements for each rendered trigger that is not off
     * because of its task, whose row says why it is off instead.
     * @param array<int, TaskPreset> $presets
     */
    private function optionProblem(Trigger $trigger, array $presets): string
    {
        $definition = $this->taskRegistry->get($trigger->taskKey);
        if ($definition === null) {
            return 'Cannot run. Its task no longer exists.';
        }
        if (!$definition->isTaskPickerEligible()) {
            return 'Cannot run. A trigger cannot start ' . $definition->getLabel() . '.';
        }
        $selected = [];
        foreach ($trigger->presetIds as $id) {
            if (!isset($presets[$id])) {
                return 'Cannot run. Preset not found: ' . $id . '.';
            }
            $selected[] = $presets[$id];
        }
        $refusal = TaskLaunchOptions::resolve($definition, $selected)->refusal ?? TriggerTaskRefusal::ofOptions($definition, $selected);

        return $refusal === '' ? '' : 'Cannot run. ' . $refusal;
    }

    /** @return array<int, TaskPreset> */
    private function presetsById(): array
    {
        $presets = $this->taskPresetRepository->listAll()->log($this->resultHandler, __METHOD__);
        $byId = [];
        foreach ($presets->isSuccess() ? $presets->getValue() : [] as $preset) {
            $byId[$preset->id] = $preset;
        }

        return $byId;
    }

    /**
     * Every token a person created, by id. An internal token is the app's own plumbing.
     *
     * @return array<int, ApiToken>
     */
    private function tokensById(): array
    {
        $tokens = $this->apiTokenRepository->listAll()->log($this->resultHandler, __METHOD__);
        $byId = [];
        foreach ($tokens->isSuccess() ? $tokens->getValue() : [] as $token) {
            if (!$token->isInternal()) {
                $byId[$token->id] = $token;
            }
        }

        return $byId;
    }

    /**
     * What the wizard offers: the sources, the tasks, the presets and the tokens.
     *
     * @return array<string, mixed>
     */
    private function wizardData(): array
    {
        // The tasks a trigger may start, which are the tasks Run Task offers less those that
        // need a person's judgment of each file, undo a person's choice, or need their own
        // dialog, by label, with the system tasks after the rest.
        $tasks = [];
        foreach ($this->taskRegistry->all() as $definition) {
            if ($definition->triggerRefusal() === null) {
                $tasks[] = [
                    'key'    => $definition->getKey(),
                    'handle' => $definition->handle(),
                    'label'  => $definition->getLabel(),
                    'system' => $definition->isSystemTask(),
                    // Words the task list's search matches beside the name, which nobody sees.
                    'search_terms' => $definition->searchTerms(),
                ];
            }
        }
        usort($tasks, static fn(array $a, array $b): int => ($a['system'] <=> $b['system']) ?: strcasecmp($a['label'], $b['label']));

        $presets = [];
        $presetsResult = $this->taskPresetRepository->listAll()->log($this->resultHandler, __METHOD__);
        foreach ($presetsResult->isSuccess() ? $presetsResult->getValue() : [] as $preset) {
            $presets[] = ['id' => $preset->id, 'preset_name' => $preset->presetName, 'task_key' => $preset->taskKey, 'menu' => TaskPresetMenuOption::of($preset)];
        }

        return [
            'tokens'         => array_values($this->tokensById()),
            'webhookReaders' => $this->webhookReaders,
            'tasks'          => $tasks,
            'presets'        => $presets,
            'hooksBasePath'  => rtrim(HookRoutes::PREFIX, '/'),
            'subtitleManagers' => $this->subtitleWebhook->connections(),
            'appConnections' => $this->appWebhook->connectionsBySource(),
        ];
    }
}
