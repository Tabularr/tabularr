<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Both builds that take a FrankenPHP release file ask upstream, then the copy the website keeps, then
 * this release's own files, and refuse when none is the pinned one.
 *
 * The Windows half runs `build-installer.ps1`'s own functions, cut out of the file, under Windows
 * PowerShell. The macOS half runs `deploy/macos/fetch-runtime.sh` under bash, which on Windows is
 * Git for Windows'. All three addresses are folders here.
 */
final class PinnedRuntimeDownloadTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string PINNED = 'the pinned runtime';

    private const string REPLACED = 'the rebuilt runtime';

    private string $dir = '';

    /** @return iterable<string, array{?string, ?string, ?string, bool, list<string>}> */
    public static function addresses(): iterable
    {
        $replaced = 'is another file (sha256 ' . hash('sha256', self::REPLACED) . ')';
        $website  = '/site/runtime/' . hash('sha256', self::PINNED) . '/';
        yield 'upstream has it' => [self::PINNED, null, null, true, ['it is the pinned file']];
        yield 'upstream replaced it and the website keeps it' => [self::REPLACED, self::PINNED, null, true, ['/up/releases/download/v9.9.9/', $replaced, $website, 'it is the pinned file']];
        yield 'upstream replaced it and the release has it' => [self::REPLACED, null, self::PINNED, true, ['/up/releases/download/v9.9.9/', $replaced, $website, 'could not be read', '/mine/releases/download/v0.2.0-beta/', 'it is the pinned file']];
        yield 'upstream lost it' => [null, self::PINNED, null, true, ['could not be read', $website, 'it is the pinned file']];
        yield 'the website holds another' => [null, self::REPLACED, self::PINNED, true, [$website, $replaced, '/mine/releases/download/v0.2.0-beta/', 'it is the pinned file']];
        yield 'all have another' => [self::REPLACED, 'a third runtime', 'a fourth runtime', false, [$replaced, 'is another file (sha256 ' . hash('sha256', 'a third runtime') . ')', 'is another file (sha256 ' . hash('sha256', 'a fourth runtime') . ')']];
        yield 'none has one' => [null, null, null, false, ['/up/releases/download/v9.9.9/', 'could not be read', $website, 'could not be read', '/mine/releases/download/v0.2.0-beta/', 'could not be read']];
    }

    /** @param list<string> $said */
    #[DataProvider('addresses')]
    public function testTheWindowsBuildAsksUpstreamThenTheWebsiteThenTheRelease(?string $upstream, ?string $website, ?string $release, bool $passes, array $said): void
    {
        $this->checkout('windows', $upstream, $release, website: $website);

        $this->assertFetched($this->runWindows(), $passes, $said, $this->dir . '/cache/frankenphp-9.9.9-windows-x86_64.zip');
    }

    /** @param list<string> $said */
    #[DataProvider('addresses')]
    public function testTheMacBuildAsksUpstreamThenTheWebsiteThenTheRelease(?string $upstream, ?string $website, ?string $release, bool $passes, array $said): void
    {
        $this->checkout('macos', $upstream, $release, website: $website);

        $this->assertFetched($this->runMac(), $passes, $said, $this->dir . '/deploy/macos/build-cache/frankenphp-9.9.9-mac-arm64');
    }

    /** A kept file is compared each time, and one that is not the pinned one is downloaded again. */
    public function testAKeptWindowsFileIsTakenOnlyWhenItIsThePinnedOne(): void
    {
        $this->checkout('windows', null, null);
        mkdir($this->dir . '/cache');
        $kept = $this->dir . '/cache/frankenphp-9.9.9-windows-x86_64.zip';
        file_put_contents($kept, self::PINNED);
        $this->assertFetched($this->runWindows(), true, ['taking frankenphp-9.9.9-windows-x86_64.zip from'], $kept);

        file_put_contents($kept, self::REPLACED);
        $run = $this->runWindows();
        self::assertFalse($run['passed'], $run['text']);
        self::assertStringContainsString('could not be read', $run['text']);
    }

    public function testAKeptMacFileIsTakenOnlyWhenItIsThePinnedOne(): void
    {
        $this->checkout('macos', null, null);
        mkdir($this->dir . '/deploy/macos/build-cache', recursive: true);
        $kept = $this->dir . '/deploy/macos/build-cache/frankenphp-9.9.9-mac-arm64';
        file_put_contents($kept, self::PINNED);
        $this->assertFetched($this->runMac(), true, ['taking frankenphp-9.9.9-mac-arm64 from'], $kept);

        file_put_contents($kept, self::REPLACED);
        $run = $this->runMac();
        self::assertFalse($run['passed'], $run['text']);
        self::assertStringContainsString('could not be read', $run['text']);
    }

    /** A pin of the runtime this project builds takes the file it built, then the release's, and never upstream's. */
    public function testABuiltMacRuntimeIsTakenFromItsBuildOrTheRelease(): void
    {
        $this->checkout('macos', self::PINNED, null, ['build' => 'deploy/macos/frankenphp-build.json']);
        $run = $this->runMac();
        self::assertFalse($run['passed'], $run['text']);
        self::assertStringNotContainsString('/up/releases/', $run['text']);
        self::assertStringContainsString('build it on a Mac with deploy/macos/build-frankenphp.sh', $run['text']);

        mkdir($this->dir . '/deploy/macos/dist', recursive: true);
        file_put_contents($this->dir . '/deploy/macos/dist/frankenphp-mac-arm64', self::REPLACED);
        self::assertFalse($this->runMac()['passed'], 'A build of another recipe is taken.');
        file_put_contents($this->dir . '/deploy/macos/dist/frankenphp-mac-arm64', self::PINNED);
        $kept = $this->dir . '/deploy/macos/build-cache/frankenphp-9.9.9-mac-arm64';
        $this->assertFetched($this->runMac(), true, ['keeping deploy/macos/dist/frankenphp-mac-arm64 as frankenphp-9.9.9-mac-arm64'], $kept);

        unlink($this->dir . '/deploy/macos/dist/frankenphp-mac-arm64');
        unlink($kept);
        file_put_contents($this->dir . '/mine/releases/download/v0.2.0-beta/frankenphp-9.9.9-mac-arm64', self::PINNED);
        $this->assertFetched($this->runMac(), true, ['/site/runtime/' . hash('sha256', self::PINNED) . '/frankenphp-9.9.9-mac-arm64 could not be read', '/mine/releases/download/v0.2.0-beta/', 'it is the pinned file'], $kept);

        unlink($kept);
        unlink($this->dir . '/mine/releases/download/v0.2.0-beta/frankenphp-9.9.9-mac-arm64');
        file_put_contents($this->dir . '/site/runtime/' . hash('sha256', self::PINNED) . '/frankenphp-9.9.9-mac-arm64', self::PINNED);
        $run = $this->runMac();
        $this->assertFetched($run, true, ['/site/runtime/', 'it is the pinned file'], $kept);
        self::assertStringNotContainsString('/up/releases/', $run['text']);
        self::assertStringNotContainsString('/mine/releases/', $run['text']);
    }

    /** TABULARR_RUNTIME_URL names another folder of the website's copies, such as a copy of it on this computer. */
    public function testTheWebsitesAddressCanBeAnotherFolder(): void
    {
        $other = $this->createTemporaryDirectory('pinned-runtime-copy');
        $pinned = $other . '/' . hash('sha256', self::PINNED);
        mkdir($pinned);
        file_put_contents($pinned . '/frankenphp-9.9.9-mac-arm64', self::PINNED);
        file_put_contents($pinned . '/frankenphp-9.9.9-windows-x86_64.zip', self::PINNED);
        $address = 'file:///' . ltrim(str_replace('\\', '/', $other), '/');

        $this->checkout('macos', null, null);
        $mac = $this->runMac(['export TABULARR_RUNTIME_URL=' . escapeshellarg($address)]);
        $this->assertFetched($mac, true, [$address . '/' . hash('sha256', self::PINNED) . '/frankenphp-9.9.9-mac-arm64', 'it is the pinned file'], $this->dir . '/deploy/macos/build-cache/frankenphp-9.9.9-mac-arm64');
        self::assertStringNotContainsString('/site/runtime/', $mac['text']);

        $this->checkout('windows', null, null);
        $windows = $this->runWindows('$env:TABULARR_RUNTIME_URL = ' . "'" . $address . "'");
        $this->assertFetched($windows, true, [$address . '/' . hash('sha256', self::PINNED) . '/frankenphp-9.9.9-windows-x86_64.zip', 'it is the pinned file'], $this->dir . '/cache/frankenphp-9.9.9-windows-x86_64.zip');
        self::assertStringNotContainsString('/site/runtime/', $windows['text']);
    }

    /** The repository's own files name the addresses, so a change of how either is written is caught here. */
    public function testBothBuildsReadTheRealPinAndTheRealRelease(): void
    {
        $root = dirname(__DIR__, 3);
        $pin = json_decode((string) file_get_contents($root . '/deploy/frankenphp.json'), true);
        self::assertIsArray($pin);
        self::assertIsArray($pin['macos']);
        self::assertIsString($pin['version']);
        self::assertIsString($pin['macos']['published_as']);

        $this->dir = $this->createTemporaryDirectory('pinned-runtime');
        foreach (['deploy/frankenphp.json', 'src/Core/AppVersion.php'] as $file) {
            @mkdir(dirname($this->dir . '/' . $file), recursive: true);
            copy($root . '/' . $file, $this->dir . '/' . $file);
        }
        // The downloaders are replaced, so both addresses are named and neither is asked.
        $mac = $this->runMac(['curl() { return 6; }', 'export -f curl']);
        // A pin that waits for a Mac's build names no file, and the fetch says why and asks nobody.
        if (isset($pin['macos']['pending'])) {
            self::assertIsString($pin['macos']['pending']);
            self::assertStringContainsString('deploy/frankenphp.json pins no macOS runtime for FrankenPHP ' . $pin['version'] . ' yet. ' . $pin['macos']['pending'], $mac['text']);
            self::assertStringNotContainsString('could not be read', $mac['text']);
        } else {
            self::assertSame(!isset($pin['macos']['build']), str_contains($mac['text'], 'https://github.com/php/frankenphp/releases/download/v' . $pin['version'] . '/frankenphp-mac-arm64 could not be read'));
            self::assertIsString($pin['macos']['sha256']);
            $this->assertInOrder($mac['text'], ['https://tabularr.com/runtime/' . $pin['macos']['sha256'] . '/' . $pin['macos']['published_as'] . ' could not be read', '/' . $pin['macos']['published_as'] . ' could not be read']);
            self::assertMatchesRegularExpression('~https://github\.com/tabularr/tabularr/releases/download/v\d+\.\d+\.\d+(-[a-z]+)?/' . preg_quote($pin['macos']['published_as'], '~') . ' could not be read~', $mac['text']);
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $windows = $this->runWindows('function Invoke-WebRequest { throw "off" }');
            self::assertIsArray($pin['windows']);
            self::assertIsString($pin['windows']['sha256']);
            self::assertIsString($pin['windows']['published_as']);
            $this->assertInOrder($windows['text'], [
                'https://github.com/php/frankenphp/releases/download/v' . $pin['version'] . '/frankenphp-windows-x86_64.zip could not be read',
                'https://tabularr.com/runtime/' . $pin['windows']['sha256'] . '/' . $pin['windows']['published_as'] . ' could not be read',
                'https://github.com/tabularr/tabularr/releases/download/',
            ]);
            self::assertMatchesRegularExpression('~https://github\.com/tabularr/tabularr/releases/download/v\d+\.\d+\.\d+(-[a-z]+)?/frankenphp-' . preg_quote($pin['version'], '~') . '-windows-x86_64\.zip could not be read~', $windows['text']);
        }
    }

    /** A build that is given no runtime fetches one, and one that is given a runtime asks no address. */
    /**
     * The error of a build that found the pinned file nowhere says what each address answered, the reason
     * a download failed included, such as a 404 or a name that does not resolve, not only that it failed.
     */
    public function testTheErrorSaysWhyEachAddressCouldNotBeRead(): void
    {
        $this->checkout('macos', null, null);
        $mac = $this->runMac();
        $this->checkout('windows', null, null);
        $windows = $this->runWindows();

        foreach (['macOS' => $mac, 'Windows' => $windows] as $build => $run) {
            self::assertFalse($run['passed'], $run['text']);
            $error = (string) preg_replace('/\s+/', ' ', str_replace('\\', '/', substr($run['text'], (int) strpos($run['text'], 'could not be downloaded'))));
            self::assertSame(3, preg_match_all('~ could not be read: \S~', $error), "The {$build} error does not say why each of the three addresses could not be read: {$error}");
        }
        self::assertStringContainsString('could not be read: curl: (37)', (string) preg_replace('/\s+/', ' ', $mac['text']), 'curl names a file it could not open with its error 37.');
    }

    /** A checkout whose AppVersion names no website has no address for the website's copy, so both builds refuse before they download. */
    public function testABuildRefusesAVersionThatNamesNoWebsite(): void
    {
        foreach (['macos', 'windows'] as $platform) {
            $this->checkout($platform, self::PINNED, null);
            $version = $this->dir . '/src/Core/AppVersion.php';
            file_put_contents($version, (string) preg_replace('/^.*const string WEBSITE.*\n/m', '', (string) file_get_contents($version)));

            $run = $platform === 'macos' ? $this->runMac() : $this->runWindows();

            self::assertFalse($run['passed'], "The {$platform} build went on without a website: {$run['text']}");
            self::assertStringContainsString('names no release or no website', $run['text']);
            self::assertStringNotContainsString('downloading', $run['text']);
        }
    }

    public function testTheBuildsFetchOnlyWhatTheyAreNotGiven(): void
    {
        $installer = $this->read('deploy/windows/installer/build-installer.ps1');
        $fetch = strpos($installer, 'if ([string]::IsNullOrWhiteSpace($FrankenPhpDir)) {' . "\n    \$pinnedZip = Get-PinnedFrankenPhp ");
        self::assertIsInt($fetch);
        self::assertLessThan(strpos($installer, "\nAssert-BundleFiles \$FrankenPhpDir \$bundleFiles"), $fetch, 'A downloaded zip is extracted after the check that compares its files.');
        self::assertStringNotContainsString("Join-Path \$env:USERPROFILE '.frankenphp'", $this->read('deploy/build.ps1'));

        $stager = $this->read('deploy/macos/stage-payload.sh');
        $fetch = strpos($stager, 'if [ -z "$MACOS_FRANKENPHP" ]; then' . "\n    MACOS_FRANKENPHP=\"\$(bash \"\$MACOS_DIR/fetch-runtime.sh\")\" || die ");
        self::assertIsInt($fetch);
        self::assertLessThan(strpos($stager, 'check-frankenphp-pin.php" --platform=macos'), $fetch);
    }

    /**
     * Writes a checkout that pins one platform, with the three addresses as folders beside it.
     *
     * @param array<string, string> $extra
     */
    private function checkout(string $platform, ?string $upstream, ?string $release, array $extra = [], ?string $website = null): void
    {
        $this->dir = $this->createTemporaryDirectory('pinned-runtime');
        $asset = $platform === 'windows' ? 'frankenphp-windows-x86_64.zip' : 'frankenphp-mac-arm64';
        $name = str_replace('frankenphp-', 'frankenphp-9.9.9-', $asset);
        $base = 'file:///' . ltrim(str_replace('\\', '/', $this->dir), '/');
        mkdir($this->dir . '/deploy');
        mkdir($this->dir . '/src/Core', recursive: true);
        file_put_contents($this->dir . '/deploy/frankenphp.json', json_encode([
            'version' => '9.9.9',
            'release' => $base . '/up/releases/tag/v9.9.9',
            'linux-x86_64' => ['asset' => 'frankenphp-linux-x86_64', 'sha256' => str_repeat('a', 64)],
            $platform => ['asset' => $asset, ...$extra, 'published_as' => $name, 'sha256' => hash('sha256', self::PINNED)],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        file_put_contents($this->dir . '/src/Core/AppVersion.php', "<?php\nfinal class AppVersion\n{\n    public const string WEBSITE = '{$base}/site';\n    public const string REPOSITORY_URL = '{$base}/mine';\n    public const string VERSION = '0.2.0';\n    public const string CHANNEL = 'beta';\n}\n");
        $kept = '/site/runtime/' . hash('sha256', self::PINNED) . '/' . $name;
        foreach (['/up/releases/download/v9.9.9/' . $asset => $upstream, $kept => $website, '/mine/releases/download/v0.2.0-beta/' . $name => $release] as $path => $content) {
            mkdir(dirname($this->dir . $path), recursive: true);
            if ($content !== null) {
                file_put_contents($this->dir . $path, $content);
            }
        }
    }

    /**
     * @param array{passed: bool, text: string} $run
     * @param list<string> $said
     */
    private function assertFetched(array $run, bool $passes, array $said, string $kept): void
    {
        self::assertSame($passes, $run['passed'], $run['text']);
        $text = (string) preg_replace('/\s+/', ' ', str_replace('\\', '/', $run['text']));
        $at = 0;
        foreach ($said as $part) {
            $next = strpos($text, $part, $at);
            self::assertIsInt($next, "\"{$part}\" is missing after character {$at} of: {$text}");
            $at = $next;
        }
        if ($passes) {
            self::assertStringEqualsFile($kept, self::PINNED);
        } else {
            self::assertFileDoesNotExist($kept);
            self::assertStringContainsString('could not be downloaded (expected sha256 ' . hash('sha256', self::PINNED) . ')', $text);
            self::assertStringContainsString('Re-pinning a replaced asset', $text);
            // The error names what each of the three addresses answered.
            foreach (['/up/releases/download/v9.9.9/', '/site/runtime/', '/mine/releases/download/v0.2.0-beta/'] as $address) {
                self::assertStringContainsString($address, substr($text, (int) strpos($text, 'could not be downloaded')), "The error does not name {$address}.");
            }
        }
        self::assertFileDoesNotExist($kept . '.part');
    }

    /** @param list<string> $parts Each part, which must come after the one before it. */
    private function assertInOrder(string $text, array $parts): void
    {
        $text = (string) preg_replace('/\s+/', ' ', str_replace('\\', '/', $text));
        $at   = 0;
        foreach ($parts as $part) {
            $next = strpos($text, $part, $at);
            self::assertIsInt($next, "\"{$part}\" is missing after character {$at} of: {$text}");
            $at = $next;
        }
    }

    /** @return array{passed: bool, text: string} */
    private function runWindows(string $before = ''): array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('build-installer.ps1 runs under Windows PowerShell.');
        }
        $build = $this->read('deploy/windows/installer/build-installer.ps1');
        $start = strpos($build, '# The pinned Windows zip and the three addresses it is published at.');
        $end = strpos($build, '# Reads the pin of the certificate list');
        self::assertIsInt($start);
        self::assertIsInt($end);
        @mkdir($this->dir . '/cache');
        file_put_contents($this->dir . '/probe.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            'function Write-Log([string] $message) { Write-Output "[build-installer] $message" | Out-Host }',
            substr($build, $start, $end - $start),
            $before,
            '$source = Get-Content -LiteralPath (Join-Path $PSScriptRoot "src\Core\AppVersion.php") -Raw',
            'try { Write-Host "zip: $(Get-PinnedFrankenPhp (Read-FrankenPhpPin (Join-Path $PSScriptRoot "deploy\frankenphp.json") $source) (Join-Path $PSScriptRoot "cache"))"; exit 0 }',
            'catch { Write-Host $_.Exception.Message; exit 1 }',
        ]));
        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $this->dir . '/probe.ps1']);
        $process->setTimeout(null);
        $process->run();

        return ['passed' => $process->getExitCode() === 0, 'text' => $process->getOutput() . $process->getErrorOutput()];
    }

    /**
     * @param list<string> $before Lines bash runs first.
     * @return array{passed: bool, text: string}
     */
    private function runMac(array $before = []): array
    {
        $bash = self::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host to run fetch-runtime.sh with.');
        }
        $script = str_replace('\\', '/', dirname(__DIR__, 3)) . '/deploy/macos/fetch-runtime.sh';
        $process = new Process([$bash, '-c', implode("\n", [...$before, 'bash "$1" --root "$2"']), $bash, $script, str_replace('\\', '/', $this->dir)]);
        $process->setTimeout(60);
        $process->run();
        $text = $process->getOutput() . $process->getErrorOutput();

        return ['passed' => $process->getExitCode() === 0, 'text' => $text];
    }

    /** bash, which on Windows is Git for Windows' own, never the WSL launcher in System32. */
    private static function bash(): ?string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            foreach (['/bin/bash', '/usr/bin/bash'] as $candidate) {
                if (is_file($candidate)) {
                    return $candidate;
                }
            }

            return null;
        }
        $git = new Process(['git', '--exec-path']);
        $git->run();
        $candidate = dirname(trim($git->getOutput()), 3) . '/bin/bash.exe';

        return is_file($candidate) ? $candidate : null;
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
