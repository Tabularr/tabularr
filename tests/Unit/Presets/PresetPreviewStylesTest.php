<?php

declare(strict_types=1);

namespace Tests\Unit\Presets;

use App\Core\Utils\StoredColor;
use Dom\HTMLDocument;
use PHPUnit\Framework\TestCase;
use PresetSite\Catalog\Catalog;
use PresetSite\Preview\CatalogBuilder;
use PresetSite\Preview\CatalogBuilderFactory;
use PresetSite\Preview\PreviewAssets;
use PresetSite\Preview\StrictLogger;
use PresetSite\Release\DrawerTree;

/**
 * Holds the previews to the app's stylesheets: every class a drawing uses has a rule in what the
 * drawing loads, and the stylesheets keep the app's own layers.
 *
 * @phpstan-import-type CatalogArray from \PresetSite\Catalog\Catalog
 * @phpstan-import-type PresetArray from \PresetSite\Catalog\Preset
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

    /** The most bytes the previews' stylesheet may hold, a tenth above the 131,780 bytes it holds of the templates' drawings and the icons. */
    private const int STYLESHEET_CEILING_BYTES = 145_000;

    /** @var array{data: CatalogArray, drawings: array<string, string>} */
    private static array $built;

    /** @var list<PresetArray> The presets as drawn, before the tree's folder took the mark's place. */
    private static array $marked;

    public static function setUpBeforeClass(): void
    {
        $drawn       = CatalogBuilderFactory::create(self::ROOT . '/presets', self::ROOT, new StrictLogger(), 1_800_000_000)->build('1.2.3', Catalog::ASSETS_MARK, []);
        self::$marked = $drawn['data']['presets'];
        self::$built  = CatalogBuilder::placed($drawn, '/preview-assets/x');
    }

    /**
     * Each preset's fingerprint is of its drawings as the tree holds them, so a drawing drawn anew or a
     * folder of the previews' files of another name gives it another address.
     */
    public function testEveryPresetHasTheFingerprintOfItsDrawings(): void
    {
        foreach (self::$built['data']['presets'] as $position => $preset) {
            self::assertMatchesRegularExpression('~^[0-9a-f]{10}$~D', $preset['print'] ?? '', $preset['name']);
            self::assertNotSame(self::$marked[$position]['print'] ?? '', $preset['print'] ?? '', $preset['name']);
        }
        self::assertSame('/preview-assets/x', self::$built['data']['assets']);
        foreach (self::$built['drawings'] as $name => $html) {
            self::assertStringNotContainsString(Catalog::ASSETS_MARK, $html, $name);
        }
    }

    /**
     * The previews' stylesheet holds every rule that matches an element of a drawing, in its own layer,
     * and every custom property such a rule or a drawing's own style reads. The browser's own selector
     * engine, through `Dom\HTMLDocument`, decides what matches, and a rule's state, such as `:hover` or
     * `::before`, counts as matching.
     */
    public function testTheStylesheetKeepsEveryRuleADrawingUses(): void
    {
        $assets  = new PreviewAssets(self::ROOT, self::ROOT . '/presets');
        $full    = self::rules($assets->files()['preview.css']);
        $trimmed = $assets->files(PreviewAssets::rulesFor(self::$built['drawings'], []))['preview.css'];
        $kept    = array_fill_keys(self::rules($trimmed), true);
        // Drawings of one shape use the same rules, so one of each shape is enough.
        $documents = [];
        foreach (self::$built['drawings'] as $name => $html) {
            $document = HTMLDocument::createFromString(str_replace(Catalog::THEME_MARK, 'data-theme="light"', $html), LIBXML_NOERROR);
            $shape    = [];
            foreach ($document->getElementsByTagName('*') as $element) {
                $shape[$element->tagName . '.' . $element->getAttribute('class') . '[' . implode(',', array_map(static fn($a): string => $a->name, iterator_to_array($element->attributes))) . ']'] = true;
            }
            ksort($shape);
            $documents[md5(implode("\n", array_keys($shape)))] ??= $document;
        }
        self::assertGreaterThan(10, count($documents));

        $missing = [];
        foreach ($full as $rule) {
            [$layer, $selector] = explode("\t", $rule, 2);
            $selector = (string) preg_replace('~::?(?:before|after|placeholder|marker|selection|hover|focus-visible|focus-within|focus|active|visited|link|first-letter|first-line|-webkit-[\w-]+|-moz-[\w-]+)(?![\w-])~', ':where(*)', strtok($selector, '{') ?: '');
            // A rule of custom properties alone is held by what reads them, below.
            // A step of keyframes, such as 0% or to, is no selector.
            if (trim($selector) === '' || str_contains($selector, '@') || str_ends_with($rule, '{}') || preg_match('~^(?:\s*(?:[\d.]+%|from|to)\s*,?)+$~', $selector) === 1) {
                continue;
            }
            foreach ($documents as $document) {
                if ($document->querySelector($selector) !== null) {
                    isset($kept[$rule]) || $missing[] = $rule;
                    break;
                }
            }
        }
        self::assertSame([], array_slice($missing, 0, 10), count($missing) . ' rules a drawing uses are missing.');
        self::assertLessThan(0.45 * strlen($assets->files()['preview.css']), strlen($trimmed), 'The stylesheet still holds much that no drawing uses.');

        preg_match_all('~var\(\s*(--[\w-]+)~', $trimmed . implode('', self::$built['drawings']) . $assets->files()['frame.css'], $read);
        // The themes and tokens give every element their properties. A property another rule gives is held with that rule above.
        preg_match_all('~(?:^|[}\s])(?::root|:host|html|\[data-theme)[^{,]*\{([^}]*)\}~', $assets->files()['preview.css'], $themes);
        preg_match_all('~(--[\w-]+)\s*:~', implode(';', $themes[1]), $definedInFull);
        preg_match_all('~(--[\w-]+)\s*:~', $trimmed, $defined);
        self::assertSame([], array_values(array_diff(array_intersect(array_unique($read[1]), $definedInFull[1]), $defined[1])), 'A property that is read lost its value.');
    }

    /**
     * The previews' stylesheet the build writes, of what the drawings use and every icon a preset can
     * name, stays under a ceiling in bytes, because every preset page of the site loads it. Each rule
     * the test above holds may stay while the file grows back to the whole app stylesheet, which is
     * 357,055 bytes, so this ceiling is what keeps it near the 132,029 bytes the build trimmed it to.
     */
    public function testTheStylesheetStaysUnderItsCeilingInBytes(): void
    {
        $assets  = new PreviewAssets(self::ROOT, self::ROOT . '/presets');
        $written = $assets->files(PreviewAssets::rulesFor(self::$built['drawings'], (new DrawerTree(self::ROOT, self::ROOT))->icons()))['preview.css'];

        self::assertLessThan(self::STYLESHEET_CEILING_BYTES, strlen($written), 'The previews\' stylesheet grew. Find the rules no drawing uses, or raise the ceiling with the reason.');
    }

    /** A submitted preset can name any icon and any color of Tabularr's, which no drawing of the build may show. */
    public function testTheStylesheetKeepsEveryIconAndColorAPresetCanName(): void
    {
        $assets  = new PreviewAssets(self::ROOT, self::ROOT . '/presets');
        $trimmed = $assets->files(PreviewAssets::rulesFor([], ['fa-dragon', 'fa-hippo']))['preview.css'];

        self::assertStringContainsString('.fa-dragon:before', $trimmed);
        self::assertStringContainsString('.fa-hippo:before', $trimmed);
        self::assertStringNotContainsString('.fa-otter:before', $trimmed);
        foreach (StoredColor::PALETTE as $color) {
            self::assertMatchesRegularExpression('~--' . $color . '-fill\s*:~', $trimmed, $color);
        }
        self::assertMatchesRegularExpression('~--warning-icon\s*:~', $trimmed);
    }

    /**
     * Every style rule of a stylesheet, as its layer, a tab, and its text with no space around its parts.
     *
     * @return list<string>
     */
    private static function rules(string $css): array
    {
        $css   = (string) preg_replace('~/\*.*?\*/~s', '', $css);
        $rules = [];
        $layer = '';
        $depth = 0;
        $open  = [];
        $start = 0;
        $end   = strlen($css);
        for ($at = 0; $at < $end; $at++) {
            $char = $css[$at];
            if ($char === '"' || $char === "'") {
                $close = strpos($css, $char, $at + 1);
                $at    = $close === false ? $end : $close;
            } elseif ($char === ';') {
                $start = $at + 1;
            } elseif ($char === '{') {
                $prelude = trim(substr($css, $start, $at - $start));
                $open[]  = [$prelude, $at];
                if (preg_match('~^@layer\s+(\w+)$~', $prelude, $m) === 1) {
                    $layer = $m[1];
                }
                $start = $at + 1;
            } elseif ($char === '}') {
                [$prelude, $from] = array_pop($open) ?? ['', $at];
                if (!str_starts_with($prelude, '@') && !str_contains(substr($css, $from + 1, $at - $from - 1), '{') && !self::insideKeyframes($open)) {
                    $body    = implode(';', array_filter(array_map(trim(...), explode(';', substr($css, $from + 1, $at - $from - 1))), static fn(string $part): bool => $part !== '' && !str_starts_with($part, '--')));
                    $rules[] = $layer . "\t" . preg_replace('~\s+~', ' ', $prelude) . '{' . $body . '}';
                }
                $start = $at + 1;
            }
        }

        return array_values(array_unique($rules));
    }

    /**
     * @param list<array{string, int}> $open
     */
    private static function insideKeyframes(array $open): bool
    {
        foreach ($open as [$prelude]) {
            if (str_starts_with($prelude, '@keyframes') || str_starts_with($prelude, '@font-face')) {
                return true;
            }
        }

        return false;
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
