<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Core\Platform\HostPlatform;

/**
 * Reads the Windows memory figures through `GlobalMemoryStatusEx` in kernel32 over FFI.
 *
 * `ullTotalPhys` is the physical memory Windows can use, and `ullAvailPhys` the part free
 * for a new allocation without paging, which counts the standby list as free, as
 * `MemAvailable` counts reclaimable cache on Linux. Both are what Task Manager shows.
 *
 * It is a function call into kernel32, so it costs microseconds where a CIM query costs
 * about 300 ms. That is why the Automatic settings can ask it every time a scan starts its
 * lanes, as they read `/proc/meminfo` on Linux.
 *
 * Null means FFI could not answer: the platform is not Windows, the extension is missing or
 * refused, kernel32 would not bind, or the call failed.
 */
final class Kernel32MemoryStatus implements PhysicalMemoryReader
{
    /** The kernel32 binding, false once this process has found it cannot be made. */
    private static \FFI|false|null $kernel32 = null;

    public function read(): ?PhysicalMemory
    {
        $kernel32 = self::kernel32();
        if ($kernel32 === null) {
            return null;
        }

        try {
            $status = $kernel32->new('MEMORYSTATUSEX');
            // @phpstan-ignore property.notFound (a field of the struct the cdef declares)
            $status->dwLength = \FFI::sizeof($status);
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
            $ok = $kernel32->GlobalMemoryStatusEx(\FFI::addr($status));
            // @phpstan-ignore property.notFound (a field of the struct the cdef declares)
            $total = $status->ullTotalPhys;
            // @phpstan-ignore property.notFound (a field of the struct the cdef declares)
            $available = $status->ullAvailPhys;
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A call FFI cannot make leaves the figure unknown, as it was before this reader.
            return null;
        }

        if ($ok === 0 || !is_int($total) || !is_int($available) || $total <= 0 || $available < 0) {
            return null;
        }

        return new PhysicalMemory($total, min($available, $total));
    }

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
                'typedef struct {
                     uint32_t dwLength;
                     uint32_t dwMemoryLoad;
                     uint64_t ullTotalPhys;
                     uint64_t ullAvailPhys;
                     uint64_t ullTotalPageFile;
                     uint64_t ullAvailPageFile;
                     uint64_t ullTotalVirtual;
                     uint64_t ullAvailVirtual;
                     uint64_t ullAvailExtendedVirtual;
                 } MEMORYSTATUSEX;
                 int GlobalMemoryStatusEx(MEMORYSTATUSEX *lpBuffer);',
                'kernel32.dll',
            );
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A process whose FFI cannot reach kernel32 keeps false and reports no figure.
            return null;
        }

        return self::$kernel32;
    }
}
