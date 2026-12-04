<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Utils\PathNormalizer;

/**
 * The other path of a folder that a bind mount shows a second time, read from
 * `/proc/self/mountinfo`, whose fourth field is the folder of its filesystem a mount shows.
 *
 * A bind mount of `/media/TV/Show` on `/media/TV/Mirror` lists `/media/TV/Mirror` with the root
 * `/media/TV/Show` relative to the filesystem another line mounts with the root `/`. A host
 * without the file, such as Windows or a Mac, has no bind mounts to answer. Nothing is cached,
 * because a mount can appear under a long-lived worker.
 */
final class BindMounts
{
    /** The Linux mount table with each mount's root. A fixture path under test. */
    public const string DEFAULT_MOUNTINFO_PATH = '/proc/self/mountinfo';

    public function __construct(private readonly string $mountInfoPath = self::DEFAULT_MOUNTINFO_PATH) {}

    /**
     * The path of `$path` through the mount that shows the most of its filesystem, when the
     * deepest mount holding `$path` is a bind mount of a folder inside it, or null.
     */
    public function otherPathOf(string $path): ?string
    {
        $path = PathNormalizer::normalize($path);
        $mounts = $this->mounts();
        $holder = null;
        foreach ($mounts as $mount) {
            if (self::holds($mount['point'], $path)
                && ($holder === null || strlen($mount['point']) > strlen($holder['point']))) {
                $holder = $mount;
            }
        }
        if ($holder === null || $holder['root'] === '') {
            return null;
        }
        $source = null;
        foreach ($mounts as $mount) {
            if ($mount['device'] !== $holder['device'] || $mount['point'] === $holder['point']
                || !self::holds($mount['root'], $holder['root'])
                || ($source !== null && strlen($mount['root']) >= strlen($source['root']))) {
                continue;
            }
            $source = $mount;
        }
        if ($source === null) {
            return null;
        }
        $inside = substr($holder['root'], strlen($source['root'])) . substr($path, strlen($holder['point']));
        $other = PathNormalizer::normalize($source['point'] . $inside);

        return $other === $path ? null : $other;
    }

    /** Whether `$path` is `$folder` or inside it, where an empty folder is the whole filesystem, as `normalize('/')` answers. */
    private static function holds(string $folder, string $path): bool
    {
        return $folder === '' || PathNormalizer::isAncestorOrEqualOnDisk($folder, $path);
    }

    /** @return list<array{device: string, root: string, point: string}> */
    private function mounts(): array
    {
        $contents = @file_get_contents($this->mountInfoPath);
        if (!is_string($contents) || $contents === '') {
            return [];
        }
        $mounts = [];
        foreach (explode("\n", $contents) as $line) {
            // id parent major:minor root mount-point options ... - type source super-options
            $fields = explode(' ', trim($line));
            if (count($fields) < 5) {
                continue;
            }
            $mounts[] = [
                'device' => $fields[2],
                'root'   => PathNormalizer::normalize(self::unescape($fields[3])),
                'point'  => PathNormalizer::normalize(self::unescape($fields[4])),
            ];
        }

        return $mounts;
    }

    /** The kernel writes a space, a tab, a newline, and a backslash in a path as octal escapes. */
    private static function unescape(string $field): string
    {
        return (string) preg_replace_callback('/\\\\([0-7]{3})/', static fn(array $m): string => chr(((int) octdec($m[1])) & 0xFF), $field);
    }
}
