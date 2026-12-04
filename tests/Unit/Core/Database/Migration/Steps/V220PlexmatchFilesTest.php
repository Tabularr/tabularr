<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V220PlexmatchFiles;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;

/** V220 adds one empty table. */
final class V220PlexmatchFilesTest extends LibraryMutationDatabaseTest
{
    public function testItAddsTheTableTwiceWithoutHarm(): void
    {
        $this->exec('DROP TABLE plexmatch_files');
        $step = new V220PlexmatchFiles();

        self::assertSame([220, true], [$step->targetVersion(), $step->describe() !== '']);
        foreach ([1, 2] as $_) {
            self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
            self::assertSame([], $this->rows('SELECT media_title_id, state_kind, content_hash, lines_json, episode_order, read_owed, written_at FROM plexmatch_files'));
        }
    }
}
