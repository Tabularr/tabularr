<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

/**
 * Stand-in for App\Tasks\Contracts\Task in the MutatingTaskMustClaimRule
 * fixture. Autoloadable (own PSR-4 file) because the rule resolves it through
 * the ReflectionProvider when reflecting the fixture task classes.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class FakeTaskAttribute
{
    public function __construct(
        public string $id = '',
        public bool $mutatesFiles = true,
    )
    {
    }
}
