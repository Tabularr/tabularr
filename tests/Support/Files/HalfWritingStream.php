<?php

declare(strict_types=1);

namespace Tests\Support\Files;

/** A file that takes half of what is written to it while the disk is full. */
final class HalfWritingStream
{
    public static bool $isFull = false;

    /** @var resource|null */
    public $context;

    /** @var resource */
    private $file;

    public function stream_open(string $path, string $mode): bool
    {
        $file = fopen((string) preg_replace('~^[a-z]+://~', '', $path), $mode);
        if ($file === false) {
            return false;
        }
        $this->file = $file;

        return true;
    }

    public function stream_write(string $data): int
    {
        return (int) fwrite($this->file, self::$isFull ? substr($data, 0, intdiv(strlen($data), 2)) : $data);
    }

    public function stream_read(int $count): string
    {
        return (string) fread($this->file, max(1, $count));
    }

    public function stream_eof(): bool
    {
        return feof($this->file);
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        return fseek($this->file, $offset, $whence) === 0;
    }

    public function stream_tell(): int
    {
        return (int) ftell($this->file);
    }

    public function stream_truncate(int $size): bool
    {
        return ftruncate($this->file, max(0, $size));
    }

    public function stream_flush(): bool
    {
        return fflush($this->file);
    }

    public function stream_stat(): false
    {
        return false;
    }

    public function stream_close(): void
    {
        fclose($this->file);
    }
}
