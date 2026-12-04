<?php

declare(strict_types=1);

namespace App\Notifications\Discord;

use App\Config\SettingsRegistry;
use App\Core\AppAddress;
use App\Core\AppVersion;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Notifications\ChatLink;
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
use App\Notifications\NotificationTone;

/**
 * Posts each event to a Discord channel webhook as one embed: the title linking to the app,
 * the sentence, a field per fact, the extra links, a color from the tone, and the app and the
 * event's moment as the footer and timestamp. A Tabularr Address Discord refuses as a url is a
 * link in the Links field instead. A title's poster travels as the message's file
 * and shows as the embed's thumbnail, so Discord never fetches anything from the app.
 *
 * The webhook address carries its token in the path, so it is the stored secret `url`. User
 * text is escaped so a file name never formats the message, and `allowed_mentions` is empty so
 * a name holding `@everyone` pings nobody. Each value is cut to its embed limit, and the
 * description gives way when the embed passes Discord's 6,000 characters. The optional name in
 * `postAs` goes as `username`, in place of the webhook's own.
 */
final class DiscordTargetSender implements HttpNotificationTargetSender
{
    /** The stored secret holding the webhook address. */
    public const string SECRET_URL = 'url';

    /** The setting holding the name each message is posted under, absent when the webhook's own name is used. */
    public const string SETTING_POST_AS = 'postAs';

    /** The longest name Discord takes for a webhook message. */
    public const int POST_AS_MAX_LENGTH = 80;

    /** Text Discord refuses anywhere in a webhook message's name. */
    private const array POST_AS_REFUSED = ['clyde', 'discord'];

    /** Discord's embed limits, in UTF-16 code units as Discord counts them. */
    public const int TITLE_MAX_LENGTH = 256;
    public const int DESCRIPTION_MAX_LENGTH = 4096;
    public const int FIELD_VALUE_MAX_LENGTH = 1024;
    public const int FOOTER_MAX_LENGTH = 2048;
    public const int EMBED_MAX_LENGTH = 6000;

    /** The most fields an embed holds. */
    public const int FIELDS_MAX = 25;

    /** The largest poster sent, half the 20 MiB a file Discord's documents name, so a server's boost tier never matters. */
    public const int POSTER_MAX_BYTES = 10 * 1024 * 1024;

    /** The answers that prove Discord posted nothing, after which the message goes without its poster. */
    public const array POSTER_REFUSALS = [400, 413];

    /** The embed color of each tone. */
    public const array COLORS = [
        NotificationTone::Success->value => 0x2E9E6B,
        NotificationTone::Failure->value => 0xD64545,
        NotificationTone::Warning->value => 0xE0A030,
        NotificationTone::Info->value    => 0x2E8FB8,
    ];

    /** A fact value shorter than this sits inline, beside the facts next to it. */
    private const int INLINE_MAX_LENGTH = 40;

    /** The path of a webhook address, with or without an API version. */
    private const string PATH_PATTERN = '#^/api(/v\d+)?/webhooks/\d+/[A-Za-z0-9_-]+/?$#';

    /**
     * The characters Discord reads as formatting, which a backslash shows as themselves. They
     * hold every mark that starts a list, a quote or a heading, so a line needs only its
     * number's period escaped.
     */
    private const array MARKDOWN = ['\\', '*', '_', '~', '`', '|', '>', '<', '[', ']', '(', ')', '#', '-'];

    /** The characters that format a title, which never starts a line and shows no link. */
    private const array TITLE_MARKDOWN = ['\\', '*', '_', '~', '`', '|'];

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
        if ($address === null || $address->authorization !== null || preg_match(self::PATH_PATTERN, $address->path) !== 1) {
            return 'The Discord target "' . $target->name . '" has no Discord webhook address.';
        }
        $postAs = self::postAs($target);
        if (ChatText::utf16Length($postAs) > self::POST_AS_MAX_LENGTH || preg_match('/[\x00-\x1F\x7F]/u', $postAs) === 1) {
            return 'The Discord target "' . $target->name . '" posts under a name longer than ' . self::POST_AS_MAX_LENGTH . ' characters or one that holds a line break.';
        }
        foreach (self::POST_AS_REFUSED as $word) {
            if (mb_stripos($postAs, $word) !== false) {
                return 'The Discord target "' . $target->name . '" posts under a name with "' . $word . '" in it, which Discord refuses.';
            }
        }

