<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Setup;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionLibraryFileCounts;
use App\Connections\Registry\ConnectionLibraryFileCountsRegistry;
use App\Connections\Registry\LibraryFileCount;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryAffinityRefresh;
use App\Library\Libraries\LibraryRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Controllers\SetupController;
use App\Web\Controllers\SetupFirstScanController;
use App\Web\Http\Request;
use App\Web\Presenters\OptionName;
use App\Web\Services\LibraryScanService;
use App\Web\Setup\FirstScanEstimate;
use App\Web\Setup\FirstScanEstimator;
use App\Web\Setup\FirstScanRuns;
use App\Web\Setup\FolderCheck;
use App\Web\Setup\FolderState;
use App\Web\Setup\SetupChecklist;
use App\Web\Setup\SetupFolderCheck;
use App\Web\Setup\SetupMark;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Tasks\StoredRuns;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * The First Scan step counts the new libraries' folders from the media servers, starts their
 * Library Scan through the scan service, and the Summary's lead says when the scan runs.
 */
final class FirstScanStepTest extends SettingsControllerFixture
{
    /** The Task Dashboard with every range and every kind. */
    private const string EVERY_RUN = '/tasks?date_range=all&kind=all';

    /** @var \ArrayObject<int, string> the connections whose counter was asked, by name */
    private \ArrayObject $asked;

    protected function setUp(): void
    {
        parent::setUp();
        $this->asked = new \ArrayObject();
    }

    public function testTheMediaServersCountTheNewFoldersOnceEach(): void
    {
        $this->seedLibrary('tv', 'TV Shows', ['/srv/tv', '/srv/tv-hq']);
        $this->seedLibrary('movies', 'Movies', ['/srv/movies']);
        $this->seedLibrary('music', 'Music', ['/srv/music']);
        $this->seedLibrary('old', 'Old', ['/srv/old'], scanned: true);
        $this->connect();
        $this->counters([
            'plex' => [
                new LibraryFileCount('TV Shows', MediaKind::Series, ['/data/tv', '/data/tv-hq'], 9120, 301),
                new LibraryFileCount('Movies', MediaKind::Movie, ['/data/movies'], 812, 812),
                new LibraryFileCount('Everything', MediaKind::Movie, ['/data/movies', '/data/elsewhere'], 5000, 5000),
                new LibraryFileCount('Old', MediaKind::Movie, ['/data/old'], 70, 70),
            ],
            'jellyfin' => [
                new LibraryFileCount('Shows', MediaKind::Series, ['/srv/tv'], 9000, 300),
                new LibraryFileCount('Music', MediaKind::Music, ['/srv/music'], 40200, 2900),
            ],
        ]);

        $estimate = $this->service(FirstScanEstimator::class)->estimate();

        self::assertSame(['Plex', 'Jellyfin'], $this->asked->getArrayCopy());
        self::assertSame(3, $estimate->libraries);
        self::assertSame(4, $estimate->folders);
        self::assertSame(4, $estimate->countedFolders);
        self::assertSame(9120 + 812 + 40200, $estimate->files, 'A library reaching outside the new folders is left out, and a folder Plex counted is not counted again.');
        self::assertSame(['Plex', 'Jellyfin'], $estimate->sources);
    }

    public function testAServerThatLeftNoFolderUncountedEndsTheAsking(): void
    {
        $this->seedLibrary('tv', 'TV Shows', ['/srv/tv']);
        $this->connect();
        $this->counters([
            'plex' => [new LibraryFileCount('TV Shows', MediaKind::Series, ['/data/tv'], 120, 4)],
            'jellyfin' => [new LibraryFileCount('Shows', MediaKind::Series, ['/srv/tv'], 999, 9)],
        ]);

        $estimate = $this->service(FirstScanEstimator::class)->estimate();

        self::assertSame(['Plex'], $this->asked->getArrayCopy());
        self::assertSame(120, $estimate->files);
    }

    /** Plex allows two libraries over one folder, and each reports the whole folder. */
    public function testTwoLibrariesOverTheSameFoldersCountOnce(): void
    {
        $this->seedLibrary('movies', 'Movies', ['/srv/movies']);
        $this->connect();
        $this->counters(['plex' => [
            new LibraryFileCount('Movies', MediaKind::Movie, ['/data/movies'], 812, 812),
            new LibraryFileCount('Filme', MediaKind::Movie, ['/data/movies'], 812, 812),
        ]]);

        self::assertSame(812, $this->service(FirstScanEstimator::class)->estimate()->files);
    }

