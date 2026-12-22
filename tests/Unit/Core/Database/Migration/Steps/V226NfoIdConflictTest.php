<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V226NfoIdConflict;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\NamesBeforeTableFamilies;

/** V226 gives each title's NFO file its conflict flag and owes the merge that fills it. Applying it twice changes nothing more. */
final class V226NfoIdConflictTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        NamesBeforeTableFamilies::main($this->db);
    }

    public function testTheFlagIsThereAndEachTitleAnNfoFileSpeaksForOwesAMerge(): void
    {
        // A fresh database keeps no `nfo_titles.id_conflict`, which V374SourceJudgmentTables moved, so V226 meets none.
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/m/Film', 'movie', 'n', 'n'), (2, '/m/Other', 'movie', 'n', 'n'), (3, '/m/None', 'movie', 'n', 'n')");
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, created_at, updated_at) VALUES
            (1, '/m/Film/movie.nfo', 'movie', 1, 1, 1, 'n', 'n'), (2, '/m/Film/Film.nfo', 'movie', 1, 1, 1, 'n', 'n'), (3, '/m/Other/movie.nfo', 'movie', 2, 1, 1, 'n', 'n'), (4, '/m/Nowhere/movie.nfo', 'movie', NULL, 1, 1, 'n', 'n'), (5, '/m/None/movie.nfo', 'movie', 3, 1, 1, 'n', 'n')");
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, created_at, updated_at) VALUES (1, 1, 0, 'n', 'n'), (2, 1, 1, 'n', 'n'), (3, 2, 1, 'n', 'n'), (4, NULL, 1, 'n', 'n'), (5, 3, 0, 'n', 'n')");
        $this->exec("INSERT INTO owed_title_merges (media_title_id, owed_at, generation, data_went) VALUES (2, 'then', 4, 1)");

        $this->apply();
        $this->exec('UPDATE nfo_titles SET id_conflict = 1 WHERE media_title_id = 2');
        $this->apply();

        self::assertSame([0, 0, 1, 0, 0], array_column($this->rows('SELECT id_conflict FROM nfo_titles ORDER BY id'), 'id_conflict'));
        self::assertSame(
            [['media_title_id' => 1, 'generation' => 1, 'data_went' => 0], ['media_title_id' => 2, 'generation' => 4, 'data_went' => 1]],
            $this->rows('SELECT media_title_id, generation, data_went FROM owed_title_merges ORDER BY media_title_id'),
            'One that is owed already stays as it is.',
        );
    }

    private function apply(): void
    {
        $step = new V226NfoIdConflict();
        self::assertSame(226, $step->targetVersion());
        self::assertNotSame('', $step->describe());
        $applied = $step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
    }
}
