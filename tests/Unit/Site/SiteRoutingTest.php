<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Site\Data\SiteData;
use Site\Http\Request;
use Site\Http\Response;
use Site\Http\StaticFiles;
use Site\Menu\Menu;
use Site\SiteApp;
use Site\View\ErrorView;
use Site\View\ProductView;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds the front controller to the URLs, the methods and the headers of the site.
 */
final class SiteRoutingTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SITE = __DIR__ . '/../../../site';

    private static ?SiteApp $app = null;

    public static function tearDownAfterClass(): void
    {
        self::$app = null;
    }

    public function testAPageRendersInTheDocsLayout(): void
    {
        $response = $this->get('/guides/getting-started/your-first-hour');

        self::assertSame(200, $response->status);
        self::assertSame('text/html; charset=utf-8', $response->headers['Content-Type']);
        self::assertStringContainsString('<title>Your first hour - Tabularr</title>', $response->body);
        self::assertStringContainsString('<a href="/guides/getting-started/your-first-hour" aria-current="page">Your first hour</a>', $response->body);
        self::assertStringContainsString('<ol class="steps">', $response->body);
    }

    /**
     * A path the page's header names is held on one line as the page's text holds it: in the
     * lede under the title, in the line of places in Tabularr, and in a list of pages, where each
     * page shows its description and the places it covers.
     */
    public function testAPathInAPagesHeaderIsHeldOnOneLineWhereverThePageShowsIt(): void
    {
        $lede  = $this->get('/manual/system-tasks/measure-folder-sizes')->body;
        $where = $this->get('/guides/connections/names-and-episode-numbers-in-each-app')->body;
        $list  = $this->get('/manual/system-tasks')->body;
        $facts = $this->get('/guides/connections')->body;

        self::assertMatchesRegularExpression("~<p class=\"lede\">[^<]*for Settings\u{00A0}→\u{00A0}Status and~u", $lede);
        self::assertMatchesRegularExpression("~<div class=\"meta\"><span>Setup → Connections, Settings\u{00A0}→\u{00A0}Connections, ~u", $where);
        self::assertMatchesRegularExpression("~docs-list-desc\">[^<]*for Settings\u{00A0}→\u{00A0}Status and~u", $list);
        self::assertMatchesRegularExpression("~<dt>In Tabularr</dt><dd>[^<]*Settings\u{00A0}→\u{00A0}Triggers~u", $facts);
    }

    public function testASectionOpensItsFirstPage(): void
    {
        $response = $this->get('/guides');

        self::assertSame(302, $response->status);
        self::assertSame('/guides/getting-started/your-first-hour', $response->headers['Location']);
    }

    /**
     * A page that moved keeps its old address, which sends an old bookmark or a link from another
     * site to the page's new address for good.
     */
    #[DataProvider('movedPages')]
    public function testAMovedPagesOldAddressSendsAPersonToItsNewPage(string $old, string $new): void
    {
        $response = $this->get($old);

        self::assertSame(301, $response->status);
        self::assertSame($new, $response->headers['Location']);
        self::assertSame(200, $this->get($new)->status);
        self::assertSame(301, $this->app()->handle(new Request('HEAD', $old))->status);
    }

    /** @return iterable<string, array{string, string}> */
    public static function movedPages(): iterable
    {
        yield 'Shorten Long Filenames, now Shorten Long Paths for Windows' => ['/manual/rename-tasks/shorten-long-filenames', '/manual/rename-tasks/shorten-long-paths-for-windows'];
        yield 'Rename to Episode Order, now Rename Files to Episode Order' => ['/manual/rename-tasks/rename-to-episode-order', '/manual/rename-tasks/rename-files-to-episode-order'];
    }

    /**
     * The release tree serves the menu `build-release.php` prepared rather than the content, so the
     * moved addresses travel in that data, and the uploaded site answers them as the sources do.
     */
    public function testAReleaseTreeAnswersAMovedAddressFromItsPreparedData(): void
    {
        $tree = $this->createTemporaryDirectory('site-release-moved');
        mkdir($tree . '/data');
        file_put_contents($tree . '/' . SiteData::DATA_FILE, "<?php\n\nreturn " . var_export(SiteData::build(self::SITE), true) . ";\n");
        $app = new SiteApp(self::SITE, SiteData::load($tree));

        $response = $app->handle(new Request('GET', '/manual/rename-tasks/shorten-long-filenames'));

        self::assertSame(301, $response->status);
        self::assertSame('/manual/rename-tasks/shorten-long-paths-for-windows', $response->headers['Location']);
        self::assertSame(404, $app->handle(new Request('GET', '/manual/rename-tasks/no-such-page'))->status);
    }

    public function testACategorysAddressListsItsTasksWithTheirIconsAndLabels(): void
    {
        $response = $this->get('/manual/subtitle-tasks');

        self::assertSame(200, $response->status);
        self::assertStringContainsString('<title>Subtitles - Tabularr</title>', $response->body);
        self::assertStringContainsString('<a class="docs-nav-category" href="/manual/subtitle-tasks" aria-current="page"><i class="fa-solid fa-closed-captioning docs-nav-icon" aria-hidden="true"></i>Subtitles</a>', $response->body);
        self::assertStringContainsString('<div class="docs-list">', $response->body);
        self::assertStringContainsString('<a class="docs-list-title" href="/manual/subtitle-tasks/rename-subtitle-files"><i class="fa-solid fa-file-pen docs-list-icon" aria-hidden="true"></i>Rename Subtitle Files</a>', $response->body);
        self::assertStringContainsString('<span class="docs-list-label" title="Changes file or folder names and leaves their contents as they are.">Renames</span>', $response->body);
        self::assertStringContainsString('<h2 class="docs-list-head">Not listed in Run Task</h2>', $response->body);
        self::assertStringNotContainsString('<dt>Starts from</dt>', $response->body);
    }

    public function testTheMenuListsTheTaskCategoriesWithoutTheirTasksAndMarksATasksCategory(): void
    {
        $elsewhere = $this->get('/manual/media-table/' . self::firstPage('manual', 'media-table'))->body;
        self::assertStringContainsString('<div class="docs-nav-head"><span class="docs-nav-heading"><i class="fa-solid fa-layer-group docs-nav-icon" aria-hidden="true"></i>Task categories</span></div>' . "\n"
            . '                <a class="docs-nav-category" href="/manual/audio-tasks"><i class="fa-solid fa-volume-high docs-nav-icon" aria-hidden="true"></i>Audio</a>', $elsewhere);
        self::assertStringContainsString('<a class="docs-nav-category" href="/manual/system-tasks">', $elsewhere);
        self::assertStringNotContainsString('<a href="/manual/subtitle-tasks/rename-subtitle-files"', $elsewhere);

        $task = $this->get('/manual/subtitle-tasks/rename-subtitle-files')->body;
        self::assertStringContainsString('<a class="docs-nav-category" href="/manual/subtitle-tasks" aria-current="true">', $task);
        self::assertStringContainsString('<a href="/manual/subtitle-tasks">Subtitles</a>', $task, 'The crumbs name the category.');
    }

    public function testALongGroupFoldsUnlessItHoldsTheCurrentPage(): void
    {
        $elsewhere = $this->get('/manual/media-table/' . self::firstPage('manual', 'media-table'))->body;
        self::assertStringContainsString('<details class="docs-nav-group">' . "\n" . '                <summary class="docs-nav-head"><a href="/manual/settings">', $elsewhere);
        self::assertStringContainsString('<div class="docs-nav-group">' . "\n" . '                <div class="docs-nav-head"><a href="/manual/tasks"><i class="fa-solid fa-list-check docs-nav-icon" aria-hidden="true"></i>', $elsewhere, 'A short group never folds.');
        self::assertStringContainsString('<details class="docs-nav-group" open>' . "\n" . '                <summary class="docs-nav-head"><a href="/manual/settings"', $this->get('/manual/settings')->body);
    }

    public function testATrailingSlashRedirectsToThePathWithout(): void
    {
        $response = $this->get('/guides/getting-started/your-first-hour/');

        self::assertSame(301, $response->status);
        self::assertSame('/guides/getting-started/your-first-hour', $response->headers['Location']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foldersOfTheWebRoot(): iterable
    {
        yield 'the assets folder' => ['/assets/'];
        yield 'the shots folder' => ['/shots/'];
        yield 'with two slashes at the end' => ['/assets//'];
    }

    /**
     * Apache answers a folder of the web root, such as `/assets`, with a redirect to `/assets/`, which
     * reaches the site, so the site must not send it back to `/assets` or the two redirect forever.
     */
    #[DataProvider('foldersOfTheWebRoot')]
    public function testAFolderOfTheWebRootWithItsSlashIsNotFoundRatherThanRedirected(string $path): void
    {
        $response = $this->get($path);

        self::assertSame(404, $response->status);
        self::assertArrayNotHasKey('Location', $response->headers);
        self::assertStringContainsString('<h1>Page not found</h1>', $response->body);
    }

    /**
     * A release tree for a host names its web root as the host does, such as `public_html`, so the site looks for a
     * folder, and for a screenshot, in the folder its front controller is in and not in one named `public`.
     */
    public function testAWebRootOfAnotherNameIsWhereAFolderAndAScreenshotAreLookedFor(): void
    {
        $webRoot = $this->createTemporaryDirectory('site-web-root') . '/public_html';
        self::assertTrue(mkdir($webRoot . '/assets', 0777, true) && mkdir($webRoot . '/shots/dark', 0777, true));
        self::assertTrue(copy(self::SITE . '/public/shots/dark/hero.jpg', $webRoot . '/shots/dark/hero.jpg'));
        $app = new SiteApp(self::SITE, SiteData::load(self::SITE), webRoot: $webRoot);

        $folder = $app->handle(new Request('GET', '/assets/'));
        self::assertSame(404, $folder->status);
        self::assertArrayNotHasKey('Location', $folder->headers);

        // A folder that only the repository's own `public` holds is no folder of this web root.
        $elsewhere = $app->handle(new Request('GET', '/assets/brand/'));
        self::assertSame(301, $elsewhere->status);

        $home = $app->handle(new Request('GET', '/'))->body;
        self::assertMatchesRegularExpression('~<img data-shot src="/shots/dark/hero\.jpg"[^>]* width="\d+" height="\d+"~', $home);
        self::assertStringContainsString('shot-missing', $home, 'Every other screenshot is missing from this web root.');
    }

    /** The front controller hands the site the folder it is in, whatever a release named it. */
    public function testTheFrontControllerHandsTheSiteItsOwnFolder(): void
    {
        self::assertMatchesRegularExpression('~new SiteApp\(\$siteRoot, [^;]*, webRoot: __DIR__\)~', (string) file_get_contents(self::SITE . '/public/index.php'));
    }

    /**
     * Only a folder inside the web root is one Apache adds a slash to, so a folder beside it, and a path that climbs
     * out of it, keep the redirect every other path gets, and the answer tells nothing of the folders beside it.
     */
    public function testAFolderBesideTheWebRootRedirectsLikeAnyOtherPath(): void
    {
        foreach (['/src/' => '/src', '/templates/' => '/templates', '/assets/../src/' => '/assets/../src'] as $path => $without) {
            $response = $this->get($path);
            self::assertSame(301, $response->status, $path);
            self::assertSame($without, $response->headers['Location'] ?? null, $path);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pathsNamingAnotherHost(): iterable
    {
        yield 'two slashes' => ['//evil.example/'];
        yield 'a backslash' => ['/\\evil.example/'];
        yield 'two slashes inside' => ['/guides//evil.example/'];
    }

    #[DataProvider('pathsNamingAnotherHost')]
    public function testAPathHoldingTwoSlashesOrABackslashRedirectsNowhere(string $path): void
    {
        $response = $this->get($path);

        self::assertSame(404, $response->status);
        self::assertArrayNotHasKey('Location', $response->headers);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownPaths(): iterable
    {
        yield 'no such section' => ['/blog'];
        yield 'no such page' => ['/guides/getting-started/nothing'];
        yield 'a group that does not exist' => ['/guides/nothing'];
        yield 'a content file by name' => ['/guides/getting-started/your-first-hour.md'];
        yield 'a climb out of the content' => ['/guides/../../composer.json'];
        yield 'too deep' => ['/guides/getting-started/your-first-hour/more'];
    }

    private static function firstPage(string $section, string $group): string
    {
        $menu = SiteData::load(self::SITE)->menu();

        return $menu->findGroup($section, $group)?->pages[0]->slug ?? '';
    }

    #[DataProvider('unknownPaths')]
    public function testAnUnknownPathIsTheSitesOwn404(string $path): void
    {
        $response = $this->get($path);

        self::assertSame(404, $response->status);
        self::assertStringContainsString('<h1>Page not found</h1>', $response->body);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedMethods(): iterable
    {
        foreach (['POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS'] as $method) {
            yield $method => [$method];
        }
    }

    #[DataProvider('refusedMethods')]
    public function testEveryMethodButGetAndHeadIsRefused(string $method): void
    {
        $response = $this->app()->handle(new Request($method, '/'));

        self::assertSame(405, $response->status);
        self::assertSame('GET, HEAD', $response->headers['Allow']);
    }

    public function testHeadAnswersLikeGetWithNoBody(): void
    {
        $response = $this->app()->handle(new Request('HEAD', '/guides/getting-started/your-first-hour'));

        self::assertSame(200, $response->status);
        self::assertSame('', $response->body);
        self::assertSame('text/html; charset=utf-8', $response->headers['Content-Type']);
    }

    public function testEveryAnswerCarriesTheSecurityHeaders(): void
    {
        foreach ([$this->get('/'), $this->get('/nothing'), $this->get('/guides'), $this->app()->handle(new Request('POST', '/'))] as $response) {
            foreach (Response::SECURITY_HEADERS as $name => $value) {
                self::assertSame($value, $response->headers[$name] ?? null, $name);
            }
        }
        self::assertSame(
            "default-src 'self'; img-src 'self' data:; frame-ancestors 'none'; base-uri 'none'; form-action 'self'",
            Response::CONTENT_SECURITY_POLICY,
        );
    }

    /**
     * A browser that was here once over HTTPS asks over HTTPS alone for a year, as on the preset website, and Apache
     * sends the same header with the files it serves itself.
     */
    public function testEveryAnswerAndEveryStaticFileAsksForHttpsAloneForAYear(): void
    {
        foreach ([$this->get('/'), $this->get('/nothing'), $this->get('/guides/'), $this->get('/assets/'), $this->app()->handle(new Request('POST', '/'))] as $response) {
            self::assertSame('max-age=31536000', $response->headers['Strict-Transport-Security'] ?? null);
        }
        self::assertStringContainsString('Header always set Strict-Transport-Security "max-age=31536000"', (string) file_get_contents(self::SITE . '/public/.htaccess'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function fixedPages(): iterable
    {
        yield 'home' => ['/', '<title>Tabularr - Media Library Manager</title>'];
        yield 'download' => ['/download', '<title>Download - Tabularr</title>'];
        yield 'about' => ['/about', '<title>About - Tabularr</title>'];
        yield 'brand' => ['/brand', '<title>Brand - Tabularr</title>'];
        yield 'a guide page' => ['/guides/getting-started/your-first-hour', '<title>Your first hour - Tabularr</title>'];
    }

    /** The parts of the home page's badge and of the footer's line are separated by a dash, never a middle dot. */
    public function testTheHomeBadgeAndTheFooterSeparateTheirPartsWithADash(): void
    {
        $body = $this->get('/')->body;

        self::assertMatchesRegularExpression('~<span class="eyebrow"><span aria-hidden="true">&#9679;</span> Tabularr [^<]+ - Media Library Manager</span>~', $body);
        self::assertMatchesRegularExpression('~<p class="made-by">Created by [^<&]+ - &copy; 2023&ndash;2026 <span>~', $body);
    }

    #[DataProvider('fixedPages')]
    public function testAFixedPageCarriesItsTitleAndTheThemeScript(string $path, string $title): void
    {
        $response = $this->get($path);

        self::assertSame(200, $response->status);
        self::assertStringContainsString($title, $response->body);
        self::assertStringContainsString('<script src="/assets/theme.js"></script>', $response->body);
    }

    /** The policy forbids inline script, style and handlers, so no page the site renders carries one. */
    public function testNoPageCarriesAnInlineScriptStyleOrHandler(): void
    {
        $data  = SiteData::load(self::SITE);
        $paths = ['/', '/download', '/about', '/brand', '/search', '/changelog', '/not-a-page'];
        foreach ($data->changelog()->versions as $version) {
            $paths[] = '/changelog/' . $version->slug;
        }
        foreach ($data->menu()->allPages() as $page) {
            $paths[] = $page->url();
        }

        $offenders = [];
        foreach ($paths as $path) {
            if (preg_match('~<script(?![^>]*\bsrc=)[^>]*>|<style\b|\sstyle=|\son[a-z]+=~i', $this->get($path)->body, $m) === 1) {
                $offenders[] = $path . ' carries ' . $m[0];
            }
        }
        $results = $this->app()->handle(new Request('GET', '/search', ['q' => 'subtitles']))->body;
        if (preg_match('~<script(?![^>]*\bsrc=)[^>]*>|<style\b|\sstyle=|\son[a-z]+=~i', $results, $m) === 1) {
            $offenders[] = '/search?q=subtitles carries ' . $m[0];
        }

        self::assertGreaterThan(60, count($paths), 'Too few pages were read to have covered the site.');
        self::assertSame([], $offenders, implode("\n", $offenders));
    }

    public function testTheMenusLinkOnlyTheSectionsThatHoldAPage(): void
    {
        $open = SiteData::load(self::SITE)->menu()->openSections();
        self::assertContains('guides', $open);

        foreach (['/', '/guides/getting-started/your-first-hour', '/nope'] as $path) {
            $body = $this->get($path)->body;
            foreach (array_keys(Menu::SECTIONS) as $section) {
                self::assertSame(
                    in_array($section, $open, true),
                    str_contains($body, 'href="/' . $section . '"'),
                    $path . ' links to /' . $section . ' only while that section holds a page.',
                );
            }
        }
    }

    public function testTheErrorPagesNameOnlyTheSectionsTheyOffer(): void
    {
        self::assertSame('The page you followed is not on this site. The guides and the manual start here.', (new ErrorView(['guides', 'manual', 'api']))->notFoundText());
        self::assertSame('The page you followed is not on this site. The guides start here.', (new ErrorView(['guides', 'api']))->notFoundText());
        self::assertSame('This page cannot be shown right now. The manual is still here.', (new ErrorView(['manual']))->unavailableText());
        self::assertSame('This page cannot be shown right now.', (new ErrorView([]))->unavailableText());
    }

    public function testTheHomePageShowsItsSectionsInTheOwnersOrder(): void
    {
        $body  = $this->get('/')->body;
        $marks = ['class="hero"', 'class="logos"', 'Shape the table', 'The same table in four ways', 'What is inside every file',
            'Your whole library', 'Tasks you check', 'class="readonly group"', 'Every source, on the same row', 'class="desk"',
            'Built to last', 'class="story"', 'class="faq"', 'class="download"'];

        $last = -1;
        foreach ($marks as $mark) {
            $at = strpos($body, $mark);
            self::assertNotFalse($at, $mark);
            self::assertGreaterThan($last, $at, $mark . ' is out of order');
            $last = $at;
        }
        self::assertStringContainsString('<a href="/" aria-current="page">Features</a>', $body);
    }

    public function testEveryLogoTheHomePageShowsIsServedInBothThemes(): void
    {
        $repo   = self::SITE . '/..';
        $static = new StaticFiles(self::SITE . '/public', $repo . '/web/assets/fonts/ibm-plex', $repo . '/web/assets/img/logos');
        $body   = $this->get('/')->body;

        foreach (ProductView::LOGOS as $logo => $name) {
            self::assertStringContainsString(ProductView::logoHtml($logo, $name), $body);
            foreach (ProductView::logoFiles($logo) as $file) {
                self::assertNotNull($static->respond('/assets/logos/' . $file), $file);
            }
        }
        self::assertStringContainsString('<img data-logo src="/assets/logos/sonarr-on-dark.svg" alt="Sonarr">', $body);
        self::assertStringContainsString('<img data-logo src="/assets/logos/tmdb-on-dark.svg" alt="TMDB">', $body, 'TMDB has a file for each theme, as every other logo has.');
    }

    public function testTheAboutPageCarriesTheMetadataProvidersAttribution(): void
    {
        $body = $this->get('/about')->body;

        self::assertStringContainsString('This application uses TMDB and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB.', $body);
        self::assertStringContainsString('<a href="https://www.themoviedb.org" rel="noopener"><img data-logo src="/assets/logos/tmdb-on-dark.svg" alt="TMDB"></a>', $body);
        self::assertStringContainsString('<a href="https://thetvdb.com" rel="noopener">TheTVDB</a>', $body);
    }

    /** @return array<string, array{string}> */
    public static function pagesOfEveryKind(): array
    {
        return [
            'home'      => ['/'],
            'guide'     => ['/guides/getting-started/your-first-hour'],
            'download'  => ['/download'],
            'not found' => ['/no-such-page'],
        ];
    }

    #[DataProvider('pagesOfEveryKind')]
    public function testEveryPagesFooterSaysTheLogosBelongToTheirOwners(string $path): void
    {
        $body = $this->get($path)->body;

        self::assertStringContainsString(
            '<p class="trademarks">The names and logos of Sonarr, Radarr, Lidarr, Bazarr, Plex, Jellyfin, Emby, TMDB, and TheTVDB belong to their owners.'
            . ' Tabularr is not affiliated with or endorsed by them.</p>',
            $body,
        );
        foreach (ProductView::LOGOS as $name) {
            self::assertStringContainsString($name, explode('<footer>', $body, 2)[1] ?? '', $name . ' is missing from the footer.');
        }
    }

    public function testAShotNotTakenYetShowsItsAltTextInAFrame(): void
    {
        $body = $this->get('/')->body;

        if (is_file(self::SITE . '/public/shots/dark/hero.jpg')) {
            self::assertStringContainsString('<img data-shot src="/shots/dark/hero.jpg"', $body);
        } else {
            self::assertStringContainsString('<div class="frame shot-missing"><span>The Media Table showing', $body);
        }
    }

    public function testTheDevelopmentServerServesFontsLogosAndPublicFiles(): void
    {
        $repo   = self::SITE . '/..';
        $static = new StaticFiles(self::SITE . '/public', $repo . '/web/assets/fonts/ibm-plex', $repo . '/web/assets/img/logos');

        self::assertSame('font/woff2', $static->respond('/assets/fonts/IBMPlexMono-Medium-Latin1.woff2')?->headers['Content-Type']);
        self::assertSame('image/svg+xml', $static->respond('/assets/logos/sonarr.svg')?->headers['Content-Type']);
        self::assertSame('text/css; charset=utf-8', $static->respond('/assets/site.css')?->headers['Content-Type']);
        self::assertNull($static->respond('/assets/fonts/IBMPlexMono-Bold-Latin1.woff2'), 'Only the fonts the site uses are served.');
        self::assertNull($static->respond('/index.php'));
        self::assertNull($static->respond('/.htaccess'));
        self::assertNull($static->respond('/../composer.json'));
        self::assertNull($static->respond('/guides/getting-started/your-first-hour'));
    }

    private function get(string $path): Response
    {
        return $this->app()->handle(new Request('GET', $path));
    }

    /** One app answers every request, as it reads every page once and a test asks for hundreds. */
    private function app(): SiteApp
    {
        return self::$app ??= new SiteApp(self::SITE, SiteData::load(self::SITE));
    }
}
