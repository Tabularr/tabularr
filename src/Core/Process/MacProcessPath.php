<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Platform\HostPlatform;

/**
 * The executable a process runs on a Mac, as the kernel names it through libproc's
 * `proc_pidpath`.
 *
 * It replaces `lsof -p <pid> -d txt`, which reads every open file of the account, so a file on
 * a share whose server has gone silent held it in the kernel until macOS unmounted the share,
 * up to ten minutes later, and no signal ended it. `proc_pidpath` reads the one process alone
 * and answers at once, measured on macOS 27. The FFI binding needs no library name, because
 * libproc is part of libSystem, which every Mac process has loaded, and it is made once per
 * process. The server's PHP turns FFI on in the Caddyfile, and the CLI has it by default.
 */
final class MacProcessPath
{
    /** PROC_PIDPATHINFO_MAXSIZE in libproc.h, four times MAXPATHLEN. */
    private const int MAX_SIZE = 4096;

    private static \FFI|false|null $libproc = null;

    /** The executable of `$pid`, or `''` off a Mac, without FFI, or for a process that is gone. */
    public static function of(int $pid): string
    {
        if ($pid <= 0) {
            return '';
        }
        $libproc = self::libproc();
        if ($libproc === null) {
            return '';
        }

        try {
            $buffer = $libproc->new('char[' . self::MAX_SIZE . ']');
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in libproc())
            $length = $libproc->proc_pidpath($pid, \FFI::addr($buffer), self::MAX_SIZE);
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            return '';
        }

        return is_int($length) && $length > 0 ? \FFI::string($buffer, $length) : '';
    }

    private static function libproc(): ?\FFI
    {
        if (self::$libproc !== null) {
            return self::$libproc === false ? null : self::$libproc;
        }

        self::$libproc = false;
        if (HostPlatform::current() !== HostPlatform::MacOs || !extension_loaded('ffi') || !class_exists(\FFI::class)) {
            return null;
        }

        try {
            $libproc = @\FFI::cdef('int proc_pidpath(int pid, void *buffer, uint32_t buffersize);');
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            return null;
        }

        self::$libproc = $libproc;

        return $libproc;
    }
}
