<?php

declare(strict_types=1);

/**
 * The site's one front controller. Every path that is not a file reaches it.
 *
 * A release tree carries its own `vendor/` beside this folder, which a release for a host names as
 * the host does, such as `public_html`, so the site is told the folder and looks for no `public/`.
 * A tree without a `vendor/` answers 500 rather than loading whatever packages sit above it. The
 * development router loads the repository's `vendor/` before it hands a page here.
 */

use Site\Data\SiteData;
use Site\Http\Request;
use Site\SiteApp;
use Site\View\SiteUrls;

$siteRoot = dirname(__DIR__);
if (is_file($siteRoot . '/vendor/autoload.php')) {
    require $siteRoot . '/vendor/autoload.php';
} elseif (!class_exists(SiteApp::class)) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    print "The site has no vendor folder. A release tree installs its packages into vendor/.\n";

    return;
}

$request = Request::fromGlobals();
(new SiteApp($siteRoot, SiteData::load($siteRoot), new SiteUrls(SiteUrls::MAIN, $request->machine), webRoot: __DIR__))->handle($request)->send();
