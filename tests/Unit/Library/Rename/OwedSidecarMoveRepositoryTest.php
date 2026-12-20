<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Core\Process\ProcessIdentity;
use App\Library\Rename\OwedRenameNote;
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

    /** The row must reach the disk before the video moves, or a power cut after the move leaves the subtitles at the old name and nothing that knows of them. */
    public function testARowIsOnTheDiskBeforeTheVideoMoves(): void
    {
        $owed = new OwedSidecarMovesFactory();
        self::assertTrue($owed->db->exec('PRAGMA main.synchronous = NORMAL'));
        self::assertTrue($owed->db->exec('CREATE TEMP TABLE seen_level (level INTEGER)'));
        self::assertTrue($owed->db->exec('CREATE TEMP TRIGGER owed_level AFTER INSERT ON main.scan_owed_work_items
            BEGIN INSERT INTO seen_level SELECT synchronous FROM pragma_synchronous; END'));

        self::assertTrue($owed->repository->write('/a.mkv', '/b.mkv', [new SidecarMove('/a.srt', '/b.srt')], new ProcessIdentity(42, 'mark'), 1)->isSuccess());

        self::assertSame(2, (int) $owed->db->querySingle('SELECT group_concat(level) FROM seen_level'));
        self::assertSame(1, (int) $owed->db->querySingle('PRAGMA main.synchronous'));
    }

    public function testARowIsTakenOverOnceAndThenDeleted(): void
    {
        $owed = new OwedSidecarMovesFactory();
        $from = new ProcessIdentity(42, 'mark');
        $id = $owed->repository->write('/a.mkv', '/b.mkv', [new SidecarMove('/a.srt', '/b.srt')], $from, 1)->getValue();

        $first = $owed->repository->rows->takeOver($id, $from, new ProcessIdentity(7, 'seven'));
        $second = $owed->repository->rows->takeOver($id, $from, new ProcessIdentity(8, 'eight'));
        self::assertTrue($owed->repository->rows->delete($id)->isSuccess());

        self::assertSame([true, false, 0], [$first->getValue(), $second->getValue(), $owed->count()]);
    }

    /** The time of the first attempt that failed stays, the reason is the last one, and each wait is longer up to a quarter of an hour. */
    public function testARowThatCannotBeFinishedSaysSinceWhenWhyAndWhenItIsTriedAgain(): void
    {
        $owed = new OwedSidecarMovesFactory();
        $id = $owed->repository->write('/a.mkv', '/b.mkv', [new SidecarMove('/a.srt', '/b.srt')], new ProcessIdentity(42, 'mark'), 1)->getValue();
        $note = fn(): OwedRenameNote => $owed->repository->all()->getValue()[0]->note;
        self::assertTrue($note()->isDue(1));

        $waits = [];
        for ($now = 100; count($waits) < 8; $now = $note()->retryAt) {
            self::assertTrue($owed->repository->rows->waits($id, $note(), 'reason ' . $now, $now)->isSuccess());
            $waits[] = $note()->retryAt - $now;
            self::assertFalse($note()->isDue($now));
            self::assertSame([100, 'reason ' . $now], [$note()->unfinishedSince, $note()->why]);
        }

        self::assertSame([30, 60, 120, 240, 480, 900, 900, 900], $waits);
        self::assertSame(8, $note()->tries);
    }

    public function testARowNamesItsRunWhetherThatAsksConnectionsAndItsVolumes(): void
    {
        $owed = new OwedSidecarMovesFactory();
        $owed->process->beginRun(12, false);
        $folder = str_replace('\\', '/', __DIR__);

        self::assertTrue($owed->repository->write($folder . '/a.mkv', $folder . '/Not There/b.mkv', [], new ProcessIdentity(42, 'mark'), 1, true)->isSuccess());

        $row = $owed->repository->all()->getValue()[0];
        self::assertSame([12, false], [$row->note->jobId, $row->note->asks]);
        self::assertSame([$folder, $folder . '/Not There'], array_keys($row->note->volumes));
        self::assertNotSame('', $row->note->volumes[$folder]);
        self::assertSame($row->note->volumes[$folder], $row->note->volumes[$folder . '/Not There'], 'a folder to be made is on the volume of the one above it');
        self::assertTrue($row->mayStillMove());
    }

    public function testARowHandedOverNamesNoProcessAndSaysSo(): void
    {
        $owed = new OwedSidecarMovesFactory();
        $id = $owed->repository->write('/a.mkv', '/b.mkv', [new SidecarMove('/a.srt', '/b.srt')], new ProcessIdentity(42, 'mark'), 1)->getValue();
        self::assertFalse($owed->repository->all()->getValue()[0]->mayStillMove());

        self::assertTrue($owed->repository->handOver($id)->isSuccess());

        $row = $owed->repository->all()->getValue()[0];
        self::assertSame([0, OwedSidecarMoves::HANDED_OVER, true], [$row->writer->pid, $row->writer->startMark, $row->mayStillMove()]);
    }
}
