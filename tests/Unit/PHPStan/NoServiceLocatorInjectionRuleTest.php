<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\NoServiceLocatorInjectionRule;

/**
 * @extends RuleTestCase<NoServiceLocatorInjectionRule>
 */
final class NoServiceLocatorInjectionRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new NoServiceLocatorInjectionRule(
            containerTypes    : [
                'DI\Container',
                'Psr\Container\ContainerInterface',
            ],
            allowlistedClasses: [
                'Tests\PHPStan\data\AllowedFactory',
            ],
        );
    }

    public function testFlagsOnlyConstructorContainerInjection(): void
    {
        $msg = 'Constructor injects the DI container ($%s: %s) — a service-locator anti-pattern. '
            . 'Inject each dependency explicitly instead.';

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/no-service-locator-injection.php'],
            [
                [sprintf($msg, 'container', 'DI\Container'), 13],
                [sprintf($msg, 'container', 'Psr\Container\ContainerInterface'), 23],
                [sprintf($msg, 'container', 'DI\Container'), 33],
                [sprintf($msg, 'containerInterface', 'Psr\Container\ContainerInterface'), 33],
            ],
        );
    }
}
