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
     * The Libraries level starts with All Library Paths, which leads back to the list of every
     * library's paths as a crumb does and has no check box, and no other level draws it.
     */
    public function testTheLibrariesLevelStartsWithARowThatLeadsBackToLibraryPaths(): void
    {
        $level = fn(string $level, array $children): string => $this->renderer->render('partials/folder-picker-rows.php', [
            'children' => $children,
            'crumbs' => [['label' => 'Libraries', 'path' => '', 'isCurrent' => true, 'level' => 'libraries', 'library' => 0]],
            'parentPath' => '',
            'level' => $level,
            'libraryId' => 0,
        ]);
        $libraries = $level('libraries', [['name' => 'Films', 'path' => '', 'libraryId' => 7, 'paths' => ['/media/Movies']]]);
        $paths = $level('', [['name' => 'Movies', 'path' => '/media/Movies']]);

        self::assertMatchesRegularExpression('~<div class="folder-picker__rows"[^>]*>\s*<div class="folder-picker__row folder-picker__row--all-paths">\s*<span class="folder-picker__row-select" aria-hidden="true"></span>\s*<button type="button" class="folder-picker__row-open" data-fp-crumb data-path="" data-level="" data-library="0">~', $libraries);
        self::assertStringContainsString('<span class="folder-picker__row-name">All Library Paths</span>', $libraries);
        self::assertLessThan(strpos($libraries, 'data-fp-library="7"'), strpos($libraries, 'All Library Paths'));
        self::assertStringNotContainsString('All Library Paths', $paths);
        self::assertStringNotContainsString('All Library Paths', $level('libraries', []));
    }

    public function testAPathRowNamesItsLibraryAndTheUpButtonLeadsToLibraries(): void
    {
        $html = $this->renderer->render('partials/folder-picker-rows.php', [
            'children' => [['name' => 'Movies', 'path' => '/media/a/Movies', 'libraryName' => 'Films'], ['name' => 'Shows', 'path' => '/media/Shows']],
            'crumbs' => [
                ['label' => 'Libraries', 'path' => '', 'isCurrent' => false, 'level' => 'libraries', 'library' => 0],
                ['label' => 'Library Paths', 'path' => '', 'isCurrent' => true, 'level' => '', 'library' => 0],
            ],
            'parentPath' => '',
        ]);

        self::assertSame(1, substr_count($html, 'folder-picker__row-meta'));
        self::assertStringContainsString('<span class="folder-picker__row-meta" title="in the Films library" data-title-value>in the <bdi>Films</bdi> library</span>', $html);
        self::assertMatchesRegularExpression('/data-fp-up\s+data-path="" data-level="libraries"\s+data-library="0">/', $html);
        self::assertStringContainsString('data-fp-crumb', $html);
    }

    /**
     * A library's name inside the note after a path keeps its text direction to itself, so a
     * right-to-left name does not turn the words after it around, and the note shows whole on
     * hover, because a long name cuts it short.
     */
    public function testAPathRowIsolatesItsLibraryNameAndShowsTheNoteOnHover(): void
    {
        $name = "\u{202E}Films " . str_repeat('x', 300);
        $html = $this->renderer->render('partials/folder-picker-rows.php', [
            'children' => [['name' => 'Movies', 'path' => '/media/a/Movies', 'libraryName' => $name]],
            'crumbs' => [['label' => 'Library Paths', 'path' => '', 'isCurrent' => true, 'level' => '', 'library' => 0]],
            'parentPath' => '',
        ]);

        self::assertStringContainsString('in the <bdi>' . $name . '</bdi> library</span>', $html);
        self::assertStringContainsString('title="in the ' . $name . ' library" data-title-value>', $html);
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
