<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R30TitleFolderEvidence;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The step adds both title folder evidence tables, and a second run changes nothing. */
final class R30TitleFolderEvidenceTest extends TestCase
{
    public function testCreatesBothTablesOnce(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R30TitleFolderEvidence();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(30, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertSame(2, (int) $main->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE type = 'table'
            AND name IN ('title_folder_root_reads', 'title_folder_tagged_subfolders')"));
        $main->close();
    }
}
