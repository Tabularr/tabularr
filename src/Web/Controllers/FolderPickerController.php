<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\PathGuard;
use App\Library\Access\LibraryPathGuard;
use App\Web\Config\Icon;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\EmptyState;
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
    private const string SCOPE_LIBRARIES = 'libraries';
    private const string SCOPE_SERVER = 'server';
    private const string SCOPE_OUTSIDE_LIBRARIES = 'outside-libraries';
    private const string SCOPE_LIBRARY_PATH = 'library-path';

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
        ];

        if ($roots === []) {
            $this->logger->warning('shellPartial: no accessible roots', LogCategory::forClass(self::class));
            $viewData['errorMessage'] = $scope === self::SCOPE_LIBRARIES
                ? 'No library paths are configured.'
                : 'No server folders are accessible.';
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
        $viewData = array_merge($viewData, $this->buildLevel($start, $roots, $scope, $multi));

        return Response::html($this->viewRenderer->render('partials/folder-picker.php', $viewData));
    }

    /**
     * GET /partials/folder-picker/children?path=<dir>
     *
     * Renders one directory level for the given path.
     * An empty path lists roots for multiple selection or multiple roots.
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

        $this->logger->debug('childrenPartial: path=' . $path, LogCategory::forClass(self::class));

        $roots = $this->roots($scope);
        if ($roots === []) {
            $this->logger->warning('childrenPartial: no accessible roots', LogCategory::forClass(self::class));
            return Response::html(EmptyState::line('No accessible root paths.', Icon::ErrorAlert, error: true));
        }

        if ($path === '') {
            return Response::html($this->viewRenderer->render(
                'partials/folder-picker-rows.php',
                $this->buildLevel('', $roots, $scope, $multi),
            ));
        }

        // The path is read against the roots before the disk is asked to resolve it, so a
        // request never makes the server reach a path, or a share on another computer, that
        // lies outside them. Every row the picker renders names a resolved path inside a root.
        $realPath = $this->spelledWithin($path, $roots, $scope) ? ($this->rootGuard->realpath($path) ?? false) : false;
        if ($realPath === false || !$this->guard->isWithin($realPath, $roots) || !$this->allowedDestination($realPath, $scope)) {
            $this->logger->notice('childrenPartial: path outside roots: ' . $path, LogCategory::forClass(self::class));
            return Response::html(EmptyState::line('That folder is outside the allowed paths.', Icon::ErrorAlert, error: true));
        }

        return Response::html($this->viewRenderer->render(
            'partials/folder-picker-rows.php',
            $this->buildLevel($realPath, $roots, $scope, $multi),
        ));
    }


    /**
     * Builds the rows and breadcrumbs for a validated directory or the root entry point.
     *
     * @param list<string> $roots
     * @return array{children: list<array{name: string, path: string}>, crumbs: list<array{label: string, path: string, isCurrent: bool}>, parentPath: string}
     */
    private function buildLevel(string $path, array $roots, string $scope, bool $multi): array
    {
        if ($path === '' && ($multi || count($roots) > 1)) {
            return [
                'children'   => $this->destinationRows($this->rootsAsRows($roots), $scope),
                'crumbs'     => [[
                    'label' => $scope !== self::SCOPE_LIBRARIES ? 'Computer' : 'Libraries',
                    'path' => '',
                    'isCurrent' => true,
                ]],
                'parentPath' => '',
            ];
        }

        $target = $path === '' ? $roots[0] : $path;

        return [
            'children'   => $this->destinationRows($this->guard->listChildDirectories($target), $scope),
            'crumbs'     => $this->buildCrumbs($target, $roots, $scope, $multi),
            'parentPath' => $target,
        ];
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
     * Builds breadcrumbs from the roots list to the current directory.
     * Multiple selection includes the roots list when only one root exists.
     *
     * @param list<string> $roots
     * @return list<array{label: string, path: string, isCurrent: bool}>
     */
    private function buildCrumbs(string $realPath, array $roots, string $scope, bool $multi): array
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

        if ($containingRoot === null) {
            return [];
        }

        $crumbs = [];
        if ($multi || count($roots) > 1) {
            $crumbs[] = [
                'label' => $scope !== self::SCOPE_LIBRARIES ? 'Computer' : 'Libraries',
                'path' => '',
                'isCurrent' => false,
            ];
        }

        $rootLabel = $this->rootLabel($containingRoot);
        $crumbs[] = ['label' => $rootLabel, 'path' => $containingRoot, 'isCurrent' => $containingRoot === $realPath];

        if ($containingRoot !== $realPath) {
            $relative = trim(substr($realPath, strlen($containingRoot)), DIRECTORY_SEPARATOR);
            $segments = $relative === '' ? [] : explode(DIRECTORY_SEPARATOR, $relative);
            $cumulative = $containingRoot;
            $lastIndex = count($segments) - 1;
            foreach ($segments as $i => $segment) {
                $cumulative = rtrim($cumulative, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $segment;
                $crumbs[] = ['label' => $segment, 'path' => $cumulative, 'isCurrent' => $i === $lastIndex];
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
