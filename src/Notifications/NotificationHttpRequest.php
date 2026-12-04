<?php

declare(strict_types=1);

namespace App\Notifications;

/**
 * One POST a target type built for a delivery. The address and headers are secrets, so the
 * request never reaches a log.
 *
 * A request that attaches a poster carries the same message without it. The sender sends that
 * one at once when the receiver answers with a status in `$refusalStatuses`, each an answer
 * that proves nothing was posted.
 */
final readonly class NotificationHttpRequest
{
    /**
     * @param list<string> $headers
     * @param list<int> $refusalStatuses
     */
    public function __construct(
        #[\SensitiveParameter]
        public string $url,
        #[\SensitiveParameter]
        public array $headers,
        public string $body,
        public ?NotificationHttpRequest $withoutPoster = null,
        public array $refusalStatuses = [],
    ) {}
}
