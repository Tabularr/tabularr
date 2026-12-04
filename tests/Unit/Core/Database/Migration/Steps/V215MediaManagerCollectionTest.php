<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V215MediaManagerCollection;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\Database\ChangeCountsBeforeV279;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\NamesBeforeTableFamilies;

/**
 * V215 adds the collection Radarr puts a movie in and owes a merge of the library. Stored field orders
 * without one of Collection get the order it ships with. Applying it twice changes nothing more.
 */
final class V215MediaManagerCollectionTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-24 12:00:00';

    private const string SHIPPED = '["servarr","themoviedb","thetvdb","mediainfo","-","plex","jellyfin","emby"]';

    protected function setUp(): void
    {
        parent::setUp();
        NamesBeforeTableFamilies::main($this->db);
        ChangeCountsBeforeV279::main($this->db);
        $this->exec('ALTER TABLE mediamanager_titles DROP COLUMN collection');
    }

    public function testItTargetsTwoHundredFifteen(): void
    {
        self::assertSame(215, (new V215MediaManagerCollection())->targetVersion());
        self::assertNotSame('', (new V215MediaManagerCollection())->describe());
    }

    public function testALibraryGetsTheColumnAndOwesOneMerge(): void
    {
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/movies/Film', 'movie', '" . self::NOW . "', '" . self::NOW . "')");

        $this->apply();
        $this->apply();

        self::assertSame([], $this->rows('SELECT collection FROM mediamanager_titles'));
        self::assertSame([['job_id' => 0]], $this->rows('SELECT job_id FROM metadata_merge_debts'));
    }

    public function testStoredFieldOrdersGetTheShippedOrderOfCollection(): void
    {
        $this->store('{"release_date":["plex","servarr"]}');

        $this->apply();

        self::assertSame('{"release_date":["plex","servarr"],"collection":' . self::SHIPPED . '}', $this->stored());
        self::assertSame([], $this->rows('SELECT job_id FROM metadata_merge_debts'), 'An empty library owes nothing.');
    }

    public function testAStoredOrderOfCollectionStays(): void
    {
        $this->store('{"collection":["plex"]}');

        $this->apply();

        self::assertSame('{"collection":["plex"]}', $this->stored());
    }

    public function testAStoredValueThatHoldsNoMapStays(): void
    {
        $this->store('not json');

        $this->apply();

        self::assertSame('not json', $this->stored());
    }

    private function store(string $value): void
    {
        $this->exec("DELETE FROM app_settings WHERE setting_key = 'metadata.field_precedence'");
        $this->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('metadata.field_precedence', '" . $value . "')");
    }

    private function stored(): mixed
    {
        return $this->rows("SELECT setting_value FROM app_settings WHERE setting_key = 'metadata.field_precedence'")[0]['setting_value'] ?? null;
    }

    private function apply(): void
    {
        self::assertTrue((new V215MediaManagerCollection())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger)->isSuccess());
    }
}
