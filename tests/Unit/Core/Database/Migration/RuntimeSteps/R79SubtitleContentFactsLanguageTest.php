<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R79SubtitleContentFactsLanguage;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/**
 * The step adds the language columns to the facts table R66 made, keeps every kept row with no
 * language, and a second run changes nothing.
 */
final class R79SubtitleContentFactsLanguageTest extends TestCase
{
    public function testTheStepAddsTheLanguageColumnsOnceAndKeepsTheRows(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        // The table as R66 made it.
        self::assertTrue($main->exec('CREATE TABLE runtime.cache_subtitle_content_facts (
            content_hash TEXT PRIMARY KEY, rules_key TEXT NOT NULL, cue_count INTEGER NOT NULL, first_start_ms INTEGER,
            last_end_ms INTEGER, clean_removals INTEGER, clean_note TEXT NOT NULL, unreadable TEXT NOT NULL,
            read_at INTEGER NOT NULL) WITHOUT ROWID'));
        self::assertTrue($main->exec("INSERT INTO runtime.cache_subtitle_content_facts VALUES ('h', '1:x', 3, 0, 9, 1, '', '', 1)"));
        $step = new R79SubtitleContentFactsLanguage();
        self::assertSame(79, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.cache_subtitle_content_facts'));
        self::assertNull($main->querySingle("SELECT language_evidence FROM runtime.cache_subtitle_content_facts WHERE content_hash = 'h'"));
        $columns = [];
        $info = $main->query('PRAGMA runtime.table_info(cache_subtitle_content_facts)');
        self::assertNotFalse($info);
        while ($row = $info->fetchArray(SQLITE3_ASSOC)) {
            $columns[] = RowCast::string($row['name']);
        }
        $info->finalize();
        self::assertSame(['language', 'language_confidence', 'language_runner_up', 'language_runner_up_ratio', 'language_evidence'], array_slice($columns, 9));
        $main->close();
    }
}
