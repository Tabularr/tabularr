<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Registry\ProviderAvailability;
use App\Core\Events\OutboxFlush;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Process\ProcessSwitch;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Notifications\Apprise\AppriseTargetSender;
use App\Notifications\ChatMessageChoices;
use App\Notifications\ChatNotificationFacts;
use App\Notifications\Discord\DiscordTargetSender;
use App\Notifications\NotificationConditions;
use App\Notifications\NotificationDelivery;
use App\Notifications\NotificationDeliveryRepository;
use App\Notifications\NotificationEvent;
use App\Notifications\NotificationEventType;
use App\Notifications\NotificationOutbox;
use App\Notifications\NotificationTarget;
use App\Notifications\NotificationTargetDescriptor;
use App\Notifications\NotificationTargetRepository;
use App\Notifications\NotificationTargetTypes;
use App\Notifications\Ntfy\NtfyTargetSender;
use App\Notifications\Script\ScriptTargetModule;
use App\Notifications\Script\ScriptTargetSender;
use App\Notifications\Webhook\WebhookSignature;
use App\Notifications\Webhook\WebhookTargetSender;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\CsrfService;
use App\Web\Services\Notifications\NotificationTargetForm;
use App\Web\Templating\ViewRenderer;

/**
 * The Notifications settings page, its delivery log and the JSON writes behind its dialog.
 *
 * The page holds no form. The dialog and the row actions write through
 * `/ui/settings/notifications*`, and `app/settings-notifications` then asks
 * {@see listPartial()} for the list again. A stored secret leaves the server only through
 * {@see reveal()}, one value per POST. A Script target is switched on with the fingerprint of
 * its file as it is then, which is the user's approval of that version, and switched off
 * without one.
 */
final class NotificationController
{
    /** The deliveries the log lists, newest first. */
    private const int LOG_ROWS = 50;

    /** The stored secrets a reveal may return, by the field name the dialog asks with. */
    private const array REVEALABLE = [
        WebhookTargetSender::SECRET_URL,
        WebhookTargetSender::SECRET_HEADERS,
        WebhookTargetSender::SECRET_SIGNING,
        NtfyTargetSender::SECRET_TOKEN,
    ];

    public function __construct(
        private readonly NotificationTargetRepository $targets,
        private readonly NotificationDeliveryRepository $deliveries,
        private readonly NotificationTargetTypes $types,
        private readonly NotificationTargetForm $form,
        private readonly NotificationOutbox $outbox,
        private readonly OutboxFlush $outboxFlush,
        private readonly TaskRegistry $taskRegistry,
        private readonly LibraryRepository $libraries,
        private readonly ViewRenderer $viewRenderer,
        private readonly CsrfService $csrfService,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly MercureSettings $mercureSettings,
        private readonly ScriptTargetSender $scripts,
        private readonly ProviderAvailability $providerAvailability,
    ) {}

