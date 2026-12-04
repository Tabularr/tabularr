<?php

declare(strict_types=1);

namespace Tests\Support\Files {
    /** Supplies process probe answers inside an isolated test process. */
    final class ProcessProbeBoundary
    {
        public static string $platform = 'Linux';
        public static bool $posixAvailable = true;
        public static bool $signalSucceeds = false;
        public static int $error = 3;
        public static string|false $stat = false;
        public static string|false|null $output = '';
        public static bool $ffiAvailable = true;
    }
}

namespace App\Core\Utils {
    use Tests\Support\Files\ProcessProbeBoundary;

    /** Supplies POSIX availability without changing the native extension list. */
    function function_exists(string $function): bool
    {
        return in_array($function, ['posix_kill', 'posix_get_last_error'], true)
            ? ProcessProbeBoundary::$posixAvailable : \function_exists($function);
    }

    /** Supplies the signal result without signaling a real process. */
    function posix_kill(int $pid, int $signal): bool
    {
        return ProcessProbeBoundary::$signalSucceeds;
    }

    /** Supplies the errno from the simulated signal refusal. */
    function posix_get_last_error(): int
    {
        return ProcessProbeBoundary::$error;
    }

    /** Supplies the Linux process status without reading another process. */
    function file_get_contents(string $filename): string|false
    {
        return str_starts_with($filename, '/proc/') ? ProcessProbeBoundary::$stat : \file_get_contents($filename);
    }

    /** Supplies fallback output without launching platform commands. */
    function shell_exec(string $command): string|false|null
    {
        return ProcessProbeBoundary::$output;
    }

    /** Makes a missing FFI extension reachable without changing PHP configuration. */
    function extension_loaded(string $extension): bool
    {
        return $extension === 'ffi' ? ProcessProbeBoundary::$ffiAvailable : \extension_loaded($extension);
    }
}
