<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\Cast;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Pins the scope split between the frequent Media Table scan button and the
 * advanced library-wide actions owned by Settings to Libraries.
 */
final class ScanActionsPlacementViewTest extends TestCase
{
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

    public function testMediaTableKeepsOnlyTheSimpleScanButton(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/media-table.php', [
            'state'                  => [],
            'libraries'              => [],
            'filterPresets'          => [],
            'columnPresets'          => [],
            'columnMetadata'         => [],
            'columnBuilderGroups'    => [],
            'visibleColumnConfigs'   => [],
            'taskDefinitions'        => [],
            'libraryPaths'           => [],
            'filterBuilderCatalog'   => [],
            'filterLookupData'       => [],
            'deferInitialTableFetch' => true,
        ]));

        self::assertSame(1, $this->queryCount($xpath, '//*[@id="scan-libraries-btn"]'));
        self::assertSame(0, $this->queryCount($xpath, '//*[@id="scan-libraries-menu"]'));
        self::assertSame(1, $this->queryCount(
            $xpath,
            '//*[@id="scan-libraries-btn-wrap"]/following-sibling::*[1][@id="media-start-task-btn"][@data-action="task-picker.open-folders"]',
        ));
        self::assertSame(1, $this->queryCount($xpath, '//*[@id="task-picker-folders-picker"]'));
    }

    public function testLibrarySettingsOwnsTheAdvancedScanMenu(): void
    {
        $xpath = $this->xpath($this->renderLibraries([$this->path(11, '/media/movies', [])]));

        self::assertSame(1, $this->queryCount($xpath, '//*[@id="scan-libraries-btn"]'));
        self::assertSame(1, $this->queryCount($xpath, '//*[@id="scan-libraries-menu"]'));
        self::assertSame(1, $this->queryCount($xpath, '//*[@id="scan-libraries-menu"]/ancestor::*[contains(@class, "toolbar-scan-split")]'));
    }

    /** The actions that cover every library are in the head of All Libraries, Change Location in its scan menu. */
    public function testTheHeadOfAllLibrariesHoldsTheActionsOfEveryLibrary(): void
    {
        $xpath = $this->xpath($this->renderLibraries([$this->path(11, '/media/movies', [])]));

        self::assertSame(1, $this->queryCount($xpath, '//*[contains(@class, "library-detail-all-only")]//*[@id="scan-libraries-menu"][@data-change-location]'));
        self::assertSame(0, $this->queryCount($xpath, '//*[contains(@class, "settings-action-bar-actions")]/button'));
        self::assertSame(0, $this->queryCount($xpath, '//*[@id="libraries-all-btn"]'));
    }

    public function testLibraryAndPathMenusExposeEachNamedMediaServerSeparately(): void
    {
        $xpath = $this->xpath($this->renderLibraries([
            $this->path(11, '/media/movies', ['plex_main', 'jellyfin_main', 'emby_main']),
        ]));

        $values = $this->pathMenuValues($xpath, 0);

        self::assertContains('force-plex', $values);
        self::assertContains('force-jellyfin', $values);
        self::assertContains('force-emby', $values);
        self::assertContains('deep-scan-and-update', $values);
        self::assertSame([], $this->libraryButtons($xpath), 'A library offers no read of one source, only its paths do.');
    }

    /** Re-read MediaInfo is reached through a path's Advanced submenu and nothing else. */
    public function testOnlyAPathsAdvancedSubmenuOffersRereadMediaInfo(): void
    {
        $html = $this->renderLibraries([$this->path(11, '/media/movies', ['plex_main'])]);
        $xpath = $this->xpath($html);

        self::assertSame([
            ['get-latest', 'Get Latest Data', ['Media Managers', 'Plex']],
            ['advanced', 'Advanced', ['Deep Scan & Update', 'Re-read Names', 'Re-read MediaInfo', 'Change Location…']],
        ], $this->submenus($xpath, '//*[@data-path-combo]', 'data-path-combo'));
        self::assertSame([
            ['advanced', 'Advanced', ['Deep Scan & Update', 'Re-read Names', 'Change Location…']],
        ], $this->submenus($xpath, '//*[@data-lib-combo]', 'data-lib-combo'));
        self::assertSame(1, substr_count($html, 'Re-read MediaInfo'));
        self::assertStringNotContainsString('Update from', $html);
    }

    /** @return list<array{string, string, list<string>}> each submenu's value, label and entries */
    private function submenus(DOMXPath $xpath, string $query, string $attribute): array
    {
        $config = json_decode($this->queryElement($xpath, $query)->getAttribute($attribute), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        self::assertIsArray($config['options'] ?? null);
        $submenus = [];
        foreach ($config['options'] as $option) {
            if (is_array($option) && is_array($option['children'] ?? null)) {
                $submenus[] = [Cast::toString($option['value'] ?? ''), Cast::toString($option['label'] ?? ''), array_map(Cast::toString(...), array_column($option['children'], 'label'))];
            }
        }

        return $submenus;
    }

    /**
     * A server a path does not name never reads it, so the path menu offers no Get Latest
     * entry for it. A path that names none still offers Deep Scan & Update, because it rechecks
     * the metadata providers and the NFO files as well as the media servers.
     */
    public function testAPathMenuOffersOnlyTheMediaServersThePathNames(): void
    {
        $xpath = $this->xpath($this->renderLibraries([
            $this->path(11, '/media/movies', []),
            $this->path(12, '/media/shows', ['plex_main']),
        ]));

        $none = $this->pathMenuValues($xpath, 0);
        self::assertNotContains('force-plex', $none);
        self::assertNotContains('force-jellyfin', $none);
        self::assertNotContains('force-emby', $none);
        self::assertContains('deep-scan-and-update', $none);
        self::assertContains('scan-and-update', $none);
        self::assertContains('force-servarr', $none);

        $plexOnly = $this->pathMenuValues($xpath, 1);
        self::assertContains('force-plex', $plexOnly);
        self::assertNotContains('force-jellyfin', $plexOnly);
        self::assertNotContains('force-emby', $plexOnly);
        self::assertContains('deep-scan-and-update', $plexOnly);
    }

    /**
     * A library offers Deep Scan & Update whether or not its paths name a media server, because
     * it rechecks the metadata providers and the NFO files as well.
     */
    public function testALibraryOffersDeepScanWhetherOrNotAPathNamesAMediaServer(): void
    {
        $plex = $this->xpath($this->renderLibraries([
            $this->path(11, '/media/movies', []),
            $this->path(12, '/media/shows', ['plex_main']),
        ]));
        self::assertContains('deep-scan-and-update', $this->libraryMenuValues($plex));

        $none = $this->xpath($this->renderLibraries([$this->path(11, '/media/movies', [])]));
        self::assertContains('deep-scan-and-update', $this->libraryMenuValues($none));
    }

    /**
     * The Settings → Libraries page with one library holding these paths, every media server
     * type enabled, and one connection of each type.
     *
     * @param list<array<string, mixed>> $paths
     */
    private function renderLibraries(array $paths): string
    {
        return $this->renderer->render('pages/settings/libraries.php', [
            'libraries' => [[
                'id'          => 7,
                'config_key'  => 'movies',
                'name'        => 'Movies',
                'description' => '',
                'paths'       => $paths,
            ]],
            'connections'               => [],
            'enabled_provider_services' => ['servarr', 'plex', 'jellyfin', 'emby'],
            'connection_types'          => ['plex_main' => 'plex', 'jellyfin_main' => 'jellyfin', 'emby_main' => 'emby'],
            'library_settings'          => [],
        ]);
    }

    /**
     * @param list<string> $mediaServers
     * @return array<string, mixed>
     */
    private function path(int $id, string $path, array $mediaServers): array
    {
        return ['id' => $id, 'path' => $path, 'media_type' => 'movie', 'title_depth' => 1, 'media_servers' => $mediaServers];
    }

    /** @return list<string> the option values of the menu of the path row at `$index` */
    private function pathMenuValues(DOMXPath $xpath, int $index): array
    {
        $nodes = $xpath->query('//*[@data-path-combo]');
        self::assertNotFalse($nodes);
        $node = $nodes->item($index);
        self::assertInstanceOf(DOMElement::class, $node);

        return $this->comboValues($node->getAttribute('data-path-combo'));
    }

    /** @return list<string> the option values of the library head's menu */
    private function libraryMenuValues(DOMXPath $xpath): array
    {
        return $this->comboValues($this->queryElement($xpath, '//*[@data-lib-combo]')->getAttribute('data-lib-combo'));
    }

    /** @return list<string> */
    private function comboValues(string $json): array
    {
        $config = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        self::assertIsArray($config['options'] ?? null);

        return self::optionValues($config['options']);
    }

    /**
     * The values of the options and of the options in their submenus, a submenu's own value
     * standing before its children.
     *
     * @param array<mixed> $options
     * @return list<string>
     */
    private static function optionValues(array $options): array
    {
        $values = [];
        foreach ($options as $option) {
            $values[] = is_array($option) && is_string($option['value'] ?? null) ? $option['value'] : '';
            if (is_array($option) && is_array($option['children'] ?? null)) {
                array_push($values, ...self::optionValues($option['children']));
            }
        }

        return $values;
    }

    /** @return list<string> the library's buttons that read one source, of which there are none */
    private function libraryButtons(DOMXPath $xpath): array
    {
        $buttons = [];
        foreach ($xpath->query('//button[@data-library-action]') ?: [] as $node) {
            $action = $node instanceof DOMElement ? $node->getAttribute('data-library-action') : '';
            if (str_starts_with($action, 'force-')) {
                $buttons[] = $action;
            }
        }

        return $buttons;
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    private function queryCount(DOMXPath $xpath, string $expression): int
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);

        return $nodes->length;
    }

    private function queryElement(DOMXPath $xpath, string $expression): DOMElement
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);

        return $node;
    }
}
