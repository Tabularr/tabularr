<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\NoServarrEnvAccessRule;

/**
 * @extends RuleTestCase<NoServarrEnvAccessRule>
 */
final class NoServarrEnvAccessRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new NoServarrEnvAccessRule(
            allowlistedClasses: [
                'Tests\\PHPStan\\data\\AllowedServarrConfig',
            ],
        );
    }

    public function testFlagsDirectServarrEnvAccessOutsideAllowlist(): void
    {
        $buildMessage = static fn(string $envVar): string => \sprintf(
            'Direct access to connection environment variable (%s) via getenv() is not allowed. '
            . 'Connection settings (Servarr/Plex) are the single source of truth in Config; inject Config and use '
            . 'getEnabledConnections()/getConnection()/buildConnectionBaseUrl() instead of reading env vars directly.',
            $envVar,
        );

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/no-servarr-env-access.php'],
            [
                [$buildMessage('RADARR_BASE_URL'), 14],
                [$buildMessage('SONARR_URL'), 25],
                [$buildMessage('SERVARR_HOST'), 36],
                [$buildMessage('SERVARR_SCHEME'), 47],
                [$buildMessage('PLEX_TOKEN'), 58],
            ],
        );
    }
}
