<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * Gives a running process on Windows the below normal priority class, which is how
 * {@see CommandRunner} starts a {@see ProcessPriority::Low} command there, because `proc_open()`
 * takes no priority and starts every process at normal, whatever the class of the process that
 * starts it. A command never runs above the process that starts it: when that process runs at
 * idle, as an app started at idle priority does, the command gets idle too. A process already at
 * the class it would get, or lower, keeps its class, because this only ever lowers.
 *
 * It calls `SetPriorityClass` through kernel32 over FFI, which the php.ini of the Windows build
 * turns on, and asks PowerShell instead when FFI cannot, such as under PHP's built-in web server
 * without that php.ini, whose `ffi.enable=preload` refuses it. The command runs at normal
 * priority from its start until the call, which took about a millisecond over FFI on a
 * development machine and is the start of PowerShell on the fallback, and a process this call
 * cannot lower keeps running at normal priority, because a command that runs is better than none.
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

    /** `IDLE_PRIORITY_CLASS`. */
    private const int IDLE_PRIORITY_CLASS = 0x40;

    /** The kernel32 binding, made once per process, or false once it could not be made. */
    private static \FFI|false|null $kernel32 = null;

    /**
     * Lowers the process to below normal, or to idle while this process runs at idle, unless it
     * runs that low already, and answers whether it runs at that class or lower.
     */
    public function lower(int $pid): bool
    {
        return $this->lowerThroughKernel32($pid) ?? $this->lowerThroughPowerShell($pid);
    }

    /**
     * The class to give a command that runs at `$class`, started by a process that runs at
     * `$own`, or null to leave it as it is: idle under an idle process and below normal under any
     * other, never above the class it has, so an idle command, one at the class it would get, and
     * one at a class this does not know stay as they are.
     */
    public static function classFor(int $own, int $class): ?int
    {
        $target = $own === self::IDLE_PRIORITY_CLASS ? self::IDLE_PRIORITY_CLASS : self::BELOW_NORMAL_PRIORITY_CLASS;

        return $class === $target || !in_array($class, [...self::ABOVE_BELOW_NORMAL, self::BELOW_NORMAL_PRIORITY_CLASS], true) ? null : $target;
    }

    /**
     * The PowerShell command that lowers the process, for a machine whose FFI cannot: to idle
     * while the process that starts it runs at idle, and to below normal otherwise, leaving an idle
     * process as it is.
     *
     * @return non-empty-list<string>
     */
    public static function powerShellArgv(int $pid, int $parentPid): array
    {
        return ['powershell.exe', '-NoProfile', '-NonInteractive', '-Command',
            '$p = Get-Process -Id ' . $pid . '; $to = if ([string] (Get-Process -Id ' . $parentPid . ").PriorityClass -eq 'Idle') { 'Idle' } else { 'BelowNormal' }; "
            . "if (([string] \$p.PriorityClass -ne 'Idle') -and ([string] \$p.PriorityClass -ne \$to)) { \$p.PriorityClass = \$to }"];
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
            $self = @$kernel32->GetCurrentProcess();
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
            $own = @$kernel32->GetPriorityClass($self);
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
            $class = @$kernel32->GetPriorityClass($process);
            $target = is_int($own) && is_int($class) ? self::classFor($own, $class) : null;

            // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
            return $target === null || @$kernel32->SetPriorityClass($process, $target) !== 0;
        } finally {
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
            @$kernel32->CloseHandle($process);
        }
    }

    private function lowerThroughPowerShell(int $pid): bool
    {
        $process = @proc_open(self::powerShellArgv($pid, (int) getmypid()), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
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
                         HANDLE GetCurrentProcess(void);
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
