<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Core\Database\Migration\OwedRefresh;
use App\Core\Database\Migration\OwedRefreshCatalog;
use App\Core\Database\Migration\OwedRefreshCost;
use App\Core\Health\SystemHealthService;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Notices\NoticeKind;
use App\Core\Utils\ResultHandler;
use App\Library\Health\OwedRefreshHealthCheck;
use App\Library\Libraries\LibraryRepository;
use App\Library\OwedRefreshes\OwedRefreshReader;
use App\Library\Scanner\ScanMediaInfoSwitch;
use App\MediaInfo\Database\MediaInfoRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\UnfinishedFirstScans;
use App\Web\Controllers\NoticeController;
use App\Web\Help\HelpTip;
use App\Web\Http\Request;
use App\Web\Presenters\FirstScanNotice;
use App\Web\Presenters\MediaInfoWaitingCallout;
use App\Web\Presenters\OwedRefreshCallout;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\InMemoryNoticeRepository;
use Tests\Support\Library\InMemoryLibraryFirstScans;
use Tests\Support\Tasks\FirstScanHoldFactory;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Dismissing an owed refresh or a help tip, and showing the help tips again.
 *
 * Dismissing a refresh stamps the row and keeps it, so the upgrade step never raises it
 * again. The answer is the callout without that refresh, and the topbar badge out of band,
 * which loses its warning once nothing is owed. A help tip is stored at its version.
 */
final class NoticeControllerTest extends TestCase
{
    use AssertsResults;

    private InMemoryNoticeRepository $notices;

    private ?InMemoryLibraryFirstScans $notStarted = null;

    /** @var list<array{id: int, name: string}> */
    private array $unfinished = [];

    protected function setUp(): void
    {
        $this->notices = new InMemoryNoticeRepository();
        self::assertSucceeded($this->notices->raise(NoticeKind::Refresh, 'tvmaze_ids', '[2]'));
    }

    public function testDismissStampsTheRowAndRemovesItFromTheCalloutAndTheBadge(): void
    {
        $controller = $this->controller();
        self::assertStringContainsString('TVmaze IDs', $controller->owedRefreshes(new Request('GET', '/settings/libraries/owed-refreshes'))->getBody());

        $response = $controller->dismiss($this->request('refresh.tvmaze_ids'));

        self::assertSame(200, $response->getStatusCode());
        $notice = $this->notices->all(NoticeKind::Refresh)->getValue()['tvmaze_ids'] ?? null;
        self::assertNotNull($notice, 'The row is kept, so the step never raises it again.');
        self::assertNotNull($notice->dismissedAt);
        self::assertSame('[2]', $notice->payloadJson);
        self::assertStringContainsString('<div id="owed-refreshes" hidden></div>', $response->getBody());
        self::assertStringContainsString('id="topbar-health" hx-swap-oob="true" hidden', $response->getBody());
    }

