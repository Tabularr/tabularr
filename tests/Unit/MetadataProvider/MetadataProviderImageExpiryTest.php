<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\ImageCache\ArtworkCacheStore;
use App\Library\Identity\PeopleRepository;
use App\MetadataProvider\MetadataProviderImageExpiry;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The maintenance step that deletes a metadata provider's images, credits and the people only
 * those credits named, once they pass TMDB's six-month limit, for a disabled connection too.
 */
final class MetadataProviderImageExpiryTest extends LibraryMutationDatabaseTest
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-11-13 12:00:00';

    private string $cacheDir;

    private ArtworkCacheStore $cache;

    protected function setUp(): void
    {
        parent::setUp();
        $dataDir = $this->createTemporaryDirectory('provider-image-expiry');
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($dataDir);
        $this->cache = new ArtworkCacheStore($config, $this->logger);
        $this->cacheDir = $dataDir . '/cache/artwork';
        mkdir($this->cacheDir, 0775, true);
        $this->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES (3, 'tmdb-3', 'TMDB', 'themoviedb', 0)");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
    }

    public function testOldProviderImagesCreditsAndTheirPeopleGoAndEverythingElseStays(): void
    {
        $expired = time() - (SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS + 1) * 86400;
        $this->file('provider_1_poster.cache', $expired);
        $this->file('provider_1_fanart.miss', $expired);
        $this->file('provider-person_7.cache', $expired);
        $this->file('provider_2_poster.cache', time() - 86400);
        $this->file('v3_1_poster.cache', $expired);
        $fetched = gmdate('Y-m-d H:i:s', time() - 86400);
        $old = gmdate('Y-m-d H:i:s', time() - (SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS + 1) * 86400);
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, created_at, updated_at) VALUES (1, 3, 'themoviedb', '10', 'source_id', '{$fetched}', '{$fetched}', '{$fetched}')");
        $people = new PeopleRepository($this->main, $this->factory, $this->logger);
        $written = $people->replaceProviderTitlePeople(1, 3, [
            ['name' => 'Old Actor', 'role_kind' => 'actor', 'character_name' => '', 'provider_person_id' => '1', 'provider_photo_path' => '/old.jpg'],
            ['name' => 'Fresh Actor', 'role_kind' => 'actor', 'character_name' => '', 'provider_person_id' => '2', 'provider_photo_path' => ''],
        ], $fetched);
        self::assertTrue($written->isSuccess());
        $this->exec("UPDATE media_title_people SET updated_at = '{$old}' WHERE person_id = (SELECT id FROM people WHERE name = 'Old Actor')");

        $result = (new MetadataProviderImageExpiry($this->cache, $people, $this->logger))->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(3 + 1 + 1, $result->getValue());
        self::assertSame(['provider_2_poster.cache', 'v3_1_poster.cache'], $this->files());
        self::assertSame([['name' => 'Fresh Actor']], $this->rows('SELECT p.name FROM media_title_people m JOIN people p ON p.id = m.person_id'));
        self::assertSame([['name' => 'Fresh Actor']], $this->rows('SELECT name FROM people'));
        $again = (new MetadataProviderImageExpiry($this->cache, $people, $this->logger))->run();
        self::assertTrue($again->isSuccess());
        self::assertSame(0, $again->getValue());
    }

    private function file(string $name, int $mtime): void
    {
        $path = $this->cacheDir . '/' . $name;
        file_put_contents($path, "image/jpeg\nbytes");
        touch($path, $mtime);
    }

    /** @return list<string> */
    private function files(): array
    {
        $names = array_values(array_diff((array) scandir($this->cacheDir), ['.', '..']));
        sort($names);

        return array_map('strval', $names);
    }
}
