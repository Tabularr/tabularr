<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * A Webhook connection as a media manager holds it: its name, the URL it posts to, and the
 * token it sends.
 *
 * The token travels as the password of Basic credentials with the username `token`, so the
 * app sends it in the request's Authorization header and never in the URL.
 */
final readonly class MediaManagerWebhook
{
    /** The username every hook reads the token under. */
    public const string USERNAME = 'token';

    public function __construct(
        public string $name,
        public string $url,
        #[\SensitiveParameter]
        public string $token,
    ) {}
}
