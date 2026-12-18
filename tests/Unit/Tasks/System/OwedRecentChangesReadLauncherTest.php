<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Connections\Registry\Connection;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Owed\OwedWorkLedger;
use App\Library\RecentChanges\OwedRecentChangesReads;
use App\Library\RecentChanges\RecentChangesSync;
use App\Tasks\Execution\AfterStartupLauncher;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\OwedRecentChangesReadLauncher;
use App\Tasks\System\RecentChangesSyncSystemTask;
use PHPUnit\Framework\TestCase;

/**
 * When the connection monitor sees a server answer that a run or a scan could not read, Get Recent
 * Changes from Managers and Servers runs once for that server, so a folder its changes name never
 * waits for a run that does not come while the task's schedule is off. One run starts for one debt,
 * none while a run of the task waits or works, and none for a server owed nothing.
 */
final class OwedRecentChangesReadLauncherTest extends TestCase
{
    private SqliteConnection $db;
    private OwedRecentChangesReads $owed;
    private int $active = 0;
    private bool $launchFails = false;

    /** @var list<array<mixed>> */
    private array $launched = [];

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

    public function testAServerOwedAReadThatAnswersGetsOneRunOfItsOwn(): void
    {
        self::assertTrue($this->owed->owe(['plex_main'])->isSuccess());
        $launcher = $this->launcher();

        $launcher->answered(self::plex());
        $launcher->answered(self::plex());

        self::assertCount(1, $this->launched, 'The next check starts no second run while the first waits.');
        self::assertSame((new TaskRegistry())->keyFor(RecentChangesSyncSystemTask::class), $this->launched[0]['task_key']);
        self::assertSame('auto', $this->launched[0]['trigger_source']);
        self::assertSame(['only_connection' => 'plex_main'], $this->launched[0]['options']);
        self::assertSame('Reads the recent changes of Lab Plex, which answers again after a read of them failed.', $this->launched[0]['target_summary']);
    }

    public function testAServerOwedNothingGetsNoRun(): void
    {
        $this->launcher()->answered(self::plex());

        self::assertSame([], $this->launched);
    }

    public function testNoRunStartsWhileARunOfTheTaskWaitsOrWorks(): void
    {
        self::assertTrue($this->owed->owe(['plex_main'])->isSuccess());
        $this->active = 1;
        $launcher = $this->launcher();

        $launcher->answered(self::plex());
        self::assertSame([], $this->launched);

        $this->active = 0;
        $launcher->answered(self::plex());
        self::assertCount(1, $this->launched, 'The debt still holds once that run ended without reading the server.');
    }

    public function testARunThatFailsAgainOwesTheServerAnewAndTheNextAnswerStartsAnother(): void
    {
        self::assertTrue($this->owed->owe(['plex_main'])->isSuccess());
        $launcher = $this->launcher();
        $launcher->answered(self::plex());

        self::assertTrue($this->owed->owe(['plex_main'])->isSuccess());
        $launcher->answered(self::plex());

        self::assertCount(2, $this->launched);
    }

    public function testALaunchThatFailsGivesTheDebtBack(): void
    {
        self::assertTrue($this->owed->owe(['plex_main'])->isSuccess());
        $this->launchFails = true;
        $launcher = $this->launcher();
        $launcher->answered(self::plex());

        $this->launchFails = false;
        $launcher->answered(self::plex());

        self::assertCount(2, $this->launched);
    }

    public function testAConnectionWithNoChangeFeedGetsNoRun(): void
    {
        self::assertTrue($this->owed->owe(['radarr_main'])->isSuccess());

        $this->launcher()->answered(new Connection('radarr_main', 'Radarr', 'radarr', true, '127.0.0.1', 7878, false, '', 'key-for-a-test', ''));

        self::assertSame([], $this->launched);
    }

    private function launcher(): OwedRecentChangesReadLauncher
    {
        $sync = self::createStub(RecentChangesSync::class);
        $sync->method('feedConnections')->willReturn([self::plex()]);
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturnCallback(fn(): Result => Result::successWithInt($this->active));
        $start = self::createStub(AfterStartupLauncher::class);
        $start->method('launch')->willReturnCallback(function (array $input): Result {
            $this->launched[] = $input;

            return $this->launchFails ? Result::databaseFailure('The queue did not take the run.') : Result::successWithInt(40);
        });

        return new OwedRecentChangesReadLauncher($this->owed, $sync, $start, new TaskRegistry(), $jobs, new ResultHandler(self::createStub(LoggerInterface::class)));
    }

    private static function plex(): Connection
    {
        return new Connection('plex_main', 'Lab Plex', 'plex', true, '127.0.0.1', 32400, false, '', 'key-for-a-test', '');
    }
}
