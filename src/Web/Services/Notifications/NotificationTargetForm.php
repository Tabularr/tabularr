<?php

declare(strict_types=1);

namespace App\Web\Services\Notifications;

use App\Config\Model\PathMapper;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\InvalidUtf8;
use App\Library\Libraries\LibraryRepository;
use App\Notifications\Apprise\AppriseTargetModule;
use App\Notifications\Apprise\AppriseTargetSender;
use App\Notifications\ChatMessageChoices;
use App\Notifications\Discord\DiscordTargetModule;
use App\Notifications\Discord\DiscordTargetSender;
use App\Notifications\NotificationConditions;
use App\Notifications\NotificationEventType;
use App\Notifications\NotificationTarget;
use App\Notifications\NotificationTargetRepository;
use App\Notifications\NotificationTargetTypes;
use App\Notifications\Ntfy\NtfyTargetModule;
use App\Notifications\Ntfy\NtfyTargetSender;
use App\Notifications\Script\ScriptTargetModule;
use App\Notifications\Script\ScriptTargetSender;
use App\Notifications\Webhook\WebhookSignature;
use App\Notifications\Webhook\WebhookTargetModule;
use App\Notifications\Webhook\WebhookTargetSender;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Http\Request;

/**
 * Reads and checks what the Notifications dialog posts for one target.
 *
 * A blank address, header or token field keeps the stored value, as a connection's key does,
 * and a new webhook target mints its signing secret here. A stored token or header set follows
 * an edit only while the address still names the same server, because it is a credential for
 * that server. A Script target names its file and
 * its time limit, clamped to the allowed range, an Apprise target its optional tag, and a
 * Discord target the optional name it posts under. Each
 * event's conditions go through
 * {@see NotificationConditions}, and the tasks and libraries they name must exist. A chat or
 * push target's message choices go through {@see ChatMessageChoices}, kept for the events it
 * receives. The target type's sender has the last word on whether the merged target can be
 * sent.
 */
final class NotificationTargetForm
{
    /** The longest name a target takes, as a trigger's. */
    public const int NAME_MAX_LENGTH = 120;

    /** The kinds that store an address, and for ntfy a token, and take message choices. */
    private const array CHAT_KINDS = [DiscordTargetModule::KIND, NtfyTargetModule::KIND, AppriseTargetModule::KIND];

    /** Headers the sender writes itself, which a target may not set. */
    private const array RESERVED_HEADERS = ['content-type', 'content-length', 'host', 'user-agent', 'webhook-id', 'webhook-timestamp', 'webhook-signature'];

    public function __construct(
        private readonly NotificationTargetTypes $types,
        private readonly NotificationTargetRepository $targets,
        private readonly TaskRegistry $taskRegistry,
        private readonly LibraryRepository $libraries,
    ) {}

