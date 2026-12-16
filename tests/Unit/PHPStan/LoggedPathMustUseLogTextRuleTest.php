<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\LoggedPathMustUseLogTextRule;

/**
 * @extends RuleTestCase<LoggedPathMustUseLogTextRule>
 */
final class LoggedPathMustUseLogTextRuleTest extends RuleTestCase
{
    private const string MESSAGE = 'A path is written into a log or Result message without LogText::path(), so a Windows path '
        . 'shows with forward slashes. Write it as LogText::path($path). See App\\Core\\Logging\\LogText::path().';

    /** @var list<string> */
    private array $exemptNamespaces = [];

    protected function getRule(): Rule
    {
        return new LoggedPathMustUseLogTextRule(
            loggerInterfaces: ['App\\Core\\Logging\\LoggerInterface'],
            resultClasses: ['App\\Core\\Models\\Result'],
            allowlistedClasses: ['App\\Core\\Logging\\LogText'],
            exemptNamespaces: $this->exemptNamespaces,
        );
    }

    /**
     * Both sinks, a logger call and a Result message, and every shape a path reaches a message
     * in: concatenation, sprintf(), an interpolated string, a property, dirname(), a joined list,
     * an array key, rtrim(), a getter, forDisplay() alone, a named argument, and the second of two
     * paths. A path through LogText::path(), a name, a count, a Result's value, and a call that is
     * no log pass.
     */
    public function testFlagsAPathWrittenPlainly(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/logged-path-must-use-log-text.php'],
            [
                [self::MESSAGE, 22],
                [self::MESSAGE, 27],
                [self::MESSAGE, 32],
                [self::MESSAGE, 37],
                [self::MESSAGE, 42],
                [self::MESSAGE, 48],
                [self::MESSAGE, 54],
                [self::MESSAGE, 59],
                [self::MESSAGE, 64],
                [self::MESSAGE, 69],
                [self::MESSAGE, 74],
                [self::MESSAGE, 79],
            ],
        );
    }

    public function testAnExemptNamespaceIsNotRead(): void
    {
        $this->exemptNamespaces = ['Tests\\PHPStan\\data\\'];

        $this->analyse([__DIR__ . '/../../PHPStan/data/logged-path-must-use-log-text.php'], []);
    }
}
