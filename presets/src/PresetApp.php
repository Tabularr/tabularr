<?php

declare(strict_types=1);

namespace PresetSite;

use PresetSite\Accounts\Session;
use PresetSite\Accounts\Visitors;
use PresetSite\Catalog\Drawing;
use PresetSite\Catalog\GivenFile;
use PresetSite\Catalog\Preset;
use PresetSite\Catalog\Query;
use PresetSite\Catalog\Sort;
use PresetSite\Community\PublicPresets;
use PresetSite\Community\Standings;
use PresetSite\Database\DatabaseFailure;
use PresetSite\Http\WebRequest;
use PresetSite\View\BarView;
use PresetSite\View\GalleryView;
use PresetSite\View\NoticeView;
use PresetSite\View\Pages;
use PresetSite\View\PersonView;
use PresetSite\View\PresetView;
use PresetSite\View\ShareView;
use Site\Http\Response;
use Site\View\ShareCard;

/**
 * The preset website's front controller: routes one request to its page and renders it.
 *
 * Every preset's page is drawn around files the build wrote, so a page view runs none of the app's
 * code. The page around it is tabularr.com's own, from the same class and template. The presets people
 * made come from the database, and without one the site shows Tabularr's own.
 */
final readonly class PresetApp
{
    /** A drawing loads its own styles and images and runs nothing, and has no origin, in a frame or on its own. */
    public const string PREVIEW_POLICY = "default-src 'none'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; "
        . "frame-ancestors 'self'; base-uri 'none'; form-action 'none'; sandbox";

    /** What the app's Rate it adds to a preset's address, so that the page says where the visitor came from. */
    public const string FROM_APP = 'tabularr';

    private const string DESCRIPTION = 'Columns, filters, and styles for Tabularr’s Media Table, each with a preview drawn by Tabularr itself.';

    /** A drawing's path, with or without a page's own path before it. The drawings of a page are no pages. */
    private const string DRAWING = '~^/(?:preview/[0-9a-f]{8}(?:/[0-9a-f]{10})?|draft|yours/[0-9a-f]{8}/\d{1,5}|review/[0-9a-f]{8}/\d{1,5})/(?:table|card|marks)$~D';

    /**
     * @param Visitors|null     $visitors Who asks, or null on a host without the operator's config.
     * @param list<PageHandler> $handlers The pages that need the config.
     * @param PublicPresets|null $community The presets people made, or null on a host without the config.
     * @param Standings|null    $standings What people do with presets, or null on a host without the config.
     * @param int               $now       The time of the request.
     */
    public function __construct(
        private Pages $pages,
        private ?Visitors $visitors = null,
        private array $handlers = [],
        private ?PublicPresets $community = null,
        private ?Standings $standings = null,
        private int $now = 0,
    ) {}

    public function handle(WebRequest $request): Response
    {
        if (preg_match(self::DRAWING, $request->path()) !== 1) {
            $tooMany = $this->visitors?->tooMany($request);
            if ($tooMany !== null) {
                return $request->method() === 'HEAD' ? $tooMany->withoutBody() : $tooMany;
            }
        }
        foreach ($this->handlers as $handler) {
            if ($handler->answers($request->path())) {
                return $handler->handle($request);
            }
        }
        if ($request->method() !== 'GET' && $request->method() !== 'HEAD') {
            return Response::methodNotAllowed();
        }
        try {
            $response = $this->route($request);
        } catch (DatabaseFailure) {
            $response = $this->pages->notice(503, new NoticeView('This preset is not available', 'Something is wrong on this website. Try again later.'));
        }

        return $request->method() === 'HEAD' ? $response->withoutBody() : $response;
    }

    private function route(WebRequest $request): Response
    {
        $path = $request->path();
        if (preg_match('~^/preview/([0-9a-f]{8})/(?:([0-9a-f]{10})/)?([a-z]+)$~D', $path, $m) === 1) {
            return $this->drawing($request, $m[1], $m[2], $m[3]);
        }
        $session = $this->visitors?->session($request);
        if (preg_match('~^/p/([0-9a-f]{8})(?:/([A-Za-z0-9.-]+))?$~D', $path, $m) === 1) {
            return $this->preset($request, $session, $m[1], $m[2] ?? '');
        }

        if (preg_match('~^/by/([A-Za-z0-9-]{1,39})$~D', $path, $m) === 1) {
            return $this->person($request, $session, $m[1]);
        }

        return $path === '/' ? $this->gallery($request, $session) : $this->notFound($request, $session);
    }

    private function gallery(WebRequest $request, ?Session $session): Response
    {
        // People's presets are a list of their own, which a visitor of a closed website is not shown.
        $hasPeople = $this->standings !== null && ($this->visitors?->isOpenTo($session) ?? false);
        $query     = Query::parse($request->page, $hasPeople);
        $view      = $hasPeople ? $this->standings->gallery($query, $this->now) : new GalleryView($this->pages->catalog, $query);

        return $this->page($request, $session, 'Presets', 'gallery', $view, self::DESCRIPTION, ShareView::site(self::DESCRIPTION));
    }

    /**
     * Everything one person shared, which a visitor of a closed website is not shown. An address with the login in
     * another case than GitHub's leads to the one with GitHub's, so each page has one address. The redirect is not a
     * lasting one, because a login can pass to another account in another case.
     */
    private function person(WebRequest $request, ?Session $session, string $login): Response
    {
        $sort = Sort::tryFrom($request->query('sort'));
        $view = $this->standings !== null && ($this->visitors?->isOpenTo($session) ?? false)
            ? $this->standings->person($login, in_array($sort, PersonView::SORTS, true) ? $sort : Sort::Rated, $this->now)
            : null;

        return match (true) {
            $view === null          => $this->notFound($request, $session),
            $view->login !== $login => Response::redirect(302, $view->sortUrl($view->sort)),
            default                 => $this->page($request, $session, $view->login . ' · Presets', 'person', $view, 'The presets ' . $view->login . ' shared for Tabularr.', ShareView::site(self::DESCRIPTION)),
        };
    }

    private function preset(WebRequest $request, ?Session $session, string $id, string $name): Response
    {
        $preset = $this->pages->catalog->find($id) ?? $this->community?->find($id);
        if ($preset === null) {
            return $this->community?->isHidden($id) === true ? $this->hidden($request, $session) : $this->notFound($request, $session);
        }
        $isOpen = $this->visitors?->isOpenTo($session) ?? false;
        if ($name === $preset->file) {
            return $this->download($request, $session, $isOpen, $preset, GivenFile::of($preset), $preset->file);
        }
        if ($preset->published !== null && preg_match('/^(\d{1,5})\.json$/D', $name, $m) === 1) {
            $version = $this->community?->version($id, (int) $m[1]);

            return $version === null ? $this->notFound($request, $session) : $this->download($request, $session, $isOpen, $preset, GivenFile::version($version->json, $id, $version->login, $version->license, $version->number), substr($version->file(), 0, -5) . '-' . $version->number . '.json');
        }
        // The id is what counts. A name that is missing or has changed leads to the current one, and keeps that the
        // visitor came from Tabularr, because Rate It links to the id and the page opens its rating only when it knows.
        if ($name !== $preset->slug) {
            $from = $request->query('from') === self::FROM_APP ? '?from=' . self::FROM_APP : '';

            return self::fresh($preset, Response::redirect($preset->published === null ? 301 : 302, $preset->url() . $from));
        }
        $view = new PresetView($this->pages->catalog, $preset, $this->pages->urls, $isOpen ? $this->standings?->of($preset, $session) : null, $isOpen && $this->standings !== null, $request->query('from') === self::FROM_APP);

        return self::fresh($preset, $this->page($request, $session, $preset->name . ' · Presets', 'preset', $view, $preset->description, ShareView::preset($preset, $this->pages->catalog->sharePicture($preset))));
    }

    /**
     * A drawing in a theme. One whose address carries its preset's fingerprint is kept for a year, because
     * a drawing drawn anew has another address. Any other is asked again each time, a preset a person made
     * included, because it can be taken down. Every drawing has a tag of its bytes, so a browser that holds
     * it is told so without the drawing.
     */
    private function drawing(WebRequest $request, string $id, string $print, string $name): Response
    {
        $preset  = $this->pages->catalog->find($id);
        $drawing = Drawing::tryFrom($name);
        $html    = $preset === null || $drawing === null ? null : $this->pages->catalog->drawing($preset, $drawing, $request->query('theme'));
        if ($preset === null && $drawing !== null && $this->community !== null) {
            $made = $this->community->drawing($id, $drawing);

            return $made === null ? $this->notFound($request, null) : self::kept($request, $this->pages->drawing($made, $request->query('theme')), false);
        }
        if ($html === null) {
            return $this->notFound($request, null);
        }

        return self::kept($request, new Response(200, $html, ['Content-Type' => 'text/html; charset=utf-8', 'Content-Security-Policy' => self::PREVIEW_POLICY]), $print !== '' && $print === $preset?->print);
    }

    /** A drawing with its tag and how long a browser keeps it, or Not Modified when the browser holds it. */
    private static function kept(WebRequest $request, Response $drawing, bool $forAYear): Response
    {
        $tag     = '"' . substr(hash('sha256', $drawing->body), 0, 16) . '"';
        $drawing = $drawing->with(['ETag' => $tag, 'Cache-Control' => $forAYear ? 'public, max-age=31536000, immutable' : 'no-cache']);

        return in_array($tag, array_map(trim(...), explode(',', $request->header('if-none-match'))), true)
            ? new Response(304, '', $drawing->headers)
            : $drawing;
    }

    /** Hands out a file, and counts that. */
    private function download(WebRequest $request, ?Session $session, bool $isOpen, Preset $preset, string $json, string $name): Response
    {
        if ($isOpen) {
            $this->standings?->downloaded($preset, $request, $session);
        }

        return self::fresh($preset, new Response(200, $json, [
            'Content-Type'        => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
        ]));
    }

    /** An answer about a preset. One a person made can be taken down, so a browser asks for it again. */
    private static function fresh(Preset $preset, Response $response): Response
    {
        return $preset->published === null || isset($response->headers['Cache-Control']) ? $response : $response->with(['Cache-Control' => 'no-cache']);
    }

    private function hidden(WebRequest $request, ?Session $session): Response
    {
        $notice = new NoticeView('This preset is hidden for now', 'Several people reported it, and someone of the project has not looked at it yet.', 'Presets');

        return $this->personal($request, $session, fn(?BarView $bar): Response => $this->pages->notice(404, $notice, $bar));
    }

    private function notFound(WebRequest $request, ?Session $session): Response
    {
        return $this->personal($request, $session, fn(?BarView $bar): Response => $this->pages->notFound($bar));
    }

    private function page(WebRequest $request, ?Session $session, string $title, string $template, object $view, string $description, ShareCard $share): Response
    {
        return $this->personal($request, $session, fn(?BarView $bar): Response => $this->pages->page(200, $title, $template, $view, $description, $bar, $share));
    }

    /**
     * A page with the visitor's own bar. One that shows who is signed in is kept by no cache.
     *
     * @param \Closure(?BarView): Response $render
     */
    private function personal(WebRequest $request, ?Session $session, \Closure $render): Response
    {
        if ($this->visitors === null) {
            return $render(null);
        }
        $response = $render($this->visitors->bar($request, $session));

        return $response->with($session === null ? ['Vary' => 'Cookie'] : ['Cache-Control' => 'no-store']);
    }
}
