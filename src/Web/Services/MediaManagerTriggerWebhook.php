<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Auth\ApiTokenRepository;
use App\Auth\ApiTokenService;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\AppAddress;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\MediaManager\MediaManagerWebhookSetup;
use App\MediaManager\MediaManagerWebhookSetups;
use App\MediaManager\Models\MediaManagerWebhook;
use App\MediaManager\Models\MediaManagerWebhookReach;
use App\MediaManager\Models\MediaManagerWebhookSaveFailure;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Triggers\Trigger;
use App\Tasks\Triggers\TriggerHookPath;
use App\Tasks\Triggers\TriggerRepository;
use App\Web\Http\RequestTimeLimit;
use App\Web\Presenters\TriggerSources;
use App\Web\Setup\AppReachCheck;
use App\Web\Setup\SetupTriggers;

/**
 * Checks whether Sonarr, Radarr, or Lidarr reaches a trigger of Settings → Triggers, adds the
 * trigger's own webhook to the app, and removes that webhook when the trigger is deleted.
 *
 * The trigger wizard's Set up step asks each enabled connection of the trigger's app to send its
 * test message to the address the trigger's URL starts with, through {@see AppReachCheck},
 * so the step says whether the app reaches Tabularr there before the person relies on it. Each
 * trigger gets a webhook of its own, named {@see NAME_PREFIX} and the trigger's name, which never
 * takes the name of the webhook Setup adds, and a webhook of that name that calls anything but this
 * trigger is never written over. A webhook is the trigger's own while it has that name, or the name
 * of Setup's webhook, and calls this trigger, which is how the step knows it was added and how a
 * deletion finds it. The token travels in the webhook's credentials, so neither the token nor the
 * trigger's URL is written to the log, only the address.
 */
