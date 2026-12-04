<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R67PlexProviderRequests;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The step makes the empty request table, and a second run keeps what the first one's table holds. */
final class R67PlexProviderRequestsTest extends TestCase
{
    public function testTheStepCreatesTheTableOnceAndKeepsItsRows(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R67PlexProviderRequests();
        self::assertSame(67, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_provider_requests'));
        self::assertTrue($main->exec("INSERT INTO runtime.mediaserver_provider_requests (asked_at, server_id, server, kind, outcome) VALUES (1, 'a', 'Attic', 'match', 'answered')"));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_provider_requests'));
        $main->close();
    }
}
