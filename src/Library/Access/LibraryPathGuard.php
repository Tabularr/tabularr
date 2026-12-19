<?php

declare(strict_types=1);

namespace App\Library\Access;

use App\Core\Files\DiskOps;
use App\Core\Files\FolderListing;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TrashDirectoryNames;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Platform\HostPlatform;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\PathGuard;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Core\Utils\UnicodeLower;
use App\Library\Exclusions\SystemFolderNames;
use App\Library\Libraries\LibraryRepository;

/**
 * Filesystem sandbox shared by the folder picker and the move/copy destination
 * checks. Owns two concerns, both filesystem-based:
 *
 *  1. Resolving the configured library paths used as navigable roots.
 *  2. Containment ("is $path inside an allowed root?") and one-level directory listing.
 *
 * This is the single source of truth for filesystem containment and listing. Consumers
 * choose only from server-owned root sets; request data never defines a root.
 *
 * A request asks through {@see bounded()}, which puts every disk question to an
 * {@see UnreachableRootGuard}, so a share is asked from a child and one that gives no answer
 * reads as absent at once. A task asks the disk itself and waits for a share to wake.
 */
final class LibraryPathGuard
{
    public function __construct(
        private readonly LibraryRepository     $libraryRepository,
        private readonly LoggerInterface       $logger,
        private readonly ResultHandler         $resultHandler,
        private readonly ?UnreachableRootGuard $rootGuard = null,
    ) {}

    /** This guard asking every disk question through `$rootGuard`, for a request. */
    public function bounded(UnreachableRootGuard $rootGuard): self
    {
        return clone($this, ['rootGuard' => $rootGuard]);
    }

    /**
     * Resolved, existing library root directories (realpath'd).
     *
     * @return list<string>
     */
    public function libraryRoots(): array
    {
        $result = $this->libraryRepository->listPathStrings()->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return [];
        }

        $roots = [];
        foreach ($this->realDirectories(array_values(array_map(strval(...), $result->getValue()))) as $real) {
            if ($real !== null) {
                $roots[] = self::preserveFilesystemRoot($real);
            }
        }

