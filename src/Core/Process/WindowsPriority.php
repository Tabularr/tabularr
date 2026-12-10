<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * Gives a running process on Windows the below normal priority class, which is how
 * {@see CommandRunner} starts a {@see ProcessPriority::Low} command there, because `proc_open()`
 * takes no priority. A process already below normal, such as the child of an app started at
 * idle priority, keeps its class, because this only ever lowers.
 *
 * It calls `SetPriorityClass` through kernel32 over FFI, which takes a few microseconds, and asks
 * PowerShell instead when FFI cannot, such as under PHP's built-in web server, whose
 * `ffi.enable=preload` refuses it. The command runs at normal priority for the moment before the
 * call, and a process this call cannot lower keeps running at normal priority, because a command
 * that runs is better than none.
 *
 * Every FFI call is `@`-suppressed and wrapped in a catch, for the reason
 * {@see \App\Core\Diagnostics\FilesystemTypeReader} gives.
 */
class WindowsPriority
{
    /** `PROCESS_SET_INFORMATION`, the right `SetPriorityClass` asks for. */
    private const int PROCESS_SET_INFORMATION = 0x0200;

    /** `PROCESS_QUERY_LIMITED_INFORMATION`, the right `GetPriorityClass` asks for. */
    private const int PROCESS_QUERY_LIMITED_INFORMATION = 0x1000;

    /** The classes above below normal: normal, above normal, high, and realtime. */
    private const array ABOVE_BELOW_NORMAL = [0x20, 0x8000, 0x80, 0x100];

    /** `BELOW_NORMAL_PRIORITY_CLASS`. */
    private const int BELOW_NORMAL_PRIORITY_CLASS = 0x4000;

    /** The kernel32 binding, made once per process, or false once it could not be made. */
    private static \FFI|false|null $kernel32 = null;

    /** Lowers the process to below normal unless it runs lower already, and answers whether it runs at below normal or lower. */
    public function lower(int $pid): bool
    {
        return $this->lowerThroughKernel32($pid) ?? $this->lowerThroughPowerShell($pid);
    }

    /**
     * The PowerShell command that lowers the process, for a machine whose FFI cannot.
     *
     * @return non-empty-list<string>
     */
    public static function powerShellArgv(int $pid): array
    {
        return ['powershell.exe', '-NoProfile', '-NonInteractive', '-Command',
            '$p = Get-Process -Id ' . $pid . "; if (@('Normal', 'AboveNormal', 'High', 'RealTime') -contains [string] \$p.PriorityClass) { \$p.PriorityClass = 'BelowNormal' }"];
    }

    /** Whether kernel32 lowered the process, or null when FFI cannot reach kernel32. */
    private function lowerThroughKernel32(int $pid): ?bool
    {
        $kernel32 = self::kernel32();
        if ($kernel32 === null) {
            return null;
        }
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
        $process = @$kernel32->OpenProcess(self::PROCESS_SET_INFORMATION | self::PROCESS_QUERY_LIMITED_INFORMATION, 0, $pid);
        if (!$process instanceof \FFI\CData || \FFI::isNull($process)) {
            return false;
        }
        try {
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
            if (!in_array(@$kernel32->GetPriorityClass($process), self::ABOVE_BELOW_NORMAL, true)) {
                return true;
            }

            // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
            return @$kernel32->SetPriorityClass($process, self::BELOW_NORMAL_PRIORITY_CLASS) !== 0;
        } finally {
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
            @$kernel32->CloseHandle($process);
        }
    }

    private function lowerThroughPowerShell(int $pid): bool
    {
        $process = @proc_open(self::powerShellArgv($pid), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            return false;
        }
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }

        return proc_close($process) === 0;
    }

    private static function kernel32(): ?\FFI
    {
        if (self::$kernel32 === null) {
            self::$kernel32 = false;
            if (extension_loaded('ffi') && class_exists(\FFI::class)) {
                try {
                    self::$kernel32 = @\FFI::cdef(
                        'typedef void *HANDLE;
                         HANDLE OpenProcess(uint32_t dwDesiredAccess, int32_t bInheritHandle, uint32_t dwProcessId);
                         uint32_t GetPriorityClass(HANDLE hProcess);
                         int32_t SetPriorityClass(HANDLE hProcess, uint32_t dwPriorityClass);
                         int32_t CloseHandle(HANDLE hObject);',
                        'kernel32.dll',
                    );
                    // @phpstan-ignore catch.swallowedException
                } catch (\Throwable) {
                    // A process whose FFI cannot reach kernel32 asks PowerShell.
                    self::$kernel32 = false;
                }
            }
        }

        return self::$kernel32 === false ? null : self::$kernel32;
    }
}
