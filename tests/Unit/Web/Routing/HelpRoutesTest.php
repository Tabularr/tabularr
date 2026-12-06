<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Routing;

use App\Config\Config;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Web\Controllers\HelpController;
use App\Web\Help\HelpPages;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Routing\HelpRoutes;
use App\Web\Routing\Router;
use App\Web\Security\CsrfService;
use App\Web\Security\PublicRouteRegistry;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;

require_once __DIR__ . '/../../../../tools/build-help-core.php';

/**
 * Every help address dispatched through the router, so the route that answers is the one that
 * was meant to.
 *
 * A shot's address also fits the page pattern, and the router answers with the first route
 * that matches, so only a dispatch shows which one serves it.
 */
final class HelpRoutesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SITE = __DIR__ . '/../../../../site';

    private const string VIEWS = __DIR__ . '/../../../../src/Web/Views';

    private const string SHOT = "\xFF\xD8\xFF\xE0 a shot \xFF\xD9";

    private Router $router;

    protected function setUp(): void
    {
        $out = $this->createTemporaryDirectory('help-routes');
        self::assertSame([], \HelpBuild::build(self::SITE, $out)['problems']);
        // The build copies the shots the site's help pages show, so the folder may exist.
        if (!is_dir($out . '/shots/dark')) {
            mkdir($out . '/shots/dark', 0o777, true);
        }
        file_put_contents($out . '/shots/dark/add-path-dialog.jpg', self::SHOT);

        $this->router = new Router();
        HelpRoutes::register($this->router, new HelpController(
            new HelpPages($out),
            new CheckedViewRenderer(self::VIEWS),
            self::createStub(CsrfService::class),
            new MercureSettings('https://hub.test/.well-known/mercure', null, null, false),
            self::createStub(ResultHandler::class),
            self::createStub(Config::class),
        ));
    }

    public function testAShotIsServedAsItsFile(): void
    {
        $response = $this->dispatch('/help/shots/dark/add-path-dialog.jpg');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('image/jpeg', $response->getHeaders()['Content-Type'] ?? null);
        // The stream flushes each chunk out of the innermost buffer, so an outer one holds it.
        ob_start();
        ob_start();
        $response->send();
        ob_end_flush();
        self::assertSame(self::SHOT, ob_get_clean());
    }

    public function testAShotTheBuildNeverWroteIsAnEmpty404(): void
    {
        $response = $this->dispatch('/help/shots/light/add-path-dialog.jpg');

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('', $response->getBody(), 'A missing shot answers the shot route, not a help page.');
    }

    public function testAPageOpensInTheLayoutAndInThePanel(): void
    {
        $page = $this->dispatch('/help/guides/your-library/add-a-library');
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('<html', $page->getBody());
        self::assertStringContainsString('id="add-its-folders"', $page->getBody());

        $panel = $this->dispatch('/ui/help/guides/your-library/add-a-library');
        self::assertSame(200, $panel->getStatusCode());
        self::assertStringNotContainsString('<html', $panel->getBody());
        self::assertStringContainsString('id="help-panel-title"', $panel->getBody());

        self::assertSame(404, $this->dispatch('/help/guides/your-library/gone')->getStatusCode());
    }

    public function testAGroupsAddressListsItsPagesInTheLayoutAndInThePanel(): void
    {
        $group = $this->dispatch('/help/manual/subtitle-tasks');
        self::assertSame(200, $group->getStatusCode());
        self::assertStringContainsString('<html', $group->getBody());
        self::assertStringContainsString('class="help-pages"', $group->getBody());

        $panel = $this->dispatch('/ui/help/guides/getting-started');
        self::assertSame(200, $panel->getStatusCode());
        self::assertStringNotContainsString('<html', $panel->getBody());
        self::assertStringContainsString('href="/help/guides/getting-started/your-first-hour"', $panel->getBody());

        self::assertSame(404, $this->dispatch('/help/guides/nothing')->getStatusCode());
    }

    public function testATopicAndTheIndexOpenInThePanel(): void
    {
        $topic = $this->dispatch('/ui/help/topic/dialog:library-path');
        self::assertSame(200, $topic->getStatusCode());
        self::assertStringContainsString('data-help-anchor="add-its-folders"', $topic->getBody());
        self::assertSame(404, $this->dispatch('/ui/help/topic/dialog:no-such-dialog')->getStatusCode());

        $index = $this->dispatch('/ui/help');
        self::assertSame(200, $index->getStatusCode());
        self::assertStringContainsString('href="/help/guides/your-library/add-a-library"', $index->getBody());
    }

    public function testTheBareAddressIsTheHelpPageWithTheHelpsOwnMenu(): void
    {
        $home = $this->dispatch('/help');
        self::assertSame(200, $home->getStatusCode());
        self::assertStringContainsString('data-help-menu', $home->getBody());
        self::assertStringContainsString('id="help-online"', $home->getBody());
        self::assertStringNotContainsString('id="help-tips"', $home->getBody(), 'Show Hidden Tips Again is on Settings → General.');
        self::assertStringNotContainsString('data-settings-nav-group', $home->getBody(), 'The help has a menu of its own.');
        self::assertSame(1, substr_count($home->getBody(), 'aria-label="Search the help pages"'), 'The Help page holds one search box.');
    }

    /** The answer replaces everything under the box, and the address takes the words. */
    public function testASearchReadsThePagesTextAndPutsItsWordsInTheAddress(): void
    {
        $found = $this->dispatch('/help/pages', ['q' => 'nano']);
        self::assertStringContainsString('href="/help/guides/getting-started/install-with-docker"', $found->getBody());
        self::assertStringContainsString('<strong>nano</strong>', $found->getBody());
        self::assertStringNotContainsString('help-online', $found->getBody());
        self::assertSame('/help?q=nano', $found->getHeaders()['HX-Replace-Url'] ?? null);

        $all = $this->dispatch('/help/pages', ['q' => ' ']);
        self::assertStringContainsString('id="start-here"', $all->getBody());
        self::assertSame('/help', $all->getHeaders()['HX-Replace-Url'] ?? null);

        self::assertStringContainsString('value="nano"', $this->dispatch('/help', ['q' => 'nano'])->getBody());
        self::assertStringContainsString('No help page matches this search.', $this->dispatch('/help/pages', ['q' => 'zzzznothing'])->getBody());
    }

    /** A page says where it is and leads to the pages around it, and the menu marks it. */
    public function testAPageLeadsToItsGroupAndToThePagesAroundIt(): void
    {
        $html = $this->dispatch('/help/guides/getting-started/debian-and-ubuntu')->getBody();

        self::assertMatchesRegularExpression('~<nav class="help-crumbs" aria-label="Breadcrumb">\s+<a href="/help">Help</a>\s+<span><bdi>Guides</bdi></span>\s+'
            . '<a href="/help/guides/getting-started"><bdi>Getting started</bdi></a>\s+<a href="/help/guides/getting-started/install-on-linux"><bdi>Install on Linux</bdi></a>\s+</nav>~', $html);
        self::assertMatchesRegularExpression('~<div class="help-finder">\s+<a class="btn btn--sm" href="/help">.*All Help Pages</a>\s+<form class="help-finder-form" role="search" action="/help">~', $html);
        self::assertMatchesRegularExpression('~<p class="help-page-meta"><span class="parts"><span>\d+ minutes? to read</span></span></p>~', $html);
        self::assertStringContainsString('<a class="help-pager-link" href="/help/guides/getting-started/install-on-linux"><small>Previous</small>', $html);
        self::assertStringContainsString('<a class="help-pager-link help-pager-link--next" href="/help/guides/getting-started/fedora-rocky-and-rhel"><small>Next</small>', $html);
        self::assertSame(1, substr_count($html, 'aria-current="page" href="/help/guides/getting-started/debian-and-ubuntu"'));
        self::assertStringContainsString('href="/help/guides/getting-started/opensuse"', $html, 'A page under another shows with its siblings.');
        self::assertStringNotContainsString('href="/help/guides/getting-started/windows-installer"', $html, 'A page under another one stays out of the menu.');
        self::assertStringContainsString('<a class="topbar-skip" href="#help-text">', $html);
    }

    public function testAnAddressNoPageHasLeadsToTheHelpPage(): void
    {
        $missing = $this->dispatch('/help/guides/your-library/gone');

        self::assertSame(404, $missing->getStatusCode());
        self::assertStringContainsString('No help page has this address.', $missing->getBody());
        self::assertStringContainsString('<a class="reference-link" href="/help">All Help Pages</a>', $missing->getBody());
        self::assertStringContainsString('data-help-menu', $missing->getBody());
    }

    public function testTheSettingsAddressIsGone(): void
    {
        self::assertNull($this->router->dispatch(new Request('GET', '/settings/help')));
    }

    public function testNoHelpAddressIsPublic(): void
    {
        $routes = $this->router->registeredRoutes();

        self::assertCount(9, $routes);
        foreach ($routes as $route) {
            self::assertFalse((new PublicRouteRegistry())->isPublic($route['path']), $route['path']);
        }
    }

    /**
     * @param array<string, string> $query
     */
    private function dispatch(string $path, array $query = []): Response
    {
        $response = $this->router->dispatch(new Request('GET', $path, $query));
        self::assertNotNull($response, 'No route answers ' . $path);

        return $response;
    }
}
