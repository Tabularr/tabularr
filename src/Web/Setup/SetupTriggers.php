<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Auth\ApiTokenRepository;
use App\Auth\ApiTokenService;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Config\Writing\ConfigJsonStore;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionTypes;
use App\Core\AppAddress;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerWebhookReaders;
use App\MediaManager\MediaManagerWebhookSetups;
use App\MediaManager\Models\MediaManagerWebhook;
use App\MediaManager\Models\MediaManagerWebhookSaveFailure;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerWebhookSetups;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Triggers\Trigger;
use App\Tasks\Triggers\TriggerHookPath;
use App\Tasks\Triggers\TriggerRepository;
use App\Tasks\Triggers\TriggerTaskRefusal;
use App\Web\Http\RequestTimeLimit;
use App\Web\Routing\HookRoutes;

/**
 * The triggers half of Setup's Automation step: Tabularr Address, its check, and a trigger with the
 * webhook that calls it for each connected Sonarr, Radarr, and Lidarr, and for each Bazarr.
 *
 * A media manager gets a webhook named {@see WEBHOOK_NAME} beside any others it holds, through
 * {@see MediaManagerWebhookSetups}. A subtitle manager such as Bazarr holds one webhook address
 * only, which {@see SubtitleManagerWebhookSetups} writes, so an address there that is not one of
 * Tabularr's triggers is replaced only when the person said yes to replacing it. The subtitle
 * manager sends no check message to an address it has not saved, so before Save writes its webhook,
 * Tabularr posts a check code to the address itself and writes the webhook only once its own hook
 * received the code.
 *
 * Nothing is written before Save. The check sends each app's own test message to
 * `/hooks/check`, which stores nothing anywhere. Save writes Tabularr Address as Settings → General
 * does, then for each checked app mints a token, creates or updates the trigger, and adds the
 * webhook in the app through {@see MediaManagerWebhookSetups}. The token travels in the
 * webhook's Authorization header, never in its URL.
 *
 * A trigger Setup made holds its connection's id, so a rename of the connection or of the
 * trigger loses neither it nor its webhook. An app is set up while its webhook named
 * {@see WEBHOOK_NAME} calls that trigger. With no such trigger, one that has the name Setup
 * gives its own stands in until the app is checked, and reads as not set up while the webhook
 * does not call it. A webhook of that name that calls anything else is never rewritten.
 */
