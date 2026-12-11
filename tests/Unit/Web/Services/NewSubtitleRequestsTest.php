<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadAction;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadHistories;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadHistory;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadLookup;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadOutcome;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadReader;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadRecord;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadRepository;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerFollows;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerFollowsRegistry;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerOffer;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestAction;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Services\Files\SubtitleCompareReader;
use App\Web\Services\NewSubtitleRequests;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Files\SidecarLocatorFactory;
use Tests\Support\Subtitles\CueListLoaderFactory;

/**
 * The requests New Subtitles sends a subtitle manager change a file in the library, as Delete
 * Title makes Sonarr delete one, so Library Access set to Read Only refuses them before a request
 * is written or the task that sends it starts.
 */
final class NewSubtitleRequestsTest extends TestCase
{
    public function testLibraryAccessSetToReadOnlyRefusesARequestWithItsReason(): void
    {
        $requests = $this->createMock(SubtitleManagerRequestRepository::class);
        $requests->method('latestOf')->willReturn(Result::successWithArray([]));
        $requests->expects(self::never())->method('add');
        $tasks = $this->createMock(TaskHandler::class);
        $tasks->expects(self::never())->method('launch');

        $asked = $this->service($requests, $tasks, FixedWritePolicy::globallyReadOnly())->ask([7], SubtitleManagerRequestAction::Reject);

        self::assertTrue($asked->isFailure());
        self::assertSame(WritePolicy::GLOBAL_READ_ONLY_MESSAGE, $asked->getMessage());
    }

    /**
     * A subtitle a scan listed is asked about when the history of a subtitle manager holds it,
     * because the history, not what listed the row, says the subtitle is the subtitle manager's.
     */
    public function testARowAScanListedWhoseSubtitleTheHistoryHoldsIsAskedAbout(): void
    {
        $requests = $this->createMock(SubtitleManagerRequestRepository::class);
        $requests->method('latestOf')->willReturn(Result::successWithArray([]));
        $requests->expects(self::once())->method('add')->with(SubtitleManagerRequestAction::Resync, [7 => 40])->willReturn(Result::successWithArray([3]));
        $tasks = $this->createMock(TaskHandler::class);
        $tasks->expects(self::once())->method('launch')->willReturn(Result::successWithArray(['job_id' => 9]));

        $asked = $this->service($requests, $tasks, FixedWritePolicy::readAndWrite(), NewSubtitleSource::Scan, self::record(SubtitleDownloadAction::Downloaded))->ask([7], SubtitleManagerRequestAction::Resync);

        self::assertTrue($asked->isSuccess(), $asked->getMessage());
    }

    /**
     * The line the page shows once the requests are written says that Tabularr is asking, because
     * the run that sends them has not ended yet, and names the connection the run asks, as the
     * toast of a request that fails does, with the ids of the requests the line waits for.
     */
    public function testTheLineSaysTabularrIsAskingTheConnectionByItsName(): void
    {
        $requests = $this->createStub(SubtitleManagerRequestRepository::class);
        $requests->method('latestOf')->willReturn(Result::successWithArray([]));
        $requests->method('add')->willReturn(Result::successWithArray([3]));
        $tasks = $this->createStub(TaskHandler::class);
        $tasks->method('launch')->willReturn(Result::successWithArray(['job_id' => 9]));

        $asked = $this->service($requests, $tasks, FixedWritePolicy::readAndWrite(), NewSubtitleSource::Bazarr, self::record(SubtitleDownloadAction::Downloaded))->ask([7], SubtitleManagerRequestAction::Reject);

        self::assertTrue($asked->isSuccess(), $asked->getMessage());
        self::assertSame(['message' => 'Tabularr is asking Lab Bazarr to delete and blacklist 1 subtitle and to search for another.', 'requests' => [3]], $asked->getValue());
    }

    public function testARowAScanListedThatNoHistoryHoldsIsNotAskedAbout(): void
    {
        $requests = $this->createMock(SubtitleManagerRequestRepository::class);
        $requests->method('latestOf')->willReturn(Result::successWithArray([]));
        $requests->expects(self::never())->method('add');
        $tasks = $this->createMock(TaskHandler::class);
        $tasks->expects(self::never())->method('launch');

        self::assertTrue($this->service($requests, $tasks, FixedWritePolicy::readAndWrite(), NewSubtitleSource::Scan)->ask([7], SubtitleManagerRequestAction::Resync)->isFailure());
    }

    /**
     * Delete and Blacklist of a subtitle someone uploaded in Bazarr is refused with the reason,
     * because Bazarr's blacklist keeps nothing from coming back that came from no provider, while
     * Ask Bazarr to Sync of the same subtitle is sent.
     */
    public function testDeleteAndBlacklistOfAnUploadIsRefusedWithTheReason(): void
    {
        $requests = $this->createMock(SubtitleManagerRequestRepository::class);
        $requests->method('latestOf')->willReturn(Result::successWithArray([]));
        $requests->expects(self::never())->method('add');
        $tasks = $this->createMock(TaskHandler::class);
        $tasks->expects(self::never())->method('launch');

        $asked = $this->service($requests, $tasks, FixedWritePolicy::readAndWrite(), NewSubtitleSource::Bazarr, self::record(SubtitleDownloadAction::Uploaded))->ask([7], SubtitleManagerRequestAction::Reject);

        self::assertTrue($asked->isFailure());
        self::assertSame(SubtitleManagerOffer::UPLOAD_NOT_BLACKLISTED, $asked->getMessage());
    }

