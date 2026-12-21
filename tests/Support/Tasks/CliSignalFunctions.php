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
    /** Makes the stop signal available where pcntl and posix are missing, as on Windows. */
    function function_exists(string $function): bool
    {
        return $function === 'posix_kill' || \function_exists($function);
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
