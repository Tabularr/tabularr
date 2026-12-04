<?php

declare(strict_types=1);

namespace Tests\Integration\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `tools/dev-server-watch.ps1` ends the dev server's FrankenPHP, with the processes it started,
 * once the dev server or the program that started it ends.
 *
 * A preview stopped by ending its own process left the dev server and its FrankenPHP running with
 * the old code, and the next preview answered from that old worker until both were ended by hand.
 * Stand-ins take every part here: a sleeping PHP for the dev server and its parent, and a PHP that
 * starts a child of its own, as FrankenPHP starts the background runner, for the server.
 */
final class DevServerWatchTest extends TestCase
{
    /** @var list<resource> */
    private array $processes = [];

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The watcher runs on Windows, where tools/dev-server.php runs.');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $pid = proc_get_status($process)['pid'];
            exec('taskkill /T /F /PID ' . $pid . ' 2>NUL');
            proc_close($process);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function endings(): iterable
    {
        yield 'the program that started the dev server ends' => ['parent'];
        yield 'the dev server itself ends' => ['dev server'];
    }

    #[DataProvider('endings')]
    public function testTheServerAndItsChildrenEndWhenTheDevServerOrItsParentEnds(string $ending): void
    {
        $parent = $this->start('sleep(120);');
        $devServer = $this->start('sleep(120);');
        [$server, $runner] = $this->startServerWithAChild();
        $watcher = $this->watch($devServer, $server, $parent);

        exec('taskkill /F /PID ' . ($ending === 'parent' ? $parent : $devServer) . ' 2>NUL');

        self::assertTrue($this->endsWithin(15, $server), 'The server outlived the ' . $ending . '.');
        self::assertTrue($this->endsWithin(5, $runner), "The server's child outlived the " . $ending . '.');
        self::assertTrue($this->endsWithin(5, $watcher), 'The watcher did not end after it ended the server.');
        self::assertTrue($this->isRunning($ending === 'parent' ? $devServer : $parent), 'The watcher ended a process it only watches.');
    }

    public function testAServerThatEndsByItselfLeavesTheOthersAlone(): void
    {
        $parent = $this->start('sleep(120);');
        $devServer = $this->start('sleep(120);');
        $server = $this->start('sleep(3);');
        $watcher = $this->watch($devServer, $server, $parent);

        self::assertTrue($this->endsWithin(15, $server));
        self::assertTrue($this->endsWithin(5, $watcher), 'The watcher outlived the server it watches.');
        self::assertTrue($this->isRunning($devServer));
        self::assertTrue($this->isRunning($parent));
    }

    /**
     * A dev server started by a launcher that exits at once, such as a script that ends with
     * Start-Process, has a parent that is gone before the watch begins, so the watch keeps to the
     * dev server alone and ends the server only once the dev server ends.
     */
    public function testAParentGoneBeforeTheWatchBeginsLeavesTheDevServerWatchedAlone(): void
    {
        $parent = $this->start('sleep(120);');
        exec('taskkill /F /PID ' . $parent . ' 2>NUL');
        self::assertTrue($this->endsWithin(5, $parent));
        $devServer = $this->start('sleep(120);');
        $server = $this->start('sleep(120);');
        $watcher = $this->watch($devServer, $server, $parent);

        usleep(2_000_000);
        self::assertTrue($this->isRunning($server), 'The watcher ended the server because a launcher that had already exited counted as ended.');

        exec('taskkill /F /PID ' . $devServer . ' 2>NUL');
        self::assertTrue($this->endsWithin(15, $server), 'The server outlived the dev server.');
        self::assertTrue($this->endsWithin(5, $watcher));
    }

    /** A PHP running $code, by its process ID. */
    private function start(string $code): int
    {
        $process = proc_open([PHP_BINARY, '-n', '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $this->processes[] = $process;

        return proc_get_status($process)['pid'];
    }

    /** @return array{int, int} a stand-in server and the ID of the child it started */
    private function startServerWithAChild(): array
    {
        $code = '$child = proc_open([PHP_BINARY, "-n", "-r", "sleep(120);"], [0 => ["pipe", "r"], 1 => ["pipe", "w"], 2 => ["pipe", "w"]], $pipes);'
            . ' echo proc_get_status($child)["pid"], "\n"; fflush(STDOUT); sleep(120);';
        $process = proc_open([PHP_BINARY, '-n', '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $this->processes[] = $process;
        $child = (int) trim((string) fgets($pipes[1]));
        self::assertGreaterThan(0, $child);

        return [proc_get_status($process)['pid'], $child];
    }

    private function watch(int $devServer, int $server, int $parent): int
    {
        $script = dirname(__DIR__, 3) . '/tools/dev-server-watch.ps1';
        $process = proc_open(
            ['powershell', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $script, '-DevServer', (string) $devServer, '-Server', (string) $server, '-Parent', (string) $parent],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $this->processes[] = $process;
        // PowerShell takes a moment to start, and the watch begins once it holds every process.
        usleep(3_000_000);

        return proc_get_status($process)['pid'];
    }

    private function endsWithin(int $seconds, int $pid): bool
    {
        $until = microtime(true) + $seconds;
        while (microtime(true) < $until) {
            if (!$this->isRunning($pid)) {
                return true;
            }
            usleep(250_000);
        }

        return false;
    }

    private function isRunning(int $pid): bool
    {
        exec('tasklist /FI "PID eq ' . $pid . '" /NH /FO CSV 2>NUL', $lines);

        return array_any($lines, static fn(string $line): bool => str_contains($line, '"' . $pid . '"'));
    }
}
