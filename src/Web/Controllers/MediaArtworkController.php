<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Model\MetadataSource;
use App\Config\SettingsRegistry;
use App\ImageCache\ArtworkAsk;
use App\ImageCache\CoverImage;
use App\ImageCache\PosterFetchLane;
use App\Library\Artwork\CachedTitleArtwork;
use App\Library\Models\ArtworkKind;
use App\Web\Http\ArtworkBrowserCache;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\ArtworkProxyUrlBuilder;

/**
 * The source-agnostic artwork proxy. See docs/METADATA_SOURCES.md "The merge rule". Given a
 * canonical `media_title_id` and an art kind, it walks `metadata.source_precedence` and
 * returns the first image that resolves, cached on disk by {@see CachedTitleArtwork}. A media
 * server's precedence value is its type, and {@see MetadataSource::SERVARR} stands for every
 * media manager. Each source fetches through its connection type's artwork port.
 *
 * The browser sees a same-origin `/media/{id}/artwork?type=...` URL only, and the upstream
 * URLs, API keys and tokens stay on the server. See guardrail 4. `source=provider` asks the
 * metadata providers instead, which a page does only where every other source holds none, so
 * the address names the provider's image and a browser keeps it apart from the sources' image
 * of the same kind. `season` asks for that season's poster,
 * and `season` with `episode` for that episode's still, whatever the `type`.
 *
 * `source=folder` asks for an album's cover from its own folder, the last source of an album's
 * poster. A plain address that no media manager or media server gives an image for is answered with
 * the metadata provider's image, or else the album folder's cover, so an address
 * {@see \App\Web\Services\TitleArtworkUrls} gave never shows a broken image while any source
 * holds one, as when Sonarr holds a series without a poster or a source does not answer. The provider's image is read from the provider's own cache
 * key and never stored under the title's plain key, because exporting artwork and a chat
 * message's poster read that key and never use a provider's image.
 *
 * A picture the cache holds is served at once, and one a source has to be asked for is fetched by
 * one request at a time across every worker, see {@see PosterFetchLane}, for a card and for the
 * detail panel alike. Any other is answered 503, so two workers always leave one for the pages,
 * and the page asks again.
 */
final class MediaArtworkController
{
    public function __construct(
        private readonly CachedTitleArtwork $artwork,
        private readonly PosterFetchLane $lane,
    ) {}

    public function proxy(Request $request): Response
    {
        $mediaTitleId = (int) trim($request->getStringRoute('id', ''));
        $type = strtolower(trim($request->getStringQuery('type', 'poster')));
        $kind = ArtworkKind::tryFrom($type);
        if ($mediaTitleId < 1 || $kind === null) {
            return new Response('Invalid artwork request.', 400, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $source = strtolower(trim($request->getStringQuery('source', '')));
        $fromProvider = $source === ArtworkProxyUrlBuilder::PROVIDER_SOURCE;
        $fromFolder = $source === ArtworkProxyUrlBuilder::FOLDER_SOURCE;
        $season = $request->getIntQueryOrNull('season');
        $episode = $request->getIntQueryOrNull('episode');
        if (($season !== null && $season < 0) || ($episode !== null && ($season === null || $episode < 1))) {
            return new Response('Invalid artwork request.', 400, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        $ask = new ArtworkAsk($this->lane, false);
        $read = fn(bool $provider): ?CoverImage => match (true) {
            $episode !== null && $season !== null => $this->artwork->episodeImage($mediaTitleId, $season, $episode, $provider, $ask),
            $season !== null                      => $this->artwork->seasonImage($mediaTitleId, $season, $provider, $ask),
            $provider                             => $this->artwork->providerImage($mediaTitleId, $kind, $ask),
            default                               => $this->artwork->image($mediaTitleId, $kind, $ask),
        };
        // Only an album's poster has a cover in its own folder, which TitleArtworkFacts decides.
        $folder = fn(): ?CoverImage => $season === null && $kind === ArtworkKind::Poster ? $this->artwork->folderImage($mediaTitleId, $ask) : null;
        $image = $fromFolder ? $folder() : $read($fromProvider);
        if ($image === null && !$fromProvider && !$fromFolder && !$ask->wasRefused()) {
            $image = $read(true);
        }
        if ($image === null && !$fromProvider && !$fromFolder && !$ask->wasRefused()) {
            $image = $folder();
        }
        if ($ask->wasRefused()) {
            return new Response('Another poster is being fetched.', 503, [
                'Content-Type'  => 'text/plain; charset=UTF-8',
                'Retry-After'   => '1',
                'Cache-Control' => 'no-store',
            ]);
        }
        $response = $image === null ? $this->notFoundResponse($request) : $this->imageResponse($image, $request);
        $later = $ask->later();

        return $later === null ? $response : $response->afterSend($later);
    }

    // Responses

    /**
     * An address with a version names one picture, so the browser keeps it for a day. Any other is
     * asked for at every look, which is what asks the source in time, and answered 304 while the
     * browser's copy is the picture.
     */
    private function imageResponse(CoverImage $image, Request $request): Response
    {
        return ArtworkBrowserCache::response($image, $request);
    }

    /**
     * The 404 is cacheable too. Without a Cache-Control header the browser re-asks for a
     * known-absent image on every render, and the library backdrop cycler re-points its
     * <img> every 8 seconds, so a title with no artwork generates steady request traffic on
     * an idle page.
     *
     * A card names a recorded miss by a version, and asks without one while its source is still to
     * be asked, so that 404 is kept by no browser.
     *
     * An address that names the miss changes when the miss ends, so a browser keeps its 404 for
     * as long as the server remembers the miss. Every other address without a version stays the
     * same when the artwork arrives, so a browser keeps that 404 only for a minute, because a
     * longer time hides artwork that Get Latest has just brought.
     */
    private function notFoundResponse(Request $request): Response
    {
        $versioned = $request->getStringQuery('v', '') !== '';
        $cacheControl = match (true) {
            $versioned => 'public, max-age=' . SettingsRegistry::MEDIA_ARTWORK_MISS_CACHE_TTL_SECONDS,
            $request->getStringQuery('lane', '') === '1' => 'no-store',
            default => 'public, max-age=' . SettingsRegistry::MEDIA_ARTWORK_MISS_BROWSER_SECONDS,
        };

        return new Response('Artwork not found.', 404, [
            'Content-Type'  => 'text/plain; charset=UTF-8',
            'Cache-Control' => $cacheControl,
        ]);
    }
}
