<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\Files\DiskOps;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\WindowsLongPath;
use App\Core\ScriptTaskApi;
use Normalizer;

/**
 * Canonical filesystem-path normalization.
 *
 * Every operation that makes a path comparable lives here as one set of pure static
 * helpers, so the rules for slash direction, trailing slashes and prefix comparison are
 * defined once. The single canonical form is {@see normalize()}, and filesystem-identity
 * comparisons, which case-fold, use {@see equalsOnDisk()} and
 * {@see isAncestorOrEqualOnDisk()}.
 *
 * Windows-mount mapping is configuration rather than code, because deployment topology is
 * not a code concern. It lives in {@see \App\Config\Model\MountMap} and the injectable
 * {@see MountMapResolver}.
 *
 * This is a stateless utility with no dependencies. Call the static methods directly, the
 * same way {@see Cast} and {@see RowCast} are used.
 */
#[ScriptTaskApi('The single normalizer for paths.')]
final class PathNormalizer
{
    /**
     * Turns the backslashes that separate names into forward slashes and touches nothing else.
     *
     * On Windows every backslash is a separator. On Linux and macOS a backslash is a character a
     * name may hold, so a folder named `Back\Slash Show` is one folder, and only a path in the
     * Windows form, rooted at a drive letter or a `\\` share as a Windows service reports it, has
     * its backslashes turned. `$platform` states the host for a caller that was given one, and
     * defaults to the running host.
     */
    public static function toUnix(string $path, ?HostPlatform $platform = null): string
    {
        $platform ??= HostPlatform::current();
        if ($platform !== HostPlatform::Windows && !self::isWindowsForm($path)) {
            return $path;
        }

        return str_replace('\\', '/', $path);
    }

    /**
     * The names a path holds, in order, split at the separators {@see toUnix()} reads, with the
     * empty names a leading, doubled, or trailing separator leaves dropped.
     *
     * @return list<string>
     */
    public static function segments(string $path, ?HostPlatform $platform = null): array
    {
        return array_values(array_filter(
            explode('/', self::toUnix($path, $platform)),
            static fn(string $segment): bool => $segment !== '',
        ));
    }

    /**
     * Whether a name a person typed holds a character this host reads as a separator: a slash on
     * every host, and a backslash on Windows, because a Linux or macOS name may hold a backslash,
     * so a rename there may give a file or a folder a name that holds one.
     */
    public static function holdsASeparator(string $name, ?HostPlatform $platform = null): bool
    {
        $platform ??= HostPlatform::current();

        return str_contains($name, '/') || ($platform === HostPlatform::Windows && str_contains($name, '\\'));
    }

    /**
     * The last name of a path, its file or folder name, split as {@see segments()} splits it, or
     * the empty string for a path that names no file or folder, such as `/`.
     */
    public static function baseName(string $path, ?HostPlatform $platform = null): string
    {
        $segments = self::segments($path, $platform);

        return $segments === [] ? '' : $segments[count($segments) - 1];
    }

    /**
     * The last name of a whole path another program gave, such as a media server's own path of a
     * file, split as the system that program runs on splits it. A path from Windows starts with a
     * drive or a `\\` share, so both slashes separate its names. Any other whole path comes from Linux or
     * macOS, where a backslash belongs to a name. The answer is the same on every host.
     */
    public static function serviceBaseName(string $path): string
    {
        return self::baseName($path, HostPlatform::Linux);
    }

    /**
     * The separator a path is shown with, decided as {@see forDisplay()} decides it: `\` for a
     * Windows-form path, and for a `//` share on a Windows host, and `/` for everything else.
     */
    public static function displaySeparator(string $path, ?HostPlatform $platform = null): string
    {
        return self::isShownWindowsForm($path, $platform) ? '\\' : '/';
    }

