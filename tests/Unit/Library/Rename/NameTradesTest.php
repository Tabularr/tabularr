<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Core\Files\TempDirectoryNames;
use App\Core\Models\Result;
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
                return str_ends_with($source, 'E01.mkv') && TempDirectoryNames::isTradingName($destination)
                    ? Result::fileSystemFailure('another program has it open')
                    : $this->real->rename($source, $destination);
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

    public function testTheFilesBesideVideosWaitWhileSomethingElseRuns(): void
    {
        $this->ring(2);
        $seen = [];

        $answer = $this->owed->trades()->without([$this->path(1), $this->path(2)], function () use (&$seen): Result {
            $seen = array_values(array_filter($this->names(), static fn(string $name): bool => !TempDirectoryNames::isTradingName($name)));

            return Result::success('moved');
        }, static fn(): bool => false);

        self::assertTrue($answer->isSuccess());
        self::assertSame('moved', $answer->getMessage());
        self::assertSame(['E01.mkv', 'E02.mkv', 'Subs'], $seen);
        $this->assertTraded(2, false);
        self::assertSame(0, $this->owed->count());
    }

    public function testWhatMayStillGoOnKeepsTheFilesWaitingForTheNextRun(): void
    {
        $this->ring(2);

        $answer = $this->owed->trades()->without([$this->path(1)], static fn(): Result => Result::runtimeFailure('no answer'), static fn(Result $answer): bool => $answer->isRuntimeFailure());

        self::assertTrue($answer->isRuntimeFailure());
        self::assertFileDoesNotExist($this->folder . '/E01.en.srt');
        $waiting = $this->waiting();
        self::assertSame(0, $waiting[0]->writer->pid, 'the row belongs to no process, so the next run takes it');
        self::assertTrue($this->owed->trades()->finish($waiting[0])->finished);
        $this->assertTraded(2, false);
    }

    public function testNothingIsWrittenDownForVideosWithNothingBesideThem(): void
    {
        file_put_contents($this->path(1), 'video 1');

        $answer = $this->owed->trades()->without([$this->path(1)], fn(): Result => Result::successWithInt($this->owed->count()), static fn(): bool => false);

        self::assertTrue($answer->isSuccess());
        self::assertSame(0, $answer->getValue());
    }

    public function testAFileThatTookANameMeanwhileIsNotReplaced(): void
    {
        $logger = new SpyLogger();
        $answer = $this->owed->trades(logger: $logger)->without([$this->ringOfOne()], function (): Result {
            file_put_contents($this->folder . '/E01.nfo', 'written meanwhile');

            return Result::success();
        }, static fn(): bool => false);

        self::assertTrue($answer->isSuccess());
        self::assertNotSame([], $logger->messagesAt(\App\Core\Models\LogLevel::Warning));
        self::assertSame('written meanwhile', file_get_contents($this->folder . '/E01.nfo'));
        self::assertSame('nfo 1', file_get_contents($this->folder . '/E01.2.nfo'));
        self::assertSame([], array_values(array_filter($this->names(), TempDirectoryNames::isTradingName(...))));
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

    private function ringOfOne(): string
    {
        $this->ring(1);

        return $this->path(1);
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
        self::assertSame([], array_values(array_filter($this->names(), TempDirectoryNames::isTradingName(...))), 'no file waits under another name');
        self::assertCount($count * 4 + 1, $this->names());
        self::assertCount($count, array_diff((array) scandir($this->folder . '/Subs'), ['.', '..']));
    }

    /** @return list<string> */
    private function names(): array
    {
        return array_values(array_map(strval(...), array_diff((array) scandir($this->folder), ['.', '..'])));
    }
}
