<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R85TableChangeCounts;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/**
 * The step creates runtime.app_table_changes with a row for each runtime table a kept count reads,
 * every write to those tables moves its row, and a second run keeps the counts.
 */
final class R85TableChangeCountsTest extends TestCase
{
    public function testEveryWriteToAWatchedRuntimeTableMovesItsCount(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        foreach ([...RuntimeSchema::metadataProviderMatchStatements(), ...RuntimeSchema::metadataProviderConversionAbsenceStatements()] as $sql) {
            self::assertTrue($main->exec($sql));
        }
        $step = new R85TableChangeCounts();
        self::assertSame(85, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        $start = $this->counts($main);
        self::assertSame(['metadataprovider_conversion_absences', 'metadataprovider_match_attempts'], array_keys($start));

        self::assertTrue($main->exec("INSERT INTO runtime.metadataprovider_match_attempts (connection_id, media_title_id, inputs_hash, state, provider_id, attempted_at) VALUES (3, 1, 'h', 'review', '', 'now')"));
        self::assertTrue($main->exec("UPDATE runtime.metadataprovider_match_attempts SET state = 'not_found'"));
        self::assertTrue($main->exec('DELETE FROM runtime.metadataprovider_match_attempts'));
        self::assertTrue($main->exec("INSERT INTO runtime.metadataprovider_conversion_absences (connection_id, conversion_key, asked_at) VALUES (3, 'k', 'now')"));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(
            ['metadataprovider_conversion_absences' => $start['metadataprovider_conversion_absences'] + 1, 'metadataprovider_match_attempts' => $start['metadataprovider_match_attempts'] + 3],
            $this->counts($main),
            'Each write counted once, and the second run kept the counts.',
        );
        $main->close();
    }

    /** @return array<string, int> */
    private function counts(SqliteConnection $main): array
    {
        $rows = $main->query('SELECT name, changes FROM runtime.app_table_changes ORDER BY name');
        self::assertNotFalse($rows);
        $counts = [];
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $counts[RowCast::string($row['name'])] = RowCast::int($row['changes']);
        }
        $rows->finalize();

        return $counts;
    }
}
