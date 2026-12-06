<?php

declare(strict_types=1);

namespace Tests\Unit\Presets;

use PHPUnit\Framework\TestCase;
use PresetSite\Catalog\Catalog;
use PresetSite\Catalog\Query;
use PresetSite\Http\WebRequest;
use PresetSite\PresetApp;
use PresetSite\View\GalleryView;
use PresetSite\View\Pages;
use Site\Http\Request;
use Site\Http\Response;
use Site\View\SiteUrls;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds the preset website's pages to a small catalog: its list, a preset's page, its file, its
 * drawings, and what it refuses.
 *
 * @phpstan-import-type PresetArray from \PresetSite\Catalog\Preset
 */
final class PresetSiteTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ROOT = __DIR__ . '/../../..';

    private PresetApp $app;

    protected function setUp(): void
    {
        $tree = $this->createTemporaryDirectory('presets');
        mkdir($tree . '/' . Catalog::PREVIEW_DIR, 0o777, true);
        file_put_contents($tree . '/' . Catalog::PREVIEW_DIR . '/aaaaaaaa-table.html', '<html data-theme="{theme}">drawing</html>');
        $this->app = new PresetApp(new Pages(self::ROOT . '/site/templates', self::ROOT . '/presets/templates', Catalog::fromArray($tree, ['version' => '0.1.0-beta', 'files' => 40, 'assets' => '/preview-assets/0123456789', 'sections' => ['guides'], 'presets' => $this->presets()]), new SiteUrls(SiteUrls::PRESETS)));
    }

    public function testTheListShowsOnePageOfThePresets(): void
    {
        $body = $this->get('/')->body;

        self::assertStringContainsString('The 30 columns, filters, and styles that come with Tabularr', $body);
        self::assertStringContainsString('drawn by Tabularr 0.1.0-beta itself', $body);
        self::assertStringContainsString('1 to 24 of 30 presets', $body);
        self::assertSame(GalleryView::PER_PAGE, substr_count($body, '<article'));
        self::assertStringContainsString('25 to 30 of 30 presets', $this->get('/', ['page' => '2'])->body);
        self::assertStringContainsString('25 to 30 of 30 presets', $this->get('/', ['page' => '99'])->body);
        self::assertStringNotContainsString('class="ps-pages"', $this->get('/', ['q' => 'hdr'])->body);
    }

    public function testEveryWordOfASearchMustBeInThePreset(): void
    {
        self::assertStringContainsString('1 preset that comes with Tabularr', $this->get('/', ['q' => 'HDR dolby'])->body);
        self::assertStringContainsString('0 presets<', $this->get('/', ['q' => 'hdr nothing'])->body);
        self::assertStringContainsString('No preset matches. Try fewer words, or take a filter away.', $this->get('/', ['q' => 'hdr nothing'])->body);

        $hostile = $this->get('/', ['q' => '"><script>alert(1)</script>', 'category' => '"><b>', 'kind' => 'x', 'sort' => 'x', 'page' => '-1'])->body;
        self::assertStringNotContainsString('<script>alert', $hostile);
        self::assertStringNotContainsString('"><b>', $hostile);
    }

    public function testKindsCategoriesAndTheOrderNarrowAndSort(): void
    {
        $styles = $this->get('/', ['kind' => 'style', 'q' => 'hdr'])->body;
        self::assertStringContainsString('1 style that comes with Tabularr and is already in it, on the Included tab<', $styles);
        self::assertStringContainsString('<input type="hidden" name="kind" value="style">', $styles);
        self::assertStringContainsString('href="/?q=hdr&amp;kind=filter"', $styles);

        $audio = $this->get('/', ['category' => 'Audio'])->body;
        self::assertStringContainsString('>Audio <span>28</span>', $audio);
        self::assertStringContainsString('>Filters <span>28</span>', $audio, 'A kind counts within the category asked for.');

        $byCategory = $this->get('/', ['sort' => 'category'])->body;
        self::assertStringContainsString('<option value="category" selected>', $byCategory);
        self::assertStringNotContainsString('HDR Colors<', $byCategory, 'Audio comes before Video.');
        self::assertStringContainsString('HDR Colors<', $this->get('/', ['sort' => 'category', 'page' => '2'])->body);
    }

    public function testAPresetsPageNamesWhatDrewItAndTheAppsOwnButtons(): void
    {
        $body = $this->get('/p/aaaaaaaa/hdr-colors')->body;

        foreach (['<h1>HDR Colors</h1>', 'Tabularr 0.1.0-beta, invented library', "<h3>Made with</h3>\n            <p>Tabularr 0.1.0-beta</p>", 'Copy for import', 'Download file', 'Copy link', 'AGPL-3.0-or-later', 'Edit Style Presets…', 'ui-button">Review…</span>', 'ui-button">Save</span>', 'data-src="/preview/aaaaaaaa/0123abcdef/table"', 'data-src="/preview/aaaaaaaa/0123abcdef/marks"'] as $text) {
            self::assertStringContainsString($text, $body);
        }
        self::assertStringContainsString('<title>HDR Colors · Presets · Tabularr</title>', $body);
        self::assertStringContainsString('&quot;name&quot;: &quot;&lt;HDR&gt;&quot;,', $body);
        self::assertStringContainsString('&quot;author&quot;: &quot;Tabularr&quot;', $body, 'What Copy gives names no author.');

        $filter = $this->get('/p/bbbbbbbb/4k')->body;
        self::assertStringContainsString('<b>3</b> of 40 files match', $filter);
        self::assertStringContainsString('<span class="ps-join">OR</span>', $filter);
        self::assertStringContainsString('so nothing shows there', $filter);
    }

    public function testATagSetHasItsOwnListAndThePageNamesTheTitleTagsSteps(): void
    {
        $tree = $this->createTemporaryDirectory('presets-tag-sets');
        $set  = ['id' => 'cccccccc', 'slug' => 'starter-rules', 'kind' => 'tag_set', 'name' => 'Starter Rules', 'category' => 'Packs', 'description' => 'Twelve rules.', 'file' => 'tag-set-starter-rules.json', 'json' => '{"name": "Starter Rules"}', 'made_with' => 'Tabularr 0.1.0-beta', 'search' => "starter rules\ntag set", 'matches' => 12, 'marks' => 420,
            'rules' => [['field' => 'Remux by File Name', 'operator' => 'gives', 'values' => 'Remux', 'join' => ''], ['field' => 'Anime by Folder', 'operator' => 'gives', 'values' => 'Anime', 'join' => '']],
            'columns' => [['label' => 'Remux', 'group' => 'Video'], ['label' => 'Anime', 'group' => 'Library']], 'empty' => ['Anime by Folder']];
        $app  = new PresetApp(new Pages(self::ROOT . '/site/templates', self::ROOT . '/presets/templates', Catalog::fromArray($tree, ['version' => '0.1.0-beta', 'files' => 40, 'assets' => '/preview-assets/0123456789', 'sections' => ['guides'], 'presets' => [...$this->presets(), $set]]), new SiteUrls(SiteUrls::PRESETS)));
        $get  = static fn(string $path, string $kind = ''): string => $app->handle(WebRequest::get($path, $kind === '' ? [] : ['kind' => $kind]))->body;

        $list = $get('/');
        self::assertStringContainsString('The 31 columns, filters, styles, and tag sets that come with Tabularr', $list);
        self::assertStringContainsString('>Tag Sets <span>1</span>', $list);
        self::assertStringNotContainsString('>Tag Sets <span>', $this->get('/')->body, 'A release before tag sets offers none.');
        self::assertStringContainsString('1 tag set that comes with Tabularr', $get('/', 'tag_set'));

        $page = $get('/p/cccccccc/starter-rules');
        foreach (['<h1>Starter Rules</h1>', '<span class="ps-type ps-type--tag-set">Tag Set</span>', '>Tag Sets</a>', '<b>12</b> invented titles get a tag', '<h2>Tags</h2>', '<h2>Rules</h2>', '<span class="ps-field">Remux by File Name</span><span class="ps-op">gives</span><span class="ps-val">Remux</span>', 'No invented title fits Anime by Folder', 'Import from File…', 'Add Tag Set', 'Use Yours', 'Rename', 'Select it in the list of sets', 'never holds a connection', 'height="422"', 'download="tag-set-starter-rules.json"'] as $text) {
            self::assertStringContainsString($text, $page);
        }
        self::assertStringNotContainsString('Edit tag_set presets', $page);
        self::assertStringNotContainsString('above the table', $page);
    }

    /** A tag set's frame is as tall as its rules, however many it has, so none of them sits behind a scroll inside it. */
    public function testATagSetsFrameHoldsAllOfItsRules(): void
    {
        $tree = $this->createTemporaryDirectory('presets-tag-sets');
        $set  = ['id' => 'cccccccc', 'slug' => 'starter-rules', 'kind' => 'tag_set', 'name' => 'Starter Rules', 'category' => 'Packs', 'description' => 'Twelve rules.', 'file' => 'tag-set-starter-rules.json', 'json' => '{"name": "Starter Rules"}', 'made_with' => 'Tabularr 0.1.0-beta', 'search' => 'starter rules', 'matches' => 12, 'marks' => 1_081, 'rules' => [], 'columns' => [], 'empty' => []];
        $app  = new PresetApp(new Pages(self::ROOT . '/site/templates', self::ROOT . '/presets/templates', Catalog::fromArray($tree, ['version' => '0.1.0-beta', 'files' => 40, 'assets' => '/preview-assets/0123456789', 'sections' => ['guides'], 'presets' => [...$this->presets(), $set]]), new SiteUrls(SiteUrls::PRESETS)));

        self::assertSame(2, substr_count($app->handle(WebRequest::get('/p/cccccccc/starter-rules'))->body, 'height="1083"'));
    }

    public function testNothingOfTheLaterPhasesShows(): void
    {
        foreach (['/', '/p/aaaaaaaa/hdr-colors'] as $path) {
            self::assertDoesNotMatchRegularExpression('~Submit|Sign in|GitHub|downloads|rating|Report this~i', (string) preg_replace('~<(?:header|footer).*?</(?:header|footer)>~s', '', $this->get($path)->body), $path);
        }
    }

    public function testTheIdIsWhatCounts(): void
    {
        foreach (['/p/aaaaaaaa', '/p/aaaaaaaa/an-older-name'] as $path) {
            $answer = $this->get($path);
            self::assertSame(301, $answer->status);
            self::assertSame('/p/aaaaaaaa/hdr-colors', $answer->headers['Location']);
        }
        foreach (['/p/zzzz', '/p/ffffffff/x', '/p/aaaaaaaa/a/b', '/preview/aaaaaaaa/nothing', '/preview/ffffffff/table', '/preview/aaaaaaaa/card', '/p/aaaaaaaa/../x', '/about'] as $path) {
            self::assertSame(404, $this->get($path)->status, $path);
        }
        self::assertStringContainsString('Browse the presets', $this->get('/about')->body);
    }

    /**
     * Rate It in Tabularr links to a preset's id with `from=tabularr`, and the page opens its rating only when that
     * reaches it, so the redirect to the address with the name keeps it. Any other query is left behind.
     */
    public function testTheRedirectToTheNameKeepsThatTheVisitorCameFromTabularr(): void
    {
        foreach (['/p/aaaaaaaa', '/p/aaaaaaaa/an-older-name'] as $path) {
            self::assertSame('/p/aaaaaaaa/hdr-colors?from=tabularr', $this->get($path, ['from' => 'tabularr'])->headers['Location'] ?? '', $path);
            self::assertSame('/p/aaaaaaaa/hdr-colors', $this->get($path, ['from' => 'elsewhere', 'x' => '1'])->headers['Location'] ?? '', $path);
        }
    }

    public function testTheFileIsTheAppsOwnExport(): void
    {
        $answer = $this->get('/p/aaaaaaaa/style-preset-hdr-colors.json');

        self::assertSame(200, $answer->status);
        self::assertSame(['name' => '<HDR>', 'source' => ['id' => 'aaaaaaaa', 'author' => 'Tabularr', 'license' => 'AGPL-3.0-or-later', 'number' => 1, 'changed' => false]], json_decode($answer->body, true));
        self::assertSame('attachment; filename="style-preset-hdr-colors.json"', $answer->headers['Content-Disposition']);
    }

    public function testADrawingHasItsThemeAndRunsNothing(): void
    {
        self::assertSame('<html data-theme="dark">drawing</html>', $this->get('/preview/aaaaaaaa/table')->body);
        self::assertSame('<html data-theme="light">drawing</html>', $this->get('/preview/aaaaaaaa/table', ['theme' => 'light'])->body);
        self::assertSame('<html data-theme="dark">drawing</html>', $this->get('/preview/aaaaaaaa/table', ['theme' => '"><script>'])->body);

        $policy = $this->get('/preview/aaaaaaaa/table')->headers['Content-Security-Policy'];
        self::assertStringStartsWith("default-src 'none'", $policy);
        self::assertStringNotContainsString('script-src', $policy);
        self::assertStringEndsWith('; sandbox', $policy);
        self::assertStringContainsString("frame-ancestors 'self'", $policy);
        self::assertStringContainsString("frame-ancestors 'none'", $this->get('/')->headers['Content-Security-Policy']);
    }

    /**
     * A drawing's address carries the fingerprint of what it draws, so a browser keeps it for a year and asks
     * again only when the build draws it anew. An address with another fingerprint or none is asked again
     * each time, and a browser that holds the drawing it answers is told so without the drawing.
     */
    public function testADrawingWithItsFingerprintIsKeptForAYear(): void
    {
        $kept = $this->get('/preview/aaaaaaaa/0123abcdef/table', ['theme' => 'light']);
        self::assertSame(200, $kept->status);
        self::assertSame('<html data-theme="light">drawing</html>', $kept->body);
        self::assertSame('public, max-age=31536000, immutable', $kept->headers['Cache-Control'] ?? '');
        self::assertStringStartsWith("default-src 'none'", $kept->headers['Content-Security-Policy']);
        $tag = $kept->headers['ETag'] ?? '';
        self::assertMatchesRegularExpression('~^"[0-9a-f]{16}"$~D', $tag);
        self::assertNotSame($tag, $this->get('/preview/aaaaaaaa/0123abcdef/table')->headers['ETag'] ?? '', 'Each theme is a drawing of its own.');

        foreach (['/preview/aaaaaaaa/table', '/preview/aaaaaaaa/fedcba9876/table'] as $path) {
            $asked = $this->get($path, ['theme' => 'light']);
            self::assertSame([200, 'no-cache', $tag], [$asked->status, $asked->headers['Cache-Control'] ?? '', $asked->headers['ETag'] ?? ''], $path);
        }

        $same = $this->app->handle(new WebRequest(new Request('GET', '/preview/aaaaaaaa/table', ['theme' => 'light']), headers: ['if-none-match' => $tag]));
        self::assertSame([304, ''], [$same->status, $same->body]);
        self::assertSame($tag, $same->headers['ETag'] ?? '');
        $other = $this->app->handle(new WebRequest(new Request('GET', '/preview/aaaaaaaa/table', ['theme' => 'dark']), headers: ['if-none-match' => $tag]));
        self::assertSame(200, $other->status);
        foreach (['/preview/aaaaaaaa/0123abcde/table', '/preview/aaaaaaaa/0123ABCDEF/table', '/preview/ffffffff/0123abcdef/table'] as $path) {
            self::assertSame(404, $this->get($path)->status, $path);
        }
    }

    public function testEveryFrameIsSandboxedAndNoPageHasInlineScriptOrStyle(): void
    {
        foreach (['/', '/p/aaaaaaaa/hdr-colors', '/p/bbbbbbbb/4k', '/nothing'] as $path) {
            $body = $this->get($path)->body;
            preg_match_all('~<iframe\b[^>]*>~', $body, $frames);
            foreach ($frames[0] as $frame) {
                self::assertStringContainsString('sandbox=""', $frame);
            }
            self::assertSame(0, preg_match('~<script(?![^>]*\bsrc=)|\sstyle=|<style|<form[^>]*method="post"~i', $body), $path);
        }
    }

    public function testOnlyReadingIsAnswered(): void
    {
        self::assertSame(405, $this->app->handle(WebRequest::get('/', method: 'POST'))->status);
        self::assertSame('', $this->app->handle(WebRequest::get('/', method: 'HEAD'))->body);
        self::assertSame(['q', 'kind', 'category', 'from', 'rating', 'updated', 'works', 'sort', 'page', 'theme'], Query::KEYS);
        foreach (['/sign-in', '/account', '/account/export.json', '/github/webhook', '/submit', '/yours', '/rules', '/draft/table', '/review', '/review/people', '/report/aaaaaaaa', '/rate/aaaaaaaa', '/copied/aaaaaaaa'] as $path) {
            self::assertSame(404, $this->get($path)->status, "{$path} is there without the operator's config.");
        }
    }

    /**
     * @param array<string, string> $query
     */
    private function get(string $path, array $query = []): Response
    {
        return $this->app->handle(WebRequest::get($path, $query));
    }

    /**
     * @return list<PresetArray>
     */
    private function presets(): array
    {
        $presets = [
            ['id' => 'bbbbbbbb', 'slug' => '4k', 'kind' => 'filter', 'name' => '4K', 'category' => 'Video', 'description' => 'Finds 4K.', 'file' => 'filter-preset-4k.json', 'json' => '{}', 'made_with' => 'Tabularr 0.1.0-beta', 'search' => "4k\nfinds 4k.", 'matches' => 3, 'marks' => 0, 'rules' => [['field' => 'Video · Width', 'operator' => '≥', 'values' => '3840', 'join' => 'OR'], ['field' => 'Video · Height', 'operator' => 'is empty', 'values' => '', 'join' => '']], 'columns' => [], 'empty' => ['Height']],
            ['id' => 'aaaaaaaa', 'slug' => 'hdr-colors', 'kind' => 'style', 'name' => 'HDR Colors', 'category' => 'Video', 'description' => 'Colors HDR.', 'file' => 'style-preset-hdr-colors.json', 'json' => '{"name": "<HDR>"}', 'made_with' => 'Tabularr 0.1.0-beta', 'search' => "hdr colors\ncolors hdr.\ndolby vision", 'matches' => null, 'marks' => 120, 'rules' => [], 'columns' => [], 'empty' => [], 'print' => '0123abcdef'],
        ];
        for ($i = 0; $i < 28; $i++) {
            $presets[] = ['id' => sprintf('%08x', $i), 'slug' => "filter-{$i}", 'kind' => 'filter', 'name' => "Filter {$i}", 'category' => 'Audio', 'description' => 'Finds files.', 'file' => "filter-preset-filter-{$i}.json", 'json' => '{}', 'made_with' => 'Tabularr 0.1.0-beta', 'search' => "filter {$i}", 'matches' => 1, 'marks' => 0, 'rules' => [], 'columns' => [], 'empty' => []];
        }

        return $presets;
    }
}
