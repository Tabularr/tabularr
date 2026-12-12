<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\AppVersion;
use App\Core\Utils\SettingsPath;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Guards the Status page's read-only presentation on the settings shell: a wide page with
 * no form and no rail, the storage tiles and directory table, the two fact sections side
 * by side, the credits that close the About card, and the page-owned classes its stylesheet
 * defines.
 */
final class SettingsStatusViewTest extends TestCase
{
    public function testStatusIsAWidePageWithTheSharedHeaderAndNoRail(): void
    {
        $html = $this->renderStatus();
        $xpath = $this->xpath($html);

        self::assertStringContainsString('class="settings-page settings-page--wide"', $html);
        self::assertSame(1, $this->queryCount(
            $xpath,
            '//header[contains(@class, "settings-action-bar")]//h1[normalize-space()="Status"]',
        ));
        self::assertSame(0, $this->queryCount($xpath, '//form[contains(@class, "js-settings-form")]'));
        self::assertSame(0, $this->queryCount($xpath, '//*[@data-settings-rail]'));
        self::assertSame(0, $this->queryCount($xpath, '//*[@id="settings-save-btn"]'));
    }

    public function testTheRuntimeSectionSaysAVisitorCannotBeToldApartOnlyWhereThatIsTrue(): void
    {
        $row = '//*[@id="status-relayed-visitors"]';
        self::assertSame(0, $this->queryCount($this->xpath($this->renderStatus()), $row));

        $text = $this->text($this->xpath($this->renderStatus(extra: ['visitorRelay' => 'Docker Desktop'])), $row);
        self::assertStringContainsString('cannot tell visitors apart', $text);
        self::assertStringContainsString('because Docker Desktop gives every one of them the same address', $text);
        self::assertStringContainsString('A password is what protects it.', $text);
    }

    public function testTheSubtitleCarriesTheVersionAndTheRuntime(): void
    {
        $xpath = $this->xpath($this->renderStatus());

        $subtitle = $xpath->evaluate('string(//p[contains(@class, "settings-header-sub")])');
        self::assertIsString($subtitle);
        self::assertSame('v1.2.3, PHP 8.5.0, SQLite 3.49.0, and Windows', trim($subtitle));
    }

    public function testMeasurementCompletionRefreshesStorageAndHealthWithoutSelectingTheLaunchResponse(): void
    {
        $xpath = $this->xpath($this->renderStatus());

        self::assertSame('/settings/status', $this->text($xpath, '//section[@id="storage"]/@hx-get'));
        self::assertSame('storage-measured from:body', $this->text($xpath, '//section[@id="storage"]/@hx-trigger'));
        self::assertSame('#storage', $this->text($xpath, '//section[@id="storage"]/@hx-select'));
        self::assertSame('#health,#topbar-health', $this->text($xpath, '//section[@id="storage"]/@hx-select-oob'));
        self::assertSame('hx-select hx-select-oob hx-target', $this->text($xpath, '//section[@id="storage"]/@hx-disinherit'));
    }

    public function testTheSectionsReadInTheDiagnosticOrderAndTheFactSectionsSitSideBySide(): void
    {
        $xpath = $this->xpath($this->renderStatus());

        $ids = [];
        $nodes = $xpath->query('//section[contains(@class, "settings-section")]/@id');
        self::assertNotFalse($nodes);
        foreach ($nodes as $node) {
            $ids[] = $node->nodeValue;
        }
        self::assertSame(['storage', 'version', 'runtime', 'updates'], $ids, 'the health island is rendered by the controller and echoed first');

        self::assertSame(
            ['version', 'runtime'],
            $this->ids($xpath, '//div[contains(@class, "status-two-up")]/div[contains(@class, "status-column")]/section/@id'),
            'Version sits over Runtime in the left column',
        );
        self::assertSame(['updates'], $this->ids($xpath, '//div[contains(@class, "status-two-up")]/section/@id'));
        self::assertSame(1, $this->queryCount($xpath, '//section[@id="updates"]/div[contains(@class, "settings-stack")]/div[@id="update-card"]'));
        self::assertSame(1, $this->queryCount($xpath, '//section[@id="version"]//dt/span[contains(@class, "logo")][@role="img"][@aria-label="Tabularr"]'));
    }

