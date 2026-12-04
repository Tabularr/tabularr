<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\LoggedCommandMustBeRedactedRule;

/**
 * @extends RuleTestCase<LoggedCommandMustBeRedactedRule>
 */
final class LoggedCommandMustBeRedactedRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new LoggedCommandMustBeRedactedRule(
            loggerInterfaces: ['App\\Core\\Logging\\LoggerInterface'],
            resultClasses: ['App\\Core\\Models\\Result'],
            allowlistedClasses: [],
        );
    }

    /**
     * Both sinks are flagged (a logger call and a Result failure message), through
     * every wrapper the app uses (concatenation, sprintf, the array form), for both
     * expression shapes (a local and a property).
     */
    public function testFlagsACommandThatReachesALogUnredacted(): void
    {
        $message = 'A shell command is written to the log without CommandRedactor::redact(). A '
            . 'launcher forwards credentials to a detached child as a NAME=value prefix on '
            . 'the command, so a raw one lands in logs/ in plaintext. Wrap it: '
            . 'CommandRedactor::redact($command). See App\\Core\\Process\\CommandRedactor.';

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/logged-command-must-be-redacted.php'],
            [
                [$message, 20],
                [$message, 26],
                [$message, 32],
                [$message, 38],
                [$message, 44],
            ],
        );
    }
}
