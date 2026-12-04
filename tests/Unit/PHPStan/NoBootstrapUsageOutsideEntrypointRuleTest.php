<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\NoBootstrapUsageOutsideEntrypointRule;

/**
 * @extends RuleTestCase<NoBootstrapUsageOutsideEntrypointRule>
 */
final class NoBootstrapUsageOutsideEntrypointRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new NoBootstrapUsageOutsideEntrypointRule(
            bootstrapClass    : 'App\\Kernel\\Bootstrap',
            allowlistedClasses: [
                'Tests\\PHPStan\\data\\WebKernel',
            ],
        );
    }

    public function testFlagsBootstrapUsageInsideClasses(): void
    {
        $msg = 'Reference to the Bootstrap composition root (App\\Kernel\\Bootstrap) is not allowed inside a class. '
            . 'Bootstrap may only be used at application entry points (bin/*, web/index.php) and '
            . 'the web kernel — inject your dependencies via the constructor instead.';

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/no-bootstrap-usage.php'],
            [
                [$msg, 17],
                [$msg, 29],
                [$msg, 86],
                [$msg, 94],
                [$msg, 102],
                [$msg, 110],
                [$msg, 118],
                [$msg, 129],
                [$msg, 149],
                [$msg, 159],
                [$msg, 161],
            ],
        );
    }
}
