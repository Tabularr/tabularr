<?php

declare(strict_types=1);

namespace App\Config;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Core\Files\FolderListing;
use App\Core\Files\SameFileOnDisk;
use App\Core\Platform\HostPlatform;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;

/**
 * The one spelling a scan is allowed to give a path it is about to store or scope by.
 *
 * The rule is the configured casing down to the library root and the filesystem's own
 * casing below it.
 *
 * A library configured `//Vboxsvr/z_drive/Videos/Anime` whose share answers to
 * `\\VBOXSVR\Z_DRIVE\…` stores `//Vboxsvr/z_drive/Videos/Anime/Your Name. (2016)/…`, using
 * config's spelling for the part config named and the disk's for the part it did not.
 *
 * A rule is needed because paths in this app are compared byte-wise wherever it counts.
 * {@see PathNormalizer::normalize()} is case-preserving, because a stored `title_path` is a
 * natural key, and {@see PathNormalizer::prefixRange()}, the index-friendly
 * under-this-directory range every scoped query is built on, is case-sensitive by
 * construction. Two spellings of one directory are therefore two different directories to
 * SQL, and a scan that walks under one spelling while its rows were stored under the other
 * finds nothing and re-inserts everything.
 *
 * {@see PathNormalizer::resolveReal()} covers half of that by refusing to let `realpath()`
 * re-case a path, so the caller's spelling wins whenever realpath hands back the same file
 * on disk. That is right when the caller is config, because a library-wide scan walks the
 * configured paths and its rows land in the configured spelling, and wrong the moment the
 * caller is a user. `target_paths` also arrive from the media table's path-scan box, the
 * API, the webhook and `--dir`. Paste a path out of Explorer on the VM install above and
 * the walk root is `\\VBOXSVR\Z_DRIVE\…`, every scoped lookup misses the rows stored
 * under `//Vboxsvr/z_drive/…`, and every file already in the library is inserted a second
 * time. Those duplicate live rows survive the start-of-scan dedupe too, because it groups
 * on the exact string. Without `resolveReal()` this cannot happen: realpath's re-casing is
 * wrong, and it is wrong identically everywhere, so the install stays self-consistent.
 *
 * Caller casing therefore wins only when the caller is config. Whenever a configured
 * library owns the path, config's spelling of its own root is the authority, and this is
 * the single place that says so.
 *
 * There is one separator convention, and it is the forward slash. The answer is always
 * passed through {@see PathNormalizer::normalize()}, giving forward slashes throughout,
 * which is what the database stores and what every scoped query is built on through
 * {@see PathNormalizer::prefixRange()}. It is therefore not a byte-for-byte drop-in for
 * `realpath()`. It resolves like one and hands back the app's comparable form.
 *
 * That is safe to pass straight to a filesystem call. PHP on Windows accepts `/` in every
 * filesystem function, forward-slashed UNC roots such as `//host/share/…` included, and
 * {@see \App\Library\Scanner\FileSearch} hands this value to `RecursiveDirectoryIterator` as the
 * walk root for that reason.
 *
 * Returning native separators makes the storage uneven. A walk joins its children onto
 * whatever root it was handed, so the separator sits wherever the root ended, giving
 * `…\Anime/Show/ep.mkv` from a library scan and `…\Anime\Show/ep.mkv` from a subfolder
 * scan. Anchoring the native part to the library root makes every depth agree and leaves
 * the stored bytes unable to match a forward-slashed SQL range, so on Windows a scoped
 * scan's live snapshot comes back empty and every file takes the slow path.
 * This returns the one convention the stored rows use. See
 * docs/PATHS.md "The stored form".
 *
 * A path reached through a symbolic link or a junction keeps the link's spelling when no
 * library owns the link's target, because the walk stores the files below such a link under
 * the link's path. A target a library owns takes that library's spelling, so a folder
 * reachable both ways has one stored path. See docs/LIBRARY_SCAN_CONTRACT.md "A linked folder
 * is walked under one path".
 *
 * It does not touch case beyond the library-root rule above. Re-casing the paths of an
 * install that already has rows makes the scan see its whole library as unowned files at
 * unrecognized paths, walking 942 and indexing 0. See
 * {@see PathNormalizer::resolveReal()}.
 *
 * It is stateless and dependency-free. The libraries are passed in, the same way
 * {@see LibraryPathMatcher} takes them, so any caller can use it without wiring.
 */
