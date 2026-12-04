<?php

declare(strict_types=1);

namespace Tests\Support;

/** One file in memory, on a disk that takes no byte while {@see $full} is set. Emptying it needs no room. */
final class FullDiskStream
{
    public const string PATH = 'full-disk://runtime/file.json';

    private const string SCHEME = 'full-disk';

    public static bool $full = false;

    private static ?string $content = null;

    /** @var resource|null */
    public $context;

    private int $at = 0;

    /** A fresh, empty disk with room on it. */
    public static function register(): void
    {
        self::$full = false;
        self::$content = null;
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
    }

    public function stream_open(string $path, string $mode): bool
    {
        $exists = self::$content !== null;
        if ($mode[0] === 'x' ? $exists : ($mode[0] === 'r' && !$exists)) {
            return false;
        }
        self::$content ??= '';
        $this->at = 0;

        return true;
    }

    public function stream_read(int $count): string
    {
        $read = substr((string) self::$content, $this->at, $count);
        $this->at += strlen($read);

        return $read;
    }

    public function stream_write(string $data): int
    {
        if (self::$full) {
            return 0;
        }
        self::$content = substr((string) self::$content, 0, $this->at) . $data . substr((string) self::$content, $this->at + strlen($data));
        $this->at += strlen($data);

        return strlen($data);
    }

    public function stream_truncate(int $size): bool
    {
        self::$content = substr((string) self::$content, 0, $size);

        return true;
    }

    public function stream_seek(int $offset): bool
    {
        $this->at = $offset;

        return true;
    }

    public function stream_tell(): int
    {
        return $this->at;
    }

    public function stream_eof(): bool
    {
        return $this->at >= strlen((string) self::$content);
    }

    public function stream_lock(int $operation): bool
    {
        return true;
    }

    public function stream_flush(): bool
    {
        return true;
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return ['mode' => 0100600, 'size' => strlen((string) self::$content)];
    }

    /** @return array<string, int>|false */
    public function url_stat(string $path): array|false
    {
        if ($path !== self::PATH) {
            return ['mode' => 0040700, 'size' => 0];
        }

        return self::$content === null ? false : $this->stream_stat();
    }

    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        return true;
    }
}
