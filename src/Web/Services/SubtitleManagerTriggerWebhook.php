<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Auth\ApiTokenRepository;
use App\Auth\ApiTokenService;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerWebhookSetups;
use App\Tasks\Triggers\Trigger;
use App\Tasks\Triggers\TriggerHookPath;
use App\Tasks\Triggers\TriggerRepository;

/**
 * Writes a Bazarr trigger of Settings → Triggers into the webhook of a subtitle manager
 * connection, with the trigger's token as the password, so the person copies nothing.
 *
 * Bazarr keeps one webhook address. An address there that is not this trigger, and not a hook of
 * a trigger this install no longer holds, is something the person may rely on, so the first write
 * answers it instead of replacing it, and only a second write that says the person answered
 * Replace writes over it.
 */
final readonly class SubtitleManagerTriggerWebhook
{
    public function __construct(
        private ConnectionRegistry $connectionRegistry,
        private SubtitleManagerWebhookSetups $webhookSetups,
        private TriggerRepository $triggerRepository,
        private ApiTokenRepository $apiTokenRepository,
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

        $installed = $setup->install($connection, $url, $model->token)->log($this->resultHandler, __METHOD__);
        if ($installed->isFailure()) {
            return Result::dependencyFailure(ReaderMessage::of($installed), LogLevel::Notice)->withCause($installed);
        }
        $this->eventRecorder->record(EventType::SettingsChanged, sprintf('The webhook of %s now calls the trigger "%s".', $connection->name, $trigger->name));
        $this->logger->info(sprintf('Wrote the webhook of %s, calling %s.', $connection->name, UrlRedactor::redact($url)), LogCategory::forClass(self::class));

        return Result::successWithArray([
            'written' => true,
            'current' => '',
            'message' => sprintf('%s now calls this trigger. Use Test Connection in %s to check that it reaches Tabularr.', $connection->name, $connection->name),
        ], 'Webhook written.', LogLevel::Info);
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
