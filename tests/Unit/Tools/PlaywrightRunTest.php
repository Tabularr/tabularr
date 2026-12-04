<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

/**
 * Every browser suite starts through `tools/playwright-run.php`, which lowers its priority.
 *
 * A script that called Playwright directly would still pass, and only a stalled desktop would
 * show it. The launcher's own job is to hand Playwright its arguments and report its exit code.
 */
final class PlaywrightRunTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    public function testEveryBrowserSuiteScriptStartsThroughTheLauncher(): void
    {
        $package = json_decode((string) file_get_contents(self::ROOT . '/package.json'), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        $scripts = $package['scripts'] ?? null;
        self::assertIsArray($scripts);

        foreach (['test:visual', 'test:visual:update', 'shots', 'shots:gate'] as $name) {
            self::assertIsString($scripts[$name] ?? null, "package.json has no {$name} script.");
            self::assertStringStartsWith('php tools/playwright-run.php ', $scripts[$name], "{$name} skips the lowered priority.");
        }
        foreach ($scripts as $name => $command) {
            self::assertIsString($command);
            self::assertStringNotContainsString('playwright test', $command, "{$name} starts Playwright at normal priority.");
        }
    }

    public function testTheLauncherPassesOnItsArgumentsAndReportsPlaywrightsExitCode(): void
    {
        if (!is_file(self::ROOT . '/node_modules/@playwright/test/cli.js')) {
            self::markTestSkipped('This checkout has no node_modules, so there is no Playwright to start.');
        }

        [$helpCode, $help] = $this->runLauncher('--help');
        self::assertSame(0, $helpCode, $help);
        self::assertStringContainsString('Playwright runs at CPU priority: ', $help);
        self::assertStringContainsString('--update-snapshots', $help, 'Playwright did not receive --help.');

        [$badCode, $bad] = $this->runLauncher('--no-such-option');
        self::assertSame(1, $badCode, $bad);
        self::assertStringContainsString('--no-such-option', $bad, 'Playwright did not receive the option.');
    }

    /**
     * @return array{0: int, 1: string} The launcher's exit code and everything it printed.
     */
    private function runLauncher(string $argument): array
    {
        $process = proc_open(
            [PHP_BINARY, self::ROOT . '/tools/playwright-run.php', $argument],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $output];
    }
}
