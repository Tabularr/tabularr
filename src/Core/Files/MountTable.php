<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Utils\PathNormalizer;

/**
 * `/proc/self/mounts`, parsed and asked which mount carries a path and what type it is. A
 * table given a listing reads the BSD `mount` listing instead when the file gives nothing,
 * which is how a Mac, with no such file, gets one.
 *
 * Both questions need the same parse and the same longest-prefix walk, and the readers are
 * {@see \App\Core\Diagnostics\FilesystemTypeReader} and {@see DeviceIdentity}. The second
 * needs it because two bind mounts of one host filesystem report the same `st_dev` and
 * still fail `rename()` with `EXDEV`. That is the ordinary Docker shape whenever `/data`
 * and the media mount come from one host disk, and a trash root on a second bind mount is
 * the same thing again. On `st_dev` alone the engine takes the rename rung and PHP
 * performs an unverified copy on the trash hop.
 *
 * The table is namespace-local, which is what is wanted: inside a container it lists the
 * mounts that container can see, and that is the view `rename()` is judged against.
 *
 * The class depends on nothing beyond {@see PathNormalizer}, because `bin/provision.php`
 * reaches it through `FilesystemTypeReader` on a bare bundle, before any php.ini or
 * container exists. Nothing here is more than string handling over one file.
 *
 * Nothing is cached. A worker can be alive for days and a mount can appear under it.
 */
final class MountTable
{
    /** The Linux mount table. A fixture path under test. */
    public const string DEFAULT_MOUNTS_PATH = '/proc/self/mounts';

    /** @param (\Closure(): string)|null $listing The output of `mount`, such as {@see MacMountListing} answers. */
    public function __construct(
        private readonly string $mountsPath = self::DEFAULT_MOUNTS_PATH,
        private readonly ?\Closure $listing = null,
    ) {}

    /**
     * The mount table as `[mount point, type, source]` triples, in file order.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public function lines(): array
    {
        return array_map(static fn(array $line): array => [$line[0], $line[1], $line[2]], $this->linesWithOptions());
    }

    /**
     * The mount table as `[mount point, type, source, options]`, in file order. The options are
     * the fourth field split at its commas, such as `rw`, `vers=3.1.1`, and `serverino`. A line
     * of a BSD `mount` listing has none.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: list<string>}>
     */
    private function linesWithOptions(): array
    {
        $contents = @file_get_contents($this->mountsPath);
        if (!is_string($contents) || $contents === '') {
            return $this->listing === null ? [] : array_map(
                static fn(array $line): array => [$line[0], $line[1], $line[2], []],
                self::listingLines(($this->listing)()),
            );
        }

        $lines = [];
        foreach (explode("\n", $contents) as $line) {
            // device mountpoint type options dump pass. A `#` line is an fstab comment, which
            // can hold a whole commented-out entry.
            $fields = preg_split('/\s+/', trim($line)) ?: [];
            if (count($fields) < 3 || str_starts_with($fields[0], '#')) {
                continue;
            }
            $options = isset($fields[3]) ? array_values(array_filter(explode(',', $fields[3]), static fn(string $option): bool => $option !== '')) : [];
            $lines[] = [$this->unescape($fields[1]), strtolower($fields[2]), $this->unescape($fields[0]), $options];
        }

        return $lines;
    }

    /**
     * The `[mount point, type, source]` triples of a BSD `mount` listing, in listing order.
     *
     * A line reads `//me@nas/films on /Users/me/Films/nas (smbfs, nodev, nosuid, mounted by me)`,
     * and the listing escapes nothing. A line splits at its first ` on ` and its last ` (`, so a
     * mount point may hold either, and a source holding ` on ` is read wrongly.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function listingLines(string $listing): array
    {
        $lines = [];
        foreach (explode("\n", $listing) as $line) {
            $line = rtrim($line, "\r");
            $on = strpos($line, ' on ');
            $options = strrpos($line, ' (');
            if (!str_ends_with($line, ')') || $on === false || $options === false || $options <= $on + 4) {
                continue;
            }
            $type = strtolower(trim(explode(',', substr($line, $options + 2, -1))[0]));
            if ($type === '') {
                continue;
            }
            $lines[] = [substr($line, $on + 4, $options - $on - 4), $type, substr($line, 0, $on)];
        }

        return $lines;
    }

    /**
     * The mount point that carries `$path`, as the mount table spells it, or null when no
     * line covers it. An unreadable mounts file and a platform that has none both answer
     * null.
     *
     * The spelling is the table's rather than a normalized one, because `PathNormalizer`
     * strips the trailing slash and the root mount would come back as the empty string.
     * Two paths under one mount get the same line and so the same string. The value is an
     * identity and not a path to join onto.
     *
     * The longest prefix wins. `/` matches every path, so taking the first match would
     * report the root filesystem for a directory on a share mounted three levels down. The
     * comparison is on whole path segments, so `/mnt/data` never matches `/mnt/database`.
     * Of several lines on one mount point the last wins, because the last mount covers the
     * ones before it, as a share covers the `autofs` line of the automount it mounts on.
     */
    public function mountPointFor(string $path): ?string
    {
        $line = $this->lineFor($path);

        return $line === null ? null : $line[0];
    }

