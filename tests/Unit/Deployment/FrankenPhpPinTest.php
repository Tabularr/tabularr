<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Every package build refuses a FrankenPHP other than the one `deploy/frankenphp.json` pins.
 *
 * `deploy/check-frankenphp-pin.php` is the check both the Linux stager and the Windows installer
 * build run. The behavioral tests run a copy of it beside a pin written for the test.
 */
final class FrankenPhpPinTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string PIN = 'deploy/frankenphp.json';
    private const string CHECK = 'deploy/check-frankenphp-pin.php';

    public function testThePinNamesAReleaseAndAChecksumForEveryBundledPlatform(): void
    {
        $pin = json_decode($this->read(self::PIN), true);
        self::assertIsArray($pin);
        $version = $this->field($pin, 'version');

        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $version);
        self::assertSame('https://github.com/php/frankenphp/releases/tag/v' . $version, $this->field($pin, 'release'));
        foreach (['linux-x86_64', 'linux-aarch64'] as $platform) {
            self::assertSame('frankenphp-' . $platform, $this->field($pin, $platform, 'asset'));
            self::assertSame('deploy/linux/frankenphp-build.json', $this->field($pin, $platform, 'build'), 'The Linux runtime is built from the recipe, not downloaded.');
            $entry = $pin[$platform] ?? null;
            self::assertIsArray($entry);
            if ($platform === 'linux-aarch64' && !array_key_exists('sha256', $entry)) {
                self::assertNotSame('', $this->field($pin, $platform, 'pending'), 'An aarch64 pin with no checksum names no reason.');
                continue;
            }
            self::assertArrayNotHasKey('pending', $entry, "{$platform} has a checksum and a pending reason.");
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->field($pin, $platform, 'sha256'));
            self::assertNotSame(str_repeat('0', 64), $this->field($pin, $platform, 'sha256'), "{$platform} is pinned to a placeholder.");
        }
        self::assertSame($this->field($pin, 'linux-x86_64', 'php'), $this->field($pin, 'linux-aarch64', 'php'), 'The two Linux runtimes carry different PHPs.');
        self::assertArrayNotHasKey('linux', $pin, 'A Linux pin without its architecture reads as either one.');
        self::assertSame('frankenphp-windows-x86_64.zip', $this->field($pin, 'windows', 'asset'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->field($pin, 'windows', 'sha256'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->field($pin, 'windows', 'frankenphp_exe_sha256'));
        // A release's file names the FrankenPHP it is, so two releases never publish two files of one name.
        foreach (['windows' => '', 'macos' => $this->macIsBuilt($pin) ? 'tabularr-' : ''] as $platform => $ours) {
            self::assertSame(str_replace('frankenphp-', "frankenphp-{$version}-{$ours}", $this->field($pin, $platform, 'asset')), $this->field($pin, $platform, 'published_as'));
        }
        if ($this->macIsBuilt($pin)) {
            self::assertSame('deploy/macos/frankenphp-build.json', $this->field($pin, 'macos', 'build'));
            self::assertSame('frankenphp-mac-arm64-sources.tar', $this->field($pin, 'macos', 'sources'));
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->field($pin, 'macos', 'sources_sha256'));
            self::assertSame($this->field($pin, 'linux-x86_64', 'php'), $this->field($pin, 'macos', 'php'));
        }
    }

    /** @param array<mixed> $pin */
    private function macIsBuilt(array $pin): bool
    {
        return is_array($pin['macos'] ?? null) && isset($pin['macos']['build']);
    }

    /** The sources archive a release publishes is of the pinned runtimes, and every file in it is pinned. */
    public function testTheSourcesArchiveIsOfThePinnedRuntimes(): void
    {
        $pin = json_decode($this->read(self::PIN), true);
        $list = json_decode($this->read('deploy/notices/runtime-sources.json'), true);
        self::assertIsArray($pin);
        self::assertIsArray($list);
        $version = $this->field($pin, 'version');

        self::assertSame($version, $this->field($list, 'frankenphp'), 'The pins moved and the sources did not. Read docs/PACKAGING.md "The Windows and macOS runtime files".');
        self::assertSame($this->field($pin, 'linux-x86_64', 'php'), $this->field($list, 'php'));
        $archives = ['macos-upstream' => "frankenphp-{$version}-windows-mac-sources.tar", 'macos-built' => "frankenphp-{$version}-windows-sources.tar"];
        foreach ($archives as $runtime => $name) {
            self::assertSame($name, $this->field($list, 'archives', $runtime, 'name'));
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->field($list, 'archives', $runtime, 'sha256'));
        }
        // The notices are built for the runtime the pin names, and name no other's archive.
        $notices = $this->read('THIRD-PARTY-NOTICES.txt');
        $built = $this->macIsBuilt($pin);
        self::assertGreaterThan(1, substr_count($notices, $archives[$built ? 'macos-built' : 'macos-upstream']), 'The notices no longer say where the sources are, on one line each. Rebuild them: python deploy/notices/build.py build');
        self::assertStringNotContainsString($archives[$built ? 'macos-upstream' : 'macos-built'], $notices, 'The notices are of the other macOS runtime. Rebuild them: python deploy/notices/build.py build');
        self::assertSame($built, str_contains($notices, 'frankenphp-mac-arm64-sources.tar'));

        $sources = $list['sources'] ?? null;
        self::assertIsArray($sources);
        $linked = ['windows' => [], 'macos' => []];
        foreach ($sources as $source) {
            self::assertIsArray($source);
            self::assertMatchesRegularExpression('/^[A-Za-z0-9._-]+$/', $this->field($source, 'file'));
            self::assertStringStartsWith('https://', $this->field($source, 'url'));
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->field($source, 'sha256'));
            self::assertIsArray($source['linked_by']);
            foreach ($source['linked_by'] as $platform) {
                self::assertIsString($platform);
                self::assertContains($platform, ['windows', 'macos']);
                $linked[$platform][] = $this->field($source, 'name');
            }
        }
        foreach ($linked as $platform => $names) {
            self::assertContains('FrankenPHP', $names, $platform);
            self::assertContains('PHP, with libmbfl and libbcmath', $names, $platform);
        }
        self::assertContains($version, array_column($sources, 'version', 'name'));
        self::assertSame($this->field($list, 'php'), array_column($sources, 'version', 'name')['PHP, with libmbfl and libbcmath']);
    }

    /** Every library under the GPL or the LGPL that the notices list for the macOS runtime has its sources in the archive, at the version listed. */
    public function testTheArchiveHoldsEveryCopyleftLibraryOfTheMacRuntime(): void
    {
        $components = json_decode($this->read('deploy/notices/components.json'), true);
        $list = json_decode($this->read('deploy/notices/runtime-sources.json'), true);
        self::assertIsArray($components);
        self::assertIsArray($list);
        self::assertIsArray($components['sections']);
        self::assertIsArray($list['sources']);
        $held = array_column(array_filter($list['sources'], static fn(mixed $source): bool => is_array($source) && is_array($source['linked_by'] ?? null) && in_array('macos', $source['linked_by'], true)), 'version', 'name');

        $checked = 0;
        foreach ($components['sections'] as $section) {
            if (!is_array($section) || ($section['title'] ?? '') !== 'C libraries inside FrankenPHP for macOS') {
                continue;
            }
            self::assertIsArray($section['components']);
            foreach ($section['components'] as $library) {
                self::assertIsArray($library);
                $license = $this->field($library, 'license');
                if (str_contains($license, 'GPL-') && !str_contains($license, 'chosen from')) {
                    self::assertSame($this->field($library, 'version'), $held[$this->field($library, 'name')] ?? null, $this->field($library, 'name') . ' is linked into the macOS runtime and its sources are not in the archive.');
                    $checked++;
                }
            }
        }
        self::assertSame(9, $checked);
    }

    /** The file list belongs to the pinned zip, and `pin-frankenphp-files.py` writes it again for the next one. */
    public function testTheWindowsFileListIsThePinnedZips(): void
    {
        $pin = json_decode($this->read(self::PIN), true);
        $list = json_decode($this->read('deploy/windows/frankenphp-files.json'), true);
        self::assertIsArray($pin);
        self::assertIsArray($list);
        $files = $list['files'] ?? null;
        self::assertIsArray($files);

        self::assertSame($this->field($pin, 'windows', 'sha256'), $this->field($list, 'zip_sha256'));
        self::assertSame($this->field($pin, 'windows', 'frankenphp_exe_sha256'), $files['frankenphp.exe'] ?? null);
        self::assertSame($this->field($pin, 'linux-x86_64', 'php'), $this->field($list, 'php'), 'The Windows and Linux runtimes carry different PHPs.');
        self::assertGreaterThan(50, count($files));
        foreach (['php8ts.dll', 'libcrypto-4-x64.dll', 'libwatcher-c.dll', 'ext/php_openssl.dll', 'ext/php_curl.dll'] as $needed) {
            self::assertArrayHasKey($needed, $files);
        }
        foreach ($files as $name => $hash) {
            self::assertIsString($hash);
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash, (string) $name);
        }
    }

    public function testTheCheckPassesTheBinaryThePinNames(): void
    {
        [$check, $binary] = $this->pinnedCopy('linux-x86_64', 'sha256', 'a binary');

        $run = $this->runCheck($check, ['--platform=linux-x86_64', '--binary=' . $binary]);

        self::assertSame(0, $run['status'], $run['text']);
        self::assertStringContainsString('is the pinned FrankenPHP 9.9.9 (asset-linux-x86_64)', $run['text']);
    }

    public function testTheWindowsCheckComparesTheExecutableInsideTheZip(): void
    {
        [$check, $binary] = $this->pinnedCopy('windows', 'frankenphp_exe_sha256', 'an executable');

        $run = $this->runCheck($check, ['--platform=windows', '--binary=' . $binary]);

        self::assertSame(0, $run['status'], $run['text']);
    }

    public function testTheCheckRefusesAnyOtherBinaryAndNamesBothChecksums(): void
    {
        [$check, $binary] = $this->pinnedCopy('linux-x86_64', 'sha256', 'a binary');
        file_put_contents($binary, 'another binary');

        $run = $this->runCheck($check, ['--platform=linux-x86_64', '--binary=' . $binary]);

        self::assertSame(1, $run['status']);
        self::assertStringContainsString('is not the pinned FrankenPHP 9.9.9 (asset-linux-x86_64)', $run['text']);
        self::assertStringContainsString('expected sha256 ' . hash('sha256', 'a binary'), $run['text']);
        self::assertStringContainsString('actual   sha256 ' . hash('sha256', 'another binary'), $run['text']);
    }

    public function testARefusedBuiltRuntimeNamesTheRecipeToBuildItFrom(): void
    {
        [$check, $binary] = $this->pinnedCopy('linux-x86_64', 'sha256', 'a binary', ['build' => 'deploy/linux/frankenphp-build.json']);
        file_put_contents($binary, 'another binary');

        $run = $this->runCheck($check, ['--platform=linux-x86_64', '--binary=' . $binary]);

        self::assertSame(1, $run['status']);
        self::assertStringContainsString('Build it with deploy/linux/build-frankenphp.sh from deploy/linux/frankenphp-build.json', $run['text']);
    }

    public function testARefusedMacRuntimeNamesItsOwnBuild(): void
    {
        [$check, $binary] = $this->pinnedCopy('macos', 'sha256', 'a binary', ['build' => 'deploy/macos/frankenphp-build.json']);
        file_put_contents($binary, 'another binary');

        $run = $this->runCheck($check, ['--platform=macos', '--binary=' . $binary]);

        self::assertSame(1, $run['status']);
        self::assertStringContainsString('Build it with deploy/macos/build-frankenphp.sh on a Mac from deploy/macos/frankenphp-build.json', $run['text']);
    }

    public function testTheCheckRefusesAMissingBinaryAndAMissingOption(): void
    {
        [$check, $binary] = $this->pinnedCopy('linux-x86_64', 'sha256', 'a binary');

        self::assertSame(1, $this->runCheck($check, ['--platform=linux-x86_64', '--binary=' . $binary . '.missing'])['status']);
        self::assertSame(1, $this->runCheck($check, ['--binary=' . $binary])['status']);
        self::assertSame(1, $this->runCheck($check, ['--platform=mac', '--binary=' . $binary])['status']);
        self::assertSame(1, $this->runCheck($check, ['--platform=linux', '--binary=' . $binary])['status'], 'A Linux platform without its architecture passed.');
        self::assertSame(1, $this->runCheck($check, ['--platform=windows', '--binary=' . $binary])['status'], 'A platform the pin has no checksum for passed.');
        self::assertSame(1, $this->runCheck($check, ['--platform=linux-aarch64', '--binary=' . $binary])['status'], 'The x86_64 checksum passed an aarch64 check.');
    }

    public function testAPendingPlatformRefusesEveryBinaryAndNamesTheReason(): void
    {
        [$check, $binary] = $this->pinnedCopy('linux-aarch64', 'built_from', 'a binary', ['pending' => 'Build it on an arm64 machine.']);

        $run = $this->runCheck($check, ['--platform=linux-aarch64', '--binary=' . $binary]);

        self::assertSame(1, $run['status']);
        self::assertStringContainsString('no linux-aarch64 runtime is pinned for FrankenPHP 9.9.9. Build it on an arm64 machine.', $run['text']);
    }

    public function testTheCheckReadsNamedOptionsWherePhpCliShiftsArgv(): void
    {
        [$check, $binary] = $this->pinnedCopy('linux-x86_64', 'sha256', 'a binary');

        self::assertSame(0, $this->runCheck($check, ['frankenphp', '--platform=linux-x86_64', '--binary=' . $binary])['status']);
    }

    /**
     * Copies the check into a directory beside a pin for one platform, and writes the binary it names.
     *
     * @param array<string, string> $extra
     * @return array{string, string}
     */
    private function pinnedCopy(string $platform, string $hashKey, string $content, array $extra = []): array
    {
        $dir = $this->createTemporaryDirectory('frankenphp-pin');
        $binary = $dir . '/frankenphp';
        file_put_contents($binary, $content);
        file_put_contents($dir . '/frankenphp.json', (string) json_encode([
            'version' => '9.9.9',
            'release' => 'https://example.invalid/v9.9.9',
            $platform => ['asset' => 'asset-' . $platform, $hashKey => hash('sha256', $content), ...$extra],
        ]));
        copy(dirname(__DIR__, 3) . '/' . self::CHECK, $dir . '/check-frankenphp-pin.php');

        return [$dir . '/check-frankenphp-pin.php', $binary];
    }

    /**
     * @param list<string> $arguments
     * @return array{status: int, text: string}
     */
    private function runCheck(string $check, array $arguments): array
    {
        $process = new Process([PHP_BINARY, $check, ...$arguments]);
        $process->run();

        return ['status' => (int) $process->getExitCode(), 'text' => $process->getOutput() . $process->getErrorOutput()];
    }

    /** @param array<mixed> $document */
    private function field(array $document, string ...$path): string
    {
        $value = $document;
        foreach ($path as $key) {
            self::assertIsArray($value, implode('.', $path) . ' is missing from the pin.');
            self::assertArrayHasKey($key, $value, implode('.', $path) . ' is missing from the pin.');
            $value = $value[$key];
        }
        self::assertIsString($value, implode('.', $path) . ' is not a string.');

        return $value;
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
