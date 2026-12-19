<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\SettingsRegistry;
use App\Config\SettingsStoreReader;
use App\Core\Files\VolumeIdentity;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashSurvey;
use App\Library\Files\DeleteReason;
use App\Library\Files\TrashLedgerSource;
use App\Library\Files\TrashLedgerState;
use App\Library\Files\TrashRemovalReason;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\FindUnrecordedTrashSystemTask;
use App\Tasks\System\TrashEmptySystemTask;
use App\Tasks\User\Convert\ConvertToMp4;
use App\Web\Config\TrashLedgerSort;
use App\Web\Controllers\SettingsTrashController;
use App\Web\Http\Request;
use App\Web\Models\TrashLedgerEntry;
use App\Web\Repositories\TrashLedgerRepository;
use App\Web\Security\CsrfService;
use App\Web\Services\TrashEmptyService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\HeldPathAnswerPoller;
use Tests\Support\Files\InProcessTrashSurvey;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TrashLocationsFactory;

/**
 * The request-parsing half of Settings to Trash: everything that turns a query string into
 * the arguments the repository is asked for.
 *
 * The view tests cover what the page renders and the repository tests cover what the SQL
 * returns; between them sits this layer, where a `per_page` out of a URL becomes a LIMIT
 * and an unrecognized chip value becomes a filter. Those are the decisions that are silent
 * when wrong. A cap that does not cap answers the request, just slowly, and a chip that
 * falls through to the wrong default hides rows without ever saying so.
 */
