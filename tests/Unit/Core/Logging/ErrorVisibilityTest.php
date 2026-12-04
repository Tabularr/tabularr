<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Core\Logging\ErrorVisibility;
use PHPUnit\Framework\TestCase;

/**
 * Who is allowed to read PHP's warnings.
 *
 * The failure this pins is a shipped install writing
 * `Warning: proc_open(): CreateProcess failed … on line 257` into the middle of a page.
 * The `$sapi` argument is what makes the web branch reachable at all from a CLI test
 * runner. And the web branch is the one every real install runs.
 */
final class ErrorVisibilityTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $original = [];

    protected function setUp(): void
    {
        foreach (['display_errors', 'display_startup_errors', 'html_errors', 'log_errors', 'error_reporting', 'zend.exception_ignore_args'] as $key) {
            $this->original[$key] = ini_get($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->original as $key => $value) {
            if ($value !== false) {
                ini_set($key, $value);
            }
        }
    }

    /**  The shipped install: a warning must never reach the response body. */
    public function testAProductionWebInstallDoesNotDisplayErrors(): void
    {
        ErrorVisibility::apply(false, 'frankenphp');

        self::assertSame('0', ini_get('display_errors'));
        self::assertSame('0', ini_get('display_startup_errors'));
    }

    /** A trace lands in the logs, so it names the calls and never what they were given. */
    public function testALoggedTraceHoldsNoArgument(): void
    {
        ini_set('zend.exception_ignore_args', '0');

        foreach (['cli', 'frankenphp'] as $sapi) {
            ErrorVisibility::apply(true, $sapi);
            $thrown = (static fn(string $key): \RuntimeException => new \RuntimeException('x'))('a-planted-argument');
            self::assertStringNotContainsString('a-planted', $thrown->getTraceAsString());
        }
    }

    /**
     * …and it is not merely suppressed. `log_errors` is asserted because "off" here would
     * turn a visible bug into an invisible one, which is strictly worse than the symptom
     * this change exists to remove.
     */
    public function testDiagnosticsAreStillLoggedWhenTheyAreNotDisplayed(): void
    {
        ini_set('log_errors', '0');

        ErrorVisibility::apply(false, 'frankenphp');

        self::assertSame('1', ini_get('log_errors'));
        self::assertSame(E_ALL, error_reporting());
    }

    /** A log line is not a web page, so it is not marked up as one. */
    public function testHtmlErrorFormattingFollowsTheDisplaySetting(): void
    {
        ErrorVisibility::apply(false, 'frankenphp');
        self::assertSame('0', ini_get('html_errors'));

        ErrorVisibility::apply(true, 'frankenphp');
        self::assertSame('1', ini_get('html_errors'));
    }

    /** A development install asked to see them, and gets them back. */
    public function testADevelopmentWebInstallDisplaysErrors(): void
    {
        ErrorVisibility::apply(true, 'frankenphp');

        self::assertSame('1', ini_get('display_errors'));
        self::assertSame('1', ini_get('display_startup_errors'));
    }

    /**
     * CLI keeps its diagnostics regardless.
     *
     * Its "response body" is an operator's terminal, or the task log a worker's output is
     * redirected into. Both of them places where the warning is the point.
     */
    public function testCliDisplaysErrorsOnAProductionInstallToo(): void
    {
        ErrorVisibility::apply(false, 'cli');

        self::assertSame('1', ini_get('display_errors'));
        self::assertSame('1', ini_get('display_startup_errors'));
    }

    /** Boot, before config.json is readable, is the production setting. */
    public function testTheBootDefaultIsTheSilentOne(): void
    {
        ErrorVisibility::applyBootDefault('frankenphp');

        self::assertSame('0', ini_get('display_errors'));
    }
}