final readonly class SetupTriggers
{
    /** The name of the Webhook connection Setup adds in each app. */
    public const string WEBHOOK_NAME = 'Tabularr';

    /** How far a new trigger's name is numbered before the save is left to refuse it. */
    private const int MOST_NUMBERED_NAMES = 99;

    /** The task a Setup trigger runs on each file the app hands over. */
    private const string TRIGGER_TASK = 'scan';

    /**
     * The shortest time limit one app's step runs under, in seconds: the longest its waits can take,
     * with 15 seconds for Tabularr's own work. Moving a webhook to a new port waits longest in Sonarr,
     * Radarr, or Lidarr, because it reads the webhook the app holds before it sets the webhook up
     * again, and setting it up reads the app's webhooks and its webhook template, sends the check
     * whose test the app sends with the check code, reads the webhooks and the template once more, and
     * writes the webhook, whose test the app sends with the token. That is five reads and two tests,
     * 105 seconds. Bazarr's step waits less, for a read and a write of Bazarr with Tabularr's own check
     * of the address between them. A shorter configured limit, which the setting allows down to 30,
     * would end the request inside an app.
     */
    public const int APP_STEP_SECONDS = 5 * SettingsRegistry::INTERACTIVE_PROBE_TIMEOUT_SECONDS + SettingsRegistry::SERVARR_WEBHOOK_TEST_TIMEOUT_SECONDS
        + SettingsRegistry::SERVARR_WEBHOOK_TEST_TIMEOUT_SECONDS + 15;

    public function __construct(
        private ConnectionRegistry         $connectionRegistry,
        private MediaManagerWebhookSetups  $webhookSetups,
        private MediaManagerWebhookReaders $webhookReaders,
        private SubtitleManagerWebhookSetups $subtitleWebhooks,
        private TriggerRepository          $triggerRepository,
        private ApiTokenService            $apiTokenService,
        private ApiTokenRepository         $apiTokenRepository,
        private TaskRegistry               $taskRegistry,
        private AppReachCheck              $reachCheck,
        private Config                     $config,
        private ConfigJsonStore            $configJsonStore,
        private EventRecorder              $eventRecorder,
        private ResultHandler              $resultHandler,
        private LoggerInterface            $logger,
        private UnconfirmedWebhookSaves    $unconfirmed,
        private RequestTimeLimit           $timeLimit,
    ) {}

    /**
     * What the step shows: Tabularr Address, prefilled from the address this browser used while it
     * is blank, and one entry per enabled Sonarr, Radarr, and Lidarr. `set` says the app calls
     * its trigger and the trigger is on, and `unread` that it holds a trigger and did not answer.
     *
     * @param string $browserAddress the scheme, host, and port this browser opened the app at
     * A subtitle manager's entry says `subtitles`, and `elsewhere` holds the address, with its
     * credentials taken out, that its one webhook calls now when that is not one of Tabularr's
     * triggers here, which Save replaces only after the person said yes.
     *
     * @return array{address: string, stored: string, apps: list<array{id: string, name: string, type: string, logo: string, trigger: int, triggerUid: string, triggerName: string, task: string, linked: bool, set: bool, unread: bool, address: string, checked: bool, events: list<string>, uncheckedEvent: string, subtitles: bool, elsewhere: string}>, split: bool}
     */
    public function view(string $browserAddress, bool $firstRun): array
    {
        $stored = trim($this->config->fileSettingString(AppAddress::KEY));
        $address = $stored !== '' ? rtrim($stored, '/') : rtrim($browserAddress, '/');
        $apps = [];
        $split = false;
        foreach ($this->apps() as $connection) {
            $setup = $this->webhookSetups->forType($connection->type);
            $subtitles = $setup === null;
            // A subtitle manager's one webhook is read first, because the trigger it calls here
            // is its trigger, and an address that is not Tabularr's is named before Save replaces it.
            $held = $subtitles ? $this->heldWebhook($connection) : null;
            $found = $this->triggerFor($connection, $held !== null && $held->isSuccess() ? $held->getValue()['url'] : '');
            $trigger = $found->isSuccess() ? $found->getValue() : null;
            $held ??= $trigger !== null ? $this->heldWebhook($connection) : null;
            $unread = $held !== null && $held->isFailure();
            ['url' => $url, 'on' => $on] = $held !== null && $held->isSuccess() ? $held->getValue() : ['url' => '', 'on' => false];
            $linked = $trigger !== null && $on && self::calls($url, $trigger);
            $set = $linked && $trigger->isEnabled;
            $appAddress = $linked ? self::baseOf($url) : $address;
            $split = $split || ($appAddress !== $address);
            $elsewhere = $subtitles && $url !== '' && !self::calls($url, $trigger) && !($trigger !== null && self::callsRetired($url, $trigger)) && !$this->callsNoTriggerHere($url, $address);
            $apps[] = [
                'id'            => $connection->id,
                'name'          => $connection->name,
                'type'          => $connection->type,
                'logo'          => ConnectionTypes::find($connection->type)->logo ?? '',
                'trigger'       => $trigger->id ?? 0,
                'triggerUid'    => $trigger->uid ?? '',
                'triggerName'   => $trigger->name ?? $this->freeTriggerName($connection),
                // Save keeps the task of a trigger that exists, so the step names that task.
                'task'          => $this->taskRegistry->nameOf($trigger->taskKey ?? $this->taskRegistry->scanKeyFor(self::TRIGGER_TASK)),
                'linked'        => $linked,
                'set'           => $set,
                'unread'        => $unread,
                'address'       => $appAddress,
                // An address someone else set waits for a yes, so it is never checked for them.
                'checked'        => $set || ($firstRun && !$elsewhere && ($trigger === null || $linked)),
                'events'        => $setup?->checkedEvents($connection->type) ?? [],
                'uncheckedEvent' => $this->webhookReaders->forType($connection->type)?->missingFileEventName($connection->type) ?? '',
                'subtitles'     => $subtitles,
                'elsewhere'     => $elsewhere ? UrlRedactor::redact($url) : '',
            ];
        }

        return ['address' => $address, 'stored' => $stored, 'apps' => $apps, 'split' => $split];
    }

    /**
     * What the list of what Setup adds shows for one app at `$address`, the fields of {@see view()}
     * that the list draws, read from the trigger Setup keeps for the app and from nothing else, so
     * drawing the list again after a save asks no app. Null for a connection that is removed, turned
     * off, or not one whose webhook Setup writes.
     *
     * @return array{id: string, name: string, triggerUid: string, triggerName: string, task: string, address: string, events: list<string>, uncheckedEvent: string, subtitles: bool}|null
     */
    public function adds(string $connectionId, string $address): ?array
    {
        $connection = $this->connectionRegistry->getConnection($connectionId);
        if ($connection === null || !$connection->enabled || !$this->hasSetup($connection)) {
            return null;
        }
        $found = $this->triggerFor($connection);
        $trigger = $found->isSuccess() ? $found->getValue() : null;
        $setup = $this->webhookSetups->forType($connection->type);

        return [
            'id'             => $connection->id,
            'name'           => $connection->name,
            'triggerUid'     => $trigger->uid ?? '',
            'triggerName'    => $trigger->name ?? $this->freeTriggerName($connection),
            'task'           => $this->taskRegistry->nameOf($trigger->taskKey ?? $this->taskRegistry->scanKeyFor(self::TRIGGER_TASK)),
            'address'        => rtrim($address, '/'),
            'events'         => $setup?->checkedEvents($connection->type) ?? [],
            'uncheckedEvent' => $this->webhookReaders->forType($connection->type)?->missingFileEventName($connection->type) ?? '',
            'subtitles'      => $setup === null,
        ];
    }

    /** The name segment of a trigger's URL, such as `sonarr-library-scan`, as {@see TriggerHookPath::named()} writes it. */
    public static function urlNameFor(string $triggerName): string
    {
        $path = TriggerHookPath::named('', $triggerName);

        return substr($path, strlen(TriggerHookPath::of('')) + 1);
    }

    /**
     * Asks each named app to send its test message to its address, and answers what happened,
     * through {@see AppReachCheck}.
     *
     * @param array<string, string> $addresses connection id => the address that app calls
     * @return list<array{name: string, logo: string, address: string, reach: string, detail: string}>
     */
    public function check(array $addresses): array
    {
        return $this->reachCheck->check($addresses);
    }

    /**
     * Whether {@see save()} takes these addresses, asked before anything is written.
     *
     * @param array<string, string> $addresses connection id => the address that app calls
     * @param list<string> $checked the connection ids whose trigger to set up
     * @return Result<null>
     */
    public function checkAddresses(string $appAddress, array $addresses, array $checked): Result
    {
        $problem = AppAddress::problem($appAddress);
        if ($problem !== null) {
            return Result::invalidArgumentFailure($problem, LogLevel::Notice);
        }
        if ($checked !== [] && trim($appAddress) === '') {
            return Result::invalidArgumentFailure(NameMark::fromStars('Set *Tabularr Address* before *Setup* adds a trigger, because each app calls Tabularr there.'), LogLevel::Notice);
        }
        foreach ($checked as $id) {
            $problem = AppAddress::problem($addresses[$id] ?? '');
            if ($problem !== null) {
                return Result::invalidArgumentFailure((LogText::name($this->connectionRegistry->getConnection($id)->name ?? $id)) . ': ' . $problem, LogLevel::Notice);
            }
        }

        return Result::success('The addresses can be saved.', LogLevel::Debug);
    }

    /**
     * Writes Tabularr Address, turns off the trigger of each app that was set up and is no longer
     * checked, and answers the step of each checked app, which {@see setUpApp()} runs in a background
     * job of its own, so the request never waits for an app.
     *
     * An app whose webhook already calls its trigger at the same address is left alone. Any
     * other checked app gets a fresh token, because the app holds the only copy of the old one,
     * and the old token is revoked once no trigger uses it.
     *
     * @param array<string, string> $addresses connection id => the address that app calls
     * @param list<string> $checked the connection ids whose trigger to set up
     * @param list<string> $set the connection ids the step showed as set up
     * @param list<string> $replace the subtitle manager connection ids whose webhook address,
     *        which is not Tabularr's, the person said yes to replacing
     * @return Result<array{lines: list<string>, jobs: list<SetupWebhookJob>}> a line for each thing
     *         it wrote, and the step of each app to set up
     */
    public function save(string $appAddress, array $addresses, array $checked, array $set = [], array $replace = []): Result
    {
        $takes = $this->checkAddresses($appAddress, $addresses, $checked);
        if ($takes->isFailure()) {
            return $takes;
        }
        $appAddress = trim($appAddress);
        $lines = [];
        if ($appAddress !== $this->storedAddress()) {
            $written = $this->writeAppAddress($appAddress);
            if ($written->isFailure()) {
                return $written;
            }
            $lines[] = $appAddress === '' ? NameMark::fromStars('*Tabularr Address* cleared.') : NameMark::fromStars('*Tabularr Address* set to ') . $appAddress . '.';
        }

        // A card is disabled, and so posts no checkbox value, while its address is blank.
        foreach ($appAddress === '' ? [] : array_diff($set, $checked) as $id) {
            $connection = $this->connectionRegistry->getConnection($id);
            if ($connection === null) {
                continue;
            }
            $found = $this->triggerFor($connection);
            if ($found->isFailure()) {
                return Result::databaseFailure('The trigger for ' . LogText::name($connection->name) . ' could not be read: ' . ReaderMessage::of($found))->withFailureReason(MessageAudience::Reader)->withCause($found);
            }
            $trigger = $found->getValue();
            if ($trigger === null || !$trigger->isEnabled) {
                continue;
            }
            $off = $this->switchTrigger($trigger, $connection, false);
            if ($off->isFailure()) {
                return $off;
            }
            $lines[] = sprintf('The trigger "%s" is off.', $trigger->name);
        }

        $jobs = [];
        $now = time();
        foreach ($checked as $id) {
            $connection = $this->connectionRegistry->getConnection($id);
            if ($connection === null || !$this->hasSetup($connection)) {
                continue;
            }
            $address = trim($addresses[$id] ?? '') !== '' ? trim($addresses[$id]) : $appAddress;
            $jobs[] = new SetupWebhookJob($connection->id, $connection->name, SetupWebhookJob::RUNNING, '', $now, 0, rtrim($address, '/'), in_array($id, $replace, true));
        }

        return Result::successWithArray(['lines' => $lines, 'jobs' => $jobs], $lines === [] ? 'No trigger changed.' : implode(' ', $lines), LogLevel::Info);
    }

    /**
     * One app's step of a save: its token, its trigger, and its webhook, which a background job
     * runs. Answers the line to report, or '' when the app already calls its trigger at this address.
     *
     * @param bool $replace whether the person said yes to replacing a subtitle manager's webhook
     *        address that is not Tabularr's
     * @return Result<string>
     */
    public function setUpApp(string $connectionId, string $address, bool $replace = false): Result
    {
        $connection = $this->connectionRegistry->getConnection($connectionId);
        if ($connection === null || !$connection->enabled) {
            return Result::invalidArgumentFailure('The connection ' . $connectionId . NameMark::fromStars(' is removed or turned off, so *Setup* wrote no webhook for it.'), LogLevel::Notice);
        }

        return $this->timeLimit->step(self::APP_STEP_SECONDS, fn(): Result => $this->setUpTrigger($connection, $address, $replace));
    }

    /**
     * Creates or updates one app's trigger and webhook. Answers the line to report, or '' when
     * the app already calls the trigger at this address.
     *
     * @param bool $replace whether the person said yes to replacing a subtitle manager's webhook
     *        address that is not Tabularr's
     * @return Result<string>
     */
    private function setUpTrigger(Connection $connection, string $address, bool $replace = false): Result
    {
        $setup = $this->webhookSetups->forType($connection->type);
        if (!$this->hasSetup($connection)) {
            return Result::successWithString('', 'No webhook setup for this type.', LogLevel::Debug);
        }
        $held = $this->heldWebhook($connection);
        if ($held->isFailure()) {
            return Result::dependencyFailure(ReaderMessage::of($held), LogLevel::Notice)->withCause($held);
        }
        ['url' => $url, 'on' => $on] = $held->getValue();
        $found = $this->triggerFor($connection, $setup === null ? $url : '');
        if ($found->isFailure()) {
            return Result::databaseFailure('The trigger for ' . LogText::name($connection->name) . ' could not be read: ' . ReaderMessage::of($found))->withFailureReason(MessageAudience::Reader)->withCause($found);
        }
        $existing = $found->getValue();
        // A trigger a person gave a task that a trigger can no longer start stays off whatever
        // its stored switch says, so the step says why and writes nothing for it.
        $offReason = $existing === null ? '' : TriggerTaskRefusal::turnedOffReason($this->taskRegistry->get($existing->taskKey));
        if ($existing !== null && $offReason !== '') {
            return Result::invalidArgumentFailure(sprintf('The trigger "%s" cannot be turned on. %s', LogText::name($existing->name), $offReason), LogLevel::Notice);
        }
        $name = $existing->name ?? $this->freeTriggerName($connection);
        $retired = $existing !== null && self::callsRetired($url, $existing);
        if ($url !== '' && !$retired && !self::calls($url, $existing) && !$this->callsNoTriggerHere($url, $address)) {
            if ($setup !== null) {
                return Result::invalidArgumentFailure(sprintf(
                    NameMark::fromStars('%1$s holds a webhook named "%2$s" that calls %3$s, and *Setup* did not add it. Rename or remove it in %1$s, then save this step again.'),
                    LogText::name($connection->name),
                    self::WEBHOOK_NAME,
                    UrlRedactor::redact($url),
                ), LogLevel::Notice);
            }
            if (!$replace) {
                return Result::invalidArgumentFailure(sprintf(
                    NameMark::fromStars('The webhook of %1$s calls %2$s, which is not a trigger of Tabularr. Check %1$s again and answer *Replace* to have it call Tabularr instead.'),
                    LogText::name($connection->name),
                    UrlRedactor::redact($url),
                ), LogLevel::Notice);
            }
        }
        // A trigger whose app may have saved its webhook after the wait ran out is written again,
        // because that app may hold a token Tabularr took back.
        $unconfirmed = $existing !== null && $this->unconfirmed->has($existing->uid);
        if ($existing !== null && !$unconfirmed && $on && self::calls($url, $existing) && self::baseOf($url) === $address && $this->tokenUsable($existing)) {
            $this->keepFor($existing, $connection);
            if ($existing->isEnabled) {
                return Result::successWithString('', LogText::name($connection->name) . ' already calls its trigger at ' . $address . '.', LogLevel::Debug);
            }
            $on = $this->switchTrigger($existing, $connection, true);

            return $on->isFailure() ? $on : Result::successWithString(sprintf('The trigger "%s" is on.', $existing->name), 'Trigger turned on.', LogLevel::Info);
        }

        // The app's own test of the webhook carries the token, so the address is proved with the check
        // code first, and an address where another server answers never receives a token. Bazarr
        // sends no test message, so this install posts the check code to the address itself.
        $proof = $setup !== null ? $this->reachCheck->reach($connection, $address) : $this->reachCheck->reachFromHere($address);
        if ($proof->isFailure()) {
            return Result::dependencyFailure(ReaderMessage::of($proof), LogLevel::Notice)->withCause($proof);
        }
        $check = $proof->getValue();
        if (!$check->reached()) {
            return Result::dependencyFailure(sprintf(
                $setup !== null
                    ? NameMark::fromStars('%1$s tried %2$s and %3$s, so *Setup* sent %1$s no token and wrote no webhook. Set *Tabularr Address* to an address that %1$s can reach.')
                    : 'Tabularr sent its own check message to %2$s and %3$s, so Setup sent %1$s no token and did not set its webhook. %1$s sends no test message, so Tabularr checks the address itself. Set Tabularr Address to an address of this Tabularr that %1$s can reach.',
                LogText::name($connection->name),
                $address,
                AppReachCheck::reachLabel($check->reach->value),
            ), LogLevel::Notice)->withFailureReason($check->waitedOut ? MediaManagerWebhookSaveFailure::TestUnanswered : MediaManagerWebhookSaveFailure::TestFailed);
        }

        $minted = $this->apiTokenService->mint($connection->name . ' Trigger', [ApiTokenService::SCOPE_TRIGGERS_FIRE], $connection->pathMappings)
            ->log($this->resultHandler, __METHOD__);
        if ($minted->isFailure()) {
            return Result::databaseFailure('The token for ' . LogText::name($connection->name) . ' could not be created.')->withFailureReason(MessageAudience::Reader);
        }
        ['token' => $token, 'model' => $model] = $minted->getValue();

        $taskKey = $this->taskRegistry->scanKeyFor(self::TRIGGER_TASK);
        $saved = $existing !== null
            ? $this->triggerRepository->update($existing->id, $existing->name, $existing->source, $existing->taskKey, $existing->presetIds, $model->id)
            : $this->triggerRepository->create($name, $connection->type, $taskKey, [], $model->id, true, connectionKey: $connection->id);
        $saved->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            $this->apiTokenRepository->revoke($model->id)->log($this->resultHandler, __METHOD__);

            return Result::databaseFailure('The trigger for ' . LogText::name($connection->name) . ' could not be saved: ' . ReaderMessage::of($saved))->withFailureReason(MessageAudience::Reader)->withCause($saved);
        }
        $id = $existing !== null ? $existing->id : Cast::toInt($saved->getValue());
        $stored = $this->triggerRepository->getById($id)->log($this->resultHandler, __METHOD__);
        if ($stored->isFailure()) {
            return Result::databaseFailure('The trigger for ' . LogText::name($connection->name) . ' could not be read back.')->withFailureReason(MessageAudience::Reader)->withCause($stored);
        }
        $url = $address . TriggerHookPath::named($stored->getValue()->uid, $name);

        $installed = $setup !== null
            ? $setup->install($connection, new MediaManagerWebhook(self::WEBHOOK_NAME, $url, $token))->log($this->resultHandler, __METHOD__)
            : $this->installSubtitleWebhook($connection, $url, $token);
        if ($installed->isFailure()) {
            // The app keeps whatever it held, so the trigger goes back to the token the app
            // still sends, a trigger made for this save goes, and the new token is revoked.
            if ($existing !== null) {
                $this->triggerRepository->update($existing->id, $existing->name, $existing->source, $existing->taskKey, $existing->presetIds, $existing->tokenId)->log($this->resultHandler, __METHOD__);
            } else {
                $this->triggerRepository->delete($id)->log($this->resultHandler, __METHOD__);
            }
            $this->apiTokenRepository->revoke($model->id)->log($this->resultHandler, __METHOD__);
            // The reason goes on with the words, so a move tells an app a firewall held from one that failed.
            $reason = $installed->getFailureReason();
            // An app that did not save within the wait may still save afterwards, with the token just
            // revoked, so the next Update Webhooks or Setup save writes its webhook again.
            if ($existing !== null && $reason === MediaManagerWebhookSaveFailure::TestUnanswered) {
                $this->unconfirmed->mark($existing->uid)->log($this->resultHandler, __METHOD__);
            }

            return $reason === null
                ? Result::dependencyFailure(ReaderMessage::of($installed))->withCause($installed)
                : Result::dependencyFailure(ReaderMessage::of($installed))->withCause($installed)->withFailureReason($reason);
        }
        if ($existing !== null) {
            $this->keepFor($existing, $connection);
        }
        $this->triggerRepository->forgetRetiredHookPath($id)->log($this->resultHandler, __METHOD__);
        if ($unconfirmed) {
            $this->unconfirmed->forget($existing->uid)->log($this->resultHandler, __METHOD__);
        }
        if ($existing?->tokenId !== null) {
            $this->revokeIfUnused($existing->tokenId);
        }
        if ($existing !== null && !$existing->isEnabled) {
            $on = $this->switchTrigger($existing, $connection, true);
            if ($on->isFailure()) {
                return $on;
            }
        }
        $this->eventRecorder->record(EventType::SettingsChanged, $setup !== null
            ? sprintf('Setup added the webhook "%s" in %s, which calls trigger "%s".', self::WEBHOOK_NAME, $connection->name, $name)
            : sprintf('Setup set the webhook of %s, which calls trigger "%s".', $connection->name, $name));
        $this->logger->info(sprintf('Setup wrote the webhook in %s, calling %s.', LogText::name($connection->name), UrlRedactor::redact($url)), LogCategory::forClass(self::class));

        return Result::successWithString(sprintf('%s calls trigger "%s" at %s.', $connection->name, $name, $address), 'Trigger set up.', LogLevel::Info);
    }

    /**
     * Turns the trigger on or off, as its Enabled switch on Settings → Triggers does.
     *
     * @return Result<null>
     */
    private function switchTrigger(Trigger $trigger, Connection $connection, bool $on): Result
    {
        $written = $this->triggerRepository->setEnabled($trigger->id, $on)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return Result::databaseFailure(sprintf('The trigger for %s could not be turned %s.', LogText::name($connection->name), $on ? 'on' : 'off'))->withFailureReason(MessageAudience::Reader);
        }
        $this->eventRecorder->record(EventType::SettingsChanged, sprintf('Setup turned %s the trigger "%s".', $on ? 'on' : 'off', $trigger->name));

        return $written;
    }

    /** Whether the trigger's token can still fire it. */
    private function tokenUsable(Trigger $trigger): bool
    {
        if ($trigger->tokenId === null) {
            return false;
        }
        $found = $this->apiTokenRepository->findById($trigger->tokenId)->log($this->resultHandler, __METHOD__);
        $token = $found->isSuccess() ? $found->getValue() : null;

        return $token !== null && $token->isUsable() && $token->hasScope(ApiTokenService::SCOPE_TRIGGERS_FIRE);
    }

    /** Revokes a replaced token once no trigger uses it. */
    private function revokeIfUnused(int $tokenId): void
    {
        $all = $this->triggerRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($all->isFailure()) {
            return;
        }
        foreach ($all->getValue() as $trigger) {
            if ($trigger->tokenId === $tokenId) {
                return;
            }
        }
        $this->apiTokenRepository->revoke($tokenId)->log($this->resultHandler, __METHOD__);
    }

    /** Tabularr Address as the settings hold it now, which a save that posts none keeps. */
    public function storedAddress(): string
    {
        return trim($this->config->fileSettingString(AppAddress::KEY));
    }

    /** @return Result<mixed> */
    private function writeAppAddress(string $address): Result
    {
        // The same value Settings → General stores, checked by the same rule.
        $written = $this->configJsonStore->mutate(
            $this->config->getConfigJsonPath(),
            static function (array $document) use ($address): array {
                $global = (array) ($document['global_config'] ?? []);
                $global[AppAddress::KEY] = $address;
                $document['global_config'] = $global;

                return $document;
            },
        )->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return Result::fileSystemFailure(NameMark::fromStars('*Tabularr Address* could not be saved.'));
        }
        $this->eventRecorder->record(EventType::SettingsChanged, NameMark::fromStars('Settings updated: *Tabularr Address* changed in *Setup*.'));

        return $written;
    }

    /** @return list<Connection> the enabled connections a webhook setup serves, media managers first */
    private function apps(): array
    {
        $connections = $this->connectionRegistry->getEnabledConnections();

        return [
            ...array_values(array_filter($connections, fn(Connection $connection): bool => $this->webhookSetups->forType($connection->type) !== null)),
            ...array_values(array_filter($connections, fn(Connection $connection): bool => $this->subtitleWebhooks->forType($connection->type) !== null)),
        ];
    }

    /** Whether Setup can write this connection's webhook. */
    private function hasSetup(Connection $connection): bool
    {
        return $this->webhookSetups->forType($connection->type) !== null || $this->subtitleWebhooks->forType($connection->type) !== null;
    }

    /**
     * The address the connection's webhook calls and whether it is on: a media manager's webhook
     * named {@see WEBHOOK_NAME}, which is on whenever it exists, or a subtitle manager's one
     * webhook, whose address stays when it is turned off.
     *
     * @return Result<array{url: string, on: bool}>
     */
    private function heldWebhook(Connection $connection): Result
    {
        $subtitles = $this->webhookSetups->forType($connection->type) === null ? $this->subtitleWebhooks->forType($connection->type) : null;
        if ($subtitles === null) {
            $url = $this->installedUrl($connection);

            return $url->isFailure() ? $url : Result::successWithArray(['url' => $url->getValue(), 'on' => $url->getValue() !== ''], '', LogLevel::Debug);
        }
        $held = $subtitles->installed($connection)->log($this->resultHandler, __METHOD__);
        if ($held->isFailure()) {
            return $held;
        }
        $webhook = $held->getValue();

        return Result::successWithArray(['url' => $webhook->url ?? '', 'on' => $webhook !== null && $webhook->enabled], '', LogLevel::Debug);
    }

    /** @return Result<null> */
    private function installSubtitleWebhook(Connection $connection, string $url, #[\SensitiveParameter] string $token): Result
    {
        $setup = $this->subtitleWebhooks->forType($connection->type);

        return $setup === null
            ? Result::invalidArgumentFailure('Setup cannot set the webhook of ' . LogText::name($connection->name) . '.', LogLevel::Notice)
            : $setup->install($connection, $url, $token)->log($this->resultHandler, __METHOD__);
    }

    /**
     * The trigger Setup made for this connection, else the trigger of its type that the
     * subtitle manager's one webhook already calls, else the one named as Setup names its own
     * that no other connection holds, or null. A read that failed is not a missing trigger, so a
     * save never makes a second one for it.
     *
     * A trigger a person made on Settings → Triggers and set in Bazarr by hand is so kept with
     * the task they chose, rather than replaced by a trigger of Setup's own.
     *
     * @param string $calledUrl the address the subtitle manager's webhook calls, or ''
     * @return Result<Trigger|null>
     */
    private function triggerFor(Connection $connection, string $calledUrl = ''): Result
    {
        $own = $this->triggerRepository->findByConnectionKey($connection->id)->log($this->resultHandler, __METHOD__);
        if ($own->isFailure() || $own->getValue() !== null) {
            return $own;
        }
        $segment = self::triggerSegmentIn($calledUrl);
        if ($segment !== '' && !ctype_digit($segment)) {
            $called = $this->triggerRepository->getByUid($segment);
            if ($called->isSuccess() && $called->getValue()->source === $connection->type) {
                $holder = $called->getValue()->connectionKey;
                if ($holder === null || $this->connectionRegistry->getConnection($holder) === null) {
                    return $called;
                }
            }
        }
        $none = Result::successWithNullableObject(null, Trigger::class, 'No trigger for the connection.', LogLevel::Debug);
        $id = $this->triggerRepository->findIdByName(self::triggerName($connection->name))->log($this->resultHandler, __METHOD__);
        if ($id->isFailure()) {
            return Result::databaseFailure($id->getMessage());
        }
        if ($id->getValue() === 0) {
            return $none;
        }
        $named = $this->triggerRepository->getById($id->getValue())->log($this->resultHandler, __METHOD__);
        if ($named->isFailure()) {
            return Result::databaseFailure($named->getMessage());
        }
        $holder = $named->getValue()->connectionKey;

        return $holder !== null && $this->connectionRegistry->getConnection($holder) !== null ? $none : $named;
    }

    /** The name a new trigger for this connection takes, numbered when another trigger has it. */
    private function freeTriggerName(Connection $connection): string
    {
        $base = self::triggerName($connection->name);
        $name = $base;
        for ($number = 2; $number <= self::MOST_NUMBERED_NAMES; $number++) {
            $taken = $this->triggerRepository->findIdByName($name)->log($this->resultHandler, __METHOD__);
            if ($taken->isFailure() || $taken->getValue() === 0) {
                break;
            }
            $name = $base . ' ' . $number;
        }

        return $name;
    }

    /** Stores that Setup keeps this trigger for the connection, when it does not say so yet. */
    private function keepFor(Trigger $trigger, Connection $connection): void
    {
        if ($trigger->connectionKey !== $connection->id) {
            $this->triggerRepository->setConnectionKey($trigger->id, $connection->id)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * The URL of the webhook named {@see WEBHOOK_NAME} in the app, or '' when it holds none.
     *
     * @return Result<string>
     */
    private function installedUrl(Connection $connection): Result
    {
        $setup = $this->webhookSetups->forType($connection->type);

        return $setup === null
            ? Result::successWithString('', 'No webhook setup for this type.', LogLevel::Debug)
            : $setup->installedUrl($connection, self::WEBHOOK_NAME)->log($this->resultHandler, __METHOD__);
    }

    /** Whether a webhook URL is the hook of this trigger, whatever name follows it. */
    private static function calls(string $url, ?Trigger $trigger): bool
    {
        return $trigger !== null && $trigger->uid !== '' && self::triggerSegmentIn($url) === $trigger->uid;
    }

    /** Whether a webhook URL is the hook this trigger answered at before its URL named its uid. */
    private static function callsRetired(string $url, Trigger $trigger): bool
    {
        $segment = self::triggerSegmentIn($url);

        return $trigger->retiredHookPath !== null && $segment !== '' && TriggerHookPath::of($segment) === $trigger->retiredHookPath;
    }

    /**
     * Whether a webhook URL calls this install, at `$address`, for a trigger it no longer holds.
     * A URL from before trigger URLs named a uid fires nothing, so it holds none.
     */
    private function callsNoTriggerHere(string $url, string $address): bool
    {
        $segment = self::triggerSegmentIn($url);
        if ($segment === '' || self::baseOf($url) !== $address) {
            return false;
        }

        return ctype_digit($segment) || $this->triggerRepository->getByUid($segment)->isFileNotFoundFailure();
    }

    /** The segment after `triggers/` in a hook URL, a uid or an old row number, or '' for no trigger hook. */
    private static function triggerSegmentIn(string $url): string
    {
        return TriggerHookPath::segmentIn($url);
    }

    /**
     * Writes the current URL into each app whose webhook Setup added still calls its trigger at
     * the URL from before trigger URLs named a uid. An app that does not answer is tried again on
     * the next pass, and one whose webhook calls anything else is left for a person.
     *
     * @return Result<list<string>> a line for each app it wrote to
     */
    public function rewriteRetiredUrls(): Result
    {
        $all = $this->triggerRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($all->isFailure()) {
            return $all;
        }
        $lines = [];
        foreach ($all->getValue() as $trigger) {
            $connection = $trigger->retiredHookPath === null || $trigger->connectionKey === null ? null : $this->connectionRegistry->getConnection($trigger->connectionKey);
            if ($connection === null || !$connection->enabled || !$this->hasSetup($connection)) {
                continue;
            }
            $written = $this->timeLimit->step(self::APP_STEP_SECONDS, function () use ($connection, $trigger): ?Result {
                $held = $this->installedUrl($connection);
                if ($held->isFailure() || !self::callsRetired($held->getValue(), $trigger)) {
                    return null;
                }

                return $this->setUpTrigger($connection, self::baseOf($held->getValue()))->log($this->resultHandler, __METHOD__);
            });
            if ($written !== null && $written->isSuccess()) {
                $lines[] = $written->getValue();
            }
        }

        return Result::successWithArray($lines, $lines === [] ? 'No trigger URL to rewrite.' : implode(' ', $lines), LogLevel::Info);
    }

    /**
     * The apps a move to a new port asks, after a person changed server.port: each enabled connection
     * that holds a trigger Setup made and that no earlier move reached, as a step that {@see moveApp()}
     * runs in a background job of its own, and the name of each app whose connection is turned off,
     * which is asked nothing, so the offer stays until it is on again.
     *
     * @param list<string> $reached the keys of the connections an earlier move reached
     * @return Result<array{jobs: list<SetupWebhookJob>, off: list<string>}>
     */
    public function movePlan(array $reached = []): Result
    {
        $all = $this->triggerRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($all->isFailure()) {
            return Result::databaseFailure('The triggers could not be read: ' . ReaderMessage::of($all))->withFailureReason(MessageAudience::Reader)->withCause($all);
        }
        $jobs = [];
        $off = [];
        $now = time();
        foreach ($all->getValue() as $trigger) {
            $connection = $trigger->connectionKey === null ? null : $this->connectionRegistry->getConnection($trigger->connectionKey);
            if ($connection === null || !$this->hasSetup($connection) || in_array($connection->id, $reached, true)) {
                continue;
            }
            if (!$connection->enabled) {
                $off[] = $connection->name;
                continue;
            }
            if (array_any($jobs, static fn(SetupWebhookJob $job): bool => $job->connectionId === $connection->id)) {
                continue;
            }
            $jobs[] = new SetupWebhookJob($connection->id, $connection->name, SetupWebhookJob::RUNNING, '', $now);
        }

        return Result::successWithArray(['jobs' => $jobs, 'off' => array_values(array_unique($off))], sprintf('%d apps to ask.', count($jobs)), LogLevel::Debug);
    }

    /**
     * Moves the webhook Setup added in one app to `$toPort` when it calls its trigger on one of
     * `$fromPorts`, and leaves every other webhook as it is: one Setup did not add, one that calls
     * another trigger, one turned off, and one on any other port. A webhook the app saved after the
     * wait for it ran out, which {@see UnconfirmedWebhookSaves} marks, is written again where it is,
     * because its token is one Tabularr took back. The host and the path stay, because the app reached
     * Tabularr by them, and the app gets a new token, as for any new address, because it holds the
     * only copy of the old one, which is then revoked.
     *
     * The state is {@see SetupWebhookJob::DONE} with the line that says where the webhook calls now,
     * {@see SetupWebhookJob::UNCHANGED} when the app answered and holds no webhook on a former port,
     * {@see SetupWebhookJob::HELD} when the app's own test of the new port got no answer, which a
     * firewall that does not allow the port does, and {@see SetupWebhookJob::FAILED} with the reason
     * when the app could not be asked or written to.
     *
     * @param list<int> $fromPorts the ports Tabularr served before
     * @return array{state: string, line: string}
     */
    public function moveApp(string $connectionId, array $fromPorts, int $toPort): array
    {
        $connection = $this->connectionRegistry->getConnection($connectionId);
        if ($connection === null || !$connection->enabled) {
            return ['state' => SetupWebhookJob::FAILED, 'line' => sprintf('The webhook of the connection %s was not moved, because the connection is removed or turned off.', $connectionId)];
        }
        $found = $this->triggerRepository->findByConnectionKey($connection->id)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return ['state' => SetupWebhookJob::FAILED, 'line' => sprintf('The webhook in %s was not moved. %s', $connection->name, ReaderMessage::of($found))];
        }
        $trigger = $found->getValue();
        if ($trigger === null) {
            return ['state' => SetupWebhookJob::UNCHANGED, 'line' => ''];
        }

        return $this->timeLimit->step(self::APP_STEP_SECONDS, function () use ($connection, $trigger, $fromPorts, $toPort): array {
            $held = $this->heldWebhook($connection);
            if ($held->isFailure()) {
                return ['state' => SetupWebhookJob::FAILED, 'line' => sprintf('The webhook in %s was not moved. %s', $connection->name, ReaderMessage::of($held))];
            }
            ['url' => $url, 'on' => $on] = $held->getValue();
            // A webhook whose app saved it after the wait ran out already names the new port, and its
            // token is one Tabularr took back, so it is written again where it is.
            $address = $on && self::calls($url, $trigger)
                ? self::onPort(self::baseOf($url), $fromPorts, $toPort) ?? ($this->unconfirmed->has($trigger->uid) ? self::baseOf($url) : null)
                : null;
            if ($address === null) {
                return ['state' => SetupWebhookJob::UNCHANGED, 'line' => ''];
            }
            $written = $this->setUpTrigger($connection, $address)->log($this->resultHandler, __METHOD__);
            if ($written->isFailure() && $written->getFailureReason() === MediaManagerWebhookSaveFailure::TestUnanswered) {
                return ['state' => SetupWebhookJob::HELD, 'line' => ''];
            }
            if ($written->isFailure()) {
                return ['state' => SetupWebhookJob::FAILED, 'line' => sprintf('The webhook in %s was not moved. %s', $connection->name, ReaderMessage::of($written))];
            }

            return ['state' => SetupWebhookJob::DONE, 'line' => $written->getValue()];
        });
    }

    /**
     * The address on `$toPort`, or null when it names none of `$fromPorts`. A URL without a port
     * names its scheme's port, such as 443 for `https`.
     *
     * @param list<int> $fromPorts
     */
    private static function onPort(string $address, array $fromPorts, int $toPort): ?string
    {
        if (preg_match('#^(https?)://(\[[0-9a-fA-F:.]+\]|[^/:?\#\[\]@]+)(?::(\d{1,5}))?(?=[/?\#]|$)#i', $address, $parts) !== 1) {
            return null;
        }
        $written = ($parts[3] ?? '') === '' ? (strtolower($parts[1]) === 'https' ? 443 : 80) : (int) $parts[3];

        return in_array($written, $fromPorts, true) ? $parts[1] . '://' . $parts[2] . ':' . $toPort . substr($address, strlen($parts[0])) : null;
    }

    /** Whether a trigger Setup made still waits for its app to hold its current URL. */
    public function hasRetiredUrls(): bool
    {
        $all = $this->triggerRepository->listAll()->log($this->resultHandler, __METHOD__);

        return $all->isSuccess() && array_any($all->getValue(), static fn(Trigger $trigger): bool => $trigger->retiredHookPath !== null && $trigger->connectionKey !== null);
    }

    /** The name of the trigger Setup makes for a connection, such as "Sonarr: Library Scan". */
    public static function triggerName(string $connectionName): string
    {
        return $connectionName . ': Library Scan';
    }

    /** The scheme, host, and port of a URL, the part before the hook path. */
    private static function baseOf(string $url): string
    {
        $at = strpos($url, HookRoutes::PREFIX);

        return rtrim($at === false ? $url : substr($url, 0, $at), '/');
    }
}
