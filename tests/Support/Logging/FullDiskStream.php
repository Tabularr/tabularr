<?php

declare(strict_types=1);

namespace Tests\Support\Logging;

/**
 * A stream wrapper for `fulldisk://` paths, where every write fails with the notice PHP
 * raises for a write that hits a full disk. A path ending in `.log` is an empty file and any
 * other path a directory. It records whether a lock is held, so a test can tell whether a
 * diagnostic reached the error handler while the writer held its lock.
 */
final class FullDiskStream
{
    public const string SCHEME = 'fulldisk';

    private static bool $locked = false;

    /** @var resource|null set by PHP; unused, but the wrapper contract expects the property. */
    public $context;

    /**
     * Runs `$work` with this wrapper registered and an error handler shaped like the CLI
     * bootstrap's, and returns each diagnostic that reached the handler, marked when the
     * writer held its lock at the time.
     *
     * It runs at `E_ALL`, because PHPUnit runs a test at 245, which holds no notice, so the
     * handler's suppression check would discard every diagnostic and the test could not fail.
     *
     * @param callable(): void $work
     * @return list<string>
     */
    public static function diagnosticsDuring(callable $work): array
    {
        self::$locked = false;
        stream_wrapper_register(self::SCHEME, self::class);
        $previousLevel = error_reporting(E_ALL);
        $reached = [];
        set_error_handler(static function (int $severity, string $message) use (&$reached): bool {
            if (!(error_reporting() & $severity)) {
                return false;
            }
            $reached[] = $message . (self::$locked ? ' (under the lock)' : '');

            return true;
        });
        try {
            $work();
        } finally {
            restore_error_handler();
            error_reporting($previousLevel);
            stream_wrapper_unregister(self::SCHEME);
        }

        return $reached;
    }

    /** Whether a lock taken through the wrapper is still held. */
    public static function locked(): bool
    {
        return self::$locked;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_lock(int $operation): bool
    {
        self::$locked = ($operation & ~LOCK_NB) !== LOCK_UN;

        return true;
    }

    public function stream_write(string $data): false
    {
        trigger_error('fwrite(): Write of ' . strlen($data) . ' bytes failed with errno=28 No space left on device', E_USER_NOTICE);

        return false;
    }

    public function stream_read(int $count): string
    {
        return '';
    }

    public function stream_eof(): bool
    {
        return true;
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        return true;
    }

    public function stream_tell(): int
    {
        return 0;
    }

    public function stream_truncate(int $size): bool
    {
        return true;
    }

    public function stream_close(): void
    {
        self::$locked = false;
    }

    /** @return array<int|string, int> */
    public function stream_stat(): array
    {
        return self::stat(0100644);
    }

    /** @return array<int|string, int> */
    public function url_stat(string $path, int $flags): array
    {
        return self::stat(str_ends_with($path, '.log') ? 0100644 : 0040755);
    }

    /** @return array<int|string, int> */
    private static function stat(int $mode): array
    {
        return ['dev' => 0, 0 => 0, 'ino' => 0, 1 => 0, 'mode' => $mode, 2 => $mode, 'size' => 0, 7 => 0];
    }
}
