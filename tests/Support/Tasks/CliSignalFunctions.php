<?php

declare(strict_types=1);

namespace Tests\Support\Tasks {
    /** Process functions record signal hooks and terminal writes inside an isolated test process. */
    final class CliSignalFunctions
    {
        public static bool $async = false;
        /** @var list<array{int, callable|int}> */
        public static array $handlers = [];
        /** @var list<array{bool, int}> */
        public static array $writes = [];
        /** When true, the stand-in `fwrite()` fails the way a closed terminal does. */
        public static bool $writeFails = false;
        /** The asynchronous signal mode a task worker's handler asked for. */
        public static bool $executionAsync = false;
        /** @var list<array{int, callable|int}> Each handler a task worker installed. */
        public static array $executionHandlers = [];
        /**
         * Whether the process takes a Ctrl+C and a Ctrl+Break of its console, as PHP's command line
         * on Windows does. Off, a test on Windows reads the signal handlers as on Linux.
         */
        public static bool $windowsConsole = false;
        /** @var list<callable|null> Each console handler set, and null for each one taken away. */
        public static array $consoleHandlers = [];
    }
}

namespace App\Core\Process {
    use Tests\Support\Tasks\CliSignalFunctions;

    /** Says whether PHP's console handler is there, which a test chooses. */
    function function_exists(string $function): bool
    {
        return $function === 'sapi_windows_set_ctrl_handler' ? CliSignalFunctions::$windowsConsole : \function_exists($function);
    }

    /** Records each console handler without changing the console's own handling. */
    function sapi_windows_set_ctrl_handler(?callable $handler, bool $add = true): bool
    {
        CliSignalFunctions::$consoleHandlers[] = $add ? $handler : null;
        return true;
    }
}

namespace App\Tasks\Cli {
    use Tests\Support\Tasks\CliSignalFunctions;

    /** Makes the signal API available to the bridge in an isolated test process. */
    function function_exists(string $function): bool
    {
        return in_array($function, ['pcntl_signal', 'pcntl_async_signals'], true) || \function_exists($function);
    }

    /** Records the asynchronous signal mode requested by the bridge. */
    function pcntl_async_signals(bool $enabled): bool
    {
        CliSignalFunctions::$async = $enabled;
        return true;
    }

    /** Records each handler without changing the operating system's signal state. */
    function pcntl_signal(int $signal, callable|int $handler): bool
    {
        CliSignalFunctions::$handlers[] = [$signal, $handler];
        return true;
    }

    /** Records terminal writes without sending captured test output to the console.
     * @param resource $stream
     * @return int|false The native return type, so PHPStan reads the production call unchanged.
     */
    function fwrite($stream, string $data): int|false
    {
        if (CliSignalFunctions::$writeFails) {
            return false;
        }
        if ($data !== '') {
            CliSignalFunctions::$writes[] = [$stream === STDOUT, strlen($data)];
        }
        return strlen($data);
    }
}

namespace App\Tasks\Execution {
    use Tests\Support\Tasks\CliSignalFunctions;

    /** Makes the stop signal and its handler available where pcntl and posix are missing, as on Windows. */
    function function_exists(string $function): bool
    {
        return in_array($function, ['posix_kill', 'pcntl_signal', 'pcntl_async_signals'], true) || \function_exists($function);
    }

    /** Records the asynchronous signal mode a task worker's handler asks for. */
    function pcntl_async_signals(bool $enabled): bool
    {
        CliSignalFunctions::$executionAsync = $enabled;
        return true;
    }

    /** Records each handler a task worker installs without changing the operating system's signal state. */
    function pcntl_signal(int $signal, callable|int $handler, bool $restartSyscalls = true): bool
    {
        CliSignalFunctions::$executionHandlers[] = [$signal, $handler];
        return true;
    }
}

namespace {
    if (!defined('SIGUSR1')) {
        define('SIGUSR1', 10);
    }
    if (!defined('SIGINT')) {
        define('SIGINT', 2);
    }
    if (!defined('SIGTERM')) {
        define('SIGTERM', 15);
    }
    if (!defined('SIG_DFL')) {
        define('SIG_DFL', 0);
    }
}