    public function testTheDatabaseTileShowsTheSizeOverTheFileName(): void
    {
        $xpath = $this->xpath($this->renderStatus(
            dbPath: 'C:/a/very/long/application/data/directory/databases/tabularr.sqlite',
            dbSizeLabel: '12.4 GB',
        ));

        $tile = '//section[@id="storage"]//div[contains(@class, "stat-tile")][div[contains(@class, "stat-tile__label")][normalize-space()="Database"]]';
        self::assertSame(1, $this->queryCount($xpath, $tile));
        self::assertSame('12.4 GB', $this->text($xpath, $tile . '/div[contains(@class, "stat-tile__value")]'));
        self::assertSame('tabularr.sqlite', $this->text($xpath, $tile . '/div[contains(@class, "stat-tile__caption")]'));
    }

    public function testTheBackupTileNamesTheDirectoryUntilABackupExists(): void
    {
        $tile = '//section[@id="storage"]//div[contains(@class, "stat-tile")][div[contains(@class, "stat-tile__label")][normalize-space()="Latest backup"]]';

        $none = $this->xpath($this->renderStatus());
        self::assertSame('None found', $this->text($none, $tile . '/div[contains(@class, "stat-tile__value")]'));
        // The separator follows the platform, which PathSeparatorRenderingTest owns.
        self::assertMatchesRegularExpression('#^C:[\\\\/]data[\\\\/]backups$#', $this->text($none, $tile . '/div[contains(@class, "stat-tile__caption")]'));

        $some = $this->xpath($this->renderStatus(extra: [
            'latestBackupName' => 'backup_v1_20260916_080011',
            'latestBackupAt'   => '2026-09-16 08:00:11',
        ]));
        self::assertSame('backup_v1_20260916_080011', $this->text($some, $tile . '/div[contains(@class, "stat-tile__caption")]'));
    }

    public function testAnUnmeasuredInstallSaysSoInsteadOfDrawingAnEmptyTable(): void
    {
        $xpath = $this->xpath($this->renderStatus());

        self::assertSame(0, $this->queryCount($xpath, '//section[@id="storage"]//table'));
        self::assertSame(1, $this->queryCount(
            $xpath,
            '//section[@id="storage"]//p[contains(@class, "data-table-caption")][contains(normalize-space(), "Not measured yet")]',
        ));
        self::assertSame(1, $this->queryCount(
            $xpath,
            '//section[@id="storage"]//header//button[@hx-post="/settings/task-config/measure-folder-sizes"][@hx-target="#status-measure-status"]',
        ));
    }

    /** A folder size report that does not read says so in the Trash tile and under the tiles, as its Not checked row does, and never that nothing was measured yet. */
    public function testAReportThatDoesNotReadSaysSo(): void
    {
        $xpath = $this->xpath($this->renderStatus(extra: ['directorySizesUnread' => true]));
        $tiles = '//section[@id="storage"]//div[contains(@class, "stat-tile")]';

        self::assertSame('Its size could not be read.', $this->text($xpath, $tiles . '[div[contains(@class, "stat-tile__label")][normalize-space()="Trash"]]/div[contains(@class, "stat-tile__caption")]'));
        self::assertSame('—', $this->text($xpath, $tiles . '[div[contains(@class, "stat-tile__label")][normalize-space()="Folders measured"]]/div[contains(@class, "stat-tile__value")]'));
        self::assertStringStartsWith('Tabularr could not read the last measurement of the data folders.', $this->text($xpath, '//section[@id="storage"]//p[contains(@class, "data-table-caption")]'));
        self::assertSame(0, $this->queryCount($xpath, '//section[@id="storage"]//*[contains(normalize-space(), "Not measured yet")]'));
        self::assertSame(0, $this->queryCount($xpath, '//section[@id="storage"]//*[normalize-space()="Never"]'));
    }

