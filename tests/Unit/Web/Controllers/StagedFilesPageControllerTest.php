<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Database\MediaInfoRepository;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Execution\ItemsAdjustment;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\Staging\WaitingRowsFilter;
use App\Tasks\Staging\WaitingRowsOrder;
use App\Tasks\Staging\WaitingRowsSummary;
use App\Tasks\User\Audio\RemoveNonEnglishAudio;
use App\Web\Controllers\StagedFilesPageController;
use App\Web\Http\Request;
use App\Web\Presenters\StagedChangesPresenter;
use App\Web\Presenters\StagedFilesPresenter;
use App\Web\Presenters\StagedFilesQuery;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\SubtitleCompareReaderFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;

/** Pins the staged page, its partials and its empty responses. */
final class StagedFilesPageControllerTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    use CreatesTemporaryDirectories;

    /** The page of a table that holds no row. */
    private const array NO_PAGE = ['total' => 0, 'page' => 1, 'rows' => [], 'installing' => []];

    private StagedOutputRepository&Stub $repository;
    private TaskJobRepository&Stub $jobs;
    private MediaInfoRepository&Stub $mediaInfo;
    private ViewRenderer $views;
    private string|false $previousDataDir;
    /** @var array<mixed> */
    private array $server;
    /** @var array<string, array<string, mixed>> */
    private array $rendered = [];

    /** Whether the setting that names formats as the media table does is on. */
    private bool $friendlyLabels = false;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv('TABULARR_DATA_DIR');
        putenv('TABULARR_DATA_DIR=' . $this->createTemporaryDirectory('staged-page-data'));
        $this->server = $_SERVER;
        $_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__, 4) . '/web';
        $this->repository = self::createStub(StagedOutputRepository::class);
        $this->repository->method('idsBeingInstalled')->willReturn(Result::successWithArray([]));
        $this->jobs = self::createStub(TaskJobRepository::class);
        $this->mediaInfo = self::createStub(MediaInfoRepository::class);
    }

    protected function tearDown(): void
    {
        putenv($this->previousDataDir === false ? 'TABULARR_DATA_DIR' : 'TABULARR_DATA_DIR=' . $this->previousDataDir);
        $_SERVER = $this->server;
    }

    public function testPageRendersTheEmptyStateInsideTheLayout(): void
    {
        $this->repository->method('waitingSummary')->willReturn(Result::successWithObject(new WaitingRowsSummary()));
        $this->repository->method('waitingPage')->willReturn(Result::successWithArray(self::NO_PAGE));
        $this->repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $response = $this->controller()->page(new Request('GET', '/staged'));
        self::assertSame(
            [200, 'text/html; charset=UTF-8', 'Staged Files', 'staged', '', 'csrf-staged',
                '/.well-known/mercure?match=%2Ftasks&match=%2Fmem', $this->presenter()->present(new WaitingRowsSummary(), self::NO_PAGE, [])],
            [$response->getStatusCode(), $response->getHeaders()['Content-Type'] ?? '',
                $this->rendered['layout.php']['pageTitle'], $this->rendered['layout.php']['activeNav'],
                $this->rendered['layout.php']['topSearchValue'], $this->rendered['layout.php']['csrfToken'],
                $this->rendered['layout.php']['mercureUrl'], $this->rendered['pages/staged/index.php']['staged']],
        );
        self::assertStringContainsString('<title>Staged Files</title>', $response->getBody());
        self::assertStringContainsString('No files are waiting for approval.', $response->getBody());
    }

    /**
     * The page asks the database for the sums of every row and for the one page its filter, order
     * and size name, so it never reads every waiting row, and it looks up each run once.
     */
    public function testContentAsksForOnePageAndSharesOneJobLookup(): void
    {
        $beta = new StagedOutput(2, 12, 'split', 9, '/library/Beta.mkv', 8, 1, [], 4, '2026-10-06 11:00:00');
        $summary = new WaitingRowsSummary(3, 24, 12, 0, [['taskKey' => 'split', 'count' => 2], ['taskKey' => 'other', 'count' => 1]], [
            ['jobId' => 13, 'taskKey' => 'other', 'count' => 1, 'stagedAt' => '2026-10-06 12:00:00'],
            ['jobId' => 12, 'taskKey' => 'split', 'count' => 2, 'stagedAt' => '2026-10-06 11:00:00'],
        ]);
        $page = ['total' => 26, 'page' => 2, 'rows' => [$beta], 'installing' => []];
        $this->repository = $this->createMock(StagedOutputRepository::class);
        $this->repository->expects(self::never())->method('listWaiting');
        $this->repository->method('waitingSummary')->willReturn(Result::successWithObject($summary));
        $this->repository->expects(self::once())->method('waitingPage')
            ->with(new WaitingRowsFilter('split', false, 12, 'beta'), WaitingRowsOrder::File, false, 2, 25, [])
            ->willReturn(Result::successWithArray($page));
        $this->repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([2 => true]));
        $this->repository->method('idsBeingInstalled')->willReturn(Result::successWithArray([]));
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 12, 'trigger_source' => 'manual']));
        $this->jobs = $this->createMock(TaskJobRepository::class);
        $this->jobs->expects(self::exactly(2))->method('getById')->willReturnCallback(static fn(int $id): Result
            => $id === 12 ? Result::successWithObject($job) : Result::databaseFailure('Missing job.'));
        $response = $this->controller()->content(new Request('GET', '/', [
            'task' => 'split', 'job' => '12', 'q' => ' Beta ', 'page' => '2', 'page_size' => '25', 'sort' => 'file', 'dir' => 'asc',
        ]));
        $staged = $this->rendered['partials/staged-files-content.php']['staged'];
        $expected = $this->presenter()->present($summary, $page, [12 => $job], [2 => true], new StagedFilesQuery('split', 12, ' Beta ', 2, 25, 'file', 'asc'));
        self::assertSame([200, $expected], [$response->getStatusCode(), $staged]);
        self::assertStringContainsString('Beta.mkv', $response->getBody());
    }

    /**
     * A read for a message that named its rows decodes and draws only the named rows and the rows
     * the page does not show, and an empty stand-in for each other row, in the page's order, with
     * the first row's and the accepted row's classes.
     */
    public function testANamedReadDrawsOnlyTheNamedRowsAndTheRowsThePageLacks(): void
    {
        $new = new StagedOutput(5, 12, 'split', 9, '/library/New.mkv', 8, 1, [], 4, '2026-10-06 13:00:00');
        $back = new StagedOutput(2, 12, 'split', 9, '/library/Back.mkv', 8, 1, [], 4, '2026-10-06 11:00:00');
        $this->repository = $this->createMock(StagedOutputRepository::class);
        $this->repository->expects(self::never())->method('waitingPage');
        $this->repository->method('waitingSummary')->willReturn(Result::successWithObject(new WaitingRowsSummary(4, 24, 12)));
        $this->repository->expects(self::once())->method('waitingPageIds')
            ->willReturn(Result::successWithArray(['total' => 4, 'page' => 1, 'rows' => [5, 4, 3, 2], 'installing' => []]));
        $this->repository->expects(self::once())->method('rowsById')->with([5, 2])
            ->willReturn(Result::successWithArray([5 => $new, 2 => $back]));
        $this->repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([3 => true]));
        $this->repository->method('idsBeingInstalled')->willReturn(Result::successWithArray([]));

        $body = $this->controller()->content(new Request('GET', '/', ['shown' => '4,3,1', 'changed' => '5,1']))->getBody();

        preg_match_all('/id="staged-row-(\d+)"/', $body, $all);
        self::assertSame(['5', '4', '3', '2'], $all[1]);
        self::assertStringContainsString('New.mkv', $body);
        self::assertStringContainsString('Back.mkv', $body);
        self::assertStringContainsString('<div class="sf-item" id="staged-row-4" data-morph-same="sf-item--lead is-accepting"></div>', $body);
        self::assertStringContainsString('<div class="sf-item is-accepting" id="staged-row-3" data-morph-same="sf-item--lead is-accepting"></div>', $body);
        self::assertMatchesRegularExpression('/class="sf-item sf-item--lead"[^>]*id="staged-row-5"/', $body);
    }

    public function testContentReadFailuresShowTheEmptyState(): void
    {
        $this->repository->method('waitingSummary')->willReturn(Result::databaseFailure('Sums unavailable.'));
        $this->repository->method('waitingPage')->willReturn(Result::databaseFailure('Page unavailable.'));
        $this->repository->method('idsBeingAccepted')->willReturn(Result::databaseFailure('Accept list unavailable.'));
        $response = $this->controller()->content(new Request('GET', '/', ['job' => '-5']));
        self::assertSame([200, $this->presenter()->present(new WaitingRowsSummary(), self::NO_PAGE, [])], [$response->getStatusCode(),
            $this->rendered['partials/staged-files-content.php']['staged']]);
        self::assertStringContainsString('No files are waiting for approval.', $response->getBody());
    }

    /** @return iterable<string, array{bool}> */
    public static function readOutcomes(): iterable
    {
        yield 'missing' => [false];
        yield 'failure' => [true];
    }

    #[DataProvider('readOutcomes')]
    public function testMissingChangesReturn404(bool $failure): void
    {
        $this->repository->method('find')->willReturn($failure ? Result::databaseFailure('Read unavailable.') : Result::success());
        $response = $this->controller()->changes((new Request('GET', '/'))->withRouteParams(['id' => '4']));
        self::assertSame([404, '<p class="sf-foot-note">This output is no longer waiting.</p>'], [$response->getStatusCode(), $response->getBody()]);
    }

    #[DataProvider('readOutcomes')]
    public function testChangesRenderWhenOriginalInfoIsMissing(bool $failure): void
    {
        $this->repository = $this->createMock(StagedOutputRepository::class);
        $row = new StagedOutput(4, 12, 'split', 8, '/library/Alpha.mkv', 8, 1, [], 4, '2026-10-06 10:00:00');
        $this->repository->expects(self::once())->method('find')->with(4)->willReturn(Result::successWithObject($row));
        $this->mediaInfo = $this->createMock(MediaInfoRepository::class);
        $this->mediaInfo->expects(self::once())->method('findRecordByMediaFileId')->with(8)
            ->willReturn($failure ? Result::databaseFailure('Info unavailable.') : Result::success());
        $response = $this->controller()->changes((new Request('GET', '/'))->withRouteParams(['id' => '4']));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Only what differs from the original', $response->getBody());
    }

    /**
     * The tracks a removal left out of the output, each with the button that keeps it, are named
     * as the media table names their formats while that setting is on.
     */
    public function testTheTracksLeftOutAreNamedAsTheMediaTableNamesThem(): void
    {
        $report = FileReport::summary('Removed 1 audio track')->withAdjustment([
            'kind' => 'choose-items',
            'items' => [['id' => 'stream:2', 'label' => 'French, Track 3, MLP FBA', 'detail' => 'Removed by the run', 'kept' => false]],
            ItemsAdjustment::KEEPING_ALL_IS_ORIGINAL => true,
            ItemsAdjustment::FORMATS => [['kind' => 'audio', 'format' => 'MLP FBA', 'profile' => '']],
        ]);
        $row = new StagedOutput(4, 12, TaskKeys::of(RemoveNonEnglishAudio::class), 8, '/library/Alpha.mkv', 8, 1, [], 4, '2026-10-06 10:00:00', $report);
        $this->repository = self::createStub(StagedOutputRepository::class);
        $this->repository->method('find')->willReturn(Result::successWithObject($row));
        $this->mediaInfo->method('findRecordByMediaFileId')->willReturn(Result::success());

        $this->friendlyLabels = true;
        $named = $this->controller()->changes((new Request('GET', '/'))->withRouteParams(['id' => '4']))->getBody();
        $this->friendlyLabels = false;
        $raw = $this->controller()->changes((new Request('GET', '/'))->withRouteParams(['id' => '4']))->getBody();

        self::assertStringContainsString('French, Track 3, TrueHD', $named);
        self::assertStringNotContainsString('MLP FBA', $named);
        self::assertStringContainsString('French, Track 3, MLP FBA', $raw);
    }

    public function testAnInPlaceSubtitleIsDrawnAsTheCompareDiffInsteadOfItsText(): void
    {
        $dir = $this->createTemporaryDirectory('staged-subtitle-diff');
        $source = $dir . '/Episode.srt';
        $output = $dir . '/Episode.fixed.srt';
        file_put_contents($source, "1
00:00:01,000 --> 00:00:03,000
l don't think so.

2
00:00:05,000 --> 00:00:06,000
Synced by Example
");
        file_put_contents($output, "1
00:00:01,000 --> 00:00:03,000
I don't think so.
");
        $row = new StagedOutput(7, 12, 'fix', 8, $source, (int) filesize($source), 1, [new StagedFile($output, $source, StagedFileRole::InPlace)], (int) filesize($output), '2026-10-06 10:00:00');
        $this->repository = $this->createStub(StagedOutputRepository::class);
        $this->repository->method('find')->willReturn(Result::successWithObject($row));
        $this->mediaInfo->method('findRecordByMediaFileId')->willReturn(Result::success());

        $html = $this->controller()->changes((new Request('GET', '/'))->withRouteParams(['id' => '7']))->getBody();

        self::assertStringNotContainsString('<pre>', $html, 'The two raw text blocks are gone.');
        self::assertStringContainsString('class="compare-diff compare-diff--inline" data-on-mount="diff-view.mount" data-diff-mount="staged-subtitle-7"', $html);
        self::assertStringContainsString('<del>l</del>', $html);
        self::assertStringContainsString('<ins>I</ins>', $html);
        self::assertStringContainsString('<span class="diff-view__note-text">Removed</span>', $html);
        self::assertStringContainsString('data-diff-scope="staged-subtitle-7" data-diff-key="staged-7"', $html, 'Each staged row keeps its own filters.');
        self::assertStringNotContainsString('data-action="subtitles.', $html, 'The diff is read only.');
    }

    private function presenter(): StagedFilesPresenter
    {
        return new StagedFilesPresenter(self::createStub(TaskRegistry::class), new ByteFormatter(), \Tests\Support\Files\ProbeGuardFactory::probesEverything(), self::createStub(\App\Library\Cleanup\TrashPathProvider::class));
    }

    /** @param array<string, mixed> $data */
    private function renderTemplate(string $template, array $data): string
    {
        $this->rendered[$template] = $data;
        return $this->views->render($template, $data);
    }

    /** Renders production templates while recording the controller's inputs. */
    private function controller(): StagedFilesPageController
    {
        $this->views = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $renderer = self::createStub(ViewRenderer::class);
        $renderer->method('render')->willReturnCallback($this->renderTemplate(...));
        $csrf = self::createStub(CsrfService::class);
        $csrf->method('ensureSessionToken')->willReturn('csrf-staged');
        $logger = self::createStub(LoggerInterface::class);
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(fn(string $key): bool => $key === 'ui.mediainfo_friendly_labels' && $this->friendlyLabels);
        return new StagedFilesPageController(
            $this->repository,
            $this->jobs,
            $this->mediaInfo,
            $this->presenter(),
            new StagedChangesPresenter(new LanguageUtils(), new ByteFormatter(), self::createStub(Config::class), \Tests\Support\Files\ProbeGuardFactory::probesEverything()),
            SubtitleCompareReaderFactory::real($this),
            $renderer,
            $csrf,
            new MercureSettings('', null, null, true, '/.well-known/mercure'),
            new ResultHandler($logger),
            $logger,
            new \App\Tasks\Execution\TaskRegistry(),
            $config,
        );
    }
}