final class LibraryPathSpelling
{
    /**
     * Resolve $path and spell the result the way the scan must store and scope it.
     *
     * It resolves as `realpath()` does, covering symlinks, `..` and a relative root, and
     * answers `false` on the same input, which is a path that is not on disk. A path below a
     * link to outside every library keeps the link's spelling, as {@see resolvedKeepingLinks()}
     * says. It returns the app's canonical comparable form rather than realpath's native one.
     * See the class docblock.
     *
     * The prefix swap {@see respell()} performs is byte-safe.
     * {@see PathNormalizer::isAncestorOrEqualOnDisk()} decides ownership and the cut is
     * verified on the unfolded strings, so no offset depends on the fold preserving length.
     *
     * @param iterable<Library> $libraries iterated at most once
     * @return string|false false if and only if `realpath()` fails
     */
    public static function canonicalize(iterable $libraries, string $path): string|false
    {
        $resolved = PathNormalizer::resolveReal($path);
        if ($resolved === false) {
            return false;
        }

        // Read once, because the link rule asks the list a second question.
        $libraries = is_array($libraries) ? $libraries : iterator_to_array($libraries, false);
        $owner = LibraryPathMatcher::match($libraries, $resolved);
        if ($owner === null) {
            // A path below a link to outside every library keeps the link's spelling. Any
            // other unowned path keeps the caller's spelling, which is
            // {@see PathNormalizer::resolveReal()}'s rule unchanged. A scan never stores an
            // unowned path, because the pipeline refuses it.
            return self::linkedSpelling($libraries, $path) ?? PathNormalizer::normalize($resolved);
        }

        // This takes realpath()'s own answer rather than the caller's. Below the library
        // root the filesystem is the authority, and starting from its spelling is what
        // corrects a subcomponent the caller also miscased. It cannot be false, because
        // resolveReal() just succeeded on this same path. respellOwnedPath() then puts the
        // configured casing back on the part config named and normalizes throughout.
        return self::respellOwnedPath($owner, (string) PathNormalizer::realpathAnyLength($path));
    }

    /**
     * $resolved, the answer `resolveReal()` gave for $path, normalized, or the link's spelling
     * of $path when no library owns $resolved and one owns $path as written.
     *
     * @param iterable<Library> $libraries iterated at most once
     */
    public static function resolvedKeepingLinks(iterable $libraries, string $path, string $resolved): string
    {
        $libraries = is_array($libraries) ? $libraries : iterator_to_array($libraries, false);
        if (LibraryPathMatcher::match($libraries, $resolved) !== null) {
            return PathNormalizer::normalize($resolved);
        }

        return self::linkedSpelling($libraries, $path) ?? PathNormalizer::normalize($resolved);
    }

    /**
     * $path in the spelling of the library that owns it as written, or null when none does.
     *
     * A caller asks only when no library owns the resolved path, so $path reaches its target
     * through a link. A path holding `..` answers null, because it is resolved physically.
     *
     * @param array<Library> $libraries
     */
    private static function linkedSpelling(array $libraries, string $path): ?string
    {
        $normalized = PathNormalizer::normalize($path);
        if (in_array('..', explode('/', $normalized), true)) {
            return null;
        }

        $lexical = PathNormalizer::collapseTraversal($normalized);
        $owner = LibraryPathMatcher::match($libraries, $lexical);
        if ($owner === null) {
            return null;
        }

        return self::respellOwnedPath($owner, self::diskSpelling(PathNormalizer::normalize($owner->path), $lexical));
    }

    /**
     * $lexical with each component below $root in the casing the disk holds, on Windows.
     *
     * `realpath()` gives the casing of a plain component, and the parent's listing gives a
     * link's own name, because `realpath()` answers with the target's. A POSIX host is
     * case-sensitive, so a path that exists there is already in the disk's spelling.
     */
    private static function diskSpelling(string $root, string $lexical): string
    {
        $length = strlen($root);
        if (!HostPlatform::current()->isWindows()
            || strlen($lexical) <= $length
            || !PathNormalizer::equalsOnDisk(substr($lexical, 0, $length), $root)) {
            return $lexical;
        }

        $spelled = substr($lexical, 0, $length);
        // A drive root normalizes to `C:`, which `realpath()` reads as that drive's
        // current directory.
        $parentReal = PathNormalizer::realpathAnyLength(preg_match('#^[A-Za-z]:$#', $spelled) === 1 ? $spelled . '/' : $spelled);
        foreach (explode('/', ltrim(substr($lexical, $length), '/')) as $name) {
            $real = $parentReal === false ? false : PathNormalizer::realpathAnyLength(PathNormalizer::join($spelled, $name));
            if ($real !== false) {
                $name = PathNormalizer::equalsOnDisk($real, PathNormalizer::join($parentReal, $name))
                    ? self::lastComponent($real)
                    : self::entryNameOnDisk($spelled, $name);
            }
            $spelled = PathNormalizer::join($spelled, $name);
            $parentReal = $real;
        }

        return $spelled;
    }