    public function testTheDirectoryTableDrawsABarAgainstTheLargestDirectory(): void
    {
        $xpath = $this->xpath($this->renderStatus(extra: [
            'directorySizes' => [
                'measured_at' => 1758000000,
                'directories' => [
                    ['label' => 'Databases', 'path' => 'C:/data/databases', 'sizeLabel' => '5.7 GB', 'filesLabel' => '9 files', 'share' => 1],
                    ['label' => 'Trash', 'path' => 'C:/media/Trash', 'sizeLabel' => '395.2 GB', 'filesLabel' => '278 files', 'share' => 100],
                ],
            ],
        ]));

        self::assertSame(2, $this->queryCount($xpath, '//section[@id="storage"]//table[contains(@class, "data-table")]/tbody/tr'));
        self::assertSame(
            'width: 100%',
            $xpath->evaluate('string(//tbody/tr[2]//div[contains(@class, "progress__fill")]/@style)'),
        );
        self::assertSame('395.2 GB', $this->text($xpath, '//tbody/tr[2]/td[contains(@class, "data-table__num")][1]'));
        self::assertSame(0, $this->queryCount($xpath, '//section[@id="storage"]//td[@colspan]'));

        // The trash tile reads the same measurement as the table.
        $tile = '//section[@id="storage"]//div[contains(@class, "stat-tile")][div[contains(@class, "stat-tile__label")][normalize-space()="Trash"]]';
        self::assertSame('395.2 GB', $this->text($xpath, $tile . '/div[contains(@class, "stat-tile__value")]'));
        self::assertSame('278 files', $this->text($xpath, $tile . '/div[contains(@class, "stat-tile__caption")]'));
    }

    public function testTheSchemaMismatchIsSaidOnlyWhenTheDatabaseIsBehind(): void
    {
        $healthy = $this->xpath($this->renderStatus(extra: ['expectedSchemaVersion' => 10]));
        self::assertSame(0, $this->queryCount($healthy, '//section[@id="version"]//*[contains(@class, "settings-row-desc--warn")]'));

        $behind = $this->xpath($this->renderStatus(extra: ['expectedSchemaVersion' => 12]));
        self::assertSame(
            'The database has not finished migrating to v12, which this version of Tabularr expects.',
            $this->text($behind, '//section[@id="version"]//*[contains(@class, "settings-row-desc--warn")]'),
        );
    }

    public function testTheFactsCarryCompactCopy(): void
    {
        $xpath = $this->xpath($this->renderStatus());

        self::assertSame(
            ['PHP', 'SQLite', 'Operating system', 'Data root'],
            $this->texts($xpath, '//section[@id="runtime"]//dt'),
        );
        self::assertSame(
            ['Version', 'Build', 'Commit', 'Database schema', 'Config schema', 'License'],
            $this->texts($xpath, '//section[@id="version"]//dt'),
        );
        self::assertSame(
            2,
            $this->queryCount($xpath, '//section[@id="version"]//dd/span[contains(@class, "settings-fact-caption")]'),
            'Only Build and Database schema need explanatory copy. Version, Commit and Config '
            . 'schema are self-explanatory, and a caption under each of them is the noise this '
            . 'assertion caps.',
        );
        self::assertSame('stable', $this->text($xpath, '//section[@id="version"]//dd/span[contains(@class, "badge")]'));
    }

    public function testTheUpdateIslandFillsTheUpdatesSection(): void
    {
        $xpath = $this->xpath($this->renderStatus(extra: ['updateCardHtml' => '<div class="settings-row" data-update-probe></div>']));

        self::assertSame(1, $this->queryCount($xpath, '//section[@id="updates"]/div[contains(@class, "card")]/*[1][@id="update-status"]'));
        self::assertSame(1, $this->queryCount($xpath, '//section[@id="updates"]//*[@id="update-card"][@hx-get="/partials/settings/update"][@hx-swap="innerHTML"]/*[@data-update-probe]'));
        self::assertSame(0, $this->queryCount($xpath, '//section[@id="version"]//*[@id="update-card"]'));
    }

