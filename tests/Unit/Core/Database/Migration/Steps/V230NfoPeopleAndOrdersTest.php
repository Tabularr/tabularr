<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V230NfoPeopleAndOrders;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\NamesBeforeTableFamilies;

/** V228 adds the columns, fills what the files of a season say together, and owes the rest. Applying it twice changes nothing more. */
final class V230NfoPeopleAndOrdersTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        NamesBeforeTableFamilies::main($this->db);
    }

    public function testSeasonsSpeakAndTheRestIsOwed(): void
    {
        $this->exec('DROP INDEX idx_nfo_volumes_speaks');
        foreach (['media_entry_people' => ['provider_connection_id'], 'nfo_titles' => ['episode_group', 'episode_group_name'], 'nfo_volumes' => ['speaks', 'season_title', 'season_summary_id']] as $table => $columns) {
            foreach ($columns as $column) {
                $this->exec("ALTER TABLE {$table} DROP COLUMN {$column}");
            }
        }
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/t/Show', 'series', 'n', 'n'), (2, '/t/Other', 'series', 'n', 'n'), (3, '/t/None', 'series', 'n', 'n')");
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, content_hash, written_hash, read_owed, deleted_at, created_at, updated_at) VALUES
            (1, '/t/Show/tvshow.nfo', 'series', 1, 1, 1, x'01', NULL, 0, NULL, 'n', 'n'), (2, '/t/Show/season.nfo', 'season', 1, 1, 1, x'01', NULL, 0, NULL, 'n', 'n'),
            (3, '/t/Other/tvshow.nfo', 'series', 2, 1, 1, x'03', x'03', 0, NULL, 'n', 'n'), (4, '/t/None/tvshow.nfo', 'series', 3, 1, 1, x'01', NULL, 0, 'n', 'n', 'n')");
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, episode_order, created_at, updated_at) VALUES (1, 1, 1, 'dvd', 'n', 'n'), (3, 2, 0, 'aired', 'n', 'n'), (4, 3, 0, 'aired', 'n', 'n')");
        $this->exec("INSERT INTO nfo_volumes (nfo_file_id, media_title_id, role_kind, volume_number, is_winner, title, summary_id, created_at, updated_at) VALUES
            (1, 1, 'series', 1, 1, 'Book One', NULL, 'n', 'n'), (2, 1, 'season', 1, 1, 'Season 1', 7, 'n', 'n'), (2, 1, 'season', 2, 1, 'Season 2', 8, 'n', 'n'), (1, 1, 'series', 3, 0, 'Not Read', NULL, 'n', 'n'), (1, NULL, 'series', 4, 1, 'Nowhere', NULL, 'n', 'n')");
        $this->exec("INSERT INTO owed_title_merges (media_title_id, owed_at, generation, data_went) VALUES (2, 'then', 4, 1)");

        $this->apply();
        $once = $this->state();
        $this->apply();

        self::assertSame($once, $this->state());
        self::assertSame([
            'seasons' => [[1, 'series', 'Book One', 7], [2, 'season', 'Season 2', 8]],
            'owed reads' => [1],
            'merges' => [[1, 1, 0], [2, 4, 1]],
            'other rows' => 3,
        ], $once, 'A file Tabularr wrote, and one that is gone, owe no read. One merge owed already stays as it is.');
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, 'n', 'n')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, 1, 'n', 'n')");
        $this->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (1, 'A', 'n', 'n')");
        $this->exec("INSERT INTO media_entry_people (media_entry_id, person_id, role_kind, created_at, updated_at, provider_connection_id) VALUES (1, 1, 'actor', 'n', 'n', 0)");
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        return [
            'seasons'    => array_map(array_values(...), $this->rows('SELECT volume_number, role_kind, season_title, season_summary_id FROM nfo_volumes WHERE speaks = 1 ORDER BY volume_number')),
            'owed reads' => array_column($this->rows('SELECT id FROM nfo_files WHERE read_owed = 1 AND content_hash IS NULL'), 'id'),
            'merges'     => array_map(array_values(...), $this->rows('SELECT media_title_id, generation, data_went FROM owed_title_merges ORDER BY media_title_id')),
            'other rows' => $this->db->querySingle('SELECT COUNT(*) FROM nfo_volumes WHERE speaks = 0 AND season_title IS NULL AND season_summary_id IS NULL'),
        ];
    }

    private function apply(): void
    {
        $step = new V230NfoPeopleAndOrders();
        self::assertSame(230, $step->targetVersion());
        self::assertNotSame('', $step->describe());
        $applied = $step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
    }
}
