<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Registry\LibraryRegistry;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;

/**
 * The view the Media page shows for a library selection, from the Default View each library
 * names in the Add Library and Edit Library dialogs.
 *
 * config.json holds each library's Default View, and the Media page's library menu names a
 * library by its id in the tables, so {@see byId()} joins the two by the library's config key.
 * `app/library-view` applies the same rule as {@see forSelection()} in the browser, with the
 * map the page carries.
 */
class LibraryViews
{
    public function __construct(
        private readonly LibraryRepository $libraryRepository,
        private readonly LibraryRegistry   $libraryRegistry,
        private readonly ResultHandler     $resultHandler,
    ) {}

    /**
     * The view and the name of each library that names a view, by its id in the tables. A
     * library on Last Used is left out, and so is every library while the list cannot be read.
     *
     * @return array<int, array{view: string, name: string}>
     */
    public function byId(): array
    {
        $views = [];
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            $view = $library->defaultView->view();
            if ($view !== null) {
                $views[strtolower($library->id)] = $view;
            }
        }
        if ($views === []) {
            return [];
        }

        $rows = $this->libraryRepository->listLibraries()->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return [];
        }
        $byId = [];
        foreach ($rows->getValue() as $row) {
            $row = is_array($row) ? $row : [];
            $id = Cast::toInt($row['id'] ?? 0);
            $view = $views[strtolower(Cast::toString($row['config_key'] ?? ''))] ?? null;
            if ($id > 0 && $view !== null) {
                $byId[$id] = ['view' => $view, 'name' => Cast::toString($row['name'] ?? '')];
            }
        }

        return $byId;
    }

    /**
     * The view a selection of libraries shows and the names of the libraries that set it, or null
     * when the person's own view applies. One library sets its view when it names one, and
     * several set theirs when every one names the same view. All Libraries, an empty selection,
     * names none.
     *
     * @param list<int> $libraryIds
     * @param array<int, array{view: string, name: string}> $byId what {@see byId()} returns
     * @return array{view: string, libraries: list<string>}|null
     */
    public static function forSelection(array $libraryIds, array $byId): ?array
    {
        $view = null;
        $names = [];
        foreach ($libraryIds as $id) {
            $named = $byId[$id] ?? null;
            if ($named === null || ($view !== null && $named['view'] !== $view)) {
                return null;
            }
            $view = $named['view'];
            $names[] = $named['name'];
        }

        return $view === null ? null : ['view' => $view, 'libraries' => $names];
    }
}
