<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Process;

use App\Config\AppDataRoot;
use App\Core\Process\CommandLine;
use App\Core\Process\NonInheritingSpawn;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Runs the hop's direct (`NUL`) form for real.
 *
 * The unit tests assert the generated script's *text*, which covers the decisions that
 * fail silently, but text cannot prove PowerShell accepts the script, and the two
 * promises callers actually build on are runtime properties:
 *
 * - the pid in the Result is the child's own pid. HlsProcessSupervisor writes it to
 * a lock file and later kills the transcode by it, so a wrapper's pid (cmd.exe's, say)
 * would quietly turn every "stop it" into a no-op on a process that keeps encoding;
 * - a command with no arguments spawns at all. `-ArgumentList ''` throws under
 * PowerShell 5.1, so this is the exact shape that works on the direct proc_open path
 * and would break only under the hop, where nothing else exercises it.
 *
 * (The cmd.exe form's runtime behavior, socket, env, log, is covered by
 * {@see ListenSocketInheritanceTest}, which spawns it inside the full kill/probe repro.)
 */
final class NonInheritingSpawnExecutionTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;

    /** @var list<int> */
    private array $spawned = [];

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('NonInheritingSpawn is the Windows dev-server hop; POSIX never routes here.');
        }

        $this->tempDir = $this->createTemporaryDirectory('noninheriting-exec') . '/noninheriting-exec';
        if (!mkdir($this->tempDir, 0777, true) && !is_dir($this->tempDir)) {
            self::fail('Could not create temp dir: ' . $this->tempDir);
        }
        // Keep the generated.ps1 out of the real data root, and, more importantly, stop
        // AppDataRoot scaffolding a decoy `data/` directory inside the worktree. The putenv
        // alone is not enough: resolve() memoizes for the process lifetime, and by the time
        // this test runs, an earlier one has usually resolved already. So drop the memo
        // through the test seam or the override never takes.
        putenv(AppDataRoot::ENV_VAR . '=' . $this->tempDir);
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
        foreach ($this->spawned as $pid) {
            @exec('taskkill /PID ' . $pid . ' /T /F 2>&1');
        }
    }

    public function testTheNulFormReportsTheChildsOwnPid(): void
    {
        $marker = $this->tempDir . '/child.pid';
        $script = $this->tempDir . '/child.php';
        // Written under a temporary name and renamed, so the marker never exists empty. The
        // test reads it the moment it appears.
        file_put_contents(
            $script,
            '<?php $marker = ' . var_export($marker, true) . ';'
            . ' file_put_contents($marker . ".tmp", (string)getmypid()); rename($marker . ".tmp", $marker); sleep(90);',
        );

        $result = NonInheritingSpawn::spawn('"' . PHP_BINARY . '" -f "' . $script . '"', 'NUL');
        self::assertTrue($result->isSuccess(), 'Spawn failed: ' . $result->getMessage());

        $reported = (int) $result->getValue();
        $this->spawned[] = $reported;

        // Generous, because the hop starts PowerShell before the child, and both start slowly
        // on a machine crowded by parallel test suites.
        $deadline = microtime(true) + 60.0;
        while (microtime(true) < $deadline && !is_file($marker)) {
            usleep(100_000);
        }
        self::assertFileExists($marker, 'The child never started, so the pid identifies nothing.');

        self::assertSame(
            (int) file_get_contents($marker),
            $reported,
            'The Result pid is not the child\'s own pid. A wrapper pid here silently breaks '
            . 'HlsProcessSupervisor: liveness checks probe a dead process and kills no-op.',
        );
    }

    /**
     * A child that writes a log starts from a folder of any name Windows allows, with the
     * arguments and the environment it was given, as it does on the direct path.
     *
     * The data root is inside that folder too, because the spawn script is written under it
     * and the log of a real worker lies under it. A task worker starts this way, so a name
     * this form cannot carry is an install on which no task starts.
     */
    #[DataProvider('folderNames')]
    public function testTheLogFormStartsAChildFromAFolderOfAnyName(string $name): void
    {
        $dir = $this->tempDir . '/' . $name;
        self::assertTrue(mkdir($dir . '/root', 0777, true));
        putenv(AppDataRoot::ENV_VAR . '=' . $dir . '/root');
        AppDataRoot::resetForTests();
        $saw = $dir . '/saw.json';
        $log = $dir . '/root/worker.log';
        file_put_contents(
            $dir . '/child.php',
            '<?php file_put_contents($argv[1] . ".tmp", json_encode([$argv[2], getenv("SPAWN_PROBE"), getmypid()]));'
            . ' rename($argv[1] . ".tmp", $argv[1]); echo "the child wrote its log\n";',
        );

        $result = NonInheritingSpawn::spawn(
            CommandLine::fromPrefix([PHP_BINARY])->with($dir . '/child.php', $saw, $name)->render(),
            $log,
            ['SPAWN_PROBE' => $name],
        );
        self::assertTrue($result->isSuccess(), 'Spawn failed: ' . $result->getMessage());
        $this->spawned[] = (int) $result->getValue();

        $deadline = microtime(true) + 60.0;
        while (microtime(true) < $deadline && !is_file($saw)) {
            usleep(100_000);
        }
        self::assertFileExists($saw, 'The child never started. Its log: ' . (string) @file_get_contents($log));
        $seen = json_decode((string) file_get_contents($saw), true);
        self::assertIsArray($seen);
        self::assertSame([$name, $name], [$seen[0], $seen[1]], 'The child reads its argument and its environment as they were given.');
        // The log is closed when the child ends, a moment after it wrote what it saw.
        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline && !str_contains((string) @file_get_contents($log), 'the child wrote its log')) {
            usleep(50_000);
        }
        self::assertStringContainsString('the child wrote its log', (string) @file_get_contents($log));
        self::assertSame([], glob($dir . '/root/runtime/*.ps1') ?: [], 'The spawn script is deleted once PowerShell ends.');
    }

    /**
     * Two children that write the same log both run when the second starts while the first
     * still runs, and the output of each reaches that log.
     *
     * Several launchers name one log for every child they start, and Setup starts the webhook
     * job of each app in a run at the same moment. A `cmd.exe` that opens a log refuses every
     * other writer for as long as it holds it, so when the `cmd.exe` of the first child held
     * the shared log for that child's whole run, the `cmd.exe` of the second could not open
     * it and never started its child, while the spawn still reported success.
     */
    public function testTwoChildrenThatShareALogBothRun(): void
    {
        $log = $this->tempDir . '/shared.log';
        $child = $this->tempDir . '/sharing-child.php';
        // Each child marks that it ran, writes a line to its output, and keeps running long
        // enough that the second child starts while the first still runs.
        file_put_contents(
            $child,
            '<?php file_put_contents($argv[1] . ".tmp", "ran"); rename($argv[1] . ".tmp", $argv[1]);'
            . ' echo "child " . $argv[2] . " wrote its log\n"; sleep(4);',
        );

        $markers = [];
        foreach (['first', 'second'] as $name) {
            $markers[$name] = $this->tempDir . '/' . $name . '.ran';
            $result = NonInheritingSpawn::spawn(
                CommandLine::fromPrefix([PHP_BINARY])->with($child, $markers[$name], $name)->render(),
                $log,
            );
            self::assertTrue($result->isSuccess(), 'Spawn failed: ' . $result->getMessage());
            $this->spawned[] = (int) $result->getValue();
        }

        $deadline = microtime(true) + 60.0;
        while (microtime(true) < $deadline && !(is_file($markers['first']) && is_file($markers['second']))) {
            usleep(100_000);
        }
        self::assertFileExists($markers['first'], 'The first child never started. Its log: ' . (string) @file_get_contents($log));
        self::assertFileExists($markers['second'], 'The second child never started, because the first one\'s cmd.exe holds the log they share.');

        // Each child's output reaches the shared log once that child has ended.
        $deadline = microtime(true) + 30.0;
        while (microtime(true) < $deadline && substr_count((string) @file_get_contents($log), 'wrote its log') < 2) {
            usleep(100_000);
        }
        $written = (string) @file_get_contents($log);
        self::assertStringContainsString('child first wrote its log', $written);
        self::assertStringContainsString('child second wrote its log', $written);
    }

    /** @return iterable<string, array{string}> */
    public static function folderNames(): iterable
    {
        yield 'spaces' => ['with two  spaces'];
        yield 'an apostrophe' => ["it's here"];
        // PowerShell reads the typographic single quotes as quote marks too.
        yield 'a typographic apostrophe' => ['Pat’s films'];
        yield 'typographic single quotes' => ['the ‘best’ a‚b‛c'];
        yield 'accented letters' => ['Café Señor'];
        yield 'Japanese' => ['映画 データ'];
        yield 'Cyrillic' => ['Фильмы'];
        yield 'an emoji' => ['films 🎬'];
        yield 'an ampersand and brackets' => ['Tom & Jerry (1940) [x]'];
        yield 'a percent sign and a variable' => ['100% %TEMP% %OS%'];
        yield 'a caret and exclamation marks' => ['a^b !TEMP! c^'];
        yield 'what a shell reads as more commands' => ['a && b ; c = d, $(e) `f` @g #h'];
    }

    public function testACommandWithNoArgumentsActuallySpawns(): void
    {
        // php.exe with no arguments idles reading stdin, so it lives long enough to observe.
        $result = NonInheritingSpawn::spawn('"' . PHP_BINARY . '"', 'NUL');

        self::assertTrue(
            $result->isSuccess(),
            'An argument-less command failed under the hop (it works on the direct path): '
            . $result->getMessage(),
        );
        $pid = (int) $result->getValue();
        $this->spawned[] = $pid;
        self::assertGreaterThan(0, $pid);
    }
}
