<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\NoDirectMercureTransportAccessRule;

/**
 * @extends RuleTestCase<NoDirectMercureTransportAccessRule>
 */
final class NoDirectMercureTransportAccessRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new NoDirectMercureTransportAccessRule(
            transportClass    : 'Tests\\PHPStan\\data\\FakeMercureTransport',
            allowlistedClasses: [
                'Tests\\PHPStan\\data\\AllowedPublisher',
            ],
        );
    }

    public function testFlagsDirectTransportInjection(): void
    {
        $buildMessage = static fn(string $paramName): string => \sprintf(
            'Constructor injects MercureTransport ($%s) — bypassing the MercurePublisher API. '
            . 'Inject MercurePublisher instead; MercureTransport is an internal '
            . 'implementation detail that only MercurePublisher should touch.',
            $paramName,
        );

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/no-direct-mercure-transport.php'],
            [
                [$buildMessage('transport'), 21], // ServiceBypassingPublisher
                [$buildMessage('transport'), 39], // ServiceWithBoth
            ],
        );
    }
}
