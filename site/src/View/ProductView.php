<?php

declare(strict_types=1);

namespace Site\View;

use Site\Content\Credits;
use Site\Markdown\SnippetRenderer;
use Site\Menu\Menu;
use Site\Releases\DownloadNames;
use Site\Releases\Platform;
use Site\Releases\Releases;

/**
 * What the home and download pages show: the screenshots, the current version and how each
 * platform installs it.
 */
final readonly class ProductView
{
    /**
     * The logos under the home page's hero, each with its name: the services the app connects
     * to or takes a webhook from. IMDb is left out, because its ratings reach the app only
     * through these services and the app only links to its site.
     */
    public const array LOGOS = [
        'sonarr'   => 'Sonarr',
        'radarr'   => 'Radarr',
        'lidarr'   => 'Lidarr',
        'bazarr'   => 'Bazarr',
        'plex'     => 'Plex',
        'jellyfin' => 'Jellyfin',
        'emby'     => 'Emby',
        'tmdb'     => 'TMDB',
        'tvdb'     => 'TheTVDB',
    ];

    /**
     * The logos drawn from one file in both themes. TMDB's terms allow only its approved logos,
     * unmodified, and its gradient mark holds on either ground, so it has no dark variant.
     */
    public const array ONE_FILE_LOGOS = ['tmdb'];

    private SnippetRenderer $snippets;

    /**
     * @param SiteUrls|null $presets The addresses of the websites once the preset website is up, which
     *                               is when the home page links to it, and null until then.
     */
    public function __construct(
        public Shots $shots,
        public Releases $releases,
        private Menu $menu,
        public Credits $credits,
        public ?SiteUrls $presets = null,
    ) {
        $this->snippets = new SnippetRenderer();
    }

    /**
     * The files under `web/assets/img/logos` a logo draws from, the light theme's first.
     *
     * @return list<string>
     */
    public static function logoFiles(string $logo): array
    {
        return in_array($logo, self::ONE_FILE_LOGOS, true) ? [$logo . '.svg'] : [$logo . '.svg', $logo . '-on-dark.svg'];
    }

    /**
     * A logo of the row in the dark theme's file. `site.js` swaps a themed logo's file for the
     * reader's theme and leaves a one-file logo alone.
     */
    public static function logoHtml(string $logo, string $name): string
    {
        $files = self::logoFiles($logo);

        return '<img' . (count($files) > 1 ? ' data-logo' : '') . ' src="/assets/logos/' . Html::e($files[count($files) - 1]) . '" alt="' . Html::e($name) . '">';
    }

    /**
     * The platform's install guide, or null until that page is written.
     */
    public function guideUrl(Platform $platform): ?string
    {
        [$section, $group, $page] = explode('/', $platform->guide) + ['', '', ''];

        return $this->menu->find($section, $group, $page)?->url();
    }

    /**
     * The first install guide that is written, for the download page's "Install guides" link.
     */
    public function firstGuideUrl(): ?string
    {
        foreach ($this->releases->platforms as $platform) {
            $url = $this->guideUrl($platform);
            if ($url !== null) {
                return $url;
            }
        }

        return null;
    }

    public function summaryHtml(Platform $platform): string
    {
        return $this->snippets->inline($platform->summary);
    }

    /**
     * The install steps, or blank while they wait on an image that is not published.
     */
    public function stepsHtml(Platform $platform): string
    {
        return $platform->steps() === '' ? '' : $this->snippets->block(DownloadNames::of($this->releases)->fill($platform->steps())['text']);
    }

    public function noteHtml(Platform $platform): string
    {
        return $this->snippets->inline($platform->note);
    }
}
