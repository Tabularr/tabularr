<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Core\Files\TempDirectoryNames;
use App\Core\Models\Result;
use App\Library\Rename\HeldSidecars;
use App\Library\Rename\NameTradeMember;
use App\Library\Rename\NameTrades;
use App\Library\Rename\OwedNameTrade;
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
        // The media manager's stand-in moved what is beside the first file itself, once it was back at its old name.
        self::assertSame([0, 4, 4], array_map(static fn(array $moves): int => count(array_filter($moves, static fn(\App\Library\Rename\SidecarMove $move): bool => $move->oldPath !== $move->newPath)), $end->getValue()->sidecars));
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
