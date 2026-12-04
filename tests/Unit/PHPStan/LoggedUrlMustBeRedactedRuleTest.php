<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\LoggedUrlMustBeRedactedRule;

/**
 * @extends RuleTestCase<LoggedUrlMustBeRedactedRule>
 */
final class LoggedUrlMustBeRedactedRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new LoggedUrlMustBeRedactedRule(
            loggerInterfaces: ['App\\Core\\Logging\\LoggerInterface'],
            resultClasses: ['App\\Core\\Models\\Result'],
            allowlistedClasses: [],
        );
    }

    /**
     * Both sinks are flagged (a logger call and a Result failure message), through
     * both wrappers (plain concatenation and sprintf), for both expression shapes
     * (a local and a property).
     */
    public function testFlagsAUrlThatReachesALogUnredacted(): void
    {
        $message = 'A URL is written to the log without UrlRedactor::redact(). URLs in this app carry '
            . 'credentials (?apikey=, ?token=, ?X-Plex-Token=), so a raw one lands in logs/ in '
            . 'plaintext. Wrap it: UrlRedactor::redact($url). See App\\Core\\Net\\UrlRedactor.';

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/logged-url-must-be-redacted.php'],
            [
                [$message, 20],
                [$message, 26],
                [$message, 32],
                [$message, 38],
            ],
        );
    }
}
