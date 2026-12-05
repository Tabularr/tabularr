<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Model\Library;
use App\Config\Model\LibraryDefaultView;
use App\Config\Registry\LibraryRegistry;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Web\Services\LibraryViews;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see LibraryViews}, which says the view the Media page shows for a library selection.
 */
final class LibraryViewsTest extends TestCase
{
    private const array VIEWS = [
        7 => ['view' => 'flat', 'name' => 'Movies'],
        8 => ['view' => 'folder', 'name' => 'TV Shows'],
        9 => ['view' => 'folder', 'name' => 'Anime'],
    ];

    /** One library names its view, and several do when every one names the same view. */
    public function testASelectionShowsTheViewItsLibrariesAgreeOn(): void
    {
        self::assertSame(['view' => 'flat', 'libraries' => ['Movies']], LibraryViews::forSelection([7], self::VIEWS));
        self::assertSame(['view' => 'folder', 'libraries' => ['TV Shows', 'Anime']], LibraryViews::forSelection([8, 9], self::VIEWS));
    }

    /** All Libraries, a library on Last Used, and libraries that name different views leave the person's own view. */
    public function testASelectionThatAgreesOnNoViewNamesNone(): void
    {
        self::assertNull(LibraryViews::forSelection([], self::VIEWS));
        self::assertNull(LibraryViews::forSelection([10], self::VIEWS));
        self::assertNull(LibraryViews::forSelection([8, 10], self::VIEWS));
        self::assertNull(LibraryViews::forSelection([7, 8], self::VIEWS));
    }

    /**
     * The view of each library that names one comes from config.json, and the id from the tables,
     * which the Media page's library menu uses. A library on Last Used, and one config.json does
     * not hold, is left out.
     */
    public function testEachLibraryIsFoundByItsIdInTheTables(): void
    {
        $repository = self::createStub(LibraryRepository::class);
        $repository->method('listLibraries')->willReturn(Result::successWithArray([
            ['id' => 7, 'config_key' => 'movies', 'name' => 'Movies'],
            ['id' => 8, 'config_key' => 'tv', 'name' => 'TV Shows'],
            ['id' => 9, 'config_key' => 'gone', 'name' => 'Gone'],
        ]));
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('getLibraries')->willReturn([
            new Library('movies', 'Movies', '', [], defaultView: LibraryDefaultView::Flat),
            new Library('TV', 'TV Shows', '', []),
        ]);

        $views = new LibraryViews($repository, $registry, self::createStub(ResultHandler::class));

        self::assertSame([7 => ['view' => 'flat', 'name' => 'Movies']], $views->byId());
    }

    /** A library list that cannot be read names no view, so the page shows the person's own. */
    public function testAnUnreadableLibraryListNamesNoView(): void
    {
        $repository = self::createStub(LibraryRepository::class);
        $repository->method('listLibraries')->willReturn(Result::databaseFailure('locked'));
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('getLibraries')->willReturn([new Library('movies', 'Movies', '', [], defaultView: LibraryDefaultView::Flat)]);

        self::assertSame([], (new LibraryViews($repository, $registry, self::createStub(ResultHandler::class)))->byId());
    }
}
