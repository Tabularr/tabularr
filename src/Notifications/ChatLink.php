<?php

declare(strict_types=1);

namespace App\Notifications;

/** A public page a chat or push message links beside the app, such as a title's IMDb page. */
final readonly class ChatLink
{
    public function __construct(
        public string $label,
        public string $url,
    ) {}
}