final readonly class MediaManagerTriggerWebhook
{
    /** What the name of every webhook Tabularr adds for a trigger starts with. */
    public const string NAME_PREFIX = 'Tabularr: ';

    /**
     * The shortest time limit one app's step runs under, in seconds: the longest its waits can take,
     * which are five reads of the app, the check whose test the app sends with the check code, and the
     * write whose test the app sends with the token, with 15 seconds for Tabularr's own work.
     */
    private const int APP_STEP_SECONDS = 5 * SettingsRegistry::INTERACTIVE_PROBE_TIMEOUT_SECONDS
        + 2 * SettingsRegistry::SERVARR_WEBHOOK_TEST_TIMEOUT_SECONDS + 15;

    public function __construct(
        private ConnectionRegistry        $connectionRegistry,
        private MediaManagerWebhookSetups $webhookSetups,
        private AppReachCheck             $reachCheck,
        private TriggerRepository         $triggerRepository,
        private ApiTokenRepository        $apiTokenRepository,
        private AppAddress                $appAddress,
        private RequestTimeLimit          $timeLimit,
        private EventRecorder             $eventRecorder,
        private ResultHandler             $resultHandler,
        private LoggerInterface           $logger,
        private TaskRegistry              $taskRegistry,
    ) {}

    /**
     * The name of the webhook Tabularr adds for the trigger, such as "Tabularr: Add Release Group
     * Tags" for the trigger "Sonarr: Add Release Group Tags". The app's name is left out, because
     * the webhook is listed in that app already.
     */
    public static function webhookName(Trigger $trigger): string
    {
        $appPrefix = TriggerSources::label($trigger->source) . ': ';
        $name = strncasecmp($trigger->name, $appPrefix, strlen($appPrefix)) === 0 && strlen($trigger->name) > strlen($appPrefix)
            ? substr($trigger->name, strlen($appPrefix))
            : $trigger->name;

        return self::NAME_PREFIX . $name;
    }

    /**
     * The enabled connections whose webhook this can write, each by its id and name, by the trigger
     * source they serve, in the order Settings → Connections lists them. A source with none is there
     * with an empty list.
     *
     * @return array<string, list<array{id: string, name: string}>>
     */
    public function connectionsBySource(): array
    {
        $bySource = [];
        foreach ($this->webhookSetups->types() as $source) {
            $bySource[$source] = array_map(static fn(Connection $connection): array => ['id' => $connection->id, 'name' => $connection->name], $this->connectionsOf($source));
        }

        return $bySource;
    }

    /**
     * Asks each enabled connection of the trigger's app to send its test message to the address the
     * trigger's URL starts with, and reads whether it holds the trigger's own webhook.
     *
     * Each app answers with one short line to show: that it reached Tabularr, or what it got when
     * it did not. `line` then says once that Tabularr Address is the fix, naming every app that
     * could not reach Tabularr, and is empty when each did. With no connection, `line` says that
     * Tabularr cannot check.
     *
     * @param string $browserAddress the scheme, host, and port this browser opened Tabularr at
     * @return Result<array{address: string, webhook: string, apps: list<array{id: string, name: string, added: bool, reached: bool, line: string}>, line: string}>
     */
    public function check(int $triggerId, string $browserAddress): Result
    {
        $found = $this->mediaManagerTrigger($triggerId);
        if ($found->isFailure()) {
            return $found;
        }
        $trigger = $found->getValue();
        $address = $this->appAddress->forApps($browserAddress);
        $name = self::webhookName($trigger);
        $label = TriggerSources::label($trigger->source);
        $connections = $this->connectionsOf($trigger->source);
        if ($connections === []) {
            return Result::successWithArray([
                'address' => $address,
                'webhook' => $name,
                'apps'    => [],
                'line'    => sprintf('Tabularr cannot check whether %1$s reaches it at %2$s, because no %1$s connection is set up on the %3$s page.', $label, $address, SettingsPath::Connections->value),
            ], 'No connection to check.', LogLevel::Debug);
        }

        $apps = [];
        $missed = [];
        foreach ($connections as $connection) {
            // Each app is a step of its own, so one app that never answers does not end the request for the rest.
            [$apps[], $unreached] = $this->timeLimit->step(self::APP_STEP_SECONDS, fn(): array => $this->checkOne($connection, $trigger, $address));
            if ($unreached) {
                $missed[] = $connection->name;
            }
        }

        return Result::successWithArray(['address' => $address, 'webhook' => $name, 'apps' => $apps, 'line' => self::fix($missed)], 'Checked the apps.', LogLevel::Debug);
    }

    /**
     * Adds the trigger's own webhook to each named connection of its app, with the events the
     * wizard's step lists and the trigger's token, and answers one short line for each app: the
     * webhook it added and the address it reached, or why it added nothing. `line` then says once
     * that Tabularr Address is the fix, naming every app that could not reach Tabularr, and is
     * empty when each did.
     *
     * @param list<string> $connectionIds
     * @param string $browserAddress the scheme, host, and port this browser opened Tabularr at
     * @return Result<array{apps: list<array{id: string, name: string, added: bool, line: string}>, line: string}>
     */
    public function add(int $triggerId, array $connectionIds, string $browserAddress): Result
    {
        $found = $this->mediaManagerTrigger($triggerId);
        if ($found->isFailure()) {
            return $found;
        }
        $trigger = $found->getValue();
        $token = $trigger->tokenId === null ? null : $this->apiTokenRepository->findById($trigger->tokenId)->log($this->resultHandler, __METHOD__);
        $model = $token !== null && $token->isSuccess() ? $token->getValue() : null;
        if ($model === null || !$model->isUsable() || !$model->hasScope(ApiTokenService::SCOPE_TRIGGERS_FIRE)) {
            return Result::invalidArgumentFailure('The token of this trigger no longer works. Choose another token in step 2, then try again.', LogLevel::Notice);
        }
        $address = $this->appAddress->forApps($browserAddress);
        $problem = $address === '' ? NameMark::fromStars('Tabularr does not know the address it is reached at. Set *Tabularr Address* on ') . NameMark::of(SettingsPath::General->value) . '.' : AppAddress::problem($address);
        if ($problem !== null) {
            return Result::invalidArgumentFailure($problem, LogLevel::Notice);
        }
        $chosen = array_values(array_filter($this->connectionsOf($trigger->source), static fn(Connection $connection): bool => in_array($connection->id, $connectionIds, true)));
        if ($chosen === []) {
            return Result::invalidArgumentFailure(sprintf('Choose a %s connection to add the webhook to.', TriggerSources::label($trigger->source)), LogLevel::Notice);
        }

        $url = $address . TriggerHookPath::named($trigger->uid, $trigger->name);
        $added = [];
        $missed = [];
        foreach ($chosen as $connection) {
            [$added[], $unreached] = $this->timeLimit->step(
                self::APP_STEP_SECONDS,
                fn(): array => $this->addOne($connection, $trigger, new MediaManagerWebhook(self::webhookName($trigger), $url, $model->token, $this->taskRegistry->isScanFamily($trigger->taskKey)), $address),
            );
            if ($unreached) {
                $missed[] = $connection->name;
            }
        }

        return Result::successWithArray(['apps' => $added, 'line' => self::fix($missed)], 'Added the webhooks.', LogLevel::Debug);
    }

    /**
     * Removes from each enabled connection of the trigger's app every webhook Tabularr added that
     * calls this trigger, and answers a line for each removal. An error line names each webhook that
     * still calls the trigger afterwards, each app that did not answer, and each connection of the
     * app that is turned off and so was not asked, and says where the person removes the webhook. A
     * trigger of another source has none.
     *
     * @return list<array{line: string, error: bool}>
     */
    public function removeFor(Trigger $trigger): array
    {
        $lines = [];
        foreach ($this->connectionRegistry->getConnections() as $connection) {
            $setup = $connection->type === $trigger->source ? $this->webhookSetups->forType($connection->type) : null;
            if ($setup === null) {
                continue;
            }
            if (!$connection->enabled) {
                $lines[] = [
                    'line'  => sprintf(
                        '%1$s is turned off, so Tabularr did not ask it. If %1$s holds the webhook "%2$s" for this trigger, remove it in %1$s under %3$s.',
                        $connection->name,
                        self::webhookName($trigger),
                        SettingsPath::of('Settings', 'Connect'),
                    ),
                    'error' => true,
                ];
                continue;
            }
            array_push($lines, ...$this->timeLimit->step(self::APP_STEP_SECONDS, fn(): array => $this->removeFrom($setup, $connection, $trigger)));
        }

        return $lines;
    }

    /**
     * @return list<array{line: string, error: bool}>
     */
    private function removeFrom(MediaManagerWebhookSetup $setup, Connection $connection, Trigger $trigger): array
    {
        $unreached = [[
            'line'  => sprintf(
                '%1$s did not answer, so if Tabularr added the webhook "%2$s" to %1$s for this trigger, it is still there. Remove it in %1$s under %3$s.',
                $connection->name,
                self::webhookName($trigger),
                SettingsPath::of('Settings', 'Connect'),
            ),
            'error' => true,
        ]];
        $held = $setup->webhooks($connection)->log($this->resultHandler, __METHOD__);
        if ($held->isFailure()) {
            return $unreached;
        }
        $lines = [];
        foreach ($held->getValue() as $webhook) {
            if (!self::isOwn($webhook, $trigger)) {
                // A webhook a person renamed still calls the trigger, which refuses it from now on,
                // but only a webhook under a name Tabularr gives is Tabularr's to remove.
                if ($trigger->uid !== '' && TriggerHookPath::segmentIn($webhook['url']) === $trigger->uid) {
                    $lines[] = [
                        'line'  => sprintf(
                            'The webhook "%1$s" in %2$s still calls the deleted trigger, but Tabularr did not remove it, because Tabularr did not give it that name. Remove it in %2$s under %3$s.',
                            $webhook['name'],
                            $connection->name,
                            SettingsPath::of('Settings', 'Connect'),
                        ),
                        'error' => true,
                    ];
                }
                continue;
            }
            $removed = $setup->remove($connection, $webhook['id'], $webhook['name'])->log($this->resultHandler, __METHOD__);
            if ($removed->isFailure()) {
                $lines[] = [
                    'line'  => sprintf(NameMark::fromStars('The webhook "%1$s" is still in %2$s, because %3$s *Remove* it in %2$s under %4$s.'), $webhook['name'], $connection->name, ReaderMessage::of($removed), SettingsPath::of('Settings', 'Connect')),
                    'error' => true,
                ];
                continue;
            }
            $this->eventRecorder->record(EventType::SettingsChanged, sprintf('Removed the webhook "%s" from %s, because its trigger "%s" was deleted.', $webhook['name'], $connection->name, $trigger->name));
            $lines[] = ['line' => sprintf('Removed the webhook "%s" from %s.', $webhook['name'], $connection->name), 'error' => false];
        }

        return $lines;
    }

    /**
     * One app's answer to the check, and whether the app could not reach Tabularr at the address.
     *
     * @return array{array{id: string, name: string, added: bool, reached: bool, line: string}, bool}
     */
    private function checkOne(Connection $connection, Trigger $trigger, string $address): array
    {
        $setup = $this->webhookSetups->forType($connection->type);
        $held = $setup?->webhooks($connection)->log($this->resultHandler, __METHOD__);
        $added = $held !== null && $held->isSuccess() && array_any($held->getValue(), static fn(array $webhook): bool => self::isOwn($webhook, $trigger));
        $answer = $this->reachCheck->check([$connection->id => $address])[0] ?? null;
        $reach = $answer['reach'] ?? '';
        $reached = $reach === MediaManagerWebhookReach::Reached->value;
        $unreached = in_array($reach, [MediaManagerWebhookReach::Refused->value, MediaManagerWebhookReach::NoAnswer->value], true);
        $line = match (true) {
            $answer === null => sprintf('Tabularr could not ask %s to send its test message.', $connection->name),
            $reached => sprintf('%s %s at %s.', $connection->name, AppReachCheck::reachLabel($reach), $address),
            $unreached => sprintf('%s tried %s and %s, so it cannot reach Tabularr there.', $connection->name, $address, AppReachCheck::reachLabel($reach)),
            default => $answer['detail'],
        };

        return [['id' => $connection->id, 'name' => $connection->name, 'added' => $added, 'reached' => $reached, 'line' => $line], $unreached];
    }

    /**
     * Adds the webhook to one app, unless the app holds a webhook of that name that is not this
     * trigger's own, and removes the trigger's own webhook under an earlier name, which a renamed
     * trigger leaves behind and which would call the trigger a second time. It also answers whether
     * the app added nothing because it could not reach Tabularr at the address.
     *
     * @return array{array{id: string, name: string, added: bool, line: string}, bool}
     */
    private function addOne(Connection $connection, Trigger $trigger, MediaManagerWebhook $webhook, string $address): array
    {
        $setup = $this->webhookSetups->forType($connection->type);
        $held = $setup?->webhooks($connection)->log($this->resultHandler, __METHOD__);
        if ($setup === null || $held === null || $held->isFailure()) {
            return [$this->refusal($connection, $held === null ? 'Tabularr cannot add a webhook to ' . $connection->name . '.' : ReaderMessage::of($held)), false];
        }
        $same = null;
        foreach ($held->getValue() as $existing) {
            if (strcasecmp($existing['name'], $webhook->name) === 0) {
                $same = $existing;
            }
        }
        if ($same !== null && TriggerHookPath::segmentIn($same['url']) !== $trigger->uid) {
            $template = TriggerHookPath::segmentIn($same['url']) !== ''
                ? '%1$s already holds a webhook named "%2$s" for another trigger, which calls Tabularr at %3$s, so Tabularr changed nothing. Rename this trigger, or remove that webhook in %1$s, then try again.'
                : '%1$s already holds a webhook named "%2$s" that Tabularr did not add, which calls %3$s, so Tabularr changed nothing. Rename this trigger, or rename or remove that webhook in %1$s, then try again.';

            $calls = UrlRedactor::origin($same['url']);

            return [$this->refusal($connection, sprintf($template, $connection->name, $same['name'], $calls === '' ? 'no address' : $calls)), false];
        }

        // The app's own test of the webhook carries the token, so the address is proved with the check
        // code first, and an address where another server answers never receives the token.
        $proof = $this->reachCheck->reach($connection, $address);
        if ($proof->isFailure()) {
            return [$this->refusal($connection, ReaderMessage::of($proof)), false];
        }
        $reach = $proof->getValue()->reach;
        if ($reach !== MediaManagerWebhookReach::Reached) {
            return [$this->refusal($connection, sprintf('%s tried %s and %s, so Tabularr sent it no token and added no webhook.', $connection->name, $address, AppReachCheck::reachLabel($reach->value))), true];
        }

        $installed = $setup->install($connection, $webhook)->log($this->resultHandler, __METHOD__);
        if ($installed->isFailure()) {
            $reason = $installed->getFailureReason();
            if (!in_array($reason, [MediaManagerWebhookSaveFailure::TestUnanswered, MediaManagerWebhookSaveFailure::TestFailed], true)) {
                return [$this->refusal($connection, ReaderMessage::of($installed)), false];
            }
            // The app's own words, which the log keeps, read as a stack of .NET messages, so the
            // line says what they mean in a few words.
            $line = sprintf('%s saved no webhook, because it could not reach Tabularr at %s: %s.', $connection->name, $address, self::cause($installed));

            return [$this->refusal($connection, $line), true];
        }
        foreach ($held->getValue() as $earlier) {
            if (strcasecmp($earlier['name'], $webhook->name) !== 0 && str_starts_with($earlier['name'], self::NAME_PREFIX) && self::isOwn($earlier, $trigger)) {
                $setup->remove($connection, $earlier['id'], $earlier['name'])->log($this->resultHandler, __METHOD__);
            }
        }
        $this->eventRecorder->record(EventType::SettingsChanged, sprintf('Added the webhook "%s" to %s for the trigger "%s".', $webhook->name, $connection->name, $trigger->name));
        $this->logger->info(sprintf('Added the webhook "%s" to %s, which calls Tabularr at %s.', LogText::name($webhook->name), LogText::name($connection->name), UrlRedactor::redact($address)), LogCategory::forClass(self::class));

        return [[
            'id'    => $connection->id,
            'name'  => $connection->name,
            'added' => true,
            'line'  => sprintf('%s the webhook "%s" in %s, and %s reached Tabularr at %s.', $same === null ? 'Added' : 'Updated', $webhook->name, $connection->name, $connection->name, $address),
        ], false];
    }

    /**
     * An app's answer when it added no webhook.
     *
     * @return array{id: string, name: string, added: bool, line: string}
     */
    private function refusal(Connection $connection, string $line): array
    {
        return ['id' => $connection->id, 'name' => $connection->name, 'added' => false, 'line' => $line];
    }

    /**
     * The sentence that names Tabularr Address as the fix, once for every app that could not reach
     * Tabularr, or an empty string when each did.
     *
     * @param list<string> $names the apps that could not reach Tabularr
     */
    private static function fix(array $names): string
    {
        if ($names === []) {
            return '';
        }

        return sprintf(NameMark::fromStars('Set *Tabularr Address* on %s to an address that %s can reach.'), SettingsPath::General->value, ListWords::joined($names));
    }

    /**
     * What an app got when its test of the address failed, in a few words: a refused connection,
     * a name that did not resolve, or no answer.
     *
     * @param Result<mixed> $installed
     */
    private static function cause(Result $installed): string
    {
        $words = ReaderMessage::of($installed);

        return match (true) {
            $installed->getFailureReason() === MediaManagerWebhookSaveFailure::TestUnanswered => 'it got no answer',
            stripos($words, 'refused') !== false => 'the connection was refused',
            preg_match('~no such host|name or service not known|nodename nor servname|name does not resolve|could not resolve~i', $words) === 1 => 'the name did not resolve',
            default => 'it got no answer',
        };
    }

    /**
     * Whether a webhook is one Tabularr added that calls this trigger: one of the trigger wizard's,
     * whose name starts with {@see NAME_PREFIX}, or the one Setup adds.
     *
     * @param array{id: int, name: string, url: string} $webhook
     */
    private static function isOwn(array $webhook, Trigger $trigger): bool
    {
        $named = str_starts_with($webhook['name'], self::NAME_PREFIX) || strcasecmp($webhook['name'], SetupTriggers::WEBHOOK_NAME) === 0;

        return $named && $trigger->uid !== '' && TriggerHookPath::segmentIn($webhook['url']) === $trigger->uid;
    }

    /** @return list<Connection> the enabled connections of the source's app that a webhook setup serves */
    private function connectionsOf(string $source): array
    {
        return array_values(array_filter(
            $this->connectionRegistry->getEnabledConnections(),
            fn(Connection $connection): bool => $connection->type === $source && $this->webhookSetups->forType($connection->type) !== null,
        ));
    }

    /**
     * The trigger, when it exists and its app is one whose webhook this writes.
     *
     * @return Result<Trigger>
     */
    private function mediaManagerTrigger(int $triggerId): Result
    {
        $found = $this->triggerRepository->getById($triggerId)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return Result::invalidArgumentFailure('This trigger no longer exists. Close the dialog and open it again.', LogLevel::Notice);
        }
        $trigger = $found->getValue();
        if ($this->webhookSetups->forType($trigger->source) === null) {
            return Result::invalidArgumentFailure('Tabularr can add a webhook for a trigger of Sonarr, Radarr, or Lidarr only.', LogLevel::Notice);
        }

        return Result::successWithObject($trigger, 'Found the trigger.', LogLevel::Debug);
    }
}
