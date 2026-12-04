<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Platform\HostPlatform;
use App\Core\ScriptTaskApi;

/**
 * Rewrites a Windows path that exceeds MAX_PATH into the extended-length form an external
 * tool can open.
 *
 * `MAX_PATH` is 260 including the terminating NUL, so 259 characters is the longest path the
 * ANSI file APIs accept. Past that a tool reports no error: it opens nothing and succeeds.
 * Measured against MediaInfo 23.11 on a Windows host on 2026-08-17, by generating paths of
 * each length:
 *
 * | path length | `mediainfo --Output=JSON` |
 * |-------------|---------------------------|
 * | 257 to 259  | full media section        |
 * | 260, 261    | `"media": null`, exit 0   |
 *
 * That empty successful answer is what the library saw. Eleven anime files, each 260 to 281
 * characters, logged `MediaInfo output missing media section` and were left with no
 * mediainfo rows, on a scan whose closing sentence said `path_too_long=0`. PHP had already
 * stat'd and edge-hashed every one of them, so nothing upstream noticed.
 *
 * The `\\?\` prefix lifts the limit, and the same measurement confirms which forms work:
 *
 * | argument passed to the tool  | reads the file |
 * |------------------------------|----------------|
 * | `Z:\...`, 281 chars          | no             |
 * | `Z:/...`, forward slashes    | no             |
 * | `\\?\Z:\...`                 | yes            |
 * | `\\?\` with forward slashes  | no             |
 * | `\\?\UNC\server\share\...`   | yes            |
 *
 * Forward slashes matter, because `\\?\` turns off the Win32 path normalization that would
 * accept them, so the separators are flipped as part of the rewrite.
 *
 * The result is for another process's argument list and never for PHP's own file functions.
 * PHP rejects a `\\?\` path, and `stat()`, `is_file()` and `fopen()` all fail on one. Handing
 * one of these strings to a PHP file call turns a working path into a missing file.
 * {@see forPhp()} gives PHP its own spelling.
 *
 * It is also not a path this app stores. A stored path carries one separator convention,
 * under V63, and this form is backslash-only and belongs to the moment of invocation.
 *
 * A short path is returned untouched. The prefix works for one too, which was measured, and
 * leaving the common case byte-identical means this cannot regress a library that never had
 * the problem.
 */
#[ScriptTaskApi('A file call on a Windows path over 260 characters.')]
final class WindowsLongPath
{
    /**
     * The longest path the ANSI Win32 APIs accept, which is MAX_PATH of 260 minus the NUL.
     *
     * A path of exactly this length works, and one character more does not.
     */
    public const int MAX_USABLE_LENGTH = 259;

    /** The device-namespace prefix {@see forPhp()} puts in front of `server/share`. */
    private const string PHP_UNC_PREFIX = '//./UNC/';

    /**
     * The path as an external tool should receive it.
     *
     * @param ?bool $isWindows Carried as a parameter rather than read from the host, so the
     *        Windows behavior stays testable on the Linux deployment and the reverse. Null
     *        asks {@see HostPlatform}. The command factories take it for the same reason.
     */
    public static function forToolArgument(string $path, ?bool $isWindows = null): string
    {
        $isWindows ??= HostPlatform::current()->isWindows();
        if (!$isWindows || $path === '' || strlen($path) <= self::MAX_USABLE_LENGTH) {
            return $path;
        }
        if (str_starts_with($path, '\\\\?\\')) {
            return $path;
        }

        $backslashed = str_replace('/', '\\', $path);

        // A UNC path has its own spelling, where \\server\share becomes
        // \\?\UNC\server\share. The plain prefix on a UNC path is not a valid name and
        // opens nothing.
        if (str_starts_with($backslashed, '\\\\')) {
            return '\\\\?\\UNC\\' . ltrim($backslashed, '\\');
        }

        // Anything that is not drive-letter-absolute, such as a relative path or a stream
        // name, is left alone. `\\?\` requires a fully-qualified path, so prefixing one of
        // those would replace a path that might work with one that does not.
        if (!preg_match('/^[A-Za-z]:\\\\/', $backslashed)) {
            return $path;
        }

        return '\\\\?\\' . $backslashed;
    }

    /**
     * The spelling of a UNC path PHP's own file functions open past MAX_PATH.
     *
     * PHP prefixes a long drive-letter path with `\\?\` itself and opens it, and opens no
     * spelling of a long `\\server\share` path but the device form `//./UNC/server/share`.
     * Measured with the bundled thread-safe PHP 8.5.9 on Windows 11 over SMB, at 261 and 486
     * characters, alike with `LongPathsEnabled` at 0 and at 1. A share's own root opens in no
     * device spelling, and a non-thread-safe 8.5.7 opens it only short of MAX_PATH.
     *
     * | spelling                   | `stat()`, `fopen()`, `opendir()` |
     * |----------------------------|----------------------------------|
     * | `C:/...` or `C:\...`       | open                             |
     * | `//server/share/...`       | fail                             |
     * | `\\?\UNC\server\share\...` | fail                             |
     * | `//./UNC/server/share/...` | open                             |
     *
     * A path within `$limit` bytes, a drive-letter path and a POSIX host are returned as
     * given. A walk passes a limit of 0 for its root, because the paths below it grow.
     */
    public static function forPhp(
        string $path,
        ?bool  $isWindows = null,
        int    $limit = self::MAX_USABLE_LENGTH,
    ): string {
        $isWindows ??= HostPlatform::current()->isWindows();
        if (!$isWindows || strlen($path) <= $limit) {
            return $path;
        }
        $unix = str_replace('\\', '/', $path);
        if (preg_match('#^//(?![.?]/)[^/]#', $unix) !== 1) {
            return $path;
        }

        return self::PHP_UNC_PREFIX . substr($unix, 2);
    }

    /** A path {@see forPhp()} rewrote, back in the spelling the app stores. */
    public static function fromPhp(string $path): string
    {
        return str_starts_with($path, self::PHP_UNC_PREFIX) ? '//' . substr($path, strlen(self::PHP_UNC_PREFIX)) : $path;
    }
}
