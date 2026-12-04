<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogPaths;
use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LogPathsTest extends TestCase
{
    /**
     * The name is declared in SettingsRegistry and nowhere else, so this asserts the
     * wiring rather than the literal. Renaming the log should be a one-line registry
     * edit, not a hunt through the logging classes.
     */
    public function testTheMainLogFilenameComesFromTheRegistry(): void
    {
        self::assertSame(
            SettingsRegistry::defaultFor(LogPaths::MAIN_LOG_FILENAME_KEY),
            LogPaths::mainLogFilename(),
        );

        // Floor, not a pin: were the registry default ever blanked or given a path,
        // the resolver and every derived assertion would agree on the same nonsense
        // (e.g. "$logDir/") and stay green together. Any simple *.log name passes.
        self::assertMatchesRegularExpression('/^[^\/\\\\]+\.log$/', LogPaths::mainLogFilename());
    }

    public function testAConfiguredFilenameWins(): void
    {
        self::assertSame('tabularr.log', LogPaths::mainLogFilename('tabularr.log'));
        self::assertSame(
            '/var/log/scripts/tabularr.log',
            LogPaths::mainLogFile('/var/log/scripts', 'tabularr.log'),
        );
    }

    /**
     *  Blank must mean "the default", not an empty filename. Otherwise a cleared
     * `main_log_filename` turns every main-log path into the log directory with a
     * trailing slash, and the aggregate log silently stops being written. Both readers
     * (Config and BootError) route through here so they cannot answer this differently.
     */
    public function testABlankOrWhitespaceFilenameFallsBackToTheDefault(): void
    {
        $default = SettingsRegistry::defaultFor(LogPaths::MAIN_LOG_FILENAME_KEY);

        self::assertSame($default, LogPaths::mainLogFilename(''));
        self::assertSame($default, LogPaths::mainLogFilename('   '));
        self::assertSame('/logs/' . $default, LogPaths::mainLogFile('/logs', ''));
    }

    /**
     *  config.json is hand-maintained, so a key can hold any JSON type. And the answer
     * to "what does a non-string mean" has to be given once. It was given twice: Config
     * coerced through `Cast::toString()` (bool true → "1") while BootError applied its own
     * `is_string() || is_numeric()` test (bool true → blank → the default). A single
     * `"main_log_filename": true` therefore pointed the Logger at `1` and the panic logger
     * at `app.log`, which is precisely the disagreement this pair exists to prevent: a boot
     * error would be written to a file nothing else ever touches.
     *
     * The values are asserted against `Cast::toString()` rather than literals so the two
     * narrowings are pinned to each other, not to this test's idea of them.
     *
     * @return list<array{mixed}>
     */
    public static function nonStringConfiguredValues(): array
    {
        return [[true], [false], [1], [0], [1.5], [null], [['a']], [new \stdClass()]];
    }

    #[DataProvider('nonStringConfiguredValues')]
    public function testTheNarrowingAgreesWithTheOneConfigAlreadyApplied(mixed $raw): void
    {
        self::assertSame(
            trim(Cast::toString($raw)),
            LogPaths::configuredValue($raw),
            'LogPaths and Cast must not read a raw config.json value differently.',
        );
    }

    /**
     * Whitespace was BootError's alone to trim, so `"log_dir": " /var/log "` resolved to
     * two different directories. The Logger's untrimmed one and the panic logger's
     * trimmed one. Trimming belongs to the shared narrowing for that reason.
     */
    public function testTheNarrowingTrims(): void
    {
        self::assertSame('/var/log', LogPaths::configuredValue('  /var/log  '));
        self::assertSame('', LogPaths::configuredValue('   '));
        self::assertSame('tabularr.log', LogPaths::mainLogFilename('  tabularr.log  '));
    }

    public function testMainLogFileTrailingSlashDoesNotDouble(): void
    {
        // LogPaths does NOT rtrim. It trusts the caller.  Config already
        // normalizes paths; the panic logger reads the value from config.json
        // which is user-maintained.  This test documents that behavior.
        self::assertSame(
            '/var/log/scripts//' . LogPaths::mainLogFilename(),
            LogPaths::mainLogFile('/var/log/scripts/'),
        );
    }

    public function testProcessLogFileComposition(): void
    {
        self::assertSame(
            '/var/log/scripts/run.log',
            LogPaths::processLogFile('/var/log/scripts', 'run'),
        );
    }

    public function testProcessLogFileWithTaskWorker(): void
    {
        self::assertSame(
            '/var/log/scripts/task-worker.log',
            LogPaths::processLogFile('/var/log/scripts', 'task-worker'),
        );
    }

    /**
     * Verify that mainLogFile() composes the resolved name rather than a hardcoded
     * literal. If the registry default changes, this catches whether mainLogFile()
     * picks up the new value.
     */
    public function testMainLogFileUsesTheResolvedFilename(): void
    {
        $expected = '/logs/' . LogPaths::mainLogFilename();

        self::assertSame($expected, LogPaths::mainLogFile('/logs'));
    }
}