    /**
     * The draft the request describes, or a refusal a person can act on. `$stored` is the
     * target an edit replaces, or null for a new one.
     *
     * @return Result<NotificationTargetDraft>
     */
    public function read(Request $request, ?NotificationTarget $stored): Result
    {
        $name = trim($request->getStringInput('name'));
        if ($name === '') {
            return $this->refused('A target needs a name.');
        }
        if (InvalidUtf8::isIn($name)) {
            return $this->refused('A target name must be valid UTF-8 text.');
        }
        if (mb_strlen($name) > self::NAME_MAX_LENGTH) {
            return $this->refused('A target name is at most ' . self::NAME_MAX_LENGTH . ' characters.');
        }
        $taken = $this->targets->findIdByName($name);
        if ($taken->isFailure()) {
            return $taken;
        }
        if ($taken->getValue() > 0 && $taken->getValue() !== ($stored->id ?? 0)) {
            return $this->refused('A target named "' . $name . '" already exists.');
        }

        $kind = $stored !== null ? $stored->kind : trim($request->getStringInput('kind'));
        $sender = $this->types->sender($kind);
        if ($this->types->find($kind) === null || $sender === null) {
            return $this->refused('No target type named "' . $kind . '" is installed.');
        }

        $secrets = $this->secrets($request, $kind, $stored);
        if ($secrets->isFailure()) {
            return $secrets;
        }
        $pathMappings = $this->pathMappings($request);
        if ($pathMappings->isFailure()) {
            return $pathMappings;
        }
        $subscriptions = $this->subscriptions($request);
        if ($subscriptions->isFailure()) {
            return $subscriptions;
        }

        $settings = $stored->settings ?? [];
        $scriptName = null;
        if ($kind === ScriptTargetModule::KIND) {
            $scriptName = trim($request->getStringInput('script'));
            if ($scriptName === '') {
                return $this->refused('Choose the script this target runs.');
            }
            $settings[ScriptTargetSender::SETTING_TIME_LIMIT] = ScriptTargetSender::clampTimeLimit($request->getStringInput('time_limit'));
        }
        if ($kind === DiscordTargetModule::KIND) {
            $postAs = trim($request->getStringInput('post_as'));
            if ($postAs === '') {
                unset($settings[DiscordTargetSender::SETTING_POST_AS]);
            } else {
                $settings[DiscordTargetSender::SETTING_POST_AS] = $postAs;
            }
        }
        if ($kind === AppriseTargetModule::KIND) {
            $tag = trim($request->getStringInput(AppriseTargetSender::SETTING_TAG));
            if ($tag === '') {
                unset($settings[AppriseTargetSender::SETTING_TAG]);
            } else {
                $settings[AppriseTargetSender::SETTING_TAG] = $tag;
            }
        }
        if (in_array($kind, self::CHAT_KINDS, true)) {
            $raw = $request->getBodyParam('messages');
            $messages = ChatMessageChoices::normalize(is_array($raw) ? $raw : []);
            if ($messages->isFailure()) {
                return $this->refused(ReaderMessage::of($messages));
            }
            $kept = array_intersect_key($messages->getValue(), $subscriptions->getValue());
            if ($kept === []) {
                unset($settings[ChatMessageChoices::SETTING]);
            } else {
                $settings[ChatMessageChoices::SETTING] = $kept;
            }
        }

        $draft = new NotificationTargetDraft($name, $kind, $settings, $secrets->getValue(), $pathMappings->getValue(), $subscriptions->getValue(), $scriptName);
        $refusal = $sender->refusal(self::asTarget($draft, $stored));
        if ($refusal !== null) {
            return $this->refused($refusal);
        }

        return Result::successWithObject($draft, 'Notification target read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Extra headers as the dialog writes them, one `Name: value` per line, or null for a line
     * without a name, a colon or a value.
     *
     * @return array<string, string>|null
     */
    public static function parseHeaders(string $text): ?array
    {
        $headers = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $colon = strpos($line, ':');
            if ($colon === false) {
                return null;
            }
            $name = trim(substr($line, 0, $colon));
            $value = trim(substr($line, $colon + 1));
            if ($name === '' || $value === '' || preg_match(WebhookTargetSender::HEADER_NAME_PATTERN, $name) !== 1) {
                return null;
            }
            $headers[$name] = $value;
        }

        return $headers;
    }

    /**
     * Stored headers as the dialog shows them after a reveal.
     *
     * @param array<mixed> $headers
     */
    public static function headersText(array $headers): string
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . Cast::toString($value);
        }

