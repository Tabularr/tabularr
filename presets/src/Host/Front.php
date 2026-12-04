<?php

declare(strict_types=1);

namespace PresetSite\Host;

use PresetSite\Catalog\Catalog;
use PresetSite\Catalog\Query;
use PresetSite\Http\WebRequest;
use PresetSite\View\Pages;
use Site\Http\Response;
use Site\View\SiteUrls;
use Throwable;

/**
 * Answers one request of a tree, whatever happens.
 *
 * An error nobody expected is written down by its kind and its place, since its words can hold what a
 * person typed.
 */
final class Front
{
    /** Every answer carries `Response::SECURITY_HEADERS`, which ask a browser for HTTPS alone. */
    public static function answer(string $root, int $now): Response
    {
        try {
            $request = WebRequest::fromGlobals([...Query::KEYS, ...WebRequest::SIGN_IN_KEYS, ...WebRequest::SUBMIT_KEYS, ...WebRequest::API_KEYS]);
            $pages   = new Pages($root . '/site/templates', $root . '/templates', Catalog::load($root), new SiteUrls(SiteUrls::PRESETS, $request->page->machine));

            return AccountSite::load($root, $pages, $now)->handle($request);
        } catch (Throwable $error) {
            (new SiteLog($root, $now))->write('A page could not be answered: ' . $error::class . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . '.');

            return new Response(500, "Something is wrong on this website, and it was written down. Try again later.\n", ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
        }
    }
}
