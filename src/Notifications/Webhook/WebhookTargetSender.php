<?php

declare(strict_types=1);

namespace App\Notifications\Webhook;

use App\Config\SettingsRegistry;
use App\Core\AppVersion;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Notifications\HttpNotificationTargetSender;
use App\Notifications\NotificationDelivery;
use App\Notifications\NotificationHttpRequest;
use App\Notifications\NotificationTarget;

/**
 * Sends the envelope as JSON to the address a webhook target stores, signed under
 * {@see WebhookSignature}.
 *
 * The address, the extra headers and the signing secret are the target's stored secrets
 * `url`, `headers` and `signingSecret`. Each request carries `webhook-id` with the delivery's
 * random message id, the same on every retry, and `webhook-timestamp`, and `webhook-signature`
 * when the target holds a secret, so a receiver that ignores them is unaffected.
 */
final class WebhookTargetSender implements HttpNotificationTargetSender
{
    /** The stored secret holding the address. */
    public const string SECRET_URL = 'url';

    /** The stored secret holding the extra headers, a map of name to value. */
    public const string SECRET_HEADERS = 'headers';

    /** The stored secret holding the Standard Webhooks signing secret. */
    public const string SECRET_SIGNING = 'signingSecret';

    /** A header name a request can carry: letters, digits and hyphens. */
    public const string HEADER_NAME_PATTERN = '/^[A-Za-z0-9-]+$/';

    public function timeLimitSeconds(NotificationTarget $target): int
    {
        return SettingsRegistry::NOTIFICATIONS_WEBHOOK_TIMEOUT_SECONDS;
    }

    public function refusal(NotificationTarget $target): ?string
    {
        $url = self::url($target);
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true) || (string) parse_url($url, PHP_URL_HOST) === '') {
            return 'The webhook target "' . $target->name . '" has no http or https address.';
        }
        $secret = self::secret($target);
        if ($secret !== '' && WebhookSignature::sign($secret, '0', 0, '') === null) {
            return 'The webhook target "' . $target->name . '" holds a signing secret that is not base64.';
        }
        foreach (self::extraHeaders($target) as $name => $value) {
            if (!is_string($name) || !is_string($value) || preg_match(self::HEADER_NAME_PATTERN, $name) !== 1 || preg_match('/[\r\n]/', $value) === 1) {
                return 'The webhook target "' . $target->name . '" holds a header that cannot be sent.';
            }
        }

        return null;
    }

    /** @return Result<NotificationHttpRequest> */
    public function request(NotificationTarget $target, NotificationDelivery $delivery, int $timestamp, ?\Closure $outOfTime = null): Result
    {
        $refusal = $this->refusal($target) ?? ($delivery->messageId === '' ? 'The delivery has no message ID to send as webhook-id.' : null);
        if ($refusal !== null) {
            return Result::invalidArgumentFailure($refusal, LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        $headers = [
            'Content-Type: application/json',
            'User-Agent: ' . AppVersion::NAME . '/' . AppVersion::full(),
            'webhook-id: ' . $delivery->messageId,
            'webhook-timestamp: ' . $timestamp,
        ];
        $secret = self::secret($target);
        if ($secret !== '') {
            $headers[] = 'webhook-signature: ' . WebhookSignature::sign($secret, $delivery->messageId, $timestamp, $delivery->body);
        }
        foreach (self::extraHeaders($target) as $name => $value) {
            $headers[] = $name . ': ' . Cast::toString($value);
        }

        return Result::successWithObject(new NotificationHttpRequest(self::url($target), $headers, $delivery->body), 'Webhook request built.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    private static function url(NotificationTarget $target): string
    {
        return is_string($target->secrets[self::SECRET_URL] ?? null) ? trim($target->secrets[self::SECRET_URL]) : '';
    }

    private static function secret(NotificationTarget $target): string
    {
        return is_string($target->secrets[self::SECRET_SIGNING] ?? null) ? $target->secrets[self::SECRET_SIGNING] : '';
    }

    /** @return array<mixed> */
    private static function extraHeaders(NotificationTarget $target): array
    {
        return is_array($target->secrets[self::SECRET_HEADERS] ?? null) ? $target->secrets[self::SECRET_HEADERS] : [];
    }
}
