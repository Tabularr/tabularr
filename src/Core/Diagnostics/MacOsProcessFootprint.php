<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Core\Platform\HostPlatform;

/**
 * The physical footprint of a process on macOS, the figure Activity Monitor shows as Memory, read
 * through `proc_pid_rusage` over FFI.
 *
 * It counts what the process itself holds, its compressed and swapped pages included, and leaves
 * out the program files it shares with other processes, so the footprints of two processes can be
 * added up. macOS has no `/proc`, and `ps` gives the resident size alone, which counts shared pages
 * in full and drops a page as soon as the system compresses it. Measured on an M2 Pro under macOS
 * 27.3 in the signed app, the first reading takes 0.047 ms and a later one 0.0006 ms.
 *
 * Null means the footprint is unknown: the platform is not macOS, FFI is missing or refused, the
 * process has ended, or it belongs to another account, which macOS does not let this one read.
 * Every FFI call is `@`-suppressed and wrapped in a catch, for the reason
 * {@see FilesystemTypeReader} gives, because a caller shows an unknown figure as unknown.
 */
final class MacOsProcessFootprint
{
    private const string LIBRARY = '/usr/lib/libSystem.B.dylib';

    /** `RUSAGE_INFO_V0`, the first version of the structure and the first that holds the footprint. */
    private const int RUSAGE_INFO_V0 = 0;

    private readonly HostPlatform $platform;

    /** The library's binding, made once, because it parses a header. */
    private ?\FFI $library = null;

    /** Whether the binding was tried and failed, so a process asks once. */
    private bool $unavailable = false;

    /** @param string $libraryPath Where `proc_pid_rusage` is, which only a test changes. */
    public function __construct(
        ?HostPlatform           $platform = null,
        private readonly string $libraryPath = self::LIBRARY,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /** The process's physical footprint in bytes, or null when it is unknown. */
    public function bytes(int $pid): ?int
    {
        $library = $this->platform === HostPlatform::MacOs && $pid > 0 ? $this->library() : null;
        if ($library === null) {
            return null;
        }

        try {
            $usage = @$library->new('tabularr_rusage_info_v0');
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in library())
            if (@$library->proc_pid_rusage($pid, self::RUSAGE_INFO_V0, \FFI::addr($usage)) !== 0) {
                return null;
            }
            // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
            $bytes = $usage->ri_phys_footprint;
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A binding that misbehaves leaves the figure unknown, as it is without FFI.
            return null;
        }

        return is_int($bytes) && $bytes > 0 ? $bytes : null;
    }

    private function library(): ?\FFI
    {
        if ($this->library !== null || $this->unavailable) {
            return $this->library;
        }
        $this->unavailable = true;
        if (!extension_loaded('ffi') || !class_exists(\FFI::class)) {
            return null;
        }

        try {
            $this->library = @\FFI::cdef(
                'typedef struct {
                     uint8_t ri_uuid[16];
                     uint64_t ri_user_time;
                     uint64_t ri_system_time;
                     uint64_t ri_pkg_idle_wkups;
                     uint64_t ri_interrupt_wkups;
                     uint64_t ri_pageins;
                     uint64_t ri_wired_size;
                     uint64_t ri_resident_size;
                     uint64_t ri_phys_footprint;
                     uint64_t ri_proc_start_abstime;
                     uint64_t ri_proc_exit_abstime;
                 } tabularr_rusage_info_v0;
                 int proc_pid_rusage(int pid, int flavor, void *buffer);',
                $this->libraryPath,
            );
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // `ffi.enable` refuses the binding, or the library has no such function.
            return null;
        }
        $this->unavailable = false;

        return $this->library;
    }
}
