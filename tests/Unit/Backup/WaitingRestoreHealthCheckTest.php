<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Backup\RestoreLock;
use App\Backup\WaitingRestore;
use App\Backup\WaitingRestoreHealthCheck;
use App\Config\Config;
use App\Core\Database\SqliteFileSwap;
use App\Core\Health\HealthSeverity;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The Status row of a restore that waits for the next start, and its Cancel. */
final class WaitingRestoreHealthCheckTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;
    private string $database;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('waiting-restore');
        $this->database = $this->root . '/tabularr.db';
        file_put_contents($this->database, 'the current database');
    }

    protected function tearDown(): void
    {
        SqliteFileSwap::resetForTests();
    }

    public function testNothingWaitsUntilARestoreIsParked(): void
    {
        self::assertSame([], (new WaitingRestoreHealthCheck($this->waiting()))->issues());
    }

    public function testTheRowNamesTheBackupAndCancelsThisRestore(): void
    {
        $this->park('{"backup_name":"backup_of_monday"}');

        $issue = (new WaitingRestoreHealthCheck($this->waiting()))->issues()[0];

        self::assertSame([WaitingRestoreHealthCheck::KEY, HealthSeverity::Warning], [$issue->key, $issue->severity]);
        self::assertStringStartsWith('backup_of_monday replaces the database the next time Tabularr starts. Tabularr backs up', $issue->message);
        self::assertSame('/settings/status/cancel-restore', $issue->button?->url);
        self::assertSame(['restore' => SqliteFileSwap::pendingId($this->database)], $issue->button->fields);
        self::assertFalse($issue->dismissable, 'a row that can be dismissed would hide what the next start does');
    }

    public function testTheRowSaysThatNothingIsBackedUp(): void
    {
        $this->park('');

        $issue = (new WaitingRestoreHealthCheck($this->waiting(backsUp: false)))->issues()[0];

        self::assertStringStartsWith('A backup replaces the database the next time Tabularr starts. Everything done until then is lost', $issue->message);
    }

    public function testARestoreAStartIsPuttingInPlaceIsNotOffered(): void
    {
        $this->park('');
        file_put_contents(SqliteFileSwap::journalPath($this->database), '{}');

        self::assertSame([], (new WaitingRestoreHealthCheck($this->waiting()))->issues());
    }

    public function testCancelRemovesTheRestoreAndKeepsTheDatabase(): void
    {
        $this->park('{"backup_name":"backup_of_monday"}');
        $waiting = $this->waiting();

        $canceled = $waiting->cancel($waiting->id());

        self::assertTrue($canceled->isSuccess() && $canceled->getValue(), $canceled->getMessage());
        self::assertSame('the current database', file_get_contents($this->database));
        self::assertSame([], glob($this->database . '.pending-restore*') ?: []);
        self::assertSame([], (new WaitingRestoreHealthCheck($waiting))->issues());
    }

    public function testACancelBesideARunningRestoreChangesNothing(): void
    {
        $this->park('');
        $waiting = $this->waiting();
        $parkedId = $waiting->id();

        $canceled = RestoreLock::in($this->root)->run(static fn() => $waiting->cancel($parkedId), static fn() => null);

        self::assertTrue($canceled?->isFailure());
        self::assertSame('A restore is running, so the waiting one was not canceled.', $canceled->getMessage());
        self::assertSame($parkedId, $waiting->id());
    }

    private function waiting(bool $backsUp = true): WaitingRestore
    {
        putenv('TABULARR_DB_PATH');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->root);
        $config->method('settingBool')->willReturn($backsUp);

        return new WaitingRestore($config, RestoreLock::in($this->root));
    }

    private function park(string $report): void
    {
        $incoming = $this->database . '.incoming';
        file_put_contents($incoming, 'the restored database');
        self::assertTrue(SqliteFileSwap::park($incoming, $this->database, [
            SqliteFileSwap::PENDING_CONFIG_SUFFIX  => '{}',
            SqliteFileSwap::PENDING_SERVING_SUFFIX => '',
            SqliteFileSwap::PENDING_REPORT_SUFFIX  => $report,
        ])->isSuccess());
    }
}
