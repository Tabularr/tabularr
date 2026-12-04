<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R50MatchCandidateFacts;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** Match candidates gain their facts, the stored ones holding none, and a second run changes nothing. */
final class R50MatchCandidateFactsTest extends TestCase
{
    public function testAStoredCandidateKeepsItsRowAndHoldsNoFacts(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.metadataprovider_match_candidates (
            connection_id INTEGER NOT NULL, media_title_id INTEGER NOT NULL, rank INTEGER NOT NULL, provider_id TEXT NOT NULL,
            PRIMARY KEY (connection_id, media_title_id, rank)) WITHOUT ROWID'));
        self::assertTrue($main->exec("INSERT INTO runtime.metadataprovider_match_candidates VALUES (3, 9, 0, '949')"));
        $step = new R50MatchCandidateFacts();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(50, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        self::assertSame('949:{}', $main->querySingle("SELECT provider_id || ':' || facts_json FROM runtime.metadataprovider_match_candidates"));
        $main->close();
    }

    public function testLeavesARuntimeDatabaseWithoutCandidatesToTheSweep(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));

        self::assertTrue((new R50MatchCandidateFacts())->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(0, (int) $main->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE name = 'metadataprovider_match_candidates'"));
        $main->close();
    }
}