    /**
     * The presentation form of a path: one separator style throughout, chosen from the
     * path's own root.
     *
     * The app builds paths by concatenating with '/', because {@see normalize()} is the
     * canonical storage and compare form and is forward-slashed by definition. A
     * Windows-rooted path therefore reaches a view already half-converted, as
     * `C:\ProgramData\Tabularr/logs`. That is a rendering artifact and not two
     * different paths.
     *
     * The path's root decides. A drive-rooted or `\\`-rooted path is Windows-form wherever it
     * is displayed, since a Linux deployment can hold Windows paths in its config and the
     * reverse. A `//` path is a share only where Tabularr runs on Windows, which stores a
     * share entered as `\\nas\media` as `//nas/media`, so it is shown as `\\nas\media` there.
     * On Linux and a Mac a `//` path is a path of its own and is shown as it is. `$platform`
     * states the host for a caller that was given one, and defaults to the running host. The
     * conversion runs one way only, because `\` is a legal character in a POSIX filename and
     * rewriting the backslashes of a `/`-rooted path would invent a path that does not exist.
     * Only `/` to `\` inside a Windows-form path is applied.
     *
     * It is presentation only and lossy by intent. The value stored, queried, compared and
     * posted back stays whatever {@see normalize()} made it, and this is for visible text
     * and `title=` tooltips. It is idempotent, so a view may apply it to a path another
     * layer already displayed.
     */
    public static function forDisplay(string $path, ?HostPlatform $platform = null): string
    {
        return self::isShownWindowsForm($path, $platform) ? str_replace('/', '\\', $path) : $path;
    }

    /**
     * Whether a path is shown with backslashes: a path in the Windows form, and a `//` share
     * on a Windows host, where it is the stored form of a `\\` share.
     */
    private static function isShownWindowsForm(string $path, ?HostPlatform $platform): bool
    {
        return self::isWindowsForm($path)
            || (str_starts_with($path, '//') && ($platform ?? HostPlatform::current()) === HostPlatform::Windows);
    }

    /**
     * Whether a path is rooted the way Windows roots one: a drive letter such as `C:`,
     * `C:/…` or `C:\…`, or a backslash-spelled UNC share such as `\\nas\media`.
     *
     * A `//nas/media` spelling is not matched. It is a legal POSIX path, it already carries
     * one consistent separator, and there is nothing in it to fix.
     */
    private static function isWindowsForm(string $path): bool
    {
        return preg_match('#^[A-Za-z]:(?:[\\\\/]|$)#', $path) === 1
            || str_starts_with($path, '\\\\');
    }

    /**
     * Drops a single trailing slash, and collapses the filesystem root "/" to the empty
     * string.
     */
    public static function stripTrailingSlash(string $path): string
    {
        return rtrim($path, '/');
    }

    /**
     * The canonical comparable form: forward slashes, no trailing slash, case-preserving. It
     * is what the database stores for a {@see \App\Library\Identity title_path} natural
     * key, so a path normalized here string-equals the same path read back from SQLite. It
     * is idempotent.
     *
     * It never trims whitespace. A name may begin or end with a space, `Show (2020) ` or
     * `Episode.mkv `, and a trimmed path names a file that does not exist: the scan stored
     * one, found it missing on the next pass and paired it with a copy as a rename, every
     * scan. Text a person typed is trimmed where it is read, before it reaches this. A path
     * of whitespace alone names nothing and normalizes to the empty string; see
     * {@see isBlank()}.
     */
    public static function normalize(string $path): string
    {
        if (self::isBlank($path)) {
            return '';
        }

        return self::stripTrailingSlash(self::toUnix($path));
    }

    /**
     * A name inside a folder, in the canonical form {@see normalize()} gives the folder.
     *
     * `DIRECTORY_SEPARATOR` joins a stored `//host/share/Season 01` and a name as
     * `//host/share/Season 01\name` on Windows, so a sentence named a path no other part of
     * the app spells. A blank folder gives the name alone.
     */
    public static function join(string $directory, string $name): string
    {
        if (self::isBlank($directory)) {
            return $name;
        }

        return self::normalize($directory) . '/' . $name;
    }

    /**
     * Whether a path names nothing: empty, or whitespace alone. That is a blank field or
     * list entry, never a file, because every path the app stores is absolute. A path that
     * names something is used as given, its spaces included; see {@see normalize()}.
     */
    public static function isBlank(string $path): bool
    {
        return trim($path) === '';
    }

    /**
     * A path as a caller, a schedule, or a launch gave it, and '' for a blank one. A file or folder
     * name may end in a space, so only the space before the path and the line breaks a script
     * leaves after it are dropped, and a space at the end of the last name stays.
     */
    public static function asGiven(string $path): string
    {
        return self::isBlank($path) ? '' : rtrim(ltrim($path), "\r\n");
    }

    /**
     * Whether a path holds a NUL byte, which no filesystem allows in a name, so the path names
     * no file anywhere.
     *
     * It is the one check every reader of a path from outside makes before the path reaches the
     * disk, because PHP throws a `ValueError` for such a path: `realpath()`, `fopen()`, and
     * `clearstatcache()` on every version, and `is_file()`, `file_exists()`, `stat()`, and the
     * other stat calls since PHP 8.6, where PHP 8.5 answered false. A scan never stores one, but a
     * stored row may hold what a connection or an older version wrote, and a connection's answer
     * is text that service chose.
     */
    public static function holdsNulByte(string $path): bool
    {
        return str_contains($path, "\0");
    }

