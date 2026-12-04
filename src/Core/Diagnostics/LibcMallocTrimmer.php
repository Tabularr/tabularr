<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\Cast;
use FFI;

/**
 * {@see AllocatorTrimmer} through glibc's `malloc_trim(3)`, reached with FFI.
 *
 * FFI is the only PHP-reachable path to the allocator. The Linux runtime the packages bundle
 * is built with FFI, and the rendered Caddyfile sets `ffi.enable 1` for the web server.
 * docs/PACKAGING.md "The runtime" covers the build and its gate. Where FFI is missing, the
 * binding reports itself unavailable and {@see gap()} says why.
 *
 * The FFI handle is created once and kept, because this class is a singleton in a FrankenPHP
 * worker and `cdef` parses a header, which is not work to repeat per request.
 * `malloc_trim` is thread-safe and takes the arena locks, so concurrent workers trimming at
 * once wait rather than corrupting anything.
 */
final class LibcMallocTrimmer implements AllocatorTrimmer
{
    private bool $probed = false;
    private ?FFI $libc = null;
    private ?AllocatorTrimGap $gap = null;
    private readonly HostPlatform $platform;

    /**
     * @param ?HostPlatform $platform The running host when null, and stated rather than read
     *        for the reason {@see FilesystemTypeReader} states it. Everything below is a
     *        platform gate, so on one machine only one side of it runs, and the probe latch in
     *        {@see trim()} is unreachable from the side that returns early. Nothing in the
     *        app passes it.
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        ?HostPlatform $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    public function trim(): ?bool
    {
        $this->probe();

        if ($this->libc === null) {
            return null;
        }

        try {
            /** @phpstan-ignore method.notFound (FFI methods are declared by the cdef header, invisible to static analysis) */
            $released = $this->libc->malloc_trim(0);

            return Cast::toInt($released) === 1;
        } catch (\Throwable $throwable) {
            $this->logger->error('malloc_trim(0) failed: ' . $throwable->getMessage(), LogCategory::forClass(self::class));

            return null;
        }
    }

    public function gap(): ?AllocatorTrimGap
    {
        $this->probe();

        return $this->gap;
    }

    private function probe(): void
    {
        if ($this->probed) {
            return;
        }
        $this->probed = true;
        $this->libc = $this->bind();
    }

    /**
     * Binds `int malloc_trim(size_t)` from the running process's own libc, or returns null
     * and records the gap where that cannot work.
     *
     * Every failure path is logged at debug, because an unavailable trimmer is an expected
     * state on most platforms this app runs on rather than an error.
     */
    private function bind(): ?FFI
    {
        if ($this->platform !== HostPlatform::Linux) {
            $this->gap = AllocatorTrimGap::NoTrimCall;

            return null;
        }
        if (!extension_loaded('ffi')) {
            $this->gap = AllocatorTrimGap::NoFfi;
            $this->logger->debug('FFI extension not loaded — allocator trim unavailable.', LogCategory::forClass(self::class));

            return null;
        }

        try {
            // libc.so.6 is glibc's SONAME. musl has no malloc_trim and no such SONAME, so
            // the cdef throws there and the catch below handles it.
            return FFI::cdef('int malloc_trim(size_t pad);', 'libc.so.6');
        } catch (\FFI\Exception $exception) {
            // ffi.enable left at "preload" outside the CLI, or set to 0, refuses cdef with this
            // class too, so the message decides which gap this is.
            $this->gap = str_contains($exception->getMessage(), 'ffi.enable') ? AllocatorTrimGap::FfiDisabled : AllocatorTrimGap::NoMallocTrim;
            $this->logger->debug('FFI bind failed (' . $exception->getMessage() . ') — allocator trim unavailable.', LogCategory::forClass(self::class));

            return null;
        } catch (\Throwable $throwable) {
            $this->gap = AllocatorTrimGap::NoFfi;
            $this->logger->debug('FFI bind failed (' . $throwable->getMessage() . ') — allocator trim unavailable.', LogCategory::forClass(self::class));

            return null;
        }
    }
}
