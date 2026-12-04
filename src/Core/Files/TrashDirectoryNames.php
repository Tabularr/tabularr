<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Utils\PathNormalizer;

/** Names trash directories and keeps archived files outside media extension lists. */
final class TrashDirectoryNames
{
    public const string DIRECTORY = '.trash';
    public const string SUFFIX = '.trashed';

    /** True when any path segment is the trash directory. */
    public static function isInsideTrash(string $path): bool
    {
        return in_array(self::DIRECTORY, explode('/', PathNormalizer::toUnix($path)), true);
    }

    /** True when the final path segment is the trash directory. */
    public static function isTrashDirectory(string $path): bool
    {
        return basename(PathNormalizer::normalize($path)) === self::DIRECTORY;
    }

    /**
     * True when the path names a trashed copy. A copy keeps its suffix in a Trash Directory of any
     * name, and in one the setting no longer names.
     */
    public static function isTrashedCopy(string $path): bool
    {
        return str_ends_with($path, self::SUFFIX);
    }

    public static function withSuffix(string $name): string
    {
        return str_ends_with($name, self::SUFFIX) ? $name : $name . self::SUFFIX;
    }

    public static function withoutSuffix(string $name): string
    {
        return str_ends_with($name, self::SUFFIX) ? substr($name, 0, -strlen(self::SUFFIX)) : $name;
    }

    public static function extensionOf(string $path): string
    {
        return strtolower(pathinfo(self::withoutSuffix($path), PATHINFO_EXTENSION));
    }
}