    /**
     * The path itself, or a failed Result at Warning when it holds a NUL byte, for a reader that
     * logs why it left the path out.
     *
     * `$whose` names where the path came from, as a sentence starts it, such as "The path Sonarr
     * sent", and the message shows the NUL byte as `\0`, so the log line stays one line of text.
     *
     * @return Result<string>
     */
    public static function refuseNulByte(string $path, string $whose): Result
    {
        if (!self::holdsNulByte($path)) {
            return Result::successWithString($path, '', LogLevel::Debug);
        }

        return Result::invalidArgumentFailure(
            $whose . ', ' . str_replace("\0", '\0', $path) . ', holds a NUL byte, which no file name can hold, so Tabularr left it out.',
            LogLevel::Warning,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a path names no folder of its own once `.` and `..` are read out of it: it is blank,
     * or it is `/` in any spelling, such as ` /` or `/media/..`. As a root it would hold every path.
     */
    public static function namesNoFolder(string $path): bool
    {
        return self::isBlank(rtrim(self::collapseTraversal($path), '/'));
    }

    /** Whether a canonical path is absolute in POSIX, drive-root, or UNC form. */
    public static function isAbsolute(string $path): bool
    {
        $normalized = self::normalize($path);

        return str_starts_with($normalized, '/')
            || preg_match('#^[A-Za-z]:(?:/|$)#', $normalized) === 1;
    }

    /**
     * The filesystem-identity key of a path: the canonical comparable form, case-folded
     * when the host filesystem is case-insensitive, which {@see HostPlatform} answers for
     * Windows and macOS. Two spellings of one on-disk file collapse to the same key here,
     * while {@see normalize()} keeps case because stored `title_path` values compare
     * byte-wise.
     *
     * macOS also composes the key to NFC. APFS finds a name in either Unicode form, and a
     * name written through Cocoa, as Finder writes it, reads back decomposed while `touch`
     * keeps the form it was given, measured on macOS 27. Linux and Windows compare bytes.
     *
     * Use it to ask whether two paths are the same file on disk, and as a lookup key in
     * path-keyed maps. Never store the result, because the case-fold is lossy. `$platform`
     * states the host for a caller that was given one, and defaults to the running host.
     */
    public static function onDiskKey(string $path, ?HostPlatform $platform = null): string
    {
        $platform ??= HostPlatform::current();
        $normalized = self::normalize($path);
        if ($platform === HostPlatform::MacOs) {
            $normalized = self::composed($normalized);
        }
        if ($platform->hasCaseInsensitiveNames()) {
            return self::fold($normalized);
        }

        return $normalized;
    }

    /**
     * The key for matching a path another service reports against a local path: the
     * canonical form composed to NFC, case-folded on every host.
     *
     * A service on another machine can spell a file in another case than this host, as a
     * Windows Tdarr reading a Linux share does. A false match there only defers a file, so
     * the fold leans toward matching. Never store the result, because the fold is lossy.
     */
    public static function remoteMatchKey(string $path): string
    {
        return self::fold(self::composed(self::normalize($path)));
    }

    /**
     * The key for a path a service reports, compared the way that service's filesystem
     * compares names: the canonical form composed to NFC, case-folded when the path is a
     * Windows path.
     *
     * A Sonarr on Windows opens `D:/TV/Show` under any casing, so `d:/tv/show` names the same
     * series to it. A POSIX path stays case-sensitive. Use it on both sides of a lookup, and
     * never store it, because the fold is lossy.
     *
     * Both keys compose, because a service builds a series folder from its title, which is
     * composed, while a folder Finder made reads back decomposed. Measured with Sonarr 4.0.20
     * on macOS 27 on 2026-11-11: Sonarr reported `Pokémon Concierge` composed for a folder
     * stored decomposed, and the title matched nothing.
     */
    public static function servicePathKey(string $path): string
    {
        $normalized = self::composed(self::normalize($path));

        return self::isWindowsPath($normalized) ? self::fold($normalized) : $normalized;
    }

    /**
     * A path composed to NFC, the form a name typed or built from a title takes. A path
     * that is not valid UTF-8 comes back as it was.
     */
    public static function composed(string $path): string
    {
        if (!class_exists(Normalizer::class) || Normalizer::isNormalized($path, Normalizer::FORM_C)) {
            return $path;
        }
        $composed = Normalizer::normalize($path, Normalizer::FORM_C);

        return is_string($composed) ? $composed : $path;
    }

    /** Whether a forward-slashed path starts with a drive letter or a `//` UNC share. */
    public static function isWindowsPath(string $path): bool
    {
        return preg_match('#^[A-Za-z]:(?:/|$)#', $path) === 1 || str_starts_with($path, '//');
    }

    /**
     * A forward-slashed path of another service in the spelling that service uses for its own
     * folders: a drive-letter or `//` UNC path with backslashes, and any other path as it is. A
     * server on Windows matches a folder it is sent to the folders it holds only in its own
     * spelling, so a request that names a folder leaves Tabularr this way.
     */
    public static function spelledForService(string $path): string
    {
        return self::isWindowsPath($path) ? str_replace('/', '\\', $path) : $path;
    }

    /**
     * Whether a forward-slashed path another service reports is `$root` or lies under it.
     *
     * A root with a drive letter or a `//` UNC share compares in any case, as Windows
     * compares names, so `D:/Media` matches a rule typed `d:/media`. Any other root compares
     * byte for byte, because a POSIX name is case-sensitive. The match covers exactly the
     * first `strlen(rtrim($root, '/'))` bytes of `$path`, so a caller may cut it there.
     */
    public static function isUnderRemoteRoot(string $path, string $root): bool
    {
        $windows = self::isWindowsPath($root);
        $same = static fn(string $a, string $b): bool => $windows ? self::fold($a) === self::fold($b) : $a === $b;
        if (strlen($path) === strlen($root) && $same($path, $root)) {
            return true;
        }

        $trimmed = rtrim($root, '/');
        $length = strlen($trimmed);

        return strlen($path) > $length && $path[$length] === '/' && $same(substr($path, 0, $length), $trimmed);
    }

    /**
     * The case-fold itself, UTF-8 aware, because the filesystems this models are.
     *
     * NTFS is case-insensitive across the whole repertoire, so `Médias` and `MÉDIAS` are one
     * directory to Windows. A byte-wise `strtolower()` folds ASCII and nothing else, under
     * which a library whose accented spelling differed from the share's owned none of its
     * own files and the run told the user to check library paths that look identical on
     * screen.
     *
     * Measured over 300k calls on a Windows host: `strtolower()` 0.80 µs, `mb_strtolower()`
     * 1.01 µs, on a call made per file per configured library path. Probing for high bytes
     * first and folding cheaply when there are none measured slower still at 1.14 µs, so
     * there is no fast path here.
     *
     * The fold is not guaranteed to preserve length, and two call sites cut a string at an
     * offset measured on the folded form. Almost every real case difference is
     * length-preserving in UTF-8, with accented Latin, Greek and Cyrillic all folding two
     * bytes to two, but `İ` becomes `i̇` and grows while `ẞ` becomes `ß` and shrinks. Any
     * prefix arithmetic must therefore measure offsets on the unfolded strings and verify
     * the prefix really is one. See {@see \App\Config\LibraryPathSpelling::respell()} and
     * {@see \App\Library\Paths\TitlePathResolver::getRelativePath()}.
     */
    private static function fold(string $normalized): string
    {
        return UnicodeLower::lower($normalized);
    }

    /**
     * True when $a and $b refer to the same file on disk. Both are canonically normalized
     * and then case-folded on a case-insensitive filesystem. It states filesystem equality
     * explicitly, unlike a byte-wise `normalize()` compare, which is right for stored
     * identity keys.
     */
    public static function equalsOnDisk(string $a, string $b): bool
    {
        return self::onDiskKey($a) === self::onDiskKey($b);
    }

    /**
     * True when $a and $b sit in the same folder, so a change from one to the other is a
     * rename rather than a move. The folders compare case by case, so a folder whose case
     * changed is another folder, as the scanner reads it.
     */
    public static function sameFolder(string $a, string $b): bool
    {
        return dirname(self::normalize($a)) === dirname(self::normalize($b));
    }

    /**
     * True when $ancestor is the same on-disk path as $path, or a parent or higher of it.
     * Both sides are case-folded on a case-insensitive filesystem, so mixed separators and
     * casing still compare correctly.
     */
    public static function isAncestorOrEqualOnDisk(string $ancestor, string $path): bool
    {
        $a = self::onDiskKey($ancestor);
        $p = self::onDiskKey($path);
        if ($a === $p) {
            return true;
        }

        return str_starts_with($p, $a . '/');
    }

    /**
     * `realpath()`, including a Windows share path past MAX_PATH.
     *
     * PHP resolves such a path only in the device spelling {@see WindowsLongPath::forPhp()}
     * gives it, and answers `\\.\UNC\server\share\...`, which this turns back into
     * `\\server\share\...`. Every other path gets `realpath()`'s own answer, and a path that
     * holds a NUL byte, which `realpath()` throws for, is not on disk.
     */
    public static function realpathAnyLength(string $path): string|false
    {
        if (self::holdsNulByte($path)) {
            return false;
        }
        $phpPath = WindowsLongPath::forPhp($path);
        $real = realpath($phpPath);
        if ($real === false || $phpPath === $path) {
            return $real;
        }

        return str_replace('/', '\\', WindowsLongPath::fromPhp(self::toUnix($real)));
    }

    /**
     * The path a file or folder lands at with every link resolved, or false when none can be named.
     *
     * Every check that asks where a link leads reads this. On Windows it is the final path the
     * system opens, which `readlink()` answers there for any file, and false for a file Windows
     * cannot name. `realpath()` leaves a junction to a volume name, and every junction on a share,
     * as written. Elsewhere it is {@see realpathAnyLength()}. docs/PATHS.md "Where a link lands".
     */
    public static function landingPath(string $path, ?HostPlatform $platform = null): string|false
    {
        $platform ??= HostPlatform::current();
        if (!$platform->isWindows() || self::holdsNulByte($path)) {
            return self::realpathAnyLength($path);
        }
        return DiskOps::finalPath($path);
    }

    /**
     * `realpath()` that resolves a path without re-casing it.
     *
     * `realpath()` does two jobs and only the first is wanted here. It resolves symlinks,
     * `..` and a relative root, and on Windows it also rewrites the result into whatever
     * casing the filesystem holds. `\\Vboxsvr\z_drive\Videos\Anime` comes back
     * `\\VBOXSVR\Z_DRIVE\Videos\Anime`, and a library configured as `C:\media\anime` comes
     * back `C:\Media\Anime`.
     *
     * The re-casing matters because paths here are compared byte-wise. {@see normalize()}
     * is case-preserving so that a stored `title_path` is a natural key, and
     * {@see prefixRange()} is case-sensitive by construction. A walk root that realpath()
     * re-cased hands every file it discovers a path that no configured library owns, so
     * `title_path` resolves empty, the pipeline refuses the row, and the run still reports
     * success. A VM install measured 942 files walked and 0 indexed, with "Scan not
     * started." on /media, and a VirtualBox share triggers it every time, since
     * `\\VBOXSVR\` comes back uppercase whatever the user typed.
     *
     * The rule is that realpath() may resolve a path and may not re-case one. When it hands
     * back the same file on disk it was asked about, the caller's casing wins. The answers
     * differ only when realpath resolved something, such as a symlink, a `..` or a relative
     * root, and then its result is the only correct one and is returned untouched.
     *
     * Separators are left to realpath's own convention, which is native and so backslashes
     * on Windows, because this is a drop-in replacement and its callers may hand the answer
     * straight to a filesystem API. It is therefore not the method to resolve a path that
     * is about to be stored or scoped by: the separator style of a resolved path is
     * inherited by every path a walk emits and so by every row it writes, and storage has
     * one convention, {@see normalize()} with forward slashes, per
     * docs/PATHS.md "The stored form". Anything storing goes through
     * {@see \App\Config\LibraryPathSpelling::canonicalize()}, which resolves via this
     * method and answers in the stored convention.
     *
     * @return string|false False exactly when `realpath()` fails, meaning the path is
     *         not on disk. A caller keeps its existing not-found handling.
     */
    public static function resolveReal(string $path): string|false
    {
        $real = self::realpathAnyLength($path);
        if ($real === false) {
            return false;
        }

        if (!self::equalsOnDisk($real, $path)) {
            return $real;
        }

        // Same path on disk, so keep the caller's casing, in realpath's native separator
        // form so this substitutes for realpath() exactly.
        return str_replace('/', DIRECTORY_SEPARATOR, self::normalize($path));
    }

    /**
     * Resolve `.` and `..` by reading the path, without touching the disk.
     *
     * {@see resolveReal()} is the stronger answer and needs the filesystem, which makes it
     * the wrong tool for a containment check over a list. A launch names thousands of
     * files, `realpath()` on an unreachable share blocks for seconds per call and a failed
     * stat is not cached, so the check that was meant to refuse a path outside the library
     * becomes the thing that wedges the app. See
     * docs/SECURITY.md "Paths a request names stay inside the library".
     *
     * What it does not do is follow a symlink, so a link inside a library root pointing out
     * of it reads as inside. That is a weaker guarantee, and the deliberate one: planting
     * such a link needs write access to a library root, and whoever has that can put a file
     * there directly.
     *
     * A leading `..` that would climb above the root is dropped rather than kept, because
     * `/..` is `/` to every filesystem this runs on.
     */
    public static function collapseTraversal(string $path): string
    {
        $normalized = self::normalize($path);
        if ($normalized === '' || (!str_contains($normalized, '.') && !str_contains($normalized, '//'))) {
            return $normalized;
        }

        // The root is whatever precedes the first segment, and it is kept verbatim so a
        // drive letter, a UNC host and a leading slash all survive the rebuild.
        $root = '';
        $rest = $normalized;
        if (str_starts_with($rest, '//')) {
            $root = '//';
            $rest = substr($rest, 2);
        } elseif (preg_match('#^([A-Za-z]:)(/?)#', $rest, $match) === 1) {
            $root = $match[1] . $match[2];
            $rest = substr($rest, strlen($match[0]));
        } elseif (str_starts_with($rest, '/')) {
            $root = '/';
            $rest = substr($rest, 1);
        }

        $segments = [];
        foreach (explode('/', $rest) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment !== '..') {
                $segments[] = $segment;
                continue;
            }
            // A `..` with nothing to pop climbs above the root on a relative path and
            // stays, so it cannot be read as the root itself.
            if ($segments !== [] && end($segments) !== '..') {
                array_pop($segments);
                continue;
            }
            if ($root === '') {
                $segments[] = '..';
            }
        }

        // The root keeps its own separator when nothing is left under it, or `/../..`
        // answers with the empty string, which every caller reads as "no path" rather than
        // as the root it actually resolved to. The segments carry no trailing separator, so
        // there is nothing to strip in the other branch.
        $joined = implode('/', $segments);

        return $joined === '' ? $root : $root . $joined;
    }

    /**
     * True when $path is $root itself or sits underneath it. Both sides are
     * normalized first, so callers never have to pre-clean their arguments.
     */
    public static function isDescendantOrSelf(string $path, string $root): bool
    {
        $path = self::normalize($path);
        $root = self::normalize($root);
        if ($path === '' || $root === '') {
            return false;
        }

        return $path === $root || str_starts_with($path, $root . '/');
    }

    /**
     * The half-open `[lo, hi)` range of stored paths that lie strictly inside `$directory`,
     * where `lo` is `"dir/"` and `hi` is `"dir0"`. '0' is '/' plus one in ASCII and paths
     * are stored with '/' separators, per {@see normalize()}, so every descendant sorts
     * between the two and nothing else does.
     *
     * This is the index-friendly spelling of "under this directory" and the only one the
     * app uses in SQL. `file_path LIKE 'dir/%'` expresses the same intent but the planner
     * cannot use it: SQLite's LIKE optimization needs a NOCASE index on the column, since
     * LIKE is case-insensitive by default, and the `file_path` b-trees are BINARY, so a
     * LIKE scope degrades to a full table scan of media_files. Measured against 138k rows:
     * about 23 ms per statement, against 0.17 ms for the range form.
     *
     * It is case-sensitive by construction, which is also the correct answer on the Linux
     * deployment, where two paths differing only in case are two different files.
     *
     * @return array{string, string} [lo, hi]
     */
    public static function prefixRange(string $directory): array
    {
        $dir = self::normalize($directory);

        return [$dir . '/', $dir . '0'];
    }

    /**
     * Case-insensitive overlap test: true when either path is the other, or a parent or
     * child of it. The config-load and DB-sync guards that forbid one configured library
     * path from containing another use it.
     *
     * It folds on every platform, unlike {@see onDiskKey()}. This is a config-time guard
     * against an operator writing the same tree twice, and refusing an overlap a
     * case-sensitive filesystem would have tolerated is the safe direction.
     */
    public static function pathsOverlap(string $left, string $right): bool
    {
        $left = self::fold(self::normalize($left));
        $right = self::fold(self::normalize($right));
        if ($left === '' || $right === '') {
            return false;
        }

        return $left === $right
            || str_starts_with($left, $right . '/')
            || str_starts_with($right, $left . '/');
    }
}