    private static function lastComponent(string $path): string
    {
        $normalized = PathNormalizer::normalize($path);
        $slash = strrpos($normalized, '/');

        return $slash === false ? $normalized : substr($normalized, $slash + 1);
    }

    /** The entry of $directory that is $name on disk, in the disk's casing, or $name when none is. */
    private static function entryNameOnDisk(string $directory, string $name): string
    {
        $entries = @FolderListing::scan(WindowsLongPath::forPhp($directory));
        foreach ($entries === false ? [] : $entries as $entry) {
            if (PathNormalizer::equalsOnDisk($entry, $name)) {
                return $entry;
            }
        }

        return $name;
    }

    /**
     * The prefix rule alone, with no filesystem access: give $path the configured spelling
     * of whichever library owns it, and leave everything below untouched.
     *
     * It serves a path that is not on disk, which {@see canonicalize()} can only answer
     * `false` for and which a scan scope legitimately contains, because passing `--file`
     * for a vanished file is how a single row gets soft-deleted. That soft-delete is
     * matched against stored paths, so the entry has to be spelled the way the row is.
     *
     * It returns the canonical comparable form from {@see PathNormalizer::normalize()}, the
     * same convention {@see canonicalize()} answers in. That is also why a path not
     * describing this host survives intact: normalizing `/mnt/user/media/gone.mkv` leaves
     * it alone, while turning it into a Windows path because the process happens to run on
     * Windows would invent a path that never existed anywhere.
     *
     * @param iterable<Library> $libraries iterated at most once
     */
    public static function respell(iterable $libraries, string $path): string
    {
        $normalized = PathNormalizer::normalize($path);
        $owner = LibraryPathMatcher::match($libraries, $normalized);
        if ($owner === null) {
            return $normalized;
        }

        return self::respellOwnedPath($owner, $normalized);
    }

    /**
     * The prefix rule over plain root paths: $path normalized and given the spelling of the
     * longest of $roots that owns it, or null when none does. It touches no filesystem.
     *
     * @param iterable<string> $roots configured library paths
     */
    public static function respellUnderRoots(iterable $roots, string $path): ?string
    {
        $normalized = PathNormalizer::normalize($path);
        $owner = null;
        foreach ($roots as $root) {
            $root = PathNormalizer::normalize($root);
            if ($root !== ''
                && strlen($root) > strlen($owner ?? '')
                && PathNormalizer::isAncestorOrEqualOnDisk($root, $normalized)) {
                $owner = $root;
            }
        }

        return $owner === null ? null : self::respellPrefix($owner, $normalized);
    }

    /**
     * $folder, which $owner holds, spelled as a scan stored its rows: config's root, then each
     * component as the parent entry that answers to it, its own bytes first. Windows and macOS
     * match names in any case, and macOS in any Unicode form, but the rows sort by bytes. A
     * Linux disk can match names in any case too, as an ext4 casefold folder, a CIFS share, and
     * an NTFS disk mounted there do, so on Linux a component the listing holds in no exact
     * spelling takes the entry that matches it apart from letter case, from the same listing
     * and with no second look at the disk. A component no single entry answers to keeps $folder
     * as named, and a walk finds nothing there either.
     *
     * The library's own folder is compared as the host compares names, so on Linux a caller finds
     * the library of a folder that names it in another case with {@see storedFolderInOtherCase()}.
     *
     * @param array<string, list<string>|false> $listings each directory's entries, which a caller
     *        spelling several folders passes to every call so a shared parent is listed once
     */
    public static function storedFolder(LibraryPath $owner, string $folder, ?HostPlatform $platform = null, array &$listings = []): string
    {
        $platform ??= HostPlatform::current();
        $named = PathNormalizer::normalize($folder);
        $root = PathNormalizer::normalize($owner->path);
        $rootParts = explode('/', $root);
        $parts = explode('/', $named);
        if (count($parts) < count($rootParts)) {
            return $named;
        }
        foreach ($rootParts as $index => $rootPart) {
            if (PathNormalizer::onDiskKey($rootPart, $platform) !== PathNormalizer::onDiskKey($parts[$index], $platform)) {
                return $named;
            }
        }

        $spelled = $root;
        foreach (array_slice($parts, count($rootParts)) as $name) {
            $entry = self::storedEntryName($spelled, $name, $platform, $listings);
            if ($entry === null) {
                return $named;
            }
            $spelled = PathNormalizer::join($spelled, $entry);
        }

        return $spelled;
    }

