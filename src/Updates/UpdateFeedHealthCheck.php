<?php

declare(strict_types=1);

namespace App\Updates;

use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use Override;

/**
 * Reports an update feed the last check refused, until a check accepts one.
 */
final readonly class UpdateFeedHealthCheck implements HealthCheck
{
    public const string KEY = 'updates.feed_refused';

    public function __construct(
        private UpdateSettings        $settings,
        private UpdateStateRepository $state,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $refusal = $this->settings->isConfigured() ? $this->state->refusal() : '';
        if ($refusal === '') {
            return [];
        }

        return [
            new HealthIssue(
                key: self::KEY,
                severity: HealthSeverity::Warning,
                title: 'The update feed was refused',
                message: $refusal . ' No update is offered or downloaded meanwhile. This clears when a check reads a feed that passes.',
                actionUrl: '/settings/status#updates',
                actionLabel: 'Open Updates',
            ),
        ];
    }
}
