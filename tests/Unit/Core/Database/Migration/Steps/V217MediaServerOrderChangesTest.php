<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V217MediaServerOrderChanges;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;

/** V217 adds the table of episode orders set on media servers, empty. Applying it twice changes nothing more. */
final class V217MediaServerOrderChangesTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->exec('DROP TABLE mediaserver_order_changes');
    }

    public function testItTargetsTwoHundredSeventeen(): void
    {
        self::assertSame(217, (new V217MediaServerOrderChanges())->targetVersion());
        self::assertNotSame('', (new V217MediaServerOrderChanges())->describe());
    }

    public function testTheTableHoldsOneChangeOfAShowPerServer(): void
    {
        $this->apply();
        $this->exec("INSERT INTO connections (id, config_key, name, type, created_at, updated_at) VALUES (1, 'plex', 'Plex', 'plex', '2026-11-24 12:00:00', '2026-11-24 12:00:00')");
        $this->exec("INSERT INTO mediaserver_order_changes (connection_id, guid, title, order_before, order_before_name, order_after, order_after_name, changed_at)
                     VALUES (1, 'plex://show/a', 'Lanternfish', '', 'The library''s', 'tvdbDvd', 'TheTVDB (DVD)', '2026-11-24 12:00:00')");
        $this->apply();

        self::assertSame([['outcome' => '', 'outcome_kind' => '']], $this->rows('SELECT outcome, outcome_kind FROM mediaserver_order_changes'));
        self::assertFalse(@$this->db->exec("INSERT INTO mediaserver_order_changes (connection_id, guid, title, order_before, order_before_name, order_after, order_after_name, changed_at)
                                            VALUES (1, 'plex://show/a', 'Lanternfish', '', '', '', '', '2026-11-24 12:00:00')"));
    }

    private function apply(): void
    {
        self::assertTrue((new V217MediaServerOrderChanges())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger)->isSuccess());
    }
}