    public function testTheStepNamesEveryMediaServerItAsked(): void
    {
        $this->seedLibrary('tv', 'TV Shows', ['/srv/tv', '/srv/tv-hq']);
        $this->connect();
        $this->counters([
            'plex' => [new LibraryFileCount('Music', MediaKind::Music, ['/data/music'], 40200, 2900)],
            'jellyfin' => [new LibraryFileCount('Shows', MediaKind::Series, ['/srv/tv'], 120, 4)],
        ]);

        $estimate = $this->service(FirstScanEstimator::class)->estimate();

        self::assertSame(['Plex', 'Jellyfin'], $estimate->asked);
        self::assertSame($this->asked->getArrayCopy(), $estimate->asked);
        $html = $this->realRenderer->render('partials/setup/first-scan-estimate.php', ['estimate' => $estimate]);
        self::assertStringContainsString('1 folder not counted', $html);
        self::assertStringContainsString('Plex and Jellyfin were asked, and the counts are the library totals of Jellyfin. No folder was opened.', $html);
    }

    public function testAMediaServerThatCountedNothingIsNotSaidToBeMissing(): void
    {
        $this->seedLibrary('tv', 'TV Shows', ['/srv/tv']);
        $this->connect();
        $this->counters(['plex' => [new LibraryFileCount('Music', MediaKind::Music, ['/data/music'], 40200, 2900)]]);

        $estimate = $this->service(FirstScanEstimator::class)->estimate();

        self::assertSame('No media server counted them', $estimate->filesCaption());
        self::assertSame('Plex was asked and sent no total for these folders. No folder was opened.', $estimate->askedLine());
    }

    public function testAnInstallWithNoLibraryIsNotSaidToHaveHadItsFirstScan(): void
    {
        $estimate = $this->service(FirstScanEstimator::class)->estimate();

        self::assertSame([], $this->asked->getArrayCopy());
        $html = $this->realRenderer->render('partials/setup/first-scan-estimate.php', ['estimate' => $estimate]);
        self::assertStringContainsString('No library exists yet.', $html);
        self::assertStringNotContainsString('Every library has had its first scan', $html);
    }

    public function testStartScanFailsWhenTheLibrariesCannotBeRead(): void
    {
        $handler = self::createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');
        $this->useTaskHandler($handler);
        $this->db->exec('ALTER TABLE library_paths RENAME TO library_paths_gone');

        [$status, $body] = $this->jsonResponse($this->service(SetupFirstScanController::class)->start($this->post('/setup/first-scan/start')));

        self::assertSame(500, $status);
        self::assertSame('The libraries could not be read.', $this->arrayValue($body)['error']);
        self::assertSame('The libraries could not be read. Open this step again.', $this->service(FirstScanEstimator::class)->estimate()->emptyLine());
        $this->db->exec('ALTER TABLE library_paths_gone RENAME TO library_paths');
    }

    /** With no media server to ask, the step counts the files in the folders, as the Libraries step a step before did. */
    public function testNoMediaServerCountsTheFilesInTheFoldersAsTheLibrariesStepDid(): void
    {
        $this->seedLibrary('tv', 'TV Shows', ['/srv/tv', '/srv/gone']);
        $this->counters([]);
        $folders = self::createStub(SetupFolderCheck::class);
        $folders->method('check')->willReturnCallback(static fn(string $path): FolderCheck => str_ends_with($path, 'tv')
            ? new FolderCheck(FolderState::Found, 160)
            : new FolderCheck(FolderState::Missing));
        $this->replace(SetupFolderCheck::class, $folders);

        $estimate = $this->service(FirstScanEstimator::class)->estimate();

        self::assertSame(1, $estimate->libraries);
        self::assertSame(2, $estimate->folders);
        self::assertSame(1, $estimate->countedFolders);
        self::assertSame(160, $estimate->files);
        self::assertSame([], $estimate->asked);
        self::assertSame('160', $estimate->filesValue());
        self::assertSame('1 folder not counted', $estimate->filesCaption());
    }

    /**
     * The folders are counted within the time one folder of the Libraries step may take, however
     * many there are, because the step counts them as its page loads. A slow share whose every
     * folder takes its full time would otherwise hold the page for the sum of them, which was 99
     * seconds for the 20 folders of the lab's copy behind a slow link. A folder the time does not
     * reach is not counted, and the step says how many.
     */
    public function testTheFoldersAreCountedWithinTheTimeOfOneFolder(): void
    {
        $this->seedLibrary('tv', 'TV Shows', ['/srv/a', '/srv/b', '/srv/c', '/srv/d']);
        $this->counters([]);
        $clock = new SettableMonotonicClock();
        $this->replace(MonotonicClock::class, $clock);
        $asked = [];
        $folders = self::createStub(SetupFolderCheck::class);
        $folders->method('check')->willReturnCallback(static function (string $path, bool $forNewPath, float $seconds = SetupFolderCheck::COUNT_SECONDS) use ($clock, &$asked): FolderCheck {
            $asked[$path] = $seconds;
            $clock->advance($seconds);

            return new FolderCheck(FolderState::Found, 100, false);
        });
        $this->replace(SetupFolderCheck::class, $folders);

        $estimate = $this->service(FirstScanEstimator::class)->estimate();

        self::assertSame(['/srv/a' => SetupFolderCheck::COUNT_SECONDS], $asked, 'The first folder takes the whole time, and no other folder is started after it.');
        self::assertSame(1, $estimate->countedFolders);
        self::assertSame('more than 100', $estimate->filesValue());
        self::assertSame('3 folders not counted', $estimate->filesCaption());
    }

