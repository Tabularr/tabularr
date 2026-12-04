<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\DiskOps;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathGuard;
use App\Core\Utils\PathNormalizer;
use App\Library\Access\LibraryPathGuard;

/**
 * The directories a settings directory picker may browse.
 *
 * The server owns this set and builds it from its own configuration. A request names the
 * `server` scope and nothing more, so no query parameter adds a root, and the picker reaches
 * a directory only because something already configured on this install put it in reach.
 *
 * Four kinds of directory earn a place, and each answers a question the four directory
 * settings ask. The data root holds every one of their defaults. A configured library path
 * is where media already lives. The parent of a library path is where a trash or working
 * directory belongs, because it sits beside the media on the same drive, which is what makes
 * the install of a finished file a rename. A directory one of the settings already names
 * stays navigable, so opening the picker on a configured value starts where the user left
 * it.
 *
 * A parent that is a filesystem root contributes nothing. The app infers that parent rather
 * than reading it from configuration, and inferring "the whole disk" from a setting that
 * named one directory is how this set became `/` the first time. A library path that is
 * itself a drive root still contributes, because the operator named it.
 *
 * The set is not the limit on where these settings may point. Each is a text field that
 * accepts any path typed into it, and this class decides what the Browse button enumerates.
 *
 * The library path field is the one exception, through {@see libraryPathRoots()}. A new
 * library is new media, which lies outside every directory this install names, so that field
 * browses from the top of each filesystem.
 */
final class ServerFilesystemRoots
{
    private readonly HostPlatform $platform;

    public function __construct(
        private readonly LibraryPathGuard $libraryPathGuard,
        private readonly Config           $config,
        private readonly string           $dataRoot,
        ?HostPlatform                     $platform = null,
        private readonly ?UnreachableRootGuard $rootGuard = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /**
     * The navigable roots, outermost only, each an existing directory.
     *
     * Nothing is memoized. This object outlives the request under FrankenPHP worker mode, so
     * a library added or a directory setting saved since boot has to be visible to the next
     * picker that opens.
     *
     * @return list<string>
     */
    public function roots(): array
    {
        $candidates = [$this->dataRoot];

        foreach ($this->libraryPathGuard->libraryRoots() as $libraryRoot) {
            $candidates[] = $libraryRoot;

            $parent = dirname($libraryRoot);
            if (!self::isFilesystemRoot($parent)) {
                $candidates[] = $parent;
            }
        }

        foreach (SettingsRegistry::DIRECTORY_SETTING_KEYS as $key) {
            $candidates[] = $this->config->fileSettingString($key);
        }

        return $this->outermostExistingDirectories($candidates);
    }

    /**
     * The roots the library path field browses: the top of each filesystem, then the server
     * roots, outermost only.
     *
     * The server roots stay because a library on a Windows share sits under no drive letter,
     * and listing them keeps that share in reach. On a POSIX host `/` holds them all.
     *
     * @return list<string>
     */
    public function libraryPathRoots(): array
    {
        return $this->outermostExistingDirectories([...self::filesystemTops($this->platform), ...$this->roots()]);
    }

    /**
     * Whether `$path` is spelled inside `$roots`, the answer of {@see libraryPathRoots()}, asking
     * the disk nothing.
     *
     * {@see PathGuard::isAllowed()} skips a root of `/`, so that no library path admits the whole
     * disk. The library path field is the one scope that starts there, so this is the one place
     * that reads `/` as a root: on a POSIX host it holds every absolute path.
     *
     * @param list<string> $roots
     */
    public function spellsLibraryPathFolder(string $path, array $roots): bool
    {
        if (PathGuard::isAllowed($path, $roots)) {
            return true;
        }

        return !$this->platform->isWindows()
            && str_starts_with(PathNormalizer::toUnix($path), '/')
            && in_array('/', array_map(PathNormalizer::toUnix(...), $roots), true);
    }

    /**
     * The top of every filesystem the platform names: `/`, or each drive letter on Windows.
     *
     * A drive letter with nothing behind it is dropped by the existence check, which is how a
     * Windows service, which sees no mapped drive, lists only the drives it can open.
     *
     * @return list<string>
     */
    public static function filesystemTops(HostPlatform $platform): array
    {
        if (!$platform->isWindows()) {
            return ['/'];
        }

        return array_map(static fn(string $letter): string => $letter . ':\\', range('A', 'Z'));
    }

    /**
     * Resolve the candidates, drop what is not a directory, and keep only the outermost of
     * any nest.
     *
     * A library path and its parent are both candidates and one contains the other, so
     * without the collapse the picker's first level lists the same subtree twice and asks
     * the user which of two identical routes to take. Sorting first puts an ancestor ahead
     * of its descendants, because an ancestor is a prefix of them, so one pass keeps the
     * right one.
     *
     * @param list<string> $candidates
     * @return list<string>
     */
    private function outermostExistingDirectories(array $candidates): array
    {
        $candidates = array_values(array_filter($candidates, static fn(string $candidate): bool => trim($candidate) !== ''));
        $resolved = [];
        if ($this->rootGuard === null) {
            foreach ($candidates as $candidate) {
                $real = realpath($candidate);
                if ($real !== false && is_dir($real)) {
                    $resolved[$real] = true;
                }
            }
        } else {
            // A share is asked from a child, so one that gives no answer is left out at once.
            $questions = [];
            foreach ($candidates as $candidate) {
                $questions[] = [DiskOps::REALPATH, $candidate];
                $questions[] = [DiskOps::IS_DIR, $candidate];
            }
            $answers = $this->rootGuard->ask($questions);
            foreach (array_keys($candidates) as $index) {
                $real = $answers[$index * 2] ?? false;
                if (is_string($real) && ($answers[$index * 2 + 1] ?? false) === true) {
                    $resolved[$real] = true;
                }
            }
        }

        $sorted = array_keys($resolved);
        sort($sorted);

        $roots = [];
        foreach ($sorted as $candidate) {
            foreach ($roots as $kept) {
                if (PathNormalizer::isAncestorOrEqualOnDisk($kept, $candidate)) {
                    continue 2;
                }
            }

            $roots[] = $candidate;
        }

        return $roots;
    }

    /**
     * Whether $path is the top of a filesystem rather than a directory on one.
     *
     * A UNC share root is not one. It names one share the way a drive letter names one
     * volume, and a parent that resolves to it is still a place a trash directory belongs.
     */
    private static function isFilesystemRoot(string $path): bool
    {
        $trimmed = rtrim(trim($path), '/' . DIRECTORY_SEPARATOR);

        return $trimmed === '' || preg_match('/^[A-Za-z]:$/', $trimmed) === 1;
    }
}
