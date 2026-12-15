<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Artwork;

use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Tmdb\TmdbModule;
use App\ImageCache\ArtworkCacheStore;
use App\Library\Artwork\CachedTitleArtwork;
use App\Library\Artwork\TitlePosterSaver;
use App\MetadataProvider\MetadataProviderImageKeys;
use Tests\Support\Artwork\ArtworkTest;
use Tests\Support\Artwork\TinyImages;

/** Pins which poster a fetched title saves ahead of the pages, and that a saved one asks nothing. */
final class TitlePosterSaverTest extends ArtworkTest
{
    private ArtworkCacheStore $store;
    private TitlePosterSaver $saver;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($this->root);
        $this->store = new ArtworkCacheStore($config, $this->logger);
        $this->saver = new TitlePosterSaver($this->facts, new CachedTitleArtwork($this->logger, $this->resolver, $this->store));
        $this->seedTitle();
        $this->response = static fn(string $url): array => self::http(200, TinyImages::jpeg(str_contains($url, 'tmdb') ? 7 : 3), 'image/jpeg');
    }

    /** A title only a metadata provider gives a poster for saves the provider's poster. */
    public function testATitleFetchedFromAProviderSavesItsPoster(): void
    {
        $this->tmdb();

        self::assertSame([1], $this->saver->save([1], static fn(): bool => false));

        self::assertSame(['https://image.tmdb.org/t/p/w500/one.jpg'], $this->requests);
        self::assertSame(TinyImages::jpeg(7), $this->store->read(MetadataProviderImageKeys::TITLE_PREFIX . '1_poster')?->image?->body);
    }

    /** A title Sonarr gives a poster for saves Sonarr's, and never asks the provider. */
    public function testATitleAMediaManagerHoldsSavesThatPosterAndNeverTheProviders(): void
    {
        $this->tmdb();
        $this->link('sonarr');

        $this->saver->save([1], static fn(): bool => false);

        self::assertNotSame([], $this->requests);
        foreach ($this->requests as $url) {
            self::assertStringStartsWith('http://sonarr.test/', $url);
        }
        self::assertSame(TinyImages::jpeg(3), $this->store->read('v' . CachedTitleArtwork::SOURCE_POLICY_VERSION . '_1_poster')?->image?->body);
        self::assertNull($this->store->read(MetadataProviderImageKeys::TITLE_PREFIX . '1_poster'));
    }

    /** A title a media server gives a poster for saves that one too. */
    public function testATitleAMediaServerHoldsSavesThatPoster(): void
    {
        $this->tmdb();
        $this->link('emby', 2);
        $this->response = static fn(string $url): array => ['headers' => ['etag' => '"a"']] + self::http(200, TinyImages::jpeg(str_contains($url, 'tmdb') ? 7 : 4), 'image/jpeg');

        $this->saver->save([1], static fn(): bool => false);

        self::assertSame(TinyImages::jpeg(4), $this->store->read('v' . CachedTitleArtwork::SOURCE_POLICY_VERSION . '_1_poster')?->image?->body);
        self::assertNull($this->store->read(MetadataProviderImageKeys::TITLE_PREFIX . '1_poster'));
    }

    /** A poster the cache holds and that is still current is not fetched again. */
    public function testAPosterAlreadySavedIsNotFetchedAgain(): void
    {
        $this->tmdb();
        $this->link('radarr', 3);
        $this->saver->save([1], static fn(): bool => false);
        $asked = count($this->requests);

        $this->saver->save([1], static fn(): bool => false);

        self::assertGreaterThan(0, $asked);
        self::assertCount($asked, $this->requests);
    }

    /** A title no source holds a poster for asks nothing, and the saver moves past it. */
    public function testATitleWithoutAPosterAsksNothing(): void
    {
        self::assertSame([1], $this->saver->save([1], static fn(): bool => false));
        self::assertSame([], $this->requests);
    }

    /** A saver that is out of time reaches no further title. */
    public function testItStopsOnceOutOfTime(): void
    {
        $this->tmdb();

        self::assertSame([], $this->saver->save([1], static fn(): bool => true));
        self::assertSame([], $this->requests);
    }

    private function tmdb(): void
    {
        $this->connections['tmdb'] = new Connection('tmdb', 'TMDB', TmdbModule::TYPE, true, '', 443, true, '', 'aaaa.bbbb.cccc', '');
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, type) VALUES (5, 'tmdb', 'themoviedb')"));
        self::assertTrue($this->db->exec("INSERT INTO metadataprovider_titles VALUES (1, 5, '/one.jpg', NULL, NULL, 1, '2026-11-13 12:00:00')"));
    }
}
