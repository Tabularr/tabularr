<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V222MediaServerFieldLocks;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;

/** V222 adds the table of metadata locks set on media servers, empty. Applying it twice changes nothing more. */
final class V222MediaServerFieldLocksTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->exec('DROP TABLE mediaserver_field_locks');
    }

    public function testItTargetsTwoHundredTwentyTwo(): void
    {
        self::assertSame(222, (new V222MediaServerFieldLocks())->targetVersion());
        self::assertNotSame('', (new V222MediaServerFieldLocks())->describe());
    }

    public function testTheTableHoldsOneLockOfAFieldAndNoOtherFieldOrKind(): void
    {
        $this->apply();
        $this->exec("INSERT INTO connections (id, config_key, name, type, created_at, updated_at) VALUES (1, 'plex', 'Plex', 'plex', '2026-11-24 12:00:00', '2026-11-24 12:00:00')");
        $insert = static fn(string $id, string $kind, string $field): string => "INSERT INTO mediaserver_field_locks (connection_id, server_id, show_remote_id, remote_id, kind, field, text_hash, locked_at)
            VALUES (1, 'a', '9', '{$id}', '{$kind}', '{$field}', 'h', '2026-11-24 12:00:00')";
        $this->exec($insert('10', 'episode', 'title'));
        $this->apply();

        self::assertSame([['remote_id' => '10', 'job_id' => null]], $this->rows('SELECT remote_id, job_id FROM mediaserver_field_locks'));
        foreach ([['10', 'episode', 'title'], ['11', 'album', 'title'], ['11', 'episode', 'thumb']] as $refused) {
            self::assertFalse(@$this->db->exec($insert(...$refused)));
        }
    }

    private function apply(): void
    {
        self::assertTrue((new V222MediaServerFieldLocks())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger)->isSuccess());
    }
}