    public function testTheLicenseClosesTheVersionCardBesideTheLogo(): void
    {
        $xpath = $this->xpath($this->renderStatus());

        self::assertSame(1, $this->queryCount($xpath, '//section[@id="version"]/div[contains(@class, "card")]/*[last()][self::dl][contains(@class, "status-credits")]'));
        self::assertSame(1, $this->queryCount($xpath, '//dt[contains(@class, "status-license-key")][normalize-space()="License"]/span[contains(@class, "status-license-logo")]/../following-sibling::dd/p[contains(@class, "status-credit")]'));
    }

    /**
     * The License entry is the app's Appropriate Legal Notices, and NOTICE binds every copy to
     * keep it. It names the author, the license with a way to read it, and the absent warranty.
     */
    public function testTheLicenseEntryNamesTheAuthorTheAgplAndTheMissingWarranty(): void
    {
        $xpath = $this->xpath($this->renderStatus());
        $entry = '//dl[contains(@class, "status-credits")]/div[@id="license"]';

        self::assertSame('License', $this->text($xpath, $entry . '/dt'));
        self::assertSame(
            AppVersion::NAME . ' is free software, copyright © ' . AppVersion::COPYRIGHT_YEARS . ' ' . AppVersion::AUTHOR
            . '. You may share and change it under the GNU Affero General Public License, version 3 or later,'
            . ' with the additional terms in its NOTICE file. It comes with no warranty.'
            . ' The ' . SettingsPath::About->value . ' page lists the open source projects it is built on and their licenses.',
            $this->text($xpath, $entry . '//p'),
        );
        self::assertSame('GNU Affero General Public License', $this->text($xpath, $entry . '//a[@href="' . AppVersion::LICENSE_URL . '"]'));
        self::assertSame('About', $this->text($xpath, $entry . '//a[@href="/settings/about"]'));
        self::assertSame(1, $this->queryCount($xpath, '//dl[contains(@class, "status-credits")]/div[1][@id="license"]'));
    }

