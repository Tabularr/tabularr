<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * A Webhook connection as a media manager holds it: its name, the URL it posts to, the token it
 * sends, and whether it sends the app's rename event.
 *
 * The token travels as the password of Basic credentials with the username `token`, so the
 * app sends it in the request's Authorization header and never in the URL. Only a webhook that
 * starts a library scan sends renames, because a rename moves a file the library already holds,
 * which the scan finds under its new name and a task has no reason to process again.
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
        public bool $renames = true,
    ) {}
}