        return array_values(array_unique($roots));
    }

    /**
     * Every library with the resolved, existing directories of its paths, in the order the
     * Libraries settings page lists them, which is by name. A library none of whose paths can be
     * reached is still listed, with no roots, so a picker can name it.
     *
     * @return list<array{id: int, name: string, roots: list<string>}>
     */
    public function librariesWithRoots(): array
    {
        $result = $this->libraryRepository->listLibrariesWithPaths()->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return [];
        }

        $libraries = [];
        $paths = [];
        foreach ($result->getValue() as $library) {
            $configured = [];
            foreach ((array) ($library['paths'] ?? []) as $path) {
                $configured[] = Cast::toString(((array) $path)['path'] ?? '');
            }
            $libraries[] = ['id' => Cast::toInt($library['id'] ?? 0), 'name' => Cast::toString($library['name'] ?? ''), 'first' => count($paths), 'count' => count($configured)];
            array_push($paths, ...$configured);
        }

        // The disk is asked about every path at once, so a silent share costs one wait.
        $reals = $this->realDirectories($paths);
        $listed = [];
        foreach ($libraries as $library) {
            $roots = [];
            foreach (array_slice($reals, $library['first'], $library['count']) as $real) {
                if ($real !== null) {
                    $roots[] = self::preserveFilesystemRoot($real);
                }
            }
            $listed[] = ['id' => $library['id'], 'name' => $library['name'], 'roots' => array_values(array_unique($roots))];
        }

        return $listed;
    }

    /**
     * The real path of each existing directory in `$paths`, by index, and null for one that is
     * absent or whose share gave no answer.
     *
     * @param list<string> $paths
     * @return list<string|null>
     */
    private function realDirectories(array $paths): array
    {
        if ($this->rootGuard === null) {
            return array_map(static function (string $path): ?string {
                $real = realpath($path);

                return $real !== false && is_dir($real) ? $real : null;
            }, $paths);
        }

        $questions = [];
        foreach ($paths as $path) {
            $questions[] = [DiskOps::REALPATH, $path];
            $questions[] = [DiskOps::IS_DIR, $path];
        }
        $answers = $this->rootGuard->ask($questions);
        $reals = [];
        foreach (array_keys($paths) as $index) {
            $real = $answers[$index * 2] ?? false;
            $reals[] = is_string($real) && ($answers[$index * 2 + 1] ?? false) === true ? $real : null;
        }

        return $reals;
    }

    /**
     * Where each existing directory in `$paths` lands, by index, and null for one that is absent,
     * not a directory, cannot be named or whose share gave no answer.
     *
     * @param list<string> $paths
     * @return list<string|null>
     */
    private function landingDirectories(array $paths): array
    {
        if ($this->rootGuard === null) {
            return array_map(static function (string $path): ?string {
                $landing = PathNormalizer::landingPath($path);

                return $landing !== false && is_dir(WindowsLongPath::forPhp($landing)) ? $landing : null;
            }, $paths);
        }

        $questions = [];
        foreach ($paths as $path) {
            $questions[] = $this->rootGuard->landingQuestion($path);
            $questions[] = [DiskOps::IS_DIR, $path];
        }
        $answers = $this->rootGuard->ask($questions);
        $landings = [];
        foreach (array_keys($paths) as $index) {
            $landing = $answers[$index * 2] ?? false;
            $landings[] = is_string($landing) && ($answers[$index * 2 + 1] ?? false) === true ? $landing : null;
        }

        return $landings;
    }

    /**
     * Is $candidate an existing directory inside (or equal to) one of $roots?
     * Both sides resolve through {@see PathNormalizer::landingPath()}, so `..` traversal and
     * links cannot escape, and a candidate whose landing cannot be named is refused. A root
     * also matches as given, which keeps a root that is not on disk right now.
     *
     * Both sides keep their filesystem root through {@see preserveFilesystemRoot()} rather
     * than being trimmed down to nothing, and a root that is the empty string is refused
     * before any trimming happens. The two are one rule: a root that says "everything" says
     * so deliberately, and a root that says nothing accepts nothing.
     *
     * The distinction is load-bearing because this is a write-destination check for an
     * import and a copy as well as the folder picker's boundary. A trim that turned the
     * POSIX root into the empty string gave the empty string the prefix `/`, so every
     * directory on the machine read as inside the library.
     *
     * A root of `/`, or a drive root on Windows, still matches every path under it. That is
     * what the picker's library-path scope means, and
     * {@see \App\Web\Services\ServerFilesystemRoots::libraryPathRoots()} returns those roots.
     *
     * @param list<string> $roots
     */
    public function isWithin(string $candidate, array $roots): bool
    {
        if ($roots === []) {
            return false;
        }

        // An empty root is dropped before anything normalizes it, because a normalizer answers a
        // filesystem root for an empty string, which is the collapse this refuses.
        $named = array_values(array_filter($roots, static fn(string $root): bool => $root !== ''));
        $landings = $this->landingDirectories([$candidate, ...$named]);
        $real = array_shift($landings);
        if ($real === null) {
            return false;
        }

        $realPrefix = self::containmentPrefix($real);
        foreach ($named as $index => $root) {
            // Comparing both sides with a trailing separator covers the root itself, where
            // the strings are equal, and refuses a sibling whose name merely starts the same
            // way, because `Movies2` is not inside `Movies`.
            foreach ([$root, $landings[$index] ?? null] as $spelling) {
                if ($spelling !== null && self::startsWithOnDisk($realPrefix, self::containmentPrefix($spelling))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether `$candidate` is a folder inside one of `$roots` once it is made: an existing folder
     * as {@see isWithin()} answers, or a folder not made yet whose nearest existing folder above it
     * is inside a root and whose names below that folder are no `.` or `..`, so a script that
     * imports a new series can name the series folder before it exists. The folder that exists is
     * resolved on disk, so a link that leads out of every library is refused as it is for
     * {@see isWithin()}.
     *
     * @param list<string> $roots
     */
    public function isWithinOnceMade(string $candidate, array $roots): bool
    {
        $at = rtrim($candidate, '/\\');
        for ($steps = 0; $at !== '' && $steps < 256 && !is_dir(WindowsLongPath::forPhp($at)); $steps++) {
            $name = basename(str_replace('\\', '/', $at));
            $up = dirname($at);
            if ($name === '.' || $name === '..' || $up === $at) {
                return false;
            }
            $at = $up;
        }

        return $at !== '' && $this->isWithin($at, $roots);
    }

    /**
     * Whether `$folder` is spelled inside a library, as configured or as resolved. It asks the
     * disk nothing about `$folder`, so Upload and Download refuse a folder outside every
     * library before the server reaches it, a share on another computer included.
     */
    public function spellsLibraryFolder(string $folder): bool
    {
        return PathGuard::isAllowed(
            PathNormalizer::normalize($folder),
            [...$this->configuredLibraryRoots(), ...$this->libraryRoots()],
        );
    }

    /**
     * Whether `$folder` is an existing folder that lands inside a library, so a linked folder
     * that leads out of every library is refused. These are the folders Upload writes into and
     * Download reads from. A work folder is not one.
     */
    public function reachesLibraryFolder(string $folder): bool
    {
        return $this->isWithin($folder, $this->libraryRoots());
    }

    /**
     * Whether a path a request named is inside a library root.
     *
     * This is the check for a path that arrives in a request rather than one the app read
     * off disk: a task's `target_paths`, a folder to scan, a file to open on this machine's
     * desktop. It answers for a file and for a directory, and for one that is not there at
     * all, which {@see isWithin()} cannot, because a stale target is re-resolved later by
     * `StaleTargetResolver` and refusing it at launch would break a webhook chain whose
     * earlier task renamed the file.
     *
     * It reads the path rather than resolving it on disk, for the reason
     * {@see \App\Core\Utils\PathNormalizer::collapseTraversal()} gives: a launch names
     * thousands of files and a `realpath()` apiece against an unreachable share is how a
     * guard becomes an outage. `..` is collapsed first, so traversal cannot walk out of a
     * root, and the comparison is case-folded on a case-insensitive filesystem.
     *
     * It fails closed. No library roots means nothing is inside the library, which refuses
     * every path rather than accepting every path, and an install with no libraries
     * configured has no file worth launching a task against anyway.
     */
    public function isInsideLibrary(string $candidate): bool
    {
        return self::isInsideRoots($candidate, $this->configuredLibraryRoots());
    }

    /**
     * The configured library paths, normalized, without asking the filesystem anything.
     *
     * {@see libraryRoots()} is the navigable set and drops a root that is not a directory
     * right now, which is what the folder picker wants: it cannot list a folder that is not
     * there. Containment is a different question and must not be answered that way. A
     * `realpath()` and an `is_dir()` per root against an unmounted share block for seconds
     * each and a failed stat is not cached, and worse, an empty answer means "inside the
     * library" is false for every path, so a share that blipped would refuse every task
     * launch on the install. A configured path is still the library while the disk holding
     * it is away.
     *
     * A work folder's path is listed only when $includeWorkFolders asks for it, which a
     * task launch does.
     *
     * @return list<string>
     */
    public function configuredLibraryRoots(bool $includeWorkFolders = false): array
    {
        $result = $this->libraryRepository->listPathStrings(includeWorkFolders: $includeWorkFolders)
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return [];
        }

        $roots = [];
        foreach ($result->getValue() as $path) {
            $normalized = PathNormalizer::collapseTraversal(Cast::toString($path));
            if ($normalized !== '') {
                $roots[] = $normalized;
            }
        }

        return array_values(array_unique($roots));
    }

    /**
     * The paths in a list that are not inside any library root, in the order given.
     *
     * A launch names every file it is about to touch, so the roots are read once here
     * rather than once per path. {@see libraryRoots()} is a database read and a `realpath()`
     * per configured root, and nothing memoizes it, because this object outlives the
     * request under FrankenPHP worker mode and a library added since boot has to be visible
     * to the next launch.
     *
     * A path inside a work folder counts as inside only when $includeWorkFolders is true.
     * A task launch passes true, because the "Tasks Outside Libraries" setting governs
     * creating a work folder and not running in one the user already has.
     *
     * @param list<string> $candidates
     * @return list<string>
     */
    public function pathsOutsideLibrary(array $candidates, bool $includeWorkFolders = false): array
    {
        if ($candidates === []) {
            return [];
        }

        $roots = $this->configuredLibraryRoots($includeWorkFolders);

        return array_values(array_filter(
            $candidates,
            static fn(string $candidate): bool => !self::isInsideRoots($candidate, $roots),
        ));
    }

    /**
     * The candidates that are a library root or a work folder, or a folder above one, by their
     * spelling alone. A task that takes files out of the library refuses such a folder at its
     * launch, because it holds every title of a library.
     *
     * @param list<string> $candidates
     * @return list<string>
     */
    public function pathsHoldingARoot(array $candidates): array
    {
        if ($candidates === []) {
            return [];
        }
        $roots = $this->configuredLibraryRoots(true);

        return array_values(array_filter(
            $candidates,
            static fn(string $candidate): bool => array_any(
                $roots,
                static fn(string $root): bool => PathNormalizer::isAncestorOrEqualOnDisk($candidate, $root),
            ),
        ));
    }

    /**
     * The sentence that refuses a launch of `$label`, a task that takes files out of the
     * library, naming `$path`, a folder that holds a whole library.
     */
    public static function wholeLibraryRefusal(string $label, string $path): string
    {
        return $label . ' takes files, or the folder of one title, and ' . $path
            . ' holds a whole library. Choose the titles to move to the trash.';
    }

    /**
     * The sentence that refuses a run of `$label`, a task that takes files out of the library,
     * over every library, which names every title as a folder that holds a library does.
     */
    public static function everyLibraryRefusal(string $label): string
    {
        return $label . ' takes files, or the folder of one title, and a run over every library takes every title.'
            . ' Choose the titles to move to the trash.';
    }

    /**
     * The sentence that refuses a task launch naming $path, a path outside every library and
     * every work folder. The browser, the external API and the webhook name the setting that
     * allows the run, and the CLI passes its flag as $flag.
     */
    public static function outsideLibraryRefusal(string $path, ?string $flag = null): string
    {
        $sentence = 'This task only runs on files in your library, and ' . $path . ' is not in it.';
        $remedy = $flag === null
            ? 'Allow Tasks Outside Libraries in ' . SettingsPath::General->value
            : 'Add ' . $flag;

        return $sentence . ' ' . $remedy . ' to run it there as a work folder.';
    }

    /**
     * @param list<string> $roots
     */
    private static function isInsideRoots(string $candidate, array $roots): bool
    {
        // The comparison itself lives on PathGuard, which is the one containment rule, and
        // this service is what knows which roots to ask about. The two halves are separate
        // so that the ten call sites already using PathGuard directly, on the media detail,
        // tree and path-nav routes, are held to the same rule as a task launch rather than
        // to a second copy of it that drifts.
        return PathGuard::isAllowed($candidate, $roots);
    }

    /**
     * Which library root $candidate sits inside, or null if none does.
     *
     * This answers the question {@see isWithin} answers and keeps the answer rather than
     * discarding it. A refusal that names the folder tells the reader more than one saying
     * the file is somewhere in their library, and the usual surprise is that it never left
     * it.
     *
     * It returns the longest match rather than the first. Library roots nest in real
     * configurations, where `Series/DRAMA` and `Series/DRAMA-4K` both exist, and
     * `listPathStrings()` returns them in no particular order, so taking the first hit
     * names a parent when a more specific root is the one the file is in.
     */
    public function rootContaining(string $candidate): ?string
    {
        $real = $this->rootGuard === null ? PathNormalizer::landingPath($candidate) : ($this->rootGuard->landingPath($candidate) ?? false);
        if ($real === false) {
            return null;
        }

        $real = rtrim($real, DIRECTORY_SEPARATOR);
        $roots = $this->libraryRoots();
        $landings = $this->landingDirectories($roots);
        $best = null;

        foreach ($roots as $index => $root) {
            $root = rtrim($root, DIRECTORY_SEPARATOR);
            if ($root === '') {
                continue;
            }

            // Appending the separator to both sides does the work here, and it covers two
            // cases at once: the root itself, where equal strings still match, and a
            // sibling whose name starts the same way, because `Movies2` is not inside
            // `Movies` and a bare `str_starts_with` on the raw strings gets that wrong. The
            // root's own landing counts too, because the candidate's landing is compared.
            $inside = false;
            foreach ([$root, $landings[$index] ?? null] as $spelling) {
                $inside = $inside || ($spelling !== null
                    && self::startsWithOnDisk($real . DIRECTORY_SEPARATOR, rtrim($spelling, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR));
            }

            if ($inside && ($best === null || strlen($root) > strlen($best))) {
                $best = $root;
            }
        }

        return $best;
    }

    /**
     * The folders a run takes for `$paths`, where every folder a parent holds stands for that
     * parent. A person who chooses every folder of one parent, such as with Select All in the
     * folder picker of the Run Task dialog, means the parent, and a run on the parent finds the
     * same files far faster than a run on thousands of its folders, because each named folder
     * costs the walk and the queries of a run on its own.
     *
     * A parent is taken only when its listing on disk is exactly the chosen paths, so it holds
     * no file and no folder besides them, a hidden one included, because a run on the parent
     * would take those too. The one exception is an entry no run reads, which is Tabularr's own
     * trash or output folder or a system folder of a NAS, because most libraries hold one and a
     * run on the parent finds nothing in it. It is taken only for two or more folders, because a run on the parent
     * of a lone folder finds the same files no faster, and a scan of it would read more than was
     * asked, such as a library's folder that holds one show. It is taken in turn when its own parent qualifies, but never above a
     * library's folder, which no library holds, and not a library's folder itself unless
     * `$intoRoots` allows it, because a task that takes files out of the library is refused one.
     * A parent that cannot be listed keeps the paths as chosen. A path is compared in the form
     * the disk compares it, so a trailing slash or another case on Windows counts once. The
     * other paths keep their spelling and their order.
     *
     * Only folders are taken this way. A file that was named stays itself, even when the named
     * files are every entry of their folder, as the episodes a media manager just imported are.
     *
     * @param list<string> $paths the chosen folders and files
     * @return list<string>
     */
    public function wholeParentFolders(array $paths, bool $intoRoots): array
    {
        /** @var array<string, string> $current the chosen paths by their on-disk key */
        $current = [];
        foreach ($paths as $path) {
            $key = PathNormalizer::onDiskKey($path);
            if ($key !== '') {
                $current[$key] ??= $path;
            }
        }
        if (count($current) < 2) {
            return array_values($current);
        }
        $roots = $this->configuredLibraryRoots(true);

        do {
            /** @var array<string, array{parent: string, children: list<string>}> $groups */
            $groups = [];
            foreach ($current as $key => $path) {
                $parent = self::parentFolder(PathNormalizer::normalize($path));
                if ($parent !== null) {
                    $groups[PathNormalizer::onDiskKey($parent)]['parent'] = $parent;
                    $groups[PathNormalizer::onDiskKey($parent)]['children'][] = $key;
                }
            }

            /** @var array<string, string> $takenBy each chosen path's key, by the key of the parent that takes its place */
            $takenBy = [];
            foreach ($groups as $parentKey => $group) {
                if (count($group['children']) < 2 || isset($current[$parentKey]) || !$this->mayStandForItsFolders($group['parent'], $roots, $intoRoots)) {
                    continue;
                }
                $listed = $this->folderEntryKeys($group['parent']);
                $chosen = array_values(array_filter($group['children'], static fn(string $key): bool => !self::isNeverRead(basename($key))));
                sort($chosen);
                if ($listed !== null && $listed === $chosen && $this->everyOneIsAFolder(array_map(static fn(string $key): string => $current[$key], $group['children']))) {
                    foreach ($group['children'] as $childKey) {
                        $takenBy[$childKey] = $parentKey;
                    }
                }
            }

            $next = [];
            foreach ($current as $key => $path) {
                $parentKey = $takenBy[$key] ?? null;
                if ($parentKey === null) {
                    $next[$key] = $path;
                } elseif (!isset($next[$parentKey])) {
                    $next[$parentKey] = $groups[$parentKey]['parent'];
                    $this->logger->debug('A run takes ' . $groups[$parentKey]['parent'] . ' in place of its ' . count(array_keys($takenBy, $parentKey, true)) . ' folders, because they are every folder it holds.', LogCategory::forClass(self::class));
                }
            }
            $changed = $takenBy !== [];
            $current = $next;
        } while ($changed);

        return array_values($current);
    }

    /**
     * Whether a parent may take the place of the folders it holds: it sits inside a library's
     * folder, and it is no library's folder or work folder unless `$intoRoots` allows that.
     *
     * @param list<string> $roots the library folders and work folders
     */
    private function mayStandForItsFolders(string $parent, array $roots, bool $intoRoots): bool
    {
        if (!self::isInsideRoots($parent, $roots)) {
            return false;
        }

        return $intoRoots || !array_any($roots, static fn(string $root): bool => PathNormalizer::isAncestorOrEqualOnDisk($parent, $root));
    }

    /**
     * Whether every path is a folder. A file that was named keeps its own run, because a run on
     * named files reads them from disk and a run on their folder may list its files from the
     * library, which does not hold a file a media manager just imported.
     *
     * @param list<string> $paths
     */
    private function everyOneIsAFolder(array $paths): bool
    {
        $answers = $this->rootGuard === null
            ? array_map(static fn(string $path): bool => is_dir(WindowsLongPath::forPhp($path)), $paths)
            : $this->rootGuard->ask(array_map(static fn(string $path): array => [DiskOps::IS_DIR, $path], $paths));

        return count($answers) === count($paths) && array_all($answers, static fn(mixed $answer): bool => $answer === true);
    }

    /**
     * Whether no run reads the entry of this name: the trash and the output folder Tabularr makes
     * itself, and a folder a NAS, a filesystem, or an operating system keeps beside the media.
     * The disk walk enters none of them and the library lists no file inside one, so such an
     * entry in a parent adds nothing to a run on the parent.
     */
    private static function isNeverRead(string $name): bool
    {
        return $name === TrashDirectoryNames::DIRECTORY || $name === TempDirectoryNames::OUTPUT || SystemFolderNames::isSystemFolder($name);
    }

    /**
     * The on-disk keys of every entry a folder holds that a run could read, sorted, or null when
     * the folder cannot be listed or holds no such entry. See {@see isNeverRead()}.
     *
     * @return list<string>|null
     */
    private function folderEntryKeys(string $folder): ?array
    {
        $entries = $this->rootGuard === null
            ? (is_dir(WindowsLongPath::forPhp($folder)) ? @FolderListing::scan($folder, SCANDIR_SORT_NONE) : null)
            : $this->rootGuard->listFolder($folder);
        if (!is_array($entries)) {
            return null;
        }
        $keys = [];
        foreach ($entries as $entry) {
            $name = Cast::toString($entry);
            if ($name !== '' && $name !== '.' && $name !== '..' && !self::isNeverRead($name)) {
                $keys[] = PathNormalizer::onDiskKey(PathNormalizer::join($folder, $name));
            }
        }
        if ($keys === []) {
            return null;
        }
        sort($keys);

        return $keys;
    }

    /** The folder a normalized path sits in, or null for a path with no folder above it. */
    private static function parentFolder(string $normalized): ?string
    {
        $slash = strrpos($normalized, '/');
        if ($slash === false || $slash === 0 || ($slash === 1 && str_starts_with($normalized, '//'))) {
            return null;
        }

        return substr($normalized, 0, $slash);
    }

    /**
     * List immediate child directories of $path (one level, sorted
     * case-insensitively, hidden entries excluded). Mirrors
     * MediaTreeService::listSubdirectories().
     *
     * @return list<array{name: string, path: string}>
     */
    public function listChildDirectories(string $path): array
    {
        $path = self::preserveFilesystemRoot($path);
        $entries = $this->rootGuard === null
            ? (is_dir($path) ? @FolderListing::scan($path, SCANDIR_SORT_ASCENDING) : null)
            : $this->rootGuard->listFolder($path);
        if ($entries === null) {
            return [];
        }
        if (!is_array($entries)) {
            $this->logger->warning('listChildDirectories: scandir failed for ' . LogText::path($path), LogCategory::forClass(self::class));
            return [];
        }

        $candidates = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === '' || $entry[0] === '.') {
                continue;
            }
            $candidates[] = ['name' => $entry, 'path' => rtrim($path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $entry];
        }
        $isDir = $this->rootGuard === null
            ? array_map(static fn(array $candidate): bool => is_dir($candidate['path']), $candidates)
            : $this->rootGuard->ask(array_map(static fn(array $candidate): array => [DiskOps::IS_DIR, $candidate['path']], $candidates));
        $out = [];
        foreach ($candidates as $index => $candidate) {
            if (($isDir[$index] ?? false) === true) {
                $out[] = $candidate;
            }
        }

        usort($out, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        // A listChildFiles() of the same shape, filtered to is_file(), would serve the
        // showFiles picker mode. It is not needed until the folder picker supports
        // files.

        return $out;
    }

    /**
     * A path in the form a containment comparison reads it: its filesystem root preserved
     * and exactly one trailing separator, whatever the caller's spelling.
     *
     * The trailing separator is what makes a prefix test a containment test, and the empty
     * string is not a path this may be asked about: {@see preserveFilesystemRoot()} answers
     * a filesystem root for one, so the caller refuses an empty root first.
     */
    private static function containmentPrefix(string $path): string
    {
        $preserved = self::preserveFilesystemRoot($path);

        return str_ends_with($preserved, DIRECTORY_SEPARATOR)
            ? $preserved
            : $preserved . DIRECTORY_SEPARATOR;
    }

    /**
     * Whether $path starts with $prefix, ignoring case on a filesystem that does. Windows names a
     * share's server in its own case, so a landing and a root's realpath may differ only in case.
     */
    private static function startsWithOnDisk(string $path, string $prefix): bool
    {
        if (!HostPlatform::current()->hasCaseInsensitiveNames()) {
            return str_starts_with($path, $prefix);
        }

        return str_starts_with(UnicodeLower::lower($path), UnicodeLower::lower($prefix));
    }

    /**
     * Removes a trailing separator without turning a filesystem root into another path.
     *
     * It is public because the folder picker's breadcrumbs ask the same question of the
     * same roots, and a second copy of the rule there is how `/` and `C:` start meaning
     * different things in two places.
     */
    public static function preserveFilesystemRoot(string $path): string
    {
        $trimmed = rtrim($path, DIRECTORY_SEPARATOR);
        if ($trimmed !== '') {
            return preg_match('/^[A-Za-z]:$/', $trimmed) === 1
                ? $trimmed . DIRECTORY_SEPARATOR
                : $trimmed;
        }

        return DIRECTORY_SEPARATOR;
    }
}
