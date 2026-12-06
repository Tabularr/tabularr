<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\ByteFormatter;
use App\Web\Presenters\MediaViewIcon;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Libraries page's master and detail, as the settings shell contract draws it: a
 * master list item per library with the first one open, a strip of chips instead of the
 * list at three libraries or fewer, All Libraries with its totals, the detail's stat tiles from
 * the cached statistics, one table of paths with a row group per library, and the head's menu and
 * the Danger zone cut from one action list.
 */
final class SettingsLibrariesMasterDetailViewTest extends TestCase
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

    public function testThePageIsAWideShellPageWithNoRailAndNoForm(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/libraries.php', $this->payload($this->fourLibraries())));

        self::assertSame(1, $this->nodeCount($xpath, '//div[@class="settings-page settings-page--wide"]'));
        self::assertSame(0, $this->nodeCount($xpath, '//nav[@data-settings-rail]'));
        self::assertSame(0, $this->nodeCount($xpath, '//form[contains(@class, "js-settings-form")]'));
        self::assertSame(1, $this->nodeCount($xpath, '//header[contains(@class, "settings-action-bar")]//a[@href="/settings/scanning"]'));
        self::assertSame(1, $this->nodeCount($xpath, '//*[@id="scan-libraries-menu"]'));
        self::assertSame(1, $this->nodeCount($xpath, '//*[@id="library-modal"]'));
        self::assertSame(1, $this->nodeCount($xpath, '//*[@id="path-modal"]'));
    }

    public function testLibraryEditorPlacesLabelsBesideTheirControls(): void
    {
        $xpath = $this->xpath($this->renderer->render('partials/settings/libraries/library-modal.php'));

        self::assertSame(0, $this->nodeCount($xpath, '//*[@id="library-form"]//input[@name="id"]'), 'A library takes its id from its name, so the dialog asks for none.');
        foreach (['library-name', 'library-description'] as $controlId) {
            self::assertSame(1, $this->nodeCount(
                $xpath,
                '//*[@id="library-form" and contains(@class, "modal-form-grid")]'
                . '/div[contains(@class, "modal-form-row")]'
                . '/div[contains(@class, "modal-form-key")][label[@for="' . $controlId . '"]]'
                . '/following-sibling::div[contains(@class, "modal-form-control")]'
                . '//*[@id="' . $controlId . '"]',
            ));
        }
    }

    /**
     * The dialog's Default View is five radios in a segmented control, each with the icon of its view
     * button on the Media Table and its name, under a description that leads with the effect.
     */
    public function testLibraryEditorOffersTheFiveDefaultViews(): void
    {
        $xpath = $this->xpath($this->renderer->render('partials/settings/libraries/library-modal.php'));

        $row = '//*[@id="library-form"]/div[contains(@class, "modal-form-row")][.//*[@id="library-default-view-label"][normalize-space()="Default View"]]';
        self::assertSame(
            ['The Media Table switches to this view when you pick this library, and the view changes nothing else. Flat suits movies and Folder suits TV shows. What each path holds is its own Media Type, in its Edit Library Path dialog.'],
            $this->texts($xpath, $row . '//p[contains(@class, "modal-form-desc")]'),
        );
        $group = $row . '//div[contains(@class, "segmented-control")][@role="radiogroup"][@aria-labelledby="library-default-view-label"]';
        self::assertSame(['last_used', 'flat', 'folder', 'tree', 'posters'], $this->attributes($xpath, $group . '/input[@type="radio"][@name="default_view"]', 'value'));
        self::assertSame(['Last Used', 'Flat', 'Folder', 'Tree', 'Posters'], $this->texts($xpath, $group . '/label[contains(@class, "segmented-control__item")]'));
        self::assertSame(
            [MediaViewIcon::classNames('last_used'), MediaViewIcon::classNames('flat'), MediaViewIcon::classNames('folder'), MediaViewIcon::classNames('tree'), MediaViewIcon::classNames('posters')],
            $this->attributes($xpath, $group . '/label/i', 'class'),
        );
        self::assertSame(['last_used'], $this->attributes($xpath, $group . '/input[@checked]', 'value'), 'A new library starts on Last Used.');
    }

    /** The head that opens the Edit Library dialog carries the library's Default View, which the dialog checks. */
    public function testTheLibraryHeadCarriesItsDefaultView(): void
    {
        $libraries = $this->fourLibraries();
        $libraries[1]['default_view'] = 'flat';
        $xpath = $this->xpath($this->renderer->render('pages/settings/libraries.php', $this->payload($libraries)));

        self::assertSame(['last_used', 'flat', 'last_used', 'last_used'], $this->attributes($xpath, '//span[contains(@class, "library-detail-name")]', 'data-lib-default-view'));
    }

    /**
     * The paths card's head has no title. Select Multiple leads it on the left and Add Path stands
     * on the right, in the head of All Libraries and in each library's.
     */
    public function testThePathsHeadLeadsWithSelectMultipleAndEndsWithAddPath(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/libraries.php', $this->payload($this->fourLibraries())));

        $heads = '//div[contains(@class, "library-paths")]/div[contains(@class, "library-paths-head")]';
        self::assertSame(5, $this->nodeCount($xpath, $heads));
        self::assertSame(0, $this->nodeCount($xpath, $heads . '//strong'), 'The head names no Paths title.');
        self::assertSame(5, $this->nodeCount($xpath, $heads . '/*[1][self::button][@data-paths-select-toggle]'), 'Select Multiple comes first.');
        self::assertSame(4, $this->nodeCount($xpath, $heads . '[contains(@class, "library-detail-single")]/*[last()][self::button][contains(@class, "add-path-btn")]'), 'Add Path comes last in each library.');
    }

    public function testPathEditorShowsTheDepthPreviewAndLibraryAccessLink(): void
    {
        $html = $this->renderer->render('partials/settings/libraries/path-modal.php');
        $xpath = $this->xpath($html);

        self::assertSame(1, $this->nodeCount(
            $xpath,
            '//*[@id="path-title-depth-preview"]/ancestor::*[contains(@class, "callout") and not(contains(@class, "callout--info"))]/i',
        ));
        self::assertSame(1, $this->nodeCount(
            $xpath,
            '//*[@id="path-title-depth-options" and @data-combo and contains(@data-combo, "title_depth") and contains(@data-combo, "Three Folders Down")]',
        ));
        self::assertSame(1, $this->nodeCount(
            $xpath,
            '//*[contains(@class, "modal-form-row")][*[contains(@class, "modal-form-key")]/*[@id="path-title-depth-help" and contains(@class, "modal-form-desc")]]'
            . '/*[contains(@class, "modal-form-control")]/*[contains(@class, "path-title-depth-preview")]',
        ));
        self::assertSame(1, $this->nodeCount(
            $xpath,
            '//*[@id="path-modal"]//a[@href="/settings/general?setting=library_read_only#safety"]',
        ));
        self::assertSame(1, $this->nodeCount(
            $xpath,
            '//*[@id="path-media-servers-help" and normalize-space()="The checked servers supply metadata for titles under this path and receive its scan requests. With none checked, no media server supplies metadata for this path or is asked to scan it."]',
        ));
        self::assertSame(1, $this->nodeCount($xpath, '//*[@id="path-media-servers"][@role="group"][contains(@class, "path-media-servers")]'));
        self::assertStringNotContainsString('Automatic', $html);
    }

    /**
     * The metadata panel and the Title Folder Exceptions panel each start with one head that names
     * the path with a folder icon in the interface font, with no code element, and labels the panel
     * with the word Path for a screen reader.
     */
    public function testEachPanelOfThePathDialogIsHeadedByItsPath(): void
    {
        $xpath = $this->xpath($this->renderer->render('partials/settings/libraries/path-modal.php'));

        foreach (['path-title-exceptions' => 'path-title-exceptions-path', 'path-metadata' => 'path-metadata-path'] as $panel => $pathId) {
            $head = '//section[@id="' . $panel . '-panel"][@aria-labelledby="' . $panel . '-panel-label"]/*[1][@id="' . $panel . '-panel-label"][contains(@class, "library-path-head")]';
            self::assertSame(1, $this->nodeCount($xpath, $head . '/i[@aria-hidden="true"][contains(@class, "fa-folder-open")]'), $panel);
            self::assertSame(1, $this->nodeCount($xpath, $head . '//span[@class="sr-only"][normalize-space()="Path:"]'), $panel);
            self::assertSame(1, $this->nodeCount($xpath, $head . '//span[@id="' . $pathId . '"]'), $panel);
            self::assertSame(0, $this->nodeCount($xpath, $head . '//code'), $panel);
        }
    }

    /**
     * The dialog opened for several paths hides the rows that belong to one path alone, lists the
     * selected paths in a row of its own, and posts them with the names of the fields the person
     * changed. Both inputs are disabled while it edits one path, so its save posts neither.
     */
    public function testPathEditorMarksTheRowsThatBelongToOnePathAlone(): void
    {
        $xpath = $this->xpath($this->renderer->render('partials/settings/libraries/path-modal.php'));

        $form = '//form[@id="path-form"]';
        self::assertSame(
            ['Path', 'Media Type', 'Media Manager', 'Media Servers', 'Title Folders', 'Title Folder Exceptions'],
            $this->texts($xpath, $form . '/div[contains(@class, "modal-form-row")][@data-path-one-only]//*[contains(@class, "modal-form-label")]'),
        );
        self::assertSame(
            ['Metadata', 'Access', 'Monitoring'],
            $this->texts($xpath, $form . '/div[contains(@class, "modal-form-row")][not(@data-path-one-only)][not(@data-path-several-only)]//*[contains(@class, "modal-form-label")]'),
        );
        self::assertSame(1, $this->nodeCount($xpath, $form . '/div[@data-path-several-only][@hidden]//*[@id="path-several-list"]'));
        self::assertSame(1, $this->nodeCount($xpath, $form . '//input[@type="hidden"][@id="path-targets"][@name="targets"][@disabled]'));
        self::assertSame(1, $this->nodeCount($xpath, $form . '//input[@type="hidden"][@id="path-bulk-changed"][@name="bulk_changed"][@disabled]'));
        self::assertSame(1, $this->nodeCount($xpath, $form . '//p[@id="path-inotify-differs"][@hidden]'));
        self::assertSame(1, $this->nodeCount($xpath, $form . '//p[@id="path-access-differs"][@hidden]'));
    }

    public function testFourLibrariesDrawTheListWithAllLibrariesOpen(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/libraries.php', $this->payload($this->fourLibraries())));

        self::assertSame(1, $this->nodeCount($xpath, '//div[@class="settings-master-detail"]'));
        self::assertSame(1, $this->nodeCount($xpath, '//div[contains(@class, "settings-master") and not(contains(@class, "settings-master--strip"))]//input[@type="search"][@data-library-filter]'));
        self::assertSame(5, $this->nodeCount($xpath, '//button[contains(@class, "settings-master-item")]'));
        $all = '//button[contains(@class, "settings-master-item") and contains(@class, "is-active")][@data-library-key=""][@aria-selected="true"]';
        self::assertSame(1, $this->nodeCount($xpath, $all . '//span[@class="settings-master-item-caption"]/span[@class="parts parts--cut"][span[1]="3 paths"][span[2]="111,774 files"][span[3]="58.12 TB"]'));
        self::assertSame(1, $this->nodeCount($xpath, '//div[@class="library-detail-stack library-detail-stack--all settings-detail"]'));
        self::assertSame(4, $this->nodeCount($xpath, '//article[contains(@class, "library-detail") and contains(@class, "library-detail-single")]'));
        self::assertSame(0, $this->nodeCount($xpath, '//*[@data-library-key and @hidden]'));
        self::assertSame(1, $this->nodeCount($xpath, '//tbody[@data-library-key="anime"]//tr[contains(@class, "library-detail-all-only")]//button[contains(@class, "library-detail-open")][@data-library-select="anime"]'));
        self::assertSame(1, $this->nodeCount($xpath, '//button[@id="add-library-btn"]'));
        // The total stands in the head, so nothing else on the page repeats it.
        self::assertSame(0, $this->nodeCount($xpath, '//*[contains(@class, "settings-master-foot")]'));
        self::assertSame(1, $this->nodeCount($xpath, '//p[@class="settings-header-sub" and normalize-space()="Where Tabularr looks for media, and which connections each library uses."]'));
    }

    /** All Libraries has a head of its own: the totals, how old they are and the scan of everything. */
    public function testAllLibrariesHeadsItsTotals(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/libraries.php', $this->payload($this->fourLibraries())));

        $head = '//div[@class="library-detail-all-only"]';
        self::assertSame(1, $this->nodeCount($xpath, $head . '//h2[normalize-space()="All Libraries"]'));
        self::assertSame(
            ['4,730', '111,774', '7,427', '58 TB', '1,632', '25'],
            $this->texts($xpath, $head . '//div[contains(concat(" ", normalize-space(@class), " "), " stat-tile ")]/div[@class="stat-tile__value"]'),
        );
        self::assertSame(1, $this->nodeCount($xpath, $head . '//div[contains(@class, "stat-tile--warning")]'));
        self::assertSame(1, $this->nodeCount($xpath, $head . '//p[@data-tooltip="No statistics yet: Movies and Music"][span[@class="parts"][span[1]="4 libraries"][span[2]="3 paths"][contains(span[3], "statistics of 2 of 4 libraries")]]'));
        self::assertSame(1, $this->nodeCount($xpath, $head . '//*[@id="scan-libraries-btn-wrap"][@hx-get="/partials/scan-button?size=sm"]//button[contains(@class, "btn--sm")]'));
        self::assertSame(1, $this->nodeCount($xpath, $head . '//*[@id="scan-libraries-menu" and @data-change-location]'));
        self::assertSame(0, $this->nodeCount($xpath, '//header[contains(@class, "settings-action-bar")]//*[@id="scan-libraries-btn"]'));
    }

    /** With no statistics at all there is no total to draw. */
    public function testAllLibrariesDrawsNoTileWithNoStatistics(): void
    {
        $payload = $this->payload($this->fourLibraries());
        $payload['library_stats'] = [];
        $xpath = $this->xpath($this->renderer->render('pages/settings/libraries.php', $payload));

        $head = '//div[@class="library-detail-all-only"]';
        self::assertSame(0, $this->nodeCount($xpath, $head . '//div[contains(@class, "stat-tile")]'));
        self::assertSame(1, $this->nodeCount($xpath, $head . '//p[not(@title)][span[@class="parts"][span[1]="4 libraries"][span[2]="3 paths"][span[3]="no statistics yet"]]'));
        self::assertSame(1, $this->nodeCount($xpath, '//button[@data-library-key=""]//span[@class="settings-master-item-caption"][normalize-space()="3 paths"]'));
    }

    /** One table holds every library, so a column stands in one place whichever library is open. */
    public function testOneTableHoldsEveryLibrarysPaths(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/libraries.php', $this->payload($this->fourLibraries())));

        self::assertSame(1, $this->nodeCount($xpath, '//table[@class="data-table data-table--lg data-table--one-line data-table--inset data-table--grouped library-paths-table"]'));
        self::assertSame(['anime', 'movies', 'tv', 'music'], $this->attributes($xpath, '//table[contains(@class, "library-paths-table")]/tbody', 'data-library-key'));
        self::assertSame(['', 'Path', 'Type', 'Depth', 'Watch', 'Servers', 'Manager', ''], $this->texts($xpath, '//table[contains(@class, "library-paths-table")]/thead//th'));
        self::assertSame(0, $this->nodeCount($xpath, '//table[contains(@class, "library-paths-table")]//tr[not(contains(@class, "data-table__group"))][count(th|td) != 8]'));
        self::assertSame(4, $this->nodeCount($xpath, '//tr[contains(@class, "data-table__group")]/th[@scope="rowgroup"][@colspan="8"]'));
        $style = $this->element($xpath, '//div[contains(@class, "library-detail-stack")]')->getAttribute('style');
        self::assertSame('--library-manager-chars: 11; --library-server-marks: 1; --library-watch-width: 84px', $style);
    }

    /** The widths follow the longest manager, the most servers and the widest Watch chip, each held to a limit. */
    public function testTheColumnsAreSizedFromEveryLibrary(): void
    {
        $libraries = $this->fourLibraries();
        $libraries[0]['paths'] = [array_replace($this->pathAt($libraries, 0, 0), ['media_servers' => ['jf_main', 'plex_main', 'emby_main']])];
        $payload = $this->payload($libraries);
        $payload['connection_names'] = ['sonarr_main' => 'Sonarr for the Second Server'];
        $payload['watch_scope'] = ['/media/anime' => ['state' => 'limit', 'directories' => 9, 'complete' => false]];
        $style = $this->element($this->xpath($this->renderer->render('pages/settings/libraries.php', $payload)), '//div[contains(@class, "library-detail-stack")]')->getAttribute('style');

        self::assertSame('--library-manager-chars: 17; --library-server-marks: 3; --library-watch-width: 138px', $style);
    }

    /** Several known types have a tile of their own, so the gray one says only that a type is unknown. */
    public function testALibraryOfSeveralMediaTypesHasItsOwnTile(): void
    {
        $libraries = $this->fourLibraries();
        $libraries[2]['paths'] = [
            array_replace($this->pathAt($libraries, 2, 0), ['media_type' => 'series']),
            array_replace($this->pathAt($libraries, 2, 1), ['media_type' => 'movie']),
        ];
        $libraries[3]['paths'] = [
            ['id' => 41, 'path' => '/media/a', 'media_type' => 'movie', 'title_depth' => 1],
            ['id' => 42, 'path' => '/media/b', 'media_type' => 'unknown', 'title_depth' => 1],
        ];
        $xpath = $this->xpath($this->renderer->render('pages/settings/libraries.php', $this->payload($libraries)));

        $tile = static fn(string $key): string => '//button[contains(@class, "settings-master-item")][@data-library-key="' . $key . '"]/span[contains(@class, "icon-tile")]';
        self::assertSame(1, $this->nodeCount($xpath, $tile('tv') . '[@data-media-type="mixed"][@data-tooltip="More than one media type"][not(contains(@class, "icon-tile--neutral"))]'));
        self::assertSame(1, $this->nodeCount($xpath, $tile('music') . '[@data-media-type="unknown"][contains(@class, "icon-tile--neutral")]'));
        self::assertSame(1, $this->nodeCount($xpath, $tile('anime') . '[@data-media-type="series"]'));
        self::assertSame(0, $this->nodeCount($xpath, $tile('') . '[contains(@class, "icon-tile--neutral")]'));
    }

    /** A path of no kind reads as Other, with a glyph of its own, and stays stored as unknown. */
    public function testAPathOfNoKindReadsAsOther(): void
    {
        $libraries = $this->fourLibraries();
        $libraries[3]['paths'] = [['id' => 42, 'path' => '/media/b', 'media_type' => 'unknown', 'title_depth' => 1]];
        $xpath = $this->xpath($this->renderer->render('pages/settings/libraries.php', $this->payload($libraries)));

        $tile = '//button[contains(@class, "settings-master-item")][@data-library-key="music"]/span[contains(@class, "icon-tile")]';
        self::assertSame(1, $this->nodeCount($xpath, $tile . '[@data-media-type="unknown"][@data-tooltip="Other"]/i[contains(@class, "fa-shapes")]'));
        self::assertSame(0, $this->nodeCount($xpath, '//*[@title="Unknown"]'));

        $combo = json_decode($this->element($xpath, '//div[@id="path-media-type-combo"]')->getAttribute('data-combo'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($combo);
        self::assertIsArray($combo['options'] ?? null);
        self::assertContains(['value' => 'unknown', 'label' => 'Other'], $combo['options']);
        self::assertSame('', $combo['value'], 'A new path asks for its type rather than starting on Other.');
        self::assertSame('Choose a Media Type', $combo['placeholder']);
    }

    /** A library without a path has no type yet, so its tile is a neutral question mark rather than Other. */
    public function testALibraryWithoutAPathHasNoTypeYet(): void
    {
        $libraries = $this->fourLibraries();
        $libraries[3]['paths'] = [];
        $xpath = $this->xpath($this->renderer->render('pages/settings/libraries.php', $this->payload($libraries)));

        $tile = '//button[contains(@class, "settings-master-item")][@data-library-key="music"]/span[contains(@class, "icon-tile")]';
        self::assertSame(1, $this->nodeCount($xpath, $tile . '[contains(@class, "icon-tile--neutral")][@data-media-type="none"][@data-tooltip="No paths yet"]/i[contains(@class, "fa-circle-question")]'));
    }

    public function testThreeLibrariesOrFewerDrawTheStrip(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/libraries.php', $this->payload(array_slice($this->fourLibraries(), 0, 2))));

        self::assertSame(1, $this->nodeCount($xpath, '//div[@class="settings-master-detail settings-master-detail--strip"]'));
        self::assertSame(1, $this->nodeCount($xpath, '//div[contains(@class, "settings-master--strip")]'));
        self::assertSame(0, $this->nodeCount($xpath, '//input[@data-library-filter]'));
        self::assertSame(3, $this->nodeCount($xpath, '//button[contains(@class, "settings-master-item")]'));
        self::assertSame(0, $this->nodeCount($xpath, '//span[contains(@class, "settings-master-item-caption")]'));
    }

    public function testTheDetailDrawsTheStatTilesFromTheCacheAndSaysWhenThereIsNone(): void
    {
        $html = $this->renderer->render('pages/settings/libraries.php', $this->payload($this->fourLibraries()));
        $xpath = $this->xpath($html);

        $anime = '//article[@data-library-key="anime"]';
        self::assertSame(6, $this->nodeCount($xpath, $anime . '//div[contains(concat(" ", normalize-space(@class), " "), " stat-tile ")]'));
        self::assertSame(1, $this->nodeCount($xpath, $anime . '//div[contains(@class, "stat-tile--warning")]/div[@class="stat-tile__value" and normalize-space()="25"]'));
        self::assertSame(1, $this->nodeCount($xpath, $anime . '//div[contains(@class, "stat-tile--warning")]'));
        self::assertSame(1, $this->nodeCount($xpath, $anime . '//div[@class="stat-tile__value" and normalize-space()="30,267"]'));
        self::assertSame(1, $this->nodeCount($xpath, $anime . '//div[@class="stat-tile__value" and normalize-space()="6 TB"]'));
        self::assertSame(0, $this->nodeCount($xpath, $anime . '//button[contains(@class, "settings-master-item")]'), 'the master item is not inside the detail');
        self::assertStringContainsString('<span>1 path</span> <span>30,267 files</span>', $html);

        // A library never measured has no tiles and says so in its caption.
        $movies = '//article[@data-library-key="movies"]';
        self::assertSame(0, $this->nodeCount($xpath, $movies . '//div[contains(concat(" ", normalize-space(@class), " "), " stat-tile ")]'));
        self::assertSame(1, $this->nodeCount($xpath, $movies . '//p[contains(@class, "settings-detail-caption") and contains(normalize-space(), "no statistics yet")]'));
    }

    public function testThePathsAreASettingsTableWithTheRowHooksTheScriptReads(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/libraries.php', $this->payload($this->fourLibraries())));

        $anime = '//tbody[@data-library-key="anime"]';
        self::assertSame(1, $this->nodeCount($xpath, $anime . '//*[contains(concat(" ", normalize-space(@class), " "), " settings-col-depth ")]'));
        self::assertSame(1, $this->nodeCount($xpath, $anime . '//tr[@class="library-path-row"][@data-path-path="/media/anime"][@data-path-library-key="anime"][@data-path-media-type="series"]'));
        self::assertSame(1, $this->nodeCount($xpath, $anime . '//tr[@class="library-path-row"]//div[contains(@class, "path-actions-combo")][@data-path-combo]'));
        self::assertSame(1, $this->nodeCount($xpath, $anime . '//span[contains(@class, "library-path-manager")][@data-conn-type="sonarr"][contains(normalize-space(), "Sonarr Main")]'));
        self::assertSame(1, $this->nodeCount($xpath, $anime . '//span[contains(@class, "badge--accent") and contains(normalize-space(), "Live")]'));
        $head = '//article[@data-library-key="anime"]';
        self::assertSame(1, $this->nodeCount($xpath, $head . '//span[contains(@class, "library-detail-name")][@data-lib-id="anime"][@data-lib-name="Anime Shows"]'));
        self::assertSame(1, $this->nodeCount($xpath, $head . '//div[contains(@class, "lib-scan-combo")][@data-lib-id="1"][@data-lib-combo]'));
        self::assertSame(1, $this->nodeCount($xpath, $head . '//button[contains(@class, "scan-library-btn")][@hx-post="/ui/libraries/scan-library"]'));

        // A library with no path says so in a row, and each of its parts offers Add Path.
        $movies = '//tbody[@data-library-key="movies"]';
        self::assertSame(0, $this->nodeCount($xpath, $movies . '//tr[@class="library-path-row"]'));
        self::assertSame(1, $this->nodeCount($xpath, $movies . '//td[starts-with(normalize-space(), "No path yet.")]'));
        self::assertSame(3, $this->nodeCount($xpath, '//*[@data-library-key="movies"]//button[contains(@class, "add-path-btn")]'));
    }

    public function testTheManagerColumnDoesNotMixInMediaServerState(): void
    {
        $libraries = $this->fourLibraries();
        $paths = $libraries[0]['paths'] ?? null;
        if (!is_array($paths) || !isset($paths[0]) || !is_array($paths[0])) {
            self::fail('The Anime fixture must have a path.');
        }
        $paths[0]['connection_config_key'] = '';
        $paths[0]['media_servers'] = ['plex_main'];
        $libraries[0]['paths'] = $paths;
        $html = $this->renderer->render('pages/settings/libraries.php', $this->payload($libraries));
        $xpath = $this->xpath($html);

        $anime = '//tbody[@data-library-key="anime"]';
        self::assertSame(1, $this->nodeCount($xpath, $anime . '//td[7]/*[contains(@class, "data-table__none")]'));
        self::assertSame(0, $this->nodeCount($xpath, $anime . '//td[7]//*[contains(@class, "settings-mark")]'));
        self::assertStringNotContainsString('data-path-media-servers-disabled', $html);
    }

    /** The Servers column shows each named server's mark with its name for a reader, or None. */
    public function testTheServersColumnNamesEachServerOrNone(): void
    {
        $libraries = $this->fourLibraries();
        $libraries[0]['paths'] = [array_replace($this->pathAt($libraries, 0, 0), ['media_servers' => ['jf_main', 'plex_main']])];
        $tvPaths = $libraries[2]['paths'] ?? [];
        self::assertIsArray($tvPaths);
        $tvPaths[0] = array_replace($this->pathAt($libraries, 2, 0), ['media_servers' => ['plex_main']]);
        $libraries[2]['paths'] = $tvPaths;
        $xpath = $this->xpath($this->renderer->render('pages/settings/libraries.php', $this->payload($libraries)));

        $anime = '//tbody[@data-library-key="anime"]';
        self::assertSame(1, $this->nodeCount($xpath, '//table//thead//th[6][contains(@class, "data-table__center")][normalize-space()="Servers"]'));
        $several = $anime . '/tr[2]/td[6][contains(@class, "data-table__center")]';
        self::assertSame(2, $this->nodeCount($xpath, $several . '//span[@class="library-path-server"]'));
        self::assertSame(1, $this->nodeCount($xpath, $several . '//span[@class="library-path-server"][@data-tooltip="Jellyfin"]//span[@data-logo="jellyfin"]'));
        self::assertSame(1, $this->nodeCount($xpath, $several . '//span[@class="sr-only" and normalize-space()="Plex Main"]'));
        self::assertSame(1, $this->nodeCount($xpath, $anime . '//tr[@data-path-media-servers="jf_main,plex_main"]'));

        $tv = '//tbody[@data-library-key="tv"]';
        $one = $tv . '/tr[2]/td[6]';
        self::assertSame(1, $this->nodeCount($xpath, $one . '//span[@class="library-path-server"]'));
        self::assertSame(1, $this->nodeCount($xpath, $one . '//span[@class="sr-only" and normalize-space()="Plex Main"]'));

        $none = $tv . '/tr[3]/td[6]';
        self::assertSame(0, $this->nodeCount($xpath, $none . '//span[@class="library-path-server"]'));
        self::assertSame(1, $this->nodeCount($xpath, $none . '/span[contains(@class, "data-table__none") and normalize-space()="None"]'));
        self::assertSame(1, $this->nodeCount($xpath, $tv . '//tr[@data-path-path="/media/tv-hq"][@data-path-media-servers=""]'));
    }

    /** Every path manager icon names its type's token with the shared icon fallback. */
    public function testPathManagerIconsCarryTheirAccentAsAnInlineProperty(): void
    {
        foreach (['sonarr', 'radarr', 'lidarr', 'unbranded'] as $type) {
            $libraries = [['id' => 1, 'config_key' => 'example', 'name' => 'Example', 'paths' => [
                ['id' => 11, 'path' => '/media/example', 'media_type' => 'series', 'connection_config_key' => $type . '_main'],
            ]]];
            $xpath = $this->xpath($this->renderer->render('pages/settings/libraries.php', $this->payload($libraries)));

            self::assertSame(1, $this->nodeCount($xpath, '//span[@class="library-path-manager"][@data-conn-type="' . $type . '"]'
                . '[@style="--library-path-manager-accent: var(--' . $type . ', var(--accent-icon))"]'));
        }
    }

    /**
     * Every action a library offers is in exactly one of the three places its detail has:
     * Edit is the head's button, the scans and the Advanced submenu are the head's menu, the force updates and
     * the destructive pair are the cards below. All three are cut from one list, so an
     * action cannot reach one place and miss another, and none is offered twice.
     */
    public function testTheDetailSplitsTheActionMenuOverItsPlaces(): void
    {
        // The anime path names Plex, because a library offers only the servers its paths name.
        $libraries = $this->fourLibraries();
        $libraries[0]['paths'] = [array_replace($this->pathAt($libraries, 0, 0), ['media_servers' => ['plex_main']])];
        $xpath = $this->xpath($this->renderer->render('pages/settings/libraries.php', $this->payload($libraries, ['servarr', 'plex'])));

        $anime = '//article[@data-library-key="anime"]';
        $menu = $this->element($xpath, $anime . '//div[contains(@class, "lib-scan-combo")]');
        $config = json_decode($menu->getAttribute('data-lib-combo'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        self::assertIsArray($config['options'] ?? null);
        $menuValues = [];
        $topValues = [];
        foreach ($config['options'] as $option) {
            self::assertIsArray($option);
            self::assertIsString($option['value'] ?? null);
            $topValues[] = $option['value'];
            foreach (is_array($option['children'] ?? null) ? $option['children'] : [$option] as $leaf) {
                self::assertIsArray($leaf);
                self::assertIsString($leaf['value'] ?? null);
                $menuValues[] = $leaf['value'];
            }
        }

        // The menu is the two everyday scans, then the rare repairs in an Advanced submenu.
        self::assertSame(['scan', 'scan-and-update', 'advanced'], $topValues);
        self::assertSame(['scan', 'scan-and-update', 'deep-scan-and-update', 'reread-names', 'change-location'], $menuValues);

        $buttons = [];
        $danger = '//div[contains(@class, "card--danger")][@data-library-key="anime"]';
        foreach ($xpath->query($danger . '//button[@data-library-action]') ?: [] as $node) {
            $buttons[] = $node instanceof \DOMElement ? $node->getAttribute('data-library-action') : '';
        }
        sort($buttons);
        self::assertSame(['delete', 'purge'], $buttons);
        self::assertSame([], array_intersect($menuValues, $buttons), 'No action is offered twice.');

        // Edit is the head's own button, and the menu no longer repeats it.
        self::assertSame(1, $this->nodeCount($xpath, $anime . '//header//button[@data-library-edit]'));
        self::assertNotContains('edit', $menuValues);

        // A path row has a menu and nothing else, so its menu keeps the whole list.
        $pathMenu = $this->element($xpath, '//tbody[@data-library-key="anime"]//div[contains(@class, "path-actions-combo")]');
        $pathConfig = json_decode($pathMenu->getAttribute('data-path-combo'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($pathConfig);
        self::assertIsArray($pathConfig['options'] ?? null);
        $pathTop = array_column($pathConfig['options'], 'value');
        $pathValues = $pathTop;
        foreach ($pathConfig['options'] as $option) {
            self::assertIsArray($option);
            array_push($pathValues, ...array_column(is_array($option['children'] ?? null) ? $option['children'] : [], 'value'));
        }
        foreach (array_merge(['edit'], $menuValues, $buttons) as $action) {
            self::assertContains($action, $pathValues, sprintf('The path menu is missing %s.', $action));
        }
        // The reads of one source and the repairs fold into submenus, and the destructive pair stays in view.
        self::assertSame(['edit', 'metadata-settings', 'title-folder-exceptions', 'move-to-library', 'scan', 'scan-and-update', 'get-latest', 'advanced', 'purge', 'delete'], $pathTop);
        self::assertSame(
            ['Edit', 'Metadata Settings', 'Title Folder Exceptions', 'Move to Library…'],
            array_slice(array_column($pathConfig['options'], 'label'), 0, 4),
            'The two sections of the path dialog a person opens most are in the menu, then Move to Library, with a rule after them.',
        );
        $fourth = $pathConfig['options'][3] ?? null;
        self::assertIsArray($fourth);
        self::assertTrue(($fourth['separator'] ?? false) === true);
        $third = $pathConfig['options'][2] ?? null;
        self::assertIsArray($third);
        self::assertFalse(($third['separator'] ?? false) === true, 'The rule comes after Move to Library, not before it.');

        // The reads of one source are a path's alone, so the library has no card for them.
        self::assertSame(0, $this->nodeCount($xpath, $anime . '//div[contains(@class, "card__head")]/strong[contains(normalize-space(), "sources")]'));
        self::assertSame(0, $this->nodeCount($xpath, $anime . '//*[contains(normalize-space(), "Runs as a task")]'));
        self::assertSame(1, $this->nodeCount($xpath, $danger . '//button[@data-library-action="delete"][contains(@class, "btn--danger")]'));
    }

    /**
     * Select Multiple shows a checkbox before each path, one on each library's group row that selects
     * every path of the library, and one in the head that selects every path shown. Each is drawn
     * hidden until the toggle is on, so the column takes no width and the path keeps the table's gutter.
     * The bulk bar that a selection raises holds the count and Edit.
     */
    public function testSelectMultipleDrawsAHiddenCheckboxForEachPathAndEachLibrary(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/libraries.php', $this->payload($this->fourLibraries())));

        $card = '//div[contains(@class, "library-paths")]';
        self::assertSame(5, $this->nodeCount($xpath, $card . '//button[@data-paths-select-toggle][@aria-pressed="false"][normalize-space()="Select Multiple"]'), 'The head of All Libraries and the Paths head of each of the four libraries.');
        self::assertSame(
            ['Select /media/anime', 'Select /media/tv', 'Select /media/tv-hq'],
            $this->attributes($xpath, '//tr[@class="library-path-row"]/td[1][@class="data-table__select library-col-select"][@hidden]/input[@type="checkbox"][@data-path-select]', 'aria-label'),
        );
        self::assertSame(
            ['Select every path of Anime Shows', 'Select every path of Movies', 'Select every path of TV Shows', 'Select every path of Music'],
            $this->attributes($xpath, '//tr[contains(@class, "data-table__group")]//input[@type="checkbox"][@data-library-paths-select]', 'aria-label'),
        );
        self::assertSame(1, $this->nodeCount($xpath, '//thead//th[@class="data-table__select library-col-select"][@hidden]/input[@type="checkbox"][@data-paths-select-all][@aria-label="Select every path shown"]'));
        self::assertSame(1, $this->nodeCount($xpath, '//tbody[@data-library-key="movies"]//input[@data-library-paths-select][@disabled]'), 'A library with no path has nothing to select.');

        $bar = '//div[contains(@class, "bulk-bar")][@data-paths-bulk][@hidden][@role="toolbar"][@aria-label="Selected paths"]';
        self::assertSame(1, $this->nodeCount($xpath, $bar . '//*[@data-paths-select-count]'));
        self::assertSame(1, $this->nodeCount($xpath, $bar . '//button[@data-paths-edit][contains(@class, "btn--primary")][normalize-space()="Edit"]'));
        self::assertSame(1, $this->nodeCount($xpath, $bar . '//button[@data-paths-select-clear][normalize-space()="Clear"]'));

        self::assertSame(0, $this->nodeCount($xpath, '//*[contains(@class, "library-col-select")][not(@hidden)]'), 'Every checkbox waits for Select Multiple.');
    }

    /**
     * Every cell of a path row, and of a library's empty row, carries the column class of the
     * header above it, with Watch before Servers and Manager last, so a reordered header can never
     * leave a row's cells under the wrong names. Without Watch the rest keep their order.
     */
    public function testEachCellCarriesTheColumnOfItsHeader(): void
    {
        $libraries = $this->fourLibraries();
        foreach ([true, false] as $watched) {
            if (!$watched) {
                foreach ($libraries as $index => $library) {
                    $libraries[$index]['paths'] = array_map(static fn(mixed $path): mixed => is_array($path) ? ['inotify_enabled' => false] + $path : $path, is_array($library['paths'] ?? null) ? $library['paths'] : []);
                }
            }
            $xpath = $this->xpath($this->renderer->render('pages/settings/libraries.php', $this->payload($libraries)));
            $columns = array_map(
                static fn(string $class): string => preg_match('/library-col-[a-z]+/', $class, $found) === 1 ? $found[0] : '',
                $this->attributes($xpath, '//table[contains(@class, "library-paths-table")]/thead//th', 'class'),
            );
            $expected = $watched
                ? ['library-col-select', 'library-col-path', 'library-col-type', 'library-col-depth', 'library-col-watch', 'library-col-servers', 'library-col-manager', 'library-col-actions']
                : ['library-col-select', 'library-col-path', 'library-col-type', 'library-col-depth', 'library-col-servers', 'library-col-manager', 'library-col-actions'];
            self::assertSame($expected, $columns, $watched ? 'With Watch.' : 'Without Watch.');
            $rows = $xpath->query('//table[contains(@class, "library-paths-table")]/tbody/tr[not(contains(@class, "data-table__group"))]');
            self::assertNotFalse($rows);
            self::assertGreaterThan(4, $rows->length);
            foreach ($rows as $row) {
                self::assertInstanceOf(\DOMElement::class, $row);
                $cells = [];
                foreach ($row->childNodes as $cell) {
                    if ($cell instanceof \DOMElement) {
                        $cells[] = preg_match('/library-col-[a-z]+/', $cell->getAttribute('class'), $found) === 1 ? $found[0] : '';
                    }
                }
                self::assertSame($expected, $cells, 'A row of ' . $row->getAttribute('data-path-path'));
            }
        }
    }

    /**
     * Watch is drawn for every library once one of them watches a path, so the columns agree, and
     * for none of them while nothing is watched, because the path beside it needs the width.
     */
    public function testTheWatchColumnIsDrawnOnceAnyPathIsWatched(): void
    {
        $libraries = $this->fourLibraries();
        $xpath = $this->xpath($this->renderer->render('pages/settings/libraries.php', $this->payload($libraries)));
        self::assertSame(1, $this->nodeCount($xpath, '//table//th[normalize-space()="Watch"]'));
        self::assertSame(1, $this->nodeCount($xpath, '//tbody[@data-library-key="anime"]//span[contains(@class, "badge--accent") and contains(normalize-space(), "Live")]'));
        self::assertSame(2, $this->nodeCount($xpath, '//tbody[@data-library-key="tv"]//span[contains(@class, "badge--muted") and normalize-space()="Off"]'));

        $libraries[0]['paths'] = [array_replace($this->pathAt($libraries, 0, 0), ['inotify_enabled' => false])];
        $xpath = $this->xpath($this->renderer->render('pages/settings/libraries.php', $this->payload($libraries)));
        self::assertSame(0, $this->nodeCount($xpath, '//table//th[normalize-space()="Watch"]'));
        self::assertSame(7, $this->nodeCount($xpath, '//table[contains(@class, "library-paths-table")]/thead//th'));
        self::assertSame(7, $this->nodeCount($xpath, '//tbody[@data-library-key="tv"]/tr[2]/td'));
        self::assertSame(7, $this->nodeCount($xpath, '//tbody[@data-library-key="movies"]/tr[2]/td'));
        self::assertSame(4, $this->nodeCount($xpath, '//tr[contains(@class, "data-table__group")]/th[@colspan="7"]'));
    }

    /**
     * The path is the column the table exists for: it wraps rather than clipping, and each
     * separator carries a break opportunity so it breaks after a folder.
     */
    public function testThePathCellWrapsAtItsSeparators(): void
    {
        $html = $this->renderer->render('pages/settings/libraries.php', $this->payload($this->fourLibraries()));

        self::assertStringContainsString('<span class="library-path-text">/<wbr>media/<wbr>anime</span>', $html);
        self::assertStringContainsString('data-tooltip="/media/anime"', $html);

        self::assertStringContainsString('class="data-table__fill data-table__wrap data-table__mono library-path-cell library-col-path"', $html);
        $libraries = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/settings-libraries.css');
        self::assertStringContainsString('overflow-wrap: anywhere;', $libraries);
    }

    /** The type cell is the tile alone, with the name it drops still readable to a reader. */
    public function testTheTypeColumnIsTheTileAndItsNameForAScreenReader(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/libraries.php', $this->payload($this->fourLibraries())));

        $anime = '//tbody[@data-library-key="anime"]';
        $cell = $anime . '//td[contains(@class, "data-table__icon")]';
        self::assertSame(1, $this->nodeCount($xpath, $cell . '//span[contains(@class, "icon-tile")][@data-media-type="series"]'));
        self::assertSame(1, $this->nodeCount($xpath, $cell . '//span[@class="sr-only" and normalize-space()="Series"]'));
        // The name is the reader's alone: the cell carries no visible text of its own.
        self::assertSame(0, $this->nodeCount($xpath, $cell . '//span[contains(@class, "library-path-type")]/text()[normalize-space()]'));
    }

    public function testResponsiveCssKeepsWidePagesFullWidthAndTradesDepthForPathSpace(): void
    {
        $root = dirname(__DIR__, 4);
        $shell = (string) file_get_contents($root . '/web/assets/css/app/settings-shell.css');

        self::assertMatchesRegularExpression(
            '/@media \(width < 1200px\).*?\.settings-page--wide\s*\{\s*grid-template-columns:\s*minmax\(0, 1fr\);/s',
            $shell,
        );
        self::assertStringContainsString(
            '.settings-master-detail:not(.settings-master-detail--strip) .settings-col-depth',
            $shell,
        );
    }

    /**
     * The list becomes the strip above the detail when the Libraries page's list and detail have
     * less than 1180 pixels, which is the 300-pixel list, its 20-pixel gap, and six stat tiles of
     * 134 pixels with their five 10-pixel gaps, the room a tile needs to show a count of files
     * past a million, such as 1,289,417, without cutting it. The width is the frame's own, read by
     * a container query, so a collapsed sidebar gives the list back its room, and no rule of the
     * window's 1200-pixel tier draws the strip any more.
     */
    public function testTheListBecomesTheStripWhereSixTilesNoLongerFitBesideIt(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/libraries.php', $this->payload($this->fourLibraries())));
        self::assertSame(1, $this->nodeCount($xpath, '//div[@id="library-list"][contains(concat(" ", @class, " "), " settings-master-frame ")]//div[contains(@class, "settings-master-detail")]'));

        $shell = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/settings-shell.css');
        $shell = (string) preg_replace('#/\*.*?\*/#s', '', $shell);
        self::assertMatchesRegularExpression('/\.settings-master-frame\s*\{[^}]*container:\s*settings-master-frame\s*\/\s*inline-size;/', $shell);
        self::assertMatchesRegularExpression(
            '/@container settings-master-frame \(width < 1180px\)\s*\{\s*\.settings-master-detail\s*\{\s*grid-template-columns:\s*minmax\(0, 1fr\);/',
            $shell,
        );
        self::assertMatchesRegularExpression(
            '/@container settings-master-frame \(width >= 1180px\)\s*\{\s*\.settings-master-detail:not\(\.settings-master-detail--strip\) \.settings-col-depth/',
            $shell,
        );
        self::assertGreaterThan(
            (int) strpos($shell, "\n.settings-master-item {"),
            (int) strpos($shell, '@container settings-master-frame (width < 1180px)'),
            'The strip comes after the rules of the list, or they override it.',
        );
        foreach (self::mediaBlocks($shell) as $query => $block) {
            self::assertStringNotContainsString('.settings-master', $block, $query . ' still draws the list');
        }
    }

    /**
     * The body of every top-level @media block, keyed by its query and position.
     *
     * @return array<string, string>
     */
    private static function mediaBlocks(string $css): array
    {
        $blocks = [];
        $offset = 0;
        while (preg_match('/@media ([^{]+)\{/', $css, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $start = $match[0][1] + strlen($match[0][0]);
            $depth = 1;
            $at = $start;
            while ($depth > 0 && $at < strlen($css)) {
                $depth += match ($css[$at]) {
                    '{' => 1,
                    '}' => -1,
                    default => 0,
                };
                $at++;
            }
            $blocks[trim($match[1][0]) . ' at ' . $match[0][1]] = substr($css, $start, $at - $start);
            $offset = $at;
        }

        return $blocks;
    }

    /**
     * The side list is 300 pixels wide, so an entry such as All Libraries keeps its count of files
     * on one line past a million files.
     */
    public function testTheSideListIsWideEnoughForACountPastAMillion(): void
    {
        $shell = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/settings-shell.css');

        self::assertMatchesRegularExpression(
            '/\n\.settings-master-detail\s*\{[^}]*grid-template-columns:\s*300px minmax\(0, 1fr\);/',
            $shell,
        );
    }

    public function testTheEmptyStateOffersAddLibraryAndNoScan(): void
    {
        $html = $this->renderer->render('pages/settings/libraries.php', $this->payload([]));
        $xpath = $this->xpath($html);
        self::assertSame(1, $this->nodeCount($xpath, '//div[contains(@class, "empty-state")]//button[@id="add-library-btn"]'));
        self::assertSame(0, $this->nodeCount($xpath, '//div[contains(@class, "settings-master-detail")]'));
        self::assertSame(0, $this->nodeCount($xpath, '//*[@id="scan-libraries-btn"]'));
        self::assertStringContainsString('Where Tabularr looks for media', $html);
    }

    /**
     * @param array<int, array<string, mixed>> $libraries
     * @param list<string> $providers
     * @return array<string, mixed>
     */
    private function payload(array $libraries, array $providers = []): array
    {
        return [
            'libraries'                 => $libraries,
            'connections'               => [],
            'all_connections'           => [],
            'enabled_provider_services' => $providers,
            'library_stats'             => [
                'anime'   => ['title_count' => 2000, 'file_count' => 30267, 'folder_count' => 100, 'total_size_bytes' => 7_100_000_000_000, 'recently_added_30d' => 12, 'missing_mediainfo_count' => 25, 'computed_at' => '2026-09-17T03:05:00+00:00', 'stale' => false],
                'tv'      => ['title_count' => 2730, 'file_count' => 81507, 'folder_count' => 7327, 'total_size_bytes' => 56_800_000_000_000, 'recently_added_30d' => 1620, 'missing_mediainfo_count' => 0, 'computed_at' => '2026-09-17T03:05:00+00:00', 'stale' => true],
                'movies'  => null,
            ],
            'connection_names'          => ['sonarr_main' => 'Sonarr Main', 'plex_main' => 'Plex Main', 'jf_main' => 'Jellyfin'],
            'connection_types'          => ['sonarr_main' => 'sonarr', 'plex_main' => 'plex', 'jf_main' => 'jellyfin'],
            'inotify_supported'         => true,
            'byteFormatter'             => new ByteFormatter(),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function fourLibraries(): array
    {
        return [
            ['id' => 1, 'config_key' => 'anime', 'name' => 'Anime Shows', 'description' => '', 'paths' => [
                ['id' => 11, 'path' => '/media/anime', 'media_type' => 'series', 'title_depth' => 1, 'connection_config_key' => 'sonarr_main', 'inotify_enabled' => true],
            ]],
            ['id' => 2, 'config_key' => 'movies', 'name' => 'Movies', 'description' => 'Films', 'paths' => []],
            ['id' => 3, 'config_key' => 'tv', 'name' => 'TV Shows', 'description' => '', 'paths' => [
                ['id' => 31, 'path' => '/media/tv', 'media_type' => 'series', 'title_depth' => 1],
                ['id' => 32, 'path' => '/media/tv-hq', 'media_type' => 'series', 'title_depth' => 2],
            ]],
            ['id' => 4, 'config_key' => 'music', 'name' => 'Music', 'description' => '', 'paths' => []],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $libraries
     * @return array<string, mixed>
     */
    private function pathAt(array $libraries, int $library, int $path): array
    {
        $paths = $libraries[$library]['paths'] ?? null;
        self::assertIsArray($paths);
        $row = $paths[$path] ?? null;
        self::assertIsArray($row);
        /** @var array<string, mixed> $row */
        return $row;
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>');
        libxml_clear_errors();

        return new DOMXPath($document);
    }

    /** @return list<string> */
    private function texts(DOMXPath $xpath, string $query): array
    {
        $texts = [];
        foreach ($xpath->query($query) ?: [] as $node) {
            $texts[] = $node instanceof \DOMElement ? trim($node->textContent) : '';
        }

        return $texts;
    }

    /** @return list<string> */
    private function attributes(DOMXPath $xpath, string $query, string $name): array
    {
        $values = [];
        foreach ($xpath->query($query) ?: [] as $node) {
            $values[] = $node instanceof \DOMElement ? $node->getAttribute($name) : '';
        }

        return $values;
    }

    private function nodeCount(DOMXPath $xpath, string $query): int
    {
        $nodes = $xpath->query($query);

        return $nodes === false ? 0 : $nodes->length;
    }

    private function element(DOMXPath $xpath, string $query): \DOMElement
    {
        $nodes = $xpath->query($query);
        self::assertNotFalse($nodes);
        self::assertGreaterThan(0, $nodes->length, $query);
        $node = $nodes->item(0);
        self::assertInstanceOf(\DOMElement::class, $node);

        return $node;
    }
}
