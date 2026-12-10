<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathGuard;
use App\Core\Utils\PathNormalizer;
use App\Library\Access\LibraryPathGuard;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\ServerFilesystemRoots;
use App\Web\Templating\ViewRenderer;

/**
 * The reusable folder-selection screen, holding the shell and the per-directory rows for
 * the `folder-picker.js` component. It is filesystem-backed rather than database-backed.
 * Library consumers stay inside configured library paths, while settings consumers choose
 * the server scope whose roots come from {@see ServerFilesystemRoots}.
 *
 * The caller does not choose the sandbox. A `constrain=0` parameter that swapped the
 * library roots for a `base` directory read off the query string describes a sandbox the
 * code does not have, because `base` comes from the request and the boundary is whatever
 * the caller names. `?constrain=0&base=C:/` then enumerates the disk one level at a time,
 * through an endpoint whose purpose is to prevent that. A constraint the constrained party
 * picks is not a constraint.
 *
 * The request chooses a named scope rather than defining a root. An unknown scope falls
 * back to the library boundary, and the retired `constrain` and `base` parameters do nothing.
 *
 * The library, server and outside-libraries scopes are allowlists the server builds, and none
 * is the whole filesystem. The server scope was `/` on Linux and every drive letter on Windows
 * for one release, which met the letter of "the request chooses among them" and none of the
 * intent, because a set that holds everything is not a set anything is chosen from.
 *
 * The library-path scope is the whole filesystem, on purpose and for one field. It serves the
 * Add Library Path dialog, whose answer is new media and so lies outside every directory the
 * install names. That dialog is behind the same settings access as the field's own check,
 * which already says whether any typed path exists. The scope still names no root, so a
 * request cannot narrow or move it, and {@see ServerFilesystemRoots::libraryPathRoots()} owns it.
 */
final class FolderPickerController
{
    /**
     * What the picker says for a folder whose storage gave no answer, such as a share that went
     * silent. Tabularr does not ask it again until the storage answers, so its folders cannot be
     * listed now, but the folder is still one the picker may open.
     */
    public const string STORAGE_SILENT = 'The drive or share that holds this folder did not answer, so its folders cannot be listed. Check that it is connected, then open the folder again.';

    private const string SCOPE_LIBRARIES = 'libraries';
    private const string SCOPE_SERVER = 'server';
    private const string SCOPE_OUTSIDE_LIBRARIES = 'outside-libraries';
    private const string SCOPE_LIBRARY_PATH = 'library-path';

    /** The level that lists the libraries, above Library Paths, which only Run Task asks for. */
    private const string LEVEL_LIBRARIES = 'libraries';

    /** The level that lists one library's paths, opened from that library's arrow. */
    private const string LEVEL_LIBRARY = 'library';

    /** The crumb of the list of every library path, which holds paths rather than libraries. */
    private const string LABEL_LIBRARY_PATHS = 'Library Paths';

    /** The crumb of the list of the libraries. */
    private const string LABEL_LIBRARIES = 'Libraries';

    /** The crumb of the list of the server folders of every other scope. */
    private const string LABEL_COMPUTER = 'Computer';

    /** The containment and listing authority, asking every disk question through the guard. */
    private readonly LibraryPathGuard $guard;

    public function __construct(
        LibraryPathGuard                       $guard,
        private readonly ServerFilesystemRoots $serverFilesystemRoots,
        private readonly ViewRenderer          $viewRenderer,
        private readonly LoggerInterface       $logger,
        private readonly UnreachableRootGuard  $rootGuard,
    ) {
        // A share is asked from a child, so a silent one reads as absent rather than holding
        // the picker for the mount's timeout.
        $this->guard = $guard->bounded($rootGuard);
    }