        return implode("\n", $lines);
    }

    /** The target the sender judges, the stored one with the draft's fields. */
    private static function asTarget(NotificationTargetDraft $draft, ?NotificationTarget $stored): NotificationTarget
    {
        return new NotificationTarget(
            $stored->id ?? 0,
            $draft->name,
            $draft->kind,
            $stored->isEnabled ?? true,
            $draft->settings,
            $draft->secrets,
            $draft->pathMappings,
            $draft->scriptName,
            $stored?->scriptSha256,
            $stored->createdAt ?? '',
            $stored->updatedAt ?? '',
        );
    }

    /**
     * The stored secrets with the posted ones in their place. A webhook keeps its address and
     * headers when the fields arrive blank, and a new one mints its signing secret.
     *
     * @return Result<array<string, mixed>>
     */
    private function secrets(Request $request, string $kind, ?NotificationTarget $stored): Result
    {
        $secrets = $stored->secrets ?? [];
        if (in_array($kind, self::CHAT_KINDS, true)) {
            return $this->chatSecrets($request, $kind, $secrets);
        }
        if ($kind !== WebhookTargetModule::KIND) {
            /** @var Result<array<string, mixed>> $kept */
            $kept = Result::successWithArray($secrets);
            return $kept;
        }

        $url = trim($request->getStringInput(WebhookTargetSender::SECRET_URL));
        if ($url !== '') {
            if (!self::sameServer($secrets[WebhookTargetSender::SECRET_URL] ?? null, $url)) {
                unset($secrets[WebhookTargetSender::SECRET_HEADERS]);
            }
            $secrets[WebhookTargetSender::SECRET_URL] = $url;
        }
        $headersText = $request->getStringInput(WebhookTargetSender::SECRET_HEADERS);
        if (trim($headersText) !== '') {
            $headers = self::parseHeaders($headersText);
            if ($headers === null) {
                return $this->refused('Write each header on its own line as a name, a colon, and a value.');
            }
            foreach (array_keys($headers) as $header) {
                if (in_array(strtolower($header), self::RESERVED_HEADERS, true)) {
                    return $this->refused('The ' . $header . ' header is written by Tabularr, so a target cannot set it.');
                }
            }
            $secrets[WebhookTargetSender::SECRET_HEADERS] = $headers;
        } elseif ($request->getBoolInput('headers_cleared')) {
            unset($secrets[WebhookTargetSender::SECRET_HEADERS]);
        }
        if (!is_string($secrets[WebhookTargetSender::SECRET_SIGNING] ?? null) || $secrets[WebhookTargetSender::SECRET_SIGNING] === '') {
            $secrets[WebhookTargetSender::SECRET_SIGNING] = WebhookSignature::mintSecret();
        }

        /** @var Result<array<string, mixed>> $result */
        $result = Result::successWithArray($secrets);
        return $result;
    }

    /**
     * The stored secrets of a Discord, ntfy or Apprise target with the posted ones in their
     * place. A blank address or token keeps the stored one, and ntfy's token can be removed.
     *
     * @param array<string, mixed> $secrets
     * @return Result<array<string, mixed>>
     */
    private function chatSecrets(Request $request, string $kind, array $secrets): Result
    {
        $urlSecret = match ($kind) {
            NtfyTargetModule::KIND => NtfyTargetSender::SECRET_URL,
            AppriseTargetModule::KIND => AppriseTargetSender::SECRET_URL,
            default => DiscordTargetSender::SECRET_URL,
        };
        $url = trim($request->getStringInput('url'));
        if ($url !== '') {
            if ($kind === NtfyTargetModule::KIND && !self::sameServer($secrets[$urlSecret] ?? null, $url)) {
                unset($secrets[NtfyTargetSender::SECRET_TOKEN]);
            }
            $secrets[$urlSecret] = $url;
        }
        if ($kind === NtfyTargetModule::KIND) {
            $token = trim($request->getStringInput(NtfyTargetSender::SECRET_TOKEN));
            if ($token !== '') {
                $secrets[NtfyTargetSender::SECRET_TOKEN] = $token;
            } elseif ($request->getBoolInput('token_cleared')) {
                unset($secrets[NtfyTargetSender::SECRET_TOKEN]);
            }
        }

        /** @var Result<array<string, mixed>> $result */
        $result = Result::successWithArray($secrets);
        return $result;
    }

    /**
     * Whether `$posted` names the server the stored address names: the same scheme, host and
     * port. An address with nothing stored before it has no credential to carry, so it counts
     * as the same.
     */
    private static function sameServer(mixed $stored, string $posted): bool
    {
        if (!is_string($stored) || $stored === '') {
            return true;
        }
        $origin = static function (string $url): ?string {
            $parts = parse_url($url);
            if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
                return null;
            }
            $scheme = strtolower($parts['scheme']);

            return $scheme . '://' . strtolower($parts['host']) . ':' . ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        };
        $before = $origin($stored);

        return $before !== null && $before === $origin($posted);
    }

    /**
     * The path rules in the order posted. A row with one half filled in is refused, and a blank
     * row is skipped.
     *
     * @return Result<list<array{remote: string, local: string}>>
     */
    private function pathMappings(Request $request): Result
    {
        $raw = $request->getBodyParam('path_mappings');
        $mappings = [];
        foreach (is_array($raw) ? $raw : [] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $remote = PathMapper::normalizePrefix(Cast::toString($entry['remote'] ?? ''));
            $local = PathMapper::normalizePrefix(Cast::toString($entry['local'] ?? ''));
            if ($remote === '' && $local === '') {
                continue;
            }
            if ($remote === '' || $local === '') {
                return $this->refused('A path rule needs both halves: the path the receiver reads and the path it means here.');
            }
            $mappings[] = ['remote' => $remote, 'local' => $local];
        }

        /** @var Result<list<array{remote: string, local: string}>> $result */
        $result = Result::successWithArray($mappings);
        return $result;
    }

    /**
     * The events posted, each with its conditions read and every task and library it names
     * checked.
     *
     * @return Result<array<string, array<string, mixed>>>
     */
    private function subscriptions(Request $request): Result
    {
        $raw = $request->getBodyParam('events');
        $libraryIds = array_keys($this->libraries->loadNameMap());
        $subscriptions = [];
        foreach (is_array($raw) ? $raw : [] as $kind => $conditions) {
            $type = NotificationEventType::tryFrom(Cast::toString($kind));
            if ($type === null || $type->optionName() === null) {
                return $this->refused('A target cannot receive "' . Cast::toString($kind) . '".');
            }
            /** @var array<string, mixed> $posted */
            $posted = is_array($conditions) ? $conditions : [];
            $read = NotificationConditions::normalize($type, $posted);
            if ($read->isFailure()) {
                return $read;
            }
            $normalized = $read->getValue();
            foreach (Cast::toStringList($normalized[NotificationConditions::TASKS] ?? []) as $taskKey) {
                if ($this->taskRegistry->get($taskKey) === null) {
                    return $this->refused($type->optionName() . ' names a task this install does not have.');
                }
            }
            foreach (Cast::toPositiveIntList($normalized[NotificationConditions::LIBRARIES] ?? []) as $libraryId) {
                if (!in_array($libraryId, $libraryIds, true)) {
                    return $this->refused($type->optionName() . ' names a library this install does not have.');
                }
            }
            $subscriptions[$type->value] = $normalized;
        }

        /** @var Result<array<string, array<string, mixed>>> $result */
        $result = Result::successWithArray($subscriptions);
        return $result;
    }

    /** @return Result<never> */
    private function refused(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
