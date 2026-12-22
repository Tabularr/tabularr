<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Platform\HostPlatform;

/**
 * Ends a Windows process and every process it started. It is the one place the app does so.
 *
 * It answers what `taskkill /F /T` answers without starting a program. Starting `taskkill`
 * measured 0.2 s idle and 2 to 7 s beside two 16-process test suites on 2026-11-03, and every
 * deadline and stop paid that on top of its own limit. One Toolhelp32 snapshot is walked by
 * parent pid, and each member gets `TerminateProcess()` through kernel32 over FFI. A process
 * whose FFI cannot reach kernel32 starts `taskkill` instead.
 */
final class WindowsProcessTree
{
    /** `CreateToolhelp32Snapshot` flag for the process list. */
    private const int TH32CS_SNAPPROCESS = 0x2;

    /** `PROCESS_TERMINATE`, the right `TerminateProcess()` needs. */
    private const int PROCESS_TERMINATE = 0x0001;

    /** `PROCESS_QUERY_LIMITED_INFORMATION`, the least access `GetProcessTimes()` accepts. */
    private const int PROCESS_QUERY_LIMITED_INFORMATION = 0x1000;

    /** `SYNCHRONIZE`, the right a wait on a process handle needs. */
    private const int SYNCHRONIZE = 0x00100000;

    /** The error `OpenProcess()` sets when no process has the pid. */
    private const int ERROR_INVALID_PARAMETER = 87;

    /** The exit code each ended process reports, which is the one `taskkill /F` gives. */
    private const int EXIT_CODE = 1;

    /** How long one ended process is waited for, so the tree is gone when this returns. */
    private const int EXIT_WAIT_MILLISECONDS = 2000;

    /** The kernel32 binding, false when FFI cannot load it. */
    private static \FFI|false|null $kernel32 = null;

    /**
     * Ends the process and its descendants, and says whether the process itself is gone.
     *
     * It is false off Windows, where nothing here applies. Through `taskkill` it is whether
     * `taskkill` reported success, which it does not for a pid no process has.
     */
    public static function terminate(int $pid): bool
    {
        if ($pid < 1 || !HostPlatform::current()->isWindows()) {
            return false;
        }

        return self::terminateThroughKernel32($pid) ?? self::terminateThroughTaskkill($pid);
    }

