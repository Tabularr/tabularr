<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\CountFormatter;

/**
 * Runs several commands side by side, no more than a given number at a time, each writing what it
 * prints into a file of its own, which the caller reads once every command has ended.
 *
 * Each command writes into files rather than pipes, so no command waits on a pipe this process has
 * not read yet, on Windows as on Linux. A command that cannot start ends the run: the ones running
 * are ended and the failure names the program. A time limit that passes ends the run in the same way,
 * and its failure names the limit, as {@see CommandRunner} does for one command.
 */
final class ConcurrentCommands
{
    /** How long the wait sleeps between two looks at the running commands. */
    private const int POLL_MICROSECONDS = 20000;

    private readonly HostPlatform $platform;

    /** A test states the platform, and every other caller reads the running one. */
    public function __construct(private readonly CommandDeadline $deadline, ?HostPlatform $platform = null)
    {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /**
     * Runs every command, at most `$atOnce` at a time, and answers each one's exit code in the order
     * given. `$onEnded` is told the place of each command as it ends.
     *
     * @param list<array{command: CommandLine, output: string}> $runs each command and the file it prints into
     * @param array<string, string> $environment what each command gets on top of this process's environment
     * @param null|\Closure(int): void $onEnded
     * @return Result<list<int>>
     */
    public function run(array $runs, int $atOnce, array $environment = [], ?\Closure $onEnded = null): Result
    {
        $atOnce = max(1, $atOnce);
        $codes = [];
        $running = [];
        $next = 0;
        $nullDevice = $this->platform->isWindows() ? 'NUL' : '/dev/null';
        $env = $environment === [] ? CommandRunner::inheritedEnvironment() : array_merge(CommandRunner::inheritedEnvironment() ?? getenv(), $environment);
        while ($next < count($runs) || $running !== []) {
            // Read before the look at the programs, as CommandRunner reads it, so programs that all
            // ended in the moment the limit passed keep how they ended.
            $secondsLeft = $this->deadline->secondsLeft();
            $limitPassed = $secondsLeft !== null && $secondsLeft <= 0.0;
            while (!$limitPassed && $next < count($runs) && count($running) < $atOnce) {
                $run = $runs[$next];
                $pipes = [];
                $process = @proc_open(
                    $run['command']->spawnArgv($this->platform->isWindows()),
                    [0 => ['file', $nullDevice, 'r'], 1 => ['file', $run['output'], 'w'], 2 => ['file', $nullDevice, 'w']],
                    $pipes,
                    null,
                    $env,
                    ['bypass_shell' => true],
                );
                if (!is_resource($process)) {
                    $this->endAll($running);

                    return Result::commandFailure($run['command']->program() . ' could not be started for '
                        . CountFormatter::withNoun(count($runs), 'command', 'commands') . ' side by side.')
                        ->withCategory(LogCategory::forClass(self::class));
                }
                $running[$next++] = $process;
            }
            foreach ($running as $index => $process) {
                $status = proc_get_status($process);
                if ($status['running']) {
                    continue;
                }
                $codes[$index] = $status['exitcode'];
                proc_close($process);
                unset($running[$index]);
                if ($onEnded !== null) {
                    $onEnded($index);
                }
            }
            if ($limitPassed && ($running !== [] || $next < count($runs))) {
                $this->endAll($running);

                return WorkStops::mark(
                    Result::commandFailure('The time limit passed before ' . CountFormatter::withNoun(count($runs), 'command', 'commands') . ' side by side had ended.')
                        ->withCategory(LogCategory::forClass(self::class)),
                    $this->deadline->nextStop(),
                );
            }
            if ($running !== []) {
                usleep(self::POLL_MICROSECONDS);
            }
        }
        ksort($codes);

        return Result::successWithArray(array_values($codes), 'Ran ' . CountFormatter::withNoun(count($runs), 'command', 'commands') . ', '
            . $atOnce . ' at a time.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Ends the commands that still run, each with the programs it started, because a program behind a
     * wrapper runs on when only the wrapper is ended.
     *
     * @param array<int, resource> $running
     */
    private function endAll(array $running): void
    {
        foreach ($running as $process) {
            if ($this->platform->isWindows()) {
                WindowsProcessTree::terminate((int) proc_get_status($process)['pid']);
            }
            AbandonedChildren::end($process);
        }
    }
}
