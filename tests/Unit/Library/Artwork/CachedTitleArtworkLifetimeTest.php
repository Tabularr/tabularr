<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Artwork;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Tmdb\TmdbModule;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\ImageCache\ArtworkAsk;
use App\ImageCache\ArtworkCacheStore;
use App\ImageCache\CoverImage;
use App\ImageCache\ImageBytes;
use App\ImageCache\PosterFetchLane;
use App\ImageCache\TitlesNewestFirst;
use App\Library\Artwork\ArtworkFrom;
use App\Library\Artwork\CachedTitleArtwork;
use App\Library\Models\ArtworkKind;
use App\MetadataProvider\MetadataProviderImageKeys;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Artwork\ArtworkTest;
use Tests\Support\Artwork\TinyImages;

/** Pins when a cached image is served, asked about, replaced, and dropped. */
final class CachedTitleArtworkLifetimeTest extends ArtworkTest
{
    private ArtworkCacheStore $store;
    private CachedTitleArtwork $artwork;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($this->root);
        $this->store = new ArtworkCacheStore($config, $this->logger);
        $this->artwork = new CachedTitleArtwork($this->logger, $this->resolver, $this->store);
        $this->seedTitle();
    }

    /** @return iterable<string, array{string, array<string, string>, string}> */
    public static function confirmingSources(): iterable
    {
        yield 'Sonarr by its date' => ['sonarr', ['last-modified' => 'Sat, 05 Sep 2026 17:59:12 GMT'], 'If-Modified-Since: Sat, 05 Sep 2026 17:59:12 GMT'];
        yield 'Jellyfin by its date' => ['jellyfin', ['last-modified' => 'Wed, 25 Nov 2026 12:09:28 GMT'], 'If-Modified-Since: Wed, 25 Nov 2026 12:09:28 GMT'];
        yield 'Emby by its tag' => ['emby', ['etag' => '"4835bafd"'], 'If-None-Match: "4835bafd"'];
    }

    /**
     * An image past its lifetime is asked about with the date or tag its source gave, and a 304
     * serves the held bytes and starts the lifetime again.
     *
     * @param array<string, string> $headers
     */
    #[DataProvider('confirmingSources')]
    public function testAnOldImageIsAskedAboutAndConfirmedWithoutItsBytes(string $type, array $headers, string $condition): void
    {
        $this->link($type);
        $this->response = static fn(string $url, array $sent): array => in_array($condition, $sent, true)
            ? ['headers' => []] + self::http(304)
            : ['headers' => $headers] + self::http(200, TinyImages::jpeg());

        self::assertSame(TinyImages::jpeg(), $this->artwork->image(1, ArtworkKind::Poster)?->body);
        $this->age(SettingsRegistry::MEDIA_ARTWORK_ASK_AGAIN_SECONDS - 100);
        $this->artwork->image(1, ArtworkKind::Poster);
        self::assertCount(1, $this->requests, 'A younger image is served without asking.');

        $this->age(SettingsRegistry::MEDIA_ARTWORK_ASK_AGAIN_SECONDS + 100);
        self::assertSame(TinyImages::jpeg(), $this->artwork->image(1, ArtworkKind::Poster)?->body);
        self::assertCount(2, $this->requests);
        self::assertContains($condition, $this->requestHeaders[1]);
        self::assertGreaterThan(0, (int) $this->store->versionOf($this->key()));
        $this->artwork->image(1, ArtworkKind::Poster);
        self::assertCount(2, $this->requests, 'A confirmed image is served for another lifetime.');
    }

    /** A source that answers with other bytes replaces the image. */
    public function testAChangedImageReplacesTheHeldOne(): void
    {
        $this->link('radarr');
        $this->response = static fn(string $url, array $sent): array => ['headers' => ['last-modified' => 'Sat, 05 Sep 2026 17:59:12 GMT']] + self::http(200, TinyImages::jpeg(count($sent) > 2 ? 9 : 1));

        $this->artwork->image(1, ArtworkKind::Poster);
        $this->age(SettingsRegistry::MEDIA_ARTWORK_ASK_AGAIN_SECONDS + 100);

        $asked = $this->artwork->image(1, ArtworkKind::Poster);
        $served = $this->artwork->image(1, ArtworkKind::Poster);
        self::assertSame([TinyImages::jpeg(9), TinyImages::jpeg(9)], [$asked?->body, $served?->body]);
    }

    /** Plex sends no date or tag, so the version in the item's thumb path says whether it changed. */
    public function testPlexIsAskedByTheVersionOfItsThumbAndResizesByThatPath(): void
    {
        $this->link('plex');
        $version = '1795608870';
        $this->response = static function (string $url) use (&$version): array {
            return str_contains($url, '/photo/')
                ? self::http(200, TinyImages::jpeg((int) substr($version, -1)))
                : self::http(200, (string) json_encode(['MediaContainer' => ['Metadata' => [['thumb' => '/library/metadata/50/thumb/' . $version]]]]));
        };

        $this->artwork->image(1, ArtworkKind::Poster);
        self::assertSame([
            'http://plex.test/library/metadata/50',
            'http://plex.test/photo/:/transcode?width=500&height=500&minSize=1&upscale=0&quality=90&url=%2Flibrary%2Fmetadata%2F50%2Fthumb%2F1795608870',
        ], $this->requests);

        $this->age(SettingsRegistry::MEDIA_ARTWORK_ASK_AGAIN_SECONDS + 100);
        $this->artwork->image(1, ArtworkKind::Poster);
        self::assertCount(3, $this->requests, 'The same version fetches no image.');

        $version = '1795608878';
        $this->age(SettingsRegistry::MEDIA_ARTWORK_ASK_AGAIN_SECONDS + 100);
        self::assertSame(TinyImages::jpeg(8), $this->artwork->image(1, ArtworkKind::Poster)?->body);
        self::assertCount(5, $this->requests);
    }

    /** A sync that saw Plex change the item has its image asked about at once. */
    public function testANewerDateOnTheServersItemAsksBeforeTheLifetimeEnds(): void
    {
        $this->link('emby');
        self::assertTrue($this->db->exec("UPDATE mediaserver_titles SET remote_updated_at = '2026-11-01 10:00:00'"));
        $this->response = static fn(string $url): array => ['headers' => ['etag' => '"a"']] + self::http(200, TinyImages::jpeg());
        $this->artwork->image(1, ArtworkKind::Poster);
        $this->artwork->image(1, ArtworkKind::Poster);
        self::assertCount(1, $this->requests);

        self::assertTrue($this->db->exec("UPDATE mediaserver_titles SET remote_updated_at = '2026-11-25 10:00:00'"));
        $this->artwork->image(1, ArtworkKind::Poster);
        $this->artwork->image(1, ArtworkKind::Poster);
        self::assertCount(2, $this->requests);
    }

    /** A title matched to another item of its source shows that item's image at once. */
    public function testANewMatchShowsItsOwnImageAtOnce(): void
    {
        $this->link('sonarr');
        $this->response = static fn(string $url): array => self::http(200, TinyImages::jpeg(str_contains($url, '/51/') ? 5 : 1));
        $this->artwork->image(1, ArtworkKind::Poster);
        self::assertTrue($this->db->exec("UPDATE mediamanager_titles SET remote_id = '51'"));

        self::assertSame(TinyImages::jpeg(5), $this->artwork->image(1, ArtworkKind::Poster)?->body);
    }

    /** An image whose source is off goes on being served, and is asked about an hour later. */
    public function testAnImageItsSourceDoesNotAnswerForIsServedAndAskedAboutAgainLater(): void
    {
        $this->link('sonarr');
        $this->artwork->image(1, ArtworkKind::Poster);
        $this->response = static fn(string $url): array => self::http(0);
        $this->age(SettingsRegistry::MEDIA_ARTWORK_ASK_AGAIN_SECONDS + 100);

        self::assertNotNull($this->artwork->image(1, ArtworkKind::Poster));
        $asked = count($this->requests);
        self::assertNotNull($this->artwork->image(1, ArtworkKind::Poster));
        self::assertCount($asked, $this->requests);
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning), 'A page asks quietly.');

        $this->age(SettingsRegistry::MEDIA_ARTWORK_ASK_AGAIN_SECONDS + 1);
        $this->artwork->image(1, ArtworkKind::Poster);
        self::assertGreaterThan($asked, count($this->requests));
    }

    /**
     * A first ask that no source answers, with no image held, is asked again an hour later, as a
     * held image whose source does not answer is, rather than kept as a miss for the miss's whole
     * lifetime. A provider whose image host timed out once on a lab guest otherwise left the
     * provider's address answering 404 for six hours after the host answered again.
     */
    #[DataProvider('unansweredSources')]
    public function testAFirstAskNoSourceAnswersIsAskedAgainAnHourLater(string $source): void
    {
        $key = $this->unanswering($source);
        $this->response = static fn(string $url): array => self::http(0);

        self::assertNull($this->poster($source));
        $asked = count($this->requests);
        self::assertGreaterThan(0, $asked);
        self::assertNull($this->poster($source));
        self::assertCount($asked, $this->requests, 'The failure is not asked about at every look.');

        $this->response = static fn(string $url): array => self::http(200, TinyImages::jpeg());
        $this->ageMiss($key, SettingsRegistry::MEDIA_ARTWORK_UNANSWERED_RETRY_SECONDS + 1);
        self::assertSame(TinyImages::jpeg(), $this->poster($source)?->body, 'An hour later the source is asked again.');
    }

    /** The title's poster from the source, a metadata provider or the media sources. */
    private function poster(string $source): ?CoverImage
    {
        return $source === 'provider' ? $this->artwork->providerImage(1, ArtworkKind::Poster) : $this->artwork->image(1, ArtworkKind::Poster);
    }

    /**
     * A source that answers that it holds no image keeps its miss for the miss's whole lifetime. A
     * metadata provider named the path it answered with, so its 404 is asked about again an hour
     * later, as a failure is.
     */
    public function testASourceThatAnswersItHoldsNoneKeepsItsMiss(): void
    {
        $key = $this->unanswering('sonarr');
        $this->response = static fn(string $url): array => self::http(404);

        self::assertNull($this->artwork->image(1, ArtworkKind::Poster));
        $asked = count($this->requests);
        $this->ageMiss($key, SettingsRegistry::MEDIA_ARTWORK_UNANSWERED_RETRY_SECONDS + 1);
        self::assertNull($this->artwork->image(1, ArtworkKind::Poster));
        self::assertCount($asked, $this->requests);
    }

    /** @return iterable<string, array{string}> */
    public static function unansweredSources(): iterable
    {
        yield 'a metadata provider' => ['provider'];
        yield 'Sonarr' => ['sonarr'];
    }

    /** Links the title to the source and gives the key its image is cached under. */
    private function unanswering(string $source): string
    {
        if ($source !== 'provider') {
            $this->link($source);

            return $this->key();
        }
        $this->connections['tmdb'] = new Connection('tmdb', 'TMDB', TmdbModule::TYPE, true, '', 443, true, '', 'aaaa.bbbb.cccc', '');
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, type) VALUES (5, 'tmdb', 'themoviedb')"));
        self::assertTrue($this->db->exec("INSERT INTO metadataprovider_titles VALUES (1, 5, '/one.jpg', NULL, NULL, 1, '2026-11-13 12:00:00')"));

        return MetadataProviderImageKeys::TITLE_PREFIX . '1_poster';
    }

    /** Moves the key's miss the seconds into the past, as that much time passing would. */
    private function ageMiss(string $key, int $seconds): void
    {
        $path = $this->root . '/cache/artwork/' . $key . '.miss';
        self::assertFileExists($path);
        $mtime = filemtime($path);
        self::assertIsInt($mtime);
        self::assertTrue(touch($path, $mtime - $seconds));
        clearstatcache();
    }

    /** An image its source says is gone goes. */
    public function testAnImageItsSourceNoLongerHasGoes(): void
    {
        $this->link('sonarr');
        $this->artwork->image(1, ArtworkKind::Poster);
        $this->response = static fn(string $url): array => self::http(404);
        $this->age(SettingsRegistry::MEDIA_ARTWORK_ASK_AGAIN_SECONDS + 100);

        self::assertNull($this->artwork->image(1, ArtworkKind::Poster));
    }

    /**
     * A provider's image is served 179 days and never confirmed, so it is gone before the 180 days
     * a provider allows. Another path of the provider's shows at once.
     */
    public function testAProvidersImageIsNeverServedPastItsLimitAndFollowsItsPath(): void
    {
        $this->connections['tmdb'] = new Connection('tmdb', 'TMDB', TmdbModule::TYPE, true, '', 443, true, '', 'aaaa.bbbb.cccc', '');
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, type) VALUES (5, 'tmdb', 'themoviedb')"));
        self::assertTrue($this->db->exec("INSERT INTO metadataprovider_titles VALUES (1, 5, '/one.jpg', NULL, NULL, 1, '2026-11-13 12:00:00')"));
        $key = MetadataProviderImageKeys::TITLE_PREFIX . '1_poster';

        $this->artwork->providerImage(1, ArtworkKind::Poster);
        $this->age(178 * 86_400, $key);
        $this->artwork->providerImage(1, ArtworkKind::Poster);
        self::assertCount(1, $this->requests);
        self::assertNull($this->store->held($key), 'A provider\'s image is never held to be asked about.');

        $this->age(179 * 86_400 + 1, $key);
        self::assertNull($this->store->read($key));
        $this->artwork->providerImage(1, ArtworkKind::Poster);
        self::assertCount(2, $this->requests);

        self::assertTrue($this->db->exec("UPDATE metadataprovider_titles SET poster_path = '/two.jpg'"));
        $this->artwork->providerImage(1, ArtworkKind::Poster);
        self::assertSame('https://image.tmdb.org/t/p/w500/two.jpg', $this->requests[2] ?? '');
    }

    /** A poster wider than 500 px is written at 500 px where that is smaller, and any other is kept as it came. */
    public function testAWidePosterIsWrittenSmaller(): void
    {
        $this->link('lidarr');
        $large = self::noise(680, 1000, 100);
        $this->response = static fn(string $url): array => ['headers' => ['etag' => '"x"']] + self::http(200, $large);
        $written = $this->artwork->image(1, ArtworkKind::Poster);
        self::assertNotNull($written);
        $read = ImageBytes::inspect($written->body);
        self::assertSame([500, 735], [$read->width, $read->height]);
        self::assertLessThan(strlen($large), strlen($written->body));
        self::assertNotNull($written->validator, 'It can still be asked about.');

        $small = self::noise(600, 900, 20);
        $this->response = static fn(string $url): array => self::http(200, $small);
        $this->artwork->forget([1]);
        self::assertSame($small, $this->artwork->image(1, ArtworkKind::Poster)?->body, 'Writing it again would make it larger.');

        $narrow = self::noise(500, 735, 100);
        $this->response = static fn(string $url): array => self::http(200, $narrow);
        $this->artwork->forget([1]);
        self::assertSame($narrow, $this->artwork->image(1, ArtworkKind::Poster)?->body);
    }

    /** Past its limit the cache drops the images looked at longest ago, and a look is recorded. */
    public function testTheLimitDropsTheImagesLookedAtLongestAgo(): void
    {
        foreach (['old', 'looked', 'new'] as $index => $key) {
            $this->store->storeImage($key, new CoverImage(str_repeat((string) $index, 1000), 'image/png'));
            touch($this->path($key), time() - 5 * 86_400, time() - (10 - $index) * 86_400);
        }
        clearstatcache();
        self::assertSame(str_repeat('1', 1000), $this->store->read('looked')?->image?->body);
        touch($this->path('new'), time() - 5 * 86_400, time() - 5 * 86_400);
        clearstatcache();
        self::assertSame(0, $this->store->enforceLimit(10_000));

        self::assertSame(1, $this->store->enforceLimit(2_600));
        self::assertFileDoesNotExist($this->path('old'));
        self::assertSame(1, $this->store->enforceLimit(1_300));
        self::assertFileDoesNotExist($this->path('new'));
        self::assertFileExists($this->path('looked'));
    }

    /**
     * A poster saved ahead of the pages counts as never looked at, so a trim drops it before an image
     * a person looked at longest ago, until a page shows it. Naming its address for a page is no look.
     */
    public function testATrimDropsANeverOpenedPosterBeforeAViewedOne(): void
    {
        $this->store->storeImage('viewed', new CoverImage(str_repeat('v', 1000), 'image/png'));
        touch($this->path('viewed'), time() - 170 * 86_400, time() - 170 * 86_400);
        foreach (['saved', 'opened'] as $key) {
            $this->store->storeImage($key, new CoverImage(str_repeat('s', 1000), 'image/png'), 'item', neverOpened: true);
        }
        clearstatcache();
        self::assertNotNull($this->store->versionOf('saved', '', static fn(): string => 'item'));
        self::assertNotNull($this->store->read('opened', static fn(): string => 'item'));
        clearstatcache();
        self::assertLessThan(time() - 3650 * 86_400, fileatime($this->path('saved')));
        self::assertGreaterThan(time() - 60, fileatime($this->path('opened')));

        self::assertSame(1, $this->store->enforceLimit(2_600));
        self::assertFileDoesNotExist($this->path('saved'));
        self::assertFileExists($this->path('viewed'));
        self::assertFileExists($this->path('opened'));
    }

    /**
     * The posters nobody opened all carry one time, so a trim reads how new their titles are and drops
     * the oldest title's first, from whichever source each poster is. An image of a title that is
     * gone goes before them all, and the newest title's poster goes last. All of them are older than the
     * newest titles, whose unopened posters a trim keeps.
     */
    public function testATrimDropsTheNeverOpenedPosterOfTheOldestTitleFirst(): void
    {
        $posters = ['provider_11_poster', 'v4_12_poster', 'folder_13_poster', 'provider_14_poster', 'provider_99_poster'];
        $left = function (bool $knowsAges) use ($posters): array {
            $titles = self::createStub(TitlesNewestFirst::class);
            // The titles that keep their posters are newer than all of these.
            $newer = range(1001, 1000 + SettingsRegistry::SAVE_POSTERS_ALWAYS_TITLES);
            $titles->method('newestFirst')->willReturn($knowsAges ? Result::successWithArray([...$newer, 11, 13, 14, 12]) : Result::databaseFailure('locked'));
            $config = self::createStub(Config::class);
            $config->method('getDataDir')->willReturn($this->root);
            $store = new ArtworkCacheStore($config, $this->logger, titles: $titles);
            $left = [];
            foreach ($posters as $key) {
                $store->storeImage($key, new CoverImage(str_repeat('s', 1000), 'image/png'), neverOpened: true);
            }
            for ($limit = 5_000; $limit > 1_000; $limit -= 1_000) {
                self::assertSame(1, $store->enforceLimit($limit));
                $left[] = implode(' ', array_map(static fn(string $key): string => explode('_', $key)[1], array_filter($posters, fn(string $key): bool => is_file($this->path($key)))));
            }

            return $left;
        };

        self::assertSame(['11 12 13 14', '11 13 14', '11 13', '11'], $left(true));
        // Without the ages, a title with a lower id counts as older.
        self::assertSame(['12 13 14 99', '13 14 99', '14 99', '99'], $left(false));
    }

    /**
     * A trim never drops the poster of one of the newest titles while nobody opened it, whatever source
     * it is from, and drops the pictures looked at longest ago in its place, down to the size a trim
     * leaves. The poster of such a title that a person opened has its place among the pictures looked
     * at, and the title after the last of the newest has no such protection. When the ages of the titles
     * cannot be read, the trim frees its room from every unopened poster.
     */
    public function testATrimKeepsTheUnopenedPostersOfTheNewestTitles(): void
    {
        $ages = range(1, SettingsRegistry::SAVE_POSTERS_ALWAYS_TITLES + 1);
        $last = SettingsRegistry::SAVE_POSTERS_ALWAYS_TITLES;
        $unopened = ['v4_1_poster', 'provider_2_poster', 'folder_' . $last . '_poster', 'v4_' . ($last + 1) . '_poster'];
        $viewed = ['v4_3_poster', 'v4_3_fanart', 'person_7', 'v4_4_poster'];
        $left = function (bool $knowsAges) use ($ages, $unopened, $viewed): array {
            $titles = self::createStub(TitlesNewestFirst::class);
            $titles->method('newestFirst')->willReturn($knowsAges ? Result::successWithArray($ages) : Result::databaseFailure('locked'));
            $config = self::createStub(Config::class);
            $config->method('getDataDir')->willReturn($this->root);
            $store = new ArtworkCacheStore($config, $this->logger, titles: $titles);
            foreach ($unopened as $key) {
                $store->storeImage($key, new CoverImage(str_repeat('s', 1000), 'image/png'), neverOpened: true);
            }
            foreach ($viewed as $index => $key) {
                $store->storeImage($key, new CoverImage(str_repeat('v', 1000), 'image/png'));
                touch($this->path($key), time() - 100, time() - (10 - $index) * 86_400);
            }
            clearstatcache();

            // Each image takes 1,013 bytes, so the five that fit in the 5,670 a trim leaves stay.
            self::assertSame(3, $store->enforceLimit(6_300));
            $total = array_sum(array_map(fn(string $key): int => (int) @filesize($this->path($key)), [...$unopened, ...$viewed]));
            self::assertLessThanOrEqual(5_670, $total);

            return array_values(array_filter([...$unopened, ...$viewed], fn(string $key): bool => is_file($this->path($key))));
        };

        self::assertSame(['v4_1_poster', 'provider_2_poster', 'folder_' . $last . '_poster', 'person_7', 'v4_4_poster'], $left(true));
        self::assertSame(['v4_' . ($last + 1) . '_poster', ...$viewed], $left(false), 'Without the ages, a title with a lower id counts as older.');
    }

    /** A page has the held image at once, and its source is asked once the page has it. */
    public function testAHeldImageIsShownAtOnceAndItsSourceAskedAfter(): void
    {
        $this->link('radarr');
        $picture = 1;
        $this->response = static function (string $url) use (&$picture): array {
            return self::http(200, TinyImages::jpeg($picture));
        };
        $this->artwork->image(1, ArtworkKind::Poster);
        $picture = 9;
        $this->age(SettingsRegistry::MEDIA_ARTWORK_ASK_AGAIN_SECONDS + 100);

        $ask = $this->ask();
        self::assertSame(TinyImages::jpeg(1), $this->artwork->image(1, ArtworkKind::Poster, $ask)?->body);
        self::assertCount(1, $this->requests, 'Nothing was asked yet.');
        self::assertSame(TinyImages::jpeg(1), $this->artwork->poster(1)?->body, 'A message never waits for the answer.');
        self::assertCount(1, $this->requests);
        self::askNow($ask);
        self::assertCount(2, $this->requests);
        self::assertSame(TinyImages::jpeg(9), $this->artwork->image(1, ArtworkKind::Poster, $this->ask())?->body);

        self::askNow($ask);
        self::assertCount(2, $this->requests, 'A question another request already asked is not asked again.');
    }

    /** A question waits for the next look while another request asks a source. */
    public function testAQuestionIsLeftWhileAnotherRequestAsks(): void
    {
        $this->link('radarr');
        $this->artwork->image(1, ArtworkKind::Poster);
        $this->age(SettingsRegistry::MEDIA_ARTWORK_ASK_AGAIN_SECONDS + 100);
        $other = $this->lane()->take();
        $ask = $this->ask();
        self::assertNotNull($this->artwork->image(1, ArtworkKind::Poster, $ask));
        self::askNow($ask);
        self::assertCount(1, $this->requests);

        self::assertIsResource($other);
        $this->lane()->leave($other);
        self::askNow($ask);
        self::assertGreaterThan(1, count($this->requests));
    }

    /** A date of its item that moved shows the held image at once, and another item's image is waited for. */
    public function testAnotherItemsImageIsNeverShownInItsPlace(): void
    {
        $this->link('emby');
        $this->response = static fn(string $url): array => self::http(200, TinyImages::jpeg(str_contains($url, '/51/') ? 5 : 1));
        $this->artwork->image(1, ArtworkKind::Poster);
        self::assertTrue($this->db->exec("UPDATE mediaserver_titles SET remote_updated_at = '2026-11-25 10:00:00'"));
        self::assertSame(TinyImages::jpeg(1), $this->artwork->image(1, ArtworkKind::Poster, $this->ask())?->body);
        self::assertCount(1, $this->requests);

        self::assertTrue($this->db->exec("UPDATE mediaserver_titles SET remote_id = '51'"));
        $other = $this->lane()->take();
        $refused = $this->ask(waits: false);
        self::assertNull($this->artwork->image(1, ArtworkKind::Poster, $refused));
        self::assertTrue($refused->wasRefused());
        self::assertIsResource($other);
        $this->lane()->leave($other);
        $free = $this->ask(waits: false);
        self::assertSame(TinyImages::jpeg(5), $this->artwork->image(1, ArtworkKind::Poster, $free)?->body);
        self::assertFalse($free->wasRefused());
        self::assertNotNull($this->lane()->take(), 'The lane is free again.');
    }

    /** A Get Latest has a title's images and misses asked about at their next look, once each. */
    public function testAMarkedTitlesImagesAreAskedAboutAtTheNextLook(): void
    {
        $this->link('radarr');
        $this->artwork->image(1, ArtworkKind::Poster);
        $this->age(1_000);
        self::assertGreaterThan(0, (int) $this->artwork->version(1, ArtworkKind::Poster, ArtworkFrom::Sources, $this->resolver->origin(1)));
        $this->artwork->askAgain([1, 2]);
        self::assertTrue(touch($this->root . '/cache/artwork/v' . CachedTitleArtwork::SOURCE_POLICY_VERSION . '_1.due', time() - 500));
        clearstatcache();
        self::assertSame('', $this->artwork->version(1, ArtworkKind::Poster, ArtworkFrom::Sources, $this->resolver->origin(1)));

        $this->response = static fn(string $url): array => self::http(0);
        $ask = $this->ask();
        self::assertNotNull($this->artwork->image(1, ArtworkKind::Poster, $ask));
        self::askNow($ask);
        $asked = count($this->requests);
        self::assertGreaterThan(1, $asked);
        clearstatcache();
        $again = $this->ask();
        self::assertNotNull($this->artwork->image(1, ArtworkKind::Poster, $again));
        self::assertNull($again->later(), 'A source that did not answer is asked again in an hour.');

        $this->store->storeMiss('miss');
        self::assertTrue(touch($this->root . '/cache/artwork/miss.miss', time() - 100));
        self::assertTrue($this->store->read('miss')?->isMiss());
        $this->store->markDue(['title']);
        clearstatcache();
        self::assertNull($this->store->read('miss', dueKey: 'title'), 'A poster added since shows too.');
    }

    /** A disk nearly full takes no image that makes the cache larger, and the old one goes. */
    public function testTheCacheNeverGrowsOntoADiskNearlyFull(): void
    {
        $free = 100.0 * 1024 ** 3;
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($this->root);
        $store = new ArtworkCacheStore($config, $this->logger, static function () use (&$free): array {
            return [$free, 1000.0 * 1024 ** 3];
        });
        $store->storeImage('a', new CoverImage('1234567890', 'image/png'));
        $free = (float) SettingsRegistry::MEDIA_ARTWORK_MIN_FREE_BYTES - 1;
        $store->storeImage('b', new CoverImage('1', 'image/png'));
        $store->storeImage('a', new CoverImage('123', 'image/png'));
        self::assertNull($store->read('b'));
        self::assertSame('123', $store->read('a')?->image?->body, 'A smaller one takes its place.');
        $store->storeImage('a', new CoverImage('1234567890', 'image/png'));
        self::assertNull($store->held('a'));
    }

    /** A disk of less than 50 GB keeps a tenth of itself free. */
    public function testASmallDiskKeepsATenthFree(): void
    {
        $free = 3.0 * 1024 ** 3;
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($this->root);
        $store = new ArtworkCacheStore($config, $this->logger, static function () use (&$free): array {
            return [$free, 20.0 * 1024 ** 3];
        });
        $store->storeImage('a', new CoverImage('1', 'image/png'));
        self::assertNotNull($store->read('a'));
        $free = 1.9 * 1024 ** 3;
        $store->storeImage('b', new CoverImage('1', 'image/png'));
        self::assertNull($store->read('b'));
    }

    private function lane(): PosterFetchLane
    {
        return new PosterFetchLane($this->root . '/lane.lock');
    }

    /** A title matched to another item is asked about at once, where its source had no poster before. */
    public function testAMissOfAnEarlierMatchIsAskedAgain(): void
    {
        $this->link('radarr', remoteId: '50');
        $this->response = static fn(string $url): array => self::http(404);
        self::assertNull($this->artwork->image(1, ArtworkKind::Poster));
        $this->relink('radarr', '51');
        $this->response = static fn(string $url): array => self::http(200, TinyImages::jpeg(3));

        self::assertSame(TinyImages::jpeg(3), $this->artwork->image(1, ArtworkKind::Poster)?->body);
    }

    /** The poster of an earlier match is never served for a new one, also while the source does not answer. */
    public function testAPosterOfAnEarlierMatchIsNotKeptWhileTheSourceIsDown(): void
    {
        $this->link('radarr', remoteId: '50');
        self::assertNotNull($this->artwork->image(1, ArtworkKind::Poster));
        $this->relink('radarr', '51');
        $this->response = static fn(string $url): array => self::http(0);

        self::assertNull($this->artwork->image(1, ArtworkKind::Poster, $this->ask()));
        self::assertNull($this->artwork->image(1, ArtworkKind::Poster));
        self::assertNull($this->artwork->version(1, ArtworkKind::Poster, ArtworkFrom::Sources, $this->resolver->origin(1)));
    }

    /** A card's address names the poster's item, so a browser never keeps the poster of an earlier match. */
    public function testACardsAddressChangesWithANewMatch(): void
    {
        $this->link('radarr', remoteId: '50');
        $this->artwork->image(1, ArtworkKind::Poster);
        $this->age(60);
        self::assertSame((string) filemtime($this->path($this->key())), $this->artwork->version(1, ArtworkKind::Poster, ArtworkFrom::Sources, $this->resolver->origin(1)));

        $this->relink('radarr', '51');

        self::assertNull($this->artwork->version(1, ArtworkKind::Poster, ArtworkFrom::Sources, $this->resolver->origin(1)), 'The poster of the new match is waited for.');
    }

    /** A season's poster and a miss of it name the title's item, as the title's poster does. */
    public function testASeasonMissOfAnEarlierMatchIsAskedAgain(): void
    {
        $key = 'v' . CachedTitleArtwork::SOURCE_POLICY_VERSION . '_1_s1_poster';
        self::assertNull($this->artwork->seasonImage(1, 1, false));
        $miss = $this->root . '/cache/artwork/' . $key . '.miss';
        self::assertFileExists($miss);
        $before = (string) file_get_contents($miss);

        $this->link('plex', remoteId: '70');
        self::assertNull($this->artwork->seasonImage(1, 1, false));
        clearstatcache();

        self::assertNotSame($before, (string) file_get_contents($miss), 'The season was asked again for the new match.');
    }

    /** Matches the title to another item of the same type. */
    private function relink(string $type, string $remoteId): void
    {
        self::assertTrue($this->db->exec('DELETE FROM mediamanager_titles') !== false);
        $this->link($type, remoteId: $remoteId);
    }

    private function ask(bool $waits = true): ArtworkAsk
    {
        return new ArtworkAsk($this->lane(), $waits);
    }

    private static function askNow(ArtworkAsk $ask): void
    {
        $later = $ask->later();
        self::assertNotNull($later);
        $later();
        clearstatcache();
    }

    /** A sweep keeps an image that can still be asked about, and drops one nobody looked at for 180 days. */
    public function testASweepKeepsWhatCanStillBeAskedAbout(): void
    {
        $this->store->storeImage('asked', new CoverImage('a', 'image/png'));
        $this->age(SettingsRegistry::MEDIA_ARTWORK_ASK_AGAIN_SECONDS + 100, 'asked');
        $this->store->storeImage('old', new CoverImage('b', 'image/png'));
        $this->age(SettingsRegistry::MEDIA_ARTWORK_KEEP_SECONDS + 100, 'old');
        $this->store->storeImage(MetadataProviderImageKeys::TITLE_PREFIX . '1_poster', new CoverImage('c', 'image/png'));
        $this->age(179 * 86_400 + 100, MetadataProviderImageKeys::TITLE_PREFIX . '1_poster');

        self::assertSame(2, $this->store->sweepExpired());
        self::assertSame('a', $this->store->held('asked')?->body);
    }

    private function key(): string
    {
        return 'v' . CachedTitleArtwork::SOURCE_POLICY_VERSION . '_1_poster';
    }

    private function path(string $key): string
    {
        return $this->root . '/cache/artwork/' . $key . '.cache';
    }

    private function age(int $seconds, ?string $key = null): void
    {
        self::assertTrue(touch($this->path($key ?? $this->key()), time() - $seconds));
        clearstatcache();
    }

    private static function noise(int $width, int $height, int $quality): string
    {
        self::assertGreaterThan(0, $width);
        self::assertGreaterThan(0, $height);
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        mt_srand(7);
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }
        ob_start();
        imagejpeg($image, null, $quality);

        return (string) ob_get_clean();
    }
}
