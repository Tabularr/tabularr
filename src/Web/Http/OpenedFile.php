<?php

declare(strict_types=1);

namespace App\Web\Http;

use App\Core\Files\SameFile;
use App\Core\Platform\HostPlatform;

/**
 * A file a response sends, open, and proved to be the regular file its path names.
 *
 * A response reads its bytes from this handle and never opens the path again, so a link swapped
 * into the path after the caller checked it cannot change what is sent. Measured on Debian 13
 * on 2026-11-11: with a library file swapped for a link to a file outside every library in a
 * loop, 119 of 400 serves sent the outside file while the path was opened again to stream.
 *
 * The handle is proved by reading the path's own entry after opening it: both must be one file.
 * A path the caller resolved holds no link, so a link found at its end means it changed, and
 * the file is refused. Any other path may end in a link, and the file it names now must be the
 * one opened.
 *
 * Off Windows the handle closes on exec, so no child the app starts meanwhile keeps the file
 * open. Measured on Debian 13 on 2026-11-12: a share watch started after two films were served
 * held both, and their drive could not unmount while it waited on the share.
 */
final class OpenedFile
{
    private const int TYPE_MASK = 0170000;

    private const int LINK = 0120000;

    /**
     * @param resource $handle
     */
    private function __construct(
        public readonly mixed  $handle,
        public readonly int    $size,
        public readonly string $path,
    ) {}

    /**
     * The file at `$path` opened, null when it cannot be opened, or false when what opened is
     * not the regular file the path names now.
     *
     * @param bool $resolved Whether the caller resolved every link in `$path`, so a link at its end means it changed.
     */
    public static function open(string $path, bool $resolved = false): self|false|null
    {
        $handle = HostPlatform::current()->isWindows() ? @fopen($path, 'rb') : @fopen($path, 'rbe');
        if ($handle === false) {
            return null;
        }
        $opened = @fstat($handle);
        $named = @lstat($path);
        if (is_array($named) && ($named['mode'] & self::TYPE_MASK) === self::LINK && !$resolved) {
            $named = @stat($path);
        }
        if (!is_array($opened) || !is_array($named) || !SameFile::isRegular($opened, $named)) {
            fclose($handle);

            return false;
        }

        return new self($handle, $opened['size'], $path);
    }

    /**
     * The bytes of the file at `$path` from its start, at most `$length` of them when given,
     * read from one handle proved as {@see open()} proves it. False when it cannot be opened
     * or is not the file the path names now.
     */
    public static function contentsOf(string $path, bool $resolved = false, ?int $length = null): string|false
    {
        $file = self::open($path, $resolved);
        if (!$file instanceof self) {
            return false;
        }
        $bytes = stream_get_contents($file->handle, $length, 0);
        fclose($file->handle);

        return $bytes;
    }
}
