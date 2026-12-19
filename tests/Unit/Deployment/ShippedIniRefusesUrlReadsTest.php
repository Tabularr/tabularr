<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\TestCase;

/**
 * Every shipped runtime turns PHP's URL reads off, and each supervisor names the php.ini that
 * does it.
 *
 * Linux and macOS read `deploy/php.posix.ini` through the `PHPRC` that `deploy/run-app.sh`
 * exports, and the container image names it in its own environment. Windows renders
 * `deploy/php.windows.ini` and `deploy/run-app.ps1` points `PHPRC` at the result. A php.ini
 * that leaves `allow_url_fopen` on lets a URL that reaches `file_get_contents()` be fetched
 * with no destination check, as docs/SECURITY.md "Outbound requests" says. The systemd unit,
 * the install scripts of every Linux package and the desktop launcher name it too, because
 * each runs PHP outside `run-app.sh`.
 */
final class ShippedIniRefusesUrlReadsTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private static function read(string $relative): string
    {
        $path = self::root() . '/' . $relative;
        self::assertFileExists($path, $relative . ' has moved, so this test checks nothing.');

        return (string) file_get_contents($path);
    }

    /**
     * The settings a shipped php.ini makes, with the renderer's placeholder lines left out.
     *
     * @return array<mixed>
     */
    private static function settings(string $relative): array
    {
        $source = preg_replace('/^\{\{[A-Z_]+\}\}$/m', '', self::read($relative)) ?? '';
        $settings = parse_ini_string($source, false, INI_SCANNER_TYPED);
        self::assertIsArray($settings, $relative . ' does not parse as a php.ini.');

        return $settings;
    }

    public function testEveryShippedIniTurnsUrlReadsOff(): void
    {
        foreach (['deploy/php.posix.ini', 'deploy/php.windows.ini'] as $ini) {
            $settings = self::settings($ini);
            self::assertArrayHasKey('allow_url_fopen', $settings, $ini . ' leaves allow_url_fopen at its default, which is on.');
            self::assertFalse($settings['allow_url_fopen'], $ini . ' must set allow_url_fopen to Off.');
        }
    }

    public function testThePosixSupervisorNamesItsIniBeforeTheServerStarts(): void
    {
        $runApp = self::read('deploy/run-app.sh');
        $export = strpos($runApp, 'export PHPRC="$APP_ROOT/deploy/php.posix.ini"');
        self::assertNotFalse($export, 'deploy/run-app.sh no longer names deploy/php.posix.ini in PHPRC.');

        $firstStart = strpos($runApp, '"${SERVER_COMMAND[@]}" &');
        self::assertNotFalse($firstStart, 'deploy/run-app.sh no longer starts the server where this test looks.');
        self::assertLessThan($firstStart, $export, 'PHPRC has to be exported before the server starts, or the server reads no php.ini.');
    }

    private const string EXPORT = 'export PHPRC="$APP_DIR/deploy/php.posix.ini"';

    public function testTheUnitNamesTheIniForItsReload(): void
    {
        $unit = self::read('deploy/linux/tabularr.service');

        self::assertMatchesRegularExpression('/^ExecReload=.* php-cli /m', $unit, 'The unit no longer runs PHP on reload, so this test checks nothing.');
        self::assertMatchesRegularExpression('/^Environment="PHPRC=\/opt\/tabularr\/deploy\/php\.posix\.ini"$/m', $unit, 'The unit runs PHP outside run-app.sh and must name deploy/php.posix.ini in PHPRC.');
    }

    /**
     * Each scriptlet that runs PHP, as `[label, lines]`. The `.rpm` runs each scriptlet in a
     * shell of its own, so the spec yields one entry per scriptlet.
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function scriptlets(): iterable
    {
        foreach (['deploy/debian/postinst', 'deploy/debian/postrm', 'deploy/arch/tabularr.install'] as $relative) {
            yield $relative => [$relative, explode("\n", self::read($relative))];
        }

        $section = null;
        $lines = [];
        foreach (explode("\n", self::read('deploy/rpm/tabularr.spec')) as $line) {
            if (preg_match('/^%([a-z]+)\b/', $line, $match) === 1) {
                if ($section !== null) {
                    yield 'tabularr.spec %' . $section => ['deploy/rpm/tabularr.spec %' . $section, $lines];
                }
                $section = $match[1];
                $lines = [];
                continue;
            }
            $lines[] = $line;
        }
        if ($section !== null) {
            yield 'tabularr.spec %' . $section => ['deploy/rpm/tabularr.spec %' . $section, $lines];
        }
    }

    public function testEveryInstallScriptNamesTheIniBeforeItsFirstPhpRun(): void
    {
        $checked = [];
        foreach (self::scriptlets() as [$label, $lines]) {
            $export = null;
            foreach ($lines as $number => $line) {
                $command = trim($line);
                if ($command === '' || str_starts_with($command, '#')) {
                    continue;
                }
                if ($command === self::EXPORT) {
                    $export ??= $number;
                }
                if (str_contains($command, 'php-cli ')) {
                    self::assertNotNull($export, $label . ' runs PHP on line ' . ($number + 1) . ' before it names deploy/php.posix.ini in PHPRC.');
                    $checked[$label] = true;
                }
            }
        }

        self::assertSame(
            ['deploy/debian/postinst', 'deploy/debian/postrm', 'deploy/arch/tabularr.install', 'deploy/rpm/tabularr.spec %post', 'deploy/rpm/tabularr.spec %preun', 'deploy/rpm/tabularr.spec %posttrans'],
            array_keys($checked),
            'The scriptlets that run PHP have changed, so this test reads the wrong ones.',
        );
    }

    public function testTheDesktopLauncherNamesTheIniForItsPhpRun(): void
    {
        $runs = array_values(array_filter(
            explode("\n", self::read('deploy/linux/tabularr-ui.sh')),
            static fn(string $line): bool => !str_starts_with(trim($line), '#') && str_contains($line, ' php-cli '),
        ));

        self::assertNotSame([], $runs, 'deploy/linux/tabularr-ui.sh no longer runs PHP, so this test checks nothing.');
        foreach ($runs as $run) {
            self::assertStringContainsString('PHPRC="$APP_DIR/deploy/php.posix.ini" ', $run);
        }
    }

    /**
     * A command the website gives for an installed Linux package names the ini, because `sudo`
     * drops the caller's `PHPRC` and the reader runs the command as it is printed.
     */
    public function testEveryLinuxPhpCommandOnTheWebsiteNamesTheIni(): void
    {
        $pages = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root() . '/site/content', \FilesystemIterator::SKIP_DOTS));
        $commands = [];
        foreach ($pages as $page) {
            if (!$page instanceof \SplFileInfo || $page->getExtension() !== 'md') {
                continue;
            }
            foreach (explode("\n", (string) file_get_contents($page->getPathname())) as $line) {
                if (str_contains($line, '/opt/tabularr/runtime/frankenphp/frankenphp php-cli ')) {
                    $commands[] = $page->getFilename() . ': ' . $line;
                }
            }
        }

        self::assertNotSame([], $commands, 'No page gives a Linux PHP command any more, so this test checks nothing.');
        foreach ($commands as $command) {
            self::assertStringContainsString(' PHPRC=/opt/tabularr/deploy/php.posix.ini ', $command);
        }
    }

    public function testTheImageNamesTheSameIniInItsEnvironment(): void
    {
        self::assertMatchesRegularExpression('/^\s+PHPRC=\/app\/deploy\/php\.posix\.ini \\\\$/m', self::read('deploy/docker/Dockerfile'));
    }

    public function testTheWindowsSupervisorPointsPhprcAtTheRenderedIni(): void
    {
        self::assertStringContainsString('$env:PHPRC = Initialize-TabularrPhpIni', self::read('deploy/run-app.ps1'));
    }

    public function testAPhpReadingThePosixIniRefusesAnHttpRead(): void
    {
        $environment = ProcessEnvironment::forChild(['PHPRC' => self::root() . '/deploy/php.posix.ini']);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());

        $code = '$warnings = []; set_error_handler(function (int $level, string $message) use (&$warnings): bool { $warnings[] = $message; return true; }); '
            . '$read = file_get_contents("http://127.0.0.1:9/"); '
            . 'echo var_export((bool) ini_get("allow_url_fopen"), true), "|", var_export($read, true), "|", implode(" / ", $warnings);';
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment->getValue());
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        [$allowed, $result, $message] = array_pad(explode('|', $output, 3), 3, '');
        self::assertSame('false', $allowed, 'A PHP that reads deploy/php.posix.ini through PHPRC still has allow_url_fopen on.');
        self::assertSame('false', $result);
        self::assertStringContainsString('allow_url_fopen=0', $message);
    }
}