    /**
     * GET /partials/folder-picker
     *
     * Renders the roots list for multiple selection or multiple roots.
     * A picker with one root and single selection starts inside that root.
     *
     * Query params are multi, name, target, picker_id, scope, initial and select_current.
     * Nothing here names a root. See the class docblock.
     */
    public function shellPartial(Request $request): Response
    {
        $multi = $request->getBoolQuery('multi', false);
        $name = trim($request->getStringQuery('name'));
        $target = trim($request->getStringQuery('target'));
        $pickerId = trim($request->getStringQuery('picker_id'));
        $scope = $this->scope($request);
        $initial = trim($request->getStringQuery('initial'));
        $selectCurrent = $request->getBoolQuery('select_current', false);
        $fill = $request->getBoolQuery('fill', false);
        $flush = $request->getBoolQuery('flush', false);
        $libraryLevel = $this->libraryLevel($request, $scope, $multi);

        $this->logger->debug(sprintf(
            'shellPartial: multi=%s pickerId=%s',
            $multi ? '1' : '0',
            $pickerId,
        ), LogCategory::forClass(self::class));

        $roots = $this->roots($scope);

        $viewData = [
            'multi'         => $multi,
            'name'          => $name,
            'target'        => $target,
            'pickerId'      => $pickerId,
            'scope'         => $scope,
            'selectCurrent' => $selectCurrent,
            'fill'          => $fill,
            'flush'         => $flush,
            'children'      => [],
            'crumbs'        => [],
            'parentPath'    => '',
            'errorMessage'  => '',
            'libraryLevel'  => $libraryLevel,
            'libraries'     => $libraryLevel ? $this->librariesForTheScript($roots) : [],
        ];

        if ($roots === []) {
            $silent = $this->silentRootsMessage($scope);
            $this->logger->log($silent === null ? LogLevel::Warning : LogLevel::Notice, 'shellPartial: no accessible roots' . ($silent === null ? '' : ', because their storage did not answer'), LogCategory::forClass(self::class));
            $viewData['errorMessage'] = $silent ?? ($scope === self::SCOPE_LIBRARIES
                ? 'No library paths are configured.'
                : 'No server folders are accessible.');
            $viewData['crumbs'] = $this->errorCrumbs('', [], $scope, $libraryLevel);
            return Response::html($this->viewRenderer->render('partials/folder-picker.php', $viewData));
        }

        // The initial folder is read against the roots, as resolved and as configured, before
        // the disk is asked to resolve it. A request never makes the server reach a path, or a
        // share on another computer, that lies outside them.
        $start = $initial !== ''
            && $this->spelledWithin($initial, [...$roots, ...$this->guard->configuredLibraryRoots()], $scope)
            && $this->guard->isWithin($initial, $roots)
            && $this->allowedDestination($initial, $scope)
            ? (string) $this->rootGuard->realpath($initial)
            : '';
        $viewData = array_merge($viewData, $this->buildLevel($start, $roots, $scope, $multi, $libraryLevel));

        return Response::html($this->viewRenderer->render('partials/folder-picker.php', $viewData));
    }

