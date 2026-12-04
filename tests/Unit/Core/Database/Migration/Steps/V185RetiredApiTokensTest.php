<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V185RetiredApiTokens;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;

/**
 * V185 deletes every API token that does not start with `tbr_`, revoked ones included, and a
 * trigger that used one keeps its row with no token. Applying it twice changes nothing more.
 */
final class V185RetiredApiTokensTest extends TestCase
{
    public function testItTargetsOneHundredEightyFive(): void
    {
        self::assertSame(185, (new V185RetiredApiTokens())->targetVersion());
    }

    public function testOnlyTokensWithTheCurrentPrefixRemain(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $ddl = new SchemaDdlOperations($main, $logger);
        self::assertTrue($db->exec(
            "CREATE TABLE api_tokens (id INTEGER PRIMARY KEY, label TEXT NOT NULL, token TEXT NOT NULL, revoked_at TEXT);
             CREATE TABLE triggers (id INTEGER PRIMARY KEY, name TEXT NOT NULL, token_id INTEGER);
             INSERT INTO api_tokens (id, label, token, revoked_at) VALUES
                 (1, 'Sonarr', 'old_0123456789abcdef', NULL),
                 (2, 'Radarr', 'tbr_0123456789abcdef', NULL),
                 (3, 'Revoked', 'old_fedcba9876543210', '2026-01-01'),
                 (4, 'Upper', 'TBR_0123456789abcdef', NULL);
             INSERT INTO triggers (id, name, token_id) VALUES (10, 'Sonarr', 1), (11, 'Radarr', 2);",
        ));
        $step = new V185RetiredApiTokens();

        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());

        self::assertSame([2 => 'tbr_0123456789abcdef'], $this->column($db, 'SELECT id, token AS value FROM api_tokens ORDER BY id'));
        self::assertSame([10 => null, 11 => 2], $this->column($db, 'SELECT id, token_id AS value FROM triggers ORDER BY id'));
        $db->close();
    }

    /** @return array<int, mixed> */
    private function column(SqliteConnection $db, string $sql): array
    {
        $rows = $db->query($sql);
        self::assertNotFalse($rows);
        $values = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $values[Cast::toInt($row['id'])] = is_numeric($row['value']) ? Cast::toInt($row['value']) : $row['value'];
        }

        return $values;
    }
}
