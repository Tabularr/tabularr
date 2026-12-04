<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/** The answer to a media manager's test message, with the app's own words on a failure. */
final readonly class MediaManagerWebhookCheck
{
    /**
     * @param string $detail the media manager's own reason, empty when the test reached the address
     * @param bool $waitedOut whether the test got no answer within the wait, which a firewall that
     *        drops the address's port causes, rather than a refused connection or a name that did not resolve
     */
    public function __construct(
        public MediaManagerWebhookReach $reach,
        public string                   $detail = '',
        public bool                     $waitedOut = false,
    ) {}

    public function reached(): bool
    {
        return $this->reach === MediaManagerWebhookReach::Reached;
    }
}
