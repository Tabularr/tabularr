<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V228NfoMusic;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\NamesBeforeTableFamilies;

/** V228 gives the NFO tables what files of music say, and changes nothing they hold. Applying it twice changes nothing more. */
final class V228NfoMusicTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        NamesBeforeTableFamilies::main($this->db);
    }

    public function testTheColumnsAndIndexesAreThereAndWhatIsStoredStays(): void
    {
        $this->exec('DROP INDEX idx_nfo_titles_release');
        $this->exec('DROP INDEX idx_nfo_people_winner');
        $this->exec('ALTER TABLE nfo_titles DROP COLUMN styles_json');
        $this->exec('ALTER TABLE nfo_people DROP COLUMN join_kind');
        $this->exec('ALTER TABLE nfo_people DROP COLUMN is_winner');
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, file_size, file_mtime, created_at, updated_at) VALUES (1, '/m/Film/movie.nfo', 'movie', 1, 1, 'n', 'n'), (2, '/a/artist.nfo', 'artist', 1, 1, 'n', 'n')");
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, is_winner, title, created_at, updated_at) VALUES (1, 0, 'Film', 'n', 'n')");
        $this->exec("INSERT INTO nfo_people (nfo_file_id, name, created_at, updated_at) VALUES (2, 'Band', 'n', 'n')");

        $this->apply();
        $this->exec("UPDATE nfo_people SET join_kind = 'name'");
        $this->apply();

        self::assertSame([['title' => 'Film', 'styles_json' => null]], $this->rows('SELECT title, styles_json FROM nfo_titles'));
        self::assertSame([['name' => 'Band', 'join_kind' => 'name', 'is_winner' => 0]], $this->rows('SELECT name, join_kind, is_winner FROM nfo_people'));
        self::assertSame([['n' => 2]], $this->rows("SELECT COUNT(*) AS n FROM sqlite_master WHERE name IN ('idx_nfo_titles_release', 'idx_nfo_people_winner')"));
        self::assertSame([], $this->rows('SELECT media_title_id FROM owed_title_merges'));
    }

    private function apply(): void
    {
        $step = new V228NfoMusic();
        self::assertSame(228, $step->targetVersion());
        self::assertNotSame('', $step->describe());
        $applied = $step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
    }
}
