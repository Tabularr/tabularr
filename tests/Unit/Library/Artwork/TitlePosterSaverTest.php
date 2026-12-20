<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Artwork;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Tmdb\TmdbModule;
use App\ImageCache\ArtworkCacheStore;
use App\Library\Artwork\ArtworkFrom;
use App\Library\Artwork\CachedTitleArtwork;
use App\Library\Artwork\PosterSave;
use App\Library\Artwork\PosterSaveOutcome;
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

        self::assertSame([1], $this->saver->waiting([1]));
        self::assertSame(PosterSaveOutcome::Saved, $this->save()->outcome);

        self::assertSame(['https://image.tmdb.org/t/p/w500/one.jpg'], $this->requests);
        self::assertSame(TinyImages::jpeg(7), $this->store->read(MetadataProviderImageKeys::TITLE_PREFIX . '1_poster')?->image?->body);
    }

    /** A title Sonarr gives a poster for saves Sonarr's, and never asks the provider. */
    public function testATitleAMediaManagerHoldsSavesThatPosterAndNeverTheProviders(): void
    {
        $this->tmdb();
        $this->link('sonarr');

        $this->save();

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

        $this->save();

        self::assertSame(TinyImages::jpeg(4), $this->store->read('v' . CachedTitleArtwork::SOURCE_POLICY_VERSION . '_1_poster')?->image?->body);
        self::assertNull($this->store->read(MetadataProviderImageKeys::TITLE_PREFIX . '1_poster'));
    }

    /** A poster the cache holds and that is still current is not fetched again. */
    public function testAPosterAlreadySavedIsNotFetchedAgain(): void
    {
        $this->tmdb();
        $this->link('radarr', 3);
        $this->save();
        $asked = count($this->requests);

        $this->save();

        self::assertGreaterThan(0, $asked);
        self::assertCount($asked, $this->requests);
    }

    /** A title no source holds a poster for is not waited for, and asks nothing. */
    public function testATitleWithoutAPosterAsksNothing(): void
    {
        self::assertSame([], $this->saver->waiting([1]));
        self::assertSame(PosterSaveOutcome::NoPoster, $this->save()->outcome);
        self::assertSame([], $this->requests);
    }

    /**
     * When Sonarr answers that it holds no poster, the route shows the provider's, so that one is
     * saved. When Sonarr does not answer, nothing is saved in its place, because it may hold one.
     */
    public function testTheProvidersPosterIsSavedOnlyWhenTheSourcesAnsweredNone(): void
    {
        $this->tmdb();
        $this->link('sonarr');
        $this->response = static fn(string $url): array => str_contains($url, 'tmdb') ? self::http(200, TinyImages::jpeg(7), 'image/jpeg') : self::http(503, '', 'text/plain');

        $down = $this->save();

        self::assertSame(PosterSaveOutcome::Unanswered, $down->outcome);
        self::assertSame(['connection_1' => false], $down->unanswered, 'It answered with an error, so it is not out of reach.');
        self::assertNull($this->store->read(MetadataProviderImageKeys::TITLE_PREFIX . '1_poster'));

        $this->store->deleteKeysUnder(['v' . CachedTitleArtwork::SOURCE_POLICY_VERSION . '_1_']);
        $this->response = static fn(string $url): array => str_contains($url, 'tmdb') ? self::http(200, TinyImages::jpeg(7), 'image/jpeg') : self::http(404, '', 'text/plain');

        self::assertSame(PosterSaveOutcome::Saved, $this->save()->outcome);
        self::assertSame(TinyImages::jpeg(7), $this->store->read(MetadataProviderImageKeys::TITLE_PREFIX . '1_poster')?->image?->body);
        self::assertSame([], $this->saver->waiting([1]));
    }

    /** A connection the caller found not answering is sent no request. */
    public function testAConnectionThatIsDownIsNotAsked(): void
    {
        $this->link('sonarr');
        $asked = [];

        $save = $this->saver->save(1, static function (int $connection, ArtworkFrom $source) use (&$asked): bool {
            $asked[] = [$connection, $source];

            return true;
        });

        self::assertSame(PosterSaveOutcome::Unanswered, $save->outcome);
        self::assertSame([[1, ArtworkFrom::Sources]], $asked);
        self::assertSame(1, $save->connection);
        self::assertSame([], $this->requests);
    }

    /** A poster the cache could not keep, as on a nearly full disk, is not counted as saved. */
    public function testAPosterTheCacheRefusesIsNotSaved(): void
    {
        $this->tmdb();
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($this->root);
        $full = new ArtworkCacheStore($config, $this->logger, static fn(string $directory): array => [1.0, 1_000_000_000_000.0]);
        $this->saver = new TitlePosterSaver($this->facts, new CachedTitleArtwork($this->logger, $this->resolver, $full));

        self::assertSame(PosterSaveOutcome::NotKept, $this->save()->outcome);
    }

    /**
     * An album only its own folder has a cover for saves that cover, and one whose media manager
     * answered that it has none does so too, as its card shows it.
     */
    public function testAnAlbumSavesTheCoverInItsFolderWhereNoOtherSourceHasOne(): void
    {
        $this->album();

        self::assertSame([1], $this->saver->waiting([1]));
        self::assertSame(PosterSaveOutcome::Saved, $this->save()->outcome);
        self::assertSame(TinyImages::jpeg(5), $this->store->read(CachedTitleArtwork::FOLDER_PREFIX . '1_poster')?->image?->body);
        self::assertSame([], $this->requests);
        self::assertSame([], $this->saver->waiting([1]));
    }

    public function testAnAlbumItsMediaManagerHasNoCoverForSavesTheCoverInItsFolder(): void
    {
        $this->album();
        $this->link('lidarr');
        $this->response = static fn(string $url): array => self::http(404, '', 'text/plain');

        self::assertSame(PosterSaveOutcome::Saved, $this->save()->outcome);

        self::assertNotSame([], $this->requests, 'Lidarr is asked first.');
        self::assertSame(TinyImages::jpeg(5), $this->store->read(CachedTitleArtwork::FOLDER_PREFIX . '1_poster')?->image?->body);
        self::assertSame([], $this->saver->waiting([1]));
    }

    /** Title 1 as an album whose folder holds its cover. */
    private function album(): void
    {
        self::assertTrue($this->db->exec("UPDATE media_titles SET kind = '" . MediaKind::Music->titleKind() . "' WHERE id = 1"));
        file_put_contents($this->seedAlbumFile(9, 'cover.jpg'), TinyImages::jpeg(5));
    }

    private function save(): PosterSave
    {
        return $this->saver->save(1, static fn(int $connection): bool => false);
    }

    private function tmdb(): void
    {
        $this->connections['tmdb'] = new Connection('tmdb', 'TMDB', TmdbModule::TYPE, true, '', 443, true, '', 'aaaa.bbbb.cccc', '');
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, type) VALUES (5, 'tmdb', 'themoviedb')"));
        self::assertTrue($this->db->exec("INSERT INTO metadataprovider_titles VALUES (1, 5, '/one.jpg', NULL, NULL, 1, '2026-11-13 12:00:00')"));
    }
}
