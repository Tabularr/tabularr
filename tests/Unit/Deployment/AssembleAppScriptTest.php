<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Runs `deploy/macos/assemble-app.sh --payload` under bash against a stand-in server tarball, window,
 * and launcher, whose Mach-O files are a header and one LC_BUILD_VERSION command, and reads the app
 * it packs. An exported `uname` reports Linux, because the script refuses any other host.
 *
 * The disk image it makes with `--signed-app` needs Podman and a Fedora container, so the build rig
 * proves that step, and the private record of the release names the run.
 */
final class AssembleAppScriptTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string VERSION = '0.1.0.10500-beta';

    private string $bash;
    private string $root;

    protected function setUp(): void
    {
        $bash = self::findBash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host to run deploy/macos/assemble-app.sh with.');
        }
        $this->bash = $bash;
        $this->root = $this->bashPath($this->createTemporaryDirectory('assemble-app'));
        if (!$this->shell('command -v python3 >/dev/null && python3 -c "import plistlib" && command -v tar >/dev/null && command -v od >/dev/null')->isSuccessful()) {
            self::markTestSkipped('No python3, tar, or od in this bash.');
        }
        file_put_contents($this->native('window'), self::machO('15.0'));
        file_put_contents($this->native('launcher'), self::machO('15.0'));
        $this->makePayload('15.0');
    }

    public function testTheAppIsLaidOutAsBuildAppLaysItOut(): void
    {
        $process = $this->assemble();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $lines = explode("\n", trim($process->getOutput()));
        self::assertSame('APP=' . $this->root . '/out/Tabularr-' . self::VERSION . '.app.tar.gz', end($lines));

        $app = $this->unpack('out/Tabularr-' . self::VERSION . '.app.tar.gz');
        self::assertSame(self::machO('15.0'), file_get_contents("$app/Contents/MacOS/Tabularr"), 'The window is the runner\'s file.');
        self::assertSame(self::machO('15.0'), file_get_contents("$app/Contents/Resources/server/deploy/macos/Tabularr"), 'The launcher is the runner\'s file.');
        self::assertFileExists("$app/Contents/Resources/server/runtime/frankenphp/frankenphp");
        self::assertFileExists("$app/Contents/Resources/Tabularr.icns");
        self::assertDirectoryDoesNotExist("$app/Contents/Resources/server/deploy/macos/server-bundle/Tabularr.app", 'sign-app.sh --app adds the server bundle with the app\'s signature.');
        $tarball = (string) hash_file('sha256', $this->native('tabularr-' . self::VERSION . '-macos-arm64.tar.gz'));
        self::assertSame("server-tarball-sha256 = $tarball\n", file_get_contents("$app/Contents/Resources/server-tarball.txt"));

        $plist = (string) file_get_contents("$app/Contents/Info.plist");
        foreach (['CFBundleIdentifier' => 'com.tabularr.tabularr', 'CFBundleExecutable' => 'Tabularr', 'CFBundleShortVersionString' => '0.1.0', 'CFBundleVersion' => '10500', 'LSMinimumSystemVersion' => '15.0'] as $key => $value) {
            self::assertStringContainsString("<key>$key</key>\n    <string>$value</string>", $plist, $key);
        }
        self::assertStringNotContainsString('$', $plist);
    }

    public function testAMachOFileForANewerMacosStopsIt(): void
    {
        file_put_contents($this->native('window'), self::machO('26.0'));
        $process = $this->assemble();

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('Contents/MacOS/Tabularr needs macOS 26.0, above the stated 15.0', $process->getErrorOutput());
        self::assertFileDoesNotExist($this->native('out/Tabularr-' . self::VERSION . '.app.tar.gz'));
    }

    public function testAMissingLauncherStopsIt(): void
    {
        unlink($this->native('launcher'));
        $process = $this->assemble();

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('--launcher names the server agent\'s launcher', $process->getErrorOutput());
    }

    /** The reader takes the highest minimum across a universal file's slices, as otool's slices give it. */
    public function testTheMinimumOfAUniversalFileIsItsHighestSlice(): void
    {
        $first = self::machO('15.0');
        $second = self::machO('15.4');
        $fat = pack('NN', 0xCAFEBABE, 2)
            . pack('NNNNN', 0x0100000C, 0, 4096, strlen($first), 12)
            . pack('NNNNN', 0x01000007, 3, 8192, strlen($second), 12);
        $fat = str_pad($fat, 4096, "\0") . str_pad($first, 4096, "\0") . $second;
        file_put_contents($this->native('fat'), $fat);
        file_put_contents($this->native('text'), "#!/bin/sh\n");

        $process = $this->shell('python3 "$1" "$2/fat" "$2/window" "$2/text"', self::repoPath() . '/deploy/macos/macho-minimum.py', $this->root);
        self::assertSame(1, $process->getExitCode(), 'A file that names no minimum fails the run.');
        // A Windows python3 gets each path as Windows spells it, so the lines are compared by file name.
        self::assertSame(
            ['fat: 15.4', 'window: 15.0', 'text: none'],
            array_map(static fn(string $line): string => basename(str_replace('\\', '/', $line)), explode("\n", trim($process->getOutput()))),
        );
    }

    /** A thin arm64 Mach-O file with one LC_BUILD_VERSION command for macOS `$minimum`. */
    private static function machO(string $minimum): string
    {
        [$major, $minor] = array_map('intval', explode('.', $minimum));
        $command = pack('VVVVVV', 0x32, 24, 1, ($major << 16) | ($minor << 8), (27 << 16), 0);

        return pack('VVVVVVVV', 0xFEEDFACF, 0x0100000C, 0, 2, 1, strlen($command), 0, 0) . $command;
    }

    /** The macOS server tarball as stage-payload.sh packs it, with its frankenphp for macOS `$minimum`. */
    private function makePayload(string $minimum): void
    {
        $server = $this->native('payload/tabularr');
        foreach (['deploy/macos/server-bundle/Tabularr.app/Contents/MacOS', 'runtime/frankenphp'] as $folder) {
            mkdir("$server/$folder", 0o755, true);
        }
        file_put_contents("$server/deploy/macos/tabularr-agent.sh", "#!/bin/sh\n");
        file_put_contents("$server/deploy/macos/server-bundle/Tabularr.icns", 'icns');
        file_put_contents("$server/deploy/macos/server-bundle/Tabularr.app/Contents/MacOS/frankenphp", self::machO($minimum));
        file_put_contents("$server/runtime/frankenphp/frankenphp", self::machO($minimum));
        $this->shell('tar -C "$1/payload" -czf "$1/tabularr-$2-macos-arm64.tar.gz" tabularr', $this->root, self::VERSION)->mustRun();
    }

    private function assemble(): Process
    {
        $process = new Process(
            [
                $this->bash, '-c', 'uname() { echo Linux; }; export -f uname; exec "$BASH" "$@"', $this->bash,
                self::repoPath() . '/deploy/macos/assemble-app.sh',
                '--payload', $this->root . '/tabularr-' . self::VERSION . '-macos-arm64.tar.gz',
                '--window', $this->root . '/window', '--launcher', $this->root . '/launcher', '--out', $this->root . '/out',
            ],
            null,
            ['TMPDIR' => $this->root],
        );
        $process->setTimeout(120);
        $process->run();

        return $process;
    }

    /** Unpacks the app tarball under the case's folder and gives the app's path as PHP opens it. */
    private function unpack(string $relative): string
    {
        $this->shell('mkdir -p "$1/unpacked" && tar -xzf "$1/$2" -C "$1/unpacked"', $this->root, $relative)->mustRun();

        return $this->native('unpacked/Tabularr.app');
    }

    private function shell(string $script, string ...$arguments): Process
    {
        $process = new Process([$this->bash, '-c', $script, $this->bash, ...$arguments]);
        $process->setTimeout(60);
        $process->run();

        return $process;
    }

    /** The folder as bash names it, which is how the script names its paths. */
    private function bashPath(string $folder): string
    {
        $process = new Process([$this->bash, '-c', 'cd "$1" && pwd', $this->bash, $folder]);
        $process->mustRun();

        return trim($process->getOutput());
    }

    /** A path under the case's folder as PHP opens it. */
    private function native(string $relative): string
    {
        $process = new Process([$this->bash, '-c', 'cygpath -m "$1" 2>/dev/null || printf "%s" "$1"', $this->bash, $this->root]);
        $process->mustRun();

        return trim($process->getOutput()) . '/' . $relative;
    }

    private static function repoPath(): string
    {
        return str_replace('\\', '/', dirname(__DIR__, 3));
    }

    /** bash, which on Windows is Git for Windows' own, never the WSL launcher in System32. */
    private static function findBash(): ?string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            foreach (['/bin/bash', '/usr/bin/bash'] as $candidate) {
                if (is_executable($candidate)) {
                    return $candidate;
                }
            }

            return null;
        }
        $git = new Process(['git', '--exec-path']);
        $git->run();
        if (!$git->isSuccessful()) {
            return null;
        }
        $candidate = dirname(trim($git->getOutput()), 3) . '/bin/bash.exe';

        return is_file($candidate) ? $candidate : null;
    }
}
