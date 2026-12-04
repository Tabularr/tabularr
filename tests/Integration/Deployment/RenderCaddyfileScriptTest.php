<?php

declare(strict_types=1);

namespace Tests\Integration\Deployment;

use App\Config\Deployment\MercureHubIdentity;
use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * bin/render-caddyfile.php run as every launcher runs it, with the FrankenPHP named.
 *
 * The script's flags and its Mercure check share one scope, and a check result once named
 * `$check` overwrote the `--check` flag, so `--write` answered "does NOT match" and wrote
 * nothing. A stand-in binary prints the `build-info` line each case needs.
 */
final class RenderCaddyfileScriptTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string REPO_ROOT = __DIR__ . '/../../..';

    public function testWriteRendersTheHubBlockAndCheckThenAgrees(): void
    {
        $root = $this->dataRoot();
        $binary = $this->fakeFrankenPhp('1.1.4');

        [$code, $output] = $this->render($root, ['--write', '--details', '--frankenphp=' . $binary]);

        self::assertSame(0, $code, $output);
        self::assertStringContainsString("Wrote the web server's settings to ", $output);
        self::assertStringContainsString('mercure: 1.1.4 from ' . $binary, $output);
        $caddyfile = (string) file_get_contents($root . '/runtime/Caddyfile');
        self::assertStringContainsString("\t\tissuer " . MercureHubIdentity::ISSUER . " {\n", $caddyfile);
        self::assertStringNotContainsString('protocol_version_compatibility', $caddyfile);

        [$code, $output] = $this->render($root, ['--check', '--frankenphp=' . $binary]);

        self::assertSame(0, $code, $output);
        self::assertStringContainsString('Caddyfile is up to date', $output);

        [$code, $output] = $this->render($root, ['--write', '--frankenphp=' . $binary]);

        self::assertSame(0, $code, $output);
        self::assertSame("The web server's settings are up to date.", trim($output));
    }

    /** Exit 78 is what deploy/run-app.sh stops on. */
    public function testAMercureTheAppCannotServeExits78AndWritesNothing(): void
    {
        $root = $this->dataRoot();

        [$code, $output] = $this->render($root, ['--write', '--frankenphp=' . $this->fakeFrankenPhp('0.24.2')]);

        self::assertSame(78, $code, $output);
        self::assertStringContainsString('carries Mercure 0.24.2', $output);
        self::assertFileDoesNotExist($root . '/runtime/Caddyfile');
    }

    /**
     * The installers run the render as the service account, which owns runtime/ and can put
     * a link there. A write through the link would reach a file outside the data root.
     */
    public function testWriteReplacesAHardLinkRatherThanWritingThroughIt(): void
    {
        $root = $this->dataRoot();
        $outside = $this->createTemporaryDirectory('render-caddyfile-outside') . '/target';
        file_put_contents($outside, "not a Caddyfile\n");
        mkdir($root . '/runtime');
        self::assertTrue(link($outside, $root . '/runtime/Caddyfile'));

        [$code, $output] = $this->render($root, ['--write']);

        self::assertSame(0, $code, $output);
        self::assertSame("not a Caddyfile\n", file_get_contents($outside));
        self::assertStringContainsString('issuer ' . MercureHubIdentity::ISSUER, (string) file_get_contents($root . '/runtime/Caddyfile'));
        self::assertSame([], glob($root . '/runtime/*.tmp'), 'The temporary file was left behind.');
    }

    public function testWriteReplacesASymbolicLinkRatherThanWritingThroughIt(): void
    {
        $root = $this->dataRoot();
        $outside = $this->createTemporaryDirectory('render-caddyfile-outside') . '/target';
        file_put_contents($outside, "not a Caddyfile\n");
        mkdir($root . '/runtime');
        if (!@symlink($outside, $root . '/runtime/Caddyfile')) {
            self::markTestSkipped('This account cannot create a symbolic link.');
        }

        [$code, $output] = $this->render($root, ['--write']);

        self::assertSame(0, $code, $output);
        self::assertSame("not a Caddyfile\n", file_get_contents($outside));
        self::assertFalse(is_link($root . '/runtime/Caddyfile'));
    }

    /** The installers no longer chmod the file, so the renderer's own mode is the one it keeps. */
    public function testWriteMakesTheCaddyfileReadableByItsOwnerAndGroupAlone(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows has no POSIX mode to read back.');
        }
        $root = $this->dataRoot();

        [$code, $output] = $this->render($root, ['--write']);

        self::assertSame(0, $code, $output);
        self::assertSame(0o640, fileperms($root . '/runtime/Caddyfile') & 0o777);
    }

    /** What the script prints is read on a screen and pasted, so neither hub key is in it. */
    public function testPrintingTheRenderedFileLeavesTheHubKeysOut(): void
    {
        $root = $this->dataRoot();

        [$code, $output] = $this->render($root, []);

        self::assertSame(0, $code, $output);
        self::assertStringContainsString('[redacted]', $output);
        self::assertStringNotContainsString(str_repeat('p', 48), $output);
        self::assertStringNotContainsString(str_repeat('s', 48), $output);
        self::assertFileDoesNotExist($root . '/runtime/Caddyfile');
    }

    /** A container or a service is sized where it is defined, and a value that fits nothing starts the app anyway. */
    public function testTheEnvironmentSizesTheWebServer(): void
    {
        $root = $this->dataRoot();

        [$code, $output] = $this->render($root, ['--write', '--details'], ['TABULARR_WEB_WORKERS' => '5', 'TABULARR_PHP_THREADS' => '7']);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('worker mode: on (5 workers)', $output);
        self::assertStringContainsString('php threads: 7', $output);

        [$code, $output] = $this->render($root, ['--write', '--details'], ['TABULARR_WEB_WORKERS' => 'many', 'TABULARR_PHP_THREADS' => '1']);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('TABULARR_WEB_WORKERS is "many"', $output);
        self::assertStringContainsString('worker mode: on (2 workers)', $output);
        self::assertStringContainsString('php threads: 4', $output);
    }

    /** A data root holding a config.json with both hub keys set. */
    private function dataRoot(): string
    {
        $root = $this->createTemporaryDirectory('render-caddyfile');
        file_put_contents($root . '/config.json', json_encode(['global_config' => [
            'mercure_publisher_jwt_key'  => str_repeat('p', 48),
            'mercure_subscriber_jwt_key' => str_repeat('s', 48),
        ]], JSON_THROW_ON_ERROR));

        return $root;
    }

    /** A stand-in for `frankenphp build-info` that reports the given Mercure version. */
    private function fakeFrankenPhp(string $mercureVersion): string
    {
        $dir = $this->createTemporaryDirectory('fake-frankenphp');
        $line = "dep\tgithub.com/dunglas/mercure/caddy\tv" . $mercureVersion;
        if (PHP_OS_FAMILY === 'Windows') {
            $path = $dir . DIRECTORY_SEPARATOR . 'frankenphp.cmd';
            file_put_contents($path, "@echo off\r\necho " . $line . "\r\n");

            return $path;
        }

        $path = $dir . '/frankenphp';
        file_put_contents($path, "#!/bin/sh\nprintf '%s\\n' '" . $line . "'\n");
        chmod($path, 0o755);

        return $path;
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $variables
     * @return array{int, string}
     */
    private function render(string $root, array $arguments, array $variables = []): array
    {
        $environment = ProcessEnvironment::forChild(['TABULARR_DATA_DIR' => $root, ...$variables]);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $process = proc_open(
            [PHP_BINARY, self::REPO_ROOT . '/bin/render-caddyfile.php', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment->getValue(),
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }
}
