<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Runs `deploy/docker/entrypoint.sh` under bash, unprivileged, for the starts it refuses.
 *
 * A refusal exits 78, which the systemd unit and the Podman quadlet do not restart, and under
 * `TABULARR_STAY_DOWN` it parks instead, because `unless-stopped` restarts any exit. The
 * copy under test points `APP_DIR` and `FRANKENPHP` at fakes that record each provision, render
 * and supervisor start. On Windows the bash is Git for Windows'.
 */
final class ContainerEntrypointRefusalTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string FAKE_FRANKENPHP = <<<'SH'
        #!/bin/sh
        case "$2" in
            */provision.php)
                echo provision >> "$TABULARR_DATA_DIR/provisions"
                exit "${FAKE_PROVISION_EXIT:-0}"
                ;;
            */render-caddyfile.php)
                echo render >> "$TABULARR_DATA_DIR/renders"
                if [ -n "${FAKE_RENDER_ERROR:-}" ]; then
                    echo "$FAKE_RENDER_ERROR" >&2
                    exit 1
                fi
                exit 0
                ;;
        esac
        exit 0

        SH;

    private const string FAKE_SUPERVISOR = <<<'SH'
        #!/bin/sh
        echo supervisor >> "$TABULARR_DATA_DIR/supervisors"
        exit 0

        SH;

    private string $bash;
    private string $root;
    private string $dataDir;
    private string $entrypoint;

    protected function setUp(): void
    {
        $bash = self::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host to run deploy/docker/entrypoint.sh with.');
        }
        $this->bash = $bash;

        $this->root = $this->createTemporaryDirectory('container-entrypoint-refusal');
        $this->dataDir = $this->root . '/data';
        mkdir($this->dataDir, 0o777, true);
        mkdir($this->root . '/app/deploy', 0o777, true);
        mkdir($this->root . '/bin');

        $this->writeExecutable($this->root . '/bin/frankenphp', self::FAKE_FRANKENPHP);
        $this->writeExecutable($this->root . '/app/deploy/run-app.sh', self::FAKE_SUPERVISOR);
        // A short sleep, so a park's backgrounded sleep does not outlive the test by an hour.
        // Each one records its pid, which is how the park test sees the park and waits it out.
        // The 120th stops the park, because a case that times out kills only the Windows
        // process tree, and Git for Windows' bash leaves the park outside it.
        $this->writeExecutable(
            $this->root . '/bin/sleep',
            "#!/bin/sh\necho \$\$ >> \"\$TABULARR_DATA_DIR/sleeps\"\n" . $this->realSleep() . " 1\n"
                . "[ \"\$(wc -l < \"\$TABULARR_DATA_DIR/sleeps\" 2>/dev/null)\" -lt 120 ] 2>/dev/null || kill -TERM \"\$PPID\" 2>/dev/null\n"
                . "exit 0\n",
        );

        $source = file_get_contents(dirname(__DIR__, 3) . '/deploy/docker/entrypoint.sh');
        self::assertIsString($source);
        $this->entrypoint = $this->root . '/entrypoint.sh';
        file_put_contents($this->entrypoint, $this->pointAtFakes($source));
    }

    public function testARenderRefusalExits78AndNeverStartsTheSupervisor(): void
    {
        [$exit, $output] = $this->runEntrypoint([
            'FAKE_RENDER_ERROR' => 'mercure_publisher_jwt_key and mercure_subscriber_jwt_key must both be set in config.json.',
        ]);

        self::assertSame(78, $exit, $output);
        self::assertSame(1, $this->recorded('renders'), $output);
        self::assertSame(0, $this->recorded('supervisors'), 'A refused render must not start the server.');
        self::assertStringContainsString('mercure_publisher_jwt_key and mercure_subscriber_jwt_key must both be set', $output);
        self::assertStringContainsString(
            "[entrypoint] FATAL: the web server's settings could not be made from config.json (exit 1).",
            $output,
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provisioningFailures(): iterable
    {
        yield 'a refusal of the data root' => ['78'];
        yield 'any other failure' => ['1'];
    }

    #[DataProvider('provisioningFailures')]
    public function testAProvisioningFailureExits78BeforeTheRender(string $provisionExit): void
    {
        [$exit, $output] = $this->runEntrypoint(['FAKE_PROVISION_EXIT' => $provisionExit]);

        self::assertSame(78, $exit, $output);
        self::assertSame(1, $this->recorded('provisions'));
        self::assertSame(0, $this->recorded('renders'));
        self::assertSame(0, $this->recorded('supervisors'));
        self::assertStringContainsString("FATAL: Tabularr cannot start with this data folder, for the reason above (exit {$provisionExit}).", $output);
    }

    public function testAnEarlyRefusalExits78(): void
    {
        [$exit, $output] = $this->runEntrypoint([], 'relative/data');

        self::assertSame(78, $exit, $output);
        self::assertStringContainsString("FATAL: TABULARR_DATA_DIR must start with a slash, and it is 'relative/data'.", $output);
    }

    /**
     * The park is seen through its own sleeps rather than a fixed wait. A second sleep means
     * the trap was set and one whole sleep ended without an exit. The entrypoint measured up
     * to 4.25 s to its park beside four parallel suites. The last sleep is waited out too,
     * because the script it runs holds `bin/sleep` open past the end of the test otherwise.
     */
    public function testUnderStayDownARefusalParksUntilItIsStopped(): void
    {
        $process = new Process(
            [
                $this->bash,
                '-c',
                'PATH="$FAKE_BIN:$PATH" "$BASH" "$ENTRYPOINT" & pid=$!; '
                . 'parked=0; while [ "$parked" -lt 2 ] && kill -0 "$pid" 2>/dev/null; do '
                . '"$REAL_SLEEP" 0.1; parked=$(cat "$TABULARR_DATA_DIR/sleeps" 2>/dev/null | wc -l); done; '
                . 'if kill -0 "$pid" 2>/dev/null; then echo "STILL RUNNING"; fi; '
                . 'kill -TERM "$pid"; wait "$pid"; echo "EXITED $?"; '
                . 'for sleeper in $(cat "$TABULARR_DATA_DIR/sleeps" 2>/dev/null); do '
                . 'while kill -0 "$sleeper" 2>/dev/null; do "$REAL_SLEEP" 0.1; done; done',
            ],
            null,
            $this->environment([
                'TABULARR_STAY_DOWN' => '1',
                'FAKE_RENDER_ERROR'       => 'refused',
                'FAKE_BIN'                => self::posixPath($this->root . '/bin'),
                'ENTRYPOINT'              => self::posixPath($this->entrypoint),
                'REAL_SLEEP'              => $this->realSleep(),
            ]),
        );
        $process->setTimeout(60);
        $process->run();
        $output = $process->getOutput() . $process->getErrorOutput();

        self::assertStringContainsString('STILL RUNNING', $output, 'A refusal under a resurrecting policy must not exit on its own.');
        self::assertStringContainsString('EXITED 78', $output, 'A stopped park must still say the start was refused.');
        self::assertSame(1, substr_count($output, "FATAL: the web server's settings"), 'The refusal is logged once.');
        self::assertSame(1, substr_count($output, 'Tabularr did not start. Fix what is named above, then restart the container.'));
        $errors = $process->getErrorOutput();
        self::assertLessThan(
            (int) strpos($errors, 'Tabularr did not start.'),
            (int) strpos($errors, "FATAL: the web server's settings"),
            'The park says to fix what is named above, so it follows the FATAL line on the same stream.',
        );
        self::assertSame(1, $this->recorded('renders'));
        self::assertSame(0, $this->recorded('supervisors'));
    }

    public function testAStartNothingRefusesHandsOverToTheSupervisor(): void
    {
        [$exit, $output] = $this->runEntrypoint(['TABULARR_STAY_DOWN' => '1']);

        self::assertSame(0, $exit, $output);
        self::assertSame(1, $this->recorded('provisions'));
        self::assertSame(1, $this->recorded('renders'));
        self::assertSame(1, $this->recorded('supervisors'), $output);
        self::assertStringNotContainsString('FATAL', $output);
    }

    /**
     * @param array<string, string> $env
     * @return array{int, string}
     */
    private function runEntrypoint(array $env, ?string $dataDir = null): array
    {
        $process = new Process([$this->bash, $this->entrypoint], null, $this->environment($env, $dataDir));
        $process->setTimeout(60);
        $process->run();

        return [(int) $process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
    }

    /**
     * @param array<string, string> $env
     * @return array<string, string|false>
     */
    private function environment(array $env, ?string $dataDir = null): array
    {
        // Unset rather than inherited, so the developer's own shell cannot change a case.
        $cleared = ['TABULARR_STAY_DOWN' => false, 'PUID' => false, 'PGID' => false, 'APP_ENTRYPOINT_DROPPED' => false];

        return ['TABULARR_DATA_DIR' => $dataDir ?? self::posixPath($this->dataDir)] + $env + $cleared;
    }

    private function pointAtFakes(string $source): string
    {
        $replacements = [
            "\nAPP_DIR=/app\n" => "\nAPP_DIR='" . self::posixPath($this->root . '/app') . "'\n",
            "\nFRANKENPHP=/usr/local/bin/frankenphp\n" => "\nFRANKENPHP='" . self::posixPath($this->root . '/bin/frankenphp') . "'\n",
        ];
        // The host's own mount table says nothing about a container.
        $source = str_replace('/proc/self/mountinfo', self::posixPath($this->root . '/no-mountinfo'), $source);
        foreach ($replacements as $line => $replacement) {
            self::assertSame(1, substr_count($source, $line), 'The entrypoint no longer sets ' . trim($line) . ' on its own line.');
            $source = str_replace($line, $replacement, $source);
        }

        return $source;
    }

    private function writeExecutable(string $path, string $contents): void
    {
        file_put_contents($path, $contents);
        chmod($path, 0o755);
    }

    private function recorded(string $record): int
    {
        $path = $this->dataDir . '/' . $record;

        return is_file($path) ? count(file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : 0;
    }

    private function realSleep(): string
    {
        $which = new Process([$this->bash, '-c', 'command -v sleep']);
        $which->run();
        $path = trim($which->getOutput());
        self::assertNotSame('', $path, 'bash found no sleep.');

        return $path;
    }

    /** The spelling bash gives a path, which on Windows turns C:\x into /c/x. */
    public static function posixPath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        if (preg_match('#^([A-Za-z]):/(.*)$#', $path, $matches) === 1) {
            return '/' . strtolower($matches[1]) . '/' . $matches[2];
        }

        return $path;
    }

    /** Git for Windows' bash on Windows, and the system bash elsewhere. */
    public static function bash(): ?string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
                // As root the entrypoint remaps the image's account, which a host does not have.
                return null;
            }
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
        // <git>/mingw64/libexec/git-core, three levels below the install.
        $candidate = dirname(trim($git->getOutput()), 3) . '/bin/bash.exe';

        return is_file($candidate) ? $candidate : null;
    }
}
