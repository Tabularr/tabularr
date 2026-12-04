<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Config\SettingsRegistry;
use App\Core\Process\ExecCommandExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The locale `exec()` children get when the server's environment names none, as a Mac's
 * launch agent does.
 */
final class ExecCommandExecutorTest extends TestCase
{
    private const string COMMAND = "timeout 30 mediainfo --Output=JSON 'a.mkv'";

    /** @return iterable<string, array{array<string, string>, bool, string}> */
    public static function environments(): iterable
    {
        yield 'a launchd agent sets neither' => [['PATH' => '/usr/bin'], false, 'export LC_ALL=C.UTF-8 LANG=C.UTF-8; ' . self::COMMAND];
        yield 'a LANG of its own is kept' => [['LANG' => 'en_US.UTF-8'], false, 'export LC_ALL=C.UTF-8; ' . self::COMMAND];
        yield 'an empty LC_ALL is not a locale' => [['LC_ALL' => '', 'LANG' => 'de_DE.UTF-8'], false, 'export LC_ALL=C.UTF-8; ' . self::COMMAND];
        yield 'both set leave the command alone' => [['LC_ALL' => 'en_US.UTF-8', 'LANG' => 'en_US.UTF-8'], false, self::COMMAND];
        yield 'Windows leaves the command alone' => [[], true, self::COMMAND];
    }

    /** @param array<string, string> $environment */
    #[DataProvider('environments')]
    public function testTheCommandCarriesTheLocaleThisProcessLacks(array $environment, bool $windowsHost, string $expected): void
    {
        self::assertSame($expected, ExecCommandExecutor::withLocale(self::COMMAND, $environment, $windowsHost));
    }

    public function testACommandThatWritesWithoutEndKeepsTheEndOfItsOutput(): void
    {
        $script = 'for ($i = 0; $i < 400; $i++) { echo str_repeat(str_repeat(chr(120), 1023) . chr(10), 64); } echo chr(101), chr(110), chr(100), chr(10); exit(3);';
        $result = (new ExecCommandExecutor())->execute(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($script));

        self::assertSame(3, $result['exitCode']);
        self::assertStringEndsWith("x\nend", $result['output']);
        self::assertLessThanOrEqual(2 * SettingsRegistry::TOOL_STDERR_KEEP_BYTES, strlen($result['output']));
    }

    public function testEveryCommandInTheLineReadsTheLocale(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('exec() runs cmd.exe on Windows, and the locale is a POSIX shell export.');
        }

        $command = ExecCommandExecutor::withLocale('true; printf "%s|%s" "$LC_ALL" "$LANG"', ['PATH' => (string) getenv('PATH')], false);
        $output = [];
        exec('env -u LC_ALL -u LANG /bin/sh -c ' . escapeshellarg($command), $output);

        self::assertSame(['C.UTF-8|C.UTF-8'], $output);
    }
}
