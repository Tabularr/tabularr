<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\ConfigWriteMustBumpCacheRule;

/**
 * @extends RuleTestCase<ConfigWriteMustBumpCacheRule>
 */
final class ConfigWriteMustBumpCacheRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new ConfigWriteMustBumpCacheRule(
            cacheWriterClasses: [
                'Tests\\PHPStan\\data\\GoodCacheWriter',
                'Tests\\PHPStan\\data\\BadCacheWriter',
                'Tests\\PHPStan\\data\\GoodFileCacheWriter',
                'Tests\\PHPStan\\data\\BadFileCacheWriter',
            ],
        );
    }

    /**
     * Both write flavors are flagged when the bump is missing, and neither is
     * flagged when it is present: BadCacheWriter (a DB write via executeWrite) and
     * BadFileCacheWriter (a config.json write via file_put_contents. The
     * ConfigJsonStore shape). GoodCacheWriter/GoodFileCacheWriter pair each write
     * with a bump and must stay silent.
     */
    public function testFlagsWriteWithoutBump(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/config-write-must-bump-cache.php'],
            [
                [
                    'Method Tests\PHPStan\data\BadCacheWriter::saveSomething() performs a config write but does not call ->bump() to invalidate its cache namespace. '
                    . 'Every config write in a cache-writer class must be paired with a VersionedCache::bump() call.',
                    23,
                ],
                [
                    'Method Tests\PHPStan\data\BadFileCacheWriter::mutate() performs a config write but does not call ->bump() to invalidate its cache namespace. '
                    . 'Every config write in a cache-writer class must be paired with a VersionedCache::bump() call.',
                    54,
                ],
            ],
        );
    }
}
