<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The folder picker keeps navigation and selection as separate controls.
 */
final class FolderPickerViewTest extends TestCase
{
    private ViewRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new CheckedViewRenderer(__DIR__ . '/../../../../src/Web/Views');
    }

    public function testRowsUseBreadcrumbChevronsAndSeparateSelectionFromNavigation(): void
    {
        $html = $this->renderer->render('partials/folder-picker-rows.php', [
            'children' => [['name' => 'backup', 'path' => '/media/backup']],
            'crumbs' => [
                ['label' => '/', 'path' => '/', 'isCurrent' => false],
                ['label' => 'media', 'path' => '/media', 'isCurrent' => true],
            ],
            'parentPath' => '/media',
        ]);

        self::assertStringContainsString('folder-picker__crumb-sep" aria-hidden="true">›</span>', $html);
        self::assertStringNotContainsString('folder-picker__crumb-sep" aria-hidden="true">/</span>', $html);
        self::assertStringContainsString('data-fp-up', $html);
        self::assertStringContainsString('data-path="/"', $html);
        self::assertStringContainsString('class="folder-picker__row-select" data-fp-checkbox', $html);
        self::assertStringContainsString('class="folder-picker__row-open" data-fp-enter', $html);
        self::assertStringContainsString('btn--icon folder-picker__up', $html);
    }

    /**
     * A level that could not be listed keeps its crumbs and the Up button above the error, so
     * the person goes back up without closing the picker, and draws no row.
     */
    public function testAnErrorStandsUnderTheCrumbsInPlaceOfTheRows(): void
    {
        $html = $this->renderer->render('partials/folder-picker-rows.php', [
            'children' => [],
            'crumbs' => [
                ['label' => 'Library Paths', 'path' => '', 'isCurrent' => false, 'level' => '', 'library' => 0],
                ['label' => 'Series', 'path' => '/media/Series', 'isCurrent' => false, 'level' => '', 'library' => 0],
                ['label' => 'Show', 'path' => '/media/Series/Show', 'isCurrent' => true, 'level' => '', 'library' => 0],
            ],
            'parentPath' => '',
            'errorMessage' => 'The drive that holds this folder did not answer.',
        ]);

        self::assertMatchesRegularExpression('~data-fp-up\s+data-path="/media/Series"~', $html);
        self::assertStringContainsString('data-fp-crumb', $html);
        self::assertLessThan(strpos($html, 'did not answer'), strpos($html, 'data-fp-breadcrumb'));
        self::assertMatchesRegularExpression('~<div class="folder-picker__rows" data-fp-rows data-parent-path=""[^>]*>\s*<[^>]*empty-state--error~', $html);
        self::assertStringNotContainsString('This folder has no subfolders.', $html);
    }

    /** The shell with no root to reach draws its error the same way, under the crumbs. */
    public function testTheShellErrorStandsUnderTheCrumbs(): void
    {
        $html = $this->renderer->render('partials/folder-picker.php', [
            'multi' => true, 'name' => '', 'target' => '', 'pickerId' => '', 'scope' => 'libraries', 'selectCurrent' => false,
            'fill' => false, 'flush' => false, 'children' => [], 'parentPath' => '', 'libraryLevel' => false, 'libraries' => [],
            'crumbs' => [['label' => 'Library Paths', 'path' => '', 'isCurrent' => true, 'level' => '', 'library' => 0]],
            'errorMessage' => 'No library paths are configured.',
        ]);

        self::assertStringContainsString('data-fp-level', $html);
        self::assertLessThan(strpos($html, 'No library paths are configured.'), strpos($html, 'data-fp-breadcrumb'));
    }

    /**
     * A library row checks its paths and opens their list, a library with no path to reach says
     * so, and the crumbs and the Up button name the level they lead to.
     */
    public function testTheLibrariesLevelDrawsALibraryRowThatHoldsItsPaths(): void
    {
        $html = $this->renderer->render('partials/folder-picker-rows.php', [
            'children' => [
                ['name' => 'Films', 'path' => '', 'libraryId' => 7, 'paths' => ['/media/a/Movies', '/media/b/Movies']],
                ['name' => 'Lost', 'path' => '', 'libraryId' => 3, 'paths' => []],
            ],
            'crumbs' => [['label' => 'Libraries', 'path' => '', 'isCurrent' => true, 'level' => 'libraries', 'library' => 0]],
            'parentPath' => '',
            'level' => 'libraries',
            'libraryId' => 0,
        ]);

        self::assertStringContainsString('data-fp-library="7"', $html);
        self::assertStringContainsString('data-paths="[&quot;/media/a/Movies&quot;,&quot;/media/b/Movies&quot;]"', $html);
        self::assertStringContainsString('aria-label="Add the Films library to selection">', $html);
        self::assertStringContainsString('aria-label="Add the Lost library to selection" disabled>', $html);
        self::assertStringContainsString('Tabularr cannot reach its folders', $html);
        self::assertStringContainsString('data-level="libraries" data-library="0">', $html);
        self::assertStringNotContainsString('data-fp-folder', $html);
    }

    /**
     * Every list starts with a header row that names its columns. In a picker of several folders
     * its check box checks every row shown, and the Libraries level draws no row that leads
     * elsewhere, so the header row is always first.
     */
    public function testEveryListStartsWithAHeaderRowWhoseBoxChecksTheRowsShown(): void
    {
        $level = fn(string $level, array $children, bool $multi): string => $this->renderer->render('partials/folder-picker-rows.php', [
            'children' => $children,
            'crumbs' => [['label' => 'Libraries', 'path' => '', 'isCurrent' => true, 'level' => 'libraries', 'library' => 0]],
            'parentPath' => '',
            'level' => $level,
            'libraryId' => 0,
            'multi' => $multi,
            'libraryLevel' => true,
        ]);
        $libraries = $level('libraries', [['name' => 'Films', 'path' => '', 'libraryId' => 7, 'paths' => ['/media/Movies']]], true);
        $folders = $level('', [['name' => 'Movies', 'path' => '/media/Movies']], true);
        $single = $level('', [['name' => 'Movies', 'path' => '/media/Movies']], false);

        self::assertMatchesRegularExpression('~<div class="folder-picker__rows"[^>]*>\s*<div class="folder-picker__head" data-fp-head>\s*<button type="button" class="folder-picker__row-select" data-fp-select-all aria-pressed="false"\s+aria-label="Select every library in this list">~', $libraries);
        self::assertStringContainsString('<span class="folder-picker__head-name">Library</span>', $libraries);
        self::assertStringNotContainsString('All Library Paths', $libraries);
        self::assertStringContainsString('aria-label="Select every folder in this list"', $folders);
        self::assertStringContainsString('<span class="folder-picker__head-name">Folder</span>', $folders);
        self::assertStringContainsString('data-fp-head', $single);
        self::assertStringNotContainsString('data-fp-select-all', $single, 'a picker of one folder has nothing to check all of');
        self::assertStringNotContainsString('data-fp-head', $level('libraries', [], true));
    }

    /**
     * Run Task's bar has a switch between Libraries and Library Paths beside the breadcrumb, which
     * shows the list on screen as chosen. A picker without the Libraries level has none.
     */
    public function testTheSwitchBesideTheBreadcrumbLeadsBetweenLibrariesAndLibraryPaths(): void
    {
        $render = fn(string $level, int $libraryId, bool $libraryLevel): string => $this->renderer->render('partials/folder-picker-rows.php', [
            'children' => [['name' => 'Movies', 'path' => '/media/Movies']],
            'crumbs' => [['label' => 'Library Paths', 'path' => '', 'isCurrent' => true, 'level' => '', 'library' => 0]],
            'parentPath' => '',
            'level' => $level,
            'libraryId' => $libraryId,
            'multi' => true,
            'libraryLevel' => $libraryLevel,
        ]);

        $paths = $render('', 0, true);
        self::assertMatchesRegularExpression('~data-fp-breadcrumb>.*<div class="segmented-control segmented-control--sm folder-picker__view-switch"~s', $paths);
        self::assertMatchesRegularExpression('~class="segmented-control__item" data-fp-crumb\s+data-path="" data-level="libraries" data-library="0" aria-pressed="false">Libraries</button>~', $paths);
        self::assertMatchesRegularExpression('~class="segmented-control__item is-active" data-fp-crumb\s+data-path="" data-level="" data-library="0" aria-pressed="true">Library Paths</button>~', $paths);
        self::assertStringContainsString('aria-pressed="true">Libraries</button>', $render('library', 7, true));
        self::assertStringContainsString('aria-pressed="true">Libraries</button>', $render('', 7, true), 'a folder opened from a library');
        self::assertStringNotContainsString('folder-picker__view-switch', $render('', 0, false));
    }

    /**
     * On Library Paths every row names its libraries in the Library column, which the header
     * names, without "in the" and "library", and a path in two libraries names both.
     */
    public function testEveryLibraryPathNamesItsLibrariesInTheLibraryColumn(): void
    {
        $html = $this->renderer->render('partials/folder-picker-rows.php', [
            'children' => [
                ['name' => 'Movies', 'path' => '/media/a/Movies', 'libraryNames' => ['Films']],
                ['name' => 'KIDS', 'path' => '/media/KIDS', 'libraryNames' => ['Kids Shows', 'Kids Movies']],
                ['name' => 'Mixed', 'path' => '/media/Mixed', 'libraryNames' => ['A', 'B', 'C']],
            ],
            'crumbs' => [['label' => 'Library Paths', 'path' => '', 'isCurrent' => true, 'level' => '', 'library' => 0]],
            'parentPath' => '',
            'multi' => true,
        ]);

        self::assertStringContainsString('<span class="folder-picker__head-library">Library</span>', $html);
        self::assertStringContainsString('<span class="folder-picker__row-library" title="Films" data-title-value><bdi>Films</bdi></span>', $html);
        self::assertStringContainsString('<bdi>Kids Shows and Kids Movies</bdi>', $html);
        self::assertStringContainsString('<bdi>A, B, and C</bdi>', $html);
        self::assertStringNotContainsString('in the ', $html);
        self::assertStringNotContainsString('folder-picker__head-library', $this->renderer->render('partials/folder-picker-rows.php', [
            'children' => [['name' => 'Movies', 'path' => '/media/Movies']],
            'crumbs' => [],
            'parentPath' => '/media',
        ]), 'a folder inside a library path has no Library column');
    }

    /**
     * A library's name in the Library column keeps its text direction to itself, so a
     * right-to-left name does not turn what follows it around, and shows whole on hover, because
     * a long name is cut short.
     */
    public function testALibraryNameIsIsolatedAndShowsWholeOnHover(): void
    {
        $name = "\u{202E}Films " . str_repeat('x', 300);
        $html = $this->renderer->render('partials/folder-picker-rows.php', [
            'children' => [['name' => 'Movies', 'path' => '/media/a/Movies', 'libraryNames' => [$name]]],
            'crumbs' => [['label' => 'Library Paths', 'path' => '', 'isCurrent' => true, 'level' => '', 'library' => 0]],
            'parentPath' => '',
        ]);

        self::assertStringContainsString('<bdi>' . $name . '</bdi></span>', $html);
        self::assertStringContainsString('title="' . $name . '" data-title-value>', $html);
    }

    public function testOnlyAPickerWithTheLibrariesLevelCarriesTheLibraries(): void
    {
        $data = [
            'multi' => true, 'name' => '', 'target' => '', 'pickerId' => '', 'scope' => 'libraries', 'selectCurrent' => false,
            'children' => [], 'crumbs' => [], 'parentPath' => '', 'errorMessage' => '',
        ];

        $plain = $this->renderer->render('partials/folder-picker.php', $data);
        $leveled = $this->renderer->render('partials/folder-picker.php', [
            'libraryLevel' => true,
            'libraries' => [['id' => 7, 'name' => 'Films', 'paths' => ['/media/Movies']]],
        ] + $data);

        self::assertStringNotContainsString('data-library-level', $plain);
        self::assertStringContainsString('data-library-level="1" data-libraries="[{&quot;id&quot;:7,&quot;name&quot;:&quot;Films&quot;,&quot;paths&quot;:[&quot;/media/Movies&quot;]}]"', $leveled);
    }

    public function testFooterNamesSingleAndMultiSelectActions(): void
    {
        $data = [
            'name' => '',
            'target' => '',
            'pickerId' => '',
            'scope' => 'libraries',
            'selectCurrent' => true,
            'children' => [],
            'crumbs' => [],
            'parentPath' => '/media',
            'errorMessage' => '',
        ];

        $single = $this->renderer->render('partials/folder-picker.php', ['multi' => false] + $data);
        $multi = $this->renderer->render('partials/folder-picker.php', ['multi' => true] + $data);

        self::assertStringContainsString('Choose This Folder', $single);
        self::assertStringNotContainsString('Add this folder', $multi);
        self::assertStringNotContainsString('data-fp-select-current', $multi);
        self::assertStringContainsString('data-fp-clear', $multi);
        self::assertStringContainsString('>Clear</button>', $multi);
        self::assertStringNotContainsString('data-fp-select-all', $multi, 'the header row checks every row, so the footer does not');
    }

    public function testSizesAreWrittenOnTheRootOnlyWhenAsked(): void
    {
        $data = [
            'multi' => false,
            'name' => '',
            'target' => '',
            'pickerId' => '',
            'scope' => 'libraries',
            'selectCurrent' => false,
            'children' => [],
            'crumbs' => [],
            'parentPath' => '/media',
            'errorMessage' => '',
        ];

        $plain = $this->renderer->render('partials/folder-picker.php', $data);
        $sized = $this->renderer->render('partials/folder-picker.php', ['fill' => true, 'flush' => true] + $data);

        self::assertStringContainsString('<div class="folder-picker"', $plain);
        self::assertStringContainsString('<div class="folder-picker folder-picker--fill folder-picker--flush"', $sized);
    }
}
