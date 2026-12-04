<?php

declare(strict_types=1);

namespace App\Library\Exclusions;

use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Files\DiskOps;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;

/**
 * Where the Temp, Trash, and Transcode Directories lie among the library and work folder paths.
 *
 * A path is compared as it is spelled, so a folder whose storage is offline still has a place. A
 * folder that exists is compared by what the disk says too, because one folder can have many
 * spellings, as a share path and a drive letter. The disk is asked through
 * {@see UnreachableRootGuard}, so a share that does not answer holds nothing up, and its answers
 * are kept as long as {@see CacheNamespace::ttlSeconds()} says.
 */
class AppFolderPlaces
{
    /** Where to stop walking up a path, which no real folder tree reaches. */
    private const int MAX_DEPTH = 64;

    public function __construct(
        private readonly Config               $config,
        private readonly LibraryRegistry      $libraryRegistry,
        private readonly UnreachableRootGuard $disk,
        private readonly VersionedCache       $cache,
    ) {}

    /**
     * The place of each folder a setting names, by the setting's key. A folder left at its default
     * is inside the data root, where no library can be.
     *
     * @return array<string, AppFolderPlace>
     */
    public function configured(): array
    {
        $folders = [];
        foreach (AppFolder::cases() as $folder) {
            $path = $folder->configured($this->config);
            if ($path !== '') {
                $folders[$folder->value] = $path;
            }
        }
        $roots = $this->roots();
        if ($folders === [] || $roots === []) {
            return [];
        }

        return $this->cache->get(
            CacheNamespace::APP_FOLDER_PLACES,
            hash('xxh128', serialize([$folders, $roots])),
            fn(): array => array_map(fn(string $path): AppFolderPlace => $this->placeOf($path, $roots), $folders),
        );
    }

    /**
     * Where `$folder` lies among the library and work folder paths, or among `$roots`.
     *
     * @param list<string>|null $roots
     */
    public function placeOf(string $folder, ?array $roots = null): AppFolderPlace
    {
        $roots ??= $this->roots();
        $folder = PathNormalizer::collapseTraversal($folder);
        if ($folder === '' || $roots === []) {
            return new AppFolderPlace();
        }

        $inside = [];
        $same = [];
        $holds = [];
        $apart = [];
        foreach ($roots as $root) {
            match (true) {
                PathNormalizer::equalsOnDisk($root, $folder) => $same[] = $root,
                PathNormalizer::isAncestorOrEqualOnDisk($root, $folder) => $inside[] = $folder,
                PathNormalizer::isAncestorOrEqualOnDisk($folder, $root) => $holds[] = $root,
                default => $apart[] = $root,
            };
        }

        $onDisk = $apart === [] ? new AppFolderPlace() : $this->placeOnDisk($folder, $apart);

        return new AppFolderPlace(
            array_values(array_unique([...$inside, ...$onDisk->inside])),
            [...$same, ...$onDisk->same],
            [...$holds, ...$onDisk->holds],
        );
    }

    /** Why `$path` cannot be this folder of the app's, or null when it can. */
    public function refusal(AppFolder $folder, string $path): ?string
    {
        if (PathNormalizer::isBlank($path)) {
            return null;
        }
        $place = $this->placeOf($path);
        $shown = PathNormalizer::forDisplay(PathNormalizer::normalize($path));
        if ($place->same !== []) {
            return sprintf('The %s cannot be %s, because that is the folder of a library or a work folder. Choose a folder of its own.', $folder->label(), $shown);
        }

        return $place->holds === [] ? null : sprintf(
            'The %s cannot be %s, because it holds %s, a library or work folder path. Choose a folder that holds none.',
            $folder->label(),
            $shown,
            PathNormalizer::forDisplay($place->holds[0]),
        );
    }

    /** Why `$path` cannot become a library's or a work folder's, or null when it can. */
    public function pathRefusal(string $path): ?string
    {
        foreach (AppFolder::cases() as $folder) {
            $configured = $folder->configured($this->config);
            $place = $configured === '' ? new AppFolderPlace() : $this->placeOf($configured, [PathNormalizer::normalize($path)]);
            if ($place->same !== [] || $place->holds !== []) {
                return sprintf(
                    'A library or a work folder cannot use %s, because it is %s the %s, %s. Choose another folder here or there.',
                    PathNormalizer::forDisplay(PathNormalizer::normalize($path)),
                    $place->same !== [] ? 'also' : 'inside',
                    $folder->label(),
                    PathNormalizer::forDisplay(PathNormalizer::normalize($configured)),
                );
            }
        }

        return null;
    }

    /** @return list<string> every library and work folder path */
    public function roots(): array
    {
        $roots = [];
        foreach ($this->libraryRegistry->getLibrariesAndWorkFolders() as $library) {
            foreach ($library->paths as $path) {
                if (!PathNormalizer::isBlank($path->path)) {
                    $roots[] = PathNormalizer::normalize($path->path);
                }
            }
        }

        return $roots;
    }

