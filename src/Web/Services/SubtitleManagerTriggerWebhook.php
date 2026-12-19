<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Auth\ApiTokenRepository;
use App\Auth\ApiTokenService;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerWebhookSetups;
use App\Tasks\Triggers\Trigger;
use App\Tasks\Triggers\TriggerHookPath;
use App\Tasks\Triggers\TriggerRepository;
use App\Web\Http\RequestTimeLimit;
use App\Web\Setup\AppReachCheck;

/**
 * Writes a Bazarr trigger of Settings → Triggers into the webhook of a subtitle manager
 * connection, with the trigger's token as the password, so the person copies nothing.
 *
 * Bazarr keeps one webhook address. An address there that is not this trigger, and not a hook of
 * a trigger this install no longer holds, is something the person may rely on, so the first write
 * answers it instead of replacing it, and only a second write that says the person answered
 * Replace writes over it. Bazarr sends the token at its next subtitle event and has no test message,
 * so the address the URL starts with is proved to lead to this install through
 * {@see AppReachCheck::reachFromHere()} before the token is written. A deleted trigger's webhook is
 * left in Bazarr, because a person may rely on that one address, and {@see linesAfterDelete()}
 * says so.
 */
final readonly class SubtitleManagerTriggerWebhook
{
    /** The longest one read of a Bazarr connection's webhook can take, with 15 seconds for Tabularr's own work. */
    private const int READ_STEP_SECONDS = SettingsRegistry::BAZARR_API_TIMEOUT_SECONDS + 15;

    public function __construct(
        private ConnectionRegistry $connectionRegistry,
        private SubtitleManagerWebhookSetups $webhookSetups,
        private TriggerRepository $triggerRepository,
        private ApiTokenRepository $apiTokenRepository,
        private AppReachCheck $reachCheck,
        private RequestTimeLimit $timeLimit,
        private EventRecorder $eventRecorder,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    /**
     * The enabled connections whose webhook this can write, each by its id and name.
     *
     * @return list<array{id: string, name: string}>
     */
    public function connections(): array
    {
        $connections = [];
        foreach ($this->connectionRegistry->getEnabledConnections() as $connection) {
            if ($this->webhookSetups->forType($connection->type) !== null) {
                $connections[] = ['id' => $connection->id, 'name' => $connection->name];
            }
        }

        return $connections;
    }

    /**
     * Saves the trigger's URL and token in the connection's webhook, unless the webhook calls
     * another address and the person has not answered Replace, in which case it answers that
     * address, with its credentials taken out, and writes nothing.
     *
     * @param string $url the trigger's URL as the wizard shows it, at the address the service calls Tabularr
     * @return Result<array{written: bool, current: string, message: string}>
     */
    public function write(int $triggerId, string $connectionId, string $url, bool $replace): Result
    {
        $found = $this->triggerRepository->getById($triggerId)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return Result::invalidArgumentFailure('This trigger no longer exists. Close the dialog and open it again.', LogLevel::Notice);
        }
        $trigger = $found->getValue();
        $connection = $this->connectionRegistry->getConnection($connectionId);
        $setup = $connection === null || !$connection->enabled ? null : $this->webhookSetups->forType($connection->type);
        if ($connection === null || $setup === null || $trigger->source !== Trigger::SOURCE_BAZARR) {
            return Result::invalidArgumentFailure('Tabularr can set the webhook of an enabled Bazarr connection for a Bazarr trigger only.', LogLevel::Notice);
        }
        $url = trim($url);
        if (!$this->isHookOf($url, $trigger)) {
            return Result::invalidArgumentFailure('The URL must be the URL of this trigger, starting with http:// or https://.', LogLevel::Notice);
        }
        $token = $trigger->tokenId === null ? null : $this->apiTokenRepository->findById($trigger->tokenId)->log($this->resultHandler, __METHOD__);
        $model = $token !== null && $token->isSuccess() ? $token->getValue() : null;
        if ($model === null || !$model->isUsable() || !$model->hasScope(ApiTokenService::SCOPE_TRIGGERS_FIRE)) {
            return Result::invalidArgumentFailure('The token of this trigger no longer works. Choose another token in step 2, then try again.', LogLevel::Notice);
        }

        $held = $setup->installed($connection)->log($this->resultHandler, __METHOD__);
        if ($held->isFailure()) {
            return Result::dependencyFailure(ReaderMessage::of($held), LogLevel::Notice)->withCause($held);
        }
        $current = $held->getValue()->url ?? '';
        if (!$replace && $current !== '' && !$this->isOwnOrDead($current, $trigger, $url)) {
            return Result::successWithArray(['written' => false, 'current' => UrlRedactor::redact($current), 'message' => ''], 'The webhook calls another address.', LogLevel::Debug);
        }

        // Bazarr sends the token at its next subtitle event and has no test message, so this install
        // proves first that the address the URL starts with leads to it.
        $address = substr($url, 0, (int) strpos($url, TriggerHookPath::of($trigger->uid)));
        $proof = $this->reachCheck->reachFromHere($address);
        if ($proof->isFailure()) {
            return Result::dependencyFailure(ReaderMessage::of($proof), LogLevel::Notice)->withCause($proof);
        }
        if (!$proof->getValue()->reached()) {
            return Result::dependencyFailure(sprintf(
                'Tabularr sent its own check message to %1$s and %2$s, so it did not set the webhook of %3$s or send it the token. Check the address at the start of the URL, which is Tabularr Address on %4$s.',
                $address,
                AppReachCheck::reachLabel($proof->getValue()->reach->value),
                LogText::name($connection->name),
                SettingsPath::General->value,
            ), LogLevel::Notice);
        }

        $installed = $setup->install($connection, $url, $model->token)->log($this->resultHandler, __METHOD__);
        if ($installed->isFailure()) {
            return Result::dependencyFailure(ReaderMessage::of($installed), LogLevel::Notice)->withCause($installed);
        }
        $this->eventRecorder->record(EventType::SettingsChanged, sprintf('The webhook of %s now calls the trigger "%s".', $connection->name, $trigger->name));
        $this->logger->info(sprintf('Wrote the webhook of %s, calling %s.', LogText::name($connection->name), UrlRedactor::redact($url)), LogCategory::forClass(self::class));

        return Result::successWithArray([
            'written' => true,
            'current' => '',
            'message' => sprintf(NameMark::fromStars('%s now calls this trigger. Use *Test Connection* in %s to check that it reaches Tabularr.'), $connection->name, $connection->name),
        ], 'Webhook written.', LogLevel::Info);
    }

    /**
     * The lines a deletion of a Bazarr trigger answers: for each Bazarr connection whose one webhook
     * still calls the trigger, that it does and where to clear it, because Tabularr leaves that
     * webhook as it is, and for each one that is turned off or did not answer, that Tabularr could
     * not ask. A trigger of another source has none, and so has a webhook that calls anything else.
     *
     * @return list<array{line: string, error: bool}>
     */
    public function linesAfterDelete(Trigger $trigger): array
    {
        if ($trigger->source !== Trigger::SOURCE_BAZARR || $trigger->uid === '') {
            return [];
        }
        $lines = [];
        foreach ($this->connectionRegistry->getConnections() as $connection) {
            $setup = $connection->type === $trigger->source ? $this->webhookSetups->forType($connection->type) : null;
            if ($setup === null) {
                continue;
            }
            if (!$connection->enabled) {
                $lines[] = ['line' => sprintf('%1$s is turned off, so Tabularr did not ask it. If its webhook calls this trigger, it still does. %2$s', $connection->name, self::whereToClear()), 'error' => true];
                continue;
            }
            $held = $this->timeLimit->step(self::READ_STEP_SECONDS, fn(): Result => $setup->installed($connection)->log($this->resultHandler, __METHOD__));
            if ($held->isFailure()) {
                $lines[] = ['line' => sprintf('%1$s did not answer, so if its webhook calls this trigger, it still does. %2$s', $connection->name, self::whereToClear()), 'error' => true];
                continue;
            }
            $webhook = $held->getValue();
            if ($webhook !== null && TriggerHookPath::segmentIn($webhook->url) === $trigger->uid) {
                $lines[] = ['line' => sprintf('The webhook of %1$s still calls the deleted trigger, because %1$s keeps one webhook, which Tabularr leaves as it is. %2$s', $connection->name, self::whereToClear()), 'error' => true];
            }
        }

        return $lines;
    }

    /** Where a person clears Bazarr's webhook, in each release that has one. */
    private static function whereToClear(): string
    {
        return sprintf(
            'Clear it in Bazarr under %s, or under %s before Bazarr 1.6.1.',
            SettingsPath::of('Settings', 'Application', 'General', 'Incoming Webhooks'),
            SettingsPath::of('Settings', 'General', 'External Integrations'),
        );
    }

    /** Whether a URL is this trigger's hook at an http or https address. */
    private function isHookOf(string $url, Trigger $trigger): bool
    {
        $at = strpos($url, TriggerHookPath::of($trigger->uid));
        if ($trigger->uid === '' || $at === false || $at === 0) {
            return false;
        }
        $rest = substr($url, $at + strlen(TriggerHookPath::of($trigger->uid)));
        $parts = parse_url(substr($url, 0, $at));

        return ($rest === '' || str_starts_with($rest, '/'))
            && is_array($parts)
            && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && ($parts['host'] ?? '') !== '';
    }

    /**
     * Whether the address the webhook calls is this trigger, or a hook at the same address of a
     * trigger this install no longer holds, which nobody relies on.
     */
    private function isOwnOrDead(string $current, Trigger $trigger, string $url): bool
    {
        if (preg_match('~' . preg_quote(TriggerHookPath::PREFIX, '~') . '([0-9a-f]{32}|\d+)(?:/|$)~', $current, $parts) !== 1) {
            return false;
        }
        if ($parts[1] === $trigger->uid) {
            return true;
        }
        $base = strstr($current, TriggerHookPath::PREFIX, true);
        $ownBase = strstr($url, TriggerHookPath::PREFIX, true);
        if ($base === false || $base !== $ownBase) {
            return false;
        }

        return ctype_digit($parts[1]) || $this->triggerRepository->getByUid($parts[1])->isFileNotFoundFailure();
    }
}
