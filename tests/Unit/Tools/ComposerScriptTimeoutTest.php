<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

/**
 * Composer runs this repository's scripts with no time limit.
 *
 * `composer test` runs the whole PHPUnit suite and `composer mutate` runs that suite once
 * per mutant. Both reach the runtime through Composer's script runner, which kills the
 * process it started after `config.process-timeout` seconds. Composer's default is 300, and
 * the suite needs longer than that, so the documented command for running the tests reported
 * a timeout partway through instead of a result. A killed run looks like a hang or a broken
 * machine rather than a limit, because the message names Symfony's `Process.php` and not the
 * suite.
 *
 * The value has to be 0, which is how Composer spells no limit. A larger finite number is
 * the same failure deferred, since the suite only grows and any ceiling is eventually a
 * ceiling again. `Config::disableProcessTimeout()` sets 0 for the same reason.
 *
 * Only the two entry points that go through Composer are affected. `vendor/bin/phpunit` run
 * directly has no limit, and neither does `tools/gate.php`, which invokes that binary rather
 * than the script.
 */
final class ComposerScriptTimeoutTest extends TestCase
{
    /**
     * Read from `composer.json` rather than from `composer config process-timeout`, because
     * the second answers from the effective configuration, which a machine-level or
     * environment override can supply. The claim is that the repository carries the setting,
     * so every checkout of it gets the behavior.
     */
    public function testComposerRunsTheLongScriptsWithNoTimeLimit(): void
    {
        $composer = json_decode((string) file_get_contents(self::repoPath('composer.json')), true);

        self::assertIsArray($composer);
        self::assertArrayHasKey('config', $composer, 'composer.json has no "config"');
        self::assertIsArray($composer['config']);

        self::assertArrayHasKey(
            'process-timeout',
            $composer['config'],
            'composer.json sets no config.process-timeout, so Composer applies its 300 second'
            . ' default and `composer test` is killed partway through the suite.',
        );

        self::assertSame(
            0,
            $composer['config']['process-timeout'],
            'config.process-timeout has to be 0, which is Composer\'s spelling of no limit.'
            . ' A finite value is the same failure once the suite grows past it.',
        );
    }

    /**
     * The two scripts the setting exists for. Renaming or removing one is fine, and leaving
     * this file claiming to protect a script that no longer exists is not.
     */
    public function testTheScriptsThatNeedItAreStillDeclared(): void
    {
        $composer = json_decode((string) file_get_contents(self::repoPath('composer.json')), true);

        self::assertIsArray($composer);
        self::assertArrayHasKey('scripts', $composer);
        self::assertIsArray($composer['scripts']);

        foreach (['test', 'mutate'] as $script) {
            self::assertArrayHasKey(
                $script,
                $composer['scripts'],
                "composer.json no longer declares the \"$script\" script.",
            );
        }
    }

    private static function repoPath(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;

        self::assertFileExists($path);

        return $path;
    }
}
