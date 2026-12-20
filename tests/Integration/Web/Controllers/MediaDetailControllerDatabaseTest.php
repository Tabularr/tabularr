<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Convert\EditTracks;
use App\Web\Controllers\MediaDetailController;
use App\Web\Http\Request;
use App\Web\Services\MediaTableService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Tasks\ListsSeededJobFiles;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;

/** Pins the detail and history partials with a small migrated library. */
final class MediaDetailControllerDatabaseTest extends ControllerDatabaseTest
{
    use ListsSeededJobFiles;
    public function testFileDetailRendersStoredTracksAndEscapedTitle(): void
    {
        $response = $this->service(MediaDetailController::class)->titleDetailFromMediaFileId($this->request(1));
        $this->assertHtml($response, 200, ['Example &amp; Friends', 'episode.mkv', '1920', 'Main &amp; audio']);
    }

    /** A panel asked about a file that a run replaced shows the version that took its place. */
    public function testAReplacedFileShowsTheVersionInItsPlace(): void
    {
        $columns = [];
        $read = $this->db->query('PRAGMA table_info(media_files)');
        self::assertNotFalse($read);
        while (is_array($column = $read->fetchArray(SQLITE3_ASSOC))) {
            $name = RowCast::string($column['name']);
            if (!in_array($name, ['id', 'file_path', 'filename', 'deleted_at', 'deleted_reason'], true)) {
                $columns[] = $name;
            }
        }
        $list = implode(', ', $columns);
        self::assertTrue($this->db->exec("INSERT INTO media_files ($list, file_path, filename, deleted_at, deleted_reason) SELECT $list, file_path || '.before.avi', 'episode-before.avi', '2026-12-01 10:00:00', 'processed' FROM media_files WHERE id = 1"));
        $old = $this->db->lastInsertRowID();
        self::assertTrue($this->db->exec("INSERT INTO media_file_events (media_file_id, new_media_file_id, kind, created_at) VALUES ($old, 1, 'processed', '2026-12-01 10:00:00')"));

        $this->assertHtml(
            $this->service(MediaDetailController::class)->titleDetailFromMediaFileId($this->request($old)),
            200,
            ['data-media-file-id="1"', 'episode.mkv', 'Main &amp; audio'],
            ['episode-before.avi'],
        );
    }

    public function testFileWithoutMediaInfoStillRendersFileFacts(): void
    {
        $this->assertHtml(
            $this->service(MediaDetailController::class)->titleDetailFromMediaFileId($this->request(3)),
            200,
            ['unscanned.mkv', '1.00 KB'],
        );
    }

    public function testTitleDetailRendersTheTitleWithoutAFileSelection(): void
    {
        $this->assertHtml(
            $this->service(MediaDetailController::class)->titleDetailFromTitleId($this->request(1)),
            200,
            ['Example &amp; Friends', '2026'],
        );
    }

    /** The lane renders with the panel, so its chips arrive in the same response as the header. */
    public function testBothPanelsCarryTheTitleTagChipsInline(): void
    {
        $this->seedManualTag(1, 'Anime & co');

        $file = $this->service(MediaDetailController::class)->titleDetailFromMediaFileId($this->request(1));
        $title = $this->service(MediaDetailController::class)->titleDetailFromTitleId($this->request(1));

        $this->assertHtml($file, 200, ['id="title-tags-1"', 'data-file-view="1"', 'Anime &amp; co'], ['hx-trigger="load"']);
        $this->assertHtml($title, 200, ['id="title-tags-1"', 'data-file-view="0"', 'Anime &amp; co'], ['hx-trigger="load"']);
    }

    /** A failed tag read keeps the panel and leaves the lane's root for a live update to replace. */
    public function testAFailedTagReadStillRendersThePanelWithTheLaneRoot(): void
    {
        self::assertTrue($this->db->exec('DROP TABLE media_title_tags'));

        $this->assertHtml(
            $this->service(MediaDetailController::class)->titleDetailFromMediaFileId($this->request(1)),
            200,
            ['episode.mkv', 'id="title-tags-1"', 'Title tags could not be loaded.'],
        );
    }

