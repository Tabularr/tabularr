<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\CommandLine;
use App\Core\Process\DetachedProcess;
use App\Core\Utils\ProcessUtils;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * No detached POSIX spawn puts a variable it forwards on a command line.
 *
 * Any local account reads a process's command line from `/proc/<pid>/cmdline` or `ps`, and
 * the launchers forward the Mercure publisher key and the background runner's lease token.
 * Each launcher therefore hands its variables to {@see DetachedProcess::spawnPosix()}, which
 * passes them in the shell's environment, and {@see ProcessUtils::detachedShellCommand()}
 * takes none.
 *
 * The launchers are discovered by their `spawnPosix()` call rather than listed, so one added
 * later is covered without anybody remembering this file. Each is also read for the
 * credential-named variables it forwards, so a scan that collapsed cannot pass as compliance.
 */
final class DetachedSpawnCarriesNoSecretTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The call every POSIX launcher makes, and the marker this test discovers them by. */
    private const string SPAWN_CALL = 'DetachedProcess::spawnPosix(';

    /** The call that composes a detached POSIX spawn, which every launcher and the stream supervisor make. */
    private const string COMPOSE_CALL = 'ProcessUtils::detachedShellCommand(';

    /**
     * A `NAME=value` assignment in a source: `'='` concatenated between a name and a value,
     * or a quoted literal that ends in `NAME=`, as `'MERCURE_JWT=' . escapeshellarg($key)` does.
     */
    private const string ASSIGNMENT_PATTERN = '/\.\s*\'=\'\s*\.|[\'"][A-Z][A-Z0-9_]*=/';

    /**
     * Launchers that start a program other than Tabularr's own, which reads none of its
     * settings, so they forward no variable at all, keyed by the program. The test holds each
     * to forwarding no credential-named variable, in place of the scan's floor below.
     */
    private const array EXTERNAL_PROGRAM_LAUNCHERS = [
        'src/Updates/UpdateInstaller.php' => 'deploy/macos/update-app.sh, the Mac app\'s update script',
    ];

    /** Bumping this is fine. It exists so a collapsed scan cannot pass as compliance. */
    private const int KNOWN_LAUNCHER_COUNT = 6;

    /**
     * Env-name fragments this test considers a credential, stated here rather than read off
     * the redactor, so the subject does not grade itself.
     *
     * @var list<string>
     */
    private const array CREDENTIAL_FRAGMENTS = ['KEY', 'TOKEN', 'JWT', 'SECRET', 'PASSWORD'];

    /** @return array<string, array{string}> */
    public static function shellProvider(): array
    {
        return [
            'bash'        => ['/usr/bin/bash'],
            'sh fallback' => [''],
        ];
    }

    /** @return array<string, array{string}> */
    public static function valueProvider(): array
    {
        return [
            'plain'           => ['sp4wn-env-s3cret'],
            'shell-sensitive' => ["sp4wn 'env' \$s3cret \"!%^&*()"],
        ];
    }

    /** @return array<string, array{string}> Repository-relative path of each launcher. */
    public static function launcherProvider(): array
    {
        $cases = [];
        foreach (self::launcherFiles() as $relative) {
            $cases[$relative] = [$relative];
        }

        return $cases;
    }

    /**
     * A launcher forwards credentials, hands them to `spawnPosix()`, and composes no
     * `NAME=value` assignment of its own, which is the shape every prefix was built with.
     */
    #[DataProvider('launcherProvider')]
    public function testNoLauncherPutsAnAssignmentOnTheCommandLine(string $launcher): void
    {
        $source = (string) file_get_contents(self::repositoryRoot() . '/' . $launcher);

        if (array_key_exists($launcher, self::EXTERNAL_PROGRAM_LAUNCHERS)) {
            self::assertSame([], self::credentialEnvNames($source), $launcher . ' starts ' . self::EXTERNAL_PROGRAM_LAUNCHERS[$launcher] . ' and names a credential variable.');
        } else {
            self::assertNotSame([], self::credentialEnvNames($source), $launcher . ' forwards no credential-named variable. Has the scan collapsed?');
        }
        self::assertStringContainsString(self::SPAWN_CALL, $source);
        self::assertSame(0, preg_match(self::ASSIGNMENT_PATTERN, $source), $launcher . ' composes a NAME=value assignment.');
        self::assertStringNotContainsString('shell_exec(', $source, $launcher . ' spawns past spawnPosix().');
    }

    /** The composed command holds the program and its log, and no assignment, under either shell. */
    #[DataProvider('shellProvider')]
    public function testTheComposedCommandCarriesNoAssignment(string $bashPath): void
    {
        $composed = ProcessUtils::detachedShellCommandUnder(
            CommandLine::quoteFor('/usr/bin/php8.5', false) . ' ' . CommandLine::quoteFor('/opt/app/bin/task-worker.php', false) . ' 24843',
            '/srv/data/runtime/worker-bootstrap.log',
            $bashPath,
        );

        self::assertSame(0, preg_match('/\b[A-Z][A-Z0-9_]*=/', $composed), $composed);
        self::assertStringContainsString($bashPath === '' ? 'sh -c ' : $bashPath . ' -c ', $composed);
        self::assertStringContainsString('/proc/self/fd/', $composed);
    }

    /**
     * A real spawn: the child reads the value from its environment, and its own command
     * line does not hold it. Linux only, because the shells and `/proc` are the subject.
     */
    #[DataProvider('valueProvider')]
    public function testTheVariableReachesTheChildAndNotItsCommandLine(string $value): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('The spawn runs /bin/sh and reads /proc, which only Linux has.');
        }
        $dir = $this->createTemporaryDirectory('spawn-env');
        $out = $dir . '/env.txt';
        $cmdline = $dir . '/cmdline.txt';
        $script = 'tr "\\000" " " < /proc/$$/cmdline > ' . CommandLine::quoteFor($cmdline, false)
            . '; printf %s "$SAK_SPAWN_PROBE" > ' . CommandLine::quoteFor($out . '.tmp', false)
            . ' && mv ' . CommandLine::quoteFor($out . '.tmp', false) . ' ' . CommandLine::quoteFor($out, false);

        $spawn = DetachedProcess::spawnPosix(
            ProcessUtils::detachedShellCommand('sh -c ' . CommandLine::quoteFor($script, false), $dir . '/spawn.log'),
            ['SAK_SPAWN_PROBE' => $value],
        );

        self::assertTrue($spawn->isSuccess(), $spawn->getMessage());
        self::assertGreaterThan(0, $spawn->getValue());
        $deadline = microtime(true) + 10.0;
        while (!is_file($out) && microtime(true) < $deadline) {
            usleep(20_000);
        }
        self::assertSame($value, (string) @file_get_contents($out));
        self::assertStringNotContainsString($value, (string) @file_get_contents($cmdline));
    }

    /**
     * The discovery step's floor. A scan that found nothing would report that no launcher
     * leaks having examined none of them.
     */
    public function testTheScanFoundTheLaunchersItIsMeantTo(): void
    {
        $found = self::launcherFiles();

        self::assertGreaterThanOrEqual(self::KNOWN_LAUNCHER_COUNT, count($found), implode(', ', $found));
        foreach ([
            'src/Core/Background/BackgroundLauncher.php',
            'src/Core/Database/Migration/MigrationRunnerLauncher.php',
            'src/MediaProcessing/Subtitles/Extraction/EmbeddedText/EmbeddedTextExtractionLauncher.php',
            'src/Notifications/NotificationSenderLauncher.php',
            'src/Tasks/Execution/TaskWorkerLauncher.php',
            'src/Tasks/Scripts/ScriptTaskProbeLauncher.php',
        ] as $launcher) {
            self::assertContains($launcher, $found);
        }
    }

    /**
     * Every caller of {@see ProcessUtils::detachedShellCommand()} composes no assignment, and
     * one that runs the command past `spawnPosix()` names no credential variable, because it
     * has no way to hand one over except its command line.
     */
    public function testEveryDetachedShellCommandOutsideSpawnPosixForwardsNoCredential(): void
    {
        $found = self::filesCalling(self::COMPOSE_CALL);

        self::assertContains('src/Streaming/HlsProcessSupervisor.php', $found);
        foreach ($found as $caller) {
            $source = (string) file_get_contents(self::repositoryRoot() . '/' . $caller);
            self::assertSame(0, preg_match(self::ASSIGNMENT_PATTERN, $source), $caller . ' composes a NAME=value assignment.');
            if (!str_contains($source, self::SPAWN_CALL)) {
                self::assertSame([], self::credentialEnvNames($source), $caller . ' starts a detached shell past spawnPosix() and names a credential variable.');
            }
        }
    }

    /** The background runner hands its lease token to the child, and the scan must see it. */
    public function testTheLeaseTokenVariableIsCoveredByTheScan(): void
    {
        self::assertContains(
            'BACKGROUND_LEASE_TOKEN',
            self::credentialEnvNames((string) file_get_contents(self::repositoryRoot() . '/src/Core/Background/BackgroundLauncher.php')),
        );
    }

    /**
     * The credential-named variables a launcher forwards, read off its source: the quoted
     * literals and the `Class::CONST` names its imports resolve.
     *
     * @return list<string>
     */
    private static function credentialEnvNames(string $source): array
    {
        $names = [];
        if (preg_match_all('/\'([A-Z][A-Z0-9_]{2,})\'/', $source, $literals) !== false) {
            foreach ($literals[1] as $name) {
                $names[$name] = true;
            }
        }
        if (preg_match_all('/\b([A-Za-z_][A-Za-z0-9_]*)::([A-Z][A-Z0-9_]*)\b/', $source, $constants) !== false) {
            foreach ($constants[2] as $i => $constant) {
                $value = self::resolveConstant($source, $constants[1][$i], $constant);
                if ($value !== null) {
                    $names[$value] = true;
                }
            }
        }

        $credentials = [];
        foreach (array_keys($names) as $name) {
            foreach (self::CREDENTIAL_FRAGMENTS as $fragment) {
                if (str_contains((string) $name, $fragment)) {
                    $credentials[] = (string) $name;
                    break;
                }
            }
        }
        sort($credentials);

        return $credentials;
    }

    /** The string value of `Short::CONST` as imported by `$source`, or null. */
    private static function resolveConstant(string $source, string $shortClass, string $constant): ?string
    {
        if (preg_match('/^use\s+([^\s;]*\\\\' . preg_quote($shortClass, '/') . ');/m', $source, $match) !== 1) {
            return null;
        }
        if (!class_exists($match[1]) && !interface_exists($match[1])) {
            return null;
        }
        $value = @constant($match[1] . '::' . $constant);

        return is_string($value) ? $value : null;
    }

    /**
     * Every file under `src/` that starts a detached POSIX spawn, other than the class that
     * owns the spawn, repository-relative with forward slashes.
     *
     * @return list<string>
     */
    private static function launcherFiles(): array
    {
        return self::filesCalling(self::SPAWN_CALL);
    }

    /**
     * Every file under `src/` that makes `$call` with an argument, other than the class that
     * owns the spawn, repository-relative with forward slashes.
     *
     * @return list<string>
     */
    private static function filesCalling(string $call): array
    {
        $root = self::repositoryRoot();
        $found = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php' || $file->getFilename() === 'DetachedProcess.php') {
                continue;
            }
            // A call passes an argument, which a `{@see spawnPosix()}` in a docblock does not.
            if (preg_match('/' . preg_quote($call, '/') . '[^)]/', (string) file_get_contents($file->getPathname())) === 1) {
                $found[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }
        sort($found);

        return $found;
    }

    private static function repositoryRoot(): string
    {
        return dirname(__DIR__, 4);
    }
}
