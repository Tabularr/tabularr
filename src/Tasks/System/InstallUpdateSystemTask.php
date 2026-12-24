<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\AppVersion;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\ReleaseFile;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\RunningTaskInspector;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskHandler;
use App\Updates\Release;
use App\Updates\UpdateInstaller;
use App\Updates\UpdateRoute;
use App\Updates\UpdateService;
use Override;

/**
 * Installs the newest release by the route this installation has: it downloads and verifies
 * the Windows installer or the Mac app's disk image and starts it, or asks a Linux package's
 * root updater, which downloads, checks, and installs the package itself.
 *
 * The last thing this task does is launch a program that stops the service this task is
 * running inside. Everything about its shape follows from that.
 *
 * The ordering matters. setup.exe, the Mac app's update script, and the root updater check
 * first, and a refusal there is this task's failure with its reason. Once it has checked, it stops the service within seconds, so
 * this process is killed mid-sentence. The final progress emit and the returned outcome
 * therefore happen as soon as Setup says it checked and before anything else. An orphaned
 * `running` job row is the failure mode here. Nothing is attempted after that except a
 * best-effort prune.
 *
 * It refuses four things.
 *
 * It refuses to run where the installation has no way to update itself, such as a container,
 * which updates by pulling an image, and the Homebrew server, which updates with brew.
 * {@see UpdateInstaller::route()} names the routes.
 *
 * It refuses to install without a fresh hash. The release is re-read from the feed at press
 * time rather than taken from the check's recorded state. See
 * {@see UpdateService::releaseToApply()} for why the hash in particular must come from a
 * live TLS response.
 *
 * It refuses to install something that is not newer. Between the check and the press the
 * app may have been upgraded another way, and running an older installer over a newer
 * install is a downgrade nobody asked for.
 *
 * It refuses to update while other work is running. See
 * {@see refuseIfOtherTasksAreRunning()}. That one is not a policy preference. It is the
 * difference between an upgrade and a half-copied installation. An install that hands Setup
 * to its user is the exception, because the download replaces nothing, so it downloads and
 * names the running tasks that Setup would end, which {@see tasksSetupWouldEnd()} words.
 *
 * A Windows service whose account is not an administrator holds no elevated token and runs in
 * no person's session, so it cannot start the installer, which needs one. It downloads and
 * checks the file and asks the Tabularr tray icon of the people signed in to Windows to start
 * it, {@see askTheTray()}. When nobody does, it stops there and calls that a success, naming
 * the verified file and why, because a red task would report a failure that is really a
 * property of the install.
 *
 * It deliberately does not verify that the app came back. Proving a restart needs a process
 * that outlives it, and the only thing in that position is the supervisor. A poll from here
 * could not tell a completed restart from a service that never came up, because this
 * process is gone either way. The job's closing sentence says the installer was launched,
 * which is the last true thing it knows.
 */
class InstallUpdateSystemTask implements ExecutableTask
{
    /** What the notification of the desktop window says in place of the task's name and "finished". */
    private const string GOES_ON_AS = AppVersion::NAME . ' is updating';

    /**
     * How long Install Update waits when it queues itself again behind a Mac app update that is
     * underway: long enough for the update script to put the new app in its place and for the new
     * server to start, which took about 20 seconds on a rented Mac. A run that starts sooner finds
     * the update still underway and queues itself again.
     */
    public const int AFTER_THE_UPDATE_SECONDS = 60;

