<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V223PlexmatchFolders;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;

/** V223 keys the rows by the folder each file is in. */
final class V223PlexmatchFoldersTest extends LibraryMutationDatabaseTest
{
    public function testEachRowGetsTheFolderOfItsSeries(): void
    {
        $this->exec('DROP TABLE plexmatch_files');
        $this->exec("CREATE TABLE plexmatch_files (media_title_id INTEGER PRIMARY KEY, state_kind TEXT NOT NULL CHECK (state_kind IN ('written', 'emptied')), content_hash TEXT NOT NULL, lines_json TEXT NOT NULL,
            episode_order TEXT NOT NULL, read_owed INTEGER NOT NULL DEFAULT 0 CHECK (read_owed IN (0, 1)), written_at TEXT NOT NULL, FOREIGN KEY (media_title_id) REFERENCES media_titles(id))");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (7, '/tv/Show', 'series', 'n', 'n')");
        $this->exec("INSERT INTO plexmatch_files VALUES (7, 'emptied', 'h', '[]', 'tmdbAiring', 1, 'w')");
        $step = new V223PlexmatchFolders();

        self::assertSame([223, true], [$step->targetVersion(), $step->describe() !== '']);
        foreach ([1, 2] as $_) {
            self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
            self::assertSame([['folder_path' => '/tv/Show', 'media_title_id' => 7, 'state_kind' => 'emptied', 'content_hash' => 'h', 'lines_json' => '[]', 'episode_order' => 'tmdbAiring', 'read_owed' => 1, 'written_at' => 'w']], $this->rows('SELECT * FROM plexmatch_files'));
        }
        $this->exec("INSERT INTO plexmatch_files (folder_path, state_kind, content_hash, lines_json, episode_order, written_at) VALUES ('/tv/Gone', 'written', 'h', '[]', '', 'w')");
    }
}