    /** GET /settings/notifications renders the page with its list and the dialog. */
    public function index(Request $request): Response
    {
        $content = $this->viewRenderer->render('pages/settings/notifications.php', [
            ...$this->listData(),
            ...$this->dialogData(),
            'csrfToken'    => $this->csrfService->ensureSessionToken(),
        ]);

        return Response::html($this->viewRenderer->render('layout.php', [
            'pageTitle'   => 'Notifications',
            'activeNav'   => 'notifications',
            'contentHtml' => $content,
            'csrfToken'   => $this->csrfService->ensureSessionToken(),
            'mercureUrl'  => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem(), MercureTopics::notifications()]),
        ]));
    }

    /** GET /settings/notifications/list renders the list section again. */
    public function listPartial(Request $request): Response
    {
        return Response::html($this->viewRenderer->render('partials/settings/notifications/target-list.php', $this->listData()));
    }

    /** GET /settings/notifications/{id}/deliveries renders the target's newest deliveries. */
    public function deliveries(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $target = $this->targets->find($id)->log($this->resultHandler, __METHOD__);
        $found = $target->isSuccess() ? $target->getValue() : null;
        $rows = $found !== null ? $this->deliveries->listForTarget($id, self::LOG_ROWS)->log($this->resultHandler, __METHOD__) : null;

        return Response::html($this->viewRenderer->render('partials/settings/notifications/deliveries.php', [
            'target'     => $found,
            'deliveries' => $rows !== null && $rows->isSuccess() ? $rows->getValue() : [],
            'error'      => match (true) {
                $target->isFailure() => ReaderMessage::of($target),
                $found === null => 'This target no longer exists.',
                $rows !== null && $rows->isFailure() => ReaderMessage::of($rows),
                default => '',
            },
        ]));
    }

    /** POST /ui/settings/notifications stores a new, enabled target and answers its id. */
    public function create(Request $request): Response
    {
        $draft = $this->form->read($request, null)->log($this->resultHandler, __METHOD__);
        if ($draft->isFailure()) {
            return $this->writeRefusal('create', $draft);
        }
        $fields = $draft->getValue();
        $sha256 = null;
        if ($fields->kind === ScriptTargetModule::KIND) {
            $fingerprint = $this->scriptFingerprint($fields->name, $fields->scriptName);
            if ($fingerprint->isFailure()) {
                return $this->writeRefusal('create', $fingerprint);
            }
            $sha256 = $fingerprint->getValue();
        }
        $created = $this->targets
            ->create($fields->name, $fields->kind, true, $fields->settings, $fields->secrets, $fields->pathMappings, $fields->scriptName, $sha256)
            ->log($this->resultHandler, __METHOD__);
        if ($created->isFailure()) {
            return $this->writeRefusal('create', $created);
        }
        $id = $created->getValue();
        $subscribed = $this->targets->replaceSubscriptions($id, $fields->subscriptions)->log($this->resultHandler, __METHOD__);
        if ($subscribed->isFailure()) {
            return $this->writeRefusal('create id=' . $id, $subscribed);
        }

        return ApiResponder::ok(['id' => $id], 201);
    }

    /** POST /ui/settings/notifications/{id} replaces a target's fields and events, keeping its switch. */
    public function update(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $stored = $this->stored($id);
        if ($stored->isFailure()) {
            return $this->writeRefusal('update id=' . $id, $stored);
        }
        $draft = $this->form->read($request, $stored->getValue())->log($this->resultHandler, __METHOD__);
        if ($draft->isFailure()) {
            return $this->writeRefusal('update id=' . $id, $draft);
        }
        $fields = $draft->getValue();
        $updated = $this->targets
            ->update($id, $fields->name, $fields->settings, $fields->secrets, $fields->pathMappings)
            ->log($this->resultHandler, __METHOD__);
        if ($updated->isFailure()) {
            return $this->writeRefusal('update id=' . $id, $updated);
        }
        $script = $this->replaceScript($stored->getValue(), $fields->scriptName);
        if ($script->isFailure()) {
            return $this->writeRefusal('update id=' . $id, $script);
        }
        $subscribed = $this->targets->replaceSubscriptions($id, $fields->subscriptions)->log($this->resultHandler, __METHOD__);
        if ($subscribed->isFailure()) {
            return $this->writeRefusal('update id=' . $id, $subscribed);
        }

        return ApiResponder::ok(['id' => $id]);
    }

    /** POST /ui/settings/notifications/{id}/enabled switches a target on or off. */
    public function setEnabled(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $enabled = $request->getBoolInput('enabled');
        $stored = $this->stored($id);
        if ($stored->isFailure()) {
            return $this->writeRefusal('setEnabled id=' . $id, $stored);
        }
        $target = $stored->getValue();
        if ($enabled) {
            $problem = $this->problem($target);
            if ($problem !== '') {
                $this->logger->notice('setEnabled id=' . $id . ' refused: ' . $problem, LogCategory::forClass(self::class));
                return ApiResponder::error($problem, 400, 'validation_error');
            }
        }
        if ($target->kind === ScriptTargetModule::KIND) {
            $sha256 = null;
            if ($enabled) {
                $fingerprint = $this->scriptFingerprint($target->name, $target->scriptName);
                if ($fingerprint->isFailure()) {
                    return $this->writeRefusal('setEnabled id=' . $id, $fingerprint);
                }
                $sha256 = $fingerprint->getValue();
            }
            $written = $this->targets->setScriptEnabled($id, $enabled, $sha256)->log($this->resultHandler, __METHOD__);
        } else {
            $written = $this->targets->setEnabled($id, $enabled)->log($this->resultHandler, __METHOD__);
        }
        if ($written->isFailure()) {
            return $this->writeRefusal('setEnabled id=' . $id, $written);
        }

        return ApiResponder::ok(['id' => $id, 'enabled' => $enabled]);
    }

    /** POST /ui/settings/notifications/{id}/delete deletes a target, its events and its log. */
    public function delete(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $deleted = $this->targets->delete($id)->log($this->resultHandler, __METHOD__);
        if ($deleted->isFailure()) {
            return $this->writeRefusal('delete id=' . $id, $deleted);
        }
        $this->deliveries->deleteForTarget($id)->log($this->resultHandler, __METHOD__);

        return ApiResponder::ok(['id' => $id, 'deleted' => true]);
    }

    /**
     * POST /ui/settings/notifications/{id}/test writes a `test` delivery for the stored target
     * and starts the sender. It answers the event id at once, and the result arrives as a
     * `notification.delivered` event naming it.
     */
    public function test(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $stored = $this->stored($id);
        if ($stored->isFailure()) {
            return $this->writeRefusal('test id=' . $id, $stored);
        }
        $target = $stored->getValue();
        $problem = $this->problem($target);
        if ($problem !== '') {
            $this->logger->notice('test id=' . $id . ' refused: ' . $problem, LogCategory::forClass(self::class));
            return ApiResponder::error($problem, 400, 'validation_error');
        }
        if (!$target->isEnabled) {
            $this->logger->notice('test id=' . $id . ' refused: the target is switched off', LogCategory::forClass(self::class));
            return ApiResponder::error('Switch the target on to test it.', 400, 'validation_error');
        }
        if (ProcessSwitch::Jobs->isOff()) {
            $this->logger->notice('test id=' . $id . ' refused: ' . ProcessSwitch::Jobs->refusal(), LogCategory::forClass(self::class));
            return ApiResponder::error(ProcessSwitch::Jobs->refusal(), 400, 'validation_error');
        }

        $event = NotificationEvent::test($target->id, $target->name);
        $this->outbox->raise($event);
        $this->outboxFlush->flush();

        return ApiResponder::ok(['id' => $id, 'eventId' => $event->id], 202);
    }

    /** POST /ui/settings/notifications/{id}/reveal answers one stored secret the dialog names. */
    public function reveal(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $field = $request->getStringInput('field');
        if (!in_array($field, self::REVEALABLE, true)) {
            $this->logger->notice('reveal id=' . $id . ' refused an unknown field', LogCategory::forClass(self::class));
            return ApiResponder::error('That field holds no stored value.', 400, 'validation_error');
        }
        $stored = $this->stored($id);
        if ($stored->isFailure()) {
            return $this->writeRefusal('reveal id=' . $id, $stored);
        }
        $value = $stored->getValue()->secrets[$field] ?? '';

        return ApiResponder::ok([
            'id'    => $id,
            'field' => $field,
            'value' => is_array($value) ? NotificationTargetForm::headersText($value) : (is_string($value) ? $value : ''),
        ]);
    }

    /**
     * POST /ui/settings/notifications/{id}/signing-secret replaces a webhook's signing secret
     * and answers the new one, which every receiver must then be given.
     */
    public function regenerateSigningSecret(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $stored = $this->stored($id);
        if ($stored->isFailure()) {
            return $this->writeRefusal('regenerateSigningSecret id=' . $id, $stored);
        }
        $minted = WebhookSignature::mintSecret();
        $secrets = [...$stored->getValue()->secrets, WebhookTargetSender::SECRET_SIGNING => $minted];
        $written = $this->targets->replaceSecrets($id, $secrets)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return $this->writeRefusal('regenerateSigningSecret id=' . $id, $written);
        }

        return ApiResponder::ok(['id' => $id, 'field' => WebhookTargetSender::SECRET_SIGNING, 'value' => $minted]);
    }

    /** @return Result<NotificationTarget> */
    private function stored(int $id): Result
    {
        $found = $this->targets->find($id)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return $found;
        }
        $target = $found->getValue();
        if ($target === null) {
            return Result::fileNotFoundFailure('Notification target not found: ' . $id);
        }

        return Result::successWithObject($target, 'Notification target read.');
    }

    /**
     * The fingerprint of the script a target is about to run, as switching it on approves it.
     *
     * @return Result<string>
     */
    private function scriptFingerprint(string $name, ?string $scriptName): Result
    {
        $probe = new NotificationTarget(0, $name, ScriptTargetModule::KIND, true, [], [], [], $scriptName, null, '', '');

        return $this->scripts->fingerprint($probe)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Stores the file an edited Script target runs. A new file is approved at once on a target
     * that is on, and a target that is off keeps no approval for it.
     *
     * @return Result<null>
     */
    private function replaceScript(NotificationTarget $stored, ?string $scriptName): Result
    {
        if ($stored->kind !== ScriptTargetModule::KIND || $scriptName === $stored->scriptName) {
            return Result::success();
        }
        $sha256 = null;
        if ($stored->isEnabled) {
            $fingerprint = $this->scriptFingerprint($stored->name, $scriptName);
            if ($fingerprint->isFailure()) {
                return $fingerprint;
            }
            $sha256 = $fingerprint->getValue();
        }

        return $this->targets->replaceScript($stored->id, $scriptName, $sha256)->log($this->resultHandler, __METHOD__);
    }

    /**
     * What the list says is wrong with a target: a script that changed, or why it cannot be
     * sent, or ''.
     */
    private function listProblem(NotificationTarget $target): string
    {
        if ($target->isOffForChangedScript()) {
            return 'Switched off because ' . $target->scriptName . ' changed. Switch it on to run the new version.';
        }
        if ($target->kind === ScriptTargetModule::KIND && $this->scripts->hasChanged($target)) {
            return $target->scriptName . ' changed since the target was switched on. Switch it off and on again to run the new version.';
        }

        return $this->problem($target);
    }

    /** Why a stored target cannot be sent, or '' when it can. */
    private function problem(NotificationTarget $target): string
    {
        $sender = $this->types->sender($target->kind);
        if ($sender === null) {
            return 'Cannot send. No target type named "' . $target->kind . '" is installed.';
        }
        $refusal = $sender->refusal($target);

        return $refusal === null ? '' : 'Cannot send. ' . $refusal;
    }

    /**
     * Answers a refused write: 400 for an invalid field, 404 for a missing target and 500 for
     * a database failure.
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
            $this->logger->notice($operation . ' found no target: ' . $result->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error('This target no longer exists.', 404, 'not_found');
        }
        $this->logger->error($operation . ' failed: ' . $result->getMessage(), LogCategory::forClass(self::class));

        return ApiResponder::error(ReaderMessage::of($result), 500, 'notification_write_failed');
    }

    /**
     * The list section's rows and read failure, which the page includes it with too.
     *
     * @return array{rows: list<array{target: NotificationTarget, typeName: string, type: ?NotificationTargetDescriptor, events: list<string>, problem: string, latest: ?NotificationDelivery, dialog: array<string, mixed>}>, error: string}
     */
    private function listData(): array
    {
        $targets = $this->targets->all()->log($this->resultHandler, __METHOD__);
        if ($targets->isFailure()) {
            return ['rows' => [], 'error' => ReaderMessage::of($targets)];
        }
        $subscriptions = $this->targets->subscriptionsByTarget()->log($this->resultHandler, __METHOD__);
        $latest = $this->deliveries->latestByTarget()->log($this->resultHandler, __METHOD__);
        $byTarget = $subscriptions->isSuccess() ? $subscriptions->getValue() : [];

        $rows = [];
        foreach ($targets->getValue() as $target) {
            $events = $byTarget[$target->id] ?? [];
            $descriptor = $this->types->find($target->kind);
            $rows[] = [
                'target'   => $target,
                'typeName' => $descriptor !== null ? $descriptor->name : $target->kind,
                'type'     => $descriptor,
                'events'   => self::eventNames(array_keys($events)),
                'problem'  => $this->listProblem($target),
                'latest'   => $latest->isSuccess() ? ($latest->getValue()[$target->id] ?? null) : null,
                'dialog'   => [
                    'id'           => $target->id,
                    'name'         => $target->name,
                    'kind'         => $target->kind,
                    'enabled'      => $target->isEnabled,
                    'pathMappings' => $target->pathMappings,
                    'events'       => (object) $events,
                    'script'       => $target->scriptName ?? '',
                    'timeLimit'    => $this->scripts->timeLimitSeconds($target),
                    'tag'          => AppriseTargetSender::tag($target),
                    'postAs'       => DiscordTargetSender::postAs($target),
                    'messages'     => (object) (is_array($target->settings[ChatMessageChoices::SETTING] ?? null) ? $target->settings[ChatMessageChoices::SETTING] : []),
                    'stored'       => [
                        'url'     => is_string($target->secrets[WebhookTargetSender::SECRET_URL] ?? null) && $target->secrets[WebhookTargetSender::SECRET_URL] !== '',
                        'headers' => is_array($target->secrets[WebhookTargetSender::SECRET_HEADERS] ?? null) && $target->secrets[WebhookTargetSender::SECRET_HEADERS] !== [],
                        'token'   => is_string($target->secrets[NtfyTargetSender::SECRET_TOKEN] ?? null) && $target->secrets[NtfyTargetSender::SECRET_TOKEN] !== '',
                    ],
                ],
            ];
        }

        $error = match (true) {
            $subscriptions->isFailure() => ReaderMessage::of($subscriptions),
            $latest->isFailure() => ReaderMessage::of($latest),
            default => '',
        };

        return ['rows' => $rows, 'error' => $error];
    }

    /**
     * The option names of the event kinds a target subscribes to, in the catalog's order.
     *
     * @param list<string> $kinds
     * @return list<string>
     */
    private static function eventNames(array $kinds): array
    {
        $names = [];
        foreach (NotificationEventType::subscribable() as $type) {
            if (in_array($type->value, $kinds, true)) {
                $names[] = (string) $type->optionName();
            }
        }

        return $names;
    }

    /**
     * What the dialog offers: the target types by group, the scripts folder's path and files,
     * the events with their conditions' defaults, and the tasks, libraries and change kinds a
     * condition can name.
     *
     * @return array<string, mixed>
     */
    private function dialogData(): array
    {
        $tasks = [];
        foreach ($this->taskRegistry->all() as $definition) {
            $tasks[] = [
                'value'  => $definition->getKey(),
                'label'  => $definition->getLabel(),
                'system' => $definition->isSystemTask(),
            ];
        }
        usort($tasks, static fn(array $a, array $b): int => ($a['system'] <=> $b['system']) ?: strcasecmp($a['label'], $b['label']));

        $libraries = [];
        foreach ($this->libraries->loadNameMap() as $libraryId => $libraryName) {
            $libraries[] = ['value' => (string) $libraryId, 'label' => $libraryName];
        }
        usort($libraries, static fn(array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        $events = [];
        foreach (NotificationEventType::subscribable() as $type) {
            $facts = [];
            foreach (ChatNotificationFacts::FACTS[$type->value] ?? [] as $name => $label) {
                $facts[] = ['name' => $name, 'label' => $label];
            }
            $need = $type->connectionNeed();
            $events[] = [
                'value'    => $type->value,
                'label'    => (string) $type->optionName(),
                'defaults' => (object) NotificationConditions::defaults($type),
                'facts'    => $facts,
                'names'    => ChatMessageChoices::names($type),
                'needs'    => $need === null ? '' : $this->providerAvailability->unmetSentence($need),
            ];
        }

        $changes = [];
        foreach (NotificationConditions::CHANGE_KINDS as $kind) {
            $changes[] = ['value' => $kind, 'label' => NotificationConditions::changeLabel($kind)];
        }

        return [
            'targetTypes' => $this->types->all(),
            'scriptFolder' => $this->types->find(ScriptTargetModule::KIND) === null ? null : [
                'path'  => $this->scripts->folder()->path(),
                'names' => $this->scripts->folder()->names(),
            ],
            'eventOptions' => $events,
            'conditionOptions' => [
                'tasks'     => $tasks,
                'libraries' => $libraries,
                'changes'   => $changes,
            ],
        ];
    }
}
