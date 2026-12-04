<?php

declare(strict_types=1);

/**
 * The development server's router, for `php -S 127.0.0.1:8861 site/bin/dev-router.php`.
 *
 * It does what `.htaccess` does on the host: a static file is served as it is, with the
 * site's headers, and every other path goes to the front controller. Fonts, logos, the favicon
 * and `/openapi.json` come from the app's own folders, and the logo kit from `brand/logo/`.
 */

use Site\Brand\BrandKit;
use Site\Http\StaticFiles;

$siteRoot = dirname(__DIR__);
require dirname($siteRoot) . '/vendor/autoload.php';

$path   = parse_url(is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
$static = new StaticFiles(
    $siteRoot . '/public',
    dirname($siteRoot) . '/' . StaticFiles::FONT_DIR,
    dirname($siteRoot) . '/' . StaticFiles::LOGO_DIR,
    dirname($siteRoot) . '/' . StaticFiles::SPEC_FILE,
    BrandKit::forSite($siteRoot),
    dirname($siteRoot) . '/' . StaticFiles::FAVICON_FILE,
);
$file = is_string($path) ? $static->respond($path) : null;

if ($file === null) {
    require $siteRoot . '/public/index.php';

    return;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
($method === 'HEAD' ? $file->withoutBody() : $file)->send();