    public function testTitleSummaryRendersLiveFileTotals(): void
    {
        $this->assertHtml(
            $this->service(MediaDetailController::class)->titleDetailsPanel($this->request(1)),
            200,
            ['AVC 1080p', 'AAC', '2.00 KB'],
        );
    }

    /** @param 'titleDetailFromMediaFileId'|'titleDetailFromTitleId'|'titleDetailsPanel'|'titleCastPanel'|'fileHistory'|'fileHistoryTasks' $action */
    #[DataProvider('invalidActions')]
    public function testInvalidIdsRenderTheirValidationMessage(string $action, int $status, string $message): void
    {
        $this->assertHtml($this->service(MediaDetailController::class)->$action($this->request(0)), $status, [$message]);
    }

    /** @return list<array{string, int, string}> */
    public static function invalidActions(): array
    {
        return [
            ['titleDetailFromMediaFileId', 404, 'Invalid media file ID.'],
            ['titleDetailFromTitleId', 400, 'Invalid title ID.'],
            ['titleDetailsPanel', 400, 'Invalid title ID.'],
            ['titleCastPanel', 400, 'Invalid title ID.'],
            ['fileHistory', 400, 'Invalid media file ID.'],
            ['fileHistoryTasks', 400, 'Invalid history row.'],
        ];
    }

    /** @param 'titleDetailFromMediaFileId'|'titleDetailFromTitleId'|'titleDetailsPanel'|'titleCastPanel'|'fileHistory' $action */
    #[DataProvider('missingActions')]
    public function testMissingIdsRenderTheirFailureMessage(string $action, string $message): void
    {
        $this->assertHtml($this->service(MediaDetailController::class)->$action($this->request(999)), 404, [$message]);
    }

    /** @return list<array{string, string}> */
    public static function missingActions(): array
    {
        return [
            ['titleDetailFromMediaFileId', 'not found'], ['titleDetailFromTitleId', 'No media title with id=999.'],
            ['titleDetailsPanel', 'This title is no longer in the library.'],
            ['titleCastPanel', 'This title is no longer in the library.'], ['fileHistory', 'not found'],
        ];
    }

    public function testCastPanelRendersActorAndRole(): void
    {
        $this->insert('people', ['id' => 1, 'name' => 'Actor & Friend', 'created_at' => '2026-09-01', 'updated_at' => '2026-09-01']);
        $this->insert('media_title_people', ['media_title_id' => 1, 'person_id' => 1, 'role_kind' => 'actor', 'character_name' => 'The <hero>', 'sort_order' => 1, 'created_at' => '2026-09-01', 'updated_at' => '2026-09-01']);
        $this->assertHtml(
            $this->service(MediaDetailController::class)->titleCastPanel($this->request(1)),
            200,
            ['Actor &amp; Friend', 'The &lt;hero&gt;'],
        );
    }

    public function testFileHistoryRendersTheDeletedVersion(): void
    {
        $this->assertHtml(
            $this->service(MediaDetailController::class)->fileHistory($this->request(2)),
            200,
            ['old.mkv', 'Removed'],
        );
    }

    public function testHistoryTasksRendersAnEmptyExpandedRow(): void
    {
        $this->assertHtml(
            $this->service(MediaDetailController::class)->fileHistoryTasks($this->request(1, ['media_file_id' => '1'])),
            200,
            ['No tasks recorded for this version.', 'data-media-file-id="1"'],
        );
    }

    public function testHistoryTasksRendersOnlyTheRequestedVersion(): void
    {
        $this->insert('jobs', ['id' => 1, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'completed']);
        $this->insert('jobs', ['id' => 2, 'task_key' => TaskKeys::of(EditTracks::class), 'status' => 'completed']);
        $this->insert('runtime.job_files', ['job_id' => 1, 'media_file_id' => 1, 'new_media_file_id' => 2, 'status' => 'completed', 'effect' => 'changed']);
        $this->insert('runtime.job_files', ['job_id' => 2, 'media_file_id' => 2, 'status' => 'failed']);
        $this->listSeededJobFiles($this->db);
        $this->assertHtml(
            $this->service(MediaDetailController::class)->fileHistoryTasks($this->request(1, ['media_file_id' => '1'])),
            200,
            ['Convert to MKV', 'Changed'],
            ['Edit Tracks'],
        );
    }

