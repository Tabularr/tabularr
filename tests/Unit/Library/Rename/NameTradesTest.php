<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TransferOptions;
use App\Core\Models\Result;
use App\Library\Rename\HeldSidecars;
use App\Library\Rename\NameTradeEnd;
use App\Library\Rename\NameTradeMember;
use App\Library\Rename\NameTrades;
use App\Library\Rename\OwedNameTrade;
use App\Library\Rename\SidecarMove;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Library\OwedNameTradesFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Has real files trade names. A stand-in for the media manager renames a file only when it is at the
 * path it knows and the new name is free, as Sonarr does, and notes each rename.
 */
final class NameTradesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $folder;
    private OwedNameTradesFactory $owed;

    /** @var list<string> The bytes of each file the media manager renamed, in order. */
    private array $renamed = [];

    protected function setUp(): void
    {
        $this->folder = $this->createTemporaryDirectory('name-trades') . '/Season 01';
        mkdir($this->folder);
        $this->owed = new OwedNameTradesFactory();
    }

    /** @return iterable<string, array{int, int|null}> */
    public static function rings(): iterable
    {
        foreach ([2, 3, 5] as $count) {
            yield $count . ' files the media manager renames' => [$count, null];
            for ($byApp = 1; $byApp <= min(3, $count); $byApp++) {
                yield $count . ' files, of which Tabularr writes the name of number ' . $byApp => [$count, $byApp];
            }
        }
    }

    #[DataProvider('rings')]
    public function testEveryFileOfARingTakesTheNextOnesNameWithTheFilesBesideIt(int $count, ?int $byApp): void
    {
        $members = $this->ring($count, $byApp);

        $end = $this->carryOut($this->owed->trades(), $members);

        self::assertNull($end->failure);
        self::assertTrue($end->finished);
        $this->assertTraded($count, true);
        $byManager = array_values(array_filter(range(1, $count), static fn(int $number): bool => $number !== $byApp));
        sort($this->renamed);
        self::assertSame(array_map(static fn(int $number): string => 'video ' . $number, $byManager), $this->renamed, 'the media manager renames each file once, and its own bytes');
        self::assertSame(0, $this->owed->count(), 'the row goes once every file has its name');
    }

    /**
     * A computer that loses its power keeps the files where they were moved and can lose the last commits,
     * and without the row nothing knows of the hidden folder. A commit synced to the disk is `synchronous = FULL`.
     */
    #[DataProvider('rings')]
    public function testWhatAFileMoveNeedsIsOnTheDiskBeforeTheFileMoves(int $count, ?int $byApp): void
    {
        self::assertTrue($this->owed->db->exec('PRAGMA main.synchronous = NORMAL'));
        self::assertTrue($this->owed->db->exec('CREATE TEMP TABLE seen_level (level INTEGER, written TEXT)'));
        foreach (['INSERT', 'UPDATE'] as $write) {
            self::assertTrue($this->owed->db->exec("CREATE TEMP TRIGGER level_of_{$write} AFTER {$write} ON main.scan_owed_work_items WHEN json_extract(NEW.detail, '$.ended') IS NULL
                BEGIN INSERT INTO seen_level SELECT synchronous, '{$write}' FROM pragma_synchronous; END"));
        }

        $this->carryOut($this->owed->trades(), $this->ring($count, $byApp));

        $this->assertTraded($count, true);
        self::assertGreaterThan(1, (int) $this->owed->db->querySingle('SELECT count(*) FROM seen_level'));
        self::assertSame(0, (int) $this->owed->db->querySingle('SELECT count(*) FROM seen_level WHERE level <> 2'));
        self::assertSame(1, (int) $this->owed->db->querySingle('PRAGMA main.synchronous'));
    }

    /** @return iterable<string, array{int, int|null, int}> */
    public static function stops(): iterable
    {
        // A trade that Sonarr makes alone moves twelve files here, and one that Tabularr begins moves six.
        foreach ([[2, null, 12], [3, null, 12], [3, 2, 6]] as [$count, $byApp, $made]) {
            for ($moves = 0; $moves < $made; $moves++) {
                yield $count . ' files' . ($byApp === null ? '' : ', one written by Tabularr') . ', stopped after move ' . $moves => [$count, $byApp, $moves];
            }
        }
    }

    /** The service of the run that stops throws at a step and then cannot move anything, as a killed run does not. */
    #[DataProvider('stops')]
    public function testARunStoppedAtAnyMoveLeavesTheNextRunWhatItNeeds(int $count, ?int $byApp, int $moves): void
    {
        $members = $this->ring($count, $byApp);
        $this->carryOutUntilItStops($moves, $members);
        if ($moves === 0) {
            self::assertSame(0, $this->owed->count(), 'nothing waits, so nothing is left to do');
            $this->assertTraded($count, false);

            return;
        }
        $waiting = $this->waiting();
        self::assertCount(1, $waiting, 'the trade stays written down');

        $end = $this->owed->trades()->finish($waiting[0]);

        self::assertTrue($end->finished);
        $this->assertTraded($count, $end->at[0] !== $waiting[0]->members[0]->oldPath);
    }

    /** @return iterable<string, array{int, int, bool}> */
    public static function refusals(): iterable
    {
        foreach ([2, 3, 4] as $count) {
            for ($nth = 1; $nth <= $count; $nth++) {
                yield "the media manager fails rename {$nth} of {$count}" => [$count, $nth, false];
                yield "the media manager makes rename {$nth} of {$count} and gives no answer" => [$count, $nth, true];
            }
        }
    }

    #[DataProvider('refusals')]
    public function testARenameThatFailsLeavesEveryFileARightName(int $count, int $nth, bool $made): void
    {
        $calls = 0;
        $end = $this->carryOut($this->owed->trades(), $this->ring($count), function (NameTradeMember $member) use (&$calls, $nth, $made): ?Result {
            $calls++;
            if ($calls !== $nth) {
                return null;
            }
            if ($made) {
                self::assertTrue($this->managerRenames($member)->isSuccess());
            }

            return Result::runtimeFailure('Sonarr went away');
        });

        self::assertSame('Sonarr went away', $end->failure?->getMessage());
        self::assertTrue($end->finished);
        $none = $nth === 1 && !$made;
        self::assertSame($none, $end->at[0] === $this->path(1), 'the names stay only while no file was renamed');
        $this->assertTraded($count, !$none);
        self::assertSame(0, $this->owed->count());
    }

    public function testAFileThatCannotBePutAsideLeavesEveryName(): void
    {
        $members = $this->ring(2);
        $trades = $this->owed->trades(new class extends \App\Core\Files\FileTransfer {
            private \App\Core\Files\FileTransfer $real;

            /** @noinspection PhpMissingParentConstructorInspection */
            public function __construct()
            {
                $this->real = FileTransferFactory::sameDevice();
            }

            #[\Override]
            public function rename(string $source, string $destination): Result
            {
                return str_ends_with($source, 'E01.mkv') && TempDirectoryNames::isInTradingNamesFolder($destination)
                    ? Result::fileSystemFailure('another program has it open')
                    : $this->real->rename($source, $destination);
            }

            #[\Override]
            public function isThere(string $path): bool
            {
                return $this->real->isThere($path);
            }

            #[\Override]
            public function createDirectory(string $directory, string $what = 'folder'): Result
            {
                return $this->real->createDirectory($directory, $what);
            }

            #[\Override]
            public function removeCreatedFolders(array $folders): array
            {
                return $this->real->removeCreatedFolders($folders);
            }

            #[\Override]
            public function renameFolder(string $folder, string $destination): Result
            {
                return $this->real->renameFolder($folder, $destination);
            }
        });

        $end = $this->carryOut($trades, $members);

        self::assertSame('another program has it open', $end->failure?->getMessage());
        self::assertSame([], $this->renamed, 'the media manager is not asked');
        $this->assertTraded(2, false);
    }

    /** Every video of a batch gets its new name, one after another, with what waited beside it. */
    public function testTheFilesBesideVideosWaitUntilEachVideoHasItsName(): void
    {
        $this->ring(2);
        $trades = $this->owed->trades();

        $held = $this->held([1, 2]);

        self::assertSame(['E01.mkv', 'E02.mkv', 'Subs'], array_values(array_filter($this->names(), static fn(string $name): bool => !TempDirectoryNames::isInTradingNamesFolder($name))));
        self::assertTrue($held->holds($this->path(1)));
        self::assertTrue($trades->aim($held, $this->path(1), $this->folder . '/New.mkv')->isSuccess());
        rename($this->path(1), $this->folder . '/New.mkv');
        $moves = $trades->release($held, $this->path(1), $this->folder . '/New.mkv');
        self::assertSame([$this->folder . '/E01.en.srt', $this->folder . '/New.en.srt'], [$moves[0]->oldPath, $moves[0]->newPath]);
        self::assertCount(4, $moves);
        self::assertFalse($held->holds($this->path(1)));
        self::assertSame('other subtitle 1', file_get_contents($this->folder . '/Subs/New/en.srt'));
        self::assertSame(1, $this->owed->count());
        $trades->releaseRest($held);
        self::assertSame('subtitle 2', file_get_contents($this->folder . '/E02.en.srt'));
        self::assertSame(0, $this->owed->count());
    }

    /** @return iterable<string, array{bool}> */
    public static function renamedOrNot(): iterable
    {
        yield 'the video has its new name' => [true];
        yield 'the video kept its name' => [false];
    }

    /** A run stopped around the rename of a video leaves the next run the name its files take. */
    #[DataProvider('renamedOrNot')]
    public function testTheNextRunGivesWhatWaitsTheNameItsVideoHas(bool $renamed): void
    {
        $this->ring(1);
        $held = $this->held([1]);
        self::assertTrue($this->owed->trades()->aim($held, $this->path(1), $this->folder . '/New.mkv')->isSuccess());
        if ($renamed) {
            rename($this->path(1), $this->folder . '/New.mkv');
        }

        self::assertTrue($this->owed->trades()->finish($this->waiting()[0])->finished);

        self::assertSame('subtitle 1', file_get_contents($this->folder . ($renamed ? '/New.en.srt' : '/E01.en.srt')));
    }

    public function testATradeOfNamesTakesWhatWaitsAlong(): void
    {
        $members = $this->ring(3);
        $held = $this->held([1, 2, 3]);

        $end = $this->owed->trades()->carryOut($members, fn(int $place): Result => $this->managerRenames($members[$place]), $held);

        self::assertTrue($end->isSuccess());
        self::assertNull($end->getValue()->failure);
        self::assertSame([4, 4, 4], array_map(static fn(array $moves): int => count(array_filter($moves, static fn(\App\Library\Rename\SidecarMove $move): bool => $move->oldPath !== $move->newPath)), $end->getValue()->sidecars));
        self::assertFalse($held->holds($this->path(1)));
        $this->assertTraded(3, true);
        self::assertSame(0, $this->owed->count());
    }

    public function testWhatMayStillGoOnKeepsTheFilesWaitingForTheNextRun(): void
    {
        $this->ring(2);

        $this->owed->trades()->releaseRest($this->held([1]), toTheNextRun: true);

        self::assertFileDoesNotExist($this->folder . '/E01.en.srt');
        $waiting = $this->waiting();
        self::assertSame(0, $waiting[0]->writer->pid, 'the row belongs to no process, so the next run takes it');
        self::assertTrue($this->owed->trades()->finish($waiting[0])->finished);
        $this->assertTraded(2, false);
    }

    public function testNothingIsWrittenDownForVideosWithNothingBesideThem(): void
    {
        file_put_contents($this->path(1), 'video 1');

        $held = $this->owed->trades()->hold([$this->path(1)]);

        self::assertTrue($held->isSuccess());
        self::assertNull($held->getValue());
        self::assertSame(0, $this->owed->count());
    }

    public function testAFileThatTookANameMeanwhileIsNotReplaced(): void
    {
        $logger = new SpyLogger();
        $this->ring(1);
        $held = $this->held([1]);
        file_put_contents($this->folder . '/E01.nfo', 'written meanwhile');

        $this->owed->trades(logger: $logger)->releaseRest($held);

        self::assertNotSame([], $logger->messagesAt(\App\Core\Models\LogLevel::Warning));
        self::assertSame('written meanwhile', file_get_contents($this->folder . '/E01.nfo'));
        self::assertSame('nfo 1', file_get_contents($this->folder . '/E01.2.nfo'));
        self::assertSame([], array_values(array_filter($this->names(), TempDirectoryNames::isInTradingNamesFolder(...))));
    }

    public function testADiskThatIsAwayKeepsTheTradeForALaterRun(): void
    {
        $members = $this->ring(2);
        $this->carryOutUntilItStops(2, $members);
        rename($this->folder, $this->folder . ' away');

        $end = $this->owed->trades()->finish($this->waiting()[0]);

        self::assertFalse($end->finished);
        self::assertStringContainsString('cannot be read now', (string) $end->why);
        rename($this->folder . ' away', $this->folder);
        self::assertTrue($this->owed->trades()->finish($this->waiting()[0])->finished);
        $this->assertTraded(2, false);
    }

    /** Every file beside a video that the caller names moves as it says, and none that it does not name. */
    public function testAMemberThatNamesItsFilesTakesTheseAlone(): void
    {
        foreach (['E01.mkv', 'E01.en.srt', 'E01.nfo', 'E02.mkv', 'E02.en.srt', 'E02.nfo'] as $name) {
            file_put_contents($this->folder . '/' . $name, $name);
        }
        $named = static fn(string $folder, int $from, int $to): array => [new SidecarMove("$folder/E0$from.en.srt", "$folder/E0$to.eng.srt")];
        $members = [
            new NameTradeMember($this->path(1), $this->path(2), true, $named($this->folder, 1, 2)),
            new NameTradeMember($this->path(2), $this->path(1), true, $named($this->folder, 2, 1)),
        ];

        $end = $this->owed->trades()->carryOut($members, function (int $place) use ($members): Result {
            self::assertFileDoesNotExist($members[$place]->beside[0]->oldPath ?? '', 'What goes along left the name before its video does.');
            rename($members[$place]->oldPath, $members[$place]->newPath);

            return Result::success();
        })->getValue();

        self::assertEquals([$members[0]->beside, $members[1]->beside], $end->sidecars);
        self::assertSame(
            ['E01.eng.srt' => 'E02.en.srt', 'E01.mkv' => 'E02.mkv', 'E01.nfo' => 'E01.nfo', 'E02.eng.srt' => 'E01.en.srt', 'E02.mkv' => 'E01.mkv', 'E02.nfo' => 'E02.nfo'],
            $this->contents(),
        );
    }

    /** @return iterable<string, array{int, int}> */
    public static function stopsOfTabularr(): iterable
    {
        // The first file and the two files beside it go aside and back, and of each other file the two beside it do. Folders are not counted.
        foreach ([2 => 11, 3 => 16] as $count => $made) {
            for ($moves = 1; $moves < $made; $moves++) {
                yield $count . ' files, stopped after move ' . $moves => [$count, $moves];
            }
        }
    }

    /** A trade whose files Tabularr renames, as a rename by a person's plan is, leaves no file beside another video at any stop. */
    #[DataProvider('stopsOfTabularr')]
    public function testATradeThatTabularrMakesAloneIsFinishedAfterAStopAtAnyMove(int $count, int $moves): void
    {
        $members = $this->named($this->ring($count));
        $transfer = FileTransferFactory::stoppingAfterMoves($moves);
        $stopped = false;
        try {
            self::assertTrue($this->owed->trades($transfer)->carryOut($members, static fn(int $place): Result => $transfer->rename($members[$place]->oldPath, $members[$place]->newPath))->isSuccess());
            // @phpstan-ignore catch.swallowedException (the throw stands in for a process that ends at this step)
        } catch (\RuntimeException) {
            $stopped = true;
        }
        self::assertTrue($stopped);

        $end = $this->owed->trades()->finish($this->waiting()[0]);

        self::assertTrue($end->finished);
        $traded = $end->at[0] !== $members[0]->oldPath;
        $this->assertTraded($count, $traded);
        foreach ($traded ? $members : [] as $place => $member) {
            self::assertEqualsCanonicalizing($member->beside, $end->sidecars[$place], 'the library hears of every file that went along');
        }
    }

    /** A subtitle another program has open stays with its video, so no video takes a name beside it. */
    public function testAFileBesideAVideoThatCannotMoveLeavesEveryName(): void
    {
        $members = $this->named($this->ring(2));
        $transfer = FileTransferFactory::refusingToRenameFrom($this->folder . '/E02.en.srt');

        $end = $this->owed->trades($transfer)->carryOut($members, static fn(int $place): Result => $transfer->rename($members[$place]->oldPath, $members[$place]->newPath))->getValue();

        self::assertNotNull($end->failure);
        self::assertTrue($end->finished);
        $this->assertTraded(2, false);
    }

    /**
     * The members with the files beside each one named, as a task that makes the whole trade itself names them.
     *
     * @param non-empty-list<NameTradeMember> $members
     * @return non-empty-list<NameTradeMember>
     */
    private function named(array $members): array
    {
        return array_map(static function (NameTradeMember $member): NameTradeMember {
            $sidecars = FileTransferFactory::sidecarFiles();

            return new NameTradeMember($member->oldPath, $member->newPath, true, [
                ...$sidecars->planTo($member->oldPath, $member->newPath)->getValue(),
                ...$sidecars->folderMoves($member->oldPath, $member->newPath),
            ]);
        }, $members);
    }

    /** @return iterable<string, array{int}> */
    public static function copies(): iterable
    {
        for ($stop = 0; $stop <= 4; $stop++) {
            yield $stop === 0 ? 'a run that goes to its end' : 'a run stopped in copy ' . $stop => [$stop];
        }
    }

    /** Two season folders can be on two disks, where a stop leaves the copy and its source. */
    #[DataProvider('copies')]
    public function testFilesTradeNamesBetweenTwoDisks(int $stopInCopy): void
    {
        $folders = [1 => $this->folder, 2 => dirname($this->folder) . '/Season 02'];
        mkdir($folders[2]);
        $members = [];
        foreach ([1 => 2, 2 => 1] as $from => $to) {
            $old = $folders[$from] . "/E0$from";
            $new = $folders[$to] . "/E0$to";
            // Both files hold the same bytes and have the same time, so only the ledger tells them apart.
            file_put_contents($old . '.mkv', 'the same bytes');
            touch($old . '.mkv', 1_700_000_000);
            file_put_contents($old . '.srt', 'subtitle ' . $from);
            $members[] = new NameTradeMember($old . '.mkv', $new . '.mkv', true, [new SidecarMove($old . '.srt', $new . '.srt')]);
        }
        $disks = static fn(string $a, string $b): bool => str_contains($a, 'Season 01') === str_contains($b, 'Season 01');
        $transfer = FileTransferFactory::onDisks($disks, $stopInCopy);
        $landed = false;
        $stopped = false;
        try {
            $carried = $this->owed->trades($transfer)->carryOut($members, static fn(int $place): Result => $transfer->move($members[$place]->oldPath, $members[$place]->newPath, new TransferOptions(preserveMtime: true)), landed: static function () use (&$landed): void {
                $landed = true;
            });
            self::assertTrue($carried->isSuccess());
            // @phpstan-ignore catch.swallowedException (the throw stands in for a process that ends at this step)
        } catch (\RuntimeException) {
            $stopped = true;
        }
        self::assertSame($stopInCopy > 0, $stopped);
        self::assertTrue($landed, 'a copy that fails leaves the trade able to end, so the library hears of it at once');
        foreach ($this->waiting() as $trade) {
            self::assertTrue($this->owed->trades(FileTransferFactory::onDisks($disks))->finish($trade)->finished);
        }

        self::assertSame(['E02.mkv', 'E02.srt'], $this->namesIn($folders[2]));
        self::assertSame(['E01.mkv', 'E01.srt'], $this->namesIn($folders[1]));
        self::assertSame('subtitle 2', file_get_contents($folders[1] . '/E01.srt'));
        self::assertSame('subtitle 1', file_get_contents($folders[2] . '/E02.srt'));
    }

    /** The row outlives the last rename until the library lists every file where it is. */
    public function testATradeStaysWrittenDownUntilItsCallerIsDoneWithIt(): void
    {
        $members = $this->ring(3, 1);
        $rowsWhenLanded = null;
        $carried = $this->owed->trades()->carryOut($members, fn(int $place): Result => $this->managerRenames($members[$place]), landed: function (NameTradeEnd $end) use (&$rowsWhenLanded): void {
            $rowsWhenLanded = array_map(static fn(OwedNameTrade $row): array => $row->ended->at ?? [], $this->waiting());
            self::assertTrue($end->finished);
        });

        self::assertTrue($carried->isSuccess());
        self::assertSame([[$this->path(2), $this->path(3), $this->path(1)]], $rowsWhenLanded);
        self::assertSame(0, $this->owed->count());
    }

    public function testATradeWhoseCallerStoppedSaysWhereItsFilesAre(): void
    {
        $members = $this->ring(2, 1);
        $this->owed->process->beginRun(41, true);
        $stopped = '';
        try {
            $carried = $this->owed->trades()->carryOut($members, fn(int $place): Result => $this->managerRenames($members[$place]), landed: static function (): never {
                // @phpstan-ignore throw.outsideBootstrap (the throw stands in for a process that ends at this step)
                throw new \RuntimeException('The run stopped.');
            });
            self::assertTrue($carried->isFailure());
            // @phpstan-ignore catch.swallowedException (the throw stands in for a process that ends at this step)
        } catch (\RuntimeException $stop) {
            $stopped = $stop->getMessage();
        }
        self::assertSame('The run stopped.', $stopped, 'The stop goes on to the caller.');
        $waiting = $this->waiting();
        self::assertCount(1, $waiting);
        self::assertSame(41, $waiting[0]->note->jobId);

        $end = $this->owed->trades()->finish($waiting[0]);

        self::assertTrue($end->finished);
        self::assertSame([$this->path(2), $this->path(1)], $end->at);
        self::assertContains($this->folder . '/E01.en.srt', array_map(static fn(SidecarMove $move): string => $move->oldPath, $end->sidecars[0]));
        $this->assertTraded(2, true);
    }

    /**
     * A trade the database cannot write down renames no file, because a process that stops in the middle of a trade
     * needs the row to finish it, and what waits beside the videos goes back beside them.
     *
     * @param list<int> $held The videos whose files beside them wait already.
     */
    #[DataProvider('unwritten')]
    public function testATradeTheDatabaseCannotWriteDownRenamesNothing(string $when, array $held): void
    {
        $members = $this->ring(2);
        $waiting = $held === [] ? null : $this->held($held);
        $this->owed->db->exec("CREATE TEMP TRIGGER refuse_trade BEFORE {$when} ON scan_owed_work_items WHEN NEW.reason = 'name-trade' BEGIN SELECT RAISE(ABORT, 'the disk is full'); END");

        $end = $this->owed->trades()->carryOut($members, fn(int $place): Result => $this->managerRenames($members[$place]), $waiting);

        self::assertTrue($end->isFailure());
        self::assertSame('The trade of names could not be written down, so no file was renamed', $end->getMessage());
        self::assertSame([], $this->renamed);
        self::assertCount($held === [] ? 0 : 1, $this->waiting(), 'only what waited before the trade stays written down');
        if ($waiting !== null) {
            $this->owed->trades()->releaseRest($waiting);
        }
        self::assertSame([], $this->waiting());
        $this->assertTraded(2, false);
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function unwritten(): iterable
    {
        yield 'the trade itself' => ['INSERT', []];
        yield 'what waits beside the videos, taken into the trade' => ['UPDATE', [1, 2]];
    }

    /** Files beside the videos that the database cannot write down stay where they are, and nothing waits. */
    public function testFilesBesideTheVideosThatCannotBeWrittenDownStayWhereTheyAre(): void
    {
        $this->ring(2);
        $this->owed->db->exec("CREATE TEMP TRIGGER refuse_sidecars BEFORE INSERT ON scan_owed_work_items BEGIN SELECT RAISE(ABORT, 'the disk is full'); END");

        $held = $this->owed->trades()->hold([$this->path(1), $this->path(2)]);

        self::assertTrue($held->isFailure());
        self::assertSame('The files beside the videos could not be written down, so nothing was changed', $held->getMessage());
        $this->assertTraded(2, false);
    }

    /** @return iterable<string, array{int, int, bool}> */
    public static function failedMoves(): iterable
    {
        // Each move of Tabularr's own fails in its turn, up to the 14th, which is past the last of a trade of two or
        // three files, and of three files every other one.
        foreach ([2 => 1, 3 => 2] as $count => $every) {
            for ($moves = 0; $moves <= 13; $moves += $every) {
                yield "{$count} files, a move of Tabularr's fails after {$moves}" => [$count, $moves, false];
                yield "{$count} files, the share goes away after {$moves} moves of Tabularr's" => [$count, $moves, true];
            }
        }
    }

    /**
     * A move of Tabularr's own that fails at any step of a trade leaves every file at a right name with what is beside
     * it, the old one or the new one, and nothing at a name that is no file's. A share that went away keeps the trade
     * written down with the reason, and once it is back the next run finishes it.
     */
    #[DataProvider('failedMoves')]
    public function testAMoveThatFailsAtAnyStepLeavesEveryFileARightName(int $count, int $moves, bool $staysAway): void
    {
        $members = $this->ring($count);

        $carried = $this->owed->trades(FileTransferFactory::failingAfterMoves($moves, $staysAway))->carryOut($members, fn(int $place): Result => $this->managerRenames($members[$place]));

        self::assertTrue($carried->isSuccess(), $carried->getMessage());
        $end = $carried->getValue();
        if ($end->finished) {
            self::assertSame(0, $this->owed->count(), 'a trade that ended is struck off');
        } else {
            self::assertTrue($staysAway, 'only a share that stays away leaves the trade to a later run');
            self::assertStringContainsString('another program has it open', (string) $end->why);
            foreach ($this->waiting() as $trade) {
                self::assertTrue($this->owed->trades()->finish($trade)->finished);
            }
        }
        $this->assertTraded($count, @file_get_contents($this->path(1)) !== 'video 1');
    }

    /** A subtitle another program has open keeps every file beside the videos where it was, and nothing waits. */
    public function testFilesBesideTheVideosThatCannotBePutAsideStayWhereTheyAre(): void
    {
        $this->ring(2);
        $refused = $this->folder . '/E02.en.srt';
        $trades = $this->owed->trades($this->refusing(static fn(string $from, string $to): bool => $from === $refused && TempDirectoryNames::isInTradingNamesFolder($to)));

        $held = $trades->hold([$this->path(1), $this->path(2)]);

        self::assertTrue($held->isFailure());
        self::assertSame('The files beside the videos could not be put aside, so nothing was changed', $held->getMessage());
        self::assertSame(0, $this->owed->count());
        $this->assertTraded(2, false);
    }

    /** A video with nothing waiting beside it has no path written down for what waits. */
    public function testAVideoWithNothingWaitingBesideItIsNotWrittenDown(): void
    {
        $this->ring(2);
        $held = $this->held([1]);

        self::assertTrue($this->owed->trades()->aim($held, $this->path(2), $this->folder . '/New.mkv')->isSuccess());

        self::assertSame([], $this->waiting()[0]->back);
        $this->owed->trades()->releaseRest($held);
        $this->assertTraded(2, false);
    }

    /** A file that another program took out of the hidden folder is not asked for, and the rest follow their video. */
    public function testAWaitingFileThatIsGoneMeanwhileIsLeftOut(): void
    {
        $this->ring(1);
        $trades = $this->owed->trades();
        $held = $this->held([1]);
        $waiting = array_find($this->waiting()[0]->asides, fn(\App\Library\Rename\NameTradeAside $aside): bool => $aside->home === $this->folder . '/E01.en.srt');
        self::assertNotNull($waiting);
        unlink($waiting->aside);
        rename($this->path(1), $this->folder . '/New.mkv');

        $moves = $trades->release($held, $this->path(1), $this->folder . '/New.mkv');

        self::assertSame([$this->folder . '/E01.nfo', $this->folder . '/E01.trickplay', $this->folder . '/Subs/E01'], array_map(static fn(SidecarMove $move): string => $move->oldPath, $moves));
        self::assertSame('nfo 1', file_get_contents($this->folder . '/New.nfo'));
        self::assertFileDoesNotExist($this->folder . '/New.en.srt');
        self::assertSame(0, $this->owed->count(), 'nothing waits any more');
    }

    /** A file beside a video that cannot follow it now keeps waiting, and the next run gives it the video's name. */
    public function testAWaitingFileThatCannotFollowItsVideoWaitsForTheNextRun(): void
    {
        $this->ring(1);
        $held = $this->held([1]);
        self::assertTrue($this->owed->trades()->aim($held, $this->path(1), $this->folder . '/New.mkv')->isSuccess());
        rename($this->path(1), $this->folder . '/New.mkv');
        $trades = $this->owed->trades($this->refusing(static fn(string $from, string $to): bool => basename($to) === 'New.en.srt'));

        $moves = $trades->release($held, $this->path(1), $this->folder . '/New.mkv');

        self::assertNotContains($this->folder . '/E01.en.srt', array_map(static fn(SidecarMove $move): string => $move->oldPath, $moves));
        self::assertFileDoesNotExist($this->folder . '/New.en.srt');
        self::assertSame(1, $this->owed->count(), 'the subtitle stays written down');
        self::assertCount(1, $this->waiting()[0]->asides);

        self::assertTrue($this->owed->trades()->finish($this->waiting()[0])->finished);
        self::assertSame('subtitle 1', file_get_contents($this->folder . '/New.en.srt'));
    }

    /** A row that names no file has nothing to finish, so it ends at once. */
    public function testATradeThatNamesNoFileEndsAtOnce(): void
    {
        $end = $this->owed->trades()->finish(new OwedNameTrade(1, [], [], [], \App\Core\Process\ProcessIdentity::none(), 0));

        self::assertTrue($end->finished);
        self::assertSame([], $end->at);
    }

    /** A folder beside a video whose name another folder took while it waited gets the first free number after it. */
    public function testAWaitingFolderWhoseNameWasTakenGetsANumber(): void
    {
        $logger = new SpyLogger();
        $this->ring(1);
        $held = $this->held([1]);
        mkdir($this->folder . '/E01.trickplay');

        $this->owed->trades(logger: $logger)->releaseRest($held);

        self::assertSame('picture 1', file_get_contents($this->folder . '/E01.trickplay.2/1.jpg'));
        self::assertSame([], array_diff((array) scandir($this->folder . '/E01.trickplay'), ['.', '..']));
        self::assertNotSame([], $logger->messagesAt(\App\Core\Models\LogLevel::Warning));
    }

    /** The hidden folder a file waits in cannot be made, so no file is renamed and the reason is the folder's. */
    public function testAHiddenFolderThatCannotBeMadeRenamesNoFile(): void
    {
        $members = $this->ring(2);
        $trades = $this->owed->trades($this->refusing(static fn(string $from, string $to): bool => $from === '' && TempDirectoryNames::isInTradingNamesFolder($to)));

        $end = $this->carryOut($trades, $members);

        self::assertSame('The folder could not be made', $end->failure?->getMessage());
        self::assertSame([], $this->renamed, 'the media manager is not asked');
        self::assertSame(0, $this->owed->count());
        $this->assertTraded(2, false);
    }

    /**
     * A run stopped after the media manager renamed the last file of a ring leaves a file to move forward, and where
     * that move fails, the file that waits stays in the hidden folder rather than take a numbered name beside the file
     * that did not move, and the next run gives every file its new name.
     */
    public function testAFileThatCannotMoveForwardAfterAStopKeepsTheTradeForTheNextRun(): void
    {
        $members = $this->ring(3);
        $refused = $this->path(2);
        $trades = $this->owed->trades($this->refusing(static fn(string $from, string $to): bool => $from === $refused));
        $calls = 0;
        $stopped = '';
        try {
            $carried = $trades->carryOut($members, function (int $place) use ($members, &$calls): Result {
                if (++$calls === 2) {
                    // @phpstan-ignore throw.outsideBootstrap (the throw stands in for a process that ends at this step)
                    throw new \RuntimeException('The run stopped.');
                }

                return $this->managerRenames($members[$place]);
            });
            self::assertTrue($carried->isFailure());
            // @phpstan-ignore catch.swallowedException (the throw stands in for a process that ends at this step)
        } catch (\RuntimeException $stop) {
            $stopped = $stop->getMessage();
        }

        self::assertSame('The run stopped.', $stopped);
        self::assertSame('video 2', file_get_contents($this->path(2)));
        self::assertFileDoesNotExist($this->folder . '/E02.2.mkv');
        $waiting = $this->waiting();
        self::assertCount(1, $waiting);
        self::assertTrue($this->owed->trades()->finish($waiting[0])->finished);
        $this->assertTraded(3, true);
    }

    /** @return iterable<string, array{int, bool, int, bool}> */
    public static function refusedWrites(): iterable
    {
        // A trade of two files writes its row again 6 times at most after it is first written, and one of three 7 times,
        // so the last case of each is a trade the database answers to the end.
        foreach ([2 => 6, 3 => 7] as $count => $writes) {
            foreach ([false, true] as $named) {
                for ($written = 0; $written <= $writes; $written++) {
                    foreach ([false, true] as $ends) {
                        yield "{$count} files" . ($named ? ' that name what is beside them' : '') . ", the database stops after {$written} writes" . ($ends ? ' and the run ends after its next move' : '') => [$count, $named, $written, $ends];
                    }
                }
            }
        }
    }

    /**
     * A database that stops answering at any write of a trade, as a full disk does, leaves every file at a right
     * name or keeps the trade written down where its row was last written, also when the run ends right after its
     * next move, because no file moves that the row does not know of. Once the database answers again, the next
     * run gives every file a right name with what is beside it.
     */
    #[DataProvider('refusedWrites')]
    public function testADatabaseThatStopsAnsweringAtAnyWriteLeavesEveryFileARightName(int $count, bool $named, int $written, bool $ends): void
    {
        $members = $this->ring($count);
        $members = $named ? $this->named($members) : $members;
        $refused = false;
        self::assertTrue($this->owed->db->createFunction('note_refusal', static function () use (&$refused): int {
            $refused = true;

            return 1;
        }));
        self::assertTrue($this->owed->db->exec('CREATE TEMP TABLE trade_writes (n INTEGER)'));
        self::assertTrue($this->owed->db->exec('INSERT INTO trade_writes VALUES (0)'));
        self::assertTrue($this->owed->db->exec("CREATE TEMP TRIGGER refuse_writes BEFORE UPDATE ON main.scan_owed_work_items WHEN NEW.reason = 'name-trade'
            BEGIN UPDATE trade_writes SET n = n + 1; SELECT note_refusal(), RAISE(ABORT, 'the disk is full') WHERE (SELECT n FROM trade_writes) > {$written}; END"));
        $endsNow = static function () use (&$refused, $ends): void {
            if ($ends && $refused) {
                // @phpstan-ignore throw.outsideBootstrap (the throw stands in for a process that ends at this step)
                throw new \RuntimeException('The run stopped.');
            }
        };
        $transfer = $this->refusing(static fn(): bool => false, $endsNow);

        $stopped = false;
        try {
            $carried = $this->owed->trades($transfer)->carryOut($members, function (int $place) use ($members, $named, $endsNow): Result {
                $renamed = $named ? FileTransferFactory::sameDevice()->rename($members[$place]->oldPath, $members[$place]->newPath) : $this->managerRenames($members[$place]);
                $endsNow();

                return $renamed;
            });
            self::assertTrue($carried->isSuccess(), $carried->getMessage());
            // @phpstan-ignore catch.swallowedException (the throw stands in for a process that ends at this step)
        } catch (\RuntimeException) {
            $stopped = true;
        }

        self::assertTrue(!$stopped || $ends);
        self::assertTrue($this->owed->db->exec('DROP TRIGGER refuse_writes'));
        foreach ($this->waiting() as $trade) {
            self::assertTrue($this->owed->trades()->finish($trade)->finished);
        }
        $this->assertTraded($count, @file_get_contents($this->path(1)) !== 'video 1');
    }

    /** @return iterable<string, array{int, int, int}> */
    public static function stoppedTwice(): iterable
    {
        // As in stopsOfTabularr(), a trade of two files that Tabularr makes alone moves 11 times and one of three 16
        // times, and a finish moves 6 times at most.
        foreach ([2 => 11, 3 => 16] as $count => $made) {
            for ($moves = 1; $moves < $made; $moves++) {
                for ($finished = 0; $finished <= 6; $finished++) {
                    yield "{$count} files, stopped after move {$moves}, and its finish stopped after move {$finished}" => [$count, $moves, $finished];
                }
            }
        }
    }

    /**
     * Finish Stopped Renames can be stopped too, at any move it makes, and the run after it still gives every file
     * a right name with what is beside it.
     */
    #[DataProvider('stoppedTwice')]
    public function testAFinishThatIsStoppedAtAnyMoveIsFinishedByTheNextRun(int $count, int $moves, int $finished): void
    {
        $members = $this->named($this->ring($count));
        $transfer = FileTransferFactory::stoppingAfterMoves($moves);
        try {
            self::assertTrue($this->owed->trades($transfer)->carryOut($members, static fn(int $place): Result => $transfer->rename($members[$place]->oldPath, $members[$place]->newPath))->isSuccess());
            // @phpstan-ignore catch.swallowedException (the throw stands in for a process that ends at this step)
        } catch (\RuntimeException) {
        }
        $waiting = $this->waiting();
        self::assertCount(1, $waiting);
        try {
            $this->owed->trades(FileTransferFactory::stoppingAfterMoves($finished))->finish($waiting[0]);
            // @phpstan-ignore catch.swallowedException (the throw stands in for a process that ends at this step)
        } catch (\RuntimeException) {
        }

        foreach ($this->waiting() as $trade) {
            self::assertTrue($this->owed->trades()->finish($trade)->finished);
        }
        $this->assertTraded($count, @file_get_contents($this->path(1)) !== 'video 1');
    }

    /** Finish Stopped Renames asks whether a file is where the trade was to put it, and whether something else took it away. */
    public function testAFileIsMadeAtItsPathOrGoneFromIt(): void
    {
        $trades = $this->owed->trades();
        file_put_contents($this->path(1), 'video 1');

        self::assertTrue($trades->isMade(new SidecarMove($this->path(2), $this->path(1))));
        self::assertFalse($trades->isMade(new SidecarMove($this->path(1), $this->path(2))));
        self::assertFalse($trades->isGoneFrom($this->path(1)));
        self::assertTrue($trades->isGoneFrom($this->path(2)));
        self::assertFalse($trades->isGoneFrom($this->folder . ' away/E02.mkv'), 'a folder that cannot be read says nothing');
    }

    /**
     * The plain engine on one device, where `$refuses` says which renames and moves fail, as a file another program
     * holds open fails, and which folders cannot be made, asked with an empty source.
     *
     * `$after` is called after each rename and move that was made, and ends the run by throwing where a test needs it.
     *
     * @param \Closure(string, string): bool $refuses
     * @param (\Closure(): void)|null $after
     */
    private function refusing(\Closure $refuses, ?\Closure $after = null): \App\Core\Files\FileTransfer
    {
        return new class ($refuses, $after ?? static function (): void {}) extends \App\Core\Files\FileTransfer {
            private \App\Core\Files\FileTransfer $real;

            /**
             * @noinspection PhpMissingParentConstructorInspection
             * @param \Closure(string, string): bool $refuses
             * @param \Closure(): void $after
             */
            public function __construct(private readonly \Closure $refuses, private readonly \Closure $after)
            {
                $this->real = FileTransferFactory::sameDevice();
            }

            #[\Override]
            public function rename(string $source, string $destination): Result
            {
                return ($this->refuses)($source, $destination) ? Result::fileSystemFailure('another program has it open') : $this->made($this->real->rename($source, $destination));
            }

            #[\Override]
            public function move(string $source, string $destination, TransferOptions $options): Result
            {
                return ($this->refuses)($source, $destination) ? Result::fileSystemFailure('another program has it open') : $this->made($this->real->move($source, $destination, $options));
            }

            #[\Override]
            public function renameFolder(string $folder, string $destination): Result
            {
                return ($this->refuses)($folder, $destination) ? Result::fileSystemFailure('another program has it open') : $this->made($this->real->renameFolder($folder, $destination));
            }

            /**
             * @template T
             * @param Result<T> $made
             * @return Result<T>
             */
            private function made(Result $made): Result
            {
                ($this->after)();

                return $made;
            }

            #[\Override]
            public function createDirectory(string $directory, string $what = 'folder'): Result
            {
                return ($this->refuses)('', $directory) ? Result::fileSystemFailure('The folder could not be made') : $this->real->createDirectory($directory, $what);
            }

            #[\Override]
            public function isThere(string $path): bool
            {
                return $this->real->isThere($path);
            }

            #[\Override]
            public function removeCreatedFolders(array $folders): array
            {
                return $this->real->removeCreatedFolders($folders);
            }

            #[\Override]
            public function isStoppedMove(string $source, string $destination): bool
            {
                return $this->real->isStoppedMove($source, $destination);
            }

            #[\Override]
            public function putBackSetAsideSource(string $source, TransferOptions $options): Result
            {
                return $this->real->putBackSetAsideSource($source, $options);
            }
        };
    }

    /** @return array<string, string> */
    private function contents(): array
    {
        $contents = [];
        foreach ($this->namesIn($this->folder) as $name) {
            $contents[$name] = (string) file_get_contents($this->folder . '/' . $name);
        }

        return $contents;
    }

    /** @return list<string> */
    private function namesIn(string $folder): array
    {
        return array_values(array_map(strval(...), array_diff((array) scandir($folder), ['.', '..'])));
    }

    /** @param list<int> $numbers */
    private function held(array $numbers): HeldSidecars
    {
        $held = $this->owed->trades()->hold(array_map($this->path(...), $numbers));
        self::assertTrue($held->isSuccess(), $held->getMessage());
        self::assertNotNull($held->getValue());

        return $held->getValue();
    }

    /**
     * @param non-empty-list<NameTradeMember> $members
     * @param (\Closure(NameTradeMember): ?Result<mixed>)|null $before Answers in place of the media manager, or null to let it rename.
     */
    private function carryOut(NameTrades $trades, array $members, ?\Closure $before = null): \App\Library\Rename\NameTradeEnd
    {
        $result = $trades->carryOut($members, function (int $place) use ($members, $before): Result {
            return $before?->__invoke($members[$place]) ?? $this->managerRenames($members[$place]);
        });
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** @param non-empty-list<NameTradeMember> $members */
    private function carryOutUntilItStops(int $moves, array $members): void
    {
        $stopped = null;
        try {
            $this->carryOut($this->owed->trades(FileTransferFactory::stoppingAfterMoves($moves)), $members);
            // @phpstan-ignore catch.swallowedException (the throw stands in for a process that ends at this step)
        } catch (\RuntimeException $e) {
            $stopped = $e->getMessage();
        }
        self::assertStringContainsString('The run stopped', (string) $stopped);
    }

    /** @return list<OwedNameTrade> */
    private function waiting(): array
    {
        $rows = $this->owed->repository->all();
        self::assertTrue($rows->isSuccess(), $rows->getMessage());

        return $rows->getValue();
    }

    /** @return Result<mixed> */
    private function managerRenames(NameTradeMember $member): Result
    {
        self::assertFileExists($member->oldPath);
        self::assertFileDoesNotExist($member->newPath, 'Sonarr gives a file no name another file has');
        $this->renamed[] = (string) file_get_contents($member->oldPath);
        rename($member->oldPath, $member->newPath);
        $followed = FileTransferFactory::sidecarFiles()->renameWith($member->oldPath, $member->newPath);
        self::assertTrue($followed->isSuccess(), $followed->getMessage());

        return Result::success();
    }

    /** @return non-empty-list<NameTradeMember> */
    private function ring(int $count, ?int $byApp = null): array
    {
        if (!is_dir($this->folder . '/Subs')) {
            mkdir($this->folder . '/Subs');
        }
        $members = [new NameTradeMember($this->path(1), $this->path(1 % $count + 1), $byApp === 1)];
        for ($number = 1; $number <= $count; $number++) {
            file_put_contents($this->path($number), 'video ' . $number);
            file_put_contents($this->folder . '/E0' . $number . '.en.srt', 'subtitle ' . $number);
            file_put_contents($this->folder . '/E0' . $number . '.nfo', 'nfo ' . $number);
            mkdir($this->folder . '/E0' . $number . '.trickplay');
            file_put_contents($this->folder . '/E0' . $number . '.trickplay/1.jpg', 'picture ' . $number);
            mkdir($this->folder . '/Subs/E0' . $number);
            file_put_contents($this->folder . '/Subs/E0' . $number . '/en.srt', 'other subtitle ' . $number);
            if ($number > 1) {
                $members[] = new NameTradeMember($this->path($number), $this->path($number % $count + 1), $number === $byApp);
            }
        }

        return $members;
    }

    private function path(int $number): string
    {
        return $this->folder . '/E0' . $number . '.mkv';
    }

    /** Every file is at the next one's name, or at its own, with what is beside it, and nothing waits. */
    private function assertTraded(int $count, bool $traded): void
    {
        for ($number = 1; $number <= $count; $number++) {
            $at = $traded ? $number % $count + 1 : $number;
            foreach (['.mkv' => 'video ', '.en.srt' => 'subtitle ', '.nfo' => 'nfo ', '.trickplay/1.jpg' => 'picture '] as $ending => $bytes) {
                self::assertSame($bytes . $number, @file_get_contents($this->folder . '/E0' . $at . $ending), $ending . ' of file ' . $number . ' in ' . implode(', ', $this->names()));
            }
            self::assertSame('other subtitle ' . $number, @file_get_contents($this->folder . '/Subs/E0' . $at . '/en.srt'));
        }
        self::assertSame([], array_values(array_filter($this->names(), TempDirectoryNames::isInTradingNamesFolder(...))), 'no file waits under another name');
        self::assertCount($count * 4 + 1, $this->names());
        self::assertCount($count, array_diff((array) scandir($this->folder . '/Subs'), ['.', '..']));
    }

    /** @return list<string> */
    private function names(): array
    {
        return array_values(array_map(strval(...), array_diff((array) scandir($this->folder), ['.', '..'])));
    }
}
