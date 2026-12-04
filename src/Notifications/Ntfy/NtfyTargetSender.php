<?php

declare(strict_types=1);

namespace App\Notifications\Ntfy;

use App\Config\SettingsRegistry;
use App\Core\AppAddress;
use App\Core\AppVersion;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Notifications\ChatMessageChoices;
use App\Notifications\ChatNotification;
use App\Notifications\ChatPoster;
use App\Notifications\ChatText;
use App\Notifications\HttpNotificationTargetSender;
use App\Notifications\NotificationAddress;
use App\Notifications\NotificationDelivery;
use App\Notifications\NotificationHttpRequest;
use App\Notifications\NotificationPosters;
use App\Notifications\NotificationTarget;
use App\Notifications\NotificationTone;

/**
 * Publishes each event to an ntfy topic by ntfy's JSON publish: the title, the sentence and a
 * Markdown list of the facts, an emoji tag for the tone, and the app link as the click action
 * and a view button beside the extra links.
 *
 * The target stores the topic's address, such as `https://ntfy.sh/alerts`, as the secret
 * `url`, because a topic on a public server is its own password. The JSON goes to the
 * server's root with the topic in the body. An access token in the secret `token` is sent as
 * a Bearer header, and a user name and password in the address as Basic. A failure is sent at
 * high priority, user text is escaped, and the message stays within the 4,096 bytes ntfy sends
 * as text.
 *
 * A title's poster is the body of a publish to the topic's own address, with the rest in
 * headers, because ntfy's JSON publish attaches only a file it fetches itself. A header value
 * that is not plain ASCII is written as an RFC 2047 word. ntfy reads a backslash and an `n`
 * in a header message as a line break, so an escaped backslash before an `n` is written as
 * `&#92;` there, which its Markdown shows as the backslash.
 */
final class NtfyTargetSender implements HttpNotificationTargetSender
{
    /** The stored secret holding the topic's address. */
    public const string SECRET_URL = 'url';

    /** The stored secret holding an access token, which is optional. */
    public const string SECRET_TOKEN = 'token';

    /** The longest message ntfy sends as text rather than as an attachment, in bytes. */
    public const int MESSAGE_MAX_BYTES = 4096;

    /** The priority a failure is sent at, ntfy's "high". */
    public const int FAILURE_PRIORITY = 4;

    /** The most bytes one fact's value takes in the message. */
    public const int FACT_MAX_BYTES = 512;

    /** The most action buttons ntfy shows on one message. */
    public const int ACTIONS_MAX = 3;

    /** The largest poster sent, the 15 MiB a file that ntfy.sh and a server's default allow. */
    public const int POSTER_MAX_BYTES = 15 * 1024 * 1024;

    /** The answers that prove ntfy posted nothing, such as a server with attachments off or over its quota. */
    public const array POSTER_REFUSALS = [400, 413];

    /** The emoji tag of each tone, which ntfy shows before the title. */
    public const array TAGS = [
        NotificationTone::Success->value => 'white_check_mark',
        NotificationTone::Failure->value => 'x',
        NotificationTone::Warning->value => 'warning',
        NotificationTone::Info->value    => 'information_source',
    ];

    /** The characters ntfy's Markdown reads as formatting inside a line, which a backslash shows as themselves. */
    private const array MARKDOWN = ['\\', '*', '_', '~', '`', '|', '<', '>', '[', ']', '#'];

    /** The characters that start a list, a heading underline or a rule where they open a line. */
    private const array LINE_MARKDOWN = ['-', '+', '='];

    /** A topic name: letters, digits, underscores and hyphens, at most 64. */
    private const string TOPIC_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

    public function __construct(
        private readonly AppAddress $address,
        private readonly NotificationPosters $posters,
    ) {}

    /** The request's limit and the round's poster budget, which the claim then holds for. */
    public function timeLimitSeconds(NotificationTarget $target): int
    {
        return SettingsRegistry::NOTIFICATIONS_WEBHOOK_TIMEOUT_SECONDS + SettingsRegistry::NOTIFICATIONS_POSTER_BUDGET_SECONDS;
    }

    public function refusal(NotificationTarget $target): ?string
    {
        $address = self::address($target);
        if ($address === null || $address->query !== '' || self::topic($address) === null) {
            return 'The ntfy target "' . $target->name . '" has no topic address, such as https://ntfy.sh/your-topic.';
        }
        if (preg_match('/[\r\n]/', self::token($target)) === 1) {
            return 'The ntfy target "' . $target->name . '" holds an access token that cannot be sent.';
        }

        return null;
    }

