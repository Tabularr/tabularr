<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V266PresetDescription;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * V266 gives column, filter, style, and rename presets a description, which is empty for every
 * preset that exists, and leaves the rest of each row as it was.
 */
final class V266PresetDescriptionTest extends LibraryMutationDatabaseTest
{
    public function testItAddsAnEmptyDescriptionTwiceWithoutHarm(): void
    {
        $this->exec('ALTER TABLE ui_presets DROP COLUMN description');
        $this->exec("INSERT INTO ui_presets (kind, name, config_json, source_json) VALUES ('filter', 'Mine', '{\"rules\":[]}', '{\"author\":\"x\"}')");
        $step = new V266PresetDescription();

        self::assertSame([266, true], [$step->targetVersion(), $step->describe() !== '']);
        foreach ([1, 2] as $_) {
            self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
            self::assertSame(
                [['name' => 'Mine', 'config_json' => '{"rules":[]}', 'source_json' => '{"author":"x"}', 'description' => '']],
                $this->rows("SELECT name, config_json, source_json, description FROM ui_presets WHERE name = 'Mine'"),
            );
        }
    }
}
