<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;

/**
 * A {@see HealthCheck} whose issue list a test can swap mid-flight.
 *
 * The mutability is the point rather than a convenience.
 * {@see \App\Core\Health\SystemHealthService} runs its checks live and uncached, because a boot
 * error can be appended by any process at any time, and the test that pins that liveness needs a
 * check whose answer changes between two calls on the same service instance.
 */
final class StubHealthCheck implements HealthCheck
{
    /** @param list<HealthIssue> $issues */
    public function __construct(
        /** @var list<HealthIssue> */
        public array $issues = [],
    ) {}

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        return $this->issues;
    }
}