    /**
     * @param ?TaskHandler $taskHandler Queues Install Update again behind a Mac app update that is
     *        underway. PHP-DI skips the optional parameter, so the task's definition binds it.
     */
    public function __construct(
        private readonly UpdateService       $updates,
        private readonly UpdateInstaller     $installer,
        private readonly ByteFormatter       $byteFormatter,
        private readonly LoggerInterface     $logger,
        private readonly ResultHandler       $resultHandler,
        private readonly RunningTaskInspector $runningTasks,
        private readonly TaskDeadline $deadline,
        private readonly ?TaskHandler $taskHandler = null,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        if (!$this->installer->isSupportedOnThisPlatform()) {
            return $this->installer->unsupportedPlatformFailure();
        }

        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        if (!$this->installer->isSupportedOnThisPlatform()) {
            return $this->installer->unsupportedPlatformFailure();
        }

        $reporter->emit('running', 5, 'Re-reading the release feed...', null, 'info');

        $found = $this->updates->releaseToApply();

        if ($found->getStatus() === ResultStatus::NoOp) {
            // Already current. That is a success and worth saying plainly, because the
            // alternative is a red task on a machine where nothing is wrong.
            $message = ReaderMessage::of($found);
            $reporter->emit('running', 100, $message, null, 'info');

            return Result::successWithObject(new SystemTaskOutcome($message), $message)->withCategory(LogCategory::forClass(self::class));
        }

        if ($found->isFailure()) {
            $reporter->emit('failed', 100, ReaderMessage::of($found), null, 'error');

            return $found;
        }

        // A run queued behind the one that put this release in its place runs in the old server
        // while the new one starts, and installing it again would close the window just opened.
        $offered = $found->getValue();
        if ($offered instanceof Release && $this->installer->installedAlready($offered)) {
            $message = AppVersion::NAME . ' ' . $offered->version . ' is installed already and starts in a moment, so it was not installed again.';
            $reporter->emit('running', 100, $message, null, 'info');

            return Result::successWithObject(new SystemTaskOutcome($message), $message)->withCategory(LogCategory::forClass(self::class));
        }

        // A newer release than the one the Mac app's update script still installs waits for the
        // new server, because this one stops as soon as the new app is in its place.
        $underway = $this->installer->updateUnderway();
        if ($offered instanceof Release && $underway !== null) {
            return $this->installAfter($underway, $offered, $reporter, $context);
        }

        // Deliberately after the feed re-read rather than before it. Both are refusals, and
        // when the app is already current and a scan is running, "you are already up to
        // date" is the answer the user needs. Telling them to cancel a 50-minute scan
        // first, only to say "nothing to install" when they come back, is a rotten sequence
        // to sit through.
        //
        // An install that hands Setup to its user replaces nothing here, so it downloads while
        // other tasks run and names them in its closing sentence instead.
        $handOff = $this->installer->handOffReason();
        if ($handOff === null) {
            $busy = $this->refuseIfOtherTasksAreRunning($context);
            if ($busy->isFailure()) {
                $reporter->emit('failed', 100, ReaderMessage::of($busy), null, 'error');

                return $busy;
            }
        }

        /** @var Release $release */
        $release = $found->getValue();
        $route = $this->installer->route();
        if ($route === UpdateRoute::LinuxPackage) {
            return $this->askTheRootUpdater($release, $reporter, $context);
        }
        $artifact = $release->file($route === UpdateRoute::MacApp ? ReleaseFile::MacApp : ReleaseFile::Windows);
        if ($artifact === null) {
            // releaseToApply() already excluded this. It is restated because the type says
            // the value can be null and a null dereference here would happen on someone
            // else's machine.
            $message = 'Release ' . $release->version . ' publishes no ' . ($route === UpdateRoute::MacApp ? 'disk image of the Mac app.' : 'Windows installer.');
            $reporter->emit('failed', 100, $message, null, 'error');

            return Result::unexpectedValueFailure($message)->withCategory(LogCategory::forClass(self::class));
        }

        $reporter->emit('running', 10, sprintf(
            'Downloading %s (%s)...',
            $release->version,
            $this->byteFormatter->format($artifact->bytes),
        ), null, 'info');

        $downloaded = $this->installer
            ->download($release, $artifact, $this->progressReporter($reporter, $release->version))
            ->log($this->resultHandler, __METHOD__);

        if ($downloaded->isFailure()) {
            $reporter->emit('failed', 100, ReaderMessage::of($downloaded), null, 'error');

            return $downloaded;
        }

        $installerPath = Cast::toString($downloaded->getValue());

        // A Windows service whose account is not an administrator holds no elevated token and
        // runs in no person's session, so it cannot start Setup, which needs one. It asks the
        // Tabularr tray icon of the people signed in to Windows instead, see {@see askTheTray()},
        // and keeps the checked file, with the reason, when nobody starts it.
        if ($handOff !== null) {
            return $this->askTheTray($release, $installerPath, $handOff, $reporter, $context);
        }

        $stopped = $this->deadline->runLimitFailure();
        if ($stopped !== null) {
            return $stopped;
        }

        // Read again, because a task that started during the download would still be running
        // from the program files Setup replaces.
        $busy = $this->refuseIfOtherTasksAreRunning($context);
        if ($busy->isFailure()) {
            $reporter->emit('failed', 100, ReaderMessage::of($busy), null, 'error');

            return $busy;
        }

        $reporter->writeNextLine();
        $reporter->emit('running', 95, 'Verified. Starting the installer - Tabularr will restart.', null, 'info');

        // The launch is never stopped partway, so no deadline may reach its command.
        $this->deadline->endRun();
        $launch = $this->installer->launch($installerPath, $release->version)->log($this->resultHandler, __METHOD__);
        if ($launch->isFailure()) {
            $reporter->emit('failed', 100, ReaderMessage::of($launch), null, 'error');

            return $launch;
        }

        $checked = $this->installer->awaitOutcome(Cast::toInt($launch->getValue()))->log($this->resultHandler, __METHOD__);
        if ($checked->isFailure()) {
            $reporter->emit('failed', 100, ReaderMessage::of($checked), null, 'error');

            return $checked;
        }

        // Everything below runs on borrowed time. The installer is already stopping this
        // service, so the closing state is written first and the housekeeping second.
        $summary = self::installsNow($release);
        $reporter->emit('running', 100, $summary, null, 'info');

        $this->logger->warning($summary, LogCategory::forClass(self::class));

        // Best-effort, and last. A stack of 45 MB installers in the data root is untidy,
        // and failing an update over tidiness would be absurd.
        $this->installer->pruneStaging($installerPath);

        return Result::successWithObject(new SystemTaskOutcome($summary, goesOnAs: self::GOES_ON_AS), $summary)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What is true when the run ends: the update installs, and Tabularr comes back by itself. Its own window opens or
     * reloads by itself too, and only a page in a browser keeps what the earlier version sent.
     */
    private static function installsNow(Release $release): string
    {
        return sprintf(
            '%s %s is being installed over %s now, and Tabularr comes back by itself. Reload a page that is open in a browser once it is back.',
            AppVersion::NAME,
            $release->version,
            AppVersion::full(),
        );
    }

    /**
     * Queues Install Update again for after the release underway has started, so the new server
     * installs the newer release, and says so. A run that cannot be queued asks the person to
     * choose Install Update again, and both end as a success, because nothing is wrong.
     *
     * @return Result<TaskOutcome|null>
     */
    private function installAfter(string $underway, Release $offered, TaskProgressReporter $reporter, TaskExecutionContext $context): Result
    {
        $queued = $this->taskHandler?->launchDelayed(
            ['task_key' => $context->getTaskKey(), 'trigger_source' => $context->getTriggerSource()],
            self::AFTER_THE_UPDATE_SECONDS,
        )->log($this->resultHandler, __METHOD__);
        $message = $queued !== null && $queued->isSuccess()
            ? sprintf(
                NameMark::fromStars('%s %s is being installed, so *Install Update* runs again in a minute and installs %s once %s has started on %s.'),
                AppVersion::NAME,
                $underway,
                $offered->version,
                AppVersion::NAME,
                $underway,
            )
            : sprintf(
                NameMark::fromStars('%s %s is being installed, so %s was not installed. Choose *Install Update* again once %s has started on %s.'),
                AppVersion::NAME,
                $underway,
                $offered->version,
                AppVersion::NAME,
                $underway,
            );
        $reporter->emit('running', 100, $message, null, 'info');

        return Result::successWithObject(new SystemTaskOutcome($message), $message)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Asks the tray icon of the people signed in to Windows to start the checked Setup.
     *
     * Each tray checks the file against the signed update feed itself and asks its person at
     * Windows' administrator prompt, one person at a time. When one of them answers Yes, Setup runs
     * as it does from a service that may start it, and this run waits for its outcome the same way.
     * When nobody is signed in with the tray running, nobody answers Yes, or a task is running, the
     * run succeeds with the checked file and the reason, as a download the person runs themselves,
     * and the file stays where the sentence says.
     *
     * @return Result<TaskOutcome|null>
     */
    private function askTheTray(Release $release, string $installerPath, string $handOff, TaskProgressReporter $reporter, TaskExecutionContext $context): Result
    {
        $handedOver = function (string $why) use ($release, $handOff, $installerPath, $context, $reporter): Result {
            $summary = sprintf(
                'Downloaded and verified %s. %s, so it cannot start an installer that needs administrator rights itself. %s%sRun it yourself from %s',
                $release->version,
                $handOff,
                $why === '' ? '' : $why . ' ',
                $this->tasksSetupWouldEnd($context),
                $installerPath,
            );
            $reporter->emit('running', 100, $summary, null, 'info');
            $this->logger->warning($summary, LogCategory::forClass(self::class));

            return Result::successWithObject(new SystemTaskOutcome($summary), $summary)->withCategory(LogCategory::forClass(self::class));
        };

        // The tray starts Setup as soon as its person answers Yes, so no task may run when it asks.
        $running = $this->runningTasks->runningLabels($context->getTaskKey())->log($this->resultHandler, __METHOD__);
        if ($running->isFailure()) {
            return $handedOver('');
        }
        /** @var list<string> $labels */
        $labels = $running->getValue();
        if ($labels !== []) {
            $summary = sprintf(
                NameMark::fromStars('Downloaded and verified %s. %s still running, so the Tabularr tray icon was not asked to start the installer. '
                . 'Let %s finish, or stop %s on the *Tasks* page, and choose *Install Update* again. To run the installer yourself instead, it is at %s'),
                $release->version,
                $this->runningTasks->describe($labels),
                count($labels) === 1 ? 'it' : 'them',
                count($labels) === 1 ? 'it' : 'them',
                $installerPath,
            );
            $reporter->emit('running', 100, $summary, null, 'info');
            $this->logger->warning($summary, LogCategory::forClass(self::class));

            return Result::successWithObject(new SystemTaskOutcome($summary), $summary)->withCategory(LogCategory::forClass(self::class));
        }

        $asked = $this->installer->askTheTray($release->version, $release->channel, $this->updates->feedUrl(), $installerPath)->log($this->resultHandler, __METHOD__);
        if ($asked->isFailure()) {
            return $handedOver(ReaderMessage::of($asked));
        }
        $token = Cast::toString($asked->getValue());

        // A person may take minutes to answer, and once one answers Yes, Setup runs whatever this run does.
        $this->deadline->endRun();
        $reporter->writeNextLine();
        $reporter->emit('running', 96, 'Waiting for a person signed in to Windows to allow the installer at the Tabularr tray icon...', null, 'info');
        $answer = $this->installer->awaitTray($token);
        if ($answer['started'] === '') {
            $this->installer->withdrawTrayRequest($token);

            return $handedOver(implode(' ', $answer['lines']));
        }

        $checked = $this->installer->awaitOutcome(null)->log($this->resultHandler, __METHOD__);
        if ($checked->isFailure()) {
            $reporter->emit('failed', 100, ReaderMessage::of($checked), null, 'error');

            return $checked;
        }

        $summary = sprintf('%s allowed the update at the Tabularr tray icon. ', $answer['started']) . self::installsNow($release);
        $reporter->emit('running', 100, $summary, null, 'info');
        $this->logger->warning($summary, LogCategory::forClass(self::class));

        return Result::successWithObject(new SystemTaskOutcome($summary, goesOnAs: self::GOES_ON_AS), $summary)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Asks a Linux package's root updater for the release and waits until it says it checked it.
     *
     * The updater runs as root, reads the signed feed itself, downloads and checks the package,
     * and runs the package manager, which stops this service. It trusts nothing this process
     * hands it but the channel, so nothing is downloaded here. Its `checked` comes before the
     * package manager runs, which leaves this run the seconds it needs to read the tasks again
     * and write its closing state.
     *
     * @return Result<TaskOutcome|null>
     */
    private function askTheRootUpdater(Release $release, TaskProgressReporter $reporter, TaskExecutionContext $context): Result
    {
        $stopped = $this->deadline->runLimitFailure();
        if ($stopped !== null) {
            return $stopped;
        }
        $reporter->writeNextLine();
        $reporter->emit('running', 10, sprintf("Tabularr's updater is downloading and checking %s...", $release->version), null, 'info');

        // Once asked, the updater finishes whatever this run does, so no deadline may stop the wait.
        $this->deadline->endRun();
        $asked = $this->installer->requestRootUpdate($release->channel)->log($this->resultHandler, __METHOD__);
        if ($asked->isFailure()) {
            $reporter->emit('failed', 100, ReaderMessage::of($asked), null, 'error');

            return $asked;
        }

        $token = Cast::toString($asked->getValue());
        $checked = $this->installer->awaitRootUpdate($token)->log($this->resultHandler, __METHOD__);
        if ($checked->isFailure()) {
            $reporter->emit('failed', 100, ReaderMessage::of($checked), null, 'error');

            return $checked;
        }

        // A task that started while the updater downloaded is read now, in the seconds the updater
        // waits after its checks, and the updater is asked to stop before the package manager runs.
        $busy = $this->refuseIfOtherTasksAreRunning($context);
        if ($busy->isFailure()) {
            $this->installer->cancelRootUpdate($token)->log($this->resultHandler, __METHOD__);
            $reporter->emit('failed', 100, ReaderMessage::of($busy), null, 'error');

            return $busy;
        }

        $summary = "Tabularr's updater checked the package. " . self::installsNow($release);
        $reporter->emit('running', 100, $summary, null, 'info');
        $this->logger->warning($summary, LogCategory::forClass(self::class));

        return Result::successWithObject(new SystemTaskOutcome($summary, goesOnAs: self::GOES_ON_AS), $summary)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Refuse while any other task is running.
     *
     * An update cannot share the machine with a running job. The task worker is a separate,
     * detached process. setup.exe's `PrepareToInstall` stops the service, which does not
     * touch a worker draining the queue, so while Inno is replacing the program files
     * another PHP process is still executing from them with the bundled `frankenphp.exe`
     * and its DLLs held open. Windows will not replace a file that is mapped into a running
     * process, and Inno's answer to that is to queue the replacement for the next reboot.
     * `/VERYSILENT /NORESTART` means nobody is asked and nobody reboots. The install
     * succeeds in name and leaves a tree that is half the old version and half the new one,
     * which is a far worse outcome than a refusal.
     *
     * It therefore refuses rather than waits. Waiting would mean holding the update task
     * open for however long a library scan takes, up to an hour, with no way for the user
     * to see why, and a queue that may well feed it another job in the meantime.
     *
     * It fails closed. A database error here refuses too. Not finding out whether anything
     * is running is not the same as nothing running, and the two outcomes are a retry
     * against a corrupted installation.
     *
     * One race remains. A job that starts between this check and the service stop is not
     * covered, because the scheduler could enqueue one a second later. Closing that would
     * need a queue-wide pause the engine does not have, and the window is a few seconds
     * against a check that catches every long-running job in practice. It is accepted rather
     * than papered over.
     *
     * @return Result<null>
     */
    private function refuseIfOtherTasksAreRunning(TaskExecutionContext $context): Result
    {
        // This job is itself one of the running rows, because it is executing right now.
        // Its id comes from the context rather than a literal, so this file holds no second
        // copy of the id TaskRegistry owns.
        $running = $this->runningTasks
            ->runningLabels($context->getTaskKey())
            ->log($this->resultHandler, __METHOD__);

        if ($running->isFailure()) {
            return Result::databaseFailure(
                'Could not check whether other tasks are running, so the update '
                . 'was not started. Replacing the program files while a task is executing from them '
                . 'leaves a half-updated installation. Try again in a moment.',
                LogLevel::Warning,
            )->withFailureReason(MessageAudience::Reader)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var list<string> $labels */
        $labels = $running->getValue();
        if ($labels === []) {
            return Result::success('Nothing else is running.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // The reason stays out of the message, because an update replaces the program files a
        // running task works from and would leave the installation half old and half new.
        return Result::commandFailure(sprintf(
            NameMark::fromStars('%s still running, so the update was not started. Let %s finish, or stop %s on the *Tasks* page, and choose *Install Update* again.'),
            $this->runningTasks->describe($labels),
            count($labels) === 1 ? 'it' : 'them',
            count($labels) === 1 ? 'it' : 'them',
        ), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The sentence that tells a person who runs Setup by hand which tasks it would end.
     *
     * Setup stops every Tabularr process before it installs anything, the task worker
     * included, so a scan that is still running ends with it. It is empty when nothing else
     * runs, and also when the running tasks cannot be read, because the download is done and
     * the file is safe to run either way.
     */
    private function tasksSetupWouldEnd(TaskExecutionContext $context): string
    {
        $running = $this->runningTasks
            ->runningLabels($context->getTaskKey())
            ->log($this->resultHandler, __METHOD__);
        if ($running->isFailure()) {
            return '';
        }

        /** @var list<string> $labels */
        $labels = $running->getValue();
        if ($labels === []) {
            return '';
        }

        return sprintf(
            '%s still running. Setup stops Tabularr before it installs anything, which ends every running task, '
            . NameMark::fromStars('so wait until the *Task Dashboard* page shows no running task before you run Setup. '),
            $this->runningTasks->describe($labels),
        );
    }

    /**
     * Byte counts turned into watchable progress without flooding the reporter.
     *
     * Every emit is a database write plus a Mercure publish, and cURL calls back on every
     * buffer, so this reports only when the whole-number percent of the download's slice of
     * the bar, which runs from 10 to 95, moves. A 45 MB download is a minute of silence
     * otherwise, which reads as a hang at the moment the user is most nervous about
     * what they pressed.
     *
     * @return callable(int, int): void
     */
    private function progressReporter(TaskProgressReporter $reporter, string $version): callable
    {
        $last = -1;

        return function (int $received, int $expected) use ($reporter, $version, &$last): void {
            if ($expected <= 0) {
                return;
            }

            $percent = 10 + (int) (($received / $expected) * 85);
            if ($percent <= $last) {
                return;
            }
            $last = $percent;

            $reporter->emit('running', min(94, max(10, $percent)), sprintf(
                'Downloading %s - %s of %s.',
                $version,
                $this->byteFormatter->format($received),
                $this->byteFormatter->format($expected),
            ), null, 'debug');
        };
    }
}
