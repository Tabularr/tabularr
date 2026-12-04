<?php

declare(strict_types=1);

namespace Tests\Unit\Kernel;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * {@see \App\Kernel\Bootstrap} counts a process as a PHPUnit run by its script's file name, never by the
 * folder it runs from. A CLI run that counted as a test would skip the hard stops at a refused
 * schema and a missing app directory.
 *
 * The check runs in a child, because this process defines `PHPUNIT_COMPOSER_INSTALL`.
 */
final class BootstrapTestDetectionTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{string, bool}> */
    public static function scripts(): iterable
    {
        yield 'a CLI script in a folder named for PHPUnit' => ['C:/Worktrees/phpunit-flaky-tests/bin/run.php', false];
        yield 'a CLI script under an install path' => ['/opt/tabularr/bin/run.php', false];
        yield 'the PHPUnit binary' => ['C:/app/vendor/bin/phpunit', true];
        yield 'a ParaTest worker' => ['C:/app/vendor/brianium/paratest/bin/phpunit-wrapper.php', true];
    }

    #[DataProvider('scripts')]
    public function testOnlyTheScriptNameMarksATestRun(string $script, bool $isTest): void
    {
        $probe = $this->createTemporaryDirectory('bootstrap-test-detection') . '/probe.php';
        file_put_contents($probe, implode("\n", [
            '<?php',
            'require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';',
            '$GLOBALS["argv"] = [$argv[1]];',
            'echo var_export((new ReflectionMethod("App\\\\Kernel\\\\Bootstrap", "isRunningTests"))->invoke(null), true);',
            '',
        ]));

        $process = new Process([PHP_BINARY, $probe, $script]);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame(var_export($isTest, true), $process->getOutput());
    }
}
