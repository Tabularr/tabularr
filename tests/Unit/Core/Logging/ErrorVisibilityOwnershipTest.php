<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * One owner decides whether PHP's diagnostics reach the browser.
 *
 * A source scan rather than a behavioral test, because the failure mode is a *second*
 * `ini_set('display_errors', 1)` appearing somewhere convenient, which is exactly how the
 * setting came to be on for every shipped install in the first place. Behavior tests
 * cannot see that: the last writer wins, silently, and only on a production install.
 *
 * `bin/_cli_bootstrap.php` is the one sanctioned exception. It runs before any class is
 * loaded, so that a fatal in the autoloader still says something on a terminal, and it
 * agrees with {@see \App\Core\Logging\ErrorVisibility}'s CLI branch rather than contradicting it.
 */
final class ErrorVisibilityOwnershipTest extends TestCase
{
    private const string OWNER = 'src/Core/Logging/ErrorVisibility.php';
    private const string CLI_EXCEPTION = 'bin/_cli_bootstrap.php';

    public function testNothingElseTurnsErrorDisplayOnOrOff(): void
    {
        $offenders = [];
        foreach ($this->phpSources() as $relative => $contents) {
            if ($relative === self::OWNER || $relative === self::CLI_EXCEPTION) {
                continue;
            }
            if (preg_match('/ini_set\(\s*[\'"](display_errors|display_startup_errors|html_errors)[\'"]/', $contents) === 1) {
                $offenders[] = $relative;
            }
        }

        self::assertSame([], $offenders, sprintf(
            'Only %s may set the error-display ini keys — see its docblock for why a second writer '
            . 'silently re-broke every shipped install.',
            self::OWNER,
        ));
    }

    /** The web tier applies the live value per request, not a value latched at boot. */
    public function testTheWebRequestPathAppliesTheCurrentSetting(): void
    {
        $bootstrapper = $this->source('src/Web/Services/WebRuntimeBootstrapper.php');

        self::assertStringContainsString('ErrorVisibility::apply(', $bootstrapper);
    }

    /** …and boot picks the production setting before config.json can be read. */
    public function testBootStartsFromTheSilentDefault(): void
    {
        self::assertStringContainsString('ErrorVisibility::applyBootDefault(', $this->source('src/Kernel/Bootstrap.php'));
    }

    private function source(string $relative): string
    {
        $path = $this->root() . '/' . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** @return array<string, string> relative path => contents */
    private function phpSources(): array
    {
        $sources = [];
        foreach (['src', 'bin', 'web'] as $directory) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->root() . '/' . $directory, RecursiveDirectoryIterator::SKIP_DOTS),
            );
            foreach ($iterator as $file) {
                // instanceof rather than a docblock: RecursiveIteratorIterator is typed
                // `mixed`, and a real check is both what PHPStan wants and true.
                if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $absolute = str_replace('\\', '/', (string) $file->getPathname());
                $sources[substr($absolute, strlen($this->root()) + 1)] = (string) file_get_contents($absolute);
            }
        }

        return $sources;
    }

    private function root(): string
    {
        return str_replace('\\', '/', dirname(__DIR__, 4));
    }
}
