<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R43MetadataProviderTokens;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The step adds the metadata provider token table, and a second run changes nothing. */
final class R43MetadataProviderTokensTest extends TestCase
{
    public function testCreatesTheTableOnce(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R43MetadataProviderTokens();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(43, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertSame(1, (int) $main->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE type = 'table'
            AND name = 'metadataprovider_tokens'"));
        $main->close();
    }
}