    /**
     * GET /partials/folder-picker/children?path=<dir>
     *
     * Renders one directory level for the given path.
     * An empty path lists roots for multiple selection or multiple roots.
     *
     * A picker that asks with `library_level` also has the levels above its roots: `level`
     * set to `libraries` lists the libraries, and `library` with a library's id lists that
     * library's paths. A folder opened from those paths passes the same `library`, so its
     * crumbs lead back through that library rather than through Library Paths.
     *
     * The `realpath()` and {@see LibraryPathGuard::isWithin()} pair below is the sandbox.
     * It is what makes `?path=` unable to leave the selected server-owned scope, and it
     * resolves symlinks and `..` before deciding.
     */
    public function childrenPartial(Request $request): Response
    {
        $path = trim($request->getStringQuery('path'));
        $scope = $this->scope($request);
        $multi = $request->getBoolQuery('multi', false);
        $libraryLevel = $this->libraryLevel($request, $scope, $multi);
        $level = trim($request->getStringQuery('level'));
        $libraryId = $request->getIntQuery('library', 0);

        $this->logger->debug('childrenPartial: path=' . LogText::path($path), LogCategory::forClass(self::class));

        $roots = $this->roots($scope);
        // Asking for the roots marks a root whose storage gives no answer and leaves it out, so a
        // library folder on it would read as outside the allowed paths. It is still a folder the
        // picker may open, so the picker says its storage did not answer. The configured library
        // paths decide that without asking the disk.
        if ($path !== '' && $scope !== self::SCOPE_OUTSIDE_LIBRARIES && $this->guard->isInsideLibrary($path) && $this->rootGuard->isMarked($path)) {
            $this->logger->notice('childrenPartial: storage did not answer: ' . LogText::path($path), LogCategory::forClass(self::class));
            return $this->errorLevel(self::STORAGE_SILENT, $path, $this->guard->configuredLibraryRoots(), $scope, $libraryLevel, $level);
        }
        if ($roots === []) {
            $silent = $this->silentRootsMessage($scope);
            $this->logger->log($silent === null ? LogLevel::Warning : LogLevel::Notice, 'childrenPartial: no accessible roots' . ($silent === null ? '' : ', because their storage did not answer'), LogCategory::forClass(self::class));
            return $this->errorLevel($silent ?? 'No accessible root paths.', '', [], $scope, $libraryLevel, $level);
        }

        if ($path === '') {
            return Response::html($this->viewRenderer->render(
                'partials/folder-picker-rows.php',
                $this->buildLevel('', $roots, $scope, $multi, $libraryLevel, $level, $libraryId),
            ));
        }

        // The path is read against the roots before the disk is asked to resolve it, so a
        // request never makes the server reach a path, or a share on another computer, that
        // lies outside them. Every row the picker renders names a resolved path inside a root.
        $realPath = $this->spelledWithin($path, $roots, $scope) ? ($this->nearestThere($path, $roots, $scope) ?? false) : false;
        if ($realPath === false || !$this->guard->isWithin($realPath, $roots) || !$this->allowedDestination($realPath, $scope)) {
            $this->logger->notice('childrenPartial: path outside roots: ' . LogText::path($path), LogCategory::forClass(self::class));
            return $this->errorLevel('That folder is outside the allowed paths.', $path, $roots, $scope, $libraryLevel, $level);
        }

        $listed = $this->buildLevel($realPath, $roots, $scope, $multi, $libraryLevel, '', $libraryId);
        // A share can answer the folder's own check from its cache and give no answer to the
        // listing, which marks it, so a level that lists nothing on a share marked now says the
        // storage did not answer rather than that the folder has no subfolders.
        if ($listed['children'] === [] && $this->rootGuard->isMarked($realPath)) {
            $this->logger->notice('childrenPartial: storage stopped answering while listing: ' . LogText::path($realPath), LogCategory::forClass(self::class));
            return $this->errorLevel(self::STORAGE_SILENT, $path, $this->guard->configuredLibraryRoots(), $scope, $libraryLevel, $level);
        }

        return Response::html($this->viewRenderer->render('partials/folder-picker-rows.php', $listed));
    }

    /**
     * What a picker with no root to list says when every configured library path is on storage
     * that gave no answer, naming each path, as {@see STORAGE_SILENT} says for a folder inside
     * one, or null when that is not why. Saying that no path is configured would send a person
     * to Settings for a path that is already there. The paths are read as configured, so the
     * silent storage is not asked again, and a picker outside the libraries lists none of them.
     */
    private function silentRootsMessage(string $scope): ?string
    {
        $configured = $scope === self::SCOPE_OUTSIDE_LIBRARIES ? [] : $this->guard->configuredLibraryRoots();
        if ($configured === []) {
            return null;
        }
        foreach ($configured as $root) {
            if (!$this->rootGuard->isMarked($root)) {
                return null;
            }
        }
        $paths = array_map(self::nativeSpelling(...), $configured);
        $named = count($paths) < 3
            ? implode(' and ', $paths)
            : implode(', ', array_slice($paths, 0, -1)) . ', and ' . $paths[count($paths) - 1];

        return count($paths) === 1
            ? sprintf('The drive or share that holds %s did not answer, so its folders cannot be listed. Check that it is connected, then try again.', $named)
            : sprintf('The drives or shares that hold %s did not answer, so their folders cannot be listed. Check that they are connected, then try again.', $named);
    }

