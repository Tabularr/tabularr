<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Catalog\Catalog;
use PresetSite\PresetApp;
use Site\Http\Response;
use Site\View\LayoutView;
use Site\View\ShareCard;
use Site\View\SiteUrls;
use Site\View\Templates;

/**
 * Renders a page of the site inside tabularr.com's own layout, with the site's own bar above it.
 */
final readonly class Pages
{
    /** The site's own stylesheet and script, beside the shell's. */
    private const array STYLES = ['/assets/presets.css'];
    private const array SCRIPTS = ['/assets/presets.js'];

    /** The pages that show previews, whose stylesheets each page starts loading before its first frame asks for them. */
    private const array FRAMED = ['gallery', 'preset', 'person', 'collection'];

    private Templates $layout;

    private Templates $templates;

    /**
     * @param string $shell     The folder that holds tabularr.com's own `layout.php`.
     * @param string $templates The folder of the site's own templates.
     */
    public function __construct(
        string $shell,
        string $templates,
        public Catalog $catalog,
        public SiteUrls $urls,
    ) {
        $this->layout    = new Templates($shell);
        $this->templates = new Templates($templates);
    }

    /**
     * @param BarView|null $bar The bar, or null for a visitor the site offers no account.
     */
    public function page(int $status, string $title, string $template, object $view, string $description = '', ?BarView $bar = null, ?ShareCard $share = null): Response
    {
        return Response::html($status, $this->layout->render('layout', new LayoutView(
            $title,
            $description,
            LayoutView::PRESETS,
            'presets',
            ($bar === null ? '' : $this->templates->render('bar', $bar)) . $this->templates->render($template, $view),
            $this->catalog->sections,
            $this->urls,
            true,
            self::STYLES,
            self::SCRIPTS,
            $share,
            in_array($template, self::FRAMED, true) ? [$this->catalog->assets . '/preview.css', $this->catalog->assets . '/frame.css'] : [],
        )));
    }

    /** A drawing of a preset a stranger made, in a theme, under the policy of the previews. */
    public function drawing(string $html, string $theme): Response
    {
        return new Response(200, $this->catalog->shown($html, $theme), ['Content-Type' => 'text/html; charset=utf-8', 'Content-Security-Policy' => PresetApp::PREVIEW_POLICY]);
    }

    /** The address of the page that says what both hosts keep, on tabularr.com. */
    public function privacyUrl(): string
    {
        return $this->urls->main(LayoutView::PRIVACY);
    }

    public function notFound(?BarView $bar = null): Response
    {
        return $this->notice(404, new NoticeView('Page not found', 'The page you followed is not on this site.', '404'), $bar);
    }

    /** A page that says one thing and leads on. */
    public function notice(int $status, NoticeView $notice, ?BarView $bar = null): Response
    {
        return $this->page($status, $notice->title, 'notice', $notice, '', $bar);
    }
}