    /**
     * Every `status-*` class the page renders is defined in settings-status.css, and the
     * shared pieces it borrows are in settings-shell.css and stat-tile.css, so no class
     * styles nothing.
     */
    public function testEveryPageOwnedClassIsDefinedInSettingsStatusCss(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/settings-status.css');
        preg_match_all('/\.(status-[a-z0-9-]+)/', $css, $cssMatches);
        $defined = array_unique($cssMatches[1]);

        $health = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/settings/status/health.php', [
            'healthIssues'  => [
                new \App\Core\Health\HealthIssue('a', \App\Core\Health\HealthSeverity::Warning, 'A', 'a.', '/x', 'Open', true, '1'),
                new \App\Core\Health\HealthIssue('b', \App\Core\Health\HealthSeverity::Error, 'B', 'b.'),
            ],
            'bootErrorPath' => 'C:/data/boot-errors.log',
            'bootErrorTail' => ['line'],
            'bootErrorAt'   => 1758000000,
            'csrfToken'     => 'tok',
        ]);
        $page = $this->renderStatus(extra: [
            'healthSectionHtml' => $health,
            'directorySizes'    => [
                'measured_at' => 1758000000,
                'directories' => [['key' => 'trash', 'label' => 'Trash', 'path' => 'C:/t', 'sizeLabel' => '1 GB', 'filesLabel' => '1 file', 'share' => 100]],
            ],
        ]);
        preg_match_all('/class="([^"]*)"/', $page, $classMatches);
        $rendered = [];
        foreach ($classMatches[1] as $attribute) {
            foreach (preg_split('/\s+/', $attribute, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $class) {
                if (str_starts_with($class, 'status-')) {
                    $rendered[$class] = true;
                }
            }
        }
        $rendered = array_keys($rendered);

        self::assertNotSame([], $rendered, 'the scan found no status-* classes, so it would pass vacuously');
        $undefined = array_values(array_diff($rendered, $defined));
        sort($undefined);
        self::assertSame(
            [],
            $undefined,
            "These classes are rendered by the Status page but defined in no selector in "
            . "settings-status.css, so they style nothing:\n  " . implode("\n  ", $undefined),
        );

        $shell = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/settings-shell.css');
        foreach (['settings-facts', 'settings-fact', 'settings-fact-key', 'settings-fact-value', 'settings-fact-caption', 'settings-stat-tiles--four', 'settings-row-desc--warn'] as $shared) {
            self::assertStringContainsString('.' . $shared, $shell, $shared . ' is a shell piece and settings-shell.css defines it');
        }
        $tile = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/stat-tile.css');
        foreach (['stat-tile__caption', 'stat-tile__caption--mono'] as $component) {
            self::assertStringContainsString('.' . $component, $tile, $component . ' is a stat tile piece and stat-tile.css defines it');
        }
    }

    public function testAPackageBuiltWithoutTheProviderKeysSaysSo(): void
    {
        self::assertStringContainsString('Provider keys', $this->renderStatus(extra: ['appWithoutProviderKeys' => true]));
        self::assertStringNotContainsString('Provider keys', $this->renderStatus());
    }

    /** @param array<string, mixed> $extra */
    private function renderStatus(
        string $dbPath = 'C:/data/databases/tabularr.sqlite',
        string $dbSizeLabel = '1.2 GB',
        array $extra = [],
    ): string {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        return $renderer->render('pages/settings/status.php', $extra + [
            'appVersion'          => 'v1.2.3',
            'appChannel'          => 'stable',
            'dbSchemaVersion'     => 10,
            'configSchemaVersion' => 3,
            'phpVersion'          => '8.5.0',
            'phpSapi'             => 'cli-server',
            'sqliteVersion'       => '3.49.0',
            'os'                  => 'Windows 11 x86_64',
            'osName'              => 'Windows',
            'dataRoot'            => 'C:/data',
            'dbPath'              => $dbPath,
            'dbSizeLabel'         => $dbSizeLabel,
            'backupDir'           => 'C:/data/backups',
            'latestBackupName'    => '',
            'latestBackupAt'      => '',
        ]);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"><!DOCTYPE html><html lang="en"><body>' . $html . '</body></html>');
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

    private function text(DOMXPath $xpath, string $expression): string
    {
        $value = $xpath->evaluate('string(' . $expression . ')');
        self::assertIsString($value);

        return trim((string) preg_replace('/\s+/', ' ', $value));
    }

    /** @return list<string> */
    private function ids(DOMXPath $xpath, string $expression): array
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);
        $ids = [];
        foreach ($nodes as $node) {
            $ids[] = (string) $node->nodeValue;
        }

        return $ids;
    }

    /** @return list<string> */
    private function texts(DOMXPath $xpath, string $expression): array
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);
        $texts = [];
        foreach ($nodes as $node) {
            if (!$node instanceof \DOMElement) {
                continue;
            }
            $texts[] = trim((string) preg_replace('/\s+/', ' ', $node->textContent));
        }

        return $texts;
    }

    /** Blank trash is a `.trash` in every library, so the row names that rather than a path. */
    public function testBlankTrashStorageRowSaysInsideEachLibrary(): void
    {
        $page = $this->renderStatus(extra: [
            'directorySizes' => [
                'measured_at' => 1758000000,
                'directories' => [
                    ['key' => 'trash', 'label' => 'Trash', 'path' => '', 'sizeLabel' => '1 GB', 'filesLabel' => '1 file', 'share' => 100],
                    ['key' => 'temp', 'label' => 'Temp', 'path' => '', 'sizeLabel' => '0 B', 'filesLabel' => '0 files', 'share' => 0],
                ],
            ],
        ]);

        self::assertSame(2, substr_count($page, '>Inside each library<') + substr_count($page, 'title="Inside each library"'));
    }
}