#[AllowMockObjectsWithoutExpectations]
final class SettingsTrashControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private TrashLedgerRepository&MockObject $repository;
    private Config&Stub $config;
    private ?TrashSurvey $survey = null;

    private ?\App\Library\Files\MediaFileEventRepository $events = null;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(TrashLedgerRepository::class);
        $this->repository->method('taskKeys')->willReturn(Result::successWithArray([TaskKeys::of(ConvertToMp4::class)]));
        $this->config = self::createStub(Config::class);
        $this->config->method('getTrashDir')->willReturn('D:/Trash');
        $this->config->method('settingInt')->willReturn(0);
        $this->config->method('settingBool')->willReturn(false);
        $_SESSION['_csrf_token'] = 'trash-controller-token';
    }

    protected function tearDown(): void
    {
        unset($_SESSION['_csrf_token']);
    }

    /**
     * Count reads the service, and Delete queues Empty Trash with the same selection and
     * answers its job id. The request deletes nothing itself.
     */
    public function testSelectedKeysReachCountAndDelete(): void
    {
        $service = $this->createMock(TrashEmptyService::class);
        $service->expects(self::once())->method('count')->with('Show', TrashLedgerSource::All, '', ['file:4', 'copy:7'])
            ->willReturn(Result::successWithArray(['count' => 2, 'bytes' => 1024]));
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->with([
            'task_key' => TaskKeys::of(TrashEmptySystemTask::class),
            'options' => ['trash_search' => 'Show', 'trash_source' => '', 'trash_task' => '', 'trash_selection' => '["file:4","copy:7"]'],
            'trigger_source' => 'manual',
        ])->willReturn(Result::successWithArray(['job_id' => 93]));
        $controller = $this->controller(emptyService: $service, taskHandler: $handler);
        $params = ['q' => 'Show', 'selected_ids' => '["file:4","copy:7","file:4"]'];
        $count = $controller->emptyCount(new Request('GET', '/settings/trash/empty-count', $params));
        self::assertSame(['count' => 2, 'bytes' => 1024], json_decode($count->getBody(), true));
        $empty = $controller->empty(new Request('POST', '/settings/trash/empty', body: $params));
        self::assertSame([200, ['job_id' => 93]], [$empty->getStatusCode(), json_decode($empty->getBody(), true)]);
    }

    /**
     * Find Unrecorded Files queues Find Unrecorded Trash Files with the page's Found Files choice
     * and answers its job id. A choice the task does not know queues nothing.
     */
    public function testFindUnrecordedQueuesTheTaskWithTheChoice(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->with([
            'task_key' => TaskKeys::of(FindUnrecordedTrashSystemTask::class),
            'options' => ['found_files' => 'record'],
            'trigger_source' => 'manual',
        ])->willReturn(Result::successWithArray(['job_id' => 57]));
        $controller = $this->controller(taskHandler: $handler);

        $found = $controller->findUnrecorded(new Request('POST', '/settings/trash/find-unrecorded', body: ['found_files' => 'record']));
        $refused = $controller->findUnrecorded(new Request('POST', '/settings/trash/find-unrecorded', body: ['found_files' => 'shred']));

        self::assertSame([200, ['job_id' => 57]], [$found->getStatusCode(), json_decode($found->getBody(), true)]);
        self::assertSame([409, ['error' => NameMark::fromStars('*Found Files* is *List Only*, *Record in Trash*, or *Delete*.')]], [$refused->getStatusCode(), json_decode($refused->getBody(), true)]);
    }

    /** The offline question takes the same selection and answers the service's counts. */
    public function testEmptyOfflinePassesTheSelectionAndAnswersTheFolders(): void
    {
        $service = $this->createMock(TrashEmptyService::class);
        $service->expects(self::once())->method('offline')->with('', TrashLedgerSource::User, '', ['file:4'])
            ->willReturn(Result::successWithArray(['offline' => 1, 'offline_folders' => ['T:/Lib/.trash']]));

        $response = $this->controller(emptyService: $service)->emptyOffline(
            new Request('GET', '/settings/trash/empty-offline', ['source' => 'user', 'selected_ids' => '["file:4"]']),
        );

        self::assertSame(['offline' => 1, 'offline_folders' => ['T:/Lib/.trash']], json_decode($response->getBody(), true));
    }

    public function testForgetPassesTheSelectionAndAnswersTheCounts(): void
    {
        $service = $this->createMock(TrashEmptyService::class);
        $service->expects(self::once())->method('forget')->with('', TrashLedgerSource::All, '', ['file:4', 'copy:7'])
            ->willReturn(Result::successWithArray(['forgotten' => 1, 'reachable' => 1]));
        $response = $this->controller(emptyService: $service)
            ->forget(new Request('POST', '/settings/trash/forget', body: ['selected_ids' => '["file:4","copy:7"]']));

        self::assertSame(['forgotten' => 1, 'reachable' => 1], json_decode($response->getBody(), true));
        self::assertSame(400, $this->controller(emptyService: $service)
            ->forget(new Request('POST', '/settings/trash/forget', body: ['selected_ids' => '["4"]']))->getStatusCode());
    }

    /**
     * The page marks a row offline when its trash folder is missing and not gone, here an
     * unnamed `.trash` under an empty folder, as an unmounted share leaves. A missing copy whose
     * folder answers on its recorded volume is not marked, and one with no recorded volume is
     * marked and listed as unrecorded, because another disk may answer at its path.
     */
    public function testTheTableMarksRowsWhoseTrashFolderIsNotReachable(): void
    {
        $base = $this->createTemporaryDirectory('trash-ctl');
        $mountPoint = $base . '/mnt';
        mkdir($mountPoint);
        $answering = $base . '/lib';
        mkdir($answering . '/.trash', 0777, true);
        $volume = (new VolumeIdentity())->of($answering . '/.trash');
        if ($volume === null) {
            self::markTestSkipped('This filesystem names no volume.');
        }
        $this->repository->method('totalCount')->willReturn(Result::successWithInt(2));
        $this->repository->method('page')->willReturn(Result::successWithArray(['rows' => [
            new TrashLedgerEntry(1, $mountPoint . '/Films/.trash/a.mkv.trashed', null, null, 'a.mkv', '/library/a.mkv', 1, '2026-08-01 10:00:00', 'trashed', rowId: 1),
            new TrashLedgerEntry(2, $answering . '/.trash/b.mkv.trashed', null, null, 'b.mkv', '/library/b.mkv', 1, '2026-08-01 10:00:00', 'trashed', rowId: 2, trashVolume: $volume),
            new TrashLedgerEntry(3, $answering . '/.trash/c.mkv.trashed', null, null, 'c.mkv', '/library/c.mkv', 1, '2026-08-01 10:00:00', 'trashed', rowId: 3),
        ], 'total' => 3]));
        $renderer = $this->createMock(ViewRenderer::class);
        $renderer->expects(self::once())->method('render')->willReturnCallback(static function (string $view, array $data): string {
            self::assertSame(['file:1' => true, 'file:3' => true], $data['offlineRows']);
            self::assertSame([], $data['presentRows']);
            self::assertSame(['file:3' => true], $data['unrecordedRows']);

            return '';
        });

        $this->controller($renderer)->table(new Request('GET', '/settings/trash/table'));
    }

    /**
     * A trash folder that answers from another volume than the recorded one marks only the rows
     * whose copy it does not hold. A copy found at its path is present, and Delete deletes it.
     */
    public function testTheTableReadsEachCopyUnderAFolderOnAnotherVolume(): void
    {
        $base = $this->createTemporaryDirectory('trash-ctl-elsewhere');
        mkdir($base . '/lib/.trash', 0777, true);
        file_put_contents($base . '/lib/.trash/a.mkv.trashed', 'x');
        $this->repository->method('page')->willReturn(Result::successWithArray(['rows' => [
            new TrashLedgerEntry(1, $base . '/lib/.trash/a.mkv.trashed', null, null, 'a.mkv', '/library/a.mkv', 1, '2026-08-01 10:00:00', 'trashed', rowId: 1, trashVolume: 'cifs://nas/away'),
            new TrashLedgerEntry(2, $base . '/lib/.trash/b.mkv.trashed', null, null, 'b.mkv', '/library/b.mkv', 1, '2026-08-01 10:00:00', 'trashed', rowId: 2, trashVolume: 'cifs://nas/away'),
        ], 'total' => 2]));
        $renderer = $this->createMock(ViewRenderer::class);
        $renderer->expects(self::once())->method('render')->willReturnCallback(static function (string $view, array $data): string {
            self::assertSame([['file:2' => true], ['file:1' => true], []], [$data['offlineRows'], $data['presentRows'], $data['unrecordedRows']]);

            return '';
        });

        $this->controller($renderer)->table(new Request('GET', '/settings/trash/table'));
    }

    /**
     * Each trash folder on the page is asked once, through the survey, and a copy that answered
     * as a file is present. A folder that gives no answer marks its rows offline.
     */
    public function testTheTableAsksTheSurveyOncePerFolderAndReadsPresenceFromIt(): void
    {
        $base = $this->createTemporaryDirectory('trash-ctl-survey');
        mkdir($base . '/lib/.trash', 0777, true);
        mkdir($base . '/silent/.trash', 0777, true);
        file_put_contents($base . '/lib/.trash/a.mkv.trashed', 'x');
        $this->repository->method('page')->willReturn(Result::successWithArray(['rows' => [
            new TrashLedgerEntry(1, $base . '/lib/.trash/a.mkv.trashed', null, null, 'a.mkv', '/library/a.mkv', 1, '2026-08-01 10:00:00', 'trashed', rowId: 1),
            new TrashLedgerEntry(2, $base . '/lib/.trash/b.mkv.trashed', null, null, 'b.mkv', '/library/b.mkv', 1, '2026-08-01 10:00:00', 'trashed', rowId: 2),
            new TrashLedgerEntry(3, $base . '/silent/.trash/c.mkv.trashed', null, null, 'c.mkv', '/library/c.mkv', 1, '2026-08-01 10:00:00', 'trashed', rowId: 3),
        ], 'total' => 3]));
        $poller = new HeldPathAnswerPoller();
        $poller->hold(PathNormalizer::normalize($base . '/silent/.trash'));
        $locations = TrashLocationsFactory::forConfig($this->config, poller: $poller);
        $this->survey = $survey = new InProcessTrashSurvey($locations, self::createStub(LoggerInterface::class));
        $renderer = $this->createMock(ViewRenderer::class);
        $renderer->expects(self::once())->method('render')->willReturnCallback(static function (string $view, array $data): string {
            self::assertSame([['file:2' => true, 'file:3' => true], ['file:1' => true], ['file:2' => true]], [$data['offlineRows'], $data['presentRows'], $data['unrecordedRows']]);

            return '';
        });

        $this->controller($renderer)->table(new Request('GET', '/settings/trash/table'));

        self::assertSame([PathNormalizer::normalize($base . '/lib/.trash') => 1, PathNormalizer::normalize($base . '/silent/.trash') => 1], $survey->asked);
    }

    public function testInvalidSelectionsAreRefusedBeforeCountingOrDeleting(): void
    {
        $service = $this->createMock(TrashEmptyService::class);
        $service->expects(self::never())->method('count');
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');
        $controller = $this->controller(emptyService: $service, taskHandler: $handler);
        foreach (['["4"]', '[4.0]', '[true]', '[0]', '[-1]', '{}', 'null', 'broken', '[' . implode(',', array_fill(0, 251, '1')) . ']', ['4']] as $ids) {
            self::assertSame(400, $controller->emptyCount(new Request('GET', '/settings/trash/empty-count', ['selected_ids' => $ids]))->getStatusCode());
            self::assertSame(400, $controller->empty(new Request('POST', '/settings/trash/empty', body: ['selected_ids' => $ids]))->getStatusCode());
        }
    }

    public function testTaskOptionsRetainTheSelectedTaskAndExcludeUnrepresentedTasks(): void
    {
        $this->expectPage(taskKey: 'absent-task');
        $renderer = $this->createMock(ViewRenderer::class);
        $renderer->expects(self::once())->method('render')->willReturnCallback(static function (string $view, array $data): string {
            self::assertSame([
                ['value' => '', 'label' => 'All Tasks'],
                ['value' => TaskKeys::of(ConvertToMp4::class), 'label' => 'Convert to MP4'],
                ['value' => 'absent-task', 'label' => 'Removed task'],
            ], $data['taskOptions']);
            return '';
        });
        $this->controller($renderer)->table(new Request('GET', '/settings/trash/table', ['task' => 'absent-task']));
    }

    public function testManualReasonSortReceivesTaskLabelsAndShowsTheRequestedDirection(): void
    {
        $this->repository->expects(self::once())->method('page')->willReturnCallback(
            function (string $search, TrashLedgerState $state, TrashLedgerSource $source, int $limit, int $offset, string $task, TrashLedgerSort $sort, string $direction, array $verbs): Result {
                self::assertSame(TrashLedgerSort::Why, $sort);
                self::assertSame('asc', $direction);
                self::assertSame('converted', $verbs[TaskKeys::of(ConvertToMp4::class)]);

                return $this->pageResult([], 0);
            },
        );
        $renderer = $this->createMock(ViewRenderer::class);
        $renderer->expects(self::once())->method('render')->willReturnCallback(
            static function (string $view, array $data): string {
                self::assertTrue($data['sortManual']);
                self::assertSame('why', $data['sort']);
                self::assertSame('asc', $data['direction']);

                return '';
            },
        );

        $this->controller($renderer)->table(new Request('GET', '/settings/trash/table', ['sort' => 'why', 'direction' => 'asc']));
    }

    public function testDefaultOrderDoesNotMarkTheTableAsManuallySorted(): void
    {
        $this->expectPage();
        $renderer = $this->createMock(ViewRenderer::class);
        $renderer->expects(self::once())->method('render')->willReturnCallback(
            static function (string $view, array $data): string {
                self::assertFalse($data['sortManual']);
                self::assertSame('trashed', $data['sort']);

                return '';
            },
        );

        $this->controller($renderer)->table(new Request('GET', '/settings/trash/table'));
    }

    /**
     * The default the page opens on. A reader arriving from the sidebar has typed no
     * filters, so every chip must be *All*. The search case is the whole point of the
     * page, and a default that hid half the ledger would answer "no such file" to the one
     * question it exists for.
     */
    public function testAnUnfilteredRequestAsksForEverything(): void
    {
        $this->expectPage(
            search: '',
            state: TrashLedgerState::All,
            source: TrashLedgerSource::All,
            limit: SettingsRegistry::TRASH_DEFAULT_PER_PAGE,
            offset: 0,
        );

        $this->controller()->table(new Request('GET', '/settings/trash/table'));
    }

    /** Page 3 of 50 starts at row 100, not at row 3 or row 150. */
    public function testPagingBecomesAnOffsetOfWholePages(): void
    {
        $this->expectPage(limit: 50, offset: 100);

        $this->controller()->table(new Request('GET', '/settings/trash/table', ['page' => '3', 'per_page' => '50']));
    }

    /**
     * `per_page` arrives from a URL, so it arrives from anyone. The cap is what stands
     * between a hand-edited query string and a page that stats a hundred thousand files
     * against a network mount before it renders.
     */
    public function testAnOversizedPageSizeIsClampedToTheRegistryMaximum(): void
    {
        $this->expectPage(limit: SettingsRegistry::TRASH_MAX_PER_PAGE, offset: 0);

        $this->controller()->table(new Request('GET', '/settings/trash/table', ['per_page' => '100000']));
    }

    /**
     * Zero and negative are the other end of the same input. A LIMIT of 0 renders an empty
     * table that looks exactly like an empty trash, and a negative one is SQL's "no limit".
     */
    public function testAnImpossiblePageSizeFallsBackToTheDefault(): void
    {
        $this->expectPage(limit: SettingsRegistry::TRASH_DEFAULT_PER_PAGE);
        $this->controller()->table(new Request('GET', '/settings/trash/table', ['per_page' => '0']));

        $this->repository = $this->createMock(TrashLedgerRepository::class);
        $this->repository->method('taskKeys')->willReturn(Result::successWithArray([TaskKeys::of(ConvertToMp4::class)]));
        $this->expectPage(limit: SettingsRegistry::TRASH_DEFAULT_PER_PAGE);
        $this->controller()->table(new Request('GET', '/settings/trash/table', ['per_page' => '-5']));
    }

    /** Likewise a page number below one, which would make the offset negative. */
    public function testAPageNumberBelowOneIsTreatedAsTheFirstPage(): void
    {
        $this->expectPage(offset: 0);

        $this->controller()->table(new Request('GET', '/settings/trash/table', ['page' => '-2']));
    }

    public function testADeletedLastPageReturnsTheLastPageWithRows(): void
    {
        $offsets = [];
        $this->repository->expects(self::exactly(2))
            ->method('page')
            ->willReturnCallback(function (
                string $search,
                TrashLedgerState $state,
                TrashLedgerSource $source,
                int $limit,
                int $offset,
            ) use (&$offsets): Result {
                $offsets[] = $offset;
                return $this->pageResult($offset === 20 ? [$this->entry()] : [], 21);
            });

        $rendered = [];
        $renderer = $this->createMock(ViewRenderer::class);
        $renderer->method('render')->willReturnCallback(
            static function (string $template, array $data) use (&$rendered): string {
                $rendered = $data;
                return '<div>Trash table</div>';
            },
        );

        $this->controller($renderer)->table(new Request(
            'GET',
            '/settings/trash/table',
            ['page' => '5', 'per_page' => '10'],
        ));

        self::assertSame([40, 20], $offsets);
        self::assertSame(3, $rendered['page']);
        self::assertIsArray($rendered['rows']);
        self::assertCount(1, $rendered['rows']);
    }

    public function testTaskAttributeVerbReachesTheTrashTable(): void
    {
        $this->repository->method('page')->willReturn($this->pageResult([
            $this->entry(TaskKeys::of(ConvertToMp4::class)),
        ], 1));
        $rendered = [];
        $renderer = $this->createMock(ViewRenderer::class);
        $renderer->method('render')->willReturnCallback(
            static function (string $template, array $data) use (&$rendered): string {
                $rendered = $data;
                return '';
            },
        );

        $this->controller($renderer)->table(new Request('GET', '/settings/trash/table'));

        $changeVerbs = $rendered['changeVerbs'] ?? null;
        $taskOptions = $rendered['taskOptions'] ?? null;
        self::assertIsArray($changeVerbs);
        self::assertIsArray($taskOptions);
        self::assertSame('converted', $changeVerbs[1]);
        self::assertContains(['value' => TaskKeys::of(ConvertToMp4::class), 'label' => 'Convert to MP4'], $taskOptions);
    }

    /**
     * The page asks once which of its trashed files a split took apart, and hands the answer to the
     * trash table. Split Multi-Episode Files trashes its original as `trashed`, as any task that
     * moves a file to the trash does, and `consumed` is the reason of the subtitle files it took,
     * which never reach the trash ledger, so the question is asked of both.
     */
    public function testTheSplitOriginalsOnThePageReachTheTrashTable(): void
    {
        $original = new TrashLedgerEntry(
            mediaFileId: 7,
            trashedPath: '/trash/combined.mkv',
            removedAt: null,
            removedReason: null,
            filename: 'combined.mkv',
            filePath: '/library/Show/combined.mkv',
            fileSize: 10,
            deletedAt: '2026-08-01 10:00:00',
            deletedReason: DeleteReason::TRASHED,
        );
        $processed = new TrashLedgerEntry(
            mediaFileId: 9,
            trashedPath: '/trash/old.mkv',
            removedAt: null,
            removedReason: null,
            filename: 'old.mkv',
            filePath: '/library/Show/old.mkv',
            fileSize: 10,
            deletedAt: '2026-08-01 10:00:00',
            deletedReason: DeleteReason::PROCESSED,
        );
        $this->repository->method('page')->willReturn($this->pageResult([$original, $this->entry(''), $processed], 3));
        $this->events = $this->createMock(\App\Library\Files\MediaFileEventRepository::class);
        $this->events->expects(self::once())->method('splitOriginals')->with([7, 1])->willReturn(Result::successWithArray([7 => true]));
        $rendered = [];
        $renderer = $this->createMock(ViewRenderer::class);
        $renderer->method('render')->willReturnCallback(static function (string $template, array $data) use (&$rendered): string {
            $rendered = $data;
            return '';
        });

        $this->controller($renderer)->table(new Request('GET', '/settings/trash/table'));

        self::assertSame([7 => true], $rendered['splitRows'] ?? null);
    }

    public function testTaskFilterReachesTheLedgerQuery(): void
    {
        $this->expectPage(taskKey: TaskKeys::of(ConvertToMp4::class));
        $this->controller()->table(new Request('GET', '/settings/trash/table', ['task' => TaskKeys::of(ConvertToMp4::class)]));
    }

    public function testTaskFilterLimitsEmptyCount(): void
    {
        $service = $this->createMock(TrashEmptyService::class);
        $service->expects(self::once())->method('count')
            ->with('', TrashLedgerSource::All, TaskKeys::of(ConvertToMp4::class))
            ->willReturn(Result::successWithArray(['count' => 2, 'bytes' => 2048]));

        $this->controller(emptyService: $service)->emptyCount(new Request(
            'GET',
            '/settings/trash/empty-count',
            ['task' => TaskKeys::of(ConvertToMp4::class)],
        ));
    }

    /** The chips are enums, so a value from outside their vocabulary is simply not a filter. */
    public function testAnUnknownChipValueFallsBackToAll(): void
    {
        $this->expectPage(state: TrashLedgerState::All, source: TrashLedgerSource::All);

        $this->controller()->table(new Request('GET', '/settings/trash/table', [
            'state'  => 'sort-of-deleted',
            'source' => 'whoever',
        ]));
    }

    public function testTheChipsReachTheRepositoryAsTheirEnumCases(): void
    {
        $this->expectPage(
            search: 'kratts',
            state: TrashLedgerState::Removed,
            source: TrashLedgerSource::Task,
        );

        $this->controller()->table(new Request('GET', '/settings/trash/table', [
            'q'      => 'kratts',
            'state'  => TrashLedgerState::Removed->value,
            'source' => TrashLedgerSource::Task->value,
        ]));
    }

    /**
     * The unfiltered total is what tells "the trash is empty" from "nothing matches these
     * filters". And it is a second COUNT over the whole ledger, so it is asked for only
     * when there is nothing on screen and a filter could be the reason.
     */
    public function testTheUnfilteredTotalIsAskedForOnlyWhenAFilteredPageCameBackEmpty(): void
    {
        $this->repository->method('page')->willReturn($this->pageResult([], 0));
        $this->repository->expects(self::once())->method('totalCount')->willReturn(Result::successWithInt(617));

        $this->controller()->table(new Request('GET', '/settings/trash/table', ['q' => 'nothing matches this']));
    }

    public function testAnEmptyLedgerWithNoFiltersDoesNotCountTwice(): void
    {
        $this->repository->method('page')->willReturn($this->pageResult([], 0));
        $this->repository->expects(self::never())->method('totalCount');

        $this->controller()->table(new Request('GET', '/settings/trash/table'));
    }

    public function testAFilteredPageWithRowsOnItDoesNotCountTwice(): void
    {
        $this->repository->method('page')->willReturn($this->pageResult([$this->entry()], 12));
        $this->repository->expects(self::never())->method('totalCount');

        $this->controller()->table(new Request('GET', '/settings/trash/table', ['state' => TrashLedgerState::InTrash->value]));
    }

    /**
     * A ledger read that fails must still render the page. This is a settings page, not the
     * Media Table: the three knobs above the table are what a user came here to change
     * when the database is unhappy, and a fatal here would take them away too.
     */
    public function testAFailedLedgerReadStillRendersThePage(): void
    {
        $this->repository->method('page')->willReturn(Result::databaseFailure('table is locked'));

        $response = $this->controller()->table(new Request('GET', '/settings/trash/table'));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testUnfilteredEmptyCountsEveryRow(): void
    {
        $service = $this->createMock(TrashEmptyService::class);
        $service->expects(self::once())->method('count')
            ->with('', TrashLedgerSource::All, '')
            ->willReturn(Result::successWithArray(['count' => 3, 'bytes' => 3072]));

        $response = $this->controller(emptyService: $service)->emptyCount(
            new Request('GET', '/settings/trash/empty-count'),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['count' => 3, 'bytes' => 3072], json_decode($response->getBody(), true));
    }

    public function testFilteredEmptyPassesItsFilters(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->with(self::callback(static fn(array $launch): bool => $launch['options'] === [
            'trash_search' => 'Show', 'trash_source' => 'user', 'trash_task' => '', 'trash_selection' => '',
        ]))->willReturn(Result::successWithArray(['job_id' => 94]));

        $response = $this->controller(taskHandler: $handler)->empty(new Request(
            'POST',
            '/settings/trash/empty',
            body: ['q' => 'Show', 'source' => 'user'],
        ));

        self::assertSame(['job_id' => 94], json_decode($response->getBody(), true));
    }

    /** A launch the task engine refuses answers 409 with its sentence, and nothing is deleted. */
    public function testARefusedLaunchAnswersItsReason(): void
    {
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturn(Result::runtimeFailure('Queue unavailable.'));

        $response = $this->controller(taskHandler: $handler)->empty(new Request('POST', '/settings/trash/empty'));

        self::assertSame([409, ['error' => 'Queue unavailable.']], [$response->getStatusCode(), json_decode($response->getBody(), true)]);
    }

    /**
     * The trash directory reaches the view RAW. `$showHostPath` in the view is the single
     * authority for how a path is shown; a controller that pre-formatted one would take
     * that decision away from the place that owns it.
     */
    public function testTheConfiguredTrashDirectoryReachesTheViewUnformatted(): void
    {
        $this->repository->method('page')->willReturn($this->pageResult([], 0));

        $renderer = $this->createMock(ViewRenderer::class);
        $captured = [];
        $renderer->method('render')->willReturnCallback(
            static function (string $template, array $data) use (&$captured): string {
                if ($template === 'pages/settings/trash.php') {
                    $captured = $data;
                }
                return '<html></html>';
            },
        );

        $this->controller($renderer)->index(new Request('GET', '/settings/trash'));

        self::assertArrayHasKey('trashDir', $captured);
        self::assertSame('D:/Trash', $captured['trashDir']);
        self::assertArrayNotHasKey('trashDirResolved', $captured, 'Formatting belongs to the view.');
    }

    /** One removed row, enough for a page that is not empty. */
    /** The events of a page with no split on it. */
    private function noSplits(): \App\Library\Files\MediaFileEventRepository
    {
        $events = self::createStub(\App\Library\Files\MediaFileEventRepository::class);
        $events->method('splitOriginals')->willReturn(Result::successWithArray([]));

        return $events;
    }

    private function entry(string $changeTaskKey = ''): TrashLedgerEntry
    {
        return new TrashLedgerEntry(
            mediaFileId: 1,
            trashedPath: '',
            removedAt: '2026-08-20 09:00:00',
            removedReason: TrashRemovalReason::EXPIRED,
            filename: 'Film.mkv',
            filePath: '/library/Movies/Film.mkv',
            fileSize: 1024,
            deletedAt: '2026-08-01 10:00:00',
            deletedReason: DeleteReason::TRASHED,
            changeTaskKey: $changeTaskKey,
        );
    }

    /**
     * @param list<TrashLedgerEntry> $rows
     * @return Result<array{rows: list<TrashLedgerEntry>, total: int}>
     */
    private function pageResult(array $rows, int $total): Result
    {
        return Result::successWithArray(['rows' => $rows, 'total' => $total]);
    }

    /**
     * Assert the arguments the repository is handed, and answer with an empty page.
     *
     * Named arguments with defaults, so each test states only the value it is about and the
     * rest read as "and nothing else changed" rather than as noise.
     */
    private function expectPage(
        ?string $search = null,
        ?TrashLedgerState $state = null,
        ?TrashLedgerSource $source = null,
        ?int $limit = null,
        ?int $offset = null,
        ?string $taskKey = null,
    ): void {
        $this->repository->method('totalCount')->willReturn(Result::successWithInt(0));
        $this->repository->expects(self::once())
            ->method('page')
            ->willReturnCallback(
                function (
                    string $actualSearch,
                    TrashLedgerState $actualState,
                    TrashLedgerSource $actualSource,
                    int $actualLimit,
                    int $actualOffset,
                    string $actualTaskKey,
                ) use ($search, $state, $source, $limit, $offset, $taskKey): Result {
                    if ($search !== null) {
                        self::assertSame($search, $actualSearch, 'search term');
                    }
                    if ($state !== null) {
                        self::assertSame($state, $actualState, 'state chip');
                    }
                    if ($source !== null) {
                        self::assertSame($source, $actualSource, 'source chip');
                    }
                    if ($limit !== null) {
                        self::assertSame($limit, $actualLimit, 'LIMIT');
                    }
                    if ($offset !== null) {
                        self::assertSame($offset, $actualOffset, 'OFFSET');
                    }
                    if ($taskKey !== null) {
                        self::assertSame($taskKey, $actualTaskKey, 'task filter');
                    }

                    return $this->pageResult([], 0);
                },
            );
    }

    private function controller(?ViewRenderer $renderer = null, ?TrashEmptyService $emptyService = null, ?TaskHandler $taskHandler = null): SettingsTrashController
    {
        $viewRenderer = $renderer ?? self::createStub(ViewRenderer::class);

        $csrf = self::createStub(CsrfService::class);
        $csrf->method('ensureSessionToken')->willReturn('trash-controller-token');

        // Final, and a value object anyway. The real one, disabled, is simpler than any
        // double and returns the empty subscribe URL this page never uses.
        $mercure = new MercureSettings(hubUrl: '', jwt: null, publisherKey: null, enabled: false);

        // Final too, so the real one over stubbed stores. It answers with the registry
        // defaults, which is all this page's three fields need to render.
        $appSettings = self::createStub(AppSettingsRepository::class);
        $appSettings->method('getByKey')->willReturn(Result::successWithArray([]));
        $storeReader = new SettingsStoreReader(
            $appSettings,
            new ConfigDocumentLoader(),
            $this->config,
            self::createStub(ResultHandler::class),
        );

        if ($taskHandler === null) {
            $taskHandler = self::createStub(TaskHandler::class);
            $taskHandler->method('launch')->willReturn(Result::successWithArray(['job_id' => 91]));
        }

        return new SettingsTrashController(
            $this->repository,
            $viewRenderer,
            $csrf,
            $mercure,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            $this->config,
            $storeReader,
            $emptyService ?? self::createStub(TrashEmptyService::class),
            new TaskRegistry(),
            self::createStub(\App\Library\Files\TrashCopyRepository::class),
            self::createStub(\App\Tasks\System\BackupCopyActions::class),
            new \App\Tasks\System\BackupCopyRestoreLauncher($taskHandler, new TaskRegistry(), self::createStub(ResultHandler::class)),
            new \App\Tasks\System\FileRestoreLauncher($taskHandler, new TaskRegistry(), self::createStub(ResultHandler::class)),
            $locations = \Tests\Support\TrashLocationsFactory::forConfig($this->config),
            $this->survey ?? new \Tests\Support\Files\InProcessTrashSurvey($locations, self::createStub(LoggerInterface::class)),
            new \App\Tasks\System\TrashEmptyLauncher($taskHandler, new TaskRegistry(), self::createStub(ResultHandler::class)),
            new \App\Tasks\System\FindUnrecordedTrashLauncher($taskHandler, new TaskRegistry()),
            $this->events ?? $this->noSplits(),
        );
    }
}
