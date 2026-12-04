<?php

declare(strict_types=1);

namespace App\Notifications\Webhook;

/**
 * The Standard Webhooks signature a webhook target's requests carry.
 *
 * The secret is `whsec_` and the base64 of its key bytes. The signature is `v1,` and the
 * base64 HMAC-SHA256 of `id.timestamp.body` under that key, which a receiver recomputes from
 * the `webhook-id` and `webhook-timestamp` headers and the raw body.
 */
final class WebhookSignature
{
    public const string SECRET_PREFIX = 'whsec_';

    /** The random bytes a new secret's key holds. */
    private const int KEY_BYTES = 24;

    /** A new signing secret, minted when a webhook target is created. */
    public static function mintSecret(): string
    {
        return self::SECRET_PREFIX . base64_encode(random_bytes(self::KEY_BYTES));
    }

    /** The `webhook-signature` value for one request, or null for a secret that is not base64. */
    public static function sign(#[\SensitiveParameter] string $secret, string $id, int $timestamp, string $body): ?string
    {
        $encoded = str_starts_with($secret, self::SECRET_PREFIX) ? substr($secret, strlen(self::SECRET_PREFIX)) : $secret;
        $key = base64_decode($encoded, true);
        if ($key === false || $key === '') {
            return null;
        }

        return 'v1,' . base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $body, $key, true));
    }
}