    /**
     * The `[mount point, type, source]` of the mount that carries `$path`, or null. The source
     * is the device or share the table names, such as `/dev/sda1` or `//server/share`.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    public function entryFor(string $path): ?array
    {
        return $this->lineFor($path);
    }

    /**
     * The `[mount point, type, source, options]` of the mount that carries `$path`, or null. The
     * table is read before the path is resolved, so a host without a mount table, such as
     * Windows, answers null without resolving anything.
     *
     * @return array{0: string, 1: string, 2: string, 3: list<string>}|null
     */
    public function entryWithOptionsFor(string $path): ?array
    {
        if (PathNormalizer::isBlank($path)) {
            return null;
        }
        $lines = $this->linesWithOptions();
        if ($lines === []) {
            return null;
        }

        return self::bestLine($lines, self::resolvedPath($path));
    }

    /** The filesystem type of the mount that carries `$path`, lowercased, or null. */
    public function typeFor(string $path): ?string
    {
        $line = $this->lineFor($path);

        return $line === null ? null : $line[1];
    }

    /**
     * The mount point covering `$path`, chosen from lines the caller already holds.
     *
     * It reads no file and resolves no symlink, so a caller deciding whether a path is
     * worth probing may ask about a path whose mount is hung. {@see mountPointFor()} does
     * both, and both block for that mount's timeout on such a path.
     *
     * @param list<array{0: string, 1: string, 2: string}> $lines From {@see lines()}.
     */
    public static function mountPointIn(array $lines, string $path): ?string
    {
        if (PathNormalizer::isBlank($path)) {
            return null;
        }
        $line = self::bestLine($lines, PathNormalizer::normalize($path));

        return $line === null ? null : $line[0];
    }

    /**
     * The `[mount point, type, source]` covering `$path`, chosen from lines the caller already
     * holds. Like {@see mountPointIn()} it reads no file and resolves no symlink.
     *
     * @param list<array{0: string, 1: string, 2: string}> $lines From {@see lines()}.
     * @return array{0: string, 1: string, 2: string}|null
     */
    public static function entryIn(array $lines, string $path): ?array
    {
        if (PathNormalizer::isBlank($path)) {
            return null;
        }

        return self::bestLine($lines, PathNormalizer::normalize($path));
    }

    /**
     * The line of the mount that carries `$path`, or null for a blank path or none.
     *
     * A blank path is refused here, because its canonical form is the empty string, which is
     * also how the root `/` reads once its trailing slash is gone.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    private function lineFor(string $path): ?array
    {
        if (PathNormalizer::isBlank($path)) {
            return null;
        }

        return self::bestLine($this->lines(), self::resolvedPath($path));
    }

    /**
     * The path in the canonical comparable form, resolved through symlinks first.
     *
     * Without resolution a symlinked directory is matched against the mount that holds the
     * link rather than the one that holds its target, and the question is which filesystem
     * the bytes will live on. An unresolvable path is used as written, which is right for a
     * directory that does not exist yet. The root is the empty string in this form, and it is
     * not resolved, because `realpath('/')` on Windows names the current drive.
     */
    public static function resolvedPath(string $path): string
    {
        if (PathNormalizer::normalize($path) === '') {
            return '';
        }
        $resolved = PathNormalizer::resolveReal($path);

        return PathNormalizer::normalize($resolved === false ? $path : $resolved);
    }

    /**
     * The line whose mount point is the longest one covering `$target`, or null for none. Of
     * several lines on that mount point the last one wins, because it is the mount in use.
     *
     * @template TLine of array{0: string, 1: string, 2: string}
     * @param list<TLine> $lines
     * @param string $target An already-canonical path, where the empty string is the root.
     * @return TLine|null
     */
    private static function bestLine(array $lines, string $target): ?array
    {
        $best = null;
        $bestLength = -1;
        foreach ($lines as $line) {
            if (!PathNormalizer::isAncestorOrEqualOnDisk($line[0], $target)) {
                continue;
            }
            $length = strlen(PathNormalizer::normalize($line[0]));
            if ($length >= $bestLength) {
                $best = $line;
                $bestLength = $length;
            }
        }

        return $best;
    }

    /**
     * The kernel's octal escaping for the characters that would otherwise break the field
     * split: space as `\040`, tab, newline and backslash itself.
     */
    private function unescape(string $field): string
    {
        return (string) preg_replace_callback(
            '/\\\\(\d{3})/',
            static fn(array $m): string => chr(max(0, min(255, (int) octdec($m[1])))),
            $field,
        );
    }
}
