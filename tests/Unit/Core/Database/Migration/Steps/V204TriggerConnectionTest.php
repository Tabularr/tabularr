<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V204TriggerConnection;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationFailureConnection;

/**
 * V204 gives a trigger that still has Setup's name its connection's key. Every other trigger
 * stays without one, a second run changes nothing, and a failing statement stops the step.
 */
final class V204TriggerConnectionTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec(<<<'SQL'
            CREATE TABLE connections (id INTEGER PRIMARY KEY, config_key TEXT NOT NULL, name TEXT NOT NULL, type TEXT NOT NULL, deleted_at TEXT);
            CREATE TABLE triggers (id INTEGER PRIMARY KEY, name TEXT NOT NULL, source TEXT NOT NULL, task_key TEXT NOT NULL);
            INSERT INTO connections VALUES
                (1, 'sonarr_main', 'Sonarr', 'sonarr', NULL),
                (2, 'radarr', 'Radarr', 'radarr', '2026-11-01 00:00:00'),
                (3, 'lidarr', 'Lidarr', 'lidarr', NULL);
            INSERT INTO triggers VALUES
                (1, 'sonarr: library scan', 'sonarr', 'bb3ab062'),
                (2, 'Radarr: Library Scan', 'radarr', 'bb3ab062'),
                (3, 'Lidarr: Library Scan', 'script', 'bb3ab062'),
                (4, 'Bazarr cleans', 'bazarr', '4c0462e8');
            SQL);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsTwoHundredAndThree(): void
    {
        self::assertSame(204, (new V204TriggerConnection())->targetVersion());
    }

    public function testOnlyATriggerSetupNamedTakesItsConnection(): void
    {
        self::assertTrue($this->apply()->isSuccess());
        self::assertSame([1 => 'sonarr_main', 2 => null, 3 => null, 4 => null], $this->keys());

        $this->db->exec("UPDATE triggers SET connection_key = 'lidarr' WHERE id = 4");
        self::assertTrue($this->apply()->isSuccess());
        self::assertSame([1 => 'sonarr_main', 2 => null, 3 => null, 4 => 'lidarr'], $this->keys());
    }

    public function testAFailingStatementStopsTheStep(): void
    {
        $this->db->failNext('exec', 'ALTER TABLE');
        $added = @$this->apply();
        self::assertTrue($added->isFailure());
        self::assertStringContainsString('Could not add triggers.connection_key', $added->getMessage());

        $this->db->failNext('exec', 'UPDATE triggers');
        $filled = @$this->apply();
        self::assertTrue($filled->isFailure());
        self::assertStringContainsString('Could not fill triggers.connection_key', $filled->getMessage());
    }

    /** @return array<int, string|null> */
    private function keys(): array
    {
        $keys = [];
        foreach (Json::decodeArrayOrEmpty(Cast::toString($this->db->querySingle('SELECT json_group_array(json_array(id, connection_key)) FROM triggers'))) as $row) {
            [$id, $key] = (is_array($row) ? array_values($row) : []) + [0, null];
            $keys[Cast::toInt($id)] = $key === null ? null : Cast::toString($key);
        }

        return $keys;
    }

    /** @return Result<null> */
    private function apply(): Result
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);

        return (new V204TriggerConnection())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
    }
}
