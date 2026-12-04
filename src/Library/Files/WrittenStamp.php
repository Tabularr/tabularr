<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Core\Process\WindowsLongPath;
use App\Core\Utils\RowCast;

/**
 * The time and size of a file a run wrote, read from the file right after the write.
 *
 * The task monitor's Written File dialog says whether the file changed after the run wrote it.
 * Comparing the file's time with the run's own record of the write compares two clocks, the
 * one of the computer that ran the task and the one of the server that holds the file, and a
 * share whose server runs ahead made a file nothing touched read as changed. Comparing the file
 * with its own time and size compares one clock with itself.
 */
final readonly class WrittenStamp
{
    /** How far a file's time may move without a change, as on a file system that keeps it to two seconds. */
    public const int TOLERANCE_SECONDS = 2;

    public function __construct(
        public int $mtime,
        public int $size,
    ) {}

    /** The stamp of the file at the path now, or null when it cannot be read. */
    public static function ofFile(string $path): ?self
    {
        if ($path === '') {
            return null;
        }
        $path = WindowsLongPath::forPhp($path);
        clearstatcache(true, $path);
        $mtime = @filemtime($path);
        $size = @filesize($path);

        return $mtime === false || $size === false ? null : new self($mtime, $size);
    }

    /** The stamp a stored record holds, or null when it holds none, as a record from before stamps does. */
    public static function fromStored(mixed $stored): ?self
    {
        if (!is_array($stored) || !isset($stored['mtime'], $stored['size'])) {
            return null;
        }
        $mtime = RowCast::int($stored['mtime']);
        $size = RowCast::int($stored['size']);

        return $mtime > 0 && $size >= 0 ? new self($mtime, $size) : null;
    }

    /** @return array{mtime: int, size: int} */
    public function toStored(): array
    {
        return ['mtime' => $this->mtime, 'size' => $this->size];
    }

    /** Whether the file now has another size, or a time more than {@see TOLERANCE_SECONDS} away from this one. */
    public function differsFrom(self $now): bool
    {
        return $now->size !== $this->size || abs($now->mtime - $this->mtime) > self::TOLERANCE_SECONDS;
    }
}
