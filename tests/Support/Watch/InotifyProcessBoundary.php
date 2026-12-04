<?php

declare(strict_types=1);

namespace Tests\Support\Watch {
    /** Supplies process handles and output for isolated watcher tests. */
    final class InotifyProcessBoundary
    {
        /** @var list<list<string>> */
        public static array $commands = [];
        /** @var array<int, array<int, string>> */
        public static array $descriptors = [];
        /** @var list<bool> */
        public static array $blocking = [];
        /** @var list<array{int, int}> */
        public static array $timeouts = [];
        public static ?int $ready = null;
        public static string $events = '';
        public static string $errors = '';
        public static int $stops = 0;
        /** When true, the stand-in `proc_open()` fails the way a missing inotifywait does. */
        public static bool $openFails = false;
        /** When true, the stand-in `stream_select()` fails the way an interrupted select does. */
        public static bool $selectFails = false;
        /** When false, the stand-in `proc_get_status()` reports the child as exited. */
        public static bool $running = true;
        /**
         * The process handles the stand-in `proc_terminate()` signaled. A signaled one reports
         * itself exited, as a real child does once the signal lands.
         *
         * @var array<int, true>
         */
        public static array $terminated = [];
        /** @var list<int> Every signal the stand-in `proc_terminate()` was asked to send. */
        public static array $signals = [];
        /** @var list<int> The signals the stand-in child outlives, as a child wedged in the kernel does. */
        public static array $ignoredSignals = [];

        /**
         * Opens a memory stream for one simulated process handle.
         * @return resource
         */
        public static function memoryStream(): mixed
        {
            $stream = fopen('php://temp', 'w+');
            if ($stream === false) {
                \PHPUnit\Framework\Assert::fail('The process fixture cannot open a memory stream.');
            }
            return $stream;
        }
    }
}

namespace App\Library\Watch {
    use Tests\Support\Watch\InotifyProcessBoundary;

    /** Opens memory streams instead of spawning inotifywait.
     * @param list<string> $command
     * @param array<int, array<int, string>> $descriptors
     * @param array<int, resource> $pipes
     * @param array<string, string>|null $env
     * @param array<string, bool>|null $options
     * @return resource|false The native return type, so PHPStan reads the production call unchanged.
     */
    function proc_open(array $command, array $descriptors, array &$pipes, ?string $cwd = null, ?array $env = null, ?array $options = null): mixed
    {
        InotifyProcessBoundary::$commands[] = $command;
        InotifyProcessBoundary::$descriptors = $descriptors;
        if (InotifyProcessBoundary::$openFails) {
            return false;
        }
        $pipes = [1 => InotifyProcessBoundary::memoryStream(), 2 => InotifyProcessBoundary::memoryStream()];
        fwrite($pipes[1], InotifyProcessBoundary::$events);
        fwrite($pipes[2], InotifyProcessBoundary::$errors);
        rewind($pipes[1]);
        rewind($pipes[2]);
        return InotifyProcessBoundary::memoryStream();
    }

    /** Makes both memory streams readable without waiting on an operating system pipe.
     * @param list<resource> $read
     * @param list<resource>|null $write
     * @param list<resource>|null $except
     * @return int|false The native return type. PHPStan analyzes `src/` with this file loaded,
     *                   so a narrower type here makes the production `=== false` check look dead.
     */
    function stream_select(array &$read, ?array &$write, ?array &$except, int $seconds, int $microseconds): int|false
    {
        InotifyProcessBoundary::$timeouts[] = [$seconds, $microseconds];
        return InotifyProcessBoundary::$selectFails ? false : (InotifyProcessBoundary::$ready ?? count($read));
    }

    /**
     * Records the blocking mode requested for a simulated pipe.
     * @param resource $stream
     */
    function stream_set_blocking(mixed $stream, bool $enable): bool
    {
        InotifyProcessBoundary::$blocking[] = $enable;
        return true;
    }

    /**
     * @param resource $process
     * @return array<string, mixed> The native return type, wider than what this stand-in fills.
     */
    function proc_get_status(mixed $process): array
    {
        return ['running' => InotifyProcessBoundary::$running && !isset(InotifyProcessBoundary::$terminated[(int) $process])];
    }

    /**
     * Counts a SIGTERM as one stop, and marks the handle exited.
     * @param resource $process
     */
    function proc_terminate(mixed $process, int $signal = 15): bool
    {
        InotifyProcessBoundary::$signals[] = $signal;
        if ($signal === 15) {
            InotifyProcessBoundary::$stops++;
        }
        if (!in_array($signal, InotifyProcessBoundary::$ignoredSignals, true)) {
            InotifyProcessBoundary::$terminated[(int) $process] = true;
        }
        return true;
    }

    /** @param resource $process */
    function proc_close(mixed $process): int
    {
        fclose($process);
        return 0;
    }
}