    /**
     * A level the picker cannot list: the crumbs of the way to it above the error, and no row,
     * so the person goes back up from the error without closing the picker. Nothing on it can
     * be chosen as the current folder.
     *
     * @param list<string> $crumbRoots the roots the crumbs are read against, as spelled, so a
     *        share that gives no answer is never asked
     */
    private function errorLevel(string $message, string $path, array $crumbRoots, string $scope, bool $libraryLevel, string $level): Response
    {
        return Response::html($this->viewRenderer->render('partials/folder-picker-rows.php', [
            'children'     => [],
            'crumbs'       => $this->errorCrumbs($path, $crumbRoots, $scope, $libraryLevel, $level),
            'parentPath'   => '',
            'level'        => '',
            'libraryId'    => 0,
            'errorMessage' => $message,
            'libraryLevel' => $libraryLevel,
        ]));
    }

    /**
     * The crumbs above an error: the way from the roots to the folder through the root that
     * holds it, or the roots and the folder's own name when no root holds it, and the roots
     * alone for the roots list, or the Libraries crumb alone for the libraries list. Each is read
     * from the spelling, without the disk.
     *
     * @param list<string> $crumbRoots
     * @return list<array{label: string, path: string, isCurrent: bool, level: string, library: int}>
     */
    private function errorCrumbs(string $path, array $crumbRoots, string $scope, bool $libraryLevel, string $level = ''): array
    {
        if ($libraryLevel && $path === '' && $level === self::LEVEL_LIBRARIES) {
            return [self::librariesCrumb(true)];
        }
        $normalized = $path === '' ? '' : self::nativeSpelling($path);
        $crumbRoots = array_map(self::nativeSpelling(...), $crumbRoots);
        if ($normalized !== '' && self::containingRoot($normalized, $crumbRoots) !== null) {
            return $this->buildCrumbs($normalized, $crumbRoots, $scope, true, $libraryLevel, null);
        }

        $crumbs = [['label' => self::rootsLabel($scope), 'path' => '', 'isCurrent' => $normalized === '', 'level' => '', 'library' => 0]];
        if ($normalized !== '') {
            $crumbs[] = ['label' => $this->rootLabel($normalized), 'path' => $normalized, 'isCurrent' => true, 'level' => '', 'library' => 0];
        }

        return $crumbs;
    }

    /**
     * A path as spelled, with `..` collapsed and the separators of this machine, which the
     * crumbs split on. A Linux name may hold a backslash, so only Windows turns slashes round.
     */
    private static function nativeSpelling(string $path): string
    {
        $collapsed = PathNormalizer::collapseTraversal($path);

        return HostPlatform::current()->isWindows() ? str_replace('/', '\\', $collapsed) : $collapsed;
    }

    /**
     * Whether the picker has the Libraries level above Library Paths. Only a picker of the
     * library paths that takes several folders, as Run Task's folder step does, asks for it,
     * because a check on a library checks every path it holds.
     */
    private function libraryLevel(Request $request, string $scope, bool $multi): bool
    {
        return $scope === self::SCOPE_LIBRARIES && $multi && $request->getBoolQuery('library_level', false);
    }

    /**
     * Builds the rows and breadcrumbs for a validated directory or the root entry point.
     *
     * With the Libraries level on, `$level` names the libraries list or one library's paths
     * when `$path` is empty, and `$libraryId` is the library a folder level was opened from.
     *
     * @param list<string> $roots
     * @return array{children: list<array{name: string, path: string, libraryNames?: list<string>}>|list<array{name: string, path: string, libraryId: int, paths: list<string>}>, crumbs: list<array{label: string, path: string, isCurrent: bool, level: string, library: int}>, parentPath: string, level: string, libraryId: int, multi: bool, libraryLevel: bool}
     */
    private function buildLevel(string $path, array $roots, string $scope, bool $multi, bool $libraryLevel = false, string $level = '', int $libraryId = 0): array
    {
        if ($libraryLevel && $path === '' && $level === self::LEVEL_LIBRARIES) {
            return [
                'children'   => $this->libraryRows($roots),
                'crumbs'     => [self::librariesCrumb(true)],
                'parentPath' => '',
                'level'      => self::LEVEL_LIBRARIES,
                'libraryId'  => 0,
            ] + self::levelShape($multi, $libraryLevel);
        }

        $library = $libraryLevel && $libraryId > 0 ? $this->library($libraryId, $roots) : null;
        if ($library !== null && $path === '' && $level === self::LEVEL_LIBRARY) {
            return [
                'children'   => $this->rootsAsRows($library['roots']),
                'crumbs'     => [self::librariesCrumb(false), self::libraryCrumb($library, true)],
                'parentPath' => '',
                'level'      => self::LEVEL_LIBRARY,
                'libraryId'  => $library['id'],
            ] + self::levelShape($multi, $libraryLevel);
        }

        if ($path === '' && ($multi || count($roots) > 1)) {
            return [
                'children'   => $this->destinationRows($this->rootRows($roots, $scope), $scope),
                'crumbs'     => [['label' => self::rootsLabel($scope), 'path' => '', 'isCurrent' => true, 'level' => '', 'library' => 0]],
                'parentPath' => '',
                'level'      => '',
                'libraryId'  => 0,
            ] + self::levelShape($multi, $libraryLevel);
        }

        $target = $path === '' ? $roots[0] : $path;
        // A folder keeps the library it was opened from only while it lies in one of its paths.
        $containingRoot = self::containingRoot($target, $roots);
        if ($library !== null && ($containingRoot === null || !in_array($containingRoot, $library['roots'], true))) {
            $library = null;
        }

        return [
            'children'   => $this->destinationRows($this->guard->listChildDirectories($target), $scope),
            'crumbs'     => $this->buildCrumbs($target, $roots, $scope, $multi, $libraryLevel, $library),
            'parentPath' => $target,
            'level'      => '',
            'libraryId'  => $library['id'] ?? 0,
        ] + self::levelShape($multi, $libraryLevel);
    }

