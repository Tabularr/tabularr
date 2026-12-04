<?php

declare(strict_types=1);

namespace Site\Http;

use Site\Brand\BrandKit;
use Site\View\Logo;

/**
 * Serves the site's static files on the development server, where no web server sends them.
 *
 * Fonts, logos and the favicon are read from the app's own folders, `/openapi.json` from the
 * repository's API description and `/assets/brand/` from the logo kit, because the site keeps
 * no copy of them. The release builder copies the files `FONTS` names, the favicon, the
 * description and the kit into the release tree, and builds the kit's zip there.
 */
final readonly class StaticFiles
{
    /** The app's font folder, relative to the repository. */
    public const string FONT_DIR = 'web/assets/fonts/ibm-plex';

    /** The app's logo folder, relative to the repository. */
    public const string LOGO_DIR = 'web/assets/img/logos';

    /** The favicon `brand/logo/icons.py` writes for the app and the site, relative to the repository. */
    public const string FAVICON_FILE = 'web/assets/img/brand/tabularr-favicon.svg';

    /** The favicon for a browser that takes no SVG favicon, beside the SVG. */
    public const string FAVICON_PNG_FILE = 'web/assets/img/brand/tabularr-favicon-32x32.png';

    /** The app's API description, relative to the repository. */
    public const string SPEC_FILE = 'api/openapi.json';

    /** The font files `site.css` loads. */
    public const array FONTS = [
        'IBMPlexSansVar-Roman-Latin1.woff2',
        'IBMPlexSansVar-Italic-Latin1.woff2',
        'IBMPlexMono-Regular-Latin1.woff2',
        'IBMPlexMono-Medium-Latin1.woff2',
    ];

    /** @var array<string, string> */
    private const array TYPES = [
        'css'   => 'text/css; charset=utf-8',
        'js'    => 'text/javascript; charset=utf-8',
        'json'  => 'application/json',
        'svg'   => 'image/svg+xml',
        'jpg'   => 'image/jpeg',
        'png'   => 'image/png',
        'ico'   => 'image/x-icon',
        'txt'   => 'text/plain; charset=utf-8',
        'pdf'   => 'application/pdf',
        'zip'   => 'application/zip',
        'woff2' => 'font/woff2',
    ];

    public function __construct(
        private string $publicDir,
        private string $fontDir,
        private string $logoDir,
        private ?string $specFile = null,
        private ?BrandKit $brand = null,
        private ?string $faviconFile = null,
    ) {}

    /**
     * The file a path names, or null when the path is a page for the front controller.
     */
    public function respond(string $path): ?Response
    {
        if ($path === '/openapi.json' && $this->specFile !== null) {
            return $this->file($this->specFile);
        }

        if ($path === Logo::FAVICON && $this->faviconFile !== null) {
            return $this->file($this->faviconFile);
        }

        if ($path === Logo::FAVICON_PNG && $this->faviconFile !== null) {
            return $this->file(dirname($this->faviconFile) . '/' . basename(self::FAVICON_PNG_FILE));
        }

        if ($this->brand !== null && str_starts_with($path, BrandKit::URL)) {
            return $this->brandFile($this->brand, substr($path, strlen(BrandKit::URL)));
        }

        if (preg_match('~^/assets/fonts/([A-Za-z0-9.-]+)$~', $path, $m) === 1) {
            return in_array($m[1], self::FONTS, true) ? $this->file($this->fontDir . '/' . $m[1]) : null;
        }

        if (preg_match('~^/assets/logos/([a-z0-9-]+\.svg)$~', $path, $m) === 1) {
            return $this->file($this->logoDir . '/' . $m[1]);
        }

        if (preg_match('~^/(?:[A-Za-z0-9_-][A-Za-z0-9._-]*/)*[A-Za-z0-9_-][A-Za-z0-9._-]*\.([a-z0-9]+)$~', $path, $m) !== 1) {
            return null;
        }

        return isset(self::TYPES[$m[1]]) ? $this->file($this->publicDir . $path) : null;
    }

    /**
     * A file of the logo kit, the guide, or the zip built from both. Any other name is not served.
     */
    private function brandFile(BrandKit $brand, string $name): ?Response
    {
        if ($name === BrandKit::ZIP) {
            return new Response(200, $brand->zipBytes(), ['Content-Type' => self::TYPES['zip']]);
        }
        $source = $brand->source($name);

        return $source === null ? null : $this->file($source);
    }

    private function file(string $file): ?Response
    {
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $body      = is_file($file) ? file_get_contents($file) : false;
        if ($body === false || !isset(self::TYPES[$extension])) {
            return null;
        }

        return new Response(200, $body, ['Content-Type' => self::TYPES[$extension]]);
    }
}
