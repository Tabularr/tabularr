<?php

declare(strict_types=1);

namespace App\Notifications;

/** One labeled value a chat or push message shows, such as Started By and Sonarr. */
final readonly class ChatFact
{
    public function __construct(
        public string $label,
        public string $value,
    ) {}
}
