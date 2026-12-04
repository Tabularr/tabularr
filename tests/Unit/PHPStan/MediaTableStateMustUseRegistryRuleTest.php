<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\MediaTableStateMustUseRegistryRule;

/**
 * @extends RuleTestCase<MediaTableStateMustUseRegistryRule>
 */
final class MediaTableStateMustUseRegistryRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new MediaTableStateMustUseRegistryRule(
            allowlistedClasses: [
                'Tests\\PHPStan\\data\\AllowedMediaControlRegistry',
            ],
        );
    }

    public function testFlagsHardcodedMediaTableLastKeys(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/NoMediaTableLastKeyFlaggedView.php'],
            [
                [
                    'Hardcoded media_table setting key \'media_table.last_view\' outside MediaControlRegistry. '
                    . 'All media_table.last_* and media_table.detail_shell_* keys must be '
                    . 'declared in MediaControlRegistry::descriptors().',
                    11,
                ],
            ],
        );
    }

    public function testDoesNotFlagUnrelatedStrings(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/NoMediaTableLastKeyUnrelated.php'],
            [],
        );
    }

    public function testAllowlistedClassDoesNotTriggerError(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/AllowedMediaControlRegistry.php'],
            [],
        );
    }
}
