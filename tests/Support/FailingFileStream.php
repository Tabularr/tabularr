<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * A file in memory whose disk refuses one write, for a test of what its writer does then. PHP opens it
 * as `failing://file` once {@see start()} registered it.
 */
final class FailingFileStream
{
    /** @var resource|null */
    private static $file;

    /** How many bytes may still be written before the write that fails, or null when none does. */
    private static ?int $room = null;

    private static bool $refused = false;

    /** @var resource|null */
    public $context;

    public static function start(string $bytes, int $room): string
    {
        $file = fopen('php://memory', 'r+b');
        \PHPUnit\Framework\Assert::assertNotFalse($file);
        fwrite($file, $bytes);
        self::$file = $file;
        self::$room = $room;
        self::$refused = false;
        if (!in_array('failing', stream_get_wrappers(), true)) {
            stream_wrapper_register('failing', self::class);
        }

        return 'failing://file';
    }

    public static function bytes(): string
    {
        return self::$file === null ? '' : (string) stream_get_contents(self::$file, null, 0);
    }

    public function stream_open(): bool
    {
        return self::$file !== null && rewind(self::$file);
    }

    public function stream_read(int $count): string
    {
        return self::$file === null ? '' : (string) fread(self::$file, max(1, $count));
    }

    public function stream_write(string $data): int
    {
        if (self::$room === 0) {
            self::$refused = true;

            return 0;
        }
        if (self::$room !== null) {
            $data = substr($data, 0, self::$room);
            self::$room -= strlen($data);
        }

        return self::$file === null ? 0 : (int) fwrite(self::$file, $data);
    }

    public function stream_seek(int $offset): bool
    {
        // It refuses one write, as a disk that was full for a moment does, and takes those after it.
        self::$room = self::$refused ? null : self::$room;

        return self::$file !== null && fseek(self::$file, $offset) === 0;
    }

    public function stream_tell(): int
    {
        return self::$file === null ? 0 : (int) ftell(self::$file);
    }

    public function stream_eof(): bool
    {
        return self::$file === null || feof(self::$file);
    }

    public function stream_truncate(int $size): bool
    {
        return self::$file !== null && ftruncate(self::$file, max(0, $size));
    }

    public function stream_flush(): bool
    {
        return true;
    }

    /** @return array{size: int} */
    public function stream_stat(): array
    {
        return ['size' => self::$file === null ? 0 : (int) (fstat(self::$file)['size'] ?? 0)];
    }

    public function stream_close(): void {}
}
