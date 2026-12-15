<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Artwork;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Utils\ResultHandler;
use App\ImageCache\ArtworkCacheStore;
use App\ImageCache\CoverImage;
use App\Library\Artwork\ArtworkFrom;
use App\Library\Artwork\CachedTitleArtwork;
use App\Library\Artwork\RefreshedTitlePictures;
use App\Library\Models\ArtworkKind;
use App\Library\ValueObjects\ScanGates;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Artwork\ArtworkTest;

/** Pins which titles' pictures a Get Latest run has asked about at their next look. */
final class RefreshedTitlePicturesTest extends ArtworkTest
{
    private CachedTitleArtwork $artwork;
    private RefreshedTitlePictures $pictures;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($this->root);
        $store = new ArtworkCacheStore($config, $this->logger);
        $this->artwork = new CachedTitleArtwork($this->logger, $this->resolver, $store);
        $this->pictures = new RefreshedTitlePictures($this->main, new SqliteRunnerFactory(), $this->logger, $this->artwork, new ResultHandler($this->logger));
        self::assertTrue($this->db->exec('DELETE FROM media_titles'));
        foreach ([1 => '/m/One', 2 => '/m/One More', 3 => '/m/Two', 4 => '/other/Two'] as $id => $path) {
            self::assertTrue($this->db->exec("INSERT INTO media_titles (id, title_path, kind) VALUES ({$id}, '{$path}', 'movie')"));
            $store->storeImage('v' . CachedTitleArtwork::SOURCE_POLICY_VERSION . '_' . $id . '_poster', new CoverImage('x', 'image/png'));
        }
    }

    /** @return iterable<string, array{string, list<string>, list<int>}> */
    public static function runs(): iterable
    {
        yield 'a title' => ['force-populate-servarr', ['/m/One'], [1]];
        yield 'a folder inside a title' => ['force-populate-servarr', ['/m/One/Season 01'], [1]];
        yield 'two titles' => ['force-populate-servarr', ['/m/One/', '/other/Two'], [1, 4]];
        yield 'a folder that holds titles' => ['force-populate-servarr', ['/m'], [1, 2, 3]];
        yield 'a media server' => [ScanGates::mediaServerPreset('plex'), ['/m/Two'], [3]];
        yield 'a plain scan' => ['scan', ['/m/One'], []];
        yield 'nothing' => ['force-populate-servarr', [''], []];
    }

    /**
     * @param list<string> $paths
     * @param list<int> $expected
     */
    #[DataProvider('runs')]
    public function testARunsTitlesAreAskedAboutAtTheirNextLook(string $preset, array $paths, array $expected): void
    {
        $this->pictures->askAgain(ScanGates::fromString($preset), $paths);
        clearstatcache();

        self::assertSame($expected, array_values(array_filter([1, 2, 3, 4], fn(int $id): bool => $this->artwork->version($id, ArtworkKind::Poster, ArtworkFrom::Sources, $this->resolver->origin($id)) === '')));
    }

    /** A run over more titles than a person looks at leaves each to its own time. */
    public function testARunOverALibraryLeavesThem(): void
    {
        $values = [];
        for ($id = 10; $id < 11 + SettingsRegistry::MEDIA_ARTWORK_ASK_TITLES_MAX; $id++) {
            $values[] = "({$id}, '/m/{$id}', 'movie')";
        }
        self::assertTrue($this->db->exec('INSERT INTO media_titles (id, title_path, kind) VALUES ' . implode(', ', $values)));

        $this->pictures->askAgain(ScanGates::fromString('force-populate-servarr'), ['/m']);
        clearstatcache();

        self::assertNotSame('', $this->artwork->version(1, ArtworkKind::Poster, ArtworkFrom::Sources, $this->resolver->origin(1)));
    }
}
