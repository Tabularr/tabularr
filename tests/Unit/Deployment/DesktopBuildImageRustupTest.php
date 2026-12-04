<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The image that builds the Linux desktop window installs Rust with a `rustup-init` it compares
 * with a SHA-256 the Containerfile pins for each architecture, as every other download of a build
 * is compared, and never runs a script it fetched without comparing it.
 *
 * The step that installs Rust is run here under bash with a `curl` that hands over a chosen file,
 * a `dpkg` that names the architecture, and a `chmod` that does nothing, so a file that is not the
 * pinned one is seen to stop the step before it runs. A build of the image on a lab guest proves
 * that the pinned files pass.
 */
final class DesktopBuildImageRustupTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string CONTAINERFILE = 'deploy/linux/desktop-build.Containerfile';

    public function testNoDownloadIsRunByAShellWithoutBeingCompared(): void
    {
        // Comments may name the script, so only the instructions are read.
        $instructions = (string) preg_replace('/^\s*#.*$/m', '', $this->source());

        self::assertDoesNotMatchRegularExpression('/\|\s*\\\\?\s*(?:ba)?sh\b/', $instructions, 'A download is piped into a shell.');
        self::assertStringNotContainsString('sh.rustup.rs', $instructions);
    }

    /** @return iterable<string, array{string, string}> */
    public static function architectures(): iterable
    {
        yield 'amd64' => ['amd64', 'x86_64-unknown-linux-gnu'];
        yield 'arm64' => ['arm64', 'aarch64-unknown-linux-gnu'];
    }

    #[DataProvider('architectures')]
    public function testEachArchitectureHasItsOwnPinnedChecksum(string $architecture, string $triple): void
    {
        $source = $this->source();

        self::assertMatchesRegularExpression('/^\s*' . $architecture . '\)\s*triple=' . preg_quote($triple, '/') . ';\s*sha256=[0-9a-f]{64}\s*;;/m', $source);
    }

    #[DataProvider('architectures')]
    public function testAFileThatIsNotThePinnedOneStopsTheStepBeforeItRuns(string $architecture, string $triple): void
    {
        [$exit, $output, $dir] = $this->runStep($architecture, "#!/bin/sh\necho ran >> \"\$FAKE_DIR/ran\"\n");

        self::assertNotSame(0, $exit, $output);
        self::assertFileDoesNotExist($dir . '/ran', 'A rustup-init that is not the pinned one ran.');
        self::assertStringContainsString('/rustup/archive/', (string) file_get_contents($dir . '/asked'));
        self::assertStringContainsString('/' . $triple . '/rustup-init', (string) file_get_contents($dir . '/asked'));
    }

    public function testAnArchitectureWithNoPinnedFileStopsTheStep(): void
    {
        [$exit, $output, $dir] = $this->runStep('riscv64', '');

        self::assertNotSame(0, $exit, $output);
        self::assertFileDoesNotExist($dir . '/asked', 'An architecture with no pinned file was downloaded.');
        self::assertStringContainsString('riscv64', $output);
    }

    private function source(): string
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/' . self::CONTAINERFILE);
        self::assertIsString($source);

        return $source;
    }

    /**
     * Runs the RUN instruction that installs Rust, with fakes in front of PATH.
     *
     * @return array{int, string, string} The exit code, the output, and the fakes' folder.
     */
    private function runStep(string $architecture, string $downloaded): array
    {
        $bash = ContainerEntrypointRefusalTest::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host to run the Containerfile step with.');
        }
        if (preg_match('/^RUN (set -eu;.*?rustup-init.*?)(?=\n\S|\n*\z)/ms', $this->source(), $match) !== 1) {
            self::fail('No RUN step installs rustup-init.');
        }

        $dir = $this->createTemporaryDirectory('desktop-build-rustup');
        mkdir($dir . '/bin');
        file_put_contents($dir . '/downloaded', $downloaded);
        $fakes = [
            'dpkg'  => "#!/bin/sh\necho {$architecture}\n",
            'curl'  => "#!/bin/sh\nout=''\nwhile [ \$# -gt 0 ]; do case \"\$1\" in -o|-sSfo) out=\"\$2\"; shift ;; https://*) echo \"\$1\" >> \"\$FAKE_DIR/asked\" ;; esac; shift; done\ncp \"\$FAKE_DIR/downloaded\" \"\$out\"\n",
            'chmod' => "#!/bin/sh\nexit 0\n",
        ];
        foreach ($fakes as $name => $body) {
            file_put_contents($dir . '/bin/' . $name, $body);
            chmod($dir . '/bin/' . $name, 0o755);
        }
        // The step writes to /tmp inside the image, which is the fakes' folder here.
        $step = str_replace('/tmp/', ContainerEntrypointRefusalTest::posixPath($dir) . '/', $match[1]);
        // PATH is set inside the script, because Windows passes its own Path beside a PATH given here.
        file_put_contents($dir . '/step.sh', 'PATH="' . ContainerEntrypointRefusalTest::posixPath($dir . '/bin') . ':$PATH"' . "\n" . $step . "\n");

        $process = new Process([$bash, $dir . '/step.sh'], null, [
            'FAKE_DIR'       => ContainerEntrypointRefusalTest::posixPath($dir),
            'RUST_TOOLCHAIN' => '1.0.0',
        ]);
        $process->setTimeout(60);
        $process->run();

        return [(int) $process->getExitCode(), $process->getOutput() . $process->getErrorOutput(), $dir];
    }
}
