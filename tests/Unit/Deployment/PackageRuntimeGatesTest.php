<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The `.deb` and `.rpm` builds refuse a FrankenPHP the installed app could not run on.
 *
 * `deploy/linux/stage-payload.sh` is the one stager both builds call. It refuses a runtime whose
 * `php-cli` shifts a script's arguments, which FrankenPHP 1.13.0 does, and a runtime whose
 * Mercure the render refuses, any version but 1.x. A lab sweep
 * built against both, and these pin the gates in the source the lab cannot reach.
 */
final class PackageRuntimeGatesTest extends TestCase
{
    private const string STAGER = 'deploy/linux/stage-payload.sh';
    private const string ARGV_CHECK = 'deploy/linux/check-php-cli-argv.php';

    public function testTheArgumentCheckPassesArgumentsHandedOverInPlace(): void
    {
        self::assertSame(0, $this->runArgumentCheck(['first', 'second']));
    }

    public function testTheArgumentCheckRefusesArgumentsThatMoved(): void
    {
        self::assertSame(1, $this->runArgumentCheck(['frankenphp', 'first', 'second']));
        self::assertSame(1, $this->runArgumentCheck(['second', 'first']));
        self::assertSame(1, $this->runArgumentCheck([]));
    }

    public function testTheStagerRunsTheArgumentCheckBeforeAnyScriptTakesOptions(): void
    {
        $stager = $this->read(self::STAGER);
        $check = strpos($stager, '"$FRANKENPHP" php-cli "$LINUX_DIR/check-php-cli-argv.php" first second');
        $prune = strpos($stager, '"$FRANKENPHP" php-cli "$LINUX_DIR/prune-export-ignore.php"');

        self::assertNotFalse($check, 'stage-payload.sh no longer runs check-php-cli-argv.php with "first second".');
        self::assertNotFalse($prune);
        self::assertLessThan($prune, $check);
        self::assertMatchesRegularExpression(
            '/check-php-cli-argv\.php" first second \\\\\n\s+\|\| die /',
            $stager,
            'A runtime that fails the argument check no longer stops the build.',
        );
    }

    public function testTheStagerRefusesAnUnpinnedRuntimeBeforeItRunsAnyOtherCheck(): void
    {
        $stager = $this->read(self::STAGER);
        $pin = strpos($stager, '"$FRANKENPHP" php-cli "$APP_ROOT/deploy/check-frankenphp-pin.php" --platform=linux-x86_64 "--binary=$FRANKENPHP"');
        $extensions = strpos($stager, '"$FRANKENPHP" php-cli "$APP_ROOT/deploy/check-runtime-extensions.php"');

        self::assertNotFalse($pin, 'stage-payload.sh no longer checks the runtime against deploy/frankenphp.json.');
        self::assertNotFalse($extensions);
        self::assertLessThan($extensions, $pin);
        self::assertMatchesRegularExpression(
            '/--binary=\$FRANKENPHP" >&2 \\\\\n\s+\|\| die /',
            $stager,
            'A runtime that fails the pin check no longer stops the build.',
        );
    }

    public function testTheStagerRendersThroughTheBundledBinaryAndStopsOnARefusal(): void
    {
        $stager = $this->read(self::STAGER);
        $render = strpos($stager, '"$FRANKENPHP" php-cli "$APP_STAGE/bin/render-caddyfile.php"');
        $bundle = strpos($stager, 'install -D -m 0755 "$FRANKENPHP" "$APP_STAGE/runtime/frankenphp/frankenphp"');

        self::assertNotFalse($render, 'stage-payload.sh no longer renders the Caddyfile through the runtime it bundles.');
        self::assertNotFalse($bundle);
        self::assertLessThan($bundle, $render, 'The Mercure check no longer runs before the runtime is bundled into the package.');
        self::assertStringContainsString('--write --details "--frankenphp=$FRANKENPHP"', $stager);
        self::assertStringContainsString('[ "$MERCURE_STATUS" -eq 0 ] \\' . "\n" . '    || die "the render refuses', $stager);
        self::assertStringContainsString("'' | *'mercure: not read'*)", $stager, 'A build-info the render could not read no longer stops the build.');
        self::assertStringContainsString(
            '--write --details "--frankenphp=$FRANKENPHP")" || MERCURE_STATUS=$?',
            $stager,
            'The render\'s exit status no longer reaches MERCURE_STATUS unpiped, so a refusal reports grep\'s 1 in place of 78.',
        );
    }

    /** @param list<string> $arguments */
    private function runArgumentCheck(array $arguments): int
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 3) . '/' . self::ARGV_CHECK, ...$arguments]);
        $process->run();

        return (int) $process->getExitCode();
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
