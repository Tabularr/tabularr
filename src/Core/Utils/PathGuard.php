<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * Refuses a path that lies outside the directories registered as library paths.
 *
 * This is the one containment rule in the app, and every check that a path a request named
 * is in the library resolves to a call here. {@see \App\Library\Access\LibraryPathGuard} is
 * the service that knows what the roots are; this is the comparison itself.
 *
 * A path is allowed when it equals a library path, or sits underneath one, after `.` and
 * `..` are read out of it.
 */
class PathGuard
{
    /**
     * Returns true when $path equals, or is inside, at least one of the configured library
     * paths.
     *
     * Two things it does that a prefix test on the raw strings does not, and both were
     * bugs before they were rules.
     *
     * `..` is read out of both sides first. Without that,
     * `/media/Movies/../../Windows/System32` starts with `/media/Movies/` and was admitted
     * as a path inside the library, which is the whole of what this function exists to
     * refuse. {@see PathNormalizer::normalize()} does not collapse traversal, because a
     * stored path is compared byte-wise and must not be rewritten, so the collapse is
     * explicit here.
     *
     * The comparison is case-folded where the filesystem is, through
     * {@see PathNormalizer::isAncestorOrEqualOnDisk()}. On Windows `C:/MEDIA/Movies` and
     * `C:/media/Movies` are one directory, and a byte-wise compare refused a path the user
     * reached by typing it differently from the way the library was configured.
     *
     * It does not resolve symlinks, which would need the filesystem, and the paths this is
     * asked about arrive by the thousand from a task launch. A `realpath()` apiece against
     * an unreachable share blocks for seconds each and a failed stat is not cached, so the
     * check meant to refuse a path becomes the thing that wedges the app. A link inside a
     * library root pointing out of it therefore reads as inside, which needs write access to
     * a library root, and whoever has that can put a file there directly.
     *
     * A path with a NUL byte names no file on any filesystem, so it is never inside.
     *
     * It fails closed on an empty list: with no library configured nothing is in the
     * library. A root that reads as `/`, in any spelling such as `/media/..` or a space before
     * the slash, is skipped, so no library path admits the whole disk.
     *
     * @param string $path The path to validate.
     * @param string[] $libraryPaths All active library root paths from the database.
     */
    public static function isAllowed(string $path, array $libraryPaths): bool
    {
        $candidate = PathNormalizer::collapseTraversal($path);
        if ($candidate === '' || str_contains($path, "\0")) {
            return false;
        }

        foreach ($libraryPaths as $libPath) {
            if (PathNormalizer::namesNoFolder((string) $libPath)) {
                continue;
            }
            if (PathNormalizer::isAncestorOrEqualOnDisk(PathNormalizer::collapseTraversal((string) $libPath), $candidate)) {
                return true;
            }
        }

        return false;
    }
}
