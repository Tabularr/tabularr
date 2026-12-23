<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Services;

use App\Core\Files\FileTypeService;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MusicTagIdentityRefiner;
use App\Library\Identity\PeopleCreditRouter;
use App\Library\Merge\MetadataMergeService;
use App\Library\Scanner\ScanOwedTitleReads;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Services\MediaInfoReadFollowUp;
use App\MediaProcessing\Subtitles\Checks\EmbeddedTrackChecks;
use App\MediaProcessing\Subtitles\Inventory\TracksATaskAdded;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * A file Read Missing MediaInfo reads ends as the scan's own MediaInfo step leaves one: its
 * song placed on its album, its people routed, its music title merged, and its owed subtitle
 * tracks listed.
 */
#[AllowMockObjectsWithoutExpectations]
final class MediaInfoReadFollowUpTest extends TestCase
{
    public function testEveryFileReadIsPlacedRoutedAndMergedInTheScansOrder(): void
    {
        $order = [];
        $refiner = $this->createMock(MusicTagIdentityRefiner::class);
        $refiner->expects(self::once())->method('refineFiles')->with([3, 4])->willReturnCallback(static function () use (&$order): Result {
            $order[] = 'refine';

            return Result::successWithInt(1);
        });
        $refiner->expects(self::once())->method('titleIdsForFiles')->with([3, 4])->willReturn([9]);
        $router = $this->createMock(PeopleCreditRouter::class);
        $router->expects(self::once())->method('routeForFiles')->with([3, 4])->willReturnCallback(static function () use (&$order): Result {
            $order[] = 'route';

            return Result::successWithInt(1);
        });
        $merge = $this->createMock(MetadataMergeService::class);
        $merge->expects(self::once())->method('mergeTitles')->with([9])->willReturnCallback(static function () use (&$order): Result {
            $order[] = 'merge';

            return Result::successWithInt(1);
        });

        $this->followUp($refiner, $router, $merge)->filesRead([3, 4]);

        self::assertSame(['refine', 'route', 'merge'], $order);
    }

    /**
     * A song the task placed on its album from its tags leaves an album the media managers and
     * the media servers have not read, so the next Library Scan over it reads it, as the scan's
     * own MediaInfo step makes that scan read it.
     */
    public function testTheMusicTitlesOfTheFilesReadAreOwedARead(): void
    {
        $refiner = self::createConfiguredStub(MusicTagIdentityRefiner::class, ['refineFiles' => Result::successWithInt(1), 'titleIdsForFiles' => [9, 12]]);
        $owed = $this->createMock(ScanOwedTitleReads::class);
        $owed->expects(self::once())->method('owe')->with([9, 12], FileTypeService::CATEGORY_AUDIO);

        $this->followUp($refiner, owed: $owed)->filesRead([3, 4]);
    }

    public function testAReadOfNoMusicFileOwesNoRead(): void
    {
        $owed = $this->createMock(ScanOwedTitleReads::class);
        $owed->expects(self::never())->method('owe');

        $this->followUp(owed: $owed)->filesRead([3]);
    }

    public function testAReadOfNoMusicFileMergesNothing(): void
    {
        $refiner = self::createConfiguredStub(MusicTagIdentityRefiner::class, ['refineFiles' => Result::successWithInt(0), 'titleIdsForFiles' => []]);
        $merge = $this->createMock(MetadataMergeService::class);
        $merge->expects(self::never())->method('mergeTitles');

        $this->followUp($refiner, null, $merge)->filesRead([3]);
    }

    public function testNothingReadDoesNothing(): void
    {
        $refiner = $this->createMock(MusicTagIdentityRefiner::class);
        $refiner->expects(self::never())->method('refineFiles');

        $this->followUp($refiner)->filesRead([]);
    }

    /**
     * A video a scan noted and left unread is owed a listing. Once its MediaInfo is read, its
     * tracks are listed, and one whose MediaInfo is still missing is owed again.
     */
    public function testAnOwedVideoIsListedOnceReadAndOneStillUnreadIsOwedAgain(): void
    {
        $track = new MediaInfoText(mediaFileId: 3, streamOrder: 2, trackId: 3, uniqueId: '1001', format: 'UTF-8', language: 'en', languageNormalized: 'en');
        $repository = self::createStub(MediaInfoRepository::class);
        $repository->method('findRecordByMediaFileId')->willReturnCallback(static fn(int $id): Result => $id === 3
            ? Result::successWithObject(new MediaInfoRecord(textTracks: [$track]))
            : Result::success());
        $checks = $this->createMock(EmbeddedTrackChecks::class);
        $checks->method('listsArrivingTracks')->willReturn(true);
        $added = new TracksATaskAdded([0]);
        $checks->expects(self::once())->method('takeOwedListings')->with([3, 4, 5])->willReturn(Result::successWithArray([3 => $added, 4 => $added]));
        $checks->expects(self::once())->method('videoFound')->with(3, [$track], $added)->willReturn(Result::successWithInt(1));
        $checks->expects(self::once())->method('oweListing')->with([4], [3 => $added, 4 => $added])->willReturn(Result::success());

        $this->followUp(checks: $checks, repository: $repository)->filesRead([3, 4, 5]);
    }

    public function testNoListingIsTakenWhileArrivingTracksAreNotListed(): void
    {
        $checks = $this->createMock(EmbeddedTrackChecks::class);
        $checks->method('listsArrivingTracks')->willReturn(false);
        $checks->expects(self::never())->method('takeOwedListings');

        $this->followUp(checks: $checks)->filesRead([3]);
    }

    private function followUp(
        ?MusicTagIdentityRefiner $refiner = null,
        ?PeopleCreditRouter $router = null,
        ?MetadataMergeService $merge = null,
        ?EmbeddedTrackChecks $checks = null,
        ?MediaInfoRepository $repository = null,
        ?ScanOwedTitleReads $owed = null,
    ): MediaInfoReadFollowUp {
        return new MediaInfoReadFollowUp(
            $refiner ?? self::createConfiguredStub(MusicTagIdentityRefiner::class, ['refineFiles' => Result::successWithInt(0), 'titleIdsForFiles' => []]),
            $router ?? self::createConfiguredStub(PeopleCreditRouter::class, ['routeForFiles' => Result::successWithInt(0)]),
            $merge ?? self::createConfiguredStub(MetadataMergeService::class, ['mergeTitles' => Result::successWithInt(0)]),
            $repository ?? self::createStub(MediaInfoRepository::class),
            $checks ?? self::createConfiguredStub(EmbeddedTrackChecks::class, ['listsArrivingTracks' => false]),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            $owed ?? self::createStub(ScanOwedTitleReads::class),
        );
    }
}
