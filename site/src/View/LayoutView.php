<?php

declare(strict_types=1);

namespace Site\View;

/**
 * What `layout.php` shows around a page: its title, its description and the current section.
 */
final readonly class LayoutView
{
    /** What Tabularr is, as the home page's title and hero name it. A name, so it takes title case. */
    public const string DESCRIPTOR = 'Media Library Manager';

    /** The key of the one link that leads to the preset website. */
    public const string PRESETS = 'presets';

    /** The page that says what the website keeps, on tabularr.com. */
    public const string PRIVACY = '/manual/reference/website-privacy';

    /**
     * The header's links, in order, with the key `$current` matches. A docs section shows once it
     * has a page, and Presets once the preset website is up.
     */
    public const array NAV = [
        'features'    => ['Features', '/'],
        'guides'      => ['Guides', '/guides'],
        'manual'      => ['Manual', '/manual'],
        'api'         => ['API', '/api'],
        'changelog'   => ['Changelog', '/changelog'],
        self::PRESETS => ['Presets', '/'],
    ];

    /** The footer's product links. */
    public const array PRODUCT = [
        'features'    => ['Features', '/'],
        'download'    => ['Download', '/download'],
        'changelog'   => ['Changelog', '/changelog'],
        self::PRESETS => ['Presets', '/'],
    ];

    /** The footer's documentation links, by section. */
    public const array DOCS = [
        'guides' => ['Guides', '/guides'],
        'manual' => ['Manual', '/manual'],
        'api'    => ['API', '/api'],
    ];

    /**
     * @param string $page The `data-page` value `site.js` reads, such as `guide` or `search`.
     * @param list<string> $openSections The documentation sections that hold a page, from `Menu::openSections()`.
     * @param bool $presetsOpen Whether the preset website is up, which is when both menus link to it.
     * @param list<string> $styles  The page's own stylesheets, after the site's.
     * @param list<string> $scripts The page's own scripts, after the site's.
     * @param ShareCard|null $share What another website shows of a link to the page.
     * @param list<string> $preloads Stylesheets the page's frames load, which the page starts loading with itself.
     */
    public function __construct(
        public string $title,
        public string $description,
        public string $current,
        public string $page,
        public string $bodyHtml,
        public array $openSections,
        public SiteUrls $urls = new SiteUrls(SiteUrls::MAIN),
        public bool $presetsOpen = false,
        public array $styles = [],
        public array $scripts = [],
        public ?ShareCard $share = null,
        public array $preloads = [],
    ) {}

    /**
     * The header's links without a documentation section that has no page yet.
     *
     * @return array<string, array{0: string, 1: string}> Each link's label and address, by key.
     */
    public function nav(): array
    {
        return $this->links(self::NAV);
    }

    /**
     * The footer's product links.
     *
     * @return array<string, array{0: string, 1: string}> Each link's label and address, by key.
     */
    public function product(): array
    {
        return $this->links(self::PRODUCT);
    }

    /**
     * The footer's documentation links without a section that has no page yet.
     *
     * @return array<string, array{0: string, 1: string}> Each link's label and address, by key.
     */
    public function docs(): array
    {
        return $this->links(self::DOCS);
    }

    /**
     * The links that show, each with its address as this page's host links to it.
     *
     * @param array<string, array{0: string, 1: string}> $links
     * @return array<string, array{0: string, 1: string}>
     */
    private function links(array $links): array
    {
        $shown = [];
        foreach ($links as $key => [$label, $path]) {
            $open = match (true) {
                $key === self::PRESETS  => $this->presetsOpen,
                isset(self::DOCS[$key]) => in_array($key, $this->openSections, true),
                default                 => true,
            };
            if ($open) {
                $shown[$key] = [$label, $key === self::PRESETS ? $this->urls->presets($path) : $this->urls->main($path)];
            }
        }

        return $shown;
    }

    /**
     * The footer's trademark line: the projects whose logos the home page shows own their names
     * and logos, and Tabularr is not affiliated with or endorsed by them.
     */
    public function trademarkLine(): string
    {
        $names = array_values(ProductView::LOGOS);
        $last  = array_pop($names);

        return 'The names and logos of ' . implode(', ', $names) . ', and ' . $last
            . ' belong to their owners. Tabularr is not affiliated with or endorsed by them.';
    }

    /**
     * The document title: the page's own title and the site's name, separated by a dash, such as
     * "Arch Linux - Tabularr". The home page pairs the name with what Tabularr is.
     */
    public function documentTitle(): string
    {
        return $this->title === 'Tabularr' ? 'Tabularr - ' . self::DESCRIPTOR : $this->title . ' - Tabularr';
    }
}
