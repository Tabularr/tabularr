<?php

declare(strict_types=1);

namespace Tests\Support\Files;

/**
 * A mount that answers `stat()` from what it read the first time, as an NFS client answers from
 * its attribute cache for up to a minute after another client deleted or replaced the file, but
 * asks the server, the real file under the URL, at each open, as NFS does on open for its
 * close-to-open consistency, and drops what it cached of a file an open found gone. A path is the
 * real path after `attrcache://`.
 */
final class AttributeCachingMount
{
    public const string SCHEME = 'attrcache';

    /** @var array<string, array<int|string, int>> the attributes the mount read first, by real path */
    private static array $cached = [];

    /** @var resource|null */
    public $context;

    /** @var resource */
    private $file;

    public static function register(): void
    {
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
        self::$cached = [];
    }

    public static function unregister(): void
    {
        if (in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_unregister(self::SCHEME);
        }
        self::$cached = [];
    }

    /** The path on this mount of a real path. */
    public static function path(string $real): string
    {
        return self::SCHEME . '://' . $real;
    }

    private static function real(string $path): string
    {
        return substr($path, strlen(self::SCHEME . '://'));
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        $real = self::real($path);
        if (!isset(self::$cached[$real])) {
            $stat = @stat($real);
            if ($stat === false) {
                return false;
            }
            self::$cached[$real] = $stat;
        }

        return self::$cached[$real];
    }

    public function stream_open(string $path, string $mode): bool
    {
        $real = self::real($path);
        $file = @fopen($real, $mode);
        if ($file === false) {
            // The server said the file is gone, so the mount drops what it cached of it.
            if (!file_exists($real)) {
                unset(self::$cached[$real]);
            }

            return false;
        }
        $this->file = $file;

        return true;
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

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return fstat($this->file);
    }

    public function stream_close(): void
    {
        fclose($this->file);
    }

    public function unlink(string $path): bool
    {
        return @unlink(self::real($path));
    }
}
