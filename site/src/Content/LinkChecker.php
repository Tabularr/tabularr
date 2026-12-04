<?php

declare(strict_types=1);

namespace Site\Content;

use Site\Data\SiteData;
use Site\Http\Request;
use Site\Http\Response;
use Site\SiteApp;
use Site\View\Html;

/**
 * Follows every link from one site page to another and lists each that lands on no page, or on
 * a page with no element of its anchor's id.
 *
 * It reads the pages as the site renders them, so a link written in a page, a template or the
 * API description is checked alike. `SitePagesTest` runs it, and the release builder refuses a
 * tree it finds a problem in.
 */
final class LinkChecker
{
    /** Paths the web server answers from files, which the front controller never sees. */
    private const string FILES = '~^/(?:assets|shots)/|^/(?:openapi\.json|favicon\.svg|favicon-32x32\.png)$~';

    /** How many links the last check followed. */
    public int $followed = 0;

    /** @var list<string> The file paths the last check found the pages loading, each once. */
    public array $files = [];

    /** What `land()` answers for a redirect to another website. */
    private const string ELSEWHERE = 'elsewhere';

    /** @var array<string, Response> */
    private array $answers = [];

    public function __construct(
        private readonly SiteApp $app,
        private readonly SiteData $data,
    ) {}

    /**
     * @return list<string> One line per broken link, naming the page that holds it.
     */
    public function check(): array
    {
        $this->followed = 0;
        $files          = [];
        $problems       = [];
        foreach ($this->sources() as $source) {
            preg_match_all('~\s(?:href|src)="(/(?!/)[^"#?]*)(?:\?[^"#]*)?(?:#([^"]*))?"~', $this->get($source)->body, $links, PREG_SET_ORDER);
            foreach ($links as $link) {
                $path = html_entity_decode($link[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (preg_match(self::FILES, $path) === 1) {
                    $files[$path] = true;

                    continue;
                }

                $this->followed++;
                $anchor = html_entity_decode($link[2] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $target = $this->land($path);
                if (is_string($target)) {
                    continue;
                }
                if ($target === null) {
                    $problems[] = sprintf('%s links to %s, which is not a page', $source, $link[1]);
                } elseif ($anchor !== '' && !str_contains($target->body, ' id="' . Html::e($anchor) . '"')) {
                    $problems[] = sprintf('%s links to %s#%s, which has no such id', $source, $link[1], $link[2] ?? '');
                }
            }
        }

        $this->files = array_keys($files);

        return array_values(array_unique($problems));
    }

    /**
     * Every page a reader can reach: the fixed pages, each changelog version, every menu page and
     * every group's own page.
     *
     * @return list<string>
     */
    private function sources(): array
    {
        $sources = ['/', '/download', '/about', '/brand', '/search', '/changelog', '/not-a-page'];
        foreach ($this->data->changelog()->versions as $version) {
            $sources[] = '/changelog/' . $version->slug;
        }
        foreach ([...$this->data->menu()->allPages(), ...$this->data->menu()->groupPages()] as $page) {
            $sources[] = $page->url();
        }

        return $sources;
    }

    /**
     * The page a path lands on after at most one redirect, null when it lands on none, or
     * `ELSEWHERE` when the redirect leads to a whole address, such as `/feedback` to the
     * feedback website, which this check cannot reach.
     */
    private function land(string $path): Response|string|null
    {
        $answer = $this->get($path);
        if (($answer->status === 301 || $answer->status === 302) && isset($answer->headers['Location'])) {
            if (str_starts_with($answer->headers['Location'], 'https://')) {
                return self::ELSEWHERE;
            }
            $answer = $this->get($answer->headers['Location']);
        }

        return $answer->status === 200 ? $answer : null;
    }

    private function get(string $path): Response
    {
        return $this->answers[$path] ??= $this->app->handle(new Request('GET', $path));
    }
}
