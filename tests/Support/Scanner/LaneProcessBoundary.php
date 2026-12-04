<?php

declare(strict_types=1);

namespace Tests\Support\Scanner {
    /** Supplies lane process outcomes and a clock without starting a child. */
    final class LaneProcessBoundary
    {
        public static bool $running = false;
        public static bool $honorsTerminate = true;
        public static bool $openFails = false;
        public static int $exitCode = 0;
        public static string $stderr = '';
        public static string $closingProgress = '';
        public static string $progressFile = '';
        public static float $now = 10000.0;
        public static float $pollSeconds = 0.1;
        public static string $platform = 'Windows';
        /** @var list<list<string>> */
        public static array $commands = [];
        public static int $terminations = 0;
        public static int $closes = 0;

        /**
         * Opens a stream used as a simulated process handle or stderr pipe.
         * @return resource
         */
        public static function stream(): mixed
        {
            $stream = fopen('php://temp', 'w+');
            if ($stream === false) {
                \PHPUnit\Framework\Assert::fail('Cannot open the lane fixture stream.');
            }
            return $stream;
        }

        /**
         * Records a command and hands back a stream as its process. `taskkill` ends the child.
         * @param list<string>|string $command
         * @param array<mixed> $descriptors A lane's stderr is written to the file its descriptor names, as a process writes it.
         * @param-out array<int, resource> $pipes
         * @return resource|false
         */
        public static function open(array|string $command, mixed &$pipes, array $descriptors = []): mixed
        {
            $command = is_array($command) ? $command : [$command];
            self::$commands[] = $command;
            $pipes = [];
            if (self::$openFails) {
                return false;
            }
            $pipes = [1 => self::stream(), 2 => self::stream()];
            fwrite($pipes[2], self::$stderr);
            rewind($pipes[2]);
            $stderr = $descriptors[2] ?? null;
            if (is_array($stderr) && ($stderr[0] ?? null) === 'file' && is_string($stderr[1] ?? null)) {
                file_put_contents($stderr[1], self::$stderr);
            }
            if ($command[0] === 'taskkill') {
                self::$running = false;
            } else {
                fclose($pipes[1]);
                unset($pipes[1]);
            }
            return self::stream();
        }

        /**
         * Closes a simulated process, appending any closing progress first.
         * @param resource $process
         */
        public static function close(mixed $process): int
        {
            self::$closes++;
            if (self::$closingProgress !== '') {
                file_put_contents(self::$progressFile, self::$closingProgress, FILE_APPEND);
                self::$closingProgress = '';
            }
            fclose($process);
            return self::$exitCode;
        }
    }
}

namespace App\Core\Platform {
    use Tests\Support\Scanner\LaneProcessBoundary;

    define(__NAMESPACE__ . '\\PHP_OS_FAMILY', LaneProcessBoundary::$platform);
}

namespace App\Library\Scanner\Parallel {
    use Tests\Support\Scanner\LaneProcessBoundary;

    /**
     * Records commands and substitutes streams for lane processes.
     *
     * The signature is PHP's own, types included. PHPStan checks every call in this namespace
     * against this declaration once the file is analyzed, so a narrower one fails real calls.
     *
     * @param list<string>|string $command
     * @param array<mixed> $descriptor_spec
     * @param-out array<int, resource> $pipes
     * @param array<string, mixed>|null $env_vars
     * @param array<string, mixed>|null $options
     * @return resource|false
     */
    function proc_open(array|string $command, array $descriptor_spec, mixed &$pipes, ?string $cwd = null, ?array $env_vars = null, ?array $options = null): mixed
    {
        return LaneProcessBoundary::open($command, $pipes, $descriptor_spec);
    }

    /**
     * Returns the simulated child's status.
     * @param resource $process
     * @return array{command: string, pid: int, running: bool, signaled: bool, stopped: bool, exitcode: int, termsig: int, stopsig: int}
     */
    function proc_get_status(mixed $process): array
    {
        return ['command' => 'lane fixture', 'pid' => 12345, 'running' => LaneProcessBoundary::$running,
            'signaled' => false, 'stopped' => false, 'exitcode' => LaneProcessBoundary::$exitCode,
            'termsig' => 0, 'stopsig' => 0];
    }

    /** @param resource $process */
    function proc_terminate(mixed $process, int $signal = 15): bool
    {
        LaneProcessBoundary::$terminations++;
        if (LaneProcessBoundary::$honorsTerminate) {
            LaneProcessBoundary::$running = false;
        }
        return true;
    }

    /** @param resource $process */
    function proc_close(mixed $process): int
    {
        return LaneProcessBoundary::close($process);
    }

    /** Advances the fixture clock without waiting. */
    function usleep(int $microseconds): void
    {
        LaneProcessBoundary::$now += LaneProcessBoundary::$pollSeconds;
    }

    /** @return ($asFloat is true ? float : string) */
    function microtime(bool $asFloat = false): string|float
    {
        return $asFloat ? LaneProcessBoundary::$now : '0.0 ' . (string) LaneProcessBoundary::$now;
    }
}

namespace App\Core\Process {
    /**
     * Sends the tree kill's `taskkill` fallback to the lane fakes, so the fixture pid reaches
     * no real process.
     *
     * The signature is PHP's own, types included. Every caller of `proc_open()` in
     * `App\Core\Process`, such as DetachedProcess, is checked against this declaration once
     * the file is analyzed, so a narrower one fails their real calls.
     *
     * @param list<string>|string $command
     * @param array<mixed> $descriptor_spec
     * @param-out array<int, resource> $pipes
     * @param array<string, mixed>|null $env_vars
     * @param array<string, mixed>|null $options
     * @return resource|false
     */
    function proc_open(array|string $command, array $descriptor_spec, mixed &$pipes, ?string $cwd = null, ?array $env_vars = null, ?array $options = null): mixed
    {
        return \Tests\Support\Scanner\LaneProcessBoundary::open($command, $pipes);
    }

    /** @param resource $process */
    function proc_close(mixed $process): int
    {
        return \Tests\Support\Scanner\LaneProcessBoundary::close($process);
    }
}
