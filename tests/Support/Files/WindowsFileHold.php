<?php

declare(strict_types=1);

namespace Tests\Support\Files;

/**
 * A Windows handle on a file, opened for reading and writing with a chosen share mode, as a
 * `Copy-Item` holds its destination. Share mode 0 refuses every other open until
 * {@see release()} or the object's end.
 */
final class WindowsFileHold
{
    /** `FILE_SHARE_READ`, the share mode of a writer that lets readers in. */
    public const int SHARE_READ = 1;

    private function __construct(private readonly \FFI $kernel32, private ?int $handle) {}

    /**
     * Opens `$path` with `$shareMode`, or returns null when FFI cannot reach kernel32. A failed
     * open returns a hold whose {@see isHeld()} is false.
     */
    public static function open(string $path, int $shareMode = 0): ?self
    {
        if (!extension_loaded('ffi')) {
            return null;
        }
        try {
            $kernel32 = \FFI::cdef('typedef intptr_t HANDLE;
                HANDLE CreateFileW(const void *name, uint32_t access, uint32_t share, void *attributes, uint32_t disposition, uint32_t flags, HANDLE template);
                int CloseHandle(HANDLE handle);', 'kernel32.dll');
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // The caller skips its test, which is the report.
            return null;
        }
        $wide = mb_convert_encoding(str_replace('/', '\\', $path), 'UTF-16LE', 'UTF-8') . "\0\0";
        $name = $kernel32->new('char[' . strlen($wide) . ']');
        \FFI::memcpy($name, $wide, strlen($wide));
        // GENERIC_READ | GENERIC_WRITE, OPEN_EXISTING, FILE_ATTRIBUTE_NORMAL.
        // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
        $handle = $kernel32->CreateFileW($name, 0xC0000000, $shareMode, null, 3, 0x80, 0);

        return new self($kernel32, is_int($handle) && $handle !== -1 ? $handle : null);
    }

    public function isHeld(): bool
    {
        return $this->handle !== null;
    }

    public function release(): void
    {
        if ($this->handle === null) {
            return;
        }
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in open())
        $this->kernel32->CloseHandle($this->handle);
        $this->handle = null;
    }

    public function __destruct()
    {
        $this->release();
    }
}
