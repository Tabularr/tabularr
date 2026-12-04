<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R80SubtitleContentFindings;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/**
 * The step adds the findings column to the facts table as R79 left it, keeps every kept row with
 * no finding, and a second run changes nothing.
 */
final class R80SubtitleContentFindingsTest extends TestCase
{
    public function testTheStepAddsTheFindingsColumnOnceAndKeepsTheRows(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        // The table as R79 left it.
        self::assertTrue($main->exec('CREATE TABLE runtime.cache_subtitle_content_facts (
            content_hash TEXT PRIMARY KEY, rules_key TEXT NOT NULL, cue_count INTEGER NOT NULL, first_start_ms INTEGER,
            last_end_ms INTEGER, clean_removals INTEGER, clean_note TEXT NOT NULL, unreadable TEXT NOT NULL,
            read_at INTEGER NOT NULL, language TEXT, language_confidence REAL, language_runner_up TEXT,
            language_runner_up_ratio REAL, language_evidence TEXT) WITHOUT ROWID'));
        self::assertTrue($main->exec("INSERT INTO runtime.cache_subtitle_content_facts (content_hash, rules_key, cue_count, clean_note, unreadable, read_at) VALUES ('h', '2:x', 3, '', '', 1)"));
        $step = new R80SubtitleContentFindings();
        self::assertSame(80, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.cache_subtitle_content_facts'));
        self::assertNull($main->querySingle("SELECT findings_json FROM runtime.cache_subtitle_content_facts WHERE content_hash = 'h'"));
        $columns = [];
        $info = $main->query('PRAGMA runtime.table_info(cache_subtitle_content_facts)');
        self::assertNotFalse($info);
        while ($row = $info->fetchArray(SQLITE3_ASSOC)) {
            $columns[] = RowCast::string($row['name']);
        }
        $info->finalize();
        self::assertSame(['findings_json'], array_slice($columns, 14));
        $main->close();
    }
}
