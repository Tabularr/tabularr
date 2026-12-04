<?php

declare(strict_types=1);

namespace Tests\Support\Logging;

/**
 * A stream wrapper for `shortwrite://` paths: files held in memory on a disk with
 * {@see $room} bytes left. A write past the room keeps what fits and reports that much, as a
 * write that fills a real disk does, and truncating a file gives its bytes back. A path
 * holding a file stats as one, and any other path as a directory.
 */
final class ShortWriteStream
{
    public const string SCHEME = 'shortwrite';

    /** @var array<string, string> Each file's bytes, by path. */
    public static array $files = [];

    /** The bytes the disk still takes, or null for room without end. */
    public static ?int $room = null;

    /** @var resource|null set by PHP; unused, but the wrapper contract expects the property. */
    public $context;

    private string $path = '';
    private int $position = 0;

    /**
     * Runs `$work` with this wrapper registered over an empty disk.
     *
     * @param callable(): void $work
     */
    public static function during(callable $work): void
    {
        self::$files = [];
        self::$room = null;
        stream_wrapper_register(self::SCHEME, self::class);
        try {
            $work();
        } finally {
            stream_wrapper_unregister(self::SCHEME);
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->path = $path;
        self::$files[$path] ??= '';
        $this->position = str_contains($mode, 'a') ? strlen(self::$files[$path]) : 0;

        return true;
    }

    public function stream_lock(int $operation): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        $take = self::$room === null ? strlen($data) : min(strlen($data), self::$room);
        if (self::$room !== null) {
            self::$room -= $take;
        }
        self::$files[$this->path] .= substr($data, 0, $take);
        $this->position = strlen(self::$files[$this->path]);

        return $take;
    }

    public function stream_read(int $count): string
    {
        $read = substr(self::$files[$this->path], $this->position, $count);
        $this->position += strlen($read);

        return $read;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$files[$this->path]);
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        $this->position = match ($whence) {
            SEEK_END => strlen(self::$files[$this->path]) + $offset,
            SEEK_CUR => $this->position + $offset,
            default => $offset,
        };

        return true;
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    public function stream_truncate(int $size): bool
    {
        $before = strlen(self::$files[$this->path]);
        self::$files[$this->path] = substr(self::$files[$this->path], 0, $size);
        if (self::$room !== null) {
            self::$room += max(0, $before - $size);
        }

        return true;
    }

    public function stream_close(): void {}

    /** @return array<int|string, int> */
    public function stream_stat(): array
    {
        return self::stat(0100644, strlen(self::$files[$this->path]));
    }

    /** @return array<int|string, int> */
    public function url_stat(string $path, int $flags): array
    {
        return isset(self::$files[$path]) ? self::stat(0100644, strlen(self::$files[$path])) : self::stat(0040755, 0);
    }

    /** @return array<int|string, int> */
    private static function stat(int $mode, int $size): array
    {
        return ['dev' => 0, 0 => 0, 'ino' => 0, 1 => 0, 'mode' => $mode, 2 => $mode, 'size' => $size, 7 => $size];
    }
}
