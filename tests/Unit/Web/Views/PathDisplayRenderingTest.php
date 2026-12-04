<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\Config;
use App\Config\Model\MountMap;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\MountMapResolver;
use App\ImageCache\IconCacheStore;
use App\Web\Presenters\FolderBreadcrumb;
use App\Web\Presenters\MediaRowPresenterFactory;
use App\Web\Presenters\PathDisplay;
use App\Web\Services\IconAvailability;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The load-bearing half of the `ui.path_display` feature: paths are translated for
 * display while every value the app reads back stays in server form.
 *
 * A wrong label is cosmetic. A translated `data-file-path`, `data-path` or form value
 * would send a client-form path into a query or a file operation, which is why each
 * test below asserts both halves. What the user sees, and what the machine sees.
 */
final class PathDisplayRenderingTest extends TestCase
{
    private const string SERVER_PATH = '/srv/library/media/Movies/Film (2020)';

    private ViewRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $_SESSION['_csrf_token'] = 'view-test-token';
    }

    protected function tearDown(): void
    {
        unset($_SESSION['_csrf_token']);
    }

    public function testSettingsPageOffersTheServerAndClientChoice(): void
    {
        $html = $this->renderer->render('pages/settings/media-table.php', [
            'values'        => [],
            'defaults'      => \App\Config\SettingsRegistry::SETTING_DEFAULTS,
            'columnPresets' => [],
            'filterPresets' => [],
            'stylePresets'  => [],
            'libraries'     => [],
            'client_mounts' => ['z:' => '/srv/library/media'],
            'client_filesystem' => 'windows',
            'csrfToken'     => 'view-test-token',
        ]);

        self::assertStringContainsString('ui.path_display', $html);
        self::assertStringContainsString('Show Paths As', $html);
        self::assertStringContainsString('Server Paths', $html);
        self::assertStringContainsString('Client Paths', $html);
    }

    public function testDetailPanelTranslatesTheVisiblePathButNotItsTargetAttribute(): void
    {
        $html = $this->renderDetailPanel($this->pathDisplay('client'));

        $xpath = $this->xpath($html);
        self::assertSame(
            'Z:\\Movies\\Film (2020)',
            trim($this->element($xpath, '//*[contains(concat(" ", normalize-space(@class), " "), " media-detail__location--full ")]//*[contains(concat(" ", normalize-space(@class), " "), " media-detail__crumb ")]')->textContent),
        );
        // The action target is what Move/Copy/Trash address. It must stay server form.
        self::assertStringContainsString('data-target-path="' . self::SERVER_PATH . '/Film.mkv"', $html);
        self::assertStringNotContainsString('data-target-path="Z:', $html);
    }

    public function testDetailPanelShowsTheServerPathInServerMode(): void
    {
        $xpath = $this->xpath($this->renderDetailPanel($this->pathDisplay('server')));

        self::assertSame(
            '/srv/library/media/Movies/Film (2020)',
            trim($this->element($xpath, '//*[contains(concat(" ", normalize-space(@class), " "), " media-detail__location--full ")]//*[contains(concat(" ", normalize-space(@class), " "), " media-detail__crumb ")]')->textContent),
        );
    }

    /**
     * The breadcrumb is the subtle case: translation collapses the mount root into one
     * crumb, so the crumb count changes. But each crumb's `data-path` must still be the
     * server path it navigates to.
     */
    public function testBreadcrumbCollapsesTheMountRootYetKeepsServerDataPaths(): void
    {
        $buildBreadcrumbHtml = $this->breadcrumbBuilder($this->pathDisplay('client'));
        $xpath = $this->xpath($buildBreadcrumbHtml(self::SERVER_PATH, ['/srv/library/media']));

        $crumbs = $xpath->query('//*[contains(@class, "path-crumb--clickable")]');
        self::assertNotFalse($crumbs);
        $first = $crumbs->item(0);
        self::assertInstanceOf(DOMElement::class, $first);

        self::assertSame('Z:', trim($first->textContent));
        self::assertSame('/srv/library/media', $first->getAttribute('data-path'));

        $last = $crumbs->item($crumbs->length - 1);
        self::assertInstanceOf(DOMElement::class, $last);
        self::assertSame(self::SERVER_PATH, $last->getAttribute('data-path'));
    }

    public function testBreadcrumbIsUnchangedInServerMode(): void
    {
        $buildBreadcrumbHtml = $this->breadcrumbBuilder($this->pathDisplay('server'));
        $html = $buildBreadcrumbHtml(self::SERVER_PATH, ['/srv/library/media']);

        self::assertStringNotContainsString('Z:', $html);
        self::assertStringContainsString('data-path="/srv/library/media"', $html);
        // Every segment stays its own crumb. Five for this path, where client mode
        // collapses the three mount-root segments into one and renders three.
        self::assertSame(5, $this->countCrumbs($html));
        self::assertSame(3, $this->countCrumbs(
            $this->breadcrumbBuilder($this->pathDisplay('client'))(self::SERVER_PATH, ['/srv/library/media']),
        ));
    }

    public function testMediaTablePathCellIsTranslatedWhileTheRowKeepsItsServerPath(): void
    {
        $config = $this->configMock();
        $presenter = (new MediaRowPresenterFactory(
            new LanguageUtils(),
            new ByteFormatter(),
            $this->pathDisplay('client'),
            $config,
            new IconAvailability(new IconCacheStore($config, self::createStub(LoggerInterface::class))),
        ))->create([], null, null);

        $metadata = ['file.file_path' => ['row_key' => 'file_path', 'display' => ['type' => 'text']]];
        $cell = $presenter->renderCellFromMetadata(
            'file.file_path',
            ['file_path' => self::SERVER_PATH],
            $metadata,
            [],
        );

        self::assertStringContainsString('Z:\\Movies\\Film (2020)', $cell);
        self::assertStringNotContainsString('/srv/library/media', $cell);
    }

    /**
     * A style reads a path column as a filter with its rule does, which is the server path,
     * so showing client paths changes what the cell shows and never which cells a style marks.
     *
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function pathStyleRules(): iterable
    {
        yield 'the server root it starts with' => ['file.file_path', 'starts_with', '/srv/library/media', true];
        yield 'a part with a server slash' => ['file.file_path', 'contains', 'Movies/Film', true];
        yield 'the whole server path' => ['file.file_path', 'eq', self::SERVER_PATH, true];
        yield 'the client drive it is shown under' => ['file.file_path', 'starts_with', 'Z:', false];
        yield 'a part with a client backslash' => ['file.file_path', 'contains', 'Movies\\Film', false];
        yield 'the folder path it starts with' => ['file.folder_path', 'starts_with', '/srv/library/media', true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pathStyleRules')]
    public function testAStyleOnAPathColumnReadsTheServerPathWhileTheCellShowsTheClientPath(string $column, string $operator, string $value, bool $marks): void
    {
        $config = $this->configMock();
        [$source, $field] = explode('.', $column, 2);
        $evaluator = new \App\Web\Services\StyleEvaluator(
            [new \App\MediaTable\Presets\UiPreset(1, 'style', 'Paths', false, false, ['version' => 2, 'styles' => [[
                'id' => 'path', 'enabled' => true, 'columns' => [['source' => $source, 'field' => $field]],
                'operator' => $operator, 'values' => [$value],
                'decoration' => ['icon' => '', 'iconColor' => '', 'borderColor' => '', 'fillColor' => 'style-red', 'textColor' => ''],
            ]]], '', '')],
            new \App\Web\Services\MediaServerGroupVisibility(\Tests\Support\StubConnectionRegistry::allScanProviders()->providers()),
        );
        $presenter = (new MediaRowPresenterFactory(
            new LanguageUtils(),
            new ByteFormatter(),
            $this->pathDisplay('client'),
            $config,
            new IconAvailability(new IconCacheStore($config, self::createStub(LoggerInterface::class))),
        ))->create([], null, $evaluator);

        $rowKey = $field;
        $metadata = [$column => ['row_key' => $rowKey, 'display' => ['type' => 'text']]];
        $cell = $presenter->renderCellFromMetadata($column, [$rowKey => self::SERVER_PATH, 'id' => 7], $metadata, []);

        self::assertStringContainsString('Z:\\Movies\\Film (2020)', $cell, 'The cell shows the client path.');
        self::assertSame($marks, str_contains($cell, 'style-deco'), $operator . ' ' . $value);
    }

    public function testMediaTablePathCellIsUntouchedInServerMode(): void
    {
        $config = $this->configMock();
        $presenter = (new MediaRowPresenterFactory(
            new LanguageUtils(),
            new ByteFormatter(),
            $this->pathDisplay('server'),
            $config,
            new IconAvailability(new IconCacheStore($config, self::createStub(LoggerInterface::class))),
        ))->create([], null, null);

        $metadata = ['file.file_path' => ['row_key' => 'file_path', 'display' => ['type' => 'text']]];
        $cell = $presenter->renderCellFromMetadata(
            'file.file_path',
            ['file_path' => self::SERVER_PATH],
            $metadata,
            [],
        );

        self::assertStringContainsString(self::SERVER_PATH, $cell);
        self::assertStringNotContainsString('Z:', $cell);
    }

    private function renderDetailPanel(PathDisplay $pathDisplay): string
    {
        $this->renderer->setGlobal('pathDisplay', $pathDisplay);

        return $this->renderer->render('partials/media-detail-panel.php', [
            'detail' => [
                'id'        => 1,
                'file_path' => self::SERVER_PATH . '/Film.mkv',
                'title'     => 'Film',
            ],
        ]);
    }

    /**
     * The folder breadcrumb the grid's folder rows draw, for a display mode.
     *
     * @return callable(string, string[]): string
     */
    private function breadcrumbBuilder(PathDisplay $pathDisplay): callable
    {
        return static fn(string $path, array $libraryPaths): string => FolderBreadcrumb::html($path, $libraryPaths, $pathDisplay);
    }

    private function pathDisplay(string $mode): PathDisplay
    {
        $config = $this->createMock(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap(['z:' => '/srv/library/media']));
        $config->expects(self::atLeastOnce())->method('settingString')->with('ui.path_display')->willReturn($mode);

        return new PathDisplay($config, new MountMapResolver($config, self::createStub(LoggerInterface::class)));
    }

    private function configMock(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(true);

        return $config;
    }

    /** Crumb labels, excluding the "/" separator spans. */
    private function countCrumbs(string $html): int
    {
        $nodes = $this->xpath($html)->query(
            '//*[contains(@class, "path-crumb") and not(contains(@class, "path-sep"))]',
        );
        self::assertNotFalse($nodes);

        return $nodes->length;
    }

    private function element(DOMXPath $xpath, string $expression): DOMElement
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);

        return $node;
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }
}
