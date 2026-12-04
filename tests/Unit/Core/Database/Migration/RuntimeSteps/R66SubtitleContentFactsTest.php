<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R66SubtitleContentFacts;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The step makes the empty facts table, and a second run keeps what the first one's table holds. */
final class R66SubtitleContentFactsTest extends TestCase
{
    public function testTheStepCreatesTheTableOnceAndKeepsItsRows(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R66SubtitleContentFacts();
        self::assertSame(66, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.cache_subtitle_content_facts'));
        self::assertTrue($main->exec("INSERT INTO runtime.cache_subtitle_content_facts (content_hash, rules_key, cue_count, first_start_ms, last_end_ms, clean_removals, clean_note, unreadable, read_at) VALUES ('h', '1:x', 3, 0, 9, 1, '', '', 1)"));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.cache_subtitle_content_facts'));
        $main->close();
    }
}
