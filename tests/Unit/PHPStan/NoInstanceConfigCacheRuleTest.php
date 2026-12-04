<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\NoInstanceConfigCacheRule;

/**
 * @extends RuleTestCase<NoInstanceConfigCacheRule>
 */
final class NoInstanceConfigCacheRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new NoInstanceConfigCacheRule(
            allowlistedClasses: [
                'App\\Core\\Cache',
            ],
        );
    }

    public function testFlagsNullableCacheProperty(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/no-instance-config-cache.php'],
            [
                [
                    'Class Tests\PHPStan\data\BadCachedService declares a nullable cache property $cachedRules. '
                    . 'Use VersionedCache::get() instead of hand-rolled instance caches to ensure cross-worker invalidation.',
                    16,
                ],
                [
                    'Class Tests\PHPStan\data\BadNameMapRepository declares a nullable cache property $nameMapCache. '
                    . 'Use VersionedCache::get() instead of hand-rolled instance caches to ensure cross-worker invalidation.',
                    30,
                ],
            ],
        );
    }
}