        return null;
    }

    /** The name each message is posted under, or "" for the webhook's own. */
    public static function postAs(NotificationTarget $target): string
    {
        $name = $target->settings[self::SETTING_POST_AS] ?? null;

        return is_string($name) ? trim($name) : '';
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

        $userAgent = 'User-Agent: ' . AppVersion::NAME . '/' . AppVersion::full();
        $embed = self::embed($chat);
        $postAs = self::postAs($target);
        $message = ['embeds' => [$embed], 'allowed_mentions' => ['parse' => []]] + ($postAs !== '' ? ['username' => $postAs] : []);
        $body = Json::encodeDisplayValue($message);
        $poster = $chat->poster === null ? null : ChatPoster::fit($chat->poster, self::POSTER_MAX_BYTES);
        $withPoster = $poster === null ? null : Json::encodeDisplayValue([
            ...$message,
            'embeds'      => [$embed + ['thumbnail' => ['url' => 'attachment://' . $poster->fileName]]],
            'attachments' => [['id' => 0, 'filename' => $poster->fileName]],
        ]);
        if ($body === null || ($poster !== null && $withPoster === null)) {
            return Result::invalidArgumentFailure('The event could not be written as JSON.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        $plain = new NotificationHttpRequest($address->url(), ['Content-Type: application/json', $userAgent], $body);
        if ($poster === null || $withPoster === null) {
            return Result::successWithObject($plain, 'Discord request built.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $multipart = MultipartBody::of(['payload_json' => $withPoster], 'files[0]', $poster, ['payload_json' => 'application/json']);
        $request = new NotificationHttpRequest($address->url(), [$multipart->contentType, $userAgent], $multipart->body, $plain, self::POSTER_REFUSALS);

        return Result::successWithObject($request, 'Discord request built with a poster.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The embed of one event, every text escaped and within its limit.
     *
     * @return array<string, mixed>
     */
    public static function embed(ChatNotification $chat): array
    {
        $measure = ChatText::utf16Length(...);
        $fields = [];
        foreach ($chat->facts as $fact) {
            $value = ChatText::fit(ChatText::pieces($fact->value, self::MARKDOWN, []), self::FIELD_VALUE_MAX_LENGTH, $measure);
            $fields[] = ['name' => $fact->label, 'value' => $value, 'inline' => $measure($fact->value) < self::INLINE_MAX_LENGTH];
        }
        $titleLink = $chat->link;
        $publicLinks = $chat->links;
        if ($titleLink !== null && !self::isEmbedUrl($titleLink)) {
            array_unshift($publicLinks, new ChatLink('Open in ' . AppVersion::NAME, $titleLink));
            $titleLink = null;
        }
        if ($publicLinks !== []) {
            $links = [];
            foreach ($publicLinks as $link) {
                $links[] = '[' . implode('', ChatText::pieces($link->label, self::MARKDOWN)) . '](' . self::linkTarget($link->url) . ')';
            }
            $fields[] = ['name' => 'Links', 'value' => ChatText::fit([implode(' · ', $links)], self::FIELD_VALUE_MAX_LENGTH, $measure), 'inline' => false];
        }
        $fields = array_slice($fields, 0, self::FIELDS_MAX);

        $title = ChatText::fit(ChatText::pieces($chat->title, self::TITLE_MARKDOWN), self::TITLE_MAX_LENGTH, $measure);
        $footer = ChatText::fit([$chat->footer], self::FOOTER_MAX_LENGTH, $measure);
        $used = $measure($title) + $measure($footer);
        foreach ($fields as $field) {
            $used += $measure($field['name']) + $measure($field['value']);
        }
        $room = min(self::DESCRIPTION_MAX_LENGTH, self::EMBED_MAX_LENGTH - $used);

        $embed = ['title' => $title];
        if ($titleLink !== null) {
            $embed['url'] = $titleLink;
        }
        $embed['description'] = ChatText::fit(ChatText::pieces($chat->message, self::MARKDOWN, []), max(1, $room), $measure);
        $embed['color'] = self::COLORS[$chat->tone->value];
        if ($fields !== []) {
            $embed['fields'] = $fields;
        }
        if ($footer !== '') {
            $embed['footer'] = ['text' => $footer];
        }
        if ($chat->occurredAt !== '') {
            $embed['timestamp'] = $chat->occurredAt;
        }

        return $embed;
    }

    /**
     * Whether Discord takes the address as an embed's url. Discord refuses the whole message
     * when the host is one name, such as `http://tabularr:7676/`, or ends in a dot, and takes
     * an IP address, `localhost` and every name with a dot inside it. A Markdown link in a
     * field takes every address, so the app link moves to the Links field instead.
     */
    private static function isEmbedUrl(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return false;
        }
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP) !== false || strtolower($host) === 'localhost') {
            return true;
        }

        return str_contains($host, '.') && !str_starts_with($host, '.') && !str_ends_with($host, '.');
    }

    /** An address as a Markdown link's target, with the characters that would end it encoded. */
    private static function linkTarget(string $url): string
    {
        return str_replace(['(', ')', ' '], ['%28', '%29', '%20'], $url);
    }

    private static function address(NotificationTarget $target): ?NotificationAddress
    {
        $url = $target->secrets[self::SECRET_URL] ?? null;

        return is_string($url) ? NotificationAddress::parse($url) : null;
    }
}
