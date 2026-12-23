<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Restore;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Models\MediaFile;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarMove;
use App\Library\Restore\RestoredSidecars;
use App\Library\Services\ProcessedFileLineageService;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileRowLookup;

/**
 * A restore puts sidecars back and sets a joined subtitle aside only on what the database
 * answers about them, so a read it does not answer moves no sidecar and stops the restore of a
 * joined subtitle, rather than be taken for a sidecar no replacement renamed or a subtitle that
 * no join made.
 */
final class RestoredSidecarsReadsTest extends TestCase
{
    private MediaFileRepository&Stub $files;
    private SidecarFiles&Stub $sidecars;

    protected function setUp(): void
    {
        $this->files = self::createStub(MediaFileRepository::class);
        $this->sidecars = self::createStub(SidecarFiles::class);
    }

    public function testASidecarWhoseDeletedRowReadFailsIsNotRenamedBack(): void
    {
        $sidecars = $this->createMock(SidecarFiles::class);
        $this->sidecars = $sidecars;
        $sidecars->method('plan')->willReturn(Result::successWithArray([
            new SidecarMove('/library/Film/Film.remux.en.srt', '/library/Film/Film.en.srt'),
        ]));
        $sidecars->method('isTaken')->willReturn(false);
        $sidecars->expects(self::never())->method('move');
        $this->files->method('findLastDeletedReasonByPath')->willReturn(FileRowLookup::failed());
        $this->files->method('findLiveFileByPath')->willReturn(FileRowLookup::found(['media_file_id' => 41]));

        self::assertSame([], $this->sidecars()->renameBack('/library/Film/Film.remux.mkv', '/library/Film/Film.mkv'));
    }

    public function testASidecarTheReplacementRenamedIsRenamedBack(): void
    {
        $sidecars = $this->createMock(SidecarFiles::class);
        $this->sidecars = $sidecars;
        $move = new SidecarMove('/library/Film/Film.remux.en.srt', '/library/Film/Film.en.srt');
        $sidecars->method('plan')->willReturn(Result::successWithArray([$move]));
        $sidecars->method('isTaken')->willReturn(false);
        $sidecars->expects(self::once())->method('move')->with([$move])->willReturn([]);
        $this->files->method('findLastDeletedReasonByPath')->willReturn(Result::successWithString(DeleteReason::RENAMED));
        $this->files->method('findLiveFileByPath')->willReturn(FileRowLookup::found(['media_file_id' => 41]));

        self::assertSame([], $this->sidecars()->renameBack('/library/Film/Film.remux.mkv', '/library/Film/Film.mkv'));
    }

    public function testAJoinedSubtitleWhosePartsReadFailsStopsTheRestore(): void
    {
        $this->files->method('findVersionPathsWithTheirVideo')->willReturn(FileRowLookup::failed());

        $joined = $this->sidecars()->joinedFrom($this->subtitle());

        self::assertTrue($joined->isFailure(), 'A read of the parts that failed was taken for a subtitle that no join made.');
    }

    public function testAJoinedSubtitleWithoutPartsAnswersNone(): void
    {
        $this->files->method('findVersionPathsWithTheirVideo')->willReturn(Result::successWithArray([]));

        $joined = $this->sidecars()->joinedFrom($this->subtitle());

        self::assertSame([true, null], [$joined->isSuccess(), $joined->getValue()]);
    }

    /**
     * A part of a split set aside by a restore of its original brings back the files the same
     * restore set aside with it: the ones beside it named for it, and the ones of its own folder in
     * `Subs`, but not another part's, and not one rolled back at another time.
     */
    public function testAPartSetAsideBringsBackWhatWasSetAsideWithIt(): void
    {
        $files = $this->createMock(MediaFileRepository::class);
        $this->files = $files;
        $files->expects(self::once())->method('findDeletedBetween')
            ->with(DeleteReason::ROLLED_BACK, '2026-12-03 10:00:00', '2026-12-03 10:02:00')
            ->willReturn(Result::successWithArray([
                20 => '/tv/Show/Season 01/Show - S01E01.mkv',
                21 => '/tv/Show/Season 01/Show - S01E01.en.srt',
                22 => '/tv/Show/Season 01/Show - S01E02.en.srt',
                23 => '/tv/Show/Season 01/subs/Show - S01E01/2_English.srt',
                24 => '/tv/Show/Season 01/Subs/Show - S01E02/2_English.srt',
                25 => '/tv/Show/Other/Show - S01E01.en.srt',
            ]));

        $back = $this->sidecars()->setAsideWith(new MediaFile(
            id: 20,
            mediaItemId: 5,
            libraryId: 1,
            filePath: '/tv/Show/Season 01/Show - S01E01.mkv',
            filename: 'Show - S01E01.mkv',
            fileExtension: 'mkv',
            fileSize: 10,
            edgeHash: null,
            fileMtime: 1,
            deletedAt: '2026-12-03 10:01:00',
            deletedReason: DeleteReason::ROLLED_BACK,
            createdAt: '2026-12-01 00:00:00',
        ));

        self::assertTrue($back->isSuccess(), $back->getMessage());
        self::assertEqualsCanonicalizing([21, 23], $back->getValue());
    }

    private function subtitle(): MediaFile
    {
        return new MediaFile(
            id: 12,
            mediaItemId: 5,
            libraryId: 1,
            filePath: '/library/Film/Film (1999) - cd1.en.srt',
            filename: 'Film (1999) - cd1.en.srt',
            fileExtension: 'srt',
            fileSize: 10,
            edgeHash: null,
            fileMtime: 1,
            deletedAt: '2026-11-30 00:00:00',
            deletedReason: DeleteReason::JOINED,
            createdAt: '2026-11-30 00:00:00',
        );
    }

    private function sidecars(): RestoredSidecars
    {
        return new RestoredSidecars(
            $this->files,
            self::createStub(MediaFileEventRepository::class),
            self::createStub(ProcessedFileLineageService::class),
            $this->sidecars,
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(MediaFileReleaseRepository::class),
            self::createStub(RegenerableFileDataCleaner::class),
            self::createStub(SubtitleChecks::class),
        );
    }
}
