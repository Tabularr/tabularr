<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\DatabaseDamageMarker;
use App\Core\Database\DatabaseFileInspector;
use App\Core\Database\DatabaseFileState;
use App\Core\Database\DatabaseOpenedRecord;
use App\Core\Database\DatabaseRecoveryLock;
use App\Core\Database\DatabaseStartupCheck;
use App\Core\Database\MainDatabasePermit;
use App\Core\Database\NewDatabaseConsent;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFileSwap;
use App\Core\Database\SqliteIntegrityCheck;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\LogLevel;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\DatabaseFileFixtures;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Which database files stop a start, which go on, and what happens to a damaged runtime.db.
 */
final class DatabaseStartupCheckTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;
    private string $main;
    private string $runtime;
    private NewDatabaseConsent $consent;
    private DatabaseOpenedRecord $opened;
    private SpyLogger $logger;
    private MainDatabasePermit $permit;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('startup-check');
        $this->main = $this->dir . '/tabularr.db';
        $this->runtime = $this->dir . '/runtime.db';
        $this->consent = NewDatabaseConsent::in($this->dir . '/runtime');
        $this->opened = DatabaseOpenedRecord::in($this->dir . '/runtime');
        $this->logger = new SpyLogger();
        $this->permit = new MainDatabasePermit();
    }

    public function testSoundFilesGoOnAndClearAnEarlierConsent(): void
    {
        DatabaseFileFixtures::usable($this->main);
        DatabaseFileFixtures::usable($this->runtime);
        $this->consent->grant();

        self::assertNull($this->check()->run($this->main, $this->runtime));
        self::assertFalse($this->consent->granted());
        self::assertSame($this->main, $this->opened->databasePath());
    }

    public function testAMissingDatabaseOnANewInstallGoesOn(): void
    {
        self::assertNull($this->check()->run($this->main, $this->runtime));
        self::assertSame(SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE, $this->permit->openFlags());
    }

    /** Docker's first start may find a runtime.db an earlier attempt made and never filled. */
    public function testARuntimeDatabaseWithNoTablesSaysNothing(): void
    {
        file_put_contents($this->runtime, '');
        self::assertNull($this->check()->run($this->main, $this->runtime));

        DatabaseFileFixtures::headerOnly($this->runtime);
        self::assertNull($this->check()->run($this->main, $this->runtime));
    }

    public function testAMissingDatabaseThatOpenedHereBeforeStopsWithChoices(): void
    {
        $this->opened->record($this->main);

        $unavailable = $this->check()->run($this->main, $this->runtime);

        self::assertNotNull($unavailable);
        self::assertSame(DatabaseFileState::Missing, $unavailable->inspection->state);
        self::assertTrue($unavailable->offersChoices);
        self::assertTrue($this->check()->look($this->main, $this->runtime)->unavailable->offersChoices ?? false);
    }

    /** The record went with a wiped runtime folder, and runtime.db still says a database was here. */
    public function testAMissingDatabaseBesideARuntimeDatabaseWithTablesStopsWithChoices(): void
    {
        DatabaseFileFixtures::usable($this->runtime);

        $unavailable = $this->check()->run($this->main, $this->runtime);

        self::assertNotNull($unavailable);
        self::assertTrue($unavailable->offersChoices);
        self::assertTrue($this->check()->look($this->main, $this->runtime)->unavailable->offersChoices ?? false);

        $this->consent->grant();
        self::assertNull($this->check()->run($this->main, $this->runtime));
    }

    public function testAMissingDatabaseBesideADamagedRuntimeDatabaseStopsWithChoices(): void
    {
        DatabaseFileFixtures::garbage($this->runtime);

        self::assertTrue($this->check()->run($this->main, $this->runtime)->offersChoices ?? false);
        self::assertFileExists($this->runtime);
    }

    public function testAnEmptyDatabaseGoesOnOnceConsentIsGiven(): void
    {
        file_put_contents($this->main, '');
        $this->opened->record($this->main);
        $this->consent->grant();

        self::assertNull($this->check()->run($this->main, $this->runtime));
    }

    public function testADatabaseWithNoTablesStopsLikeAMissingOne(): void
    {
        DatabaseFileFixtures::headerOnly($this->main);
        $this->opened->record($this->main);

        $unavailable = $this->check()->run($this->main, $this->runtime);

        self::assertNotNull($unavailable);
        self::assertSame(DatabaseFileState::Empty, $unavailable->inspection->state);
        self::assertTrue($unavailable->offersChoices);
    }

    public function testADatabaseWithNoTablesOnANewInstallGoesOn(): void
    {
        DatabaseFileFixtures::headerOnly($this->main);

        self::assertNull($this->check()->run($this->main, $this->runtime));
        self::assertSame(SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE, $this->permit->openFlags());
    }

    public function testASoundDatabaseMayBeOpenedAndNotCreated(): void
    {
        DatabaseFileFixtures::usable($this->main);

        $this->check()->run($this->main, $this->runtime);

        self::assertSame(SQLITE3_OPEN_READWRITE, $this->permit->openFlags());
    }

    public function testAStoppedStartMayNotOpenTheDatabaseUntilACheckPasses(): void
    {
        $this->opened->record($this->main);
        $unavailable = $this->check()->run($this->main, $this->runtime);
        self::assertNotNull($unavailable);
        self::assertSame($unavailable->message(), $this->refusal());

        $this->consent->grant();
        $this->check()->run($this->main, $this->runtime);
        self::assertSame(SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE, $this->permit->openFlags());
    }

    public function testARuntimeDatabaseThatStopsTheStartRefusesTheMainOneToo(): void
    {
        DatabaseFileFixtures::usable($this->main);
        mkdir($this->runtime);

        $this->check()->run($this->main, $this->runtime);

        self::assertNotSame('', $this->refusal());
    }

    public function testALookChangesNothingAndLetsNothingOpen(): void
    {
        DatabaseFileFixtures::usable($this->main);
        DatabaseFileFixtures::garbage($this->runtime);
        $this->consent->grant();

        $look = $this->check()->look($this->main, $this->runtime);

        self::assertNull($look->unavailable);
        self::assertSame(DatabaseFileState::Usable, $look->main->state);
        self::assertFileExists($this->runtime, 'A look does not set a damaged runtime.db aside.');
        self::assertTrue($this->consent->granted());
        self::assertFalse($this->opened->exists());
        self::assertStringContainsString('only looks at it', $this->refusal());
    }

    public function testALookStopsWhereAStartStops(): void
    {
        $this->opened->record($this->main);
        self::assertTrue($this->check()->look($this->main, $this->runtime)->unavailable->offersChoices ?? false);

        DatabaseFileFixtures::usable($this->main);
        mkdir($this->runtime);
        $unavailable = $this->check()->look($this->main, $this->runtime)->unavailable;
        self::assertSame($this->runtime, $unavailable?->inspection->path);
        self::assertFalse($unavailable->offersChoices);
    }

    public function testADamagedDatabaseStopsWithChoicesAndIsLeftInPlace(): void
    {
        DatabaseFileFixtures::schemaDamaged($this->main);
        $before = (string) file_get_contents($this->main);

        $unavailable = $this->check()->run($this->main, $this->runtime);

        self::assertNotNull($unavailable);
        self::assertSame(DatabaseFileState::Damaged, $unavailable->inspection->state);
        self::assertTrue($unavailable->offersChoices);
        self::assertSame($before, file_get_contents($this->main));
        self::assertStringContainsString('or run bin/restore-backup.php.', $unavailable->message());
    }

    public function testADatabaseThatCannotBeOpenedStopsWithoutChoices(): void
    {
        mkdir($this->main);

        $unavailable = $this->check()->run($this->main, $this->runtime);

        self::assertNotNull($unavailable);
        self::assertFalse($unavailable->offersChoices);
        self::assertStringContainsString('can read and write them, then start Tabularr again.', $unavailable->message());
    }

    public function testADamagedRuntimeDatabaseIsSetAsideAndTheStartGoesOn(): void
    {
        DatabaseFileFixtures::usable($this->main);
        DatabaseFileFixtures::garbage($this->runtime);
        $before = (string) file_get_contents($this->runtime);

        self::assertNull($this->check()->run($this->main, $this->runtime));

        self::assertFileDoesNotExist($this->runtime);
        $kept = glob($this->runtime . SqliteFileSwap::SET_ASIDE_INFIX . '*') ?: [];
        self::assertCount(1, $kept);
        self::assertSame($before, file_get_contents($kept[0]));
        self::assertStringContainsString('set the file aside at ' . $kept[0], implode("
", $this->logger->messagesAt(LogLevel::Warning)));
    }

    /**
     * A runtime.db that opens but is damaged deeper in, as Optimize Databases found it, is what
     * the Health row tells a person to restart for, so the start checks it and sets it aside.
     */
    public function testARuntimeDatabaseTheDamageReportNamesIsCheckedAndSetAside(): void
    {
        DatabaseFileFixtures::usable($this->main);
        DatabaseFileFixtures::dataDamaged($this->runtime);
        $marker = DatabaseDamageMarker::in($this->dir . '/runtime');
        $marker->narrow([$this->runtime], 'Page 20: btreeInitPage() returns error code 11');

        self::assertNull($this->check()->run($this->main, $this->runtime));

        self::assertFileDoesNotExist($this->runtime);
        self::assertCount(1, glob($this->runtime . SqliteFileSwap::SET_ASIDE_INFIX . '*') ?: []);
        self::assertNull($marker->read());
        self::assertStringContainsString('runtime.db failed its integrity check: ', implode("\n", $this->logger->messagesAt(LogLevel::Warning)));
    }

    /**
     * A runtime.db that another process of Tabularr still has open is left in place, with its
     * report, because that process would go on writing into the file set aside while every
     * later process wrote into a new one. The start after the last of them ends sets it aside.
     */
    public function testARuntimeDatabaseAnotherProcessHoldsWaitsForTheNextStart(): void
    {
        DatabaseFileFixtures::usable($this->main);
        DatabaseFileFixtures::dataDamaged($this->runtime);
        $holder = new SqliteConnection($this->runtime);
        $holder->exec('PRAGMA journal_mode=WAL');
        $holder->querySingle('SELECT count(*) FROM sqlite_master');
        $marker = DatabaseDamageMarker::in($this->dir . '/runtime');
        $marker->narrow([$this->runtime], 'Page 20: btreeInitPage() returns error code 11');

        try {
            self::assertNull($this->check()->run($this->main, $this->runtime));
        } finally {
            $holder->close();
        }

        self::assertFileExists($this->runtime);
        self::assertSame([], glob($this->runtime . SqliteFileSwap::SET_ASIDE_INFIX . '*') ?: []);
        self::assertSame([$this->runtime], $marker->read()['databases'] ?? null);
        self::assertStringContainsString('another process of Tabularr still has it open', implode("\n", $this->logger->messagesAt(LogLevel::Info)));
    }

    /** A sound runtime.db was not the damaged file, so the report goes and the file stays. */
    public function testASoundRuntimeDatabaseTheDamageReportNamesStaysAndTheReportGoes(): void
    {
        DatabaseFileFixtures::usable($this->main);
        DatabaseFileFixtures::usable($this->runtime);
        $marker = DatabaseDamageMarker::in($this->dir . '/runtime');
        $marker->record([$this->runtime], 'malformed');

        self::assertNull($this->check()->run($this->main, $this->runtime));

        self::assertFileExists($this->runtime);
        self::assertNull($marker->read());
    }

    /** A report that names tabularr.db too is not acted on at a start, because Optimize Databases tells the files apart. */
    public function testAReportOfBothFilesLeavesRuntimeDatabaseInPlace(): void
    {
        DatabaseFileFixtures::usable($this->main);
        DatabaseFileFixtures::dataDamaged($this->runtime);
        $marker = DatabaseDamageMarker::in($this->dir . '/runtime');
        $marker->record([$this->main, $this->runtime], 'malformed');

        self::assertNull($this->check()->run($this->main, $this->runtime));

        self::assertFileExists($this->runtime);
        self::assertNotNull($marker->read());
    }

    public function testARuntimeDatabaseThatCannotBeOpenedStopsWithoutChoices(): void
    {
        DatabaseFileFixtures::usable($this->main);
        mkdir($this->runtime);

        $unavailable = $this->check()->run($this->main, $this->runtime);

        self::assertNotNull($unavailable);
        self::assertSame($this->runtime, $unavailable->inspection->path);
        self::assertFalse($unavailable->offersChoices);
    }

    public function testSetAsideMovesTheSidecarsAndNeverReusesAName(): void
    {
        DatabaseFileFixtures::usable($this->main);
        file_put_contents($this->main . '-wal', 'wal');
        file_put_contents($this->main . '-shm', 'shm');

        $first = SqliteFileSwap::setAside($this->main);
        DatabaseFileFixtures::usable($this->main);
        $second = SqliteFileSwap::setAside($this->main);

        self::assertTrue($first->isSuccess() && $second->isSuccess());
        self::assertFileExists($first->getValue());
        self::assertSame('wal', file_get_contents($first->getValue() . '-wal'));
        self::assertSame('shm', file_get_contents($first->getValue() . '-shm'));
        self::assertFileExists($second->getValue());
        self::assertNotSame($first->getValue(), $second->getValue());
        self::assertFileDoesNotExist($this->main);
    }

    public function testSetAsideOfAMissingFileKeepsNothing(): void
    {
        $result = SqliteFileSwap::setAside($this->main);

        self::assertTrue($result->isSuccess());
        self::assertSame('', $result->getValue());
    }

    private function refusal(): string
    {
        try {
            $this->permit->openFlags();
        } catch (\RuntimeException $refused) {
            $this->logger->error($refused->getMessage());

            return $refused->getMessage();
        }

        return '';
    }

    private function check(): DatabaseStartupCheck
    {
        return new DatabaseStartupCheck(
            new DatabaseFileInspector($this->logger),
            $this->consent,
            $this->opened,
            $this->logger,
            new ResultHandler($this->logger),
            DatabaseRecoveryLock::in($this->dir . '/runtime'),
            $this->permit,
            DatabaseDamageMarker::in($this->dir . '/runtime'),
            new SqliteIntegrityCheck(new SqliteRunnerFactory(), $this->logger),
        );
    }
}
