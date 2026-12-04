<?php

declare(strict_types=1);

namespace Tests\Support\Web {
    /** Counts filesystem calls while forwarding them to PHP. */
    final class TrashFilesystemCalls
    {
        /** @var list<array{string, string}> */
        public static array $calls = [];
        /** Records one call and its path. */
        public static function record(string $function, string $path): void
        {
            self::$calls[] = [$function, str_replace('\\', '/', $path)];
        }
    }
}

namespace App\Web\Services {
    /** Forwards a filesystem check and records its path. */
    function realpath(string $path): string|false
    {
        \Tests\Support\Web\TrashFilesystemCalls::record('realpath', $path);
        return \realpath($path);
    }
    /** Forwards a filesystem check and records its path. */
    function is_link(string $path): bool
    {
        \Tests\Support\Web\TrashFilesystemCalls::record('is_link', $path);
        return \is_link($path);
    }
    /** Forwards a filesystem check and records its path. */
    function is_file(string $path): bool
    {
        \Tests\Support\Web\TrashFilesystemCalls::record('is_file', $path);
        return \is_file($path);
    }
    /** Forwards a filesystem check and records its path. */
    function is_dir(string $path): bool
    {
        \Tests\Support\Web\TrashFilesystemCalls::record('is_dir', $path);
        return \is_dir($path);
    }
    /** Forwards a filesystem check and records its path. */
    function is_readable(string $path): bool
    {
        \Tests\Support\Web\TrashFilesystemCalls::record('is_readable', $path);
        return \is_readable($path);
    }
    /** Forwards a filesystem check and records its path. */
    function filesize(string $path): int|false
    {
        \Tests\Support\Web\TrashFilesystemCalls::record('filesize', $path);
        return \filesize($path);
    }
}

namespace App\Library\Cleanup {
    /** Forwards a filesystem check and records its path. */
    function realpath(string $path): string|false
    {
        \Tests\Support\Web\TrashFilesystemCalls::record('realpath', $path);
        return \realpath($path);
    }
    /** Forwards a filesystem check and records its path. */
    function is_link(string $path): bool
    {
        \Tests\Support\Web\TrashFilesystemCalls::record('is_link', $path);
        return \is_link($path);
    }
    /** Forwards a filesystem check and records its path. */
    function is_file(string $path): bool
    {
        \Tests\Support\Web\TrashFilesystemCalls::record('is_file', $path);
        return \is_file($path);
    }
    /** Forwards a filesystem check and records its path. */
    function is_dir(string $path): bool
    {
        \Tests\Support\Web\TrashFilesystemCalls::record('is_dir', $path);
        return \is_dir($path);
    }
    /** Forwards a filesystem check and records its path. */
    function is_readable(string $path): bool
    {
        \Tests\Support\Web\TrashFilesystemCalls::record('is_readable', $path);
        return \is_readable($path);
    }
    /** Forwards a filesystem check and records its path. */
    function filesize(string $path): int|false
    {
        \Tests\Support\Web\TrashFilesystemCalls::record('filesize', $path);
        return \filesize($path);
    }
}

namespace App\Core\Utils {
    /** Forwards a filesystem check and records its path. */
    function realpath(string $path): string|false
    {
        \Tests\Support\Web\TrashFilesystemCalls::record('realpath', $path);
        return \realpath($path);
    }
    /** Forwards a filesystem check and records its path. */
    function is_link(string $path): bool
    {
        \Tests\Support\Web\TrashFilesystemCalls::record('is_link', $path);
        return \is_link($path);
    }
    /** Forwards a filesystem check and records its path. */
    function is_file(string $path): bool
    {
        \Tests\Support\Web\TrashFilesystemCalls::record('is_file', $path);
        return \is_file($path);
    }
    /** Forwards a filesystem check and records its path. */
    function is_dir(string $path): bool
    {
        \Tests\Support\Web\TrashFilesystemCalls::record('is_dir', $path);
        return \is_dir($path);
    }
    /** Forwards a filesystem check and records its path. */
    function is_readable(string $path): bool
    {
        \Tests\Support\Web\TrashFilesystemCalls::record('is_readable', $path);
        return \is_readable($path);
    }
    /** Forwards a filesystem check and records its path. */
    function filesize(string $path): int|false
    {
        \Tests\Support\Web\TrashFilesystemCalls::record('filesize', $path);
        return \filesize($path);
    }
}
