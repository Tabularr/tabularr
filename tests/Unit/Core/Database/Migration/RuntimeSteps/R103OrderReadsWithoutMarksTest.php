<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R103OrderReadsWithoutMarks;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/RuntimeSteps/R103OrderReadsWithoutMarks.php
 *
 * The step drops the `accounts` and `marks_json` columns of `runtime.mediaserver_order_reads`,
 * which nothing writes or reads since the Set Episode Order in Plex dialog stopped reading watch
 * history, keeps every read with its other columns, leaves the table as a fresh runtime.db has it,
 * and a second run changes nothing.
 */
final class R103OrderReadsWithoutMarksTest extends TestCase
{
    public function testTheStepDropsTheTwoColumnsAndKeepsEveryRead(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec(
            'CREATE TABLE runtime.mediaserver_order_reads (
                connection_id  INTEGER NOT NULL,
                media_title_id INTEGER NOT NULL,
                server_id      TEXT    NOT NULL,
                fingerprint    TEXT    NOT NULL,
                remote_ids     TEXT    NOT NULL,
                accounts       TEXT,
                read_at        INTEGER NOT NULL,
                shows_json     TEXT    NOT NULL,
                episodes_json  TEXT    NOT NULL,
                marks_json     TEXT,
                summaries_json TEXT    NOT NULL DEFAULT \'{}\',
                PRIMARY KEY (connection_id, media_title_id)
            )',
        ));
        self::assertTrue($main->exec(
            "INSERT INTO runtime.mediaserver_order_reads VALUES (2, 7, 'server-a', 'f', '900', '1,2', 11, '[1]', '{\"e\":1}', '{\"names\":{}}', '{\"best:\":{}}')",
        ));
        $fresh = new SqliteConnection(':memory:');
        self::assertTrue($fresh->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new RuntimeSchema())->ensure($fresh);
        $step = new R103OrderReadsWithoutMarks();
        self::assertSame(103, $step->targetVersion());

        foreach ([1, 2] as $run) {
            self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess(), 'Run ' . $run);
            self::assertSame(self::columns($fresh), self::columns($main), 'Run ' . $run);
        }
        self::assertNotContains('accounts', self::columns($main));
        self::assertNotContains('marks_json', self::columns($main));
        self::assertSame(
            ['connection_id' => 2, 'media_title_id' => 7, 'server_id' => 'server-a', 'fingerprint' => 'f', 'remote_ids' => '900', 'read_at' => 11, 'shows_json' => '[1]', 'episodes_json' => '{"e":1}', 'summaries_json' => '{"best:":{}}'],
            $main->querySingle('SELECT * FROM runtime.mediaserver_order_reads', true),
        );
        $fresh->close();
        $main->close();
    }

    /** @return list<string> */
    private static function columns(SqliteConnection $db): array
    {
        $columns = [];
        $result = $db->query("SELECT name FROM pragma_table_info('mediaserver_order_reads', 'runtime') ORDER BY cid");
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            self::assertIsString($row['name']);
            $columns[] = $row['name'];
        }

        return $columns;
    }
}
