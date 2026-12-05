<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Config\AppSettingsRepository;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourceCounts;
use App\Library\Merge\MetadataSourcePrecedence;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The merge stores how many of a title's descriptive fields each source won, in
 * `media_title_details.metadata_sources_json`, the most first, a media manager under its own type.
 */
#[CoversClass(MetadataMergeService::class)]
#[CoversClass(MetadataSourceCounts::class)]
final class MetadataMergeSourceCountsTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-12-05 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (2, 'plex-2', 'Plex', 'plex'), (3, 'tmdb-3', 'TMDB', 'themoviedb')");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, title, year, original_language, tmdb_id, tvdb_id, created_at, updated_at)
            VALUES (1, 1, 'sonarr', 'Sonarr Title', 2025, 'English', 306666, 80, '" . self::NOW . "', '" . self::NOW . "')");
    }

    /**
     * Sonarr wins the title and the year, and TMDB the language its field order gives it, the tagline,
     * the countries, and the status. The IDs Sonarr gives count for nothing.
     */
    public function testEachSourceCountsTheFieldsItWonTheMostFirst(): void
    {
        $this->providerRow("'Tagalog'", "'A line.'", "'[\"PH\"]'", "'Ended'");

        $this->merge();

        self::assertSame('{"themoviedb":4,"sonarr":2}', $this->stored());
    }

    /** Two sources that won as many fields stand in the order the title merged with. */
    public function testATieStandsInTheOrderOfThePrecedence(): void
    {
        $this->providerRow("'Tagalog'", "'A line.'", 'NULL', 'NULL');

        $this->merge();

        self::assertSame('{"sonarr":2,"themoviedb":2}', $this->stored());

        $this->merge(['themoviedb', 'servarr']);

        self::assertSame('{"themoviedb":4}', $this->stored(), 'TMDB first wins its title and year too, so Sonarr wins nothing.');
    }

    /** A manager's language other than English outranks a provider's English, and the manager is counted for it. */
    public function testAManagersLanguageThatOutranksTheProvidersCountsForTheManager(): void
    {
        $this->exec("UPDATE mediamanager_titles SET original_language = 'Tagalog'");
        $this->providerRow("'English'", 'NULL', 'NULL', 'NULL');

        $this->merge();

        self::assertSame('{"sonarr":3}', $this->stored());
    }

    /** A media server is stored under its own type. */
    public function testAMediaServerCountsUnderItsType(): void
    {
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, guid, title, studio, tagline, created_at, updated_at)
            VALUES (1, 2, 'plex', '1', 'r', 'plex://show/1', 'Plex Title', 'Plex Studio', 'Plex line.', '" . self::NOW . "', '" . self::NOW . "')");

        $this->merge();

        self::assertSame('{"sonarr":3,"plex":2}', $this->stored());
    }

    /** A title whose sources give nothing but IDs stores nothing, and neither does one whose sources went. */
    public function testATitleNoSourceGaveAnythingStoresNothing(): void
    {
        $this->exec("UPDATE mediamanager_titles SET title = '', year = NULL, original_language = NULL");
        $this->exec("UPDATE media_titles SET title = 'Show'");

        $this->merge();

        self::assertNull($this->stored(), 'The title the scan gave stays, and no source gave it.');
    }

    private function providerRow(string $language, string $tagline, string $countries, string $status): void
    {
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, year, original_language, tagline, origin_countries_json, status, tmdb_id, fetched_at, created_at, updated_at)
            VALUES (1, 3, 'themoviedb', '306666', 'source_id', 'TMDB Title', 2026, {$language}, {$tagline}, {$countries}, {$status}, 306666, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
    }

    /** @param list<string>|null $order The main order, or null for the shipped one. */
    private function merge(?array $order = null): void
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturnCallback(static fn(string $key): Result => $key === MetadataSourcePrecedence::SETTING_KEY && $order !== null
            ? Result::successWithArray(['value' => $order])
            : Result::successWithArray([]));
        $handler = new ResultHandler($this->logger);

        $merged = (new MetadataMergeService($this->main, $this->factory, new MetadataSourcePrecedence($settings, $handler), $handler, $this->logger))->mergeTitles([1]);
        self::assertTrue($merged->isSuccess(), $merged->getMessage());
    }

    private function stored(): ?string
    {
        $value = $this->rows('SELECT metadata_sources_json FROM media_title_details WHERE media_title_id = 1')[0]['metadata_sources_json'] ?? null;

        return is_string($value) ? $value : null;
    }
}