    /**
     * {@see storedFolder()} of a folder that no library owns as it is spelled, or $folder as named.
     *
     * On a Linux disk that matches names in any case, a folder can name the library's own folder in
     * another case. A library whose folder matches apart from letter case holds it when the disk
     * says that both spellings name one folder.
     *
     * @param list<Library> $libraries
     * @param array<string, list<string>|false> $listings as {@see storedFolder()} takes them
     */
    public static function storedFolderInOtherCase(array $libraries, string $folder, array &$listings = []): string
    {
        if (HostPlatform::current()->hasCaseInsensitiveNames()) {
            return $folder;
        }

        $named = PathNormalizer::normalize($folder);
        $found = null;
        $start = '';
        foreach ($libraries as $library) {
            foreach ($library->paths as $candidate) {
                $root = PathNormalizer::normalize($candidate->path);
                $prefix = SameFileOnDisk::prefixAsDeepAs($root, $named);
                if ($prefix !== null
                    && strlen($root) > strlen($start)
                    && PathNormalizer::onDiskKey($prefix, HostPlatform::Windows) === PathNormalizer::onDiskKey($root, HostPlatform::Windows)
                    && !SameFileOnDisk::namesAnotherFile($prefix, $root)
                    && is_dir($prefix)) {
                    $found = $candidate;
                    $start = $prefix;
                }
            }
        }

        return $found === null ? $folder : self::storedFolder($found, PathNormalizer::normalize($found->path) . substr($named, strlen($start)), null, $listings);
    }

    /**
     * The one entry of $directory that $name names on $platform, its own bytes first, or null.
     * A host that tells names apart by case matches the others apart from letter case alone.
     *
     * @param array<string, list<string>|false> $listings
     */
    private static function storedEntryName(string $directory, string $name, HostPlatform $platform, array &$listings): ?string
    {
        $platform = $platform->hasCaseInsensitiveNames() ? $platform : HostPlatform::Windows;
        // A drive root normalizes to `C:`, which a listing reads as that drive's current directory.
        $listed = $listings[$directory] ??= @FolderListing::scan(WindowsLongPath::forPhp(preg_match('#^[A-Za-z]:$#', $directory) === 1 ? $directory . '/' : $directory));
        if ($listed === false) {
            return null;
        }
        if (in_array($name, $listed, true)) {
            return $name;
        }
        $key = PathNormalizer::onDiskKey($name, $platform);
        $matches = array_values(array_filter($listed, static fn(string $entry): bool => PathNormalizer::onDiskKey($entry, $platform) === $key));

        return count($matches) === 1 ? $matches[0] : null;
    }

    /** Applies the configured root spelling using the LibraryPath already selected by the matcher. */
    private static function respellOwnedPath(LibraryPath $owner, string $path): string
    {
        return self::respellPrefix(PathNormalizer::normalize($owner->path), PathNormalizer::normalize($path));
    }

    /** Puts the normalized $configured root's spelling on the normalized $normalized path it owns. */
    private static function respellPrefix(string $configured, string $normalized): string
    {
        $length = strlen($configured);

        // The swap is a byte cut, and ownership was decided on a case-folded comparison
        // whose fold is not guaranteed to preserve length. See
        // {@see PathNormalizer::onDiskKey()}. The unfolded strings are verified to agree on
        // the first $length bytes before they are replaced, so a path that does not line up
        // keeps its own spelling rather than being spliced mid-component.
        if (!PathNormalizer::equalsOnDisk(substr($normalized, 0, $length), $configured)) {
            return $normalized;
        }

        return $configured . substr($normalized, $length);
    }
}
