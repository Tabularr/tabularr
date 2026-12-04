<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\OutgoingBackup;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFileSwap;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\ParkedCompanions;
use Tests\Support\Database\SqliteSwapFaults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Pins a swap inside the running app against a power cut, a parked restore against one that
 * replaces it, and a Cancel against a start that is landing it.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SqliteFileSwapInPlaceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const array LANDING = [
        SqliteFileSwap::APPLICABLE_CONFIG_SUFFIX  => 'settings',
        SqliteFileSwap::APPLICABLE_SERVING_SUFFIX => 'serving',
        SqliteFileSwap::APPLICABLE_REPORT_SUFFIX  => 'report',
    ];

    private const array COMPANIONS = [
        SqliteFileSwap::PENDING_CONFIG_SUFFIX  => 'settings',
        SqliteFileSwap::PENDING_SERVING_SUFFIX => 'serving',
        SqliteFileSwap::PENDING_REPORT_SUFFIX  => 'report',
    ];

    private string $live;
    private string $incoming;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Database/SqliteSwapFaults.php';
        $this->live = $this->createTemporaryDirectory('swap-in-place') . '/live.db';
        $this->incoming = SqliteFileSwap::stagingPath($this->live);
        $this->database($this->incoming, 'incoming');
    }

    protected function tearDown(): void
    {
        SqliteSwapFaults::$renameFrom = '';
        SqliteSwapFaults::$unlinkPath = '';
        SqliteSwapFaults::$refuseLink = false;
        SqliteSwapFaults::$refuseRename = null;
        SqliteFileSwap::resetForTests();
    }

    /** @return iterable<string, array{int, bool, bool}> The renames before the death, whether links work, and whether it landed. */
    public static function deaths(): iterable
    {
        foreach ([true, false] as $links) {
            $with = $links ? '' : ', with no hard links';
            $landing = $links ? 3 : 4;
            yield 'after the journal was written' . $with => [1, $links, false];
            yield 'after the outgoing -wal moved' . $with => [2, $links, false];
            if (!$links) {
                yield 'after the outgoing database moved' . $with => [3, $links, false];
            }
            yield 'after the restored database landed' . $with => [$landing, $links, true];
            yield 'after the landing was recorded' . $with => [$landing + 1, $links, true];
        }
    }

    /**
     * A power cut at any rename of a swap inside the app leaves the next start one whole database:
     * the outgoing one with its last committed row, or the restored one with its settings.
     */
    #[DataProvider('deaths')]
    public function testAPowerCutBetweenTheRenamesLosesNothing(int $renames, bool $links, bool $landed): void
    {
        $this->outgoingWithACommittedWal();
        $this->dieIn('\App\Core\Database\SqliteFileSwap::swapIntoPlace(' . var_export($this->incoming, true) . ', ' . var_export($this->live, true) . ', ' . var_export(self::LANDING, true) . ');', $renames, $links);

        $settled = SqliteFileSwap::applyPending($this->live);

        self::assertSame($landed, $settled?->isSuccess() ?? false);
        self::assertSame($landed ? 'incoming' : 'committed in the wal', $this->value($this->live));
        foreach (self::LANDING as $suffix => $contents) {
            self::assertSame($landed ? $contents : false, is_file($this->live . $suffix) ? file_get_contents($this->live . $suffix) : false);
        }
        self::assertSame([], glob($this->live . '.swap-*') ?: []);
        self::assertNull(SqliteFileSwap::applyPending($this->live), 'it is settled once');
    }

    /** @return iterable<string, array{int, bool, bool}> The renames before the death, whether links work, and whether it landed. */
    public static function deathsKeepingTheOutgoing(): iterable
    {
        foreach ([true, false] as $links) {
            $with = $links ? '' : ', with no hard links';
            $landing = $links ? 4 : 5;
            yield 'after the journal was written' . $with => [1, $links, false];
            yield 'after the other database moved aside' . $with => [2, $links, false];
            yield 'after the outgoing -wal moved' . $with => [3, $links, false];
            if (!$links) {
                yield 'after the outgoing database moved' . $with => [4, $links, false];
            }
            yield 'after the restored database landed' . $with => [$landing, $links, true];
            yield 'after the outgoing database was set aside' . $with => [$landing + 1, $links, true];
        }
    }

    /**
     * A swap that keeps the outgoing database and moves another one aside with it is finished by
     * the next start with both kept, or taken back with both in place, wherever a power cut ends it.
     */
    #[DataProvider('deathsKeepingTheOutgoing')]
    public function testAPowerCutInASwapThatKeepsTheOutgoingLosesNothing(int $renames, bool $links, bool $landed): void
    {
        $this->outgoingWithACommittedWal();
        $other = dirname($this->live) . '/other.db';
        $this->database($other, 'other');
        $setAside = [
            $this->live => SqliteFileSwap::setAsidePathFor($this->live),
            $other      => SqliteFileSwap::setAsidePathFor($other),
        ];
        $this->dieIn(
            '\App\Core\Database\SqliteFileSwap::swapIntoPlace(' . var_export($this->incoming, true) . ', ' . var_export($this->live, true)
            . ', [], ' . var_export($setAside, true) . ');',
            $renames,
            $links,
        );

        SqliteFileSwap::applyPending($this->live);

        if ($landed) {
            self::assertSame(['incoming', 'committed in the wal', 'other'], [$this->value($this->live), $this->value($setAside[$this->live]), $this->value($setAside[$other])]);
            self::assertFileDoesNotExist($other);
        } else {
            self::assertSame(['committed in the wal', 'other', 'incoming'], [$this->value($this->live), $this->value($other), $this->value($this->incoming)]);
            self::assertSame([], glob($this->live . SqliteFileSwap::SET_ASIDE_INFIX . '*') ?: []);
            self::assertSame([], glob($other . SqliteFileSwap::SET_ASIDE_INFIX . '*') ?: []);
        }
        self::assertSame([], glob($this->live . '.swap-*') ?: []);
        self::assertNull(SqliteFileSwap::applyPending($this->live), 'it is settled once');
    }

    /** A swap that keeps the outgoing database leaves it, with its -wal, at the name it was given. */
    public function testAFinishedSwapKeepsTheOutgoingDatabaseWhereItWasTold(): void
    {
        $this->outgoingWithACommittedWal();
        $keptAt = SqliteFileSwap::setAsidePathFor($this->live);

        self::assertTrue(SqliteFileSwap::swapIntoPlace($this->incoming, $this->live, [], [$this->live => $keptAt])->isSuccess());

        self::assertSame(['incoming', 'committed in the wal'], [$this->value($this->live), $this->value($keptAt)]);
        self::assertFileDoesNotExist(SqliteFileSwap::journalPath($this->live));
    }

    /** A set-aside name outside the database's folder, or one that is taken, is refused before anything moves. */
    public function testASetAsideNameThatIsNotFreeIsRefused(): void
    {
        $this->database($this->live, 'live');
        $taken = SqliteFileSwap::setAsidePathFor($this->live);
        touch($taken);

        $refused = SqliteFileSwap::swapIntoPlace($this->incoming, $this->live, [], [$this->live => $taken]);
        $outside = SqliteFileSwap::swapIntoPlace($this->incoming, $this->live, [], [$this->live => sys_get_temp_dir() . '/live.db.set-aside-x']);

        self::assertTrue($refused->isFailure());
        self::assertTrue($outside->isFailure());
        self::assertSame(['live', 'incoming'], [$this->value($this->live), $this->value($this->incoming)]);
        self::assertFileDoesNotExist(SqliteFileSwap::journalPath($this->live));
    }

    /**
     * A recovery restore sets the database aside before its swap, so a swap stopped after its
     * journal has nothing to put back. The start finishes it, and the database name is not left empty.
     */
    public function testAStoppedSwapWithNothingToPutBackIsFinished(): void
    {
        $this->dieIn('\App\Core\Database\SqliteFileSwap::swapIntoPlace(' . var_export($this->incoming, true) . ', ' . var_export($this->live, true) . ');', 1, true);
        self::assertFileDoesNotExist($this->live);

        $settled = SqliteFileSwap::applyPending($this->live);

        self::assertTrue($settled?->isSuccess());
        self::assertSame('incoming', $this->value($this->live));
        self::assertFileDoesNotExist($this->incoming);
        self::assertFileDoesNotExist(SqliteFileSwap::journalPath($this->live));
        self::assertNull(SqliteFileSwap::applyPending($this->live), 'it is settled once');
    }

    /** An empty file at the database name holds nothing to put back, so the swap is finished over it. */
    public function testAStoppedSwapIsFinishedOverAnEmptyDatabaseFile(): void
    {
        $this->dieIn('\App\Core\Database\SqliteFileSwap::swapIntoPlace(' . var_export($this->incoming, true) . ', ' . var_export($this->live, true) . ');', 1, true);
        touch($this->live);

        self::assertTrue(SqliteFileSwap::applyPending($this->live)?->isSuccess());

        self::assertSame('incoming', $this->value($this->live));
        self::assertFileDoesNotExist($this->incoming);
    }

    /** @return iterable<string, array{string}> What makes a stopped swap with no outgoing database unsafe to finish. */
    public static function unsafeToFinish(): iterable
    {
        yield 'the incoming file changed since the journal' => ['changed'];
        yield 'a -wal stands at the database name' => ['wal'];
        yield 'a -shm stands at the database name' => ['shm'];
    }

    /** A stopped swap is taken back as before when finishing it could land the wrong bytes. */
    #[DataProvider('unsafeToFinish')]
    public function testAStoppedSwapIsTakenBackWhenFinishingItIsUnsafe(string $case): void
    {
        $this->dieIn('\App\Core\Database\SqliteFileSwap::swapIntoPlace(' . var_export($this->incoming, true) . ', ' . var_export($this->live, true) . ');', 1, true);
        match ($case) {
            'changed' => file_put_contents($this->incoming, 'more bytes', FILE_APPEND),
            'wal'     => file_put_contents($this->live . '-wal', 'a stale log'),
            default   => file_put_contents($this->live . '-shm', 'a stale index'),
        };

        self::assertNull(SqliteFileSwap::applyPending($this->live));

        self::assertFileDoesNotExist($this->live);
        self::assertFileExists($this->incoming);
        self::assertFileDoesNotExist(SqliteFileSwap::journalPath($this->live));
    }

    /** An app that died after it wrote the restored database leaves the settings to the next start. */
    public function testAnAppThatDiedWhileItAppliedTheSettingsLeavesThemToTheNextStart(): void
    {
        $this->outgoingWithACommittedWal();
        ParkedCompanions::config($this->live, 'the settings of a restore parked earlier');
        $this->database(SqliteFileSwap::pendingPath($this->live), 'parked earlier');
        self::assertTrue(SqliteFileSwap::swapIntoPlace($this->incoming, $this->live, self::LANDING)->isSuccess());
        $opened = new SqliteConnection($this->live);
        $opened->exec("UPDATE marker SET value = 'written since'");
        $opened->close();
        SqliteFileSwap::resetForTests();

        file_put_contents(SqliteFileSwap::journalPath($this->live) . '.tmp', 'a record a power cut ended');
        self::assertTrue(SqliteFileSwap::applyPending($this->live)?->isSuccess());

        self::assertFileDoesNotExist(SqliteFileSwap::journalPath($this->live) . '.tmp');
        self::assertSame('written since', $this->value($this->live));
        self::assertSame('settings', file_get_contents(SqliteFileSwap::applicableConfigPath($this->live)));
        self::assertSame([], glob($this->live . '.pending-restore*') ?: [], 'the restore parked earlier is superseded');
    }

    /** Nothing parks over a swap that landed and was never finished, because the next start would drop it. */
    public function testNoRestoreParksBesideASwapThatWasNotFinished(): void
    {
        $this->outgoingWithACommittedWal();
        self::assertTrue(SqliteFileSwap::swapIntoPlace($this->incoming, $this->live, self::LANDING)->isSuccess());
        SqliteFileSwap::leaveToNextStart($this->live);
        $newer = SqliteFileSwap::stagingPath($this->live);
        $this->database($newer, 'newer');

        $parked = SqliteFileSwap::park($newer, $this->live, self::COMPANIONS);

        self::assertTrue($parked->isFailure());
        self::assertSame(['newer', []], [$this->value($newer), glob($this->live . '.pending-restore*') ?: []]);
        self::assertTrue(SqliteFileSwap::applyPending($this->live)?->isSuccess());
        self::assertSame('incoming', $this->value($this->live));
    }

    /** A start beside an app that is still applying the settings settles nothing. */
    public function testAStartLeavesASwapInsideTheAppAlone(): void
    {
        $this->outgoingWithACommittedWal();
        self::assertTrue(SqliteFileSwap::swapIntoPlace($this->incoming, $this->live, self::LANDING)->isSuccess());

        self::assertSame('1', $this->inAnotherProcess(
            'echo \App\Core\Database\SqliteFileSwap::applyPending(' . var_export($this->live, true) . ') === null ? 1 : 0;',
        ));
        self::assertFileExists(SqliteFileSwap::journalPath($this->live));
        self::assertFileDoesNotExist(SqliteFileSwap::applicableConfigPath($this->live));

        SqliteFileSwap::finishInPlace($this->live);
        self::assertFileDoesNotExist(SqliteFileSwap::journalPath($this->live));
        self::assertNull(SqliteFileSwap::applyPending($this->live));
        self::assertFileDoesNotExist(SqliteFileSwap::applicableConfigPath($this->live));
    }

    /** A journal nobody can remove applies the settings no second time. */
    public function testAFinishedSwapWhoseJournalStaysAppliesNothingAtTheNextStart(): void
    {
        $this->outgoingWithACommittedWal();
        self::assertTrue(SqliteFileSwap::swapIntoPlace($this->incoming, $this->live, self::LANDING)->isSuccess());
        SqliteSwapFaults::$unlinkPath = SqliteFileSwap::journalPath($this->live);
        SqliteFileSwap::finishInPlace($this->live);
        SqliteSwapFaults::$unlinkPath = '';

        self::assertNull(SqliteFileSwap::applyPending($this->live));
        self::assertFileDoesNotExist(SqliteFileSwap::applicableConfigPath($this->live));
        self::assertFileDoesNotExist(SqliteFileSwap::journalPath($this->live));
    }

    /** A refused swap leaves no journal, and one that cannot record itself does not begin. */
    public function testARefusedSwapLeavesNoJournal(): void
    {
        $this->outgoingWithACommittedWal();
        SqliteSwapFaults::$renameFrom = $this->incoming;
        $refused = SqliteFileSwap::swapIntoPlace($this->incoming, $this->live, self::LANDING);
        SqliteSwapFaults::$renameFrom = SqliteFileSwap::journalPath($this->live) . '.tmp';
        $unrecorded = SqliteFileSwap::swapIntoPlace($this->incoming, $this->live, self::LANDING);

        self::assertTrue($refused->isFailure());
        self::assertTrue($unrecorded->isFailure());
        self::assertSame(HostPlatform::current()->isWindows() ? LogLevel::Verbose : LogLevel::Error, $refused->getLogLevel(), 'a clean refusal is the normal case on Windows');
        self::assertSame(LogLevel::Error, $unrecorded->getLogLevel());
        self::assertSame(['committed in the wal', 'incoming', []], [$this->value($this->live), $this->value($this->incoming), glob($this->live . '.swap-*') ?: []]);
    }

    /** A rollback that is refused is an error on every platform, keeps its journal, and stops the next swap. */
    public function testARefusedRollbackIsAnErrorAndTheNextStartPutsTheWalBack(): void
    {
        $this->outgoingWithACommittedWal();
        $wal = $this->live . '-wal';
        SqliteSwapFaults::$renameFrom = $this->incoming;
        SqliteSwapFaults::$refuseRename = static fn(string $from, string $to): bool => $to === $wal;
        $refused = SqliteFileSwap::swapIntoPlace($this->incoming, $this->live, self::LANDING);
        SqliteSwapFaults::$renameFrom = '';
        SqliteSwapFaults::$refuseRename = null;

        self::assertTrue($refused->isFailure());
        self::assertSame(LogLevel::Error, $refused->getLogLevel());
        self::assertTrue(SqliteFileSwap::swapIntoPlace($this->incoming, $this->live)->isFailure(), 'no swap begins over an unsettled one');
        self::assertNull(SqliteFileSwap::applyPending($this->live));
        self::assertSame('committed in the wal', $this->value($this->live));
    }

    /** @return iterable<string, array{string}> A path whose rename is refused while a restore replaces a parked one. */
    public static function refusedParkings(): iterable
    {
        yield 'the new database' => ['incoming'];
        yield 'the older database' => [SqliteFileSwap::PENDING_SUFFIX];
        yield 'the older settings' => [SqliteFileSwap::PENDING_CONFIG_SUFFIX];
        yield 'the older report' => [SqliteFileSwap::PENDING_REPORT_SUFFIX];
    }

    /** A waiting restore that cannot be replaced is kept, with everything parked with it. */
    #[DataProvider('refusedParkings')]
    public function testAWaitingRestoreThatCannotBeReplacedIsKept(string $refused): void
    {
        $this->parkAnOlderRestore();
        SqliteSwapFaults::$renameFrom = $refused === 'incoming' ? $this->incoming : $this->live . $refused;

        $parked = SqliteFileSwap::park($this->incoming, $this->live, self::COMPANIONS);

        self::assertTrue($parked->isFailure());
        self::assertStringEndsWith('An earlier restore still waits for the next start.', $parked->getMessage());
        $this->assertTheOlderRestoreWaits();
        self::assertSame('incoming', $this->value($this->incoming));
    }

    /** @return iterable<string, array{int, bool}> The renames before the death, and whether the new restore was parked. */
    public static function parkingDeaths(): iterable
    {
        yield 'after the older settings moved' => [1, false];
        yield 'after the older report moved' => [2, false];
        yield 'after the older database moved' => [3, false];
        yield 'after the new database was parked' => [4, true];
    }

    /** A power cut while one restore replaces another leaves the next start one of them, whole. */
    #[DataProvider('parkingDeaths')]
    public function testAPowerCutWhileARestoreReplacesAWaitingOneLeavesOneWhole(int $renames, bool $parked): void
    {
        $this->database($this->live, 'live');
        $this->parkAnOlderRestore();
        $this->dieIn('\App\Core\Database\SqliteFileSwap::park(' . var_export($this->incoming, true) . ', ' . var_export($this->live, true) . ', ' . var_export(self::COMPANIONS, true) . ');', $renames, true);

        self::assertTrue(SqliteFileSwap::applyPending($this->live)?->isSuccess());

        $serving = SqliteFileSwap::applicableServingPath($this->live);
        self::assertSame(
            $parked ? ['incoming', 'settings', 'serving', 'report'] : ['older', 'older settings', false, 'older report'],
            [
                $this->value($this->live),
                file_get_contents(SqliteFileSwap::applicableConfigPath($this->live)),
                is_file($serving) ? file_get_contents($serving) : false,
                file_get_contents(SqliteFileSwap::applicableReportPath($this->live)),
            ],
        );
        self::assertSame([], glob($this->live . '*' . SqliteFileSwap::OLDER_SUFFIX) ?: []);
    }

    /** A restore that replaces a waiting one takes nothing of it along. */
    public function testAReplacedRestoreLeavesNothingBehind(): void
    {
        $this->parkAnOlderRestore();

        $parked = SqliteFileSwap::park($this->incoming, $this->live, [SqliteFileSwap::PENDING_REPORT_SUFFIX => 'report'] + array_fill_keys(array_keys(self::COMPANIONS), ''));

        self::assertSame([], $parked->isSuccess() ? $parked->getValue() : null);
        self::assertSame('incoming', $this->value(SqliteFileSwap::pendingPath($this->live)));
        self::assertSame(
            [SqliteFileSwap::pendingPath($this->live), SqliteFileSwap::pendingReportPath($this->live)],
            glob($this->live . '.pending-restore*'),
        );
    }

    /** @return iterable<string, array{string}> A file of the older restore that cannot be removed. */
    public static function stuckLeftovers(): iterable
    {
        yield 'the older database' => [SqliteFileSwap::PENDING_SUFFIX];
        yield 'the older settings' => [SqliteFileSwap::PENDING_CONFIG_SUFFIX];
        yield 'the older report' => [SqliteFileSwap::PENDING_REPORT_SUFFIX];
    }

    /** A file of the older restore that stays never joins or replaces the newer one. */
    #[DataProvider('stuckLeftovers')]
    public function testALeftoverOfTheReplacedRestoreNeverLands(string $suffix): void
    {
        $this->database($this->live, 'live');
        $this->parkAnOlderRestore();
        SqliteSwapFaults::$unlinkPath = $this->live . $suffix . SqliteFileSwap::OLDER_SUFFIX;
        self::assertTrue(SqliteFileSwap::park($this->incoming, $this->live, self::COMPANIONS)->isSuccess());

        self::assertFalse(SqliteFileSwap::discardPending($this->live), 'one that would come back is not discarded');
        self::assertTrue(SqliteFileSwap::cancelPending($this->live, SqliteFileSwap::pendingId($this->live))->isFailure());
        SqliteSwapFaults::$unlinkPath = '';

        self::assertTrue(SqliteFileSwap::applyPending($this->live)?->isSuccess());
        self::assertSame(['incoming', 'settings', 'report'], [
            $this->value($this->live),
            file_get_contents(SqliteFileSwap::applicableConfigPath($this->live)),
            file_get_contents(SqliteFileSwap::applicableReportPath($this->live)),
        ]);
        self::assertSame([], glob($this->live . '*' . SqliteFileSwap::OLDER_SUFFIX) ?: []);
        self::assertNull(SqliteFileSwap::applyPending($this->live));
    }

    /** A Cancel takes what is left of a replaced restore along, so the next start lands nothing. */
    public function testACancelTakesTheLeftoversOfAReplacedRestoreAlong(): void
    {
        $this->database($this->live, 'live');
        $this->parkAnOlderRestore();
        $older = SqliteFileSwap::pendingPath($this->live) . SqliteFileSwap::OLDER_SUFFIX;
        SqliteSwapFaults::$unlinkPath = $older;
        self::assertTrue(SqliteFileSwap::park($this->incoming, $this->live, self::COMPANIONS)->isSuccess());
        SqliteSwapFaults::$unlinkPath = '';
        self::assertFileExists($older);

        self::assertTrue(SqliteFileSwap::cancelPending($this->live, SqliteFileSwap::pendingId($this->live))->isSuccess());

        self::assertNull(SqliteFileSwap::applyPending($this->live));
        self::assertSame(['live', []], [$this->value($this->live), glob($this->live . '.pending-restore*') ?: []]);
    }

    /** The landed report names the backup of the database it replaced, also after a death in the swap. */
    public function testTheLandedReportNamesTheBackupThatWasKept(): void
    {
        $this->database($this->live, 'live');
        $this->database(SqliteFileSwap::pendingPath($this->live), 'older');
        ParkedCompanions::report($this->live, '{"backup_name":"asked for","safety_backup_name":"from the request"}');
        $backup = dirname($this->live) . '/pre_restore_x.db.gz';
        $secure = static fn(): Result => Result::successWithObject(OutgoingBackup::at($backup));
        SqliteSwapFaults::$renameFrom = SqliteFileSwap::pendingPath($this->live);
        self::assertTrue(SqliteFileSwap::applyPending($this->live, $secure)?->isFailure());
        self::assertStringContainsString('"from the request"', (string) file_get_contents(SqliteFileSwap::pendingReportPath($this->live)), 'a refused swap names nothing');
        SqliteSwapFaults::$renameFrom = '';
        SqliteFileSwap::resetForTests();

        $this->dieIn(
            '\App\Core\Database\SqliteFileSwap::applyPending(' . var_export($this->live, true)
            . ', static fn() => \App\Core\Models\Result::successWithObject(\App\Core\Database\OutgoingBackup::at(' . var_export($backup, true) . ')));',
            2,
            true,
        );
        self::assertTrue(SqliteFileSwap::applyPending($this->live, $secure)?->isSuccess());

        self::assertSame(
            '{"safety_backup_name":"pre_restore_x","backup_name":"asked for"}',
            file_get_contents(SqliteFileSwap::applicableReportPath($this->live)),
        );
    }

    /** A companion that cannot be written is named, and the restore is parked all the same. */
    public function testACompanionThatCannotBeWrittenIsNamed(): void
    {
        mkdir(SqliteFileSwap::pendingConfigPath($this->live));

        $parked = SqliteFileSwap::park($this->incoming, $this->live, self::COMPANIONS);

        self::assertSame([SqliteFileSwap::PENDING_CONFIG_SUFFIX], $parked->isSuccess() ? $parked->getValue() : null);
        self::assertSame('incoming', $this->value(SqliteFileSwap::pendingPath($this->live)));
    }

    /** A Cancel takes the restore it names with everything parked with it, and no other one. */
    public function testACancelTakesTheRestoreItNamesAndNoOther(): void
    {
        $this->database($this->live, 'live');
        $this->parkAnOlderRestore();
        $parkedId = SqliteFileSwap::pendingId($this->live);
        self::assertNotSame('', $parkedId);

        $other = SqliteFileSwap::cancelPending($this->live, 'another');
        self::assertTrue($other->isFailure());
        $this->assertTheOlderRestoreWaits();

        $canceled = SqliteFileSwap::cancelPending($this->live, $parkedId);
        self::assertTrue($canceled->isSuccess() && $canceled->getValue());
        self::assertSame(LogLevel::Notice, $canceled->getLogLevel());
        self::assertSame(['live', []], [$this->value($this->live), glob($this->live . '.pending-restore*') ?: []]);
        self::assertSame('', SqliteFileSwap::pendingId($this->live));

        $again = SqliteFileSwap::cancelPending($this->live, $parkedId);
        self::assertTrue($again->isSuccess() && !$again->getValue());
        self::assertNull(SqliteFileSwap::applyPending($this->live));
    }

    /** A Cancel while a start is landing the restore is refused, and the restore lands whole. */
    public function testACancelDuringTheLandingIsRefusedAndTheRestoreLandsWhole(): void
    {
        $this->database($this->live, 'live');
        $this->parkAnOlderRestore();
        $parkedId = SqliteFileSwap::pendingId($this->live);
        $answers = [];
        $cancel = 'echo \App\Core\Database\SqliteFileSwap::cancelPending(' . var_export($this->live, true) . ', ' . var_export($parkedId, true) . ')->isFailure() ? 1 : 0;';

        $landed = SqliteFileSwap::applyPending($this->live, function () use (&$answers, $cancel): Result {
            $answers[] = $this->inAnotherProcess($cancel);

            return Result::successWithObject(OutgoingBackup::notNeeded());
        });

        self::assertTrue($landed?->isSuccess());
        self::assertSame(['1'], $answers);
        self::assertSame(['older', 'older settings'], [$this->value($this->live), file_get_contents(SqliteFileSwap::applicableConfigPath($this->live))]);
    }

    /** A start that comes while a Cancel holds the lock lands nothing, and a Cancel after a death in the swap is refused. */
    public function testACancelAndAStartNeverBothAct(): void
    {
        $this->database($this->live, 'live');
        $this->parkAnOlderRestore();
        $parkedId = SqliteFileSwap::pendingId($this->live);
        $held = fopen(SqliteFileSwap::applyLockPath($this->live), 'c+');
        self::assertIsResource($held);
        self::assertTrue(flock($held, LOCK_SH));
        self::assertNull(SqliteFileSwap::applyPending($this->live));
        self::assertSame('live', $this->value($this->live));
        fclose($held);
        SqliteFileSwap::resetForTests();

        $this->dieIn('\App\Core\Database\SqliteFileSwap::applyPending(' . var_export($this->live, true) . ');', 1, true);
        self::assertTrue(SqliteFileSwap::cancelPending($this->live, $parkedId)->isFailure());
        self::assertTrue(SqliteFileSwap::applyPending($this->live)?->isSuccess());
        self::assertSame('older', $this->value($this->live));
    }

    /** The outgoing database is secured before anything moves, and a no leaves the restore waiting. */
    public function testALandingWaitsForTheBackupOfTheOutgoingDatabase(): void
    {
        $this->outgoingWithACommittedWal();
        $this->parkAnOlderRestore();

        $refused = SqliteFileSwap::applyPending($this->live, static fn(): Result => Result::fileSystemFailure('No room.', LogLevel::Warning));

        self::assertTrue($refused?->isFailure());
        self::assertStringStartsWith('No room. The restore waiting at ', $refused->getMessage());
        self::assertSame(LogLevel::Warning, $refused->getLogLevel());
        self::assertSame('committed in the wal', $this->value($this->live));
        $this->assertTheOlderRestoreWaits();
    }

    /** A backup of a database that was not replaced goes again. */
    public function testARefusedSwapRemovesTheBackupItWasGiven(): void
    {
        $this->database($this->live, 'live');
        $this->parkAnOlderRestore();
        $backup = dirname($this->live) . '/backup.db.gz';
        file_put_contents($backup, 'a backup');
        SqliteSwapFaults::$renameFrom = SqliteFileSwap::pendingPath($this->live);

        self::assertTrue(SqliteFileSwap::applyPending($this->live, static fn(): Result => Result::successWithObject(OutgoingBackup::at($backup)))?->isFailure());
        self::assertFileDoesNotExist($backup);

        file_put_contents($backup, 'a backup');
        SqliteSwapFaults::$renameFrom = '';
        SqliteFileSwap::resetForTests();
        self::assertTrue(SqliteFileSwap::applyPending($this->live, static fn(): Result => Result::successWithObject(OutgoingBackup::at($backup)))?->isSuccess());
        self::assertFileExists($backup);
    }

    /** @return iterable<string, array{int|null}> The renames before a death, or null for none. */
    public static function keptDatabases(): iterable
    {
        yield 'a landing that finishes' => [null];
        yield 'a landing that dies once the database is in place' => [3];
    }

    /** A database that cannot be copied is set aside whole, also by the start that finishes the swap. */
    #[DataProvider('keptDatabases')]
    public function testADatabaseThatCannotBeCopiedIsSetAside(?int $renames): void
    {
        $this->outgoingWithACommittedWal();
        $this->parkAnOlderRestore();
        if ($renames !== null) {
            $this->dieIn(
                '\App\Core\Database\SqliteFileSwap::applyPending(' . var_export($this->live, true)
                . ', static fn() => \App\Core\Models\Result::successWithObject(\App\Core\Database\OutgoingBackup::keptAsFile()));',
                $renames,
                true,
            );
        }

        self::assertTrue(SqliteFileSwap::applyPending($this->live, static fn(): Result => Result::successWithObject(OutgoingBackup::keptAsFile()))?->isSuccess());

        $kept = array_values(array_filter(glob($this->live . SqliteFileSwap::SET_ASIDE_INFIX . '*') ?: [], static fn(string $path): bool => !str_ends_with($path, '-wal')));
        self::assertCount(1, $kept);
        self::assertSame(['older', 'committed in the wal', []], [$this->value($this->live), $this->value($kept[0]), glob($this->live . '.swap-*') ?: []]);
    }

    private function parkAnOlderRestore(): void
    {
        $this->database(SqliteFileSwap::pendingPath($this->live), 'older');
        ParkedCompanions::config($this->live, 'older settings');
        ParkedCompanions::report($this->live, 'older report');
    }

    private function assertTheOlderRestoreWaits(): void
    {
        self::assertSame('older', $this->value(SqliteFileSwap::pendingPath($this->live)));
        self::assertSame('older settings', file_get_contents(SqliteFileSwap::pendingConfigPath($this->live)));
        self::assertFileDoesNotExist(SqliteFileSwap::pendingServingPath($this->live));
        self::assertSame('older report', file_get_contents(SqliteFileSwap::pendingReportPath($this->live)));
        self::assertSame([], glob($this->live . '*' . SqliteFileSwap::OLDER_SUFFIX) ?: []);
    }

    private function database(string $path, string $value): void
    {
        $db = new SqliteConnection($path);
        $db->exec('CREATE TABLE marker (value TEXT)');
        $stmt = $db->prepare('INSERT INTO marker VALUES (:value)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':value', $value, SQLITE3_TEXT);
        $stmt->execute();
        $stmt->close();
        $db->close();
    }

    /** A live database whose last committed row is in its `-wal`. */
    private function outgoingWithACommittedWal(): void
    {
        $source = $this->live . '.source';
        $writer = new SqliteConnection($source);
        $writer->exec('PRAGMA journal_mode = WAL');
        $writer->exec('PRAGMA wal_autocheckpoint = 0');
        $writer->exec('CREATE TABLE marker (value TEXT)');
        $writer->exec("INSERT INTO marker VALUES ('original')");
        $writer->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        $writer->exec("UPDATE marker SET value = 'committed in the wal'");
        copy($source, $this->live);
        copy($source . '-wal', $this->live . '-wal');
        $writer->close();
        \unlink($source);
    }

    /** Runs the call in a process that ends, as a power cut ends one, after `$renames` renames. */
    private function dieIn(string $call, int $renames, bool $links): void
    {
        $code = sprintf(
            '$left = %d; \Tests\Support\Database\SqliteSwapFaults::$refuseLink = %s;'
            . ' \Tests\Support\Database\SqliteSwapFaults::$afterRename = static function () use (&$left): void { if (--$left === 0) { exit(9); } }; ',
            $renames,
            var_export(!$links, true),
        );
        $exit = 0;
        $this->inAnotherProcess($code . $call, $exit);
        self::assertSame(9, $exit, 'the call had fewer renames than the case expects');
    }

    /** What the code prints in a process of its own. */
    private function inAnotherProcess(string $code, int &$exit = 0): string
    {
        $root = dirname(__DIR__, 4);
        $prologue = 'require ' . var_export($root . '/vendor/autoload.php', true) . '; require ' . var_export($root . '/tests/Support/Database/SqliteSwapFaults.php', true) . '; ';
        $process = proc_open([PHP_BINARY, '-r', $prologue . $code], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);

        return $output;
    }

    /** Reads the marker through SQLite so file existence alone cannot pass a preservation check. */
    private function value(string $path): mixed
    {
        $db = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        try {
            return $db->querySingle('SELECT value FROM marker');
        } finally {
            $db->close();
        }
    }
}
