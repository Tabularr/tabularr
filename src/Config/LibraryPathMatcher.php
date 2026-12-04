<?php

declare(strict_types=1);

namespace App\Config;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Core\Utils\PathNormalizer;

/**
 * Resolves a filesystem path to the configured {@see LibraryPath} that owns it.
 *
 * This is the single implementation of the longest-matching-library-path-prefix rule.
 * Two implementations, with subtly different normalization, let the same query path
 * resolve differently depending on which layer asked. Both
 * {@see \App\Config\Registry\LibraryRegistry::findLibraryPathForPath()} and
 * {@see \App\Library\Paths\TitlePathResolver} now delegate here, so matching
 * semantics live in one place.
 *
 * It is stateless and dependency-free, because the libraries are passed in, so any caller
 * can use it without wiring. It returns the already-built {@see LibraryPath} it selected
 * and never constructs anything.
 */
final class LibraryPathMatcher
{
    /**
     * Return the configured library path with the longest prefix that is an
     * ancestor of (or equal to) $path, or null when the path is not inside any
     * library.
     *
     * The query path is canonical-normalized here through
     * {@see PathNormalizer::normalize()}. A caller that must also resolve a Windows-mount
     * drive letter, such as a `z:` query path from a Windows client, passes a path already
     * run through {@see \App\Core\Utils\MountMapResolver::resolveForMatch()}. That
     * normalize is idempotent, so normalizing twice is harmless.
     *
     * Ownership is a filesystem-identity question rather than a byte-wise one, so the
     * prefix test is {@see PathNormalizer::isAncestorOrEqualOnDisk()}. It case-folds on a
     * case-insensitive filesystem, meaning Windows and macOS, and does not on Linux, where two
     * spellings really are two directories. The case-sensitive
     * {@see PathNormalizer::isDescendantOrSelf()} makes a query path that has been through
     * `realpath()` on Windows, giving '\\VBOXSVR\Z_DRIVE\…' for a library configured as
     * '//Vboxsvr/z_drive/…', match no library at all. Config already treats these as one
     * path, because {@see \App\Config\Loading\ConfigNormalizer} rejects a duplicate
     * library path on a `strtolower()` key, so this is the matcher applying the rule the
     * rest of config applies.
     *
     * The {@see LibraryPath} handed back carries the configured spelling, which is what
     * makes it safe to rebuild a path on top of it.
     * {@see \App\Library\Paths\TitlePathResolver} does that. Whichever spelling was
     * asked about, the answer is expressed in the one config uses.
     *
     * @param iterable<Library> $libraries
     */
    public static function match(iterable $libraries, string $path): ?LibraryPath
    {
        $normalizedPath = PathNormalizer::normalize($path);
        if ($normalizedPath === '') {
            return null;
        }

        $bestMatch = null;
        $bestLength = -1;

        foreach ($libraries as $library) {
            foreach ($library->paths as $candidate) {
                $candidatePath = $candidate->path;
                if ($candidatePath === '') {
                    continue;
                }

                if (!PathNormalizer::isAncestorOrEqualOnDisk($candidatePath, $normalizedPath)) {
                    continue;
                }

                $candidateLength = strlen($candidatePath);
                if ($candidateLength <= $bestLength) {
                    continue;
                }

                $bestMatch = $candidate;
                $bestLength = $candidateLength;
            }
        }

        return $bestMatch;
    }
}
