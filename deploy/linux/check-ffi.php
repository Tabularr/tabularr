<?php

declare(strict_types=1);

/**
 * Build-time gate that says whether this runtime's FFI binds malloc_trim.
 *
 *   frankenphp php-cli deploy/linux/check-ffi.php
 *
 * It exits 0 when FFI is built in and binds `malloc_trim` from libc.so.6, and 1 naming what
 * failed. App\Core\Diagnostics\LibcMallocTrimmer binds it the same way, and the memory release
 * frees nothing on a Linux install without it. deploy/linux/stage-payload.sh runs it on the
 * runtime every Linux package bundles. It runs before vendor/ exists, so it uses core
 * functions and FFI only.
 */

if (!extension_loaded('ffi')) {
    fwrite(STDERR, "check-ffi: this runtime carries no FFI. Build it with deploy/linux/build-frankenphp.sh, whose list\n"
        . "comes from composer.json, where ext-ffi is suggested.\n");
    exit(1);
}

try {
    $libc = FFI::cdef('int malloc_trim(size_t pad);', 'libc.so.6');
    /** @phpstan-ignore method.notFound (declared by the cdef header) */
    $answer = $libc->malloc_trim(0);
} catch (Throwable $throwable) {
    fwrite(STDERR, 'check-ffi: binding malloc_trim failed: ' . $throwable->getMessage() . "\n");
    exit(1);
}
if (!is_int($answer)) {
    fwrite(STDERR, "check-ffi: malloc_trim answered something other than an int.\n");
    exit(1);
}

fwrite(STDOUT, 'check-ffi: OK, FFI in PHP ' . PHP_VERSION . " binds malloc_trim.\n");
exit(0);
