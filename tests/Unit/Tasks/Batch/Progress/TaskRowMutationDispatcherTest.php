<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Progress;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Progress\TaskRowMutationDispatcher;
use App\Tasks\Batch\Results\MediaMutationFact;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Locks the single exhaustive mapping from a typed {@see MediaMutationFact} to the
 * browser row-mutation publish call. Every row.mutation the task engine produces is
 * backed by one of these facts. Nothing is rediscovered from history strings.
 */
final class TaskRowMutationDispatcherTest extends TestCase
{
    /** @var MercurePublisher&MockObject */
    private MercurePublisher $publisher;

    private TaskRowMutationDispatcher $dispatcher;

    protected function setUp(): void
    {
        $this->publisher = $this->createMock(MercurePublisher::class);
        $this->dispatcher = new TaskRowMutationDispatcher(
            $this->publisher,
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );
    }

    /** @return Result<null> */
    private static function ok(): Result
    {
        return Result::success('', LogLevel::Debug)->withCategory('test');
    }

    public function testContentReplacedWithNewIdPublishesAddRemove(): void
    {
        // The id changed (10 to 20), so the DOM row must be swapped: remove old, add new.
        $this->publisher->expects($this->once())
            ->method('publishAddRemove')->with(42, 20, 10)->willReturn(self::ok());
        $this->publisher->expects($this->never())->method('publishFileMutated');

        $this->dispatcher->dispatch(42, [MediaMutationFact::contentReplaced(10, 20)]);
    }

    public function testContentReplacedInPlaceWithSameIdPublishesReplace(): void
    {
        // Same id on both sides. Refresh the row in place, never an add_remove.
        $this->publisher->expects($this->once())
            ->method('publishFileMutated')->with(42, 15)->willReturn(self::ok());
        $this->publisher->expects($this->never())->method('publishAddRemove');

        $this->dispatcher->dispatch(42, [MediaMutationFact::contentReplaced(15, 15)]);
    }

    public function testRenamedPublishesAddRemove(): void
    {
        $this->publisher->expects($this->once())
            ->method('publishAddRemove')->with(1, 8, 7)->willReturn(self::ok());

        $this->dispatcher->dispatch(1, [MediaMutationFact::renamed(7, 8)]);
    }

    public function testMovedPublishesAddRemove(): void
    {
        $this->publisher->expects($this->once())
            ->method('publishAddRemove')->with(1, 6, 5)->willReturn(self::ok());

        $this->dispatcher->dispatch(1, [MediaMutationFact::moved(5, 6)]);
    }

    /** An open table lists the folder a file left, and the one it came to, again. */
    public function testAMoveNamesTheFolderTheFileLeftAndTheOneItCameTo(): void
    {
        $this->publisher->expects($this->once())
            ->method('publishAddRemove')->with(1, 6, 5, '/media/tv/Show', '/media/tv2/Show')->willReturn(self::ok());

        $this->dispatcher->dispatch(1, [MediaMutationFact::relocated(5, 6, '/media/tv/Show/a.mkv', '/media/tv2/Show/a.mkv')]);
    }

    /** No row takes the place of a file in a folder that no library holds, so its row goes. */
    public function testAMoveOutOfEveryLibraryPublishesRemove(): void
    {
        $this->publisher->expects($this->once())
            ->method('publishFileRemoved')->with(1, 5, '/media/tv/Show')->willReturn(self::ok());
        $this->publisher->expects($this->never())->method('publishAddRemove');

        $this->dispatcher->dispatch(1, [MediaMutationFact::movedOutOfEveryLibrary(5, '/media/tv/Show/a.mkv')]);
    }

    public function testARemovalNamesTheFolderTheFileLeft(): void
    {
        $this->publisher->expects($this->exactly(2))
            ->method('publishFileRemoved')->with(9, 99, '/media/tv/Show')->willReturn(self::ok());

        $this->dispatcher->dispatch(9, [
            MediaMutationFact::trashed(99, '/media/tv/Show/a.mkv'),
            MediaMutationFact::auxConsumed(99, '/media/tv/Show/a.srt'),
        ]);
    }

    public function testTrashedPublishesRemove(): void
    {
        $this->publisher->expects($this->once())
            ->method('publishFileRemoved')->with(9, 99)->willReturn(self::ok());

        $this->dispatcher->dispatch(9, [MediaMutationFact::trashed(99)]);
    }

