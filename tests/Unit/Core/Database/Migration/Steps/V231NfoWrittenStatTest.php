<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V231NfoWrittenStat;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;

/** V231 adds an index, and a second run changes nothing. */
final class V231NfoWrittenStatTest extends LibraryMutationDatabaseTest
{
    public function testTheIndexArrives(): void
    {
        $this->exec('DROP INDEX idx_nfo_files_written_stat');
        foreach ([1, 2] as $run) {
            $applied = new V231NfoWrittenStat()->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger);
            self::assertTrue($applied->isSuccess(), $run . ': ' . $applied->getMessage());
        }

        self::assertSame(231, new V231NfoWrittenStat()->targetVersion());
        self::assertSame([['name' => 'idx_nfo_files_written_stat']], $this->rows("SELECT name FROM sqlite_master WHERE name = 'idx_nfo_files_written_stat'"));
    }
}