    public function testSoftDeletedFileDetailStillRendersItsStoredFacts(): void
    {
        $this->assertHtml(
            $this->service(MediaDetailController::class)->titleDetailFromMediaFileId($this->request(2)),
            200,
            ['old.mkv', 'Example &amp; Friends'],
        );
    }

    public function testFailedMediaInfoReadStillRendersTheFileFacts(): void
    {
        $repository = self::createStub(\App\MediaInfo\Database\MediaInfoRepository::class);
        $repository->method('findRecordByMediaFileId')->willReturn(Result::databaseFailure('MediaInfo unavailable'));
        $this->replaceService(\App\MediaInfo\Database\MediaInfoRepository::class, $repository);
        $this->assertHtml(
            $this->service(MediaDetailController::class)->titleDetailFromMediaFileId($this->request(1)),
            200,
            ['episode.mkv', '1.00 KB'],
        );
    }

    public function testTitleByFilePathUsesTheContainingTitleDirectory(): void
    {
        $response = $this->service(MediaDetailController::class)->titleByPath(new Request('GET', '/', ['path' => $this->libraryPath . '/Example/episode.mkv']));
        self::assertSame([200, true, true, 1], [$response->getStatusCode(), $this->responseValue($response, 'ok'), $this->responseValue($response, 'path_exists'), $this->responseValue($response, 'data.0.id')]);
    }

    public function testFolderHistoryRendersGrowthChart(): void
    {
        $this->assertHtml(
            $this->service(MediaDetailController::class)->folderHistory(new Request('GET', '/', ['path' => rawurlencode($this->libraryPath . '/Example/episode.mkv'), 'granularity' => ' DAY '])),
            200,
            ['data-granularity="day"', '<svg'],
        );
    }

    public function testFolderHistoryJsonNormalizesTheRequestedGranularity(): void
    {
        $response = $this->service(MediaDetailController::class)->folderHistoryJson(new Request('GET', '/', ['path' => $this->libraryPath . '/Example/episode.mkv', 'granularity' => ' DAY ']));
        self::assertSame([200, true, 'day'], [$response->getStatusCode(), $this->responseValue($response, 'ok'), $this->responseValue($response, 'data.granularity')]);
    }

    /** @param 'folderHistory'|'folderHistoryJson' $action */
    #[DataProvider('folderFailures')]
    public function testFolderScopeErrors(string $action, string $path, int $status, string $message): void
    {
        $response = $this->service(MediaDetailController::class)->$action(new Request('GET', '/', ['path' => $path]));
        if ($action === 'folderHistoryJson') {
            $this->assertJsonResponse($response, $status, ['ok' => false, 'error' => $message]);
            return;
        }
        $this->assertHtml($response, $status, [$message]);
    }

    /** @return list<array{string, string, int, string}> */
    public static function folderFailures(): array
    {
        return [
            ['folderHistory', '', 400, 'Folder path is required.'],
            ['folderHistoryJson', '', 400, 'Folder path is required.'],
            ['folderHistory', '/outside', 403, 'Path is outside any configured library.'],
            ['folderHistoryJson', '/outside', 403, 'Path is outside any configured library.'],
        ];
    }

    /** @param 'titleDetailFromMediaFileId'|'titleDetailFromTitleId'|'titleByPath'|'fileHistory'|'fileHistoryJson'|'fileHistoryTasks'|'folderHistory'|'folderHistoryJson' $action */
    #[DataProvider('serviceFailures')]
    public function testServiceFailuresReachTheResponse(string $action, string $method, int $status, bool $json): void
    {
        $service = self::createStub(MediaTableService::class);
        $service->method($method)->willReturn(Result::runtimeFailure('Read <failed> & retry'));
        $this->replaceService(MediaTableService::class, $service);
        $request = new Request(
            'GET',
            '/',
            ['path' => $this->libraryPath, 'media_file_id' => '1'],
            headers: $json ? ['Accept' => 'application/json'] : [],
            routeParams: ['id' => '1'],
        );
        $response = $this->service(MediaDetailController::class)->$action($request);
        if ($json) {
            $this->assertJsonResponse($response, $status, ['ok' => false, 'error' => 'Read <failed> & retry']);
            return;
        }
        $this->assertHtml($response, $status, ['Read &lt;failed&gt; &amp; retry']);
    }

