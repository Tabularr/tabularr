<?php

declare(strict_types=1);

namespace App\Library\Watch;

/**
 * The Windows calls {@see DirectoryChangeWatch} makes on a watched directory handle, so the
 * backend runs on every host against a fake that returns prepared notification buffers.
 * {@see Kernel32DirectoryChanges} is the real one. A handle is the integer the opener child
 * duplicated into this process, and it names that directory's read in every call.
 */
interface DirectoryChangeBinding
{
    /** The Win32 error a read reports when its filesystem refuses the extended information. */
    public const int ERROR_INVALID_FUNCTION = 1;

    /**
     * Starts one overlapped read of changes under `$directory` and its subtree. `$extended`
     * asks for `ReadDirectoryNotifyExtendedInformation`, whose entries carry attributes. It
     * returns 0 when the read is pending, or the Win32 error.
     */
    public function arm(int $directory, bool $extended): int;

    /**
     * Waits up to `$milliseconds` for a read on any of `$directories` to complete, and
     * returns early when one does. It takes at most 64 directories.
     *
     * @param list<int> $directories
     */
    public function wait(array $directories, int $milliseconds): void;

    /**
     * The completed read on `$directory`, or null while it is pending. `bytes` is the
     * notification buffer, empty when the changes overflowed it, and `error` is the Win32
     * error a failed read completed with, 0 otherwise.
     *
     * @return array{bytes: string, error: int}|null
     */
    public function collect(int $directory): ?array;

    /**
     * Cancels the pending read without waiting for it and closes the handle. Safe twice, and
     * safe for a handle that was never armed.
     */
    public function close(int $directory): void;
}