    /** @return Result<NotificationHttpRequest> */
    public function request(NotificationTarget $target, NotificationDelivery $delivery, int $timestamp, ?\Closure $outOfTime = null): Result
    {
        $refusal = $this->refusal($target);
        $address = self::address($target);
        $topic = $address === null ? null : self::topic($address);
        $chat = ChatNotification::fromEnvelope($delivery->body, $this->address, $this->posters, ChatMessageChoices::of($target), $outOfTime);
        if ($refusal !== null || $address === null || $topic === null || $chat === null) {
            return Result::invalidArgumentFailure($refusal ?? 'The delivery holds no event to send.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        $publish = [
            'topic'    => $topic,
            'title'    => $chat->title,
            'message'  => self::message($chat),
            'markdown' => true,
            'tags'     => [self::TAGS[$chat->tone->value]],
        ];
        if ($chat->tone === NotificationTone::Failure) {
            $publish['priority'] = self::FAILURE_PRIORITY;
        }
        if ($chat->link !== null) {
            $publish['click'] = $chat->link;
        }
        $actions = self::actions($chat);
        if ($actions !== []) {
            $publish['actions'] = $actions;
        }

        $shared = ['User-Agent: ' . AppVersion::NAME . '/' . AppVersion::full()];
        $token = self::token($target);
        if ($token !== '') {
            $shared[] = 'Authorization: Bearer ' . $token;
        } elseif ($address->authorization !== null) {
            $shared[] = $address->authorization;
        }
        $root = substr($address->path, 0, (int) strrpos(rtrim($address->path, '/'), '/') + 1);
        $body = Json::encodeDisplayValue($publish);
        if ($body === null) {
            return Result::invalidArgumentFailure('The event could not be written as JSON.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        $plain = new NotificationHttpRequest($address->url($root), ['Content-Type: application/json', ...$shared], $body);
        $poster = $chat->poster === null ? null : ChatPoster::fit($chat->poster, self::POSTER_MAX_BYTES);
        $headers = $poster === null ? null : self::posterHeaders($publish, $poster);
        if ($poster === null || $headers === null) {
            return Result::successWithObject($plain, 'ntfy request built.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $request = new NotificationHttpRequest($address->url(), [...$headers, ...$shared], $poster->bytes, $plain, self::POSTER_REFUSALS);

        return Result::successWithObject($request, 'ntfy request built with a poster.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The headers of a publish whose body is the poster, or null when its message would pass
     * the bytes ntfy sends as text once its backslashes are written for a header.
     *
     * @param array<string, mixed> $publish
     * @return list<string>|null
     */
    private static function posterHeaders(array $publish, ChatPoster $poster): ?array
    {
        $message = str_replace('\\\\n', '&#92;n', Cast::toString($publish['message']));
        if (strlen($message) > self::MESSAGE_MAX_BYTES) {
            return null;
        }
        $headers = [
            'Content-Type: ' . $poster->contentType,
            'X-Filename: ' . $poster->fileName,
            'X-Title: ' . self::headerValue(Cast::toString($publish['title'])),
            'X-Message: ' . self::headerValue($message),
            'X-Markdown: yes',
            'X-Tags: ' . implode(',', Cast::toStringList($publish['tags'])),
        ];
        if (isset($publish['priority'])) {
            $headers[] = 'X-Priority: ' . Cast::toString($publish['priority']);
        }
        if (isset($publish['click'])) {
            $headers[] = 'X-Click: ' . self::headerValue(Cast::toString($publish['click']));
        }
        if (isset($publish['actions'])) {
            $headers[] = 'X-Actions: ' . self::headerValue((string) Json::encodeDisplayValue($publish['actions']));
        }

        return $headers;
    }

    /** A header value as it is when it is printable ASCII, and as an RFC 2047 word otherwise. */
    private static function headerValue(string $value): string
    {
        return preg_match('/^[\x20-\x7E]*$/', $value) === 1 ? $value : '=?UTF-8?B?' . base64_encode($value) . '?=';
    }

    /**
     * The escaped sentence, then a Markdown list of the facts with bold labels, within the
     * bytes ntfy sends as text. Each value is cut first, and then the sentence gives way.
     */
    public static function message(ChatNotification $chat): string
    {
        $lines = [];
        foreach ($chat->facts as $fact) {
            $lines[] = '- **' . $fact->label . ':** ' . ChatText::fit(ChatText::pieces($fact->value, self::MARKDOWN, self::LINE_MARKDOWN), self::FACT_MAX_BYTES, strlen(...));
        }
        $facts = $lines === [] ? '' : "\n\n" . implode("\n", $lines);
        $room = max(strlen(ChatText::ELLIPSIS), self::MESSAGE_MAX_BYTES - strlen($facts));

        return ChatText::fit(ChatText::pieces($chat->message, self::MARKDOWN, self::LINE_MARKDOWN), $room, strlen(...)) . $facts;
    }

    /**
     * View buttons for Open in Tabularr and the extra links, at most the three ntfy shows.
     *
     * @return list<array{action: string, label: string, url: string}>
     */
    private static function actions(ChatNotification $chat): array
    {
        $actions = [];
        if ($chat->link !== null) {
            $actions[] = ['action' => 'view', 'label' => 'Open in ' . AppVersion::NAME, 'url' => $chat->link];
        }
        foreach ($chat->links as $link) {
            $actions[] = ['action' => 'view', 'label' => $link->label, 'url' => $link->url];
        }

        return array_slice($actions, 0, self::ACTIONS_MAX);
    }

    /** The topic, the address's last path segment, or null when it is not a topic name. */
    private static function topic(NotificationAddress $address): ?string
    {
        $segments = explode('/', rtrim($address->path, '/'));
        $topic = (string) end($segments);

        return preg_match(self::TOPIC_PATTERN, $topic) === 1 ? $topic : null;
    }

    private static function address(NotificationTarget $target): ?NotificationAddress
    {
        $url = $target->secrets[self::SECRET_URL] ?? null;

        return is_string($url) ? NotificationAddress::parse($url) : null;
    }

    private static function token(NotificationTarget $target): string
    {
        $token = $target->secrets[self::SECRET_TOKEN] ?? null;

        return is_string($token) ? trim($token) : '';
    }
}
