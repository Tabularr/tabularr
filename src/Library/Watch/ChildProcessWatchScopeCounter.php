<?php

declare(strict_types=1);

namespace App\Library\Watch;

use App\Config\SettingsRegistry;
use App\Core\Process\CommandLine;

/**
 * Counts the watch scope from a `find` child, so a share that stops answering mid-walk holds
 * the child rather than the background runner.
 *
 * The child prints each directory NUL-terminated, which counts a name holding a newline once.
 * The count stops at the cap, after {@see SettingsRegistry::WATCH_SCOPE_COUNT_BUDGET_SECONDS},
 * or once the child has printed nothing for
 * {@see SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS}, and a stopped count is a lower bound.
 * The child is then ended with SIGKILL and reaped only if it has exited within REAP_SECONDS.
 */
final class ChildProcessWatchScopeCounter implements WatchScopeCounter
{
    private const float REAP_SECONDS = 0.2;

    /**
     * @param string $find The `find` binary.
     * @param float $patienceSeconds How long the child may print nothing before the count stops.
     * @param float $budgetSeconds The longest the count may take.
     */
    public function __construct(
        private readonly string $find = 'find',
        private readonly float $patienceSeconds = SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS,
        private readonly float $budgetSeconds = SettingsRegistry::WATCH_SCOPE_COUNT_BUDGET_SECONDS,
    ) {}

    #[\Override]
    public function count(array $paths, int $cap): WatchScopeCount
    {
        if ($paths === []) {
            return new WatchScopeCount(0, true);
        }

        // `-H` follows a path that is a link, a linked folder's root, and no link below it.
        $command = CommandLine::create($this->find)->with('-H')->withAll($paths)->with('-type', 'd', '-print0');
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ];
        $pipes = [];
        $process = @proc_open($command->argv(), $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            return new WatchScopeCount(0, false);
        }
        $output = $pipes[1];
        stream_set_blocking($output, false);

        $count = 0;
        $startedAt = hrtime(true);
        $lastOutputAt = $startedAt;
        while (true) {
            $now = hrtime(true);
            $wait = min(
                $this->patienceSeconds - ($now - $lastOutputAt) / 1e9,
                $this->budgetSeconds - ($now - $startedAt) / 1e9,
            );
            if ($wait <= 0) {
                break;
            }

            $read = [$output];
            $write = null;
            $except = null;
            $seconds = (int) $wait;
            $ready = @stream_select($read, $write, $except, $seconds, (int) (($wait - $seconds) * 1e6));
            if ($ready === false || $ready === 0) {
                continue;
            }

            $chunk = fread($output, 65536);
            if ($chunk === false || ($chunk === '' && feof($output))) {
                fclose($output);
                // A `find` that could not read a folder, or that never started, exits non-zero,
                // and what it printed is then a lower bound.
                $exitCode = proc_close($process);

                return new WatchScopeCount(min($count, $cap), $exitCode === 0 && $count < $cap);
            }
            $lastOutputAt = hrtime(true);
            $count += substr_count($chunk, "\0");
            if ($count >= $cap) {
                break;
            }
        }

        $this->stop($process, $output);

        return new WatchScopeCount(min($count, $cap), false);
    }

    /**
     * Ends a child that has not finished, and reaps it only if it exits at once.
     *
     * @param resource $process
     * @param resource $output
     */
    private function stop($process, $output): void
    {
        proc_terminate($process, 9);
        fclose($output);
        $deadline = hrtime(true) + (int) (self::REAP_SECONDS * 1e9);
        while (hrtime(true) < $deadline) {
            if (proc_get_status($process)['running'] === false) {
                proc_close($process);

                return;
            }
            usleep(10_000);
        }
    }
}
