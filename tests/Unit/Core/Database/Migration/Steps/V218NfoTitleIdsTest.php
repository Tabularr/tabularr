<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V218NfoTitleIds;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * V218 adds the column that says which ids only an address named, and owes a read of each file that
 * named an id. Applying it twice changes nothing more.
 */
final class V218NfoTitleIdsTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['tmdb', 'tvdb', 'imdb'] as $scheme) {
            $this->exec('DROP INDEX idx_nfo_titles_' . $scheme);
        }
        $this->exec('ALTER TABLE nfo_titles DROP COLUMN address_ids_json');
    }

    public function testItTargetsTwoHundredEighteen(): void
    {
        self::assertSame(218, (new V218NfoTitleIds())->targetVersion());
        self::assertNotSame('', (new V218NfoTitleIds())->describe());
    }

    public function testAFileThatNamedAnIdIsReadAgainAndKeepsItsValuesUntilThen(): void
    {
        foreach ([1 => 'NULL', 2 => 'NULL', 3 => "'2026-11-24'"] as $id => $deleted) {
            $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, file_size, file_mtime, content_hash, read_owed, deleted_at, created_at, updated_at)
                VALUES ({$id}, '/movies/{$id}.nfo', 'movie', 1, 1, x'01', 0, {$deleted}, 'c', 'u')");
        }
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, imdb_id, title, created_at, updated_at) VALUES (1, 'tt0078748', 'Alien', 'c', 'u')");
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, title, created_at, updated_at) VALUES (2, 'Brazil', 'c', 'u')");
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, tmdb_id, title, created_at, updated_at) VALUES (3, 5, 'Gone', 'c', 'u')");

        $this->apply();
        $this->apply();

        self::assertSame(
            [['id' => 1, 'read_owed' => 1, 'hash' => null], ['id' => 2, 'read_owed' => 0, 'hash' => '01'], ['id' => 3, 'read_owed' => 0, 'hash' => '01']],
            $this->rows('SELECT id, read_owed, CASE WHEN content_hash IS NOT NULL THEN hex(content_hash) END AS hash FROM nfo_files ORDER BY id'),
        );
        self::assertSame(['Alien', 'Brazil', 'Gone'], array_column($this->rows('SELECT title FROM nfo_titles WHERE address_ids_json IS NULL ORDER BY nfo_file_id'), 'title'));
        self::assertSame(3, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name IN ('idx_nfo_titles_tmdb', 'idx_nfo_titles_tvdb', 'idx_nfo_titles_imdb')"));
    }

    private function apply(): void
    {
        self::assertTrue((new V218NfoTitleIds())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger)->isSuccess());
    }
}