    /**
     * The process `$pid` and every process it started, each with when it started, read now, or
     * null off Windows or without kernel32. {@see terminateListed()} ends what is left of them later.
     *
     * @return array<int, int|null>|null
     */
    public static function listed(int $pid): ?array
    {
        if ($pid < 1 || !HostPlatform::current()->isWindows()) {
            return null;
        }
        $kernel32 = self::kernel32();
        if ($kernel32 === null) {
            return null;
        }
        try {
            $members = self::members($kernel32, $pid);
            if ($members === null) {
                return null;
            }
            $listed = [];
            foreach ($members as $member) {
                $listed[$member] = self::startedAt($kernel32, $member);
            }

            return $listed;
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Ends each process {@see listed()} listed that still runs with the start it was listed with,
     * so a process id Windows gave another program since is left alone.
     *
     * @param array<int, int|null> $listed
     */
    public static function terminateListed(array $listed): void
    {
        $kernel32 = self::kernel32();
        if ($kernel32 === null) {
            return;
        }
        try {
            foreach ($listed as $pid => $started) {
                if ($started !== null && self::startedAt($kernel32, $pid) === $started) {
                    self::endOne($kernel32, $pid);
                }
            }
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A process that could not be ended is one the caller found gone or could not reach.
        }
    }

    /** Whether this process reaches kernel32, so {@see startedAtOf()} answers without a subprocess. */
    public static function readsStarts(): bool
    {
        return self::kernel32() !== null;
    }

    /**
     * When the process with pid `$pid` started, in FILETIME units, or null off Windows or when
     * it cannot be read. A pid Windows gave a later process reads that process's start.
     */
    public static function startedAtOf(int $pid): ?int
    {
        if ($pid < 1 || !HostPlatform::current()->isWindows()) {
            return null;
        }
        $kernel32 = self::kernel32();

        return $kernel32 === null ? null : self::startedAt($kernel32, $pid);
    }

    /**
     * The kernel32 answer, or null when this process has no kernel32 binding.
     *
     * A process listed under a parent that started after it is skipped, because that parent
     * pid was reused and the process is not a descendant.
     */
    private static function terminateThroughKernel32(int $pid): ?bool
    {
        $kernel32 = self::kernel32();
        if ($kernel32 === null) {
            return null;
        }

        try {
            $members = self::members($kernel32, $pid);
            if ($members === null) {
                return null;
            }

            $ended = true;
            foreach ($members as $member) {
                $gone = self::endOne($kernel32, $member);
                if ($member === $pid) {
                    $ended = $gone;
                }
            }

            return $ended;
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // Null sends the caller to `taskkill`, which is what a host without FFI gets anyway.
            return null;
        }
    }

    /**
     * The pid followed by its descendants, parents before children, or null without a snapshot.
     *
     * @return list<int>|null
     */
    private static function members(\FFI $kernel32, int $pid): ?array
    {
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
        $snapshot = @$kernel32->CreateToolhelp32Snapshot(self::TH32CS_SNAPPROCESS, 0);
        if (!$snapshot instanceof \FFI\CData || \FFI::isNull($snapshot)) {
            return null;
        }

        $children = [];
        $entry = @$kernel32->new('PROCESSENTRY32');
        // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
        $entry->dwSize = \FFI::sizeof($entry);
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
        $more = @$kernel32->Process32First($snapshot, \FFI::addr($entry));
        while ($more !== 0) {
            // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
            $parent = $entry->th32ParentProcessID;
            // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
            $child = $entry->th32ProcessID;
            if (is_int($parent) && is_int($child)) {
                $children[$parent][] = $child;
            }
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
            $more = @$kernel32->Process32Next($snapshot, \FFI::addr($entry));
        }
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
        @$kernel32->CloseHandle($snapshot);
        // A failed snapshot is INVALID_HANDLE_VALUE, which lists nothing, while a real one lists System.
        if ($children === []) {
            return null;
        }

        $members = [$pid];
        $started = [$pid => self::startedAt($kernel32, $pid)];
        for ($i = 0; $i < count($members); $i++) {
            $parent = $members[$i];
            foreach ($children[$parent] ?? [] as $child) {
                if ($child === $parent || isset($started[$child])) {
                    continue;
                }
                $childStarted = self::startedAt($kernel32, $child);
                if ($childStarted !== null && $started[$parent] !== null && $childStarted < $started[$parent]) {
                    continue;
                }
                $started[$child] = $childStarted;
                $members[] = $child;
            }
        }

        return $members;
    }

    /** When the process started, in FILETIME units, or null when it cannot be read. */
    private static function startedAt(\FFI $kernel32, int $pid): ?int
    {
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
        $handle = @$kernel32->OpenProcess(self::PROCESS_QUERY_LIMITED_INFORMATION, 0, $pid);
        if (!$handle instanceof \FFI\CData || \FFI::isNull($handle)) {
            return null;
        }

        $times = [@$kernel32->new('FILETIME'), @$kernel32->new('FILETIME'), @$kernel32->new('FILETIME'), @$kernel32->new('FILETIME')];
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
        $read = @$kernel32->GetProcessTimes($handle, ...array_map(static fn(\FFI\CData $time): \FFI\CData => \FFI::addr($time), $times));
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
        @$kernel32->CloseHandle($handle);

        // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
        $high = $times[0]->high;
        // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
        $low = $times[0]->low;

        return $read === 0 || !is_int($high) || !is_int($low) ? null : ($high << 32) | $low;
    }

    /** Starts `taskkill /F /T` and says whether it reported success. */
    private static function terminateThroughTaskkill(int $pid): bool
    {
        $sink = ['file', 'NUL', 'w'];
        $killer = @proc_open(
            CommandLine::create('taskkill')->with('/F', '/T', '/PID', (string) $pid)->argv(),
            [0 => ['file', 'NUL', 'r'], 1 => $sink, 2 => $sink],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );

        return is_resource($killer) && proc_close($killer) === 0;
    }

    /** Ends one process and waits for it, and says whether it is gone. */
    private static function endOne(\FFI $kernel32, int $pid): bool
    {
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
        $handle = @$kernel32->OpenProcess(self::PROCESS_TERMINATE | self::SYNCHRONIZE, 0, $pid);
        if (!$handle instanceof \FFI\CData || \FFI::isNull($handle)) {
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
            return @$kernel32->GetLastError() === self::ERROR_INVALID_PARAMETER;
        }

        // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
        @$kernel32->TerminateProcess($handle, self::EXIT_CODE);
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
        $waited = @$kernel32->WaitForSingleObject($handle, self::EXIT_WAIT_MILLISECONDS);
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
        @$kernel32->CloseHandle($handle);

        return $waited === 0;
    }

    /**
     * The kernel32 binding, created once per process, or null when FFI cannot load it.
     *
     * Some PHP builds lack the FFI extension, and `ffi.enable=preload` refuses it under the
     * built-in dev server. The answer is a property of the process, so it is kept.
     */
    private static function kernel32(): ?\FFI
    {
        if (self::$kernel32 !== null) {
            return self::$kernel32 === false ? null : self::$kernel32;
        }

        self::$kernel32 = false;
        if (!HostPlatform::current()->isWindows() || !extension_loaded('ffi') || !class_exists(\FFI::class)) {
            return null;
        }

        try {
            self::$kernel32 = @\FFI::cdef(
                'typedef void *HANDLE;
                 typedef struct {
                     unsigned long dwSize;
                     unsigned long cntUsage;
                     unsigned long th32ProcessID;
                     uintptr_t th32DefaultHeapID;
                     unsigned long th32ModuleID;
                     unsigned long cntThreads;
                     unsigned long th32ParentProcessID;
                     long pcPriClassBase;
                     unsigned long dwFlags;
                     char szExeFile[260];
                 } PROCESSENTRY32;
                 typedef struct { unsigned long low; unsigned long high; } FILETIME;
                 HANDLE CreateToolhelp32Snapshot(unsigned long dwFlags, unsigned long th32ProcessID);
                 int Process32First(HANDLE hSnapshot, PROCESSENTRY32 *lppe);
                 int Process32Next(HANDLE hSnapshot, PROCESSENTRY32 *lppe);
                 HANDLE OpenProcess(unsigned long dwDesiredAccess, int bInheritHandle, unsigned long dwProcessId);
                 int GetProcessTimes(HANDLE hProcess, FILETIME *lpCreationTime, FILETIME *lpExitTime, FILETIME *lpKernelTime, FILETIME *lpUserTime);
                 int TerminateProcess(HANDLE hProcess, unsigned int uExitCode);
                 unsigned long WaitForSingleObject(HANDLE hHandle, unsigned long dwMilliseconds);
                 int CloseHandle(HANDLE hObject);
                 unsigned long GetLastError(void);',
                'kernel32.dll',
            );
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A process whose FFI cannot reach kernel32 keeps false and uses taskkill.
            return null;
        }

        return self::$kernel32;
    }
}
