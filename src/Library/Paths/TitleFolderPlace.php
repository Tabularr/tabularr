<?php

declare(strict_types=1);

namespace App\Library\Paths;

use App\Core\Utils\PathNormalizer;

/**
 * Where a file sits against its library's title folders, which a task that renames or moves a
 * title folder asks before it treats the file's title path as a folder.
 *
 * {@see TitlePathResolver::getTitlePath()} gives a file that sits directly in a library's folder,
 * or in a folder of it above the level of its title folders, the file's own path as its title path,
 * because the file is a title of its own there. Such a file is in no title folder, so a task that
 * renamed its title path would rename the file as a folder and fail.
 */
enum TitleFolderPlace
{
    /** The file sits inside a title folder. */
    case InTitleFolder;

    /** The file sits directly in a library's folder, in no title folder. */
    case InLibraryFolder;

    /** The file sits in a folder of a library above the level of its title folders, as in a library whose title folders are two levels down. */
    case AboveTitleFolders;

    /** No library holds the file. */
    case OutsideLibraries;

    public static function of(TitlePathResolver $paths, string $file): self
    {
        return self::ofTitlePath($paths, $file, $paths->getTitlePath($file));
    }

    /** The same, for a caller that has read the file's title path already. */
    public static function ofTitlePath(TitlePathResolver $paths, string $file, string $titlePath): self
    {
        if ($titlePath === '') {
            return self::OutsideLibraries;
        }
        if (!PathNormalizer::equalsOnDisk(PathNormalizer::normalize($titlePath), PathNormalizer::normalize($file))) {
            return self::InTitleFolder;
        }

        return str_contains($paths->getTitlePathBelowRoot($file), '/') ? self::AboveTitleFolders : self::InLibraryFolder;
    }

    /**
     * The title folder that holds the file, or '' when the file sits in no title folder.
     */
    public static function titleFolderOf(TitlePathResolver $paths, string $file): string
    {
        $titlePath = $paths->getTitlePath($file);

        return self::ofTitlePath($paths, $file, $titlePath) === self::InTitleFolder ? $titlePath : '';
    }
}
