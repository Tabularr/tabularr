<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\NoNewOfInjectableClassRule;

/**
 * @extends RuleTestCase<NoNewOfInjectableClassRule>
 */
final class NoNewOfInjectableClassRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        // Target only the fixture classes so built-in/vendor classes are skipped.
        // Allowlist AllowedFactory (simulates a container-build / factory class).
        return new NoNewOfInjectableClassRule(
            namespacePrefix   : 'Tests\\PHPStan\\data\\fixtures\\',
            allowlistedCallers: [
                'Tests\\PHPStan\\data\\AllowedFactory',
            ],
        );
    }

    public function testFlagsOnlyInjectableNewCalls(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/no-new-of-injectable-class.php'],
            [
                [
                    'new HasClassDependency() is not allowed — its constructor has class-typed dependencies. '
                    . 'Inject HasClassDependency via the DI container instead, or use a factory.',
                    42,
                ],
                [
                    'new ReadonlyWithService() is not allowed — its constructor has class-typed dependencies. '
                    . 'Inject ReadonlyWithService via the DI container instead, or use a factory.',
                    72,
                ],
                [
                    'new ReadonlyHoldingService() is not allowed — its constructor has class-typed dependencies. '
                    . 'Inject ReadonlyHoldingService via the DI container instead, or use a factory.',
                    73,
                ],
            ],
        );
    }
}
