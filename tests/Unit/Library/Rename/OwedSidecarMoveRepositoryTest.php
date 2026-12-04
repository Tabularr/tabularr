<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Core\Process\ProcessIdentity;
use App\Library\Rename\OwedSidecarMoves;
use App\Library\Rename\SidecarMove;
use PHPUnit\Framework\TestCase;
use Tests\Support\Library\OwedSidecarMovesFactory;

/** What a task writes down before a video moves is read back byte for byte, taken over once, and deleted. */
final class OwedSidecarMoveRepositoryTest extends TestCase
{
    public function testAPathWithEveryOddCharacterIsReadBackAsItWasWritten(): void
    {
        $owed = new OwedSidecarMovesFactory();
        // A name that is not UTF-8, a quote, a backslash, and a name in another script.
        $old = "/tv/Show/Caf\xE9 \"Night\" \ 夜 - S01E01";
        $new = '/tv/Show/Short - S01E01';
        $moves = [new SidecarMove($old . '.en.srt', $new . '.en.srt'), new SidecarMove($old . '.trickplay', $new . '.trickplay', true)];

        $written = $owed->repository->write($old . '.mkv', $new . '.mkv', $moves, new ProcessIdentity(42, 'mark'), 1_800_000_000);
        self::assertTrue($written->isSuccess(), $written->getMessage());
        $all = $owed->repository->all();
        self::assertTrue($all->isSuccess());

        self::assertCount(1, $all->getValue());
        $row = $all->getValue()[0];
        self::assertSame([$written->getValue(), $old . '.mkv', $new . '.mkv', 42, 'mark', 1_800_000_000], [$row->id, $row->videoPath, $row->newVideoPath, $row->writer->pid, $row->writer->startMark, $row->writtenAt]);
        self::assertEquals($moves, $row->moves);
    }

    public function testARowIsTakenOverOnceAndThenDeleted(): void
    {
        $owed = new OwedSidecarMovesFactory();
        $from = new ProcessIdentity(42, 'mark');
        $id = $owed->repository->write('/a.mkv', '/b.mkv', [new SidecarMove('/a.srt', '/b.srt')], $from, 1)->getValue();

        $first = $owed->repository->takeOver($id, $from, new ProcessIdentity(7, 'seven'));
        $second = $owed->repository->takeOver($id, $from, new ProcessIdentity(8, 'eight'));
        self::assertTrue($owed->repository->delete($id)->isSuccess());

        self::assertSame([true, false, 0], [$first->getValue(), $second->getValue(), $owed->count()]);
    }

    public function testTheFirstTimeARunCouldNotFinishARowIsKept(): void
    {
        $owed = new OwedSidecarMovesFactory();
        $id = $owed->repository->write('/a.mkv', '/b.mkv', [new SidecarMove('/a.srt', '/b.srt')], new ProcessIdentity(42, 'mark'), 1)->getValue();

        self::assertTrue($owed->repository->markUnfinished($id, 100)->isSuccess());
        self::assertTrue($owed->repository->markUnfinished($id, 200)->isSuccess());

        self::assertSame(100, $owed->repository->all()->getValue()[0]->unfinishedSince);
    }

    public function testARowHandedOverNamesNoProcessAndSaysSo(): void
    {
        $owed = new OwedSidecarMovesFactory();
        $id = $owed->repository->write('/a.mkv', '/b.mkv', [new SidecarMove('/a.srt', '/b.srt')], new ProcessIdentity(42, 'mark'), 1)->getValue();
        self::assertFalse($owed->repository->all()->getValue()[0]->isHandedOver());

        self::assertTrue($owed->repository->handOver($id)->isSuccess());

        $row = $owed->repository->all()->getValue()[0];
        self::assertSame([0, OwedSidecarMoves::HANDED_OVER, true], [$row->writer->pid, $row->writer->startMark, $row->isHandedOver()]);
    }
}