    /**
     * What the rows partial draws besides the rows: whether the list's header row has the check
     * box that checks every row shown, which a picker of several folders has, and whether the bar
     * above the list has the switch between Libraries and Library Paths.
     *
     * @return array{multi: bool, libraryLevel: bool}
     */
    private static function levelShape(bool $multi, bool $libraryLevel): array
    {
        return ['multi' => $multi, 'libraryLevel' => $libraryLevel];
    }

    /** The crumb of the roots list: Library Paths for the libraries scope, Computer for the rest. */
    private static function rootsLabel(string $scope): string
    {
        return $scope === self::SCOPE_LIBRARIES ? self::LABEL_LIBRARY_PATHS : self::LABEL_COMPUTER;
    }

    /** @return array{label: string, path: string, isCurrent: bool, level: string, library: int} */
    private static function librariesCrumb(bool $isCurrent): array
    {
        return ['label' => self::LABEL_LIBRARIES, 'path' => '', 'isCurrent' => $isCurrent, 'level' => self::LEVEL_LIBRARIES, 'library' => 0];
    }

    /**
     * @param array{id: int, name: string, roots: list<string>} $library
     * @return array{label: string, path: string, isCurrent: bool, level: string, library: int}
     */
    private static function libraryCrumb(array $library, bool $isCurrent): array
    {
        return ['label' => $library['name'], 'path' => '', 'isCurrent' => $isCurrent, 'level' => self::LEVEL_LIBRARY, 'library' => $library['id']];
    }

    /**
     * Every library with those of its paths that are among the roots, in the order of the
     * Libraries settings page.
     *
     * @param list<string> $roots
     * @return list<array{id: int, name: string, roots: list<string>}>
     */
    private function libraries(array $roots): array
    {
        $libraries = [];
        foreach ($this->guard->librariesWithRoots() as $library) {
            $library['roots'] = array_values(array_filter($library['roots'], static fn(string $root): bool => in_array($root, $roots, true)));
            $libraries[] = $library;
        }

        return $libraries;
    }

    /**
     * @param list<string> $roots
     * @return array{id: int, name: string, roots: list<string>}|null
     */
    private function library(int $libraryId, array $roots): ?array
    {
        foreach ($this->libraries($roots) as $library) {
            if ($library['id'] === $libraryId) {
                return $library;
            }
        }

        return null;
    }

    /**
     * The rows of the Libraries level, each a library with the paths its check box checks.
     *
     * @param list<string> $roots
     * @return list<array{name: string, path: string, libraryId: int, paths: list<string>}>
     */
    private function libraryRows(array $roots): array
    {
        $rows = [];
        foreach ($this->libraries($roots) as $library) {
            $rows[] = ['name' => $library['name'], 'path' => '', 'libraryId' => $library['id'], 'paths' => $library['roots']];
        }

        return $rows;
    }

