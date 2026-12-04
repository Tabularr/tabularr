<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Platform\HostPlatform;

/**
 * Keeps this process's standard input, output and error from the children it starts on Windows.
 *
 * PHP's `proc_open()` creates every Windows child with `bInheritHandles = TRUE`, so a child gets
 * each handle this process holds that is marked inheritable, whatever descriptors it was given.
 * The files PHP opens itself are not inheritable. What a child got was this process's own
 * standard handles, which its parent made inheritable to hand them over: the server's two
 * redirect logs under `deploy\run-app.ps1`, and a worker's log under the background runner.
 * Measured on Windows 11 on 2026-11-12: a share child left waiting on a silent share held the
 * server's two redirect logs, and so did the background runner. Once the server stopped,
 * `run-app.ps1` could not move them aside for the next launch while either ran.
 *
 * The inherit flag is cleared once per process, at boot. This process writes to the three
 * handles as before. A child given no handle of its own for a standard slot gets one that is not
 * open there, so a write to it fails. Every spawn in the app names stdout and stderr.
 *
 * It is best-effort, as {@see \App\Core\Utils\Win32PathError} is. Without the FFI extension, or
 * with `ffi.enable` at its preload default under a web worker, nothing changes.
 */
final class WindowsStandardHandles
{
    /** A handle is pointer-sized, so it is declared as `intptr_t` and PHP reads it as an int. */
    private const string DECLARATIONS = 'intptr_t GetStdHandle(uint32_t which); int SetHandleInformation(intptr_t handle, uint32_t mask, uint32_t flags);';

    /** `STD_INPUT_HANDLE`, `STD_OUTPUT_HANDLE` and `STD_ERROR_HANDLE`, -10 to -12 as a DWORD. */
    private const array STANDARD = [0xFFFFFFF6, 0xFFFFFFF5, 0xFFFFFFF4];

    private const int HANDLE_FLAG_INHERIT = 1;

    /** `INVALID_HANDLE_VALUE`, which a process with no such handle is given. */
    private const int INVALID_HANDLE = -1;

    /** Whether this process has already asked. */
    private static bool $asked = false;

    private function __construct() {}

    /**
     * Clears the inherit flag on this process's standard handles, and returns how many it
     * cleared, or null off Windows, without FFI, or on a later call.
     */
    public static function keepFromChildren(?HostPlatform $platform = null): ?int
    {
        if (self::$asked || ($platform ?? HostPlatform::current()) !== HostPlatform::Windows || !extension_loaded('ffi') || !class_exists(\FFI::class)) {
            return null;
        }
        self::$asked = true;

        try {
            $kernel32 = @\FFI::cdef(self::DECLARATIONS, 'kernel32.dll');
            $cleared = 0;
            foreach (self::STANDARD as $which) {
                // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
                $handle = @$kernel32->GetStdHandle($which);
                if (!is_int($handle) || $handle === 0 || $handle === self::INVALID_HANDLE) {
                    continue;
                }
                // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
                if (@$kernel32->SetHandleInformation($handle, self::HANDLE_FLAG_INHERIT, 0) !== 0) {
                    $cleared++;
                }
            }

            return $cleared;
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A process whose FFI cannot reach kernel32 hands its handles on as before.
            return null;
        }
    }
}
