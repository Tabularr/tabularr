<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Core\AppVersion;
use App\Core\Http\HttpClient;
use App\Core\Lifecycle\InstallShape;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\RunningTaskInspector;
use App\Tasks\Execution\Support\DesktopNotice;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\System\InstallUpdateSystemTask;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackageManager;
use App\Updates\UpdateFeed;
use App\Updates\UpdateFeedVerifier;
use App\Updates\UpdateInstaller;
use App\Updates\UpdateManifestParser;
use App\Updates\UpdateRoute;
use App\Updates\UpdateService;
use App\Updates\UpdateSettings;
use App\Updates\UpdateSigningKeys;
use App\Updates\UpdateStateRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Updates\ThrowawaySigningKey;

/**
 * The task that ends by launching a program which kills the process running it.
 *
 * Everything asserted here is about *ordering and refusals*, because that is all this task
 * really is: the download and the hash live in {@see UpdateInstaller} (and are covered in
 * `Tests\Unit\Updates\UpdateInstallerTest`), and the feed re-read lives in
 * {@see UpdateService}. What is left, and what nothing else can check, is whether this task
 * refuses in the right order and writes its closing state before the machine is taken away
 * from it.
 *
 * The context carries the task's key so the busy-check can exclude
 * this very job from the running-task census without restating the literal.
 */
#[AllowMockObjectsWithoutExpectations]
final class InstallUpdateSystemTaskTest extends TestCase
{
    /** @var MockObject&UpdateInstaller */
    private UpdateInstaller $installer;
    /** @var Stub&TaskQueueRepository */
    private TaskQueueRepository $taskQueue;
    /** @var Stub&HttpClient */
    private HttpClient $httpClient;
    /** @var Stub&Config */
    private Config $config;

    /**
 * {@see UpdateService} is REAL here, standing on doubled leaves.
 *
 * It is `final`, and un-finalling a class so a test can double it would be paying in
 * production design for a convenience. {@see UpdateInstaller} already carries one such
 * exemption and it needed an argument. It is not needed twice: the service's own
 * collaborators (the socket, config, the settings rows) are all injectable, so the real
 * `releaseToApply()` runs and the test scripts the *feed* instead of the answer. That is
 * the better seam anyway. "the feed offers 9.9.9" is a fact about the world, where "the
 * service returns a NoOp Result" is a fact about an implementation.
 */
    private string $feedVersion = '9.9.9-beta';
    private bool $feedReachable = true;
    private bool $feedIsSigned = true;
    private ThrowawaySigningKey $key;

    /** @var Result<null> what the Setup the launch starts answers */
    private Result $setupOutcome;

    /** How the doubled installer says this installation installs a release. */
    private UpdateRoute $route = UpdateRoute::WindowsSetup;

    /** The pid the task waited for, null when it waited for none. */
    private ?int $awaitedPid = -1;

    /** The launcher's install-mode variable, restored between tests. */
    private string|false $originalInstallShape = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalInstallShape = getenv(InstallShape::ENV);
        $this->key = new ThrowawaySigningKey();
        $this->installer = $this->createMock(UpdateInstaller::class);
        $this->taskQueue = self::createStub(TaskQueueRepository::class);
        $this->httpClient = self::createStub(HttpClient::class);
        $this->config = self::createStub(Config::class);

        $this->config->method('fileSettingString')->willReturnCallback(
            static fn(string $key): string => $key === 'updates.feed_url' ? 'https://example.test/updates.json' : '',
        );
        $this->config->method('settingString')->willReturn('');

        $this->httpClient->method('getToStream')->willReturnCallback(
            /** @return array<string, mixed> */
            function (string $url, mixed $sink): array {
                self::assertIsResource($sink);
                fwrite($sink, $this->feedIsSigned ? ThrowawaySigningKey::feed($this->manifest(), '2026-12-01T10:00:00Z', [$this->key]) : $this->manifest());

                return [
                    'ok'           => $this->feedReachable,
                    'status'       => $this->feedReachable ? 200 : 0,
                    'body'         => '',
                    'error'        => $this->feedReachable ? null : 'connection refused',
                    'errno'        => $this->feedReachable ? CURLE_OK : CURLE_COULDNT_CONNECT,
                    'content_type' => 'application/json',
                ];
            },
        );

