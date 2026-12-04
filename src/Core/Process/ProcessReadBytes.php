<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Platform\HostPlatform;

/**
 * How many bytes a process this one started has asked the system to read, counted by the
 * system: `rchar` of `/proc/<pid>/io` on Linux, and the read transfer count of
 * `GetProcessIoCounters` on Windows. Both count what the program asked for whether the bytes
 * came from the drive or from memory. A Mac has no such counter that needs no special right,
 * so there {@see open()} answers null.
 *
 * On Windows the count is read through a handle that is opened while the process runs and
 * still answers after it ended, until {@see close()}. On Linux the count goes away when the
 * process is reaped, so the caller asks before it reaps.
 *
 * Everything here is best effort, and null means the count is not known. Every FFI call is
 * `@`-suppressed as well as wrapped in a catch, for the reason
 * {@see \App\Core\Diagnostics\FilesystemTypeReader} gives.
 */
final class ProcessReadBytes
{
    private const int PROCESS_QUERY_LIMITED_INFORMATION = 0x1000;

    /** The kernel32 binding, false once it could not be made. */
    private static \FFI|false|null $kernel32 = null;

    /** @param \FFI\CData|null $handle The Windows process handle, or null on Linux. */
    private function __construct(private readonly int $pid, private ?\FFI\CData $handle) {}

    /** Whether this machine can count a process's bytes at all. */
    public static function isAvailable(?HostPlatform $platform = null): bool
    {
        $platform ??= HostPlatform::current();
        if ($platform->isWindows()) {
            return self::kernel32() !== null;
        }

        return @is_readable('/proc/self/io');
    }

    /** A counter for the running process `$pid`, or null where its bytes cannot be counted. */
    public static function open(int $pid, ?HostPlatform $platform = null): ?self
    {
        $platform ??= HostPlatform::current();
        if ($pid <= 0) {
            return null;
        }
        if (!$platform->isWindows()) {
            return @is_readable('/proc/self/io') ? new self($pid, null) : null;
        }
        $kernel32 = self::kernel32();
        if ($kernel32 === null) {
            return null;
        }
        try {
            // @phpstan-ignore method.notFound (bound dynamically by the cdef)
            $handle = @$kernel32->OpenProcess(self::PROCESS_QUERY_LIMITED_INFORMATION, 0, $pid);

            return $handle instanceof \FFI\CData && !\FFI::isNull($handle) ? new self($pid, $handle) : null;
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            return null;
        }
    }

    /** The bytes the process has asked for so far, or null when the system does not answer. */
    public function bytes(): ?int
    {
        if ($this->handle === null) {
            $io = @file_get_contents('/proc/' . $this->pid . '/io');

            return is_string($io) && preg_match('/^rchar:\s*(\d+)/m', $io, $found) === 1 ? (int) $found[1] : null;
        }
        $kernel32 = self::kernel32();
        if ($kernel32 === null) {
            return null;
        }
        try {
            $counters = @$kernel32->new('IO_COUNTERS');
            // @phpstan-ignore method.notFound (bound dynamically by the cdef)
            if (@$kernel32->GetProcessIoCounters($this->handle, \FFI::addr($counters)) === 0) {
                return null;
            }
            // @phpstan-ignore property.notFound (a field of the struct the cdef declares)
            $bytes = $counters->ReadTransferCount;

            return is_int($bytes) ? $bytes : null;
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            return null;
        }
    }

    /** Gives the Windows handle back. The counter answers null after it. */
    public function close(): void
    {
        $handle = $this->handle;
        $kernel32 = self::kernel32();
        if ($handle === null || $kernel32 === null) {
            return;
        }
        $this->handle = null;
        try {
            // @phpstan-ignore method.notFound (bound dynamically by the cdef)
            @$kernel32->CloseHandle($handle);
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A handle that will not close is given back when this process ends.
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    private static function kernel32(): ?\FFI
    {
        if (self::$kernel32 === null) {
            self::$kernel32 = false;
            if (extension_loaded('ffi') && class_exists(\FFI::class)) {
                try {
                    self::$kernel32 = @\FFI::cdef(
                        'typedef struct {
                            unsigned long long ReadOperationCount;
                            unsigned long long WriteOperationCount;
                            unsigned long long OtherOperationCount;
                            unsigned long long ReadTransferCount;
                            unsigned long long WriteTransferCount;
                            unsigned long long OtherTransferCount;
                        } IO_COUNTERS;
                        void *OpenProcess(unsigned long dwDesiredAccess, int bInheritHandle, unsigned long dwProcessId);
                        int GetProcessIoCounters(void *hProcess, IO_COUNTERS *lpIoCounters);
                        int CloseHandle(void *hObject);',
                        'kernel32.dll',
                    );
                    // @phpstan-ignore catch.swallowedException
                } catch (\Throwable) {
                    self::$kernel32 = false;
                }
            }
        }

        return self::$kernel32 === false ? null : self::$kernel32;
    }
}