    /**
     * The libraries and their paths that folder-picker.js reads to say what is checked.
     *
     * @param list<string> $roots
     * @return list<array{id: int, name: string, paths: list<string>}>
     */
    private function librariesForTheScript(array $roots): array
    {
        $libraries = [];
        foreach ($this->libraries($roots) as $library) {
            $libraries[] = ['id' => $library['id'], 'name' => $library['name'], 'paths' => $library['roots']];
        }

        return $libraries;
    }

    /**
     * The roots as rows. On Library Paths each row names the libraries its path belongs to, which
     * the list shows in its Library column, so every path reads as part of its library.
     *
     * @param list<string> $roots
     * @return list<array{name: string, path: string, libraryNames?: list<string>}>
     */
    private function rootRows(array $roots, string $scope): array
    {
        $rows = $this->rootsAsRows($roots);
        if ($scope !== self::SCOPE_LIBRARIES) {
            return $rows;
        }

        /** @var array<string, list<string>> $owners */
        $owners = [];
        foreach ($this->guard->librariesWithRoots() as $library) {
            foreach ($library['roots'] as $root) {
                if (!in_array($library['name'], $owners[$root] ?? [], true)) {
                    $owners[$root][] = $library['name'];
                }
            }
        }
        foreach ($rows as $index => $row) {
            $rows[$index]['libraryNames'] = $owners[$row['path']] ?? [];
        }

        return $rows;
    }

    /**
     * Represents each root as a browsable row.
     *
     * @param list<string> $roots
     * @return list<array{name: string, path: string}>
     */
    private function rootsAsRows(array $roots): array
    {
        $rows = [];
        foreach ($roots as $root) {
            $rows[] = ['name' => $this->rootLabel($root), 'path' => $root];
        }
        return $rows;
    }

    /**
     * The root `$realPath` lies in, the longest when roots nest, or null for none.
     *
     * @param list<string> $roots
     */
    private static function containingRoot(string $realPath, array $roots): ?string
    {
        $containingRoot = null;
        foreach ($roots as $root) {
            $rootPath = LibraryPathGuard::preserveFilesystemRoot($root);
            $rootComparison = rtrim($rootPath, DIRECTORY_SEPARATOR);
            $pathComparison = rtrim($realPath, DIRECTORY_SEPARATOR);
            if ($pathComparison !== $rootComparison
                && !str_starts_with($pathComparison . DIRECTORY_SEPARATOR, $rootComparison . DIRECTORY_SEPARATOR)) {
                continue;
            }
            // Prefer the longest matching root (LibraryRepository disallows
            // overlapping paths, but stay defensive).
            if ($containingRoot === null || strlen($rootPath) > strlen($containingRoot)) {
                $containingRoot = $rootPath;
            }
        }

        return $containingRoot;
    }