        // The common case: Windows, and only this job running.
        $this->installer->method('isSupportedOnThisPlatform')->willReturn(true);
        $this->installer->method('route')->willReturnCallback(fn(): UpdateRoute => $this->route);
        $this->setupOutcome = Result::success('Setup found nothing to refuse.');
        $this->installer->method('awaitOutcome')->willReturnCallback(function (?int $pid): Result {
            $this->awaitedPid = $pid;

            return $this->setupOutcome;
        });
        $this->runningTasks([TaskKeys::of(InstallUpdateSystemTask::class) => 1]);
    }

    protected function tearDown(): void
    {
        if (is_string($this->originalInstallShape)) {
            putenv(InstallShape::ENV . '=' . $this->originalInstallShape);
        } else {
            putenv(InstallShape::ENV);
        }

        parent::tearDown();
    }

    // The user-session install, which finishes one step early

    /**
 * Downloading and verifying, then handing the file over, is a SUCCESS.
 *
 * That mode's task runs unelevated so it can see the user's mapped drives, and Windows
 * refuses to start an elevation-requiring installer from an unelevated process. The last
 * step is therefore the user's, by design. And a red task would be reporting a failure
 * that is really a documented property of the install mode, on a machine where the 45 MB
 * download and the hash check both did exactly what they promised. Same reasoning as the
 * already-current branch.
 */
    public function testAServiceNobodyAtTheTrayCanStartStopsAfterVerifyingAndSaysWhere(): void
    {
        putenv(InstallShape::ENV . '=service');
        $this->installer->method('handOffReason')->willReturn('This installation runs as a Windows service under a service account of Windows, which is not an administrator');
        $this->nobodyAtTheTray();
        $this->installer->method('download')->willReturn(
            Result::successWithString('C:\\staged\\Tabularr-9.9.9-beta-setup.exe', 'ok'),
        );
        $this->installer->expects(self::never())->method('launch');

        $result = $this->runTask();

        self::assertSame(ResultStatus::Success, $result->getStatus(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(TaskOutcome::class, $outcome);
        // The path is the whole deliverable: it is the only record of where the file went.
        self::assertStringContainsString(
            'C:\\staged\\Tabularr-9.9.9-beta-setup.exe',
            $outcome->terminalMessage(),
        );
    }

    /**
 * And the file survives.
 *
 * Everywhere else the installer has just been handed to Windows and the staged copy is
 * disposable; here it IS the thing the user was told to go and run. Pruning it would
 * delete the deliverable and leave the closing sentence pointing at nothing.
 */
    public function testTheHandedOverInstallerIsNotPrunedFromUnderTheUser(): void
    {
        putenv(InstallShape::ENV . '=service');
        $this->installer->method('handOffReason')->willReturn('This installation runs as a Windows service under a service account of Windows, which is not an administrator');
        $this->nobodyAtTheTray();
        $this->installer->method('download')->willReturn(Result::successWithString('C:\\staged\\setup.exe', 'ok'));
        $this->installer->expects(self::never())->method('pruneStaging');

        self::assertFalse($this->runTask()->isFailure());
    }

    /**
 * The regression guard: an install advertising no mode still launches.
 *
 * Every service install predating the mode choice exports nothing, and treating unknown
 * as "cannot elevate" would silently end self-updates on all of them.
 */
    public function testAnInstallAdvertisingNoModeStillLaunchesTheInstaller(): void
    {
        putenv(InstallShape::ENV);
        $this->installer->method('download')->willReturn(Result::successWithString('C:\\staged\\setup.exe', 'ok'));
        $this->installer->expects(self::once())->method('launch')
            ->willReturn(Result::successWithInt(4242, 'spawned'));

        self::assertFalse($this->runTask()->isFailure());
    }

    // A Windows service whose account is not an administrator

    /** The tray icon of a signed-in person starts the checked Setup, and the run waits for its outcome as it does for its own. */
    public function testAServiceThatCannotStartSetupAsksTheTrayAndWaitsForTheOutcome(): void
    {
        putenv(InstallShape::ENV . '=service');
        $this->installer->method('handOffReason')->willReturn('This installation runs as a Windows service under a service account of Windows, which is not an administrator');
        $this->installer->method('download')->willReturn(Result::successWithString('C:\\staged\\setup.exe', 'ok'));
        $this->installer->expects(self::once())->method('askTheTray')
            ->with('9.9.9-beta', 'beta', 'https://example.test/updates.json', 'C:\\staged\\setup.exe')
            ->willReturn(Result::successWithString(str_repeat('ab', 16), 'asked'));
        $this->installer->method('awaitTray')->willReturn(['started' => 'PC\\alex', 'lines' => []]);
        $this->installer->expects(self::never())->method('launch');
        $this->installer->expects(self::never())->method('withdrawTrayRequest');

        $outcome = $this->runTask()->getValue();

        self::assertInstanceOf(TaskOutcome::class, $outcome);
        self::assertStringStartsWith('PC\\alex allowed the update at the Tabularr tray icon. Tabularr 9.9.9-beta is being installed over ', $outcome->terminalMessage());
        self::assertNull($this->awaitedPid, 'The outcome of a Setup the tray started is read without a process to watch.');
    }

    /** Every answer is told with the checked file, and the request is taken away from the trays. */
    public function testWhenNobodyAtTheTrayStartsSetupEveryAnswerIsToldWithTheFile(): void
    {
        putenv(InstallShape::ENV . '=service');
        $this->installer->method('handOffReason')->willReturn('This installation runs as a Windows service under a service account of Windows, which is not an administrator');
        $this->installer->method('download')->willReturn(Result::successWithString('C:\\staged\\setup.exe', 'ok'));
        $this->installer->method('askTheTray')->willReturn(Result::successWithString(str_repeat('ab', 16), 'asked'));
        $this->installer->method('awaitTray')->willReturn(['started' => '', 'lines' => ['alex did not allow the installer when Windows asked.']]);
        $this->installer->expects(self::once())->method('withdrawTrayRequest')->with(str_repeat('ab', 16));

        $outcome = $this->runTask()->getValue();

        self::assertInstanceOf(TaskOutcome::class, $outcome);
        self::assertSame(
            'Downloaded and verified 9.9.9-beta. This installation runs as a Windows service under a service account of Windows, which is not an administrator,'
            . ' so it cannot start an installer that needs administrator rights itself. alex did not allow the installer when Windows asked.'
            . ' Run it yourself from C:\\staged\\setup.exe',
            $outcome->terminalMessage(),
        );
    }

    /** The tray starts Setup as soon as its person answers Yes, so it is not asked while a task runs. */
    public function testTheTrayIsNotAskedWhileAnotherTaskIsRunning(): void
    {
        putenv(InstallShape::ENV . '=service');
        $this->runningTasks([TaskKeys::of(InstallUpdateSystemTask::class) => 1, TaskKeys::scan('scan') => 1]);
        $this->installer->method('handOffReason')->willReturn('This installation runs as a Windows service under a service account of Windows, which is not an administrator');
        $this->installer->method('download')->willReturn(Result::successWithString('C:\\staged\\setup.exe', 'ok'));
        $this->installer->expects(self::never())->method('askTheTray');

        $outcome = $this->runTask()->getValue();

        self::assertInstanceOf(TaskOutcome::class, $outcome);
        $ending = NameMark::fromStars(' still running, so the Tabularr tray icon was not asked to start the installer. Let it finish, or stop it on the *Tasks* page, '
            . 'and choose *Install Update* again. To run the installer yourself instead, it is at C:\\staged\\setup.exe');
        self::assertSame($ending, substr($outcome->terminalMessage(), -strlen($ending)));
        self::assertStringStartsWith('Downloaded and verified ', $outcome->terminalMessage());
        self::assertStringNotContainsString('cannot start an installer', $outcome->terminalMessage());
    }

    // A Linux package and the Mac app

    /**
     * A Linux package asks its root updater for the release on its channel and downloads nothing
     * itself, because the updater reads the signed feed and checks the file on its own.
     */
    public function testALinuxPackageAsksTheRootUpdaterAndDownloadsNothing(): void
    {
        $this->route = UpdateRoute::LinuxPackage;
        $this->installer->expects(self::never())->method('download');
        $this->installer->expects(self::never())->method('launch');
        $this->installer->expects(self::once())->method('requestRootUpdate')->with(AppVersion::channelKey())
            ->willReturn(Result::successWithString('0123456789abcdef0123456789abcdef', 'asked'));
        $this->installer->expects(self::once())->method('awaitRootUpdate')->with('0123456789abcdef0123456789abcdef')
            ->willReturn(Result::successWithString('9.9.9-beta', 'checked'));

        $result = $this->runTask();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(TaskOutcome::class, $outcome);
        self::assertSame(
            "Tabularr's updater checked the package. " . 'Tabularr 9.9.9-beta is being installed over ' . AppVersion::full() . ' now, and Tabularr comes back by itself. Reload a page that is open in a browser once it is back.',
            $outcome->terminalMessage(),
        );
        self::assertSame(['desktop_notice' => true, 'notice_title' => 'Tabularr is updating'], DesktopNotice::extra('manual', $outcome), 'The update has only begun when the run ends.');
    }

    /** What the root updater refused is the run's failure, in its own words. */
    public function testALinuxRootUpdaterRefusalIsTheRunsFailure(): void
    {
        $this->route = UpdateRoute::LinuxPackage;
        $this->installer->method('requestRootUpdate')->willReturn(Result::successWithString('0123456789abcdef0123456789abcdef', 'asked'));
        $this->installer->method('awaitRootUpdate')->willReturn(Result::commandFailure('The update feed was refused.'));

        $result = $this->runTask();

        self::assertTrue($result->isFailure());
        self::assertSame('The update feed was refused.', $result->getMessage());
    }

    /** A Linux package replaces the program files the running tasks execute from, so it waits for them as Windows does. */
    public function testALinuxPackageRefusesWhileAnotherTaskIsRunning(): void
    {
        $this->runningTasks([TaskKeys::of(InstallUpdateSystemTask::class) => 1, TaskKeys::scan('scan') => 1]);
        $this->route = UpdateRoute::LinuxPackage;
        $this->installer->expects(self::never())->method('requestRootUpdate');

        self::assertTrue($this->runTask()->isFailure());
    }

    /** The Mac app downloads the release's disk image and starts its replacement with the version the feed names. */
    public function testTheMacAppDownloadsTheDiskImageAndStartsItsReplacement(): void
    {
        $this->route = UpdateRoute::MacApp;
        $this->installer->expects(self::once())->method('download')
            ->with(self::anything(), self::callback(static fn(\App\Updates\ReleaseArtifact $file): bool => $file->url === 'https://example.test/Tabularr.dmg'))
            ->willReturn(Result::successWithString('/staged/Tabularr-9.9.9-beta.dmg', 'ok'));
        $this->installer->expects(self::once())->method('launch')->with('/staged/Tabularr-9.9.9-beta.dmg', '9.9.9-beta')
            ->willReturn(Result::successWithInt(4242, 'spawned'));

        $result = $this->runTask();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(4242, $this->awaitedPid);
    }

    /**
     * A second Install Update, pressed while the first ran, runs in the old server once the first
     * has put the new app in its place, because the old server stops only when the new one answers.
     * It installs nothing again, which would close the window the first one opened.
     */
    public function testAReleaseThatIsInItsPlaceAlreadyIsNotInstalledAgain(): void
    {
        $this->route = UpdateRoute::MacApp;
        $this->installer->method('installedAlready')->willReturnCallback(static fn(\App\Updates\Release $release): bool => $release->version === '9.9.9-beta');
        $this->installer->expects(self::never())->method('download');
        $this->installer->expects(self::never())->method('launch');
        $events = [];

        $result = $this->task()->execute($this->context(), $this->recordingReporter($events));

        $message = 'Tabularr 9.9.9-beta is installed already and starts in a moment, so it was not installed again.';
        self::assertSame([ResultStatus::Success, $message], [$result->getStatus(), $result->getMessage()]);
        self::assertSame(['running', 100, $message, null, 'info'], end($events));
    }

    /**
     * A second Install Update of a newer release than the one the update script still installs runs
     * in the old server too, which the script is about to stop. It queues Install Update again for
     * after the new app has started, whose server installs the newer release.
     */
    public function testANewerReleaseIsInstalledOnceTheReleaseUnderwayHasStarted(): void
    {
        $this->route = UpdateRoute::MacApp;
        $this->installer->method('updateUnderway')->willReturn('9.9.8-beta');
        $this->installer->expects(self::never())->method('download');
        $this->installer->expects(self::never())->method('launch');
        $tasks = $this->createMock(\App\Tasks\Execution\TaskHandler::class);
        $tasks->expects(self::once())->method('launchDelayed')
            ->with(['task_key' => TaskKeys::of(InstallUpdateSystemTask::class), 'trigger_source' => 'manual'], InstallUpdateSystemTask::AFTER_THE_UPDATE_SECONDS)
            ->willReturn(Result::successWithArray(['job_id' => 2], 'queued'));
        $events = [];

        $result = $this->task(taskHandler: $tasks)->execute($this->context(), $this->recordingReporter($events));

        $message = NameMark::fromStars('Tabularr 9.9.8-beta is being installed, so *Install Update* runs again in a minute and installs 9.9.9-beta once Tabularr has started on 9.9.8-beta.');
        self::assertSame([ResultStatus::Success, $message], [$result->getStatus(), $result->getMessage()]);
        self::assertSame(['running', 100, $message, null, 'info'], end($events));
    }

    /**
     * The run queued again starts only after the Mac app's update script has put the new app in its
     * place, because a run that starts in the old server finds the update still underway and queues
     * itself again. The script waits its grace period and then up to one second per round for the
     * window to close before it swaps the apps, and the new server starts after that, so the wait is
     * longer than those two together.
     */
    public function testTheRunQueuedAgainWaitsLongerThanTheUpdateScriptTakesToSwapTheApps(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 4) . '/deploy/macos/update-app.sh');
        if (preg_match('/GRACE_SECONDS="\$\{TABULARR_UPDATE_GRACE_SECONDS:-(\d+)\}"/', $script, $grace) !== 1) {
            self::fail('update-app.sh no longer sets its grace period as this test reads it.');
        }
        if (preg_match('/for _ in ([\d ]+); do\n\s*\[ -n "\$\(window_processes\)" \] \|\| break/', $script, $rounds) !== 1) {
            self::fail('update-app.sh no longer waits for the window as this test reads it.');
        }
        $beforeTheSwap = (int) $grace[1] + count(explode(' ', trim($rounds[1])));

        self::assertGreaterThan($beforeTheSwap, InstallUpdateSystemTask::AFTER_THE_UPDATE_SECONDS);
    }

    /** A run that cannot queue Install Update again asks the person to choose it again. */
    public function testANewerReleaseThatCannotBeQueuedAgainIsLeftToThePerson(): void
    {
        $this->route = UpdateRoute::MacApp;
        $this->installer->method('updateUnderway')->willReturn('9.9.8-beta');
        $this->installer->expects(self::never())->method('launch');
        $tasks = self::createStub(\App\Tasks\Execution\TaskHandler::class);
        $tasks->method('launchDelayed')->willReturn(Result::databaseFailure('The database is locked.'));

        $result = $this->task(taskHandler: $tasks)->execute($this->context(), self::createStub(TaskProgressReporter::class));

        self::assertSame(
            [ResultStatus::Success, NameMark::fromStars('Tabularr 9.9.8-beta is being installed, so 9.9.9-beta was not installed. Choose *Install Update* again once Tabularr has started on 9.9.8-beta.')],
            [$result->getStatus(), $result->getMessage()],
        );
    }

    // Refusals

    public function testANonWindowsInstallRefusesBeforeAnythingElse(): void
    {
        $installer = $this->createMock(UpdateInstaller::class);
        $installer->method('isSupportedOnThisPlatform')->willReturn(false);
        $installer->method('unsupportedPlatformFailure')
            ->willReturn(Result::invalidArgumentFailure('Windows only.')->withCategory('UpdateInstaller'));
        $installer->expects(self::never())->method('download');
        $this->installer = $installer;

        $result = $this->runTask();

        self::assertTrue($result->isFailure());
    }

    /**
 * Already current is a *success*, not a red task.
 *
 * The alternative is a failed job on a machine where nothing is wrong. Which is how a
 * task list becomes something nobody reads.
 */
    public function testAlreadyBeingCurrentIsReportedAsSuccessAndDownloadsNothing(): void
    {
        // The feed offers exactly what is already installed.
        $this->feedVersion = AppVersion::full();
        $this->installer->expects(self::never())->method('download');

        $result = $this->runTask();

        self::assertFalse($result->isFailure());
        self::assertInstanceOf(TaskOutcome::class, $result->getValue());
    }

    /**
 * The pre-flight this class exists for.
 *
 * The task worker is a separate, detached process: setup.exe stops the *service*, which
 * does not touch a worker still executing from the program files Inno is replacing.
 * Windows then defers the replacement to a reboot that `/NORESTART` never asks for, and
 * the install "succeeds" onto a tree that is half old and half new.
 */
    public function testItRefusesWhileAnotherTaskIsRunning(): void
    {
        $this->runningTasks([TaskKeys::of(InstallUpdateSystemTask::class) => 1, TaskKeys::scan('scan') => 1]);
        $this->installer->expects(self::never())->method('download');

        $result = $this->runTask();

        self::assertTrue($result->isFailure());
        $ending = NameMark::fromStars('still running, so the update was not started. Let it finish, or stop it on the *Tasks* page, and choose *Install Update* again.');
        self::assertSame($ending, substr($result->getMessage(), -strlen($ending)));
    }

    /**
     * A task that starts while the installer downloads is in the way as much as one that ran before,
     * so the tasks are read again just before Setup starts, and Setup does not start.
     */
    public function testATaskThatStartsDuringTheDownloadKeepsSetupFromStarting(): void
    {
        putenv(InstallShape::ENV);
        $running = [TaskKeys::of(InstallUpdateSystemTask::class) => 1];
        $this->taskQueue = self::createStub(TaskQueueRepository::class);
        $this->taskQueue->method('summarizeRunningByTaskKey')->willReturnCallback(
            static function () use (&$running): Result {
                return Result::successWithArray($running, 'running counts');
            },
        );
        $this->installer->method('download')->willReturnCallback(static function () use (&$running): Result {
            $running[TaskKeys::scan('scan')] = 1;

            return Result::successWithString('C:\\staged\\setup.exe', 'ok');
        });
        $this->installer->expects(self::never())->method('launch');

        $result = $this->runTask();

        self::assertTrue($result->isFailure());
        $ending = NameMark::fromStars('still running, so the update was not started. Let it finish, or stop it on the *Tasks* page, and choose *Install Update* again.');
        self::assertSame($ending, substr($result->getMessage(), -strlen($ending)));
    }

    /**
     * A task that starts while the root updater downloads keeps it from installing too: the task
     * reads the tasks again when the updater says it checked the release, and asks it to stop.
     */
    public function testATaskThatStartsWhileTheRootUpdaterDownloadsStopsTheInstall(): void
    {
        $this->route = UpdateRoute::LinuxPackage;
        $running = [TaskKeys::of(InstallUpdateSystemTask::class) => 1];
        $this->taskQueue = self::createStub(TaskQueueRepository::class);
        $this->taskQueue->method('summarizeRunningByTaskKey')->willReturnCallback(
            static function () use (&$running): Result {
                return Result::successWithArray($running, 'running counts');
            },
        );
        $this->installer->method('requestRootUpdate')->willReturn(Result::successWithString(str_repeat('ab', 16), 'asked'));
        $this->installer->method('awaitRootUpdate')->willReturnCallback(static function () use (&$running): Result {
            $running[TaskKeys::scan('scan')] = 1;

            return Result::successWithString('9.9.9-beta', 'checked');
        });
        $this->installer->expects(self::once())->method('cancelRootUpdate')->with(str_repeat('ab', 16))
            ->willReturn(Result::success('asked to stop'));

        $result = $this->runTask();

        self::assertTrue($result->isFailure());
        $ending = NameMark::fromStars('still running, so the update was not started. Let it finish, or stop it on the *Tasks* page, and choose *Install Update* again.');
        self::assertSame($ending, substr($result->getMessage(), -strlen($ending)));
    }

    /**
 * The running task is NAMED, not counted.
 *
 * "1 task is running" sends the user to the dashboard to find out which one; the label is
 * what the dashboard would have told them, so it belongs in the refusal.
 */
    public function testTheRefusalNamesTheTaskThatIsInTheWay(): void
    {
        $this->runningTasks([TaskKeys::of(InstallUpdateSystemTask::class) => 1, TaskKeys::scan('scan') => 1]);

        $message = $this->runTask()->getMessage();

        $label = (new TaskRegistry())->get(TaskKeys::scan('scan'))?->getLabel() ?? TaskKeys::scan('scan');
        self::assertStringContainsString($label, $message);
    }

    /**
     * An install that hands Setup to its user downloads while another task runs.
     *
     * Nothing is replaced until that person runs Setup, so the download cannot leave a
     * half-updated installation, and a refusal would only send them back to press Download
     * again later.
     */
    public function testAServiceThatCannotStartSetupDownloadsWhileAnotherTaskIsRunning(): void
    {
        putenv(InstallShape::ENV . '=desktop');
        $this->runningTasks([TaskKeys::of(InstallUpdateSystemTask::class) => 1, TaskKeys::scan('scan') => 1]);
        $this->installer->method('handOffReason')->willReturn('This installation runs under your Windows account, started by Tabularr Desktop, which is deliberately not elevated');
        $this->installer->expects(self::once())->method('download')
            ->willReturn(Result::successWithString('C:\\staged\\Tabularr-9.9.9-beta-setup.exe', 'ok'));

        $result = $this->runTask();

        self::assertSame(ResultStatus::Success, $result->getStatus(), $result->getMessage());
    }

    /**
     * The downloaded file comes with the task that Setup would end.
     *
     * Setup stops every Tabularr process before it installs, the task worker included, so the tray
     * is not asked while a scan runs, and the sentence names that scan and says to choose Install
     * Update again once it is done.
     */
    public function testTheHandOffNamesTheRunningTaskThatSetupWouldEnd(): void
    {
        putenv(InstallShape::ENV . '=desktop');
        $this->runningTasks([TaskKeys::of(InstallUpdateSystemTask::class) => 1, TaskKeys::scan('scan') => 1]);
        $this->installer->method('handOffReason')->willReturn('This installation runs under your Windows account, started by Tabularr Desktop, which is deliberately not elevated');
        $this->installer->method('download')->willReturn(Result::successWithString('C:\\staged\\setup.exe', 'ok'));

        $outcome = $this->runTask()->getValue();

        self::assertInstanceOf(TaskOutcome::class, $outcome);
        $label = (new TaskRegistry())->get(TaskKeys::scan('scan'))?->getLabel() ?? TaskKeys::scan('scan');
        self::assertStringContainsString(
            $label . NameMark::fromStars(' is still running, so the Tabularr tray icon was not asked to start the installer. Let it finish, or stop it on the *Tasks* page, '
            . 'and choose *Install Update* again.'),
            $outcome->terminalMessage(),
        );
        self::assertStringNotContainsString('half-updated', $outcome->terminalMessage());
    }

    /** A hand-off with nothing else running says nothing about other tasks. */
    public function testAQuietHandOffMentionsNoRunningTask(): void
    {
        putenv(InstallShape::ENV . '=service');
        $this->installer->method('handOffReason')->willReturn('This installation runs as a Windows service under a service account of Windows, which is not an administrator');
        $this->nobodyAtTheTray();
        $this->installer->method('download')->willReturn(Result::successWithString('C:\\staged\\setup.exe', 'ok'));

        $outcome = $this->runTask()->getValue();

        self::assertInstanceOf(TaskOutcome::class, $outcome);
        self::assertStringNotContainsString('still running', $outcome->terminalMessage());
    }

    /** This job is itself a running row; counting it would refuse every update forever. */
    public function testThisJobDoesNotCountAsOtherWorkInTheWay(): void
    {
        $this->runningTasks([TaskKeys::of(InstallUpdateSystemTask::class) => 1]);
        $this->installer->method('download')->willReturn(Result::successWithString('C:\\staged\\setup.exe', 'ok'));
        $this->installer->method('launch')->willReturn(Result::successWithInt(4242, 'spawned'));

        self::assertFalse($this->runTask()->isFailure());
    }

    /**
 * A census that could not be taken is not an all-clear.
 *
 * Failing closed, because the two outcomes are "try again in a moment" and "a corrupted
 * installation".
 */
    public function testACensusFailureRefusesRatherThanAssumingTheMachineIsIdle(): void
    {
        // A fresh double: setUp() already stubbed a successful census on the old one, and
        // PHPUnit keeps the first matching stub rather than the last.
        $this->taskQueue = self::createStub(TaskQueueRepository::class);
        $this->taskQueue->method('summarizeRunningByTaskKey')
            ->willReturn(Result::databaseFailure('could not read the jobs table')->withCategory('TaskQueueRepository'));
        $this->installer->expects(self::never())->method('download');

        self::assertTrue($this->runTask()->isFailure());
    }

    public function testADownloadFailureStopsBeforeAnythingIsLaunched(): void
    {
        $this->installer->method('download')->willReturn(
            Result::unexpectedValueFailure('hash mismatch; NOTHING was run.')->withCategory('UpdateInstaller'),
        );
        $this->installer->expects(self::never())->method('launch');

        $result = $this->runTask();

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('NOTHING was run', $result->getMessage());
    }

    // The successful path, and its ordering

    /**
 * Everything after the spawn is borrowed time.
 *
 * The installer is already stopping this service, so the closing state has to be emitted
 * *before* the housekeeping. An orphaned `running` job row is the failure mode, and it is
 * one nothing can tidy up later because there is no later. Asserted as an order, not as
 * "both happened". The bug this guards against passes any test that only checks both.
 */
    public function testTheClosingStateIsWrittenBeforeTheHousekeeping(): void
    {
        $this->installer->method('download')->willReturn(Result::successWithString('C:\\staged\\setup.exe', 'ok'));
        $this->installer->method('launch')->willReturn(Result::successWithInt(4242, 'spawned'));

        /** @var list<string> $order */
        $order = [];

        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(
            static function (string $status, int $percent) use (&$order): void {
                if ($percent === 100) {
                    $order[] = 'closing-emit';
                }
            },
        );
        $this->installer->method('pruneStaging')->willReturnCallback(
            static function () use (&$order): void {
                $order[] = 'prune';
            },
        );

        $result = $this->task()->execute($this->context(), $reporter);

        self::assertFalse($result->isFailure(), $result->getMessage());
        self::assertSame(['closing-emit', 'prune'], $order);
    }

    public function testTheOutcomeTellsTheUserToExpectARestart(): void
    {
        $this->installer->method('download')->willReturn(Result::successWithString('C:\\staged\\setup.exe', 'ok'));
        $this->installer->method('launch')->willReturn(Result::successWithInt(4242, 'spawned'));

        $result = $this->runTask();

        self::assertSame(ResultStatus::Success, $result->getStatus());
        $outcome = $result->getValue();
        self::assertInstanceOf(TaskOutcome::class, $outcome);
        self::assertStringContainsString('Tabularr comes back by itself', $outcome->terminalMessage());
    }

    /** Validation returns the installer's platform refusal before reading the feed. */
    public function testValidationReportsSupportedAndUnsupportedPlatforms(): void
    {
        $supported = $this->task()->validate($this->context());
        $this->installer = $this->createMock(UpdateInstaller::class);
        $this->installer->method('isSupportedOnThisPlatform')->willReturn(false);
        $failure = Result::invalidArgumentFailure('Windows only.')->withCategory('UpdateInstaller');
        $this->installer->method('unsupportedPlatformFailure')->willReturn($failure);
        $unsupported = $this->task()->validate($this->context());
        self::assertSame([true, 'Input validated.', 'InstallUpdateSystemTask', false, $failure], [
            $supported->isSuccess(), $supported->getMessage(), $supported->getCategory(), $unsupported->isSuccess(), $unsupported,
        ]);
    }

    /** A failed release lookup reaches the monitor without an installer operation. */
    public function testFeedFailureIsTheMonitorFailure(): void
    {
        $this->feedReachable = false;
        $events = [];
        $result = $this->task()->execute($this->context(), $this->recordingReporter($events));
        $message = 'The update feed could not be reached, so the newest release is unknown.';
        self::assertSame([ResultStatus::Failure, $message, [
            ['running', 5, 'Re-reading the release feed...', null, 'info'], ['failed', 100, $message, null, 'error'],
        ]], [$result->getStatus(), $result->getMessage(), $events]);
    }

    /** A feed nobody signed downloads nothing. */
    public function testAnUnsignedFeedDownloadsNothing(): void
    {
        $this->feedIsSigned = false;
        $this->installer->expects(self::never())->method('download');
        $this->installer->expects(self::never())->method('launch');
        $events = [];

        $result = $this->task()->execute($this->context(), $this->recordingReporter($events));

        self::assertSame(
            [ResultStatus::Failure, 'The update feed is not signed, so nothing it says is used.'],
            [$result->getStatus(), $result->getMessage()],
        );
    }

    /** An unchanged version completes with the release lookup's message. */
    public function testCurrentVersionCompletesWithTheNoOpMessage(): void
    {
        $this->feedVersion = AppVersion::full();
        $events = [];
        $result = $this->task()->execute($this->context(), $this->recordingReporter($events));
        $outcome = $result->isSuccess() ? $result->getValue() : null;
        $message = AppVersion::full() . ' is already the newest release on the ' . AppVersion::channelKey() . ' channel.';
        self::assertSame([ResultStatus::Success, $message, ['completed', $message, true], [
            ['running', 5, 'Re-reading the release feed...', null, 'info'], ['running', 100, $message, null, 'info'],
        ]], [$result->getStatus(), $result->getMessage(), $outcome instanceof TaskOutcome ? [
            $outcome->terminalStatus(), $outcome->terminalMessage(), $outcome->notable(),
        ] : null, $events]);
    }

    /** A refused launch preserves the installer failure and updates the monitor. */
    public function testLaunchFailureEndsWithFailedProgress(): void
    {
        putenv(InstallShape::ENV . '=service');
        $this->installer->method('download')->willReturn(Result::successWithString('C:/scratch/setup.exe'));
        $failure = Result::commandFailure('Installer launch refused.')->withCategory('UpdateInstaller');
        $this->installer->method('launch')->willReturn($failure);
        $events = [];
        $result = $this->task()->execute($this->context(), $this->recordingReporter($events));
        self::assertSame([false, $failure, ['failed', 100, 'Installer launch refused.', null, 'error']], [$result->isSuccess(), $result, array_pop($events)]);
    }

    /** A Setup that stops itself is the task's failure, with Setup's own reason. */
    public function testASetupRefusalEndsWithItsReasonAndPrunesNothing(): void
    {
        putenv(InstallShape::ENV . '=service');
        $this->installer->method('download')->willReturn(Result::successWithString('C:/scratch/setup.exe'));
        $this->installer->method('launch')->willReturn(Result::successWithInt(4242));
        $this->installer->expects(self::never())->method('pruneStaging');
        $this->setupOutcome = Result::commandFailure('Setup did not install the update. The data folder is a link.')->withCategory('UpdateInstaller');
        $events = [];

        $result = $this->task()->execute($this->context(), $this->recordingReporter($events));

        self::assertSame(4242, $this->awaitedPid);
        self::assertSame($this->setupOutcome, $result);
        self::assertSame(['failed', 100, 'Setup did not install the update. The data folder is a link.', null, 'error'], array_pop($events));
    }

    /** Download progress reports whole percentages within the reserved slice of the bar. */
    public function testDownloadProgressSuppressesRepeatedAndRegressingPercentages(): void
    {
        putenv(InstallShape::ENV . '=service');
        $this->installer->method('download')->willReturnCallback(static function (mixed $release, mixed $artifact, callable $progress): Result {
            foreach ([[0, 0], [0, 100], [1, 100], [2, 100], [2, 100], [1, 100], [100, 100]] as [$received, $expected]) {
                $progress($received, $expected);
            }
            return Result::successWithString('C:/scratch/setup.exe');
        });
        $this->installer->method('launch')->willReturn(Result::successWithInt(4242));
        $events = [];
        $result = $this->task()->execute($this->context(), $this->recordingReporter($events));
        $outcome = $result->isSuccess() ? $result->getValue() : null;
        $summary = 'Tabularr 9.9.9-beta is being installed over ' . AppVersion::full() . ' now, and Tabularr comes back by itself. Reload a page that is open in a browser once it is back.';
        self::assertSame([ResultStatus::Success, ['completed', $summary, true], [
            ['running', 5, 'Re-reading the release feed...', null, 'info'],
            ['running', 10, 'Downloading 9.9.9-beta (45.00 MB)...', null, 'info'],
            ['running', 10, 'Downloading 9.9.9-beta - 0 B of 100 B.', null, 'debug'],
            ['running', 11, 'Downloading 9.9.9-beta - 2 B of 100 B.', null, 'debug'],
            ['running', 94, 'Downloading 9.9.9-beta - 100 B of 100 B.', null, 'debug'],
            ['running', 95, 'Verified. Starting the installer - Tabularr will restart.', null, 'info'],
            ['running', 100, $summary, null, 'info'],
        ]], [$result->getStatus(), $outcome instanceof TaskOutcome ? [
            $outcome->terminalStatus(), $outcome->terminalMessage(), $outcome->notable(),
        ] : null, $events]);
    }

    /** @param list<array{string, int, string, ?string, string}> $events */
    private function recordingReporter(array &$events): TaskProgressReporter
    {
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message, ?string $file, string $level) use (&$events): void {
            $events[] = [$status, $percent, $message, $file, $level];
        });
        return $reporter;
    }

    // Fixtures

    /** @param array<string, int> $counts task id to running workers */
    private function runningTasks(array $counts): void
    {
        $this->taskQueue = self::createStub(TaskQueueRepository::class);
        $this->taskQueue->method('summarizeRunningByTaskKey')->willReturn(
            Result::successWithArray($counts, 'running counts'),
        );
    }

    /** The document the feed will return this run. */
    private function manifest(): string
    {
        return (string) json_encode([
            'schema'   => 1,
            'channels' => [
                AppVersion::channelKey() => [
                    'version'   => $this->feedVersion,
                    'released'  => '2026-09-01',
                    'notes_url' => 'https://example.test/notes',
                    'files'     => [
                        'windows' => [
                            'url'    => 'https://example.test/setup.exe',
                            'sha256' => str_repeat('ab', 32),
                            'size'   => 47_185_920,
                        ],
                        'macos' => [
                            'url'    => 'https://example.test/Tabularr.dmg',
                            'sha256' => str_repeat('cd', 32),
                            'size'   => 52_428_800,
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testExpiredRunRefusesInstallerLaunch(): void
    {
        putenv(InstallShape::ENV);
        $clock = new \Tests\Support\Clock\SettableMonotonicClock();
        $deadline = new \App\Tasks\Execution\TaskDeadline($clock);
        $deadline->beginSystemRun(5);
        $this->installer->method('download')->willReturnCallback(static function () use ($clock): Result {
            $clock->advance(6);
            return Result::successWithString('C:\\staged\\setup.exe', 'ok');
        });
        $this->installer->expects(self::never())->method('launch');
        $percents = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent) use (&$percents): void {
            $percents[] = $percent;
        });
        $result = $this->task($deadline)->execute($this->context(), $reporter);
        self::assertNotContains(95, $percents, 'a stopped update never announces the installer');
        self::assertTrue($result->isFailure());
        self::assertSame('Stopped after 5 seconds, the time limit per run.', $result->getMessage());
    }

    public function testInstallerLaunchDisarmsTheRunDeadline(): void
    {
        putenv(InstallShape::ENV);
        $clock = new \Tests\Support\Clock\SettableMonotonicClock();
        $deadline = new \App\Tasks\Execution\TaskDeadline($clock);
        $deadline->beginSystemRun(5);
        $this->installer->method('download')->willReturn(Result::successWithString('C:\\staged\\setup.exe', 'ok'));
        $this->installer->expects(self::once())->method('launch')->willReturnCallback(static function () use ($clock, $deadline): Result {
            $clock->advance(10);
            self::assertNull($deadline->secondsLeft());
            return Result::successWithInt(4242, 'spawned');
        });
        self::assertTrue($this->task($deadline)->execute($this->context(), self::createStub(TaskProgressReporter::class))->isSuccess());
        self::assertFalse($deadline->runLimitReached());
    }

    /** No tray icon answers the request. */
    private function nobodyAtTheTray(): void
    {
        $this->installer->method('askTheTray')->willReturn(Result::successWithString(str_repeat('ab', 16), 'asked'));
        $this->installer->method('awaitTray')->willReturn(['started' => '', 'lines' => ['No one is signed in to Windows with the Tabularr tray icon running, so nobody could be asked to allow the installer.']]);
    }

    private function task(?\App\Tasks\Execution\TaskDeadline $deadline = null, ?\App\Tasks\Execution\TaskHandler $taskHandler = null): InstallUpdateSystemTask
    {
        $logger = new SpyLogger();
        $resultHandler = new ResultHandler($logger);
        $settings = new UpdateSettings($this->config);

        $appSettings = self::createStub(AppSettingsRepository::class);
        $appSettings->method('upsertRaw')->willReturn(Result::success('stored'));
        $appSettings->method('compareAndSetString')->willReturn(Result::successWithBool(true));
        $appSettings->method('getByKey')->willReturn(Result::successWithArray([]));

        $updates = new UpdateService(
            new UpdateFeed($this->httpClient, new UpdateManifestParser(), new UpdateFeedVerifier(new UpdateSigningKeys([$this->key->public])), new UpdateStateRepository($appSettings, $resultHandler), $settings, $logger, $resultHandler),
            new UpdateStateRepository($appSettings, $resultHandler),
            $settings,
            $this->installer,
            $logger,
            $resultHandler,
            new \App\Notifications\NotificationOutbox(self::createStub(\App\Notifications\NotificationTargetRepository::class)),
            new HostPackageManager(HostDistribution::Windows, 'Windows'),
        );

        // The inspector is REAL, standing on the doubled queue. The same choice made for
        // UpdateService above. Every test here stubs `summarizeRunningByTaskKey`, which is the
        // seam that matters; doubling the inspector as well would assert this task's reading
        // of a shape nothing proves the inspector produces.
        return new InstallUpdateSystemTask(
            $updates,
            $this->installer,
            new ByteFormatter(),
            $logger,
            $resultHandler,
            new RunningTaskInspector($this->taskQueue, new TaskRegistry(), $resultHandler),
            deadline: $deadline ?? new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
            taskHandler: $taskHandler,
        );
    }

    private function context(): TaskExecutionContext
    {
        return new TaskExecutionContext(1, TaskKeys::of(InstallUpdateSystemTask::class), [], [], null);
    }

    /** @return Result<TaskOutcome|null> */
    private function runTask(): Result
    {
        return $this->task()->execute($this->context(), self::createStub(TaskProgressReporter::class));
    }
}
