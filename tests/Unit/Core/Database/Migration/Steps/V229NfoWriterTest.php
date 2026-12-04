<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V229NfoWriter;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\Database\ChangeCountsBeforeV279;
use Tests\Support\LibraryMutationDatabaseTest;

/** V229 makes room for what a writer records, and no row is a written file's or an echo yet. */
final class V229NfoWriterTest extends LibraryMutationDatabaseTest
{
    public function testTheColumnsArriveEmptyAndASecondRunChangesNothing(): void
    {
        $this->exec('DROP INDEX idx_nfo_files_written');
        $this->exec('ALTER TABLE nfo_files DROP COLUMN written_sources_json');
        foreach (CurrentSchema::MEDIASERVER_ECHO_TABLES as $table) {
            $this->exec('ALTER TABLE ' . $table . ' DROP COLUMN echoes_nfo');
        }
        ChangeCountsBeforeV279::main($this->db);
        $this->exec('ALTER TABLE mediaserver_libraries DROP COLUMN reads_nfo');
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Show', 'series', 'n', 'n')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES (1, 1, 'plex', 'p', 'n', 'n')");
        $this->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, last_walked_at, created_at, updated_at) VALUES (1, 'plex', '1', 'n', 'n', 'n')");
        $this->exec("INSERT INTO nfo_files (file_path, role_kind, file_size, file_mtime, created_at, updated_at) VALUES ('/tv/Show/tvshow.nfo', 'series', 1, 1, 'n', 'n')");

        foreach ([1, 2] as $run) {
            $applied = new V229NfoWriter()->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger);
            self::assertTrue($applied->isSuccess(), $run . ': ' . $applied->getMessage());
        }

        self::assertSame(229, new V229NfoWriter()->targetVersion());
        self::assertSame([['echoes_nfo' => 0]], $this->rows('SELECT echoes_nfo FROM mediaserver_titles'));
        self::assertSame([['reads_nfo' => null]], $this->rows('SELECT reads_nfo FROM mediaserver_libraries'));
        self::assertSame([['written_sources_json' => null]], $this->rows('SELECT written_sources_json FROM nfo_files'));
        self::assertSame([['name' => 'idx_nfo_files_written']], $this->rows("SELECT name FROM sqlite_master WHERE name = 'idx_nfo_files_written'"));
    }
}