    /**
     * Builds breadcrumbs from the roots list to the current directory.
     * Multiple selection includes the roots list when only one root exists.
     *
     * With the Libraries level on, the trail starts at Libraries, and a folder opened from a
     * library's paths goes through that library rather than through Library Paths.
     *
     * @param list<string> $roots
     * @param array{id: int, name: string, roots: list<string>}|null $library
     * @return list<array{label: string, path: string, isCurrent: bool, level: string, library: int}>
     */
    private function buildCrumbs(string $realPath, array $roots, string $scope, bool $multi, bool $libraryLevel, ?array $library): array
    {
        $containingRoot = self::containingRoot($realPath, $roots);
        if ($containingRoot === null) {
            return [];
        }

        // A folder opened from a library goes back through Libraries and that library. Any other
        // goes back through Library Paths, and the switch beside the crumbs leads to Libraries.
        $crumbs = [];
        if ($library !== null) {
            $crumbs[] = self::librariesCrumb(false);
            $crumbs[] = self::libraryCrumb($library, false);
        } elseif ($multi || count($roots) > 1) {
            $crumbs[] = ['label' => self::rootsLabel($scope), 'path' => '', 'isCurrent' => false, 'level' => '', 'library' => 0];
        }

        $libraryId = $library['id'] ?? 0;
        $rootLabel = $this->rootLabel($containingRoot);
        $crumbs[] = ['label' => $rootLabel, 'path' => $containingRoot, 'isCurrent' => $containingRoot === $realPath, 'level' => '', 'library' => $libraryId];

        if ($containingRoot !== $realPath) {
            $relative = trim(substr($realPath, strlen($containingRoot)), DIRECTORY_SEPARATOR);
            $segments = $relative === '' ? [] : explode(DIRECTORY_SEPARATOR, $relative);
            $cumulative = $containingRoot;
            $lastIndex = count($segments) - 1;
            foreach ($segments as $i => $segment) {
                $cumulative = rtrim($cumulative, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $segment;
                $crumbs[] = ['label' => $segment, 'path' => $cumulative, 'isCurrent' => $i === $lastIndex, 'level' => '', 'library' => $libraryId];
            }
        }

        return $crumbs;
    }

    /**
     * @return list<string>
     */
    private function roots(string $scope): array
    {
        $roots = match ($scope) {
            self::SCOPE_LIBRARIES => $this->guard->libraryRoots(),
            self::SCOPE_LIBRARY_PATH => $this->serverFilesystemRoots->libraryPathRoots(),
            default => $this->serverFilesystemRoots->roots(),
        };
        return array_values(array_filter($roots, fn(string $root): bool => $this->allowedDestination($root, $scope)));
    }

    /**
     * The resolved path of `$path`, or of the nearest folder above it that is still there when a
     * run moved or removed it since the picker listed it, as Shorten the Title Folder moves a
     * title folder. The climb stops at the first folder spelled outside `$roots`, so it never
     * asks the disk about a path the roots do not hold, and at a disk that gives no answer, which
     * says nothing about whether the folder is there. Null means none is there to list.
     *
     * @param list<string> $roots
     */
    private function nearestThere(string $path, array $roots, string $scope): ?string
    {
        while (true) {
            $real = $this->rootGuard->realpath($path);
            if ($real !== false) {
                return $real;
            }
            $parent = dirname($path);
            if ($parent === $path || !$this->spelledWithin($parent, $roots, $scope)) {
                return null;
            }
            $path = $parent;
        }
    }

    /**
     * Whether `$path` is spelled inside `$roots`. The library path scope alone may start at `/`.
     *
     * @param list<string> $roots
     */
    private function spelledWithin(string $path, array $roots, string $scope): bool
    {
        return $scope === self::SCOPE_LIBRARY_PATH
            ? $this->serverFilesystemRoots->spellsLibraryPathFolder($path, $roots)
            : PathGuard::isAllowed($path, $roots);
    }

    private function scope(Request $request): string
    {
        return match (trim($request->getStringQuery('scope'))) {
            self::SCOPE_SERVER => self::SCOPE_SERVER,
            self::SCOPE_OUTSIDE_LIBRARIES => self::SCOPE_OUTSIDE_LIBRARIES,
            self::SCOPE_LIBRARY_PATH => self::SCOPE_LIBRARY_PATH,
            default => self::SCOPE_LIBRARIES,
        };
    }

    /** Excludes library paths and symlink targets from the outside-libraries picker. */
    private function allowedDestination(string $path, string $scope): bool
    {
        if ($scope !== self::SCOPE_OUTSIDE_LIBRARIES) {
            return true;
        }
        $real = $this->rootGuard->landingPath($path) ?? false;
        return $real !== false && !$this->guard->isInsideLibrary($path) && !$this->guard->isInsideLibrary($real) && !$this->guard->isWithin($real, $this->guard->libraryRoots());
    }

    /**
     * @param list<array{name: string, path: string}> $rows
     * @return list<array{name: string, path: string}>
     */
    private function destinationRows(array $rows, string $scope): array
    {
        return array_values(array_filter($rows, fn(array $row): bool => $this->allowedDestination($row['path'], $scope)));
    }

    /** A root's last segment, or for a drive its letter and colon, as Windows names a drive. */
    private function rootLabel(string $root): string
    {
        if (preg_match('/^([A-Za-z]):[\\\\\/]?$/', $root, $drive) === 1) {
            return strtoupper($drive[1]) . ':';
        }

        $label = basename(LibraryPathGuard::preserveFilesystemRoot($root));

        return $label !== '' ? $label : $root;
    }
}