    public function testAKeyOfAnotherKindIsRefused(): void
    {
        $response = $this->controller()->dismiss($this->request('health.task.failures'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame([], $this->notices->all(NoticeKind::Health)->getValue());
    }

    public function testARefreshThatIsNotOpenIsANoOp(): void
    {
        $response = $this->controller()->dismiss($this->request('refresh.unknown'));

        self::assertSame(200, $response->getStatusCode());
        self::assertArrayNotHasKey('unknown', $this->notices->all(NoticeKind::Refresh)->getValue());
        self::assertNull($this->notices->all(NoticeKind::Refresh)->getValue()['tvmaze_ids']->dismissedAt);
    }

    public function testAHelpTipIsStoredAtItsCurrentVersionAndAnswersEmpty(): void
    {
        $response = $this->controller()->dismiss($this->request('help.' . HelpTip::LibraryScanKinds->value));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', $response->getBody());
        $notice = $this->notices->all(NoticeKind::Help)->getValue()[HelpTip::LibraryScanKinds->value] ?? null;
        self::assertNotNull($notice);
        self::assertSame(HelpTip::LibraryScanKinds->version(), $notice->fingerprint);
        self::assertNotNull($notice->dismissedAt);
    }

    public function testAHelpKeyNoTipNamesIsRefused(): void
    {
        $response = $this->controller()->dismiss($this->request('help.no-such-tip'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame([], $this->notices->all(NoticeKind::Help)->getValue());
    }

    public function testShowAgainRemovesEveryHelpDismissalAndNothingElse(): void
    {
        $this->notices->seed(NoticeKind::Help, HelpTip::LibraryScanKinds->value, HelpTip::LibraryScanKinds->version());
        $this->notices->seed(NoticeKind::Health, 'task.failures', 'f1');

        $response = $this->controller()->resetHelp(new Request('POST', '/notices/reset-help'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Every hidden tip shows again.', $response->getBody());
        self::assertSame([], $this->notices->all(NoticeKind::Help)->getValue());
        self::assertArrayHasKey('task.failures', $this->notices->all(NoticeKind::Health)->getValue());
        self::assertArrayHasKey('tvmaze_ids', $this->notices->all(NoticeKind::Refresh)->getValue());
    }

    /**
     * The notice names the libraries whose first scan has not started and offers to start it,
     * and it is an empty hidden node that still reloads once every library has started.
     */
    public function testTheFirstScanNoticeNamesTheLibrariesThatHaveNotStartedTheirFirstScan(): void
    {
        $this->notStarted = InMemoryLibraryFirstScans::notStarted([
            ['library_id' => 4, 'name' => 'Movies', 'path' => '/media/movies'],
            ['library_id' => 4, 'name' => 'Movies', 'path' => '/archive/movies'],
            ['library_id' => 7, 'name' => 'TV & Anime', 'path' => '/media/tv'],
        ]);

        $body = $this->controller()->firstScanNotice(new Request('GET', '/libraries/first-scan-notice'))->getBody();

        self::assertStringContainsString('These libraries have not been scanned yet', $body);
        self::assertStringContainsString('Tabularr has not scanned the <bdi>Movies</bdi> and <bdi>TV &amp; Anime</bdi> libraries yet, so the Media Table shows none of their files.', $body);
        self::assertStringContainsString('&quot;library_ids&quot;:&quot;4,7&quot;', $body);
        self::assertStringContainsString('Start First Scan', $body);
        self::assertStringContainsString('hx-trigger="' . self::NOTICE_RELOADS . '"', $body);

        $this->notStarted = InMemoryLibraryFirstScans::none();
        self::assertSame(
            '<div id="first-scan-notice" hx-get="/libraries/first-scan-notice" hx-target="this" hx-disinherit="hx-target" hx-trigger="' . self::NOTICE_RELOADS . '" hx-swap="outerHTML" hidden></div>',
            $this->controller()->firstScanNotice(new Request('GET', '/libraries/first-scan-notice'))->getBody(),
        );
    }

    /**
     * A library whose first scan a failed or canceled scan cut off is named as not finished,
     * with a warning and Start First Scan Again, and a library that is also waiting for its
     * first scan is named once, as not scanned yet, under one Start First Scan button that
     * queues a scan of every library the notice names.
     */
    public function testTheFirstScanNoticeNamesTheLibrariesWhoseFirstScanDidNotFinish(): void
    {
        $this->unfinished = [['id' => 4, 'name' => 'Movies']];

        $body = $this->controller()->firstScanNotice(new Request('GET', '/libraries/first-scan-notice'))->getBody();

        self::assertStringContainsString('callout--warning', $body);
        self::assertStringContainsString('The first scan of this library did not finish', $body);
        self::assertStringNotContainsString('has not been scanned yet', $body);
        self::assertStringContainsString('&quot;library_ids&quot;:&quot;4&quot;', $body);
        self::assertStringContainsString('Start First Scan Again</button>', $body);
        self::assertStringContainsString('hx-trigger="' . self::NOTICE_RELOADS . '"', $body);

        $this->notStarted = InMemoryLibraryFirstScans::notStarted([
            ['library_id' => 7, 'name' => 'TV', 'path' => '/media/tv'],
            ['library_id' => 4, 'name' => 'Movies', 'path' => '/archive/movies'],
        ]);
        $this->unfinished = [['id' => 4, 'name' => 'Movies'], ['id' => 9, 'name' => 'Anime']];

        $body = $this->controller()->firstScanNotice(new Request('GET', '/libraries/first-scan-notice'))->getBody();

        self::assertStringContainsString('These libraries have not been scanned yet', $body);
        self::assertStringContainsString('The first scan of this library did not finish', $body);
        self::assertStringContainsString('The first scan of the <bdi>Anime</bdi> library stopped', $body);
        self::assertStringNotContainsString('<bdi>Movies</bdi> library stopped', $body);
        self::assertStringContainsString('&quot;library_ids&quot;:&quot;7,4,9&quot;', $body);
        self::assertStringContainsString('Start First Scan</button>', $body);
    }

    /**
     * What reloads the notice: a scan that changes state, the scan button's nudge, which also
     * comes while live updates are down, and a library that was saved, deleted, or purged.
     */
    private const string NOTICE_RELOADS = 'scan-state-changed from:body, refresh-scan-button from:body, libraries-changed from:body delay:100ms, live-updates-opened from:body';

    /**
     * While Read MediaInfo in Library Scans is off, the callout on Settings → Libraries says so,
     * where the setting is, how many files wait for MediaInfo, and what reads them, and its
     * button starts Read Missing MediaInfo. It reloads as scans and tasks change the count.
     */
    public function testTheMediaInfoCalloutCountsTheFilesThatWaitWhileScansLeaveMediaInfoOut(): void
    {
        $this->readsMediaInfo = false;
        $this->waiting = Result::successWithInt(1234);

        $body = str_replace('&nbsp;', ' ', $this->controller()->mediaInfoWaiting(new Request('GET', '/settings/libraries/mediainfo-waiting'))->getBody());

        self::assertStringContainsString('Library scans leave MediaInfo out', $body);
        $text = strip_tags($body);
        self::assertStringContainsString("Read MediaInfo in Library Scans is off in the Performance section of the Settings\u{00A0}→\u{00A0}Scanning page", $text);
        self::assertStringContainsString('1,234 files wait for MediaInfo.', $body);
        self::assertStringContainsString('The task Read Missing MediaInfo reads the files that wait, and so does the next library scan once the setting is on again.', $text);
        self::assertStringContainsString('&quot;task_key&quot;:&quot;' . new TaskRegistry()->keyFor(\App\Tasks\System\MediaInfoSyncSystemTask::class) . '&quot;', $body);
        self::assertStringContainsString('hx-post="/ui/tasks/launch"', $body);
        self::assertStringContainsString('hx-trigger="scan-state-changed from:body, active-task-count-changed from:body delay:500ms, live-updates-opened from:body"', $body);

        $this->waiting = Result::successWithInt(1);
        self::assertStringContainsString('1 file waits for MediaInfo.', str_replace('&nbsp;', ' ', $this->controller()->mediaInfoWaiting(new Request('GET', '/settings/libraries/mediainfo-waiting'))->getBody()));
    }

    /** With nothing waiting the callout still says scans leave MediaInfo out, and offers no run. */
    public function testTheMediaInfoCalloutOffersNoRunWhenNoFileWaits(): void
    {
        $this->readsMediaInfo = false;
        $this->waiting = Result::successWithInt(0);

        $body = str_replace('&nbsp;', ' ', $this->controller()->mediaInfoWaiting(new Request('GET', '/settings/libraries/mediainfo-waiting'))->getBody());

        self::assertStringContainsString('No file waits for MediaInfo now.', $body);
        self::assertStringNotContainsString('/ui/tasks/launch', $body);
        self::assertStringContainsString('Scanning Settings</a>', $body);
    }

    /** A count that failed says so rather than showing a number. */
    public function testTheMediaInfoCalloutSaysWhenItCouldNotCount(): void
    {
        $this->readsMediaInfo = false;
        $this->waiting = Result::databaseFailure('no table');

        $body = str_replace('&nbsp;', ' ', $this->controller()->mediaInfoWaiting(new Request('GET', '/settings/libraries/mediainfo-waiting'))->getBody());

        self::assertStringContainsString('Tabularr could not count the files that wait for MediaInfo', $body);
    }

    /** With the setting on, a page left open drops the callout at its next reload. */
    public function testTheMediaInfoCalloutIsAnEmptyNodeWhileScansReadMediaInfo(): void
    {
        self::assertSame('<div id="mediainfo-waiting" hidden></div>', $this->controller()->mediaInfoWaiting(new Request('GET', '/settings/libraries/mediainfo-waiting'))->getBody());
    }

    private bool $readsMediaInfo = true;

    /** @var Result<int> */
    private ?Result $waiting = null;

    private function request(string $key): Request
    {
        return new Request('POST', '/notices/dismiss', [], [], ['key' => $key]);
    }

    private function controller(): NoticeController
    {
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['id' => 2, 'name' => 'TV', 'paths' => [['path' => '/media/tv']]],
        ]));
        $catalog = self::createStub(OwedRefreshCatalog::class);
        $catalog->method('byKey')->willReturn([
            'tvmaze_ids' => new OwedRefresh('tvmaze_ids', 'scan-and-update', [], 'TVmaze IDs', 'Matches series.', OwedRefreshCost::Heavy),
        ]);
        $resultHandler = new ResultHandler(self::createStub(LoggerInterface::class));
        $unfinished = self::createStub(UnfinishedFirstScans::class);
        $unfinished->method('libraries')->willReturn(Result::successWithArray($this->unfinished));
        $reader = new OwedRefreshReader($this->notices, $libraries, $catalog, resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()), );

        return new NoticeController(
            new OwedRefreshCallout($reader, new TaskRegistry(), $resultHandler),
            $reader,
            $this->notices,
            new SystemHealthService([new OwedRefreshHealthCheck($reader, $resultHandler)], $this->notices, $resultHandler),
            new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            $resultHandler,
            self::createStub(LoggerInterface::class),
            new FirstScanNotice(FirstScanHoldFactory::over($this->notStarted ?? InMemoryLibraryFirstScans::none()), $unfinished, $resultHandler),
            new MediaInfoWaitingCallout(
                new ScanMediaInfoSwitch(self::createConfiguredStub(Config::class, ['settingBool' => $this->readsMediaInfo])),
                self::createConfiguredStub(MediaInfoRepository::class, ['countLiveMediaFilesWithoutMediaInfo' => $this->waiting ?? Result::successWithInt(0)]),
                new TaskRegistry(),
                $resultHandler,
            ),
        );
    }
}