    /**
     * A folder whose count found no file before its time ran out is not counted, because "more
     * than 0" says nothing, so a share too slow for any count says the folders could not be counted.
     */
    public function testAFolderThatFoundNoFileInItsTimeIsNotCounted(): void
    {
        $this->seedLibrary('tv', 'TV Shows', ['/srv/a', '/srv/b']);
        $this->counters([]);
        $clock = new SettableMonotonicClock();
        $this->replace(MonotonicClock::class, $clock);
        $folders = self::createStub(SetupFolderCheck::class);
        $folders->method('check')->willReturnCallback(static function (string $path, bool $forNewPath, float $seconds = SetupFolderCheck::COUNT_SECONDS) use ($clock): FolderCheck {
            $clock->advance($seconds);

            return new FolderCheck(FolderState::Found, 0, false);
        });
        $this->replace(SetupFolderCheck::class, $folders);

        $estimate = $this->service(FirstScanEstimator::class)->estimate();

        self::assertSame(0, $estimate->countedFolders);
        self::assertSame('Not counted', $estimate->filesValue());
        self::assertSame('The folders could not be counted', $estimate->filesCaption());
    }

    public function testTheEstimateFragmentShowsTheLibrariesAndTheFilesAndNoTime(): void
    {
        $this->seedLibrary('tv', 'TV Shows', ['/srv/tv', '/srv/tv-hq']);
        $this->connect();
        $this->counters(['plex' => [new LibraryFileCount('TV Shows', MediaKind::Series, ['/data/tv', '/data/tv-hq'], 9312, 301)]]);

        $response = $this->service(SetupFirstScanController::class)->estimate();

        self::assertSame(200, $response->getStatusCode());
        $html = $this->realRenderer->render('partials/setup/first-scan-estimate.php', Cast::toStringKeyedArray($this->rendered['partials/setup/first-scan-estimate.php']));
        self::assertStringContainsString('<span class="stat-tile__value">1</span><span class="stat-tile__label">Libraries</span><span class="stat-tile__caption">2 folders</span>', $html);
        self::assertStringContainsString('<span class="stat-tile__value">about 9,300</span><span class="stat-tile__label">Files</span><span class="stat-tile__caption">Counted by Plex</span>', $html);
        self::assertSame(2, substr_count($html, 'class="stat-tile"'));

        $done = $this->realRenderer->render('partials/setup/first-scan-estimate.php', ['estimate' => new FirstScanEstimate(0, 0, 0, 0, [])]);
        self::assertStringContainsString('Every library has had its first scan.', $done);
    }

