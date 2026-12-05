<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use Site\Brand\BrandKit;
use Site\Brand\ZipBuilder;
use Site\Data\SiteData;
use Site\Http\Request;
use Site\Http\StaticFiles;
use Site\Release\ReleasePlan;
use Site\SiteApp;
use Site\View\BrandView;
use Site\View\Logo;
use Tests\Support\ReadsFolders;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds the site to the logo kit: the Brand page offers every file, each version on its ground,
 * the header, footer and About page show the kit's lockups, the favicon is the slate app icon,
 * the zip is true to its sources, and every file is served and released.
 */
#[ReadsFolders('web/assets/fonts/ibm-plex', 'web/assets/img/logos')]
final class SiteBrandTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SITE = __DIR__ . '/../../../site';

    public function testThePageOffersEveryKitFileTheGuideAndTheZip(): void
    {
        $kit  = BrandKit::forSite(self::SITE);
        $body = $this->page();

        self::assertGreaterThan(60, count($kit->kitFiles()), 'Too few kit files were read, so this check reads no kit.');
        self::assertSame([], (new BrandView($kit))->unplaced, 'A kit file names no part or version the page knows.');
        foreach ([...array_keys($kit->files()), BrandKit::ZIP] as $path) {
            self::assertStringContainsString('href="' . BrandKit::URL . $path . '"', $body, "The page does not offer {$path}.");
        }
    }

    public function testEachPartShowsEveryVersionOnItsGroundWithAnSvgAndItsPngs(): void
    {
        $view = new BrandView(BrandKit::forSite(self::SITE));
        $body = $this->page();

        self::assertSame(array_keys(BrandView::PARTS), array_keys($view->parts));
        foreach ($view->parts as $part => $versions) {
            self::assertSame(array_keys(BrandView::VERSIONS), array_keys($versions));
            foreach ($versions as $version => $files) {
                self::assertSame('SVG', ($files[0] ?? null)?->label, "{$part} {$version} has no SVG.");
                self::assertCount($part === 'mark' ? 6 : 3, $files, "{$part} {$version} should carry an SVG and its PNGs.");
                self::assertStringContainsString(
                    '<div class="brand-ground brand-on-' . $version . "\">\n                    <img src=\"" . BrandView::preview($files) . '"',
                    $body,
                    "{$part} {$version} is not previewed on its ground.",
                );
            }
        }
    }

    public function testEachAvatarVersionShowsAsACircleWithAnSvgAndItsPngs(): void
    {
        $view = new BrandView(BrandKit::forSite(self::SITE));
        $body = $this->page();

        self::assertSame(array_keys(BrandView::AVATARS), array_keys($view->avatars));
        foreach ($view->avatars as $version => $files) {
            self::assertSame(['SVG', 'PNG 512 × 512', 'PNG 1024 × 1024'], array_map(static fn($file): string => $file->label, $files), "avatar {$version}");
            self::assertStringContainsString('<img src="' . BrandView::preview($files) . '" alt="Avatar, ' . $version . ' version, cropped to a circle"', $body);
        }
        self::assertStringContainsString('<div class="brand-versions brand-avatars">', $body);
    }

    public function testTheAppIconAndEachTrayStateShowWithTheirPngsAndIco(): void
    {
        $view = new BrandView(BrandKit::forSite(self::SITE));
        $body = $this->page();

        self::assertSame(array_keys(BrandView::ICONS), array_keys($view->icons));
        foreach ($view->icons as $version => $files) {
            $labels = array_map(static fn($file): string => $file->label, $files);
            $pngs   = $version === 'app' ? [16, 20, 22, 24, 32, 40, 48, 64, 96, 128, 256, 512] : [16, 20, 24, 32, 40];
            $svg    = $version === 'app' ? ['SVG'] : [];
            self::assertSame([...$svg, ...array_map(static fn(int $px): string => "PNG {$px} × {$px}", $pngs), 'ICO'], $labels, "icon {$version}");
            self::assertStringContainsString('<img src="' . BrandView::iconPreview($files) . '" alt="App icon, ' . $version . ' version"', $body);
        }
        self::assertStringEndsWith('/svg/icon/tabularr-icon-app.svg', BrandView::iconPreview($view->icons['app']));
        self::assertStringEndsWith('/png/icon/tabularr-icon-stopped-40x40.png', BrandView::iconPreview($view->icons['stopped']));
        self::assertStringContainsString('<div class="brand-versions brand-icons">', $body);
    }

    public function testTheMarkIsFourTilesSquareAndOnlyTheOneColorVersionsHollowTheGoldCell(): void
    {
        $kit = BrandKit::forSite(self::SITE);

        foreach (array_keys(BrandView::VERSIONS) as $version) {
            $source = $kit->source("svg/mark/tabularr-mark-{$version}.svg");
            self::assertNotNull($source, "The {$version} mark is not in the kit.");
            $svg = (string) file_get_contents($source);
            self::assertStringContainsString('viewBox="0 0 512 512"', $svg, "The {$version} mark has another artboard.");
            preg_match_all('/<path [^>]* d="([^"]+)"/', $svg, $tiles);
            self::assertCount(9, $tiles[1], "The {$version} mark should draw nine tiles and nothing else.");
            $subpaths = array_map(static fn(string $d): int => substr_count($d, 'M'), $tiles[1]);
            $hollow   = in_array($version, ['black', 'white'], true) ? [5 => 2] : [];
            self::assertSame($hollow, array_filter($subpaths, static fn(int $count): bool => $count > 1), "{$version} mark's hollow tile");
        }
    }

    public function testEveryLockupAPageShowsIsAMultipleOfEightPixelsTall(): void
    {
        $templates = glob(self::SITE . '/templates/*.php') ?: [];
        self::assertNotEmpty($templates);

        $heights = [];
        foreach ($templates as $template) {
            preg_match_all('/Logo::lockupHtml\((\d+)/', (string) file_get_contents($template), $found);
            array_push($heights, ...array_map(intval(...), $found[1]));
        }
        self::assertNotEmpty($heights, 'No template shows a lockup, so this check reads none.');
        foreach ($heights as $height) {
            self::assertSame(0, $height % 8, "A lockup {$height} px tall puts its tiles between pixels.");
        }
    }

    public function testThePageHeadingsStayAtLightOrRegular(): void
    {
        $css = (string) file_get_contents(self::SITE . '/public/assets/site.css');

        foreach (['.brand-head h1', '.brand-page h2', '.brand-page h3', '.brand-version h4'] as $selector) {
            self::assertMatchesRegularExpression('/^' . preg_quote($selector, '/') . ' \{[^}]*font-weight: (300|400);/m', $css, "{$selector} is heavier than Regular.");
        }
        preg_match_all('/<h([1-6])\b/', $this->page(), $levels);
        self::assertSame([], array_diff(array_unique($levels[1]), ['1', '2', '3', '4']), 'The page uses a heading level no Brand rule sets.');
    }

    public function testTheHeaderTheFooterAndTheAboutPageShowTheKitsLockups(): void
    {
        $kit   = BrandKit::forSite(self::SITE);
        $home  = $this->render('/');
        $about = $this->render('/about');

        foreach (Logo::LOCKUPS as $theme => [$path, $width, $height]) {
            $source = $kit->source($path);
            self::assertNotNull($source, "{$path} is not in the kit.");
            preg_match('/viewBox="0 0 ([\d.]+) ([\d.]+)"/', (string) file_get_contents($source), $box);
            self::assertSame([(float) ($box[1] ?? 0), (float) ($box[2] ?? 0)], [(float) $width, (float) $height], "{$path} has another artboard.");
            $img = 'class="logo-' . $theme . '" src="' . BrandKit::URL . $path . '" alt="Tabularr"';
            self::assertSame(2, substr_count($home, $img), "The header and the footer each show the {$theme} lockup.");
            self::assertSame(3, substr_count($about, $img), "The About page adds a {$theme} lockup to those two.");
        }
        self::assertStringNotContainsString('class="mark"', $home . $about, 'A page still draws the CSS mark.');
        self::assertStringContainsString('width="133" height="24"', Logo::lockupHtml(24), 'The light lockup keeps its proportions at 24 px.');
    }

    public function testTheFaviconIsSlateOnALightStripAndPaperOnADarkOneServedAndReleased(): void
    {
        $repo    = self::SITE . '/..';
        $favicon = (string) file_get_contents($repo . '/' . StaticFiles::FAVICON_FILE);
        $static  = new StaticFiles(self::SITE . '/public', $repo . '/web/assets/fonts/ibm-plex', $repo . '/web/assets/img/logos', null, BrandKit::forSite(self::SITE), $repo . '/' . StaticFiles::FAVICON_FILE);
        $served  = $static->respond(Logo::FAVICON);
        $png     = $static->respond(Logo::FAVICON_PNG);
        $head    = $this->render('/');
        $files   = (new ReleasePlan(self::SITE))->files();

        self::assertSame('image/svg+xml', $served?->headers['Content-Type']);
        self::assertSame($favicon, $served->body);
        self::assertStringContainsString('.ground{fill:#39424c}.ink{fill:#f2f2f2}', $favicon);
        self::assertStringContainsString('@media (prefers-color-scheme: dark){.ground{fill:#f2f2f2}.ink{fill:#39424c}}', $favicon);
        self::assertSame(1, substr_count($favicon, 'class="ground"'), 'The square alone is the ground.');
        self::assertSame(6, substr_count($favicon, 'class="ink"'), 'The six slate or paper tiles follow the scheme, and the teal and gold ones stay.');
        self::assertSame('image/png', $png?->headers['Content-Type']);
        self::assertStringContainsString('<link rel="icon" href="' . Logo::FAVICON_PNG . '" sizes="32x32" type="image/png">', $head);
        self::assertStringContainsString('<link rel="icon" href="' . Logo::FAVICON . '" type="image/svg+xml">', $head);
        self::assertSame(realpath($repo . '/' . StaticFiles::FAVICON_FILE), realpath($files['public' . Logo::FAVICON]));
        self::assertSame(realpath($repo . '/' . StaticFiles::FAVICON_PNG_FILE), realpath($files['public' . Logo::FAVICON_PNG]));
    }

    public function testRubikAppearsInNoStylesheetOfTheSiteOrTheApp(): void
    {
        $sheets = [...(glob(self::SITE . '/public/assets/*.css') ?: []), ...(glob(self::SITE . '/../web/assets/css/*/*.css') ?: [])];

        self::assertGreaterThan(50, count($sheets), 'Too few stylesheets were read, so this check reads none.');
        foreach ($sheets as $sheet) {
            self::assertStringNotContainsStringIgnoringCase('rubik', (string) file_get_contents($sheet), basename($sheet) . ' names Rubik, which belongs to the logo alone.');
        }
    }

    public function testTheZipHoldsEveryKitFileAndTheGuideUnderOneFolder(): void
    {
        $kit     = BrandKit::forSite(self::SITE);
        $entries = $this->unzip($kit->zip(1_793_000_000));

        $expected = [];
        foreach ($kit->files() as $path => $source) {
            $expected[BrandKit::ZIP_FOLDER . '/' . $path] = (string) file_get_contents($source);
        }
        self::assertSame(array_keys($expected), array_keys($entries));
        foreach ($expected as $name => $bytes) {
            self::assertTrue($entries[$name] === $bytes, "{$name} does not unpack to its source.");
        }
    }

    public function testTheZipStoresWhatDeflateCannotShrinkAndDatesEveryEntry(): void
    {
        $zip = ZipBuilder::build(['a.txt' => str_repeat('table ', 200), 'b.bin' => "\x00\xff"], 1_793_000_000);

        self::assertSame(['a.txt' => str_repeat('table ', 200), 'b.bin' => "\x00\xff"], $this->unzip($zip));
        $local = $this->fields('vflags/vmethod/vtime/vdate', $zip, 6);
        self::assertSame(8, $local['method'] ?? null);
        // 2026-10-26 07:33:20 UTC, in MS-DOS fields.
        self::assertSame((46 << 9) | (10 << 5) | 26, $local['date'] ?? null);
        self::assertSame((7 << 11) | (33 << 5) | 10, $local['time'] ?? null);
    }

    public function testTheDevelopmentServerServesTheKitTheGuideAndTheZip(): void
    {
        $repo   = self::SITE . '/..';
        $static = new StaticFiles(self::SITE . '/public', $repo . '/web/assets/fonts/ibm-plex', $repo . '/web/assets/img/logos', null, BrandKit::forSite(self::SITE));

        self::assertSame('image/svg+xml', $static->respond('/assets/brand/svg/mark/tabularr-mark-light.svg')?->headers['Content-Type']);
        self::assertSame('image/png', $static->respond('/assets/brand/png/mark/tabularr-mark-dark-16x16.png')?->headers['Content-Type']);
        self::assertSame('image/x-icon', $static->respond('/assets/brand/ico/icon/tabularr-icon-app.ico')?->headers['Content-Type']);
        self::assertSame('text/plain; charset=utf-8', $static->respond('/assets/brand/' . BrandKit::FONT_LICENSE)?->headers['Content-Type']);
        self::assertSame('application/pdf', $static->respond('/assets/brand/' . BrandKit::GUIDE)?->headers['Content-Type']);
        $zip = $static->respond('/assets/brand/' . BrandKit::ZIP);
        self::assertSame('application/zip', $zip?->headers['Content-Type']);
        self::assertStringStartsWith("PK\x03\x04", $zip->body);
        self::assertNull($static->respond('/assets/brand/svg/mark/tabularr-mark-gold.svg'));
        self::assertNull($static->respond('/assets/brand/../logo/build.py'));
        self::assertNull($static->respond('/assets/brand/svg/mark'));
    }

    public function testAReleaseTreeCarriesEveryKitFileAndTheGuide(): void
    {
        $files = (new ReleasePlan(self::SITE))->files();

        foreach (BrandKit::forSite(self::SITE)->files() as $path => $source) {
            self::assertSame(realpath($source), realpath($files[BrandKit::TREE_DIR . '/' . $path] ?? ''), "The tree does not carry {$path}.");
        }
    }

    public function testATreeReadsItsOwnCopyAndItsBuiltZip(): void
    {
        $tree  = $this->createTemporaryDirectory('brand-tree');
        $brand = $tree . '/' . BrandKit::TREE_DIR;
        mkdir($brand . '/svg/mark', 0o777, true);
        file_put_contents($brand . '/svg/mark/tabularr-mark-light.svg', '<svg/>');
        file_put_contents($brand . '/' . BrandKit::GUIDE, '%PDF');
        file_put_contents($brand . '/' . BrandKit::ZIP, 'zip bytes');
        $kit = BrandKit::forSite($tree);

        self::assertSame(['svg/mark/tabularr-mark-light.svg'], array_keys($kit->kitFiles()));
        self::assertSame([BrandKit::GUIDE => $brand . '/' . BrandKit::GUIDE], array_slice($kit->files(), 1));
        self::assertSame(9, $kit->zipSize());
        self::assertSame('zip bytes', $kit->zipBytes());
    }

    private function page(): string
    {
        return $this->render('/brand');
    }

    private function render(string $path): string
    {
        $response = (new SiteApp(self::SITE, SiteData::load(self::SITE)))->handle(new Request('GET', $path));
        self::assertSame(200, $response->status, $path);

        return $response->body;
    }

    /**
     * Reads a zip through its central directory, checking each entry's CRC, as an unzip tool does.
     *
     * @return array<string, string> Each entry's contents, by name, in the archive's order.
     */
    private function unzip(string $zip): array
    {
        $end = $this->fields('Vsig/vdisk/vcdDisk/vcount/vtotal/Vsize/Voffset/vcomment', $zip, strlen($zip) - 22);
        self::assertSame(0x06054b50, $end['sig']);

        $entries = [];
        $at      = $end['offset'];
        for ($i = 0; $i < $end['total']; $i++) {
            $head = $this->fields('Vsig/vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vpacked/Vsize/vname/vextra/vcomment/vdisk/vinternal/Vexternal/Voffset', $zip, $at);
            self::assertSame(0x02014b50, $head['sig']);
            $name  = substr($zip, $at + 46, $head['name']);
            $local = $this->fields('Vsig/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vpacked/Vsize/vname/vextra', $zip, $head['offset']);
            self::assertSame(0x04034b50, $local['sig']);
            $packed = substr($zip, $head['offset'] + 30 + $local['name'] + $local['extra'], $head['packed']);
            $bytes  = $head['method'] === 8 ? (string) gzinflate($packed) : $packed;
            self::assertSame($head['size'], strlen($bytes), $name);
            self::assertSame($head['crc'], crc32($bytes), $name);
            $entries[$name] = $bytes;
            $at += 46 + $head['name'] + $head['extra'] + $head['comment'];
        }
        self::assertSame($end['offset'] + $end['size'], strlen($zip) - 22, 'The central directory does not end where the end record starts.');

        return $entries;
    }

    /**
     * The little-endian fields of one zip record, read with `unpack()`.
     *
     * @return array<int|string, int>
     */
    private function fields(string $format, string $zip, int $offset): array
    {
        $fields = unpack($format, $zip, $offset);
        self::assertIsArray($fields);

        return array_map(static fn(mixed $value): int => is_int($value) ? $value : -1, $fields);
    }
}
