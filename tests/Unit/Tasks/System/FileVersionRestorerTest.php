<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFolder;
use App\Library\Files\TrashCopyRepository;
use App\Library\Restore\FileRestoreService;
use App\Tasks\System\FileVersionRestorer;
use App\Tasks\TrackEdit\TrackPropertyReverter;
use App\Tasks\TrackEdit\TrackRevertCheck;
use PHPUnit\Framework\TestCase;

/** FileVersionRestorer hands the service the trash path a run recorded, and none without one. */
final class FileVersionRestorerTest extends TestCase
{
    /**
     * A version older than `media_file_trash_entries` has no recorded location of its own, so
     * the original copy its run recorded in `task_trash_copies` is the search hint.
     */
    public function testTheRecordedOriginalCopyIsTheHint(): void
    {
        $copies = $this->createMock(TrashCopyRepository::class);
        $copies->expects(self::once())->method('originalCopyOf')->with(5)->willReturn(Result::successWithString('/trash/run/a (1).mkv'));
        $copies->method('deleteOriginalCopiesOf')->willReturn(Result::success());
        $restored = Result::successWithArray(['restored_media_file_id' => 5, 'restored_path' => '/media/Show/a.mkv', 'superseded_media_file_id' => null, 'source_path' => '/trash/run/a (1).mkv']);
        $service = $this->createMock(FileRestoreService::class);
        $service->expects(self::once())->method('restore')->with(5, self::isInstanceOf(TrashFolder::class), '/trash/run/a (1).mkv')->willReturn($restored);

        self::assertSame($restored, $this->restorer($service, $copies)->restore(5, TrashFolder::of('FileRestoreSystemTask')));
    }

    /** No recorded copy, and a copy that could not be read, both leave the resolver to its fallback. */
    public function testAVersionNoRunRecordedHasNoHint(): void
    {
        foreach ([Result::successWithString(''), Result::databaseFailure('locked')] as $found) {
            $copies = self::createStub(TrashCopyRepository::class);
            $copies->method('originalCopyOf')->willReturn($found);
            $copies->method('deleteOriginalCopiesOf')->willReturn(Result::success());
            $refusal = Result::fileNotFoundFailure('The original file is no longer available.');
            $service = $this->createMock(FileRestoreService::class);
            $service->expects(self::once())->method('restore')->with(5, self::isInstanceOf(TrashFolder::class), null)->willReturn($refusal);

            self::assertSame($refusal, $this->restorer($service, $copies)->restore(5, TrashFolder::of('FileRestoreSystemTask')));
        }
    }

    public function testAVersionWithARecordIsWrittenBackInsteadOfMovedBack(): void
    {
        $check = TrackRevertCheck::refused('The file has changed since this edit.');
        $refusal = Result::invalidArgumentFailure('The file has changed since this edit.');
        $reverter = $this->createMock(TrackPropertyReverter::class);
        $reverter->expects(self::once())->method('check')->with(5)->willReturn($check);
        $reverter->expects(self::once())->method('revert')->with($check)->willReturn($refusal);
        $service = $this->createMock(FileRestoreService::class);
        $service->expects(self::never())->method('restore');
        $restorer = new FileVersionRestorer($service, self::createStub(TrashCopyRepository::class), self::createStub(ResultHandler::class), $reverter);

        self::assertSame($refusal, $restorer->restore(5, TrashFolder::of('FileRestoreSystemTask')));
    }

    private function restorer(FileRestoreService $service, TrashCopyRepository $copies): FileVersionRestorer
    {
        return new FileVersionRestorer($service, $copies, self::createStub(ResultHandler::class), self::noTrackReverts());
    }

    private static function noTrackReverts(): TrackPropertyReverter
    {
        $reverter = self::createStub(TrackPropertyReverter::class);
        $reverter->method('check')->willReturn(TrackRevertCheck::none());

        return $reverter;
    }
}