    public function testStartScanQueuesOneLibraryScanOfEveryNewLibrary(): void
    {
        $this->seedLibrary('tv', 'TV Shows', ['/srv/tv', '/srv/tv-hq']);
        $this->seedLibrary('movies', 'Movies', ['/srv/movies']);
        $this->seedLibrary('old', 'Old', ['/srv/old'], scanned: true);
        $launched = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $input) use (&$launched): Result {
            $launched[] = $input;

            return Result::successWithArray(['job_id' => 41]);
        });
        $this->useTaskHandler($handler);

        [$status, $body] = $this->jsonResponse($this->service(SetupFirstScanController::class)->start($this->post('/setup/first-scan/start')));

        self::assertSame(200, $status);
        self::assertTrue($this->arrayValue($body)['ok']);
        self::assertCount(1, $launched);
        self::assertSame($this->service(TaskRegistry::class)->scanKeyFor('scan'), $launched[0]['task_key']);
        self::assertSame('scan', $launched[0]['scan_gates']);
        self::assertSame(['/srv/movies', '/srv/tv', '/srv/tv-hq'], self::sorted($launched[0]['target_paths']));
    }

    public function testStartScanWithNothingNewQueuesNothing(): void
    {
        $this->seedLibrary('old', 'Old', ['/srv/old'], scanned: true);
        $handler = self::createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');
        $this->useTaskHandler($handler);

        [$status, $body] = $this->jsonResponse($this->service(SetupFirstScanController::class)->start($this->post('/setup/first-scan/start')));

        self::assertSame(200, $status);
        self::assertSame('Every library has had its first scan.', $this->arrayValue($body)['message']);
    }

    public function testTheStepLoadsItsFiguresAndCommitsWithStartScan(): void
    {
        $html = $this->page(new Request('GET', '/setup/first-scan', ['run' => 'first'], [], [], ['step' => 'first-scan']));

        self::assertStringContainsString('<h2>Run the first scan</h2>', $html);
        self::assertStringContainsString('hx-get="/setup/first-scan/estimate" hx-trigger="load"', $html);
        self::assertStringContainsString('search-drive-scan.svg', $html);
        // The robot stands on the left of the figures and the order, at 220 pixels, as the step was laid out in 634ba440f9.
        self::assertMatchesRegularExpression('~<div class="setup-scan">\s*<img class="setup-scan__robot" src="[^"]*search-drive-scan\.svg[^"]*" alt="" aria-hidden="true" width="220" height="132">\s*<div class="setup-stack">~', $html);
        self::assertStringNotContainsString('setup-step-head__robot', $html);
        self::assertStringContainsString('<span class="setup-order__when">First</span>', $html);
        self::assertStringContainsString('<a class="btn btn--ghost" href="/setup?run=first" data-setup-leave>Later</a>', $html);
        self::assertStringContainsString('data-action="setup.start-scan" data-start-url="/setup/first-scan/start" data-next-url="/setup?run=first">Start Scan</button>', $html);

        $again = $this->page(new Request('GET', '/setup/first-scan', [], [], [], ['step' => 'first-scan']));
        self::assertStringContainsString('href="/setup" data-setup-leave>Next</a>', $again);
        self::assertStringContainsString('data-next-url="/setup">Start Scan</button>', $again);
    }

    /** Detailed MediaInfo says how much faster a fast scan is, and how much slower During the Scan can be, in bold. */
    public function testDetailedMediaInfoSaysWhatAFastScanCostsAndShowsTheSlowdownInBold(): void
    {
        $html = $this->page(new Request('GET', '/setup/first-scan', ['run' => 'first'], [], [], ['step' => 'first-scan']));

        self::assertStringContainsString('<p class="setup-section__desc">A fast scan is several times faster. But for some video files it leaves a few audio and video details empty or wrong until Tabularr reads the ' . OptionName::html('Detailed MediaInfo') . ' of the file.</p>', $html);
        self::assertStringContainsString('which can make the scan <strong>five to fifteen times slower</strong> on a single spinning drive', $html);
    }

    /** While the step counts, each tile shows the logo's loading grid and says what it counts. */
    public function testTheTilesShowTheLoadingGridAndWhatTheyCountWhileTheyCount(): void
    {
        $html = $this->page(new Request('GET', '/setup/first-scan', ['run' => 'first'], [], [], ['step' => 'first-scan']));

        self::assertSame(1, preg_match('~<div class="setup-tiles"[^>]*data-setup-estimate[^>]*>(.*?)</div>\s*<ol~s', $html, $tiles), 'The tiles carry the hook that says a failed count.');
        $inner = $tiles[1] ?? '';
        self::assertStringNotContainsString('…', $inner);
        self::assertSame(2, substr_count($inner, '<div class="stat-tile stat-tile--loading" role="status"><span class="stat-tile__value"><span class="spinner spinner--lg" aria-hidden="true">'));
        self::assertStringContainsString('Counting the new libraries and their folders', $inner);
        self::assertStringContainsString('Counting the files in the new folders', $inner, 'With no app connected, the files are counted in the folders.');
        self::assertStringContainsString('TVDB and TMDB send titles and posters meanwhile', $html);
        self::assertStringNotContainsString('your apps', $html);

        $this->connect();
        $connected = $this->page(new Request('GET', '/setup/first-scan', ['run' => 'first'], [], [], ['step' => 'first-scan']));
        self::assertStringContainsString('Asking your media servers for their file counts', $connected);
        self::assertStringContainsString('your apps send titles and posters meanwhile', $connected);
    }

    /** The page names its step, so a question about leaving it can. */
    public function testThePageNamesItsStep(): void
    {
        $html = $this->page(new Request('GET', '/setup/first-scan', ['run' => 'first'], [], [], ['step' => 'first-scan']));

        self::assertStringContainsString('data-setup-step="first-scan" data-setup-label="First Scan"', $html);
    }

    /** Once every library has had its first scan, the step has nothing left to start. */
    public function testAFinishedFirstScanLeavesNextAlone(): void
    {
        $this->seedLibrary('old', 'Old', ['/srv/old'], scanned: true);

        $html = $this->page(new Request('GET', '/setup/first-scan', ['run' => 'first'], [], [], ['step' => 'first-scan']));

        self::assertStringContainsString('<a class="btn btn--primary" href="/setup?run=first" data-setup-leave>Next</a>', $html);
        self::assertStringNotContainsString('Start Scan', $html);
        self::assertStringNotContainsString('>Later</a>', $html);
    }

    /**
     * While a first scan runs, Start Scan is off with a spinner and says so, also when a person
     * comes back to the step, and the buttons draw themselves again when a scan starts or ends,
     * so Start Scan is on again once the scan ended without finishing.
     */
    public function testStartScanIsOffWhileTheFirstScanRunsAndOnAgainWhenItEnds(): void
    {
        $this->seedLibrary('tv', 'TV Shows', ['/srv/tv']);
        $job = $this->seedRun('scan', 'running', percent: 12);

        $html = $this->page(new Request('GET', '/setup/first-scan', ['from' => '/settings/libraries'], [], [], ['step' => 'first-scan']));

        self::assertStringNotContainsString('data-action="setup.start-scan"', $html);
        self::assertMatchesRegularExpression('~<button type="button" class="btn btn--primary" disabled aria-busy="true"><i class="[^"]*fa-spin spinner"[^>]*></i> Scan Running</button>~', $html);
        self::assertStringContainsString('hx-get="/setup/first-scan/actions?from=%2Fsettings%2Flibraries" hx-target="this" hx-disinherit="hx-target" hx-trigger="scan-state-changed from:body, setup-stream-open from:body" hx-swap="outerHTML"', $html);

        $this->db->exec("UPDATE jobs SET status = 'canceled', finished_at = datetime('now') WHERE id = " . $job);
        $actions = $this->service(SetupFirstScanController::class)->actions(new Request('GET', '/setup/first-scan/actions', ['from' => '/settings/libraries']));

        self::assertSame(200, $actions->getStatusCode());
        $body = $this->realRenderer->render('partials/setup/first-scan-actions.php', Cast::toStringKeyedArray($this->rendered['partials/setup/first-scan-actions.php']));
        self::assertStringContainsString('data-action="setup.start-scan" data-start-url="/setup/first-scan/start" data-next-url="/setup?from=%2Fsettings%2Flibraries">Start Scan</button>', $body);
        self::assertStringNotContainsString('Scan Running', $body);
    }

    public function testTheSummaryLeadSaysTheFirstScanIsRunningOnlyWhileItIs(): void
    {
        $this->seedLibrary('tv', 'TV Shows', ['/srv/tv']);
        $first = new Request('GET', '/setup', ['run' => 'first']);

        self::assertStringNotContainsString('The first scan is running.', $this->page($first));

        $this->db->exec("INSERT INTO jobs (task_key, status, percent) VALUES ('" . $this->service(TaskRegistry::class)->scanKeyFor('scan') . "', 'running', 12)");
        $lines = [];
        foreach ($this->service(SetupChecklist::class)->lines() as $line) {
            $lines[$line->name] = $line;
        }
        self::assertSame(SetupMark::Todo, $lines['First Scan']->mark);
        self::assertSame(SetupChecklist::FIRST_SCAN_RUNNING, $lines['First Scan']->value);
        self::assertSame('12% done, 0 of 1 folder scanned', $lines['First Scan']->detail);

        self::assertStringContainsString('The first scan is running. Setup stays in Settings,', strip_tags($this->page($first)));
        self::assertStringNotContainsString('The first scan is running.', $this->page(new Request('GET', '/setup')));
        self::assertSame('Scanning, 12%', $this->rail($first)['first-scan'], 'the rail says what the scan is doing');
    }

    /**
     * The rail and the Summary draw themselves again when a scan starts or ends, so a first scan
     * that ended while the page was open no longer reads as running on the rail or in the lead.
     */
    public function testTheRailAndTheSummaryDrawThemselvesAgainWhenAScanStartsOrEnds(): void
    {
        $this->seedLibrary('tv', 'TV Shows', ['/srv/tv']);
        $job = $this->seedRun('scan', 'running', percent: 12);
        $query = ['run' => 'first', 'from' => '/settings/libraries'];

        $html = $this->page(new Request('GET', '/setup', $query));

        self::assertStringContainsString('<nav id="setup-rail" class="setup-rail" aria-label="Setup steps" data-live-morph hx-get="/setup/live?step=summary&amp;part=rail&amp;run=first&amp;from=%2Fsettings%2Flibraries" hx-target="this" hx-disinherit="hx-target" hx-trigger="scan-state-changed from:body, setup-stream-open from:body" hx-swap="outerHTML">', $html);
        self::assertStringContainsString('<div id="setup-summary" class="setup-stack" data-live-morph hx-get="/setup/live?step=summary&amp;part=summary&amp;run=first&amp;from=%2Fsettings%2Flibraries" hx-target="this" hx-disinherit="hx-target" hx-trigger="scan-state-changed from:body, setup-stream-open from:body" hx-swap="outerHTML">', $html);

        $this->db->exec("UPDATE jobs SET status = 'canceled', finished_at = datetime('now') WHERE id = " . $job);
        $live = static fn(string $part): Request => new Request('GET', '/setup/live', ['step' => 'summary', 'part' => $part] + $query);

        self::assertSame(200, $this->service(SetupController::class)->live($live('rail'))->getStatusCode());
        $rail = $this->realRenderer->render('partials/setup/rail.php', Cast::toStringKeyedArray($this->rendered['partials/setup/rail.php']));
        self::assertStringStartsWith('<nav id="setup-rail" class="setup-rail"', ltrim($rail));
        self::assertStringNotContainsString('Scanning, 12%', $rail);
        self::assertStringContainsString('href="/setup/libraries?run=first&amp;from=%2Fsettings%2Flibraries"', $rail);

        self::assertSame(200, $this->service(SetupController::class)->live($live('summary'))->getStatusCode());
        $summary = $this->realRenderer->render('partials/setup/summary.php', Cast::toStringKeyedArray($this->rendered['partials/setup/summary.php']));
        self::assertStringStartsWith('<div id="setup-summary" class="setup-stack"', ltrim($summary));
        self::assertStringContainsString('Setup Is Done for Now', $summary);
        self::assertStringNotContainsString('The first scan is running.', $summary);

        self::assertSame(404, $this->service(SetupController::class)->live(new Request('GET', '/setup/live', ['step' => 'summary', 'part' => 'other']))->getStatusCode());
    }

    /** A scan of folders that had their first scan says nothing about the ones that did not. */
    public function testAScanOfOtherFoldersIsNotTheFirstScan(): void
    {
        $this->seedLibrary('tv', 'TV Shows', ['/srv/tv', '/srv/tv-hq']);
        $this->seedLibrary('old', 'Old', ['/srv/old'], scanned: true);
        StoredRuns::open($this->db);
        $this->db->exec("INSERT INTO stored_runs (task_key, status, percent, target_paths_json) VALUES ('" . $this->service(TaskRegistry::class)->scanKeyFor('scan') . "', 'running', 40, '[\"/srv/old\"]')");
        $first = new Request('GET', '/setup', ['run' => 'first']);

        self::assertStringNotContainsString('The first scan is running.', $this->page($first));
        self::assertSame('1 of 3 folders scanned', $this->rail($first)['first-scan']);

        $this->db->exec("UPDATE job_inputs SET target_paths_json = '[\"/srv/tv/Show\"]'");
        self::assertSame('Scanning, 40%', $this->rail($first)['first-scan']);
    }

    /** A remembered kind or range narrows the plain page, so the line never links to it. */
    public function testTheFirstScanLineOpensEveryRunWhileItHasNoScan(): void
    {
        self::assertSame(self::EVERY_RUN, $this->firstScanUrl(), 'no library');
        $this->seedLibrary('tv', 'TV Shows', ['/srv/tv']);
        self::assertSame(self::EVERY_RUN, $this->firstScanUrl(), 'never scanned');
        $this->seedRun('force-populate-servarr', 'failed');
        self::assertSame(self::EVERY_RUN, $this->firstScanUrl(), 'a run that walks no files is no first scan');
        $this->seedRun('scan', 'completed', ['/srv/tv/Show']);
        self::assertSame(self::EVERY_RUN, $this->firstScanUrl(), 'a scan of one title finishes no first scan');
        $this->seedRun('scan', 'completed', ['/srv/other']);
        self::assertSame(self::EVERY_RUN, $this->firstScanUrl(), 'a scan of another folder');
        $this->seedRun('scan', 'completed', [], '2020-01-01 10:00:00', '2020-01-01 11:00:00');
        self::assertSame(self::EVERY_RUN, $this->firstScanUrl(), 'a scan from before the folder was added');
    }

    /**
     * A first scan that waits for its start time has no card anywhere, but it still runs, so Setup
     * still finds it and queues no second one: what this reads is unchanged.
     */
    public function testAFirstScanThatWaitsForItsStartTimeIsStillTheFirstScan(): void
    {
        $this->seedLibrary('tv', 'TV Shows', ['/srv/tv']);
        $waiting = $this->seedRun('scan', 'queued', ['/srv/tv']);
        $this->db->exec("UPDATE jobs SET not_before = datetime('now', '+1 hour') WHERE id = " . $waiting);

        self::assertSame($waiting, $this->service(FirstScanRuns::class)->active()?->id);
    }

    public function testTheFirstScanLineOpensTheScanAtWork(): void
    {
        $this->seedLibrary('tv', 'TV Shows', ['/srv/tv']);
        $this->seedRun('scan', 'failed', ['/srv/tv']);
        $first = $this->seedRun('scan', 'running', ['/srv/tv']);
        $this->seedRun('scan', 'queued', ['/srv/tv']);
        self::assertSame('/tasks?job=' . $first, $this->firstScanUrl(), 'the one at work, not the one that waits');

        $this->seedRun('force-populate-servarr', 'running', percent: 90);
        self::assertSame('/tasks?job=' . $first, $this->firstScanUrl(), 'a run that walks no files is no first scan');

        $further = $this->seedRun('scan-and-update', 'running', [], percent: 40);
        self::assertSame('/tasks?job=' . $further, $this->firstScanUrl(), 'the one whose percentage the line shows');
        self::assertStringContainsString('href="/tasks?job=' . $further . '">Tasks ', $this->page(new Request('GET', '/setup')));
    }

    /** @param string $status How the scan ended. */
    #[TestWith(['failed'])]
    #[TestWith(['canceled'])]
    #[TestWith(['completed'])]
    public function testTheFirstScanLineOpensTheScanThatDidNotFinishIt(string $status): void
    {
        $this->seedLibrary('tv', 'TV Shows', ['/srv/tv']);
        $this->seedLibrary('old', 'Old', ['/srv/old'], scanned: true);
        $this->seedRun('scan', 'failed', ['/srv/tv']);
        $last = $this->seedRun('scan', $status, ['/srv/tv']);
        $this->seedRun('scan', 'completed', ['/srv/old']);

        self::assertSame('/tasks?job=' . $last, $this->firstScanUrl());
    }

    /** Later scans of the same folder are not the first one. */
    public function testTheFirstScanLineOpensTheScanThatFinishedIt(): void
    {
        $this->seedLibrary('old', 'Old', ['/srv/old'], scanned: true);
        self::assertSame(self::EVERY_RUN, $this->firstScanUrl(), 'its run is gone');

        $this->seedRun('scan', 'failed', ['/srv/old'], '2026-11-20 08:00:00', '2026-11-20 08:10:00');
        $first = $this->seedRun('scan', 'completed', ['/srv'], '2026-11-20 09:00:00', '2026-11-20 10:00:00');
        $this->seedRun('scan', 'completed', ['/srv/other'], '2026-11-20 09:30:00', '2026-11-20 10:30:00');
        $this->seedRun('scan', 'failed', ['/srv/old'], '2026-11-21 09:00:00', '2026-11-21 10:00:00');

        self::assertSame('/tasks?job=' . $first, $this->firstScanUrl());
    }

    /** Where the checklist's First Scan line leads. */
    private function firstScanUrl(): string
    {
        foreach ($this->service(SetupChecklist::class)->lines() as $line) {
            if ($line->name === 'First Scan') {
                return $line->destinationUrl();
            }
        }
        self::fail('The checklist has no First Scan line.');
    }

    /**
     * Seeds a run of the scan task with `$preset`, now unless it ended earlier.
     *
     * @param list<string> $targets
     */
    private function seedRun(string $preset, string $status, array $targets = [], ?string $startedAt = null, ?string $finishedAt = null, int $percent = 0): int
    {
        $ended = !in_array($status, ['running', 'queued'], true);
        $startedAt ??= gmdate('Y-m-d H:i:s');
        StoredRuns::open($this->db);
        $stmt = $this->db->prepare('INSERT INTO stored_runs (task_key, status, percent, target_paths_json, created_at, started_at, finished_at) VALUES (:key, :status, :percent, :targets, :started, :started, :finished)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':key', $this->service(TaskRegistry::class)->scanKeyFor($preset), SQLITE3_TEXT);
        $stmt->bindValue(':status', $status, SQLITE3_TEXT);
        $stmt->bindValue(':percent', $percent, SQLITE3_INTEGER);
        $stmt->bindValue(':targets', json_encode($targets, JSON_THROW_ON_ERROR), SQLITE3_TEXT);
        $stmt->bindValue(':started', $startedAt, SQLITE3_TEXT);
        $stmt->bindValue(':finished', $ended ? ($finishedAt ?? $startedAt) : null, $ended ? SQLITE3_TEXT : SQLITE3_NULL);
        $stmt->execute();

        return (int) $this->db->querySingle('SELECT MAX(id) FROM jobs');
    }

    /**
     * Each rail entry's second line, by place.
     *
     * @return array<string, string>
     */
    private function rail(Request $request): array
    {
        $html = $this->page($request);
        self::assertGreaterThan(0, preg_match_all('~<a class="setup-rail__step[^"]*" href="/setup/?([a-z-]*)[^"]*".*?<span class="setup-rail__state"[^>]*>([^<]*)</span>~s', $html, $found));

        return array_combine(array_map(static fn(string $place): string => $place === '' ? 'summary' : $place, $found[1]), $found[2]);
    }

    /** Renders the setup page for `$request` and returns its body as the visitor reads it. */
    private function page(Request $request): string
    {
        $response = $this->service(SetupController::class)->show($request);
        self::assertSame(200, $response->getStatusCode());

        return $this->realRenderer->render('pages/setup/page.php', Cast::toStringKeyedArray($this->rendered['pages/setup/page.php']));
    }

    /** Builds the scan service around `$handler`, so a launch reaches it and spawns no worker. */
    private function useTaskHandler(TaskHandler $handler): void
    {
        $this->replace(LibraryScanService::class, new LibraryScanService(
            $this->service(LibraryRepository::class),
            $this->service(LibraryAffinityRefresh::class),
            $handler,
            $this->service(ResultHandler::class),
            $this->service(LoggerInterface::class),
            $this->service(TaskRegistry::class),
        ));
    }

    /** A Plex whose `/data` is this machine's `/srv`, and a Jellyfin that names `/srv` itself. */
    private function connect(): void
    {
        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [
                ['id' => 'plex', 'name' => 'Plex', 'type' => 'plex', 'enabled' => true, 'address' => 'plex.invalid', 'port' => 32400,
                    'ssl' => false, 'base_url' => '', 'api_key' => 'key', 'path_mappings' => [['remote' => '/data', 'local' => '/srv']]],
                ['id' => 'jellyfin', 'name' => 'Jellyfin', 'type' => 'jellyfin', 'enabled' => true, 'address' => 'jellyfin.invalid',
                    'port' => 8096, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
            ];

            return $document;
        });
    }

    /** @param array<string, list<LibraryFileCount>> $byType each type's libraries as its server reports them */
    private function counters(array $byType): void
    {
        $counters = [];
        foreach ($byType as $type => $libraries) {
            $counters[$type] = new class ($type, $libraries, $this->asked) implements ConnectionLibraryFileCounts {
                /**
                 * @param list<LibraryFileCount> $libraries
                 * @param \ArrayObject<int, string> $asked
                 */
                public function __construct(private readonly string $type, private readonly array $libraries, private readonly \ArrayObject $asked) {}

                public function types(): array
                {
                    return [$this->type];
                }

                public function count(Connection $connection, \Closure $wanted): Result
                {
                    $this->asked[] = $connection->name;

                    return Result::successWithArray(array_values(array_filter($this->libraries, static fn(LibraryFileCount $library): bool => $wanted($library->folders))));
                }
            };
        }
        $this->replace(ConnectionLibraryFileCountsRegistry::class, new ConnectionLibraryFileCountsRegistry($counters));
    }

    /** @param list<string> $paths */
    private function seedLibrary(string $key, string $name, array $paths, bool $scanned = false): void
    {
        $stmt = $this->db->prepare("INSERT INTO libraries (config_key, name, kind) VALUES (:key, :name, 'library')");
        self::assertNotFalse($stmt);
        $stmt->bindValue(':key', $key, SQLITE3_TEXT);
        $stmt->bindValue(':name', $name, SQLITE3_TEXT);
        $stmt->execute();
        $libraryId = $this->db->lastInsertRowID();
        foreach ($paths as $path) {
            $pathStmt = $this->db->prepare('INSERT INTO library_paths (library_id, path, first_scanned_at) VALUES (:id, :path, :stamp)');
            self::assertNotFalse($pathStmt);
            $pathStmt->bindValue(':id', $libraryId, SQLITE3_INTEGER);
            $pathStmt->bindValue(':path', $path, SQLITE3_TEXT);
            $pathStmt->bindValue(':stamp', $scanned ? '2026-11-20 10:00:00' : null, $scanned ? SQLITE3_TEXT : SQLITE3_NULL);
            $pathStmt->execute();
        }
    }

    /**
     * @return list<string>
     */
    private static function sorted(mixed $paths): array
    {
        $list = array_map(Cast::toString(...), is_array($paths) ? array_values($paths) : []);
        sort($list);

        return $list;
    }
}
