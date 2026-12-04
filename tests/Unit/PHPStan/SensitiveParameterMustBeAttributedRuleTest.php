<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\SensitiveParameterMustBeAttributedRule;

/**
 * @extends RuleTestCase<SensitiveParameterMustBeAttributedRule>
 */
final class SensitiveParameterMustBeAttributedRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new SensitiveParameterMustBeAttributedRule(allowlistedMethods: []);
    }

    /**
     * Each secret-shaped name is flagged once, through both parameter styles (a
     * method argument and a promoted property) and the `*Token` suffix
     * (`$sessionToken`, `$refreshToken`) plus `$urlWithKey`. Attributed
     * parameters, booleans named after a secret, and unrelated names (`$key`,
     * `$path`) are silent. Allowlisted methods (leases, path segments) are
     * configured in phpstan.neon and checked against the real App\ classes.
     */
    public function testFlagsASecretNamedParameterMissingTheAttribute(): void
    {
        $message = static fn(string $name): string => \sprintf(
            'Parameter $%s is named for a credential but is missing #[\\SensitiveParameter]. '
            . 'Without the attribute a stack trace (exception, debug_backtrace, logThrowable) '
            . 'writes the live value into logs/. Mark it: #[\\SensitiveParameter] $%s. '
            . 'See CODING_STANDARDS.md "Secrets".',
            $name,
            $name,
        );

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/sensitive-parameter-must-be-attributed.php'],
            [
                [$message('password'), 12],
                [$message('apiKey'), 22],
                [$message('token'), 32],
                [$message('jwt'), 42],
                [$message('publisherKey'), 42],
                [$message('apiKey'), 52],
                [$message('sessionToken'), 62],
                [$message('refreshToken'), 62],
                [$message('urlWithKey'), 72],
            ],
        );
    }
}
