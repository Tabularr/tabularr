<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * Why no allocator trim can run in this process, for the sentence a release reports.
 *
 * Each case names a different fix, or none, so a release never tells a reader to enable
 * something that would not help where they are.
 */
enum AllocatorTrimGap: string
{
    /** A platform whose allocator this app has no trim call for, which is every one but Linux. */
    case NoTrimCall = 'no_trim_call';

    /** Linux with a PHP that has no usable FFI extension, the only way PHP reaches `malloc_trim`. */
    case NoFfi = 'no_ffi';

    /** Linux with FFI loaded and `ffi.enable` not 1 for this server, which refuses the binding. */
    case FfiDisabled = 'ffi_disabled';

    /** Linux whose C library has no `malloc_trim`, which is musl. */
    case NoMallocTrim = 'no_malloc_trim';

    /**
     * The sentence a release note ends with, saying why and what, if anything, changes it.
     *
     * Windows, macOS and musl return freed pages on their own terms, so their sentences claim
     * neither that the pages stay nor that they went back.
     */
    public function sentence(): string
    {
        return match ($this) {
            self::NoTrimCall => 'Tabularr makes no allocator trim call on this platform, so the '
                . 'allocator decides on its own when to give freed pages back.',
            self::NoFfi => 'The PHP running this server has no FFI extension, which Tabularr calls '
                . 'malloc_trim through. The Linux packages and the Docker image carry one, and a '
                . 'FrankenPHP you supplied needs ext-ffi.',
            self::FfiDisabled => 'The PHP running this server has FFI, but ffi.enable is not 1 for '
                . 'it, so Tabularr cannot call malloc_trim. The Caddyfile Tabularr generates sets it, '
                . 'and a Caddyfile written by hand may not.',
            self::NoMallocTrim => 'This system\'s C library has no malloc_trim, so it decides on '
                . 'its own when to give freed pages back.',
        };
    }
}
