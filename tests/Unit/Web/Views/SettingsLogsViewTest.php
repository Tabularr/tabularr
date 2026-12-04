<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Logging\LogThreshold;
use App\Web\Presenters\LogViewerToolbar;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Pins the Logs page's markup contract.
 *
 * Two failure modes are invisible without this, both of which have shipped on other
 * settings pages before (see SecuritySettingsViewTest): markup that references a class
 * no stylesheet defines renders as an unstyled stack while looking perfectly valid,
 * and a renamed element id silently unhooks the JS that drives the viewer. The page
 * still renders, it just never tails anything.
 *
 * So the class check is asymmetric against the authority rather than a copied list:
 * every `logs-*` class in the rendered page must appear as a selector in
 * `settings-logs.css`, with a floor assertion so a scan that finds nothing cannot
 * report clean.
 */
final class SettingsLogsViewTest extends TestCase
{
    /** Element ids the JS module looks up through the dom.js registry. */
    private const array REQUIRED_IDS = [
        'logs-open-viewer',
        'logs-viewer-modal',
        'logs-close-viewer',
        'logs-viewer',
        'logs-file-combo',
        'logs-level-combo',
        'logs-text-filter',
        'logs-follow-toggle',
        'logs-download-current',
        'logs-jump-bottom',
        'logs-file-table-body',
        'logs-file-inventory',
    ];

