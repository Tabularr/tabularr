<?php

declare(strict_types=1);

namespace Tests\Unit\Presets;

use PHPUnit\Framework\TestCase;
use PresetSite\Preview\CatalogBuilder;
use PresetSite\Preview\CatalogBuilderFactory;
use PresetSite\Preview\PreviewAssets;
use PresetSite\Preview\StrictLogger;

/**
 * Holds the previews to the app's stylesheets: every class a drawing uses has a rule in what the
 * drawing loads, and the stylesheets keep the app's own layers.
 *
 * @phpstan-import-type CatalogArray from \PresetSite\Catalog\Catalog
 */
final class PresetPreviewStylesTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /**
     * Classes a cell carries for the app's scripts, or for a state no preview shows. Each gives
     * its reason.
     *
     * @var array<string, string>
     */
    private const array WITHOUT_A_RULE = [
        'media-row' => 'A row of the table, which the app styles by its state alone.',
    ];

    /** @var array{data: CatalogArray, drawings: array<string, string>} */
    private static array $built;

    public static function setUpBeforeClass(): void
    {
        self::$built = CatalogBuilderFactory::create(self::ROOT . '/presets', self::ROOT, new StrictLogger(), 1_800_000_000)->build('1.2.3', '/preview-assets/x', []);
    }

    public function testEveryClassOfADrawingHasARule(): void
    {
        $files = (new PreviewAssets(self::ROOT, self::ROOT . '/presets'))->files();
        $css   = $files['preview.css'] . $files['frame.css'];
        $used  = [];
        foreach (self::$built['drawings'] as $html) {
            preg_match_all('~class="([^"]*)"~', $html, $found);
            foreach ($found[1] as $classes) {
                foreach (preg_split('~\s+~', trim($classes)) ?: [] as $class) {
                    $used[$class] = true;
                }
            }
        }
        self::assertArrayHasKey('style-deco', $used);
        self::assertArrayHasKey('utf-flag-img', $used, 'No drawing shows a flag, so the scan reads too little.');

        $missing = [];
        foreach (array_keys($used) as $class) {
            if ($class !== '' && !isset(self::WITHOUT_A_RULE[$class]) && preg_match('~\.' . preg_quote((string) $class, '~') . '(?![\w-])~', $css) !== 1) {
                $missing[] = $class;
            }
        }
        self::assertSame([], $missing, 'Add the stylesheet that holds the rule to PreviewAssets::LAYERS, or the reason to WITHOUT_A_RULE.');
        self::assertSame([], array_diff(array_keys(self::WITHOUT_A_RULE), array_keys($used)), 'No drawing uses these.');
    }

    public function testTheStylesheetsKeepTheAppsLayers(): void
    {
        $layout = (string) file_get_contents(self::ROOT . '/src/Web/Views/layout.php');
        self::assertStringContainsString(PreviewAssets::ORDER, $layout);
        if (preg_match('~\$cssLayers = \[(.*?)\n    \];~s', $layout, $block) !== 1) {
            self::fail('layout.php lists its stylesheets another way.');
        }
        preg_match_all("~'(\w+)' => \[(.*?)\]~s", $block[1], $layers, PREG_SET_ORDER);
        $app = [];
        foreach ($layers as [, $layer, $names]) {
            preg_match_all("~'([\w-]+)'~", $names, $found);
            foreach ($found[1] as $position => $name) {
                $app['css/app/' . $name . '.css'] = [$layer, $position];
            }
        }
        self::assertGreaterThan(60, count($app), 'Too few stylesheets were read from layout.php.');

        foreach (PreviewAssets::LAYERS as $layer => $files) {
            $last = -1;
            foreach ($files as $file) {
                if (str_starts_with($file, 'css/themes/') || $layer === 'vendor') {
                    continue;
                }
                self::assertSame($layer, $app[$file][0] ?? '', "{$file} is in another layer of the app.");
                self::assertGreaterThan($last, $app[$file][1], "{$file} is out of the app's order.");
                $last = $app[$file][1];
            }
        }
    }

    public function testADrawingLoadsOnlyWhatTheSiteHolds(): void
    {
        $files = (new PreviewAssets(self::ROOT, self::ROOT . '/presets'))->files();
        $held  = array_keys($files + (new PreviewAssets(self::ROOT, self::ROOT . '/presets'))->flags());
        foreach (self::$built['drawings'] as $name => $html) {
            preg_match_all('~(?:src|href)="([^"]*)"~', $html, $found);
            foreach ($found[1] as $url) {
                self::assertStringStartsWith('/preview-assets/x/', $url, $name);
                self::assertContains(substr($url, strlen('/preview-assets/x/')), $held, $name);
            }
            self::assertDoesNotMatchRegularExpression('~<script|\son\w+=|javascript:~i', $html, $name);
        }
        preg_match_all('~url\("?(fonts/[^")]+)~', $files['preview.css'], $fonts);
        self::assertNotSame([], $fonts[1]);
        self::assertSame([], array_diff($fonts[1], $held));
    }

    public function testEveryTemplateHasItsDrawingsAndItsFile(): void
    {
        // The website shows no track templates yet, and every tag set.
        $templates = glob(self::ROOT . '/' . CatalogBuilder::TEMPLATES . '/{column,filter,style,tag_set}/*.json', GLOB_BRACE) ?: [];
        self::assertGreaterThan(100, count($templates));
        self::assertCount(count($templates), self::$built['data']['presets']);

        foreach (self::$built['data']['presets'] as $preset) {
            self::assertArrayHasKey($preset['id'] . '-table.html', self::$built['drawings']);
            self::assertArrayHasKey($preset['id'] . '-card.html', self::$built['drawings']);
            self::assertSame($preset['kind'] === 'style', isset(self::$built['drawings'][$preset['id'] . '-marks.html']), $preset['name']);
            $file = json_decode($preset['json'], true);
            self::assertIsArray($file);
            // UiPresetRepository::exportPreset() writes these keys, and the builder's Import reads them.
            self::assertSame(['version', 'made_with', 'preset_type', 'name', 'config'], array_keys($file));
            self::assertSame([1, '1.2.3', $preset['kind'], $preset['name']], [$file['version'], $file['made_with'], $file['preset_type'], $file['name']]);
            self::assertSame('Tabularr 1.2.3', $preset['made_with']);
        }
    }

    public function testEveryMarkOfAStyleHasItsSample(): void
    {
        $without = [];
        foreach (self::$built['data']['presets'] as $preset) {
            if ($preset['kind'] === 'style' && str_contains(self::$built['drawings'][$preset['id'] . '-marks.html'], '<td class="marks-sample"></td>')) {
                $without[] = $preset['name'];
            }
        }

        self::assertSame([], $without, 'A style of these draws no sample.');
    }
}
