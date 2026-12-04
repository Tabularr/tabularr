<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V227PresetSource;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;

/** V227 adds where a saved preset came from, which is nowhere for one that exists. */
final class V227PresetSourceTest extends LibraryMutationDatabaseTest
{
    public function testItAddsTheColumnTwiceWithoutHarm(): void
    {
        $this->exec('ALTER TABLE ui_presets DROP COLUMN source_json');
        $this->exec("INSERT INTO ui_presets (kind, name) VALUES ('filter', 'Mine')");
        $step = new V227PresetSource();

        self::assertSame([227, true], [$step->targetVersion(), $step->describe() !== '']);
        foreach ([1, 2] as $_) {
            self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
            self::assertSame([['source_json' => '']], $this->rows("SELECT source_json FROM ui_presets WHERE name = 'Mine'"));
        }
    }
}
