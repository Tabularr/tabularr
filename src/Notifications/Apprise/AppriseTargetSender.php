<?php

declare(strict_types=1);

namespace App\Notifications\Apprise;

use App\Config\SettingsRegistry;
use App\Core\AppAddress;
use App\Core\AppVersion;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\InvalidUtf8;
use App\Core\Utils\Json;
use App\Notifications\ChatFact;
use App\Notifications\ChatMessageChoices;
use App\Notifications\ChatNotification;
use App\Notifications\ChatPoster;
use App\Notifications\ChatText;
use App\Notifications\HttpNotificationTargetSender;
use App\Notifications\MultipartBody;
use App\Notifications\NotificationAddress;
use App\Notifications\NotificationDelivery;
use App\Notifications\NotificationHttpRequest;
use App\Notifications\NotificationPosters;
use App\Notifications\NotificationTarget;

/**
 * Hands each event to a saved configuration on an Apprise API server, through its stateful
 * `/notify/{key}` endpoint, which sends it on to every service the configuration names.
 *
 * The target stores that endpoint's address as the secret `url`, with a user name and
 * password in it when the server asks for Basic credentials. The body carries the title as
 * `title`, the sentence, the facts and the app link as `body` in plain text, and the event's
 * tone as `type`. An optional tag goes as `tag`, which a configuration whose services all carry tags
 * needs, as one with `locked` or `public` access does. Apprise answers 424 when one of its
 * services failed, and that answer is not retried, because a retry would send the event again
 * to the services that received it.
 *
 * Apprise passes the text on as it is, and its Discord service sends it as content that pings
 * `@everyone`, so user text carries a zero-width space after each `@` and `<` and mentions
 * nobody. The title and the body are cut to a bound, the sentence first.
 *
 * A title's poster goes as the multipart field `attach`, with the other fields beside it, and
 * Apprise hands it to each service that takes attachments. A server with attachments off
 * passes the message on without it.
 */
final class AppriseTargetSender implements HttpNotificationTargetSender
{
    /** The stored secret holding the `/notify/{key}` address. */
    public const string SECRET_URL = 'url';

    /** The setting holding the tag sent with each event, absent when none is set. */
    public const string SETTING_TAG = 'tag';

    /** The longest tag a target stores. */
    public const int TAG_MAX_LENGTH = 255;

    /** The longest title sent, in characters. */
    public const int TITLE_MAX_LENGTH = 256;

    /** The longest body sent, in characters, so a long template never floods every service Apprise names. */
    public const int BODY_MAX_LENGTH = 8192;

    /** The most characters one fact's value takes in the body. */
    public const int FACT_MAX_LENGTH = 1024;

    /** The characters a service reads as the start of a mention, each followed by a zero-width space. */
    private const array MENTION_MARKS = ['@', '<'];

    /**
     * The largest poster sent. Apprise takes 200 MB by default and hands the file to services
     * with smaller limits of their own, so this stays well below those.
     */
    public const int POSTER_MAX_BYTES = 5 * 1024 * 1024;

    /** The answers that prove Apprise sent nothing: a refused body, and its proxy's refusal of a large one. */
    public const array POSTER_REFUSALS = [400, 413];

    /** The path of a stateful notify address, whose key Apprise allows 1 to 128 characters. */
    private const string PATH_PATTERN = '#/notify/[A-Za-z0-9_-]{1,128}/?$#';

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
        if ($address === null || $address->query !== '' || preg_match(self::PATH_PATTERN, $address->path) !== 1) {
            return 'The Apprise target "' . $target->name . '" has no Apprise API address ending in /notify/ and a key.';
        }
        $tag = self::tag($target);
        if (InvalidUtf8::isIn($tag)) {
            return 'The Apprise target "' . $target->name . '" has a tag that is not valid UTF-8 text.';
        }
        if (mb_strlen($tag) > self::TAG_MAX_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $tag) === 1) {
            return 'The Apprise target "' . $target->name . '" has a tag longer than ' . self::TAG_MAX_LENGTH . ' characters or one that holds a line break.';
        }

        return null;
    }

    /** The tag the target sends with each event, or "" when it sends none. */
    public static function tag(NotificationTarget $target): string
    {
        $tag = $target->settings[self::SETTING_TAG] ?? null;

        return is_string($tag) ? trim($tag) : '';
    }

    /** @return Result<NotificationHttpRequest> */
    public function request(NotificationTarget $target, NotificationDelivery $delivery, int $timestamp, ?\Closure $outOfTime = null): Result
    {
        $refusal = $this->refusal($target);
        $address = self::address($target);
        $chat = ChatNotification::fromEnvelope($delivery->body, $this->address, $this->posters, ChatMessageChoices::of($target), $outOfTime);
        if ($refusal !== null || $address === null || $chat === null) {
            return Result::invalidArgumentFailure($refusal ?? 'The delivery holds no event to send.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        $fields = [
            'title'  => ChatText::fit(self::inert($chat->title), self::TITLE_MAX_LENGTH, mb_strlen(...)),
            'body'   => self::body($chat),
            'type'   => $chat->tone->value,
            'format' => 'text',
        ];
        $tag = self::tag($target);
        if ($tag !== '') {
            $fields['tag'] = $tag;
        }
        $body = Json::encodeDisplayValue($fields);
        if ($body === null) {
            return Result::invalidArgumentFailure('The event could not be written as JSON.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        $shared = ['Accept: application/json', 'User-Agent: ' . AppVersion::NAME . '/' . AppVersion::full()];
        if ($address->authorization !== null) {
            $shared[] = $address->authorization;
        }
        $plain = new NotificationHttpRequest($address->url(), ['Content-Type: application/json', ...$shared], $body);
        $poster = $chat->poster === null ? null : ChatPoster::fit($chat->poster, self::POSTER_MAX_BYTES);
        if ($poster === null) {
            return Result::successWithObject($plain, 'Apprise request built.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $multipart = MultipartBody::of($fields, 'attach', $poster);
        $request = new NotificationHttpRequest($address->url(), [$multipart->contentType, ...$shared], $multipart->body, $plain, self::POSTER_REFUSALS);

        return Result::successWithObject($request, 'Apprise request built with a poster.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The sentence, a blank line, one "Label: value" line per fact, a blank line and the app
     * link, within {@see BODY_MAX_LENGTH}. Each value is cut first, and then the sentence
     * gives way.
     */
    public static function body(ChatNotification $chat): string
    {
        $measure = mb_strlen(...);
        $tail = '';
        if ($chat->facts !== []) {
            $tail .= "\n\n" . implode("\n", array_map(
                static fn(ChatFact $fact): string => $fact->label . ': ' . ChatText::fit(self::inert($fact->value), self::FACT_MAX_LENGTH, $measure),
                $chat->facts,
            ));
        }
        if ($chat->link !== null) {
            $tail .= "\n\n" . $chat->link;
        }
        $room = max($measure(ChatText::ELLIPSIS), self::BODY_MAX_LENGTH - $measure($tail));

        return ChatText::fit(self::inert($chat->message), $room, $measure) . $tail;
    }

    /**
     * The text's characters, each mention mark followed by a zero-width space, so a cut never
     * parts the two.
     *
     * @return list<string>
     */
    private static function inert(string $text): array
    {
        return array_map(
            static fn(string $character): string => in_array($character, self::MENTION_MARKS, true) ? $character . "\u{200B}" : $character,
            mb_str_split($text),
        );
    }

    private static function address(NotificationTarget $target): ?NotificationAddress
    {
        $url = $target->secrets[self::SECRET_URL] ?? null;

        return is_string($url) ? NotificationAddress::parse($url) : null;
    }
}
