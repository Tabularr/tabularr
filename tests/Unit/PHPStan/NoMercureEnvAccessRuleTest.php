<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\NoMercureEnvAccessRule;

/**
 * @extends RuleTestCase<NoMercureEnvAccessRule>
 */
final class NoMercureEnvAccessRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new NoMercureEnvAccessRule(
            allowlistedClasses: [
                'Tests\\PHPStan\\data\\AllowedMercureSettingsFactory',
            ],
        );
    }

    public function testFlagsDirectMercureEnvAccessOutsideAllowlist(): void
    {
        $buildMessage = static fn(string $envVar): string => \sprintf(
            'Direct access to Mercure environment variable (%s) via getenv() is not allowed. '
            . 'Mercure settings are resolved once by MercureSettingsFactory from Config; '
            . 'inject MercureSettings instead of reading env vars directly.',
            $envVar,
        );

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/no-mercure-env-access.php'],
            [
                [$buildMessage('MERCURE_HUB_URL'), 14],
                [$buildMessage('MERCURE_JWT'), 25],
                [$buildMessage('MERCURE_PUBLISHER_JWT_KEY'), 36],
                [$buildMessage('MERCURE_PUBLISH_ENABLED'), 47],
            ],
        );
    }
}
