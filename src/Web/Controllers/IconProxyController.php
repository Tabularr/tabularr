<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\SettingsRegistry;
use App\Core\Http\CurlErrno;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MonotonicClock;
use App\ImageCache\IconCacheStore;
use App\ImageCache\IconHostProbe;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\ResponseHeaderPolicy;
use App\Web\Services\IconProxyUrls;

/**
 * Serves the two icon catalogs from this origin, so the Content Security Policy names no
 * third party.
 *
 * An icon a user picks comes from a catalog of thousands, and the name is the user's, so
 * no vendored subset can be right. This fetches the one icon that was picked, keeps it
 * under the data root and serves it from `'self'`, which is also the only shape that works
 * on an install with no outbound network after the first fetch.
 *
 * The upstream address is a template with two constrained slots rather than a value a
 * request steers. {@see IconProxyUrls} owns both the template and the constraint, a
 * collection has to be one of its six, and a name has to be its lowercase slug, so a
 * request cannot name a host, a scheme, a port or a path of its own. That is what keeps
 * this from being a general fetcher with a session in front of it.
 *
 * Every route here is session-gated, because {@see \App\Web\Security\AuthGuard} is
 * deny-by-default and {@see \App\Web\Security\PublicRouteRegistry} does not name them.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class IconProxyController
{
    /** What each catalog is allowed to answer with. Anything else is recorded as a miss. */
    private const array ACCEPTED_TYPES = [
        'iconify' => 'image/svg+xml',
        'selfhst' => 'image/png',
    ];

    /**
     * The header a search answer carries to say whether the catalog is answering.
     *
     * Its value is `reachable` or `unreachable`. The icon picker reads it to tell an empty
     * search from a catalog it could not ask, which are the same body and the same 200.
     */
    public const string CATALOG_HEADER = 'X-Icon-Catalog';

    public function __construct(
        private readonly HttpClient      $httpClient,
        private readonly IconCacheStore  $iconCacheStore,
        private readonly LoggerInterface $logger,
        private readonly MonotonicClock  $clock,
    ) {}

    /** One Iconify icon, as `image/svg+xml`. */
    public function iconify(Request $request): Response
    {
        $collection = $request->getStringRoute('collection');
        $name = $request->getStringRoute('name');
        $upstream = IconProxyUrls::iconifyUpstream($collection, $name);
        if ($upstream === '') {
            return self::notAnIcon();
        }

        return $this->serve('iconify', IconCacheStore::iconKey('iconify', $collection, $name), $upstream);
    }

    /** One selfhst icon, as `image/png`. */
    public function selfhst(Request $request): Response
    {
        $name = $request->getStringRoute('name');
        $upstream = IconProxyUrls::selfhstUpstream($name);
        if ($upstream === '') {
            return self::notAnIcon();
        }

        return $this->serve('selfhst', IconCacheStore::iconKey('selfhst', '', $name), $upstream);
    }

    /**
     * The icon picker's search, answered by Iconify and passed through as JSON.
     *
     * The query reaches the catalog url-encoded and nothing else from the request does.
     * The collection list is this app's six whatever the caller asks for, and the limit
     * is the registry's, so a search cannot widen either.
     *
     * Every answer carries {@see CATALOG_HEADER}, because an empty result and an
     * unreachable catalog are the same JSON and the picker has to tell them apart. It is a
     * header rather than a field so the catalog's own document still passes through
     * untouched, cache hit or not. The state is read after the fetch, so a search that
     * raised the marker reports the catalog as unreachable on the same response.
     */
    public function search(Request $request): Response
    {
        $query = trim($request->getStringQuery('query'));
        if ($query === '' || strlen($query) > 64) {
            return Response::json(['icons' => [], 'total' => 0]);
        }

        $collections = IconProxyUrls::COLLECTIONS;
        $requested = $request->getStringQuery('prefix');
        if ($requested !== '' && in_array($requested, $collections, true)) {
            $collections = [$requested];
        }

        $upstream = IconProxyUrls::searchUpstream(
            $query,
            SettingsRegistry::ICON_PROXY_SEARCH_LIMIT,
            $collections,
        );

        $key = 'search_' . sha1($query . '|' . implode(',', $collections));
        $cached = $this->iconCacheStore->read(
            $key,
            SettingsRegistry::ICON_PROXY_SEARCH_CACHE_TTL_SECONDS,
            SettingsRegistry::ICON_PROXY_MISS_CACHE_TTL_SECONDS,
        );
        if ($cached !== null) {
            return $this->withCatalogState($cached->isMiss()
                ? Response::json(['icons' => [], 'total' => 0])
                : new Response($cached->body, 200, [
                    'Content-Type'  => 'application/json; charset=UTF-8',
                    'Cache-Control' => 'private, max-age=' . SettingsRegistry::ICON_PROXY_SEARCH_CACHE_TTL_SECONDS,
                ]), $upstream);
        }

        $turn = $this->turnFor($upstream);
        if ($turn === null) {
            // The catalog is down, or another request asked it and has had no answer yet.
            return Response::json(['icons' => [], 'total' => 0])->withHeader(self::CATALOG_HEADER, 'unreachable');
        }

        try {
            $answer = $this->fetch($upstream);
        } finally {
            $turn->release();
        }
        $unreachable = $answer === null && $this->catalogIsDown($upstream);
        if ($answer === null || !str_contains($answer['content_type'], 'json') || !self::isJson($answer['body'])) {
            if (!$unreachable) {
                $this->iconCacheStore->storeMiss($key);
            }

            return $this->withCatalogState(Response::json(['icons' => [], 'total' => 0]), $upstream);
        }

        $this->iconCacheStore->storeBody($key, $answer['body'], 'application/json');

        return $this->withCatalogState(new Response($answer['body'], 200, [
            'Content-Type'  => 'application/json; charset=UTF-8',
            'Cache-Control' => 'private, max-age=' . SettingsRegistry::ICON_PROXY_SEARCH_CACHE_TTL_SECONDS,
        ]), $upstream);
    }

    /**
     * The cached icon, or the one fetch that fills the cache.
     *
     * A catalog that answers with the wrong content type is a miss rather than a passed
     * through body, because an `<img>` and a CSS mask are the two places this lands and
     * neither should be able to receive an HTML error page from a third party.
     */
    private function serve(string $catalog, string $key, string $upstream): Response
    {
        $cached = $this->iconCacheStore->read(
            $key,
            SettingsRegistry::ICON_PROXY_CACHE_TTL_SECONDS,
            SettingsRegistry::ICON_PROXY_MISS_CACHE_TTL_SECONDS,
        );
        if ($cached !== null) {
            return $cached->isMiss()
                ? self::noSuchIcon()
                : self::icon($cached->body, $cached->contentType);
        }

        $turn = $this->turnFor($upstream);
        if ($turn === null) {
            return $this->catalogIsDown($upstream) ? self::catalogUnreachable() : self::catalogUnanswered();
        }

        $expected = self::ACCEPTED_TYPES[$catalog];
        try {
            $answer = $this->fetch($upstream);
        } finally {
            $turn->release();
        }
        if ($answer === null && $this->catalogIsDown($upstream)) {
            // The fetch raised the marker, so the catalog said nothing about this icon.
            return self::catalogUnreachable();
        }
        if ($answer === null || !str_starts_with($answer['content_type'], $expected)) {
            $this->iconCacheStore->storeMiss($key);

            return self::noSuchIcon();
        }

        $this->iconCacheStore->storeBody($key, $answer['body'], $expected);

        return self::icon($answer['body'], $expected);
    }

    /**
     * One catalog GET, or null when it did not answer with a body.
     *
     * `secure_transport` pins the scheme, so a catalog that redirects to plain HTTP is
     * refused rather than followed, and `max_bytes` abandons a body past
     * {@see SettingsRegistry::ICON_PROXY_MAX_BYTES}, which bounds what one request makes
     * this process hold.
     *
     * The two timeouts are different lengths because they bound different failures. A
     * catalog that is reachable at all accepts a connection in well under a second, so
     * the connect timeout is the one an install with no outbound network waits out, once
     * per icon, and it is short. The total stays long enough for a slow answer.
     *
     * A transfer that produced no status and failed with a number
     * {@see CurlErrno::meansUnreached()} accepts is the host rather than the icon, and it
     * raises the marker the next fetch reads.
     * Anything else is the host answering: a 404, a body of the wrong type, a body past
     * the cap and a timeout partway through one all record an answer, and whether that
     * answer holds an icon is the caller's question and is remembered per icon.
     *
     * @return array{body: string, content_type: string}|null
     */
    private function fetch(string $upstream): ?array
    {
        $answer = $this->httpClient->get($upstream, [], [
            'connect_timeout'  => SettingsRegistry::ICON_PROXY_CONNECT_TIMEOUT_SECONDS,
            'timeout'          => SettingsRegistry::ICON_PROXY_TIMEOUT_SECONDS,
            'max_bytes'        => SettingsRegistry::ICON_PROXY_MAX_BYTES,
            'secure_transport' => true,
            'public_catalog'   => true,
            'follow_location'  => false,
        ]);

        $host = self::hostOf($upstream);
        if ($host !== '') {
            if (self::wasNeverReached($answer)) {
                $this->iconCacheStore->markHostDown($host);
            } else {
                $this->iconCacheStore->markHostAnswered($host);
            }
        }

        $error = $answer['error'] ?? null;
        if (is_string($error) && $error !== '') {
            // No line here. {@see HttpClient} already logged the transfer, with the error
            // text and the address, and a second copy of it says nothing more.
            return null;
        }

        $ok = (bool) ($answer['ok'] ?? false);
        $status = (int) ($answer['status'] ?? 0);
        $body = is_string($answer['body'] ?? null) ? $answer['body'] : '';
        if (!$ok || $status !== 200 || $body === '') {
            $this->logger->debug(
                'Icon catalog answered ' . $status . ' for ' . $upstream,
                LogCategory::forClass(self::class),
            );

            return null;
        }

        $contentType = is_string($answer['content_type'] ?? null) ? strtolower($answer['content_type']) : '';

        return ['body' => $body, 'content_type' => $contentType];
    }

    /**
     * Whether a transfer never reached the catalog at all.
     *
     * Two things have to agree, because either alone admits a case that is not an outage.
     * A status means headers came back, so the host answered whatever happened next, and
     * the error number distinguishes a connect that never completed from a transfer this
     * app itself abandoned. A body stopped by the byte cap carries a 200 and
     * `CURLE_ABORTED_BY_CALLBACK`, and is a miss for that icon and nothing more.
     *
     * @param HttpResponse $answer
     */
    private static function wasNeverReached(array $answer): bool
    {
        if ($answer['status'] !== 0) {
            return false;
        }

        return CurlErrno::meansUnreached($answer['errno']);
    }

    /**
     * A claim to ask the catalog now, or null when this request does not ask it.
     *
     * A catalog that answered within {@see SettingsRegistry::ICON_PROXY_HOST_ANSWERING_TTL_SECONDS}
     * is asked by every request at once, which is the ordinary page of icons. Any other is
     * asked by one request at a time. A host that drops packets holds each request that
     * connects to it for the whole connect timeout, and a worker pool of two that waits on
     * two icons has nothing left for the page.
     *
     * A refused request waits for the holder's answer until
     * {@see SettingsRegistry::ICON_PROXY_PROBE_WAIT_MILLISECONDS} after the holder took the
     * claim, so a reachable catalog still serves every icon on the page. It does not wait
     * when the catalog was down when last asked, because the holder is most likely
     * confirming that. The bound is read on {@see MonotonicClock}, whose production reading
     * shares the origin of the holder's `hrtime()` stamp.
     *
     * Null tells the caller to answer from the markers, which say whether the holder found
     * the catalog down or has not said yet.
     *
     * @phpstan-impure
     */
    private function turnFor(string $upstream): ?IconHostProbe
    {
        $host = self::hostOf($upstream);
        if ($host === '') {
            return IconHostProbe::free();
        }

        $deadline = null;
        while (true) {
            if ($this->iconCacheStore->isHostAnswering($host, SettingsRegistry::ICON_PROXY_HOST_ANSWERING_TTL_SECONDS)) {
                return IconHostProbe::free();
            }
            if ($this->catalogIsDown($upstream)) {
                return null;
            }

            $probe = $this->iconCacheStore->claimHostProbe($host);
            if (!$probe->isHeldElsewhere()) {
                return $probe;
            }
            if ($this->iconCacheStore->wasHostDownWhenLastAsked($host)) {
                return null;
            }

            $deadline ??= $probe->heldElsewhereSince() / 1e9 + SettingsRegistry::ICON_PROXY_PROBE_WAIT_MILLISECONDS / 1000;
            if ($this->clock->now() >= $deadline) {
                return null;
            }
            usleep(SettingsRegistry::ICON_PROXY_PROBE_POLL_MILLISECONDS * 1000);
        }
    }

    /**
     * Whether the catalog this address names failed to answer recently.
     *
     * It is read from disk on every fetch rather than held on this object, because
     * FrankenPHP keeps a worker alive across requests and a value latched here would be
     * one worker's opinion. The marker is a file, so the workers share it.
     *
     * It is impure for that reason, and the tag is load-bearing: a fetch raises the
     * marker, so the answer before a fetch and the answer after it are different
     * questions and the second must not be folded into the first.
     *
     * @phpstan-impure
     */
    private function catalogIsDown(string $upstream): bool
    {
        $host = self::hostOf($upstream);

        return $host !== '' && $this->iconCacheStore->isHostDown(
            $host,
            SettingsRegistry::ICON_PROXY_HOST_DOWN_TTL_SECONDS,
        );
    }

    /**
     * Stamps a search answer with the catalog's current state.
     *
     * @phpstan-impure
     */
    private function withCatalogState(Response $response, string $upstream): Response
    {
        return $response->withHeader(
            self::CATALOG_HEADER,
            $this->catalogIsDown($upstream) ? 'unreachable' : 'reachable',
        );
    }

    /** The host of an address {@see IconProxyUrls} built, which always has one. */
    private static function hostOf(string $upstream): string
    {
        $host = parse_url($upstream, PHP_URL_HOST);

        return is_string($host) ? $host : '';
    }

    /** Whether a catalog's answer parses, so a broken body is never cached as a good one. */
    private static function isJson(string $body): bool
    {
        return json_validate($body, 32);
    }

    /**
     * One icon, with the policy that keeps an SVG from being a document on this origin.
     *
     * An SVG is a document format, and a browser that navigates to one runs the script
     * inside it in the origin that served it. These bytes come from a third party and are
     * served from `'self'`, so without {@see ResponseHeaderPolicy::CONTENT_CSP} a catalog
     * that answered with a scripted SVG would have a cross-site scripting hole in this app,
     * reachable by opening the icon's own address. It costs nothing where an icon is
     * actually used: a policy on an image is not consulted when that image is loaded into
     * an `<img>` or a CSS mask, and an SVG loaded as an image may not run script or fetch
     * anything in the first place.
     */
    private static function icon(string $body, string $contentType): Response
    {
        return new Response($body, 200, [
            'Content-Type' => $contentType,
            // Private, because the answer is only reachable with a session, and long,
            // because a catalog name addresses one drawing for good.
            'Cache-Control'           => 'private, max-age=' . SettingsRegistry::ICON_PROXY_CACHE_TTL_SECONDS . ', immutable',
            // Set here as well as by the kernel, so an icon read outside it carries the policy too.
            ResponseHeaderPolicy::CSP_HEADER => ResponseHeaderPolicy::CONTENT_CSP,
        ]);
    }

    /**
     * The catalog has no icon under that name.
     *
     * The 404 is cacheable for the same reason the miss is stored: the name is in a style
     * rule or an extension map and renders on every row until somebody edits it.
     */
    private static function noSuchIcon(): Response
    {
        return new Response('No such icon.', 404, [
            'Content-Type'  => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'private, max-age=' . SettingsRegistry::ICON_PROXY_MISS_CACHE_TTL_SECONDS,
        ]);
    }

    /**
     * The catalog answered nothing recently, so this request did not ask it either.
     *
     * Nothing is recorded about the icon, and the 404 is cacheable only for as long as
     * the marker stands, so every icon on the page returns on its own once the network
     * does rather than waiting out a remembered miss.
     */
    private static function catalogUnreachable(): Response
    {
        return new Response('Icon catalog unreachable.', 404, [
            'Content-Type'  => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'private, max-age=' . SettingsRegistry::ICON_PROXY_HOST_DOWN_TTL_SECONDS,
            // The same header the search carries, because this is the answer the picker
            // probes when its results came from the cache and asked nobody.
            self::CATALOG_HEADER => 'unreachable',
        ]);
    }

    /**
     * Another request asked the catalog first and has had no answer in time.
     *
     * It reads as {@see catalogUnreachable()}, because a reachable catalog would have
     * answered by now. It is never cached, because no marker stands behind it yet, so the
     * next request for the icon asks again.
     */
    private static function catalogUnanswered(): Response
    {
        return new Response('Icon catalog unreachable.', 404, [
            'Content-Type'       => 'text/plain; charset=UTF-8',
            'Cache-Control'      => 'no-store',
            self::CATALOG_HEADER => 'unreachable',
        ]);
    }

    /** The request did not name a catalog icon, so no catalog was asked. */
    private static function notAnIcon(): Response
    {
        return new Response('Not an icon name.', 400, [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }
}
