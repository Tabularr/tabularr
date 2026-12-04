<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R44MetadataProviderMatching;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The step adds the matcher calibration's tables and the match attempts and candidates, and a second run changes nothing. */
final class R44MetadataProviderMatchingTest extends TestCase
{
    public function testCreatesTheTablesOnce(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R44MetadataProviderMatching();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(44, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertSame(5, (int) $main->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE type = 'table'
            AND name IN ('metadataprovider_calibration_answers', 'metadataprovider_calibration_runs', 'metadataprovider_calibration_results',
                         'metadataprovider_match_attempts', 'metadataprovider_match_candidates')"));
        $main->close();
    }
}
