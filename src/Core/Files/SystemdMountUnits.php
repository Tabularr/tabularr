<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Utils\PathNormalizer;

/**
 * The mounts systemd `.mount` unit files configure, read from the unit directories as
 * `/etc/fstab` is read, so a share a unit mounts is known before any scan has seen it mounted.
 *
 * Each unit names its mount point in the `Where=` line of its `[Mount]` section. The generator
 * directories under `/run` are not read, because the units there are fstab's lines again. A
 * masked unit links to `/dev/null` and reads as empty, and hides an fstab line of its name too.
 * A host without these directories, such as Windows or a Mac, has none.
 */
final class SystemdMountUnits
{
    /** Where an administrator and the packages put unit files, in systemd's search order. */
    public const array UNIT_DIRECTORIES = [
        '/etc/systemd/system',
        '/run/systemd/system',
        '/usr/local/lib/systemd/system',
        '/usr/lib/systemd/system',
        '/lib/systemd/system',
    ];

    /**
     * Where a masked unit hides an `/etc/fstab` line of the same name: the directories systemd
     * reads before the units its fstab generator writes under `/run/systemd/generator`. A mask
     * in a later directory loses to the line, measured with systemd 257 on 2026-11-11.
     */
    public const array FSTAB_MASK_DIRECTORIES = ['/etc/systemd/system', '/run/systemd/system'];

    /**
     * Every configured mount as `[mount point, type, unit file]`, one per mount point. A unit
     * name is read from the first directory holding it, as systemd's search order decides, so
     * a unit masked in `/etc/systemd/system` hides the packaged unit of that name. The first
     * directory naming a point wins.
     *
     * @param list<string> $directories
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function lines(array $directories = self::UNIT_DIRECTORIES): array
    {
        $lines = [];
        /** @var array<string, true> $names */
        $names = [];
        foreach ($directories as $directory) {
            $units = @glob(rtrim($directory, '/') . '/*.mount');
            foreach (is_array($units) ? $units : [] as $unit) {
                if (isset($names[basename($unit)])) {
                    continue;
                }
                $names[basename($unit)] = true;
                $mount = self::parse($unit);
                if ($mount !== null && !isset($lines[$mount[0]])) {
                    $lines[$mount[0]] = [$mount[0], $mount[1], $unit];
                }
            }
        }

        return array_values($lines);
    }

    /**
     * Whether a unit masks the mount at `$point`: the first file named for it in `$directories`
     * is empty or links to `/dev/null`. systemd then mounts nothing there, though `/etc/fstab`
     * names the point, measured with systemd 257 on 2026-11-11.
     *
     * @param list<string> $directories
     */
    public static function masks(string $point, array $directories = self::FSTAB_MASK_DIRECTORIES): bool
    {
        $name = self::unitNameOf($point);
        foreach ($directories as $directory) {
            $unit = rtrim($directory, '/') . '/' . $name;
            if (is_link($unit) || is_file($unit)) {
                return @file_get_contents($unit) === '';
            }
        }

        return false;
    }

    /**
     * The name systemd gives the mount unit at `$point`, as `systemd-escape --path
     * --suffix=mount` spells it: slashes become dashes, and a byte outside letters, digits,
     * `:`, `_` and `.`, or a leading `.`, becomes `\xNN`.
     */
    public static function unitNameOf(string $point): string
    {
        $parts = array_filter(explode('/', $point), static fn(string $part): bool => $part !== '' && $part !== '.');
        $path = implode('/', $parts);
        if ($path === '') {
            return '-.mount';
        }
        $name = '';
        foreach (str_split($path) as $index => $byte) {
            $name .= match (true) {
                $byte === '/' => '-',
                ($index === 0 && $byte === '.') || preg_match('/[^A-Za-z0-9:_.]/', $byte) === 1 => sprintf('\x%02x', ord($byte)),
                default => $byte,
            };
        }

        return $name . '.mount';
    }

    /**
     * The `Where=` and `Type=` of a unit file's `[Mount]` section, or null for a unit with no
     * absolute mount point, an unreadable one, or a masked one.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function parse(string $unit): ?array
    {
        $contents = @file_get_contents($unit);
        if (!is_string($contents) || $contents === '') {
            return null;
        }

        $section = '';
        $where = '';
        $type = '';
        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || $line[0] === ';') {
                continue;
            }
            if ($line[0] === '[') {
                $section = strtolower($line);
                continue;
            }
            if ($section !== '[mount]' || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = array_map(trim(...), explode('=', $line, 2));
            if ($key === 'Where') {
                $where = $value;
            } elseif ($key === 'Type') {
                $type = strtolower($value);
            }
        }

        return $where !== '' && PathNormalizer::isAbsolute($where) ? [$where, $type] : null;
    }
}