    /**
     * The request the page sends returns as soon as the requests are written, and never waits on
     * the subtitle manager, which the task asks: naming the connection in the line asks Bazarr
     * nothing, though a connection that leaves a kind blank would have Bazarr asked which Sonarr
     * and Radarr it follows. A Bazarr that answers late then holds no page request, so the rows
     * say at once that they wait.
     */
    public function testTheLineNamesTheConnectionWithoutAskingTheSubtitleManager(): void
    {
        $requests = $this->createStub(SubtitleManagerRequestRepository::class);
        $requests->method('latestOf')->willReturn(Result::successWithArray([]));
        $requests->method('add')->willReturn(Result::successWithArray([3]));
        $tasks = $this->createStub(TaskHandler::class);
        $tasks->method('launch')->willReturn(Result::successWithArray(['job_id' => 9]));
        $asked = 0;

        $result = $this->service($requests, $tasks, FixedWritePolicy::readAndWrite(), NewSubtitleSource::Bazarr, self::record(SubtitleDownloadAction::Downloaded), $this->realReader($asked))
            ->ask([7], SubtitleManagerRequestAction::Reject);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('Tabularr is asking Lab Bazarr to delete and blacklist 1 subtitle and to search for another.', $result->getValue()['message']);
        self::assertSame(0, $asked, 'The page request asked Bazarr which media managers it follows.');
    }

    /**
     * A reader over one Bazarr row whose connection leaves the media managers it follows blank,
     * whose follows reader counts each time it is asked.
     */
    private function realReader(int &$asked): SubtitleDownloadReader
    {
        $repository = $this->createStub(SubtitleDownloadRepository::class);
        $repository->method('rowsToRead')->willReturn(Result::successWithArray([['id' => 7, 'hash' => 'hash', 'path' => '/media/a.en.srt', 'itemId' => 1, 'titleId' => 1, 'kind' => 'movie']]));
        $repository->method('connectionId')->willReturn(Result::successWithInt(2));
        $repository->method('recordedBy')->willReturn(Result::successWithInt(2));
        $connections = $this->createStub(ConnectionRegistry::class);
        $connections->method('getEnabledConnections')->willReturn(['bazarr-1' => new Connection('bazarr-1', 'Lab Bazarr', 'bazarr', true, '192.168.1.200', 6767, false, '', 'key', '')]);
        $history = $this->createStub(SubtitleDownloadHistory::class);
        $history->method('types')->willReturn(['bazarr']);
        $follows = new class ($asked) implements SubtitleManagerFollows {
            public function __construct(private int &$asked) {}

            public function types(): array
            {
                return ['bazarr'];
            }

            public function followed(Connection $connection, array $mediaManagers): Result
            {
                $this->asked++;

                return Result::successWithArray([]);
            }
        };

        return new SubtitleDownloadReader($repository, new SubtitleDownloadHistories(['bazarr' => $history]), new SubtitleManagerFollowsRegistry(['bazarr' => $follows]), $connections, new ResultHandler(self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class));
    }

    private static function record(SubtitleDownloadAction $action): SubtitleDownloadRecord
    {
        return new SubtitleDownloadRecord('hash', SubtitleDownloadOutcome::Found, $action === SubtitleDownloadAction::Uploaded ? 'manual' : 'opensubtitlescom', 100.0, [], [], $action, 1, '2026-11-30 10:00:00', null, 2, 'bazarr');
    }

    private function service(SubtitleManagerRequestRepository $requests, TaskHandler $tasks, WritePolicy $writePolicy, NewSubtitleSource $source = NewSubtitleSource::Bazarr, ?SubtitleDownloadRecord $record = null, ?SubtitleDownloadReader $realReader = null): NewSubtitleRequests
    {
        $listing = new NewSubtitleListing(7, 40, null, 'a.en.srt', '/media/a.en.srt', $source, NewSubtitleReason::New, '2026-11-30 10:00:00', null, 1, 'A', 2024, 'movies', null, null);
        $downloads = $this->createStub(SubtitleDownloadRepository::class);
        $downloads->method('knownOfRows')->willReturn(Result::successWithArray($record === null ? [] : [7 => $record]));
        $checks = $this->createStub(SubtitleChecks::class);
        $checks->method('listingsByIds')->willReturn(Result::successWithArray([$listing]));
        $reader = $this->createStub(SubtitleDownloadReader::class);
        $reader->method('hasReader')->willReturn(true);
        $reader->method('connectionOf')->willReturn(Result::successWithArray([
            'connection' => new Connection('bazarr-1', 'Lab Bazarr', 'bazarr', true, '192.168.1.200', 6767, false, '', 'key', ''),
            'kind' => MediaKind::Movie,
            'row' => ['id' => 7, 'hash' => 'hash', 'path' => '/media/a.en.srt', 'itemId' => 1, 'titleId' => 1, 'kind' => 'movie'],
        ]));
        $results = new ResultHandler(self::createStub(LoggerInterface::class));
        $compare = new SubtitleCompareReader(
            $this->createStub(MediaFileRepository::class),
            SidecarLocatorFactory::forRoots($this, ['/media'], ProbeGuardFactory::probesEverything()),
            CueListLoaderFactory::real(),
            $results,
        );

        return new NewSubtitleRequests($checks, $requests, $realReader ?? $reader, $downloads, $tasks, $this->createStub(TaskRegistry::class), $this->createStub(NewSubtitlesNotifier::class), $results, $compare, new ByteFormatter(), $writePolicy);
    }
}
