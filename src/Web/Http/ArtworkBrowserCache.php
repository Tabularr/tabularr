<?php

declare(strict_types=1);

namespace App\Web\Http;

use App\Config\SettingsRegistry;
use App\ImageCache\CoverImage;

/**
 * How long a browser keeps a picture Tabularr serves, which is the same for a title's artwork, a
 * file's cover, and a cast photo.
 *
 * An address with a version, the `v` its page gives from the picture's source, names one
 * picture, so the browser keeps it for a day and asks again only once the page gives another
 * address. Any other address stays the same when the picture changes, so the browser asks for it
 * at every look, and the answer is a 304 with no body while the browser's copy is the picture.
 */
final class ArtworkBrowserCache
{
    public static function response(CoverImage $image, Request $request): Response
    {
        $tag = '"' . substr(sha1($image->body), 0, 20) . '"';
        $headers = [
            'ETag'          => $tag,
            'Cache-Control' => $request->getStringQuery('v', '') !== ''
                ? 'public, max-age=' . SettingsRegistry::MEDIA_ARTWORK_BROWSER_CACHE_SECONDS
                : 'public, no-cache',
        ];
        if ($request->getHeader('If-None-Match') === $tag) {
            return new Response('', 304, $headers);
        }

        return new Response($image->body, 200, ['Content-Type' => $image->contentType !== '' ? $image->contentType : 'image/jpeg', ...$headers]);
    }
}
