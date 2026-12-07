<?php

declare(strict_types=1);

namespace App\Web\Http;

use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;

/**
 * A file the web server streams in place of PHP, named by the headers it reads.
 *
 * A PHP thread streaming a file holds that thread until the last byte, and a share that drops
 * mid-transfer holds it until the mount gives up. FrankenPHP runs a handful of PHP threads, so
 * a few held streams left every page without one, `/api/health` included. Measured on Debian 13
 * on 2026-11-11 with 7 throttled streams of a film on a CIFS share and the share cut: no page
 * answered for the whole cut. The Caddyfile's `intercept` block streams a response carrying
 * these headers with `file_server` instead, on the Go side, so a held stream holds no PHP thread.
 *
 * PHP checks access and picks the file first, as for any response. Only a server whose
 * Caddyfile sets {@see MARKER} takes files, so `php -S` and any other server still get the
 * file from PHP. The root and the path travel apart, because a Windows file lives under a drive
 * or a share root that is not `/`.
 *
 * On Linux the server streams the file PHP opened and proved, named as descriptor 3 of a
 * {@see FileHolder}, which keeps it open {@see FileHolder::KEEP_SECONDS} or more and then ends. That
 * name opens the same file however its path changes, so a link swapped into the path after
 * the check sends nothing else. Measured on Debian 13 on 2026-11-11: with a library file
 * swapped for a link to a file outside every library in a loop, 143 of 400 serves handed off
 * by path sent the outside file. A file no holder could keep is streamed by PHP.
 *
 * On Windows and macOS the server opens the path. A swap after PHP proved the file there needs
 * a file link, which Windows lets only an administrator make and does not follow on a share.
 */
final class FileHandoff
{
    /** The request variable the Caddyfile's `php_server` sets when it streams handed-off files. */
    public const string MARKER = 'TABULARR_FILE_HANDOFF';

    /** The folder `file_server` serves from: `/`, a drive such as `C:/`, or a share root. */
    public const string ROOT_HEADER = 'X-Tabularr-File-Root';

    /** The file below the root, as a URL path with each name percent-encoded. */
    public const string PATH_HEADER = 'X-Tabularr-File-Path';

    /** Headers `file_server` writes from the file and the request's own range. */
    private const array SERVER_WRITTEN = ['content-length', 'content-range', 'accept-ranges'];

    private function __construct(
        public readonly string $root,
        public readonly string $path,
    ) {}

    /**
     * The hand-off of the file at `$path`, an absolute path in any spelling the app stores, or
     * null for one it cannot name to the server, which PHP then streams itself.
     *
     * A backslash separates names only on Windows. Elsewhere it is part of a name, so a path
     * holding one is streamed by PHP, because the server would read another file than the one
     * PHP checked if it took the backslash for a separator.
     *
     * @param bool|null $windows Whether the server runs on Windows, this host's when null.
     */
    public static function of(string $path, ?bool $windows = null): ?self
    {
        $windows ??= HostPlatform::current()->isWindows();
        if (!$windows && str_contains($path, '\\')) {
            return null;
        }
        $unix = PathNormalizer::toUnix($path);
        if (preg_match('/[\x00-\x1F\x7F]/', $unix) === 1) {
            return null;
        }
        if (str_starts_with($unix, '//?/UNC/')) {
            $unix = '//' . substr($unix, 8);
        } elseif (str_starts_with($unix, '//?/')) {
            $unix = substr($unix, 4);
        }

        if (preg_match('#^([A-Za-z]:)/(.+)$#', $unix, $matches) === 1) {
            [$root, $rest] = [$matches[1] . '/', $matches[2]];
        } elseif (preg_match('#^//([^/]+)/([^/]+)/(.+)$#', $unix, $matches) === 1) {
            [$root, $rest] = ['//' . $matches[1] . '/' . $matches[2], $matches[3]];
        } elseif (preg_match('#^/([^/].*)$#', $unix, $matches) === 1) {
            [$root, $rest] = ['/', $matches[1]];
        } else {
            return null;
        }

        $names = explode('/', $rest);
        foreach ($names as $name) {
            if ($name === '' || $name === '.' || $name === '..' || str_contains($name, ':')) {
                return null;
            }
        }
        if (self::readsAsAShortName($names[array_key_last($names)])) {
            return null;
        }

        return new self($root, '/' . implode('/', array_map(rawurlencode(...), $names)));
    }

    /**
     * The hand-off of a file PHP opened and proved, or null when PHP streams it itself.
     *
     * On Linux this is descriptor 3 of a {@see FileHolder} that `$hold` started, which answers
     * its pid or null. Elsewhere it is the path, as {@see of()} names it.
     *
     * @param (\Closure(resource): ?int)|null $hold {@see FileHolder::holderOf()} when null.
     */
    public static function forOpened(OpenedFile $file, ?HostPlatform $platform = null, ?\Closure $hold = null): ?self
    {
        $platform ??= HostPlatform::current();
        if ($platform !== HostPlatform::Linux) {
            return self::of($file->path, $platform->isWindows());
        }
        $pid = $hold !== null ? $hold($file->handle) : FileHolder::holderOf($file->handle);

        return $pid === null ? null : new self('/', '/proc/' . $pid . '/fd/' . FileHolder::DESCRIPTOR);
    }

    /**
     * Whether `file_server` on Windows refuses `$name` as an 8.3 short name, which it answers
     * with 400: a name of 12 bytes or fewer, less its trailing dots and spaces, holding a `~`.
     * Measured with FrankenPHP 1.13.2 on 2026-11-11, where `Ep~1.mkv` answered 400.
     */
    private static function readsAsAShortName(string $name): bool
    {
        $trimmed = rtrim($name, '. ');

        return strlen($trimmed) <= 12 && str_contains($trimmed, '~');
    }

    /**
     * Whether the server answering this request streams handed-off files.
     *
     * @param array<array-key, mixed> $server The request's `$_SERVER`. A client sets only `HTTP_*` names there.
     */
    public static function serverTakesFiles(array $server): bool
    {
        return ($server[self::MARKER] ?? null) === '1';
    }

    /**
     * The response's headers for the server: the hand-off added, and the ones `file_server`
     * writes itself left out, so a range PHP read from the request is not answered twice.
     *
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    public function headers(array $headers): array
    {
        $kept = array_filter(
            $headers,
            static fn(string $name): bool => !in_array(strtolower($name), self::SERVER_WRITTEN, true),
            ARRAY_FILTER_USE_KEY,
        );

        return $kept + [self::ROOT_HEADER => $this->root, self::PATH_HEADER => $this->path];
    }
}
