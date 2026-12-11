<?php

declare(strict_types=1);

namespace Site;

use Site\Brand\BrandKit;
use Site\Content\ContentScanner;
use Site\Content\Credits;
use Site\Data\SiteData;
use Site\Http\Request;
use Site\Http\Response;
use Site\Markdown\MarkdownRenderer;
use Site\Markdown\Ports\MarkdownPorts;
use Site\Menu\Menu;
use Site\Releases\DownloadNames;
use Site\Releases\Releases;
use Site\Search\SearchIndex;
use Site\Search\SearchQuery;
use Site\View\AboutView;
use Site\View\ApiOperationView;
use Site\View\BrandView;
use Site\View\ChangelogView;
use Site\View\DocsView;
use Site\View\ErrorView;
use Site\View\LayoutView;
use Site\View\ProductView;
use Site\View\SearchView;
use Site\View\Shots;
use Site\View\SiteUrls;
use Site\View\Templates;

/**
 * The front controller: routes one request to its page and renders it.
 *
 * The site answers `GET` and `HEAD` and refuses every other method. A page's URL is its
 * content file's path, so every path segment is looked up in the menu and never read from
 * disk as given.
 */
final readonly class SiteApp
{
    private const string HOME_DESCRIPTION = 'Tabularr reads the MediaInfo of every track in your files and the data from Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby, and puts it all at your fingertips. Find and manage your media from one table.';

    private const string DOWNLOAD_DESCRIPTION = 'Pick your platform. Every package runs the same Tabularr, which opens in your browser on port 7676.';

    private const string ABOUT_DESCRIPTION = 'Tabularr grew out of years of fixing one library by hand, then by script, then all at once.';

    private const string BRAND_DESCRIPTION = 'The Tabularr logo in every version, as SVG and PNG, with its colors, its sizes, and the terms for using it.';

    private const string SEARCH_DESCRIPTION = 'Guides, the manual, the API reference, and the changelog, in one box.';

    private const string FEEDBACK_DESCRIPTION = 'Send a problem, an idea, or anything else about Tabularr.';

    private Templates $templates;

    /** The folder the web server serves, which holds the front controller, the assets, and the screenshots. */
    private string $webRoot;

    /**
     * @param string|null $webRoot The folder the web server serves, which a release for a host names as the host
     *     does, such as `public_html`, so the front controller hands over the folder it is in. Null is the
     *     `public` folder of the site, which is its name in the repository.
     */
    public function __construct(
        private string $siteRoot,
        private SiteData $data,
        private SiteUrls $urls = new SiteUrls(SiteUrls::MAIN),
        ?string $webRoot = null,
    ) {
        $this->templates = new Templates($siteRoot . '/templates');
        $this->webRoot   = $webRoot ?? $siteRoot . '/public';
    }

    public function handle(Request $request): Response
    {
        if ($request->method !== 'GET' && $request->method !== 'HEAD') {
            return Response::methodNotAllowed();
        }

        $response = $request->path === '/search' ? $this->search($request) : $this->route($request->path);

        return $request->method === 'HEAD' ? $response->withoutBody() : $response;
    }

    /**
     * Whether the path names a folder inside the web root. A path with a `.` or `..` segment, or a NUL, names
     * none, so the answer tells nothing of the folders beside the web root.
     */
    private function isWebRootFolder(string $path): bool
    {
        $segments = explode('/', substr($path, 1));

        return !str_contains($path, chr(0))
            && array_intersect($segments, ['', '.', '..']) === []
            && is_dir($this->webRoot . $path);
    }

    private function route(string $path): Response
    {
        // A page's path is segments with one slash between, so a path holding `//` or a
        // backslash names no page and never becomes a redirect to `//host`.
        if (str_contains($path, '//') || str_contains($path, '\\')) {
            return $this->notFound();
        }
        if ($path !== '/' && str_ends_with($path, '/')) {
            // Apache answers a folder of the web root, such as `/assets`, with a redirect to `/assets/`, so
            // sending that back to `/assets` would make the two redirect each other forever.
            return $this->isWebRootFolder(rtrim($path, '/')) ? $this->notFound() : Response::redirect(301, rtrim($path, '/'));
        }

        if ($path === '/' || $path === '/download') {
            $view = $this->productView();
            if ($view === null) {
                return $this->unavailable();
            }

            return $path === '/'
                ? $this->page('Tabularr', 'home', 'features', 'home', $view, self::HOME_DESCRIPTION)
                : $this->page('Download', 'download', '', 'download', $view, self::DOWNLOAD_DESCRIPTION);
        }
        if ($path === '/feedback') {
            return $this->feedback();
        }
        if ($path === '/about') {
            return $this->page('About', 'about', '', 'about', new AboutView(Credits::load($this->data->contentDir())), self::ABOUT_DESCRIPTION);
        }
        if ($path === '/brand') {
            return $this->page('Brand', 'brand', '', 'brand', new BrandView(BrandKit::forSite($this->siteRoot)), self::BRAND_DESCRIPTION);
        }

        $segments = explode('/', substr($path, 1));
        $section  = $segments[0];
        if ($section === 'changelog') {
            return $this->changelog(array_slice($segments, 1));
        }

        if (!isset(Menu::SECTIONS[$section])) {
            return $this->notFound();
        }

        $menu  = $this->data->menu();
        $moved = $menu->findMoved($path);
        if ($moved !== null) {
            // A page that moved keeps its old address for an old bookmark or a link from another
            // site, and 301 lets a search engine move the page's standing to the new address.
            return Response::redirect(301, $moved->url());
        }
        if (count($segments) === 1) {
            $first = $menu->pages($section)[0] ?? null;

            return $first === null ? $this->notFound() : Response::redirect(302, $first->url());
        }

        $group = in_array(count($segments), [2, 3], true) ? $menu->findGroup($section, $segments[1]) : null;
        $page  = match (true) {
            $group === null || $group->pages === [] => null,
            count($segments) === 2                  => $group->page(),
            default                                 => $menu->find($section, $segments[1], $segments[2]),
        };
        if ($page === null || $group === null) {
            return $this->notFound();
        }

        if ($page->method !== '') {
            $operation = $this->data->api()->operation($page);

            return $operation === null
                ? $this->notFound()
                : $this->page($page->title, 'api-operation', 'api', 'api', new ApiOperationView($menu, $page, $group, $operation), $page->description);
        }

        $renderer = new MarkdownRenderer(
            new ContentScanner($this->data->contentDir()),
            $menu,
            MarkdownPorts::site($this->webRoot . '/shots', $this->data->names()),
            $section === 'api' ? $this->data->api() : null,
            null,
            $this->data->tasks(),
            $this->data->conditions(),
            DownloadNames::load($this->data->contentDir()),
        );
        $docs = new DocsView($menu, $page, $group, $renderer->render($page));

        return $this->page($page->title, 'docs', $section, $section === 'guides' ? 'guide' : $section, $docs, $page->description);
    }

    /**
     * The home and download pages' view, or null when `releases.yaml` has a problem, which
     * `SiteReleasesTest` names.
     */
    private function productView(): ?ProductView
    {
        $releases = Releases::load($this->data->contentDir());

        return is_array($releases)
            ? null
            : new ProductView(
                new Shots($this->webRoot . '/shots'),
                $releases,
                $this->data->menu(),
                Credits::load($this->data->contentDir()),
                $this->data->presetsAreLive() ? $this->urls : null,
            );
    }

    /**
     * The address every app and page links to. It leads to the form, and a browser carries the part
     * of the link behind the `#` along.
     */
    private function feedback(): Response
    {
        return $this->data->feedbackIsLive()
            ? Response::redirect(302, $this->urls->feedback())
            : $this->page('Send feedback', 'feedback', '', 'feedback', new ErrorView($this->data->menu()->openSections()), self::FEEDBACK_DESCRIPTION);
    }

    private function unavailable(): Response
    {
        $html = $this->templates->render('layout', new LayoutView(
            'Page not available',
            '',
            '',
            'not-found',
            $this->templates->render('unavailable', new ErrorView($this->data->menu()->openSections())),
            $this->data->menu()->openSections(),
            $this->urls,
            $this->data->presetsAreLive(),
        ));

        return Response::html(500, $html);
    }

    /**
     * `/changelog` shows every version's highlights, and `/changelog/<version>` one version's full list.
     *
     * @param list<string> $rest The path segments after `changelog`.
     */
    private function changelog(array $rest): Response
    {
        $versions = $this->data->changelog()->versions;
        if ($rest === []) {
            return $this->page(
                'Changelog',
                'changelog',
                'changelog',
                'changelog',
                new ChangelogView($versions),
                'What changed in each version of Tabularr, with its highlights and its full list.',
            );
        }

        $version = count($rest) === 1 ? $this->data->changelog()->find($rest[0]) : null;
        if ($version === null) {
            return $this->notFound();
        }

        return $this->page(
            $version->label . ' changelog',
            'changelog-version',
            'changelog',
            'changelog',
            new ChangelogView($versions, $version),
            $version->summary !== '' ? $version->summary : 'Every change in ' . $version->label . ', grouped by kind and by area.',
        );
    }

    /**
     * `/search` reads `q` and `section`. An unknown section searches every section.
     */
    private function search(Request $request): Response
    {
        $query   = SearchQuery::parse($request->input('q'));
        $section = isset(SearchIndex::SECTIONS[$request->input('section')]) ? $request->input('section') : '';
        $view    = new SearchView($query, $section, $this->data->search()->search($query, $section), $this->data->presetsAreLive() ? $this->urls : null);

        return $this->page('Search', 'search', '', 'search', $view, self::SEARCH_DESCRIPTION);
    }

    private function notFound(): Response
    {
        $html = $this->templates->render('layout', new LayoutView(
            'Page not found',
            'The page you followed is not on this site.',
            '',
            'not-found',
            $this->templates->render('not-found', new ErrorView($this->data->menu()->openSections())),
            $this->data->menu()->openSections(),
            $this->urls,
            $this->data->presetsAreLive(),
        ));

        return Response::html(404, $html);
    }

    private function page(string $title, string $template, string $current, string $kind, object $view, string $description = ''): Response
    {
        return Response::html(200, $this->templates->render('layout', new LayoutView(
            $title,
            $description,
            $current,
            $kind,
            $this->templates->render($template, $view),
            $this->data->menu()->openSections(),
            $this->urls,
            $this->data->presetsAreLive(),
        )));
    }
}