    public function testAuxConsumedPublishesRemove(): void
    {
        $this->publisher->expects($this->once())
            ->method('publishFileRemoved')->with(9, 30)->willReturn(self::ok());

        $this->dispatcher->dispatch(9, [MediaMutationFact::auxConsumed(30)]);
    }

    public function testSidecarAddedPublishesInsert(): void
    {
        $this->publisher->expects($this->once())
            ->method('publishFileInserted')->with(3, 7)->willReturn(self::ok());

        $this->dispatcher->dispatch(3, [MediaMutationFact::sidecarAdded(7)]);
    }

    public function testIndependentAddedPublishesInsert(): void
    {
        $this->publisher->expects($this->once())
            ->method('publishFileInserted')->with(3, 101)->willReturn(self::ok());

        $this->dispatcher->dispatch(3, [MediaMutationFact::independentAdded(101)]);
    }

    public function testSplitIntoIndependentPublishesAddRemoveMany(): void
    {
        // One source consumed into many episode rows. A single atomic add-remove-many.
        $this->publisher->expects($this->once())
            ->method('publishAddRemoveMany')->with(7, [101, 102, 103], 55)->willReturn(self::ok());

        $this->dispatcher->dispatch(7, [MediaMutationFact::splitIntoIndependent(55, [101, 102, 103])]);
    }

    public function testDispatchesEveryFactInOrder(): void
    {
        // A batch of mixed facts each reach their own publish call.
        $this->publisher->expects($this->once())->method('publishAddRemove')->willReturn(self::ok());
        $this->publisher->expects($this->once())->method('publishFileRemoved')->willReturn(self::ok());
        $this->publisher->expects($this->once())->method('publishFileInserted')->willReturn(self::ok());

        $this->dispatcher->dispatch(1, [
            MediaMutationFact::contentReplaced(10, 20),
            MediaMutationFact::auxConsumed(30),
            MediaMutationFact::sidecarAdded(40),
        ]);
    }

    public function testEmptyFactListPublishesNothing(): void
    {
        $this->publisher->expects($this->never())->method($this->anything());

        $this->dispatcher->dispatch(1, []);
    }

    /** @return iterable<string, array{MediaMutationFact}> */
    public static function unusableFacts(): iterable
    {
        yield 'trash zero' => [MediaMutationFact::trashed(0)];
        yield 'trash negative' => [MediaMutationFact::trashed(-1)];
        yield 'consumed zero' => [MediaMutationFact::auxConsumed(0)];
        yield 'sidecar zero' => [MediaMutationFact::sidecarAdded(0)];
        yield 'independent zero' => [MediaMutationFact::independentAdded(0)];
        yield 'replacement zero' => [MediaMutationFact::contentReplaced(2, 0)];
        yield 'moved out of every library, zero' => [MediaMutationFact::movedOutOfEveryLibrary(0, '/media/a.mkv')];
        yield 'split zero source' => [MediaMutationFact::splitIntoIndependent(0, [2])];
        yield 'split negative source' => [MediaMutationFact::splitIntoIndependent(-1, [2])];
        yield 'split no outputs' => [MediaMutationFact::splitIntoIndependent(2, [])];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unusableFacts')]
    public function testUnusableIdentitiesPublishNothing(MediaMutationFact $fact): void
    {
        $this->publisher->expects($this->never())->method($this->anything());

        $this->dispatcher->dispatch(1, [$fact]);
    }

    public function testTheFirstSuccessorAndSourceIdsAreRealRows(): void
    {
        $this->publisher->expects($this->exactly(2))->method('publishAddRemove')
            ->willReturnCallback(static function (int $jobId, int $newId, int $source): Result {
                self::assertSame(1, $jobId);
                self::assertContains([$newId, $source], [[1, 2], [2, 1]]);

                return self::ok();
            });
        $this->publisher->expects($this->never())->method('publishFileMutated');

        $this->dispatcher->dispatch(1, [MediaMutationFact::contentReplaced(2, 1), MediaMutationFact::moved(1, 2)]);
    }

    public function testAReplacementWithoutAPredecessorRefreshesItsSuccessor(): void
    {
        $this->publisher->expects($this->once())->method('publishFileMutated')->with(1, 2)->willReturn(self::ok());
        $this->publisher->expects($this->never())->method('publishAddRemove');

        $this->dispatcher->dispatch(1, [MediaMutationFact::contentReplaced(0, 2)]);
    }
}