    private ViewRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
    }

    /**
     * The toolbar's two option lists come from the real {@see LogViewerToolbar} rather
     * than a hand-written fixture, because that is where the page gets them and where
     * /ui/logs/state gets them when it refreshes the open viewer. A fixture here would
     * let the page's markup keep passing while the refresh described the toolbar
     * differently.
     *
     * @param array<string, mixed> $overrides
     * @param list<string> $liveNames
     */
    private function render(
        array $overrides = [],
        LogThreshold $floor = LogThreshold::Debug,
        array $liveNames = ['app.log', 'index.log'],
    ): string {
        $toolbar = (new LogViewerToolbar())->state($liveNames, 'app.log', $floor);

        return $this->renderer->render('pages/settings/logs.php', array_merge([
            'logDirConfigured' => true,
            'logDir'           => '/var/log/app',
            'fileOptions'      => $toolbar['files'],
            'levelOptions'     => $toolbar['levels'],
            'defaultFile'      => $toolbar['defaultFile'],
            'defaultLevel'     => $toolbar['defaultLevel'],
            'fileRows'         => [
                ['name' => 'app.log', 'isArchive' => false, 'isCompressed' => false, 'sizeLabel' => '1.2 MB', 'mtime' => 1750000000, 'origin' => 'app'],
                ['name' => 'app.log.20260803-095848.gz', 'isArchive' => true, 'isCompressed' => true, 'sizeLabel' => '90 KB', 'mtime' => 1749000000, 'origin' => 'app'],
            ],
            'values'           => [],
            'defaults'         => \App\Config\SettingsRegistry::SETTING_DEFAULTS,
        ], $overrides));
    }

    private function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument();
        $doc->loadHTML('<!DOCTYPE html><html lang="en"><body>' . $html . '</body></html>', LIBXML_NOERROR);

        return new DOMXPath($doc);
    }

    private function countNodes(DOMXPath $xpath, string $expression): int
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);

        return $nodes->count();
    }

    private function element(DOMXPath $xpath, string $expression): DOMElement
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);

        return $node;
    }

    public function testViewerAndFileTableExposeTheIdsTheModuleBindsTo(): void
    {
        $xpath = $this->xpath($this->render());

        foreach (self::REQUIRED_IDS as $id) {
            self::assertSame(
                1,
                $this->countNodes($xpath, '//*[@id="' . $id . '"]'),
                sprintf('#%s must exist exactly once — settings-logs.js binds to it via dom.js', $id),
            );
        }
    }

    /**
     * Every page-owned class must be one settings-logs.css actually defines. Shared
     * vocabulary (.settings-*, .btn, .modal-*) is owned by other modules and deliberately
     * not checked here.
     */
    public function testEveryPageOwnedClassIsDefinedInItsStylesheet(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/settings-logs.css');
        preg_match_all('/\.(logs-[a-z0-9-]+)/', $css, $cssMatches);
        $defined = array_unique($cssMatches[1]);

        $rendered = $this->collectLogsClasses($this->render());

        self::assertNotSame([], $rendered, 'the scan found no logs-* classes — it would pass vacuously');
        self::assertNotSame([], array_intersect($rendered, $defined), 'the stylesheet scan found no selectors');

        $undefined = array_values(array_diff($rendered, $defined));
        sort($undefined);
        self::assertSame(
            [],
            $undefined,
            "These classes are rendered by the Logs page but defined in no selector in "
            . "settings-logs.css, so they style nothing:\n  " . implode("\n  ", $undefined),
        );
    }

    /**
     * The classes the log view adds at runtime have no markup to scan, so they are checked
     * against the log pane's stylesheet directly. A level whose color rule is missing
     * renders as an ordinary line and the severity cue is silently gone.
     */
    public function testEveryLevelHasAColorRule(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/log-pane.css');

        foreach (['debug', 'verbose', 'info', 'notice', 'warning', 'error'] as $level) {
            self::assertStringContainsString(
                '.log-pane-line--' . $level,
                $css,
                sprintf('log-pane.js emits .log-pane-line--%s; the stylesheet must define it', $level),
            );
        }
        self::assertStringContainsString('.log-pane-notice', $css);
        self::assertStringContainsString('.log-pane-line[hidden]', $css, 'the text/level filter hides lines via [hidden]');
        self::assertStringContainsString('.log-pane--no-times .log-pane-time', $css);
    }

    /** The picker tails live logs only; archives are download-only. */
    public function testViewerPreselectsTheDefaultFileAndDownloadPointsAtIt(): void
    {
        $xpath = $this->xpath($this->render());

        $combo = $this->element($xpath, '//*[@id="logs-file-combo"]');
        $config = json_decode($combo->getAttribute('data-combo'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        self::assertSame('app.log', $config['value'] ?? null);

        $download = $this->element($xpath, '//a[@id="logs-download-current"]');
        self::assertSame('/ui/logs/download?file=app.log', $download->getAttribute('href'));
    }

    /**
     * The page is on the shell, Open viewer sits in the Log files section header, and the
     * viewer is the workstation modal: the toolbar in the header beside the title, the
     * actions on the right, and the modal wide, which keeps it one of the sizes
     * modal-resize.js treats as resizable.
     */
    public function testPageUsesTheShellHeaderAndTheWorkstationViewerModal(): void
    {
        $xpath = $this->xpath($this->render());

        self::assertSame(1, $this->countNodes($xpath, '//header[contains(@class, "settings-action-bar")]//h1[normalize-space()="Logs"]'));
        self::assertSame(
            1,
            $this->countNodes($xpath, '//section[@id="log-files"]//div[contains(@class, "settings-section-actions")]/button[@id="logs-open-viewer"]'),
        );
        self::assertSame(1, $this->countNodes($xpath, '//*[@id="logs-viewer-modal"]/*[contains(@class, "modal-size--wide")]'));
        self::assertSame(
            1,
            $this->countNodes($xpath, '//*[@id="logs-viewer-modal"]//div[contains(@class, "modal-header")]/div[contains(@class, "logs-viewer-filters")]/*[@id="logs-file-combo"][@data-combo]'),
        );
        self::assertSame(
            1,
            $this->countNodes($xpath, '//*[@id="logs-viewer-modal"]//div[contains(@class, "modal-header")]/div[contains(@class, "logs-viewer-filters")]/*[@id="logs-level-combo"][@data-combo]'),
        );
        self::assertSame(
            1,
            $this->countNodes($xpath, '//*[@id="logs-viewer-modal"]//div[contains(@class, "modal-header__actions")]/*[@id="logs-follow-toggle"]'),
        );
        self::assertSame(1, $this->countNodes($xpath, '//*[@id="logs-follow-toggle" and contains(normalize-space(.), "Pause Updates")]'));
        self::assertSame(1, $this->countNodes($xpath, '//*[@id="logs-viewer-modal"]//div[contains(@class, "modal-footer")]'));
        self::assertSame(0, $this->countNodes($xpath, '//*[@id="logs-files-refresh"]'));

        // The endpoint the viewer re-reads its two dropdowns from while it is open. Drop
        // this attribute and both lists silently freeze at whatever the page first
        // rendered. The bug this endpoint exists for.
        $viewer = $this->element($xpath, '//*[@id="logs-viewer"]');
        self::assertSame('/ui/logs/state', $viewer->getAttribute('data-state-url'));
        self::assertSame('/ui/logs/tail', $viewer->getAttribute('data-tail-url'));
    }

    /**
     * The viewer filters what the files hold, and the files hold nothing below
     * `minimum_log_level`. Offering those levels as live choices promises detail the
     * log physically cannot contain. The picker marks them unavailable instead, and
     * opens on the lowest level that does carry lines.
     */
    public function testLevelsBelowTheConfiguredThresholdAreOfferedButNotSelectable(): void
    {
        $xpath = $this->xpath($this->render([], LogThreshold::Notice));

        $combo = $this->element($xpath, '//*[@id="logs-level-combo"]');
        /** @var array{options: list<array{value: string, disabled: bool, title: string}>, value: string} $config */
        $config = json_decode($combo->getAttribute('data-combo'), true, 512, JSON_THROW_ON_ERROR);

        $disabled = [];
        foreach ($config['options'] as $option) {
            if ($option['disabled']) {
                $disabled[] = $option['value'];
                self::assertNotSame('', $option['title'], 'a blocked level must say why');
            }
        }

        self::assertSame(['DEBUG', 'VERBOSE', 'INFO'], $disabled);
        self::assertSame('NOTICE', $config['value'], 'the viewer opens on the lowest level the log carries');
    }

    /** Nothing is out of reach when the app is already logging at the bottom level. */
    public function testEveryLevelStaysSelectableWhenLoggingAtDebug(): void
    {
        $xpath = $this->xpath($this->render([], LogThreshold::Debug));

        $combo = $this->element($xpath, '//*[@id="logs-level-combo"]');
        /** @var array{options: list<array{value: string, disabled: bool}>, value: string} $config */
        $config = json_decode($combo->getAttribute('data-combo'), true, 512, JSON_THROW_ON_ERROR);

        foreach ($config['options'] as $option) {
            self::assertFalse($option['disabled'], $option['value'] . ' must stay selectable');
        }
        self::assertSame('DEBUG', $config['value']);
    }

    public function testFileTableOffersDownloadsForArchivesButNoViewButton(): void
    {
        $xpath = $this->xpath($this->render());

        self::assertSame(
            2,
            $this->countNodes($xpath, '//a[contains(@href, "/ui/logs/download?file=")]/parent::td'),
            'every file row offers a download',
        );

        self::assertSame(1, $this->countNodes($xpath, '//*[@data-logs-view]'), 'only the live log is viewable');
        self::assertSame(
            'app.log',
            $this->element($xpath, '//*[@data-logs-view]')->getAttribute('data-logs-view'),
        );
    }

    /**
     * The table is grouped by what wrote each file, with a group row where the origin
     * changes and none where it does not.
     */
    public function testFileTableGroupsTheRowsByOrigin(): void
    {
        $xpath = $this->xpath($this->render(['fileRows' => [
            ['name' => 'app.log', 'isArchive' => false, 'isCompressed' => false, 'sizeLabel' => '1.2 MB', 'mtime' => 1750000000, 'origin' => 'app'],
            ['name' => 'app.log.20260803-095848.gz', 'isArchive' => true, 'isCompressed' => true, 'sizeLabel' => '90 KB', 'mtime' => 1749000000, 'origin' => 'app'],
            ['name' => 'library-scan.log', 'isArchive' => false, 'isCompressed' => false, 'sizeLabel' => '3 MB', 'mtime' => 1750000000, 'origin' => 'system'],
            ['name' => 'convert-to-mkv.log', 'isArchive' => false, 'isCompressed' => false, 'sizeLabel' => '3 KB', 'mtime' => 1750000000, 'origin' => 'user'],
        ]]));

        $groups = $xpath->query('//tr[contains(@class, "data-table__group")]/th');
        self::assertNotFalse($groups);
        $labels = [];
        foreach ($groups as $group) {
            self::assertInstanceOf(DOMElement::class, $group);
            $labels[] = trim($group->textContent);
        }
        self::assertSame(['Tabularr', 'System Tasks', 'User Tasks'], $labels);
        self::assertSame(1, $this->countNodes($xpath, '//td[contains(@class, "data-table__fill")]/span[contains(@class, "badge")][normalize-space()="gz"]'));
    }

    /**
     * With no log directory the page must degrade to a caption in the table's place and
     * render no viewer hooks at all. A viewer wired to nothing would poll a 500 every
     * two seconds.
     */
    public function testUnconfiguredLogDirectoryRendersACaptionAndNoViewer(): void
    {
        $html = $this->render([
            'logDirConfigured' => false,
            'logDir'           => '',
            'fileRows'         => [],
        ], LogThreshold::Debug, []);

        $xpath = $this->xpath($html);
        self::assertSame(0, $this->countNodes($xpath, '//*[@id="logs-viewer"]'));
        self::assertSame(0, $this->countNodes($xpath, '//*[@id="logs-follow-toggle"]'));
        self::assertSame(0, $this->countNodes($xpath, '//*[@id="logs-open-viewer"]'));
        self::assertSame(
            1,
            $this->countNodes($xpath, '//p[contains(@class, "data-table-caption")][contains(normalize-space(.), "No log directory is configured")]'),
        );
        self::assertSame(0, $this->countNodes($xpath, '//*[contains(@class, "table-empty")]'));
    }

    /** The file inventory's three states: no directory, an empty one, and a listed one. */
    public function testFileInventoryStatesRenderInTheTablesPlace(): void
    {
        $xpath = $this->xpath($this->render(['fileRows' => []]));
        self::assertSame(
            1,
            $this->countNodes($xpath, '//p[contains(@class, "data-table-caption")][contains(normalize-space(.), "No log files found")]'),
        );
        self::assertSame(0, $this->countNodes($xpath, '//*[@id="logs-file-inventory"]'));

        $xpath = $this->xpath($this->render());
        self::assertSame(0, $this->countNodes($xpath, '//p[contains(@class, "data-table-caption")]'));
        self::assertSame(1, $this->countNodes($xpath, '//*[@id="logs-file-inventory"]/table[contains(@class, "data-table")]'));
    }

    /**
     * The rows partial is served inside the table's tbody, so it must emit rows and
     * nothing else. A stray wrapper element would land inside <tbody>.
     */
    public function testRowsPartialRendersOnlyRows(): void
    {
        $html = trim($this->renderer->render('partials/logs-file-table.php', [
            'fileRows' => [
                ['name' => 'app.log', 'isArchive' => false, 'isCompressed' => false, 'sizeLabel' => '1 KB', 'mtime' => 1750000000, 'origin' => 'app'],
            ],
        ]));

        self::assertStringStartsWith('<tr', $html);
        self::assertStringEndsWith('</tr>', $html);
    }

    /** A non-empty list keeps the same footer and page-size affordance on one page. */
    public function testPagerRemainsStableWhenEveryFileFitsOnOnePage(): void
    {
        $xpath = $this->xpath($this->render());
        self::assertSame(
            1,
            $this->countNodes($xpath, '//*[@id="logs-pagination"][contains(@class, "app-pagination")]'),
        );
        self::assertSame(3, $this->countNodes($xpath, '//*[@id="logs-pagination"]//button[@disabled]'));
        self::assertStringContainsString('aria-label="Page 1 of 1"', $this->render());
        self::assertStringContainsString('Log Files Per Page', $this->render());
    }

    public function testPagerRendersWhenTheInventorySpansMoreThanOnePage(): void
    {
        $pageRows = [];
        for ($i = 0; $i < 25; $i++) {
            $pageRows[] = [
                'name'         => 'app.log.' . $i,
                'isArchive'    => true,
                'isCompressed' => false,
                'sizeLabel'    => '1 KB',
                'mtime'        => 1750000000 + $i,
                'origin'       => 'app',
            ];
        }

        $html = $this->render([
            'fileRows'      => $pageRows,
            'fileInventory' => [
                'fileRows'   => $pageRows,
                'page'       => 1,
                'perPage'    => 25,
                'total'      => 26,
                'totalPages' => 2,
                'rangeStart' => 1,
                'rangeEnd'   => 25,
            ],
        ]);
        self::assertStringContainsString('id="logs-pagination"', $html);
        self::assertStringContainsString('aria-label="Page 2"', $html);
        self::assertStringContainsString('1–25 of 26 log files', $html);

        $xpath = $this->xpath($html);
        $next = $this->element($xpath, '//*[@id="logs-pagination"]//button[@aria-label="Next page"]');
        self::assertSame('/partials/logs/files?page=2&per_page=25', $next->getAttribute('hx-get'));
        self::assertSame('#logs-file-inventory', $next->getAttribute('hx-target'));
        self::assertTrue(
            $this->element($xpath, '//*[@id="logs-pagination"]//button[@aria-label="Previous page"]')
                ->hasAttribute('disabled'),
        );
    }

    /**
     * All logs-* classes on the rendered page, de-duplicated.
     *
     * @return list<string>
     */
    private function collectLogsClasses(string $html): array
    {
        preg_match_all('/class="([^"]*)"/', $html, $matches);

        $classes = [];
        foreach ($matches[1] as $attr) {
            foreach (preg_split('/\s+/', trim($attr)) ?: [] as $class) {
                if (str_starts_with($class, 'logs-')) {
                    $classes[$class] = true;
                }
            }
        }

        return array_keys($classes);
    }
}
