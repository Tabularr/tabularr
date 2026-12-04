<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V237PortableIds;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationFailureConnection;

/**
 * V237 gives each trigger and UI preset a uid, notes the hook path each trigger answered at,
 * and gives a preset inserted later a uid of its own. Applying it twice changes nothing more.
 */
final class V237PortableIdsTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec('CREATE TABLE triggers (id INTEGER PRIMARY KEY, name TEXT)');
        $this->db->exec('CREATE TABLE ui_presets (id INTEGER PRIMARY KEY, kind TEXT, name TEXT)');
        $this->db->exec("INSERT INTO triggers (id, name) VALUES (12, 'Sonarr'), (14, 'Bazarr')");
        $this->db->exec("INSERT INTO ui_presets (id, kind, name) VALUES (1, 'filter', 'Big'), (2, 'column', 'Mine')");
    }

    public function testEachRowGetsItsOwnUidAndEachTriggerItsOldPath(): void
    {
        self::assertSame(237, (new V237PortableIds())->targetVersion());
        self::assertTrue($this->run237());
        $triggers = $this->rows('SELECT id, uid, retired_hook_path FROM triggers ORDER BY id');
        $first = $this->rows('SELECT uid FROM ui_presets ORDER BY id');

        self::assertSame(['/hooks/triggers/12', '/hooks/triggers/14'], array_column($triggers, 'retired_hook_path'));
        $uids = array_map(self::text(...), [...array_column($triggers, 'uid'), ...array_column($first, 'uid')]);
        self::assertCount(4, array_unique($uids));
        foreach ($uids as $uid) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $uid);
        }

        self::assertTrue($this->run237());
        self::assertSame($triggers, $this->rows('SELECT id, uid, retired_hook_path FROM triggers ORDER BY id'));
        self::assertSame($first, $this->rows('SELECT uid FROM ui_presets ORDER BY id'));

        $this->db->exec("INSERT INTO ui_presets (kind, name) VALUES ('filter', 'Later')");
        $this->db->exec("INSERT INTO ui_presets (kind, name, uid) VALUES ('filter', 'From a file', 'feedfacefeedfacefeedfacefeedface')");
        $later = array_map(self::text(...), array_column($this->rows('SELECT uid FROM ui_presets WHERE id > 2 ORDER BY id'), 'uid'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $later[0]);
        self::assertSame('feedfacefeedfacefeedfacefeedface', $later[1]);
        self::assertFalse(@$this->db->exec("UPDATE ui_presets SET uid = '" . $later[1] . "' WHERE id = 1"), 'Two presets cannot share a uid.');
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    private function run237(): bool
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return (new V237PortableIds())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess();
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }
}
