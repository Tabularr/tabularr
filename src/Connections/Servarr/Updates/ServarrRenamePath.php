<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Updates;

/** Applies path rules shared by Servarr file and folder renames. */
final class ServarrRenamePath
{
    /** Removes consecutive copies of the same parenthesized release year. */
    public static function removeRepeatingYear(string $value): string
    {
        $result = preg_replace('/\s*\((\d{4})\)(?:\s*\(\1\))+/', ' ($1)', $value);
        return $result === null ? $value : $result;
    }

    /**
     * The suggested path with its parts joined by `/`, or null when it does not stay inside
     * the title folder. `$windows` says whether the path belongs to a Windows system, where either
     * slash separates a part. On any other system only `/` does, because a backslash is a
     * character a name there may hold, so a folder such as `AC\DC` stays one name. An absolute
     * path, a Windows drive or share, an empty part, `.`, `..` and a control character each
     * refuse it.
     */
    public static function insideTitleFolder(string $suggested, bool $windows): ?string
    {
        if ($suggested === '' || preg_match($windows ? '#^(?:[\\\\/]|[A-Za-z]:)#' : '#^/#', $suggested) === 1) {
            return null;
        }
        $parts = $windows ? preg_split('#[\\\\/]#', $suggested) : explode('/', $suggested);
        if ($parts === false) {
            return null;
        }
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..' || preg_match('/[\x00-\x1F\x7F]/', $part) === 1) {
                return null;
            }
        }

        return implode('/', $parts);
    }

    /**
     * Whether a suggested title folder is one folder name that stays beside the current one, read
     * as {@see insideTitleFolder()} reads a path of a Windows system or of another one.
     */
    public static function isPlainFolderName(string $folder, bool $windows): bool
    {
        return !str_contains($folder, '/') && self::insideTitleFolder($folder, $windows) === $folder;
    }

    /**
     * Matches a preview path to the file or directory selected for renaming.
     *
     * A media manager on Windows separates with `\`, which Linux reads as part of a name. A path
     * with no `/` in it is therefore read both ways, so its file is found on either system.
     */
    public static function pathMatchesFilter(string $currentRelativePath, string $targetPath): bool
    {
        return $currentRelativePath === $targetPath
            || basename($currentRelativePath) === basename($targetPath)
            || str_contains($currentRelativePath, $targetPath)
            || (!str_contains($currentRelativePath, '/')
                && substr((string) strrchr('\\' . $currentRelativePath, '\\'), 1) === basename($targetPath));
    }
}