    /**
     * The place of a folder that exists, by where its path lands and by the folders' own numbers.
     *
     * A number alone never puts the folder inside a path. The folder as that path spells it has to
     * be the same folder too, because a filesystem may number the root of every drive alike.
     *
     * @param list<string> $roots
     */
    private function placeOnDisk(string $folder, array $roots): AppFolderPlace
    {
        $paths = [$folder, ...$roots];
        $numbers = $this->ask(DiskOps::IDENTITY, $paths);
        $landings = $this->ask(UnreachableRootGuard::landingOp(), $paths);
        $landed = static fn(string $path): string => is_string($landings[$path] ?? null)
            ? PathNormalizer::normalize(WindowsLongPath::fromPhp(self::withoutDevicePrefix($landings[$path])))
            : '';
        $number = self::number($numbers[$folder] ?? null);
        $folderLanding = $landed($folder);
        if ($number === '' && $folderLanding === '') {
            return new AppFolderPlace();
        }

        $above = self::chain($folder) + self::chain($folderLanding);
        $aboveRoots = [];
        foreach ($roots as $root) {
            $aboveRoots[$root] = self::chain($root) + self::chain($landed($root));
        }
        $asked = [];
        foreach ([$above, ...array_values($aboveRoots)] as $chain) {
            $asked += array_diff_key($chain, $numbers);
        }
        $numbers += $this->ask(DiskOps::IDENTITY, array_map(strval(...), array_keys($asked)));

        $inside = [];
        $same = [];
        $holds = [];
        foreach ($roots as $root) {
            $rootNumber = self::number($numbers[$root] ?? null);
            $rootLanding = $landed($root);
            $bothLand = $folderLanding !== '' && $rootLanding !== '';
            if (($number !== '' && $number === $rootNumber) || ($bothLand && PathNormalizer::equalsOnDisk($folderLanding, $rootLanding))) {
                $same[] = $root;
                continue;
            }
            if ($bothLand && PathNormalizer::isAncestorOrEqualOnDisk($rootLanding, $folderLanding)) {
                $inside[] = $root . substr($folderLanding, strlen($rootLanding));
                continue;
            }
            $tails = $rootNumber === '' ? [] : array_filter(
                $above,
                static fn(string $tail, string $path): bool => $tail !== '' && self::number($numbers[$path] ?? null) === $rootNumber,
                ARRAY_FILTER_USE_BOTH,
            );
            $spelled = array_values(array_map(static fn(string $tail): string => $root . $tail, $tails));
            $spelledNumbers = $number === '' || $spelled === [] ? [] : $this->ask(DiskOps::IDENTITY, $spelled);
            $found = array_values(array_filter($spelled, static fn(string $path): bool => self::number($spelledNumbers[$path] ?? null) === $number));
            if ($number !== '' && $found !== []) {
                array_push($inside, ...$found);
                continue;
            }
            $holdsIt = ($bothLand && PathNormalizer::isAncestorOrEqualOnDisk($folderLanding, $rootLanding))
                || ($number !== '' && array_any(
                    $aboveRoots[$root],
                    static fn(string $tail, string $path): bool => $tail !== '' && self::number($numbers[$path] ?? null) === $number,
                ));
            if ($holdsIt) {
                $holds[] = $root;
            }
        }

        return new AppFolderPlace($inside, $same, $holds);
    }

    /**
     * @param list<string> $paths
     * @return array<string, mixed> the answers by path
     */
    private function ask(string $question, array $paths): array
    {
        $answers = [];
        foreach ($this->disk->ask(array_map(static fn(string $path): array => [$question, $path], $paths)) as $index => $answer) {
            $answers[$paths[$index]] = $answer;
        }

        return $answers;
    }

    private static function number(mixed $identity): string
    {
        return is_string($identity) ? $identity : '';
    }

    /**
     * The path and every folder above it, each with what follows it in the path.
     *
     * @return array<string, string>
     */
    private static function chain(string $path): array
    {
        $chain = [];
        $current = $path;
        for ($depth = 0; $depth < self::MAX_DEPTH && $current !== ''; $depth++) {
            $chain[$current] = substr($path, strlen($current));
            $slash = strrpos($current, '/');
            // A share and a drive are the top of their paths, and a POSIX root holds every path.
            if ($slash === false || $slash === 0 || preg_match('#^//[^/]+/[^/]+$#', $current) === 1) {
                break;
            }
            $current = substr($current, 0, $slash);
        }

        return $chain;
    }

    /** The path without a Win32 device prefix, which a landing on Windows can carry. */
    private static function withoutDevicePrefix(string $path): string
    {
        $unix = PathNormalizer::toUnix($path);
        $share = preg_replace('#^//[?.]/unc/#i', '//', $unix, 1, $count);
        if ($count === 1 && is_string($share)) {
            return $share;
        }

        return (string) preg_replace('#^//[?.]/(?=[a-z]:)#i', '', $unix);
    }
}