    /** @return list<array{string, string, int, bool}> */
    public static function serviceFailures(): array
    {
        return [
            ['titleDetailFromMediaFileId', 'fetchDetail', 500, false],
            ['titleDetailFromMediaFileId', 'fetchDetail', 500, true],
            ['titleDetailFromTitleId', 'fetchTitleDetail', 500, false],
            ['titleByPath', 'fetchTitleByPath', 500, true],
            ['fileHistory', 'fetchFileHistory', 500, false],
            ['fileHistoryJson', 'fetchFileHistory', 500, true],
            ['fileHistoryTasks', 'fetchFileHistory', 500, false],
            ['folderHistory', 'fetchFolderGrowth', 500, false],
            ['folderHistoryJson', 'fetchFolderGrowth', 500, true],
        ];
    }

    /** @return list<array{string, string, bool}> */
    public static function missingDetailAndFolderItems(): array
    {
        return [
            ['titleDetailFromMediaFileId', 'fetchDetail', false],
            ['titleDetailFromMediaFileId', 'fetchDetail', true],
            ['titleDetailFromTitleId', 'fetchTitleDetail', false],
            ['folderHistory', 'fetchFolderGrowth', false],
            ['folderHistoryJson', 'fetchFolderGrowth', true],
        ];
    }

    /**
     * Missing detail and folder items keep their 404 response and failure message.
     * @param 'titleDetailFromMediaFileId'|'titleDetailFromTitleId'|'folderHistory'|'folderHistoryJson' $action
     */
    #[DataProvider('missingDetailAndFolderItems')]
    public function testMissingDetailAndFolderItemsReturn404(string $action, string $method, bool $json): void
    {
        $service = self::createStub(MediaTableService::class);
        $service->method($method)->willReturn(Result::fileNotFoundFailure('Requested item <missing>.'));
        $this->replaceService(MediaTableService::class, $service);
        $request = new Request('GET', '/', ['path' => $this->libraryPath], headers: $json ? ['Accept' => 'application/json'] : [], routeParams: ['id' => '1']);
        $response = $this->service(MediaDetailController::class)->$action($request);
        if ($json) {
            $this->assertJsonResponse($response, 404, ['ok' => false, 'error' => 'Requested item <missing>.']);
            return;
        }
        $this->assertHtml($response, 404, ['Requested item &lt;missing&gt;.']);
    }

    public function testTitleSummaryReadFailureRendersAPublicMessage(): void
    {
        $this->db->exec('DROP TABLE media_title_details');
        $this->assertHtml(
            $this->service(MediaDetailController::class)->titleDetailsPanel($this->request(1)),
            500,
            ['Title details could not be loaded.'],
        );
    }

    public function testPathExistenceReadFailureReturnsJson(): void
    {
        $service = self::createStub(MediaTableService::class);
        $service->method('fetchTitleByPath')->willReturn(Result::successWithArray([]));
        $service->method('pathExistsInDatabase')->willReturn(Result::databaseFailure('Existence read failed'));
        $this->replaceService(MediaTableService::class, $service);
        $this->assertJsonResponse(
            $this->service(MediaDetailController::class)->titleByPath(new Request('GET', '/', ['path' => $this->libraryPath])),
            500,
            ['ok' => false, 'error' => ReaderMessage::DATABASE_ERROR],
        );
    }

    /** @param array<string, mixed> $query */
    private function request(int $id, array $query = []): Request
    {
        return new Request('GET', '/', $query, routeParams: ['id' => (string) $id]);
    }

    private function seedManualTag(int $titleId, string $label): void
    {
        $now = '2026-10-08 00:00:00';
        $this->insert('tags', ['id' => 1, 'tag_key' => 'anime', 'label' => $label, 'label_normalized' => strtolower($label), 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('media_title_tags', ['media_title_id' => $titleId, 'tag_id' => 1, 'source_kind' => 'person', 'source_key' => '', 'changed_at' => $now]);
    }
}
