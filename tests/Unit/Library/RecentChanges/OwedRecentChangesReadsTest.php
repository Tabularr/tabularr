<?php

declare(strict_types=1);

namespace Tests\Unit\Library\RecentChanges;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\Owed\OwedWorkLedger;
use App\Library\RecentChanges\OwedRecentChangesReads;
use PHPUnit\Framework\TestCase;

/**
 * A connection that gave no answer is owed one read of its changes, which one run starts and a read
 * that saves its cursor settles, and a read that fails again owes it anew.
 */
final class OwedRecentChangesReadsTest extends TestCase
{
    private SqliteConnection $db;
    private OwedRecentChangesReads $owed;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        foreach (CurrentSchema::owedWorkStatements() as $sql) {
            $this->db->exec($sql);
        }
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $this->owed = new OwedRecentChangesReads($main, $logger, new SqliteRunnerFactory(), new OwedWorkLedger($main, $logger, new SqliteRunnerFactory()));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testOneDebtIsStartedOnceAndAReadSettlesIt(): void
    {
        self::assertTrue($this->owed->owe(['plex_main', 'plex_main', 'emby_main'], '2026-12-18 01:00:00')->isSuccess());
        self::assertSame(2, $this->db->querySingle("SELECT COUNT(*) FROM scan_owed_work_items WHERE reason = 'recent-changes-read'"));

        self::assertTrue($this->owed->start('plex_main', '2026-12-18 01:05:00')->getValue());
        self::assertFalse($this->owed->start('plex_main', '2026-12-18 01:10:00')->getValue(), 'A started read is not started again.');
        self::assertFalse($this->owed->start('jellyfin_main')->getValue(), 'A connection owed nothing has nothing to start.');

        self::assertTrue($this->owed->settle('plex_main')->isSuccess());
        self::assertSame('emby_main', $this->db->querySingle("SELECT group_concat(source) FROM scan_owed_work_items WHERE reason = 'recent-changes-read'"));
    }

    public function testAReadThatFailsAgainOwesItAnewAndAGivenBackStartCanStartAgain(): void
    {
        self::assertTrue($this->owed->owe(['plex_main'], '2026-12-18 01:00:00')->isSuccess());
        self::assertTrue($this->owed->start('plex_main')->getValue());

        self::assertTrue($this->owed->owe(['plex_main'], '2026-12-18 01:20:00')->isSuccess());
        self::assertSame('2026-12-18 01:20:00', $this->db->querySingle("SELECT written_at FROM scan_owed_work_items WHERE source = 'plex_main'"));
        self::assertTrue($this->owed->start('plex_main')->getValue(), 'A read owed anew can be started again.');

        self::assertTrue($this->owed->unstart('plex_main')->isSuccess());
        self::assertTrue($this->owed->start('plex_main')->getValue());
    }
}
