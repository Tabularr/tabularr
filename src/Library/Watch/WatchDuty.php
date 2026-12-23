<?php

declare(strict_types=1);

namespace App\Library\Watch;

use App\Config\Config;
use App\Config\Model\TitleFolderException;
use App\Config\Model\TitleFolderLayout;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundDuty;
use App\Core\Files\FilePermissions;
use App\Core\Files\FolderAccessAdvice;
use App\Core\Files\PathAnswer;
use App\Core\Files\PathAnswerPoller;
use App\Core\Files\PathAnswerWait;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TrashDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\PathReachability;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Exclusions\SystemFolderNames;
use App\Library\Scanner\FollowedLinkRecord;
use App\Nfo\Scan\NfoReadingPaths;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\FirstScanHold;
use App\Tasks\Jobs\ScanFoldersOwedRepository;
use App\Tasks\Jobs\TaskQueueRepository;

/**
 * The filesystem-watch half of the background runner.
 *
 * Like its neighbor it enqueues and never executes. When files change under a watched library
 * path it fires a targeted library scan of the changed title folder through the task engine,
 * and a short-lived task-worker subprocess does the heavy work. The folders due in one pass
 * share one job, and later events fold into a still-queued watch scan rather than stacking
 * another.
 *
 * Four behaviors define it:
 *
 *  - The scope adjusts itself. The watched-path set is re-read every pass through
 *    VersionedCache, so a library-settings save in the web worker is seen, and the
 *    {@see WatchBackend} is restarted when it changes.
 *  - A depth backstop covers new directories for a backend that needs one. A backend whose
 *    {@see WatchBackend::watchesNewDirectories()} is false is re-execed periodically to pick
 *    up newly created deep subtrees, and the re-exec is skipped when the tree was quiet. Every
 *    backend today watches new folders itself, so none re-execs, and none loses the events of
 *    the seconds a restart takes to set its watches up again.
 *  - Self-inflicted events are held back. A running file-mutating task looks like a user
 *    dropping in new files, so a folder it is writing into is deferred rather than scanned
 *    underneath it. See {@see deferFoldersATaskIsWriting()}.
 *  - A file a watch scan read mid-write is scanned again. Every watch scan is followed by a
 *    look at the files its events named, because a share that never reports a write's close
 *    leaves nothing else to correct it. See {@see lookAtSettlingFiles()}.
 *
 * The duty goes dormant where a dedicated process would exit, because exiting here takes
 * scheduling down with it. A host that cannot watch, an install with no `inotify_enabled`
 * path, every watched folder missing and a reached kernel watch limit each stop the child,
 * forget the state and name a backoff while the host carries on. Every dormancy is
 * re-evaluated when the backoff elapses, so enabling monitoring on a library path starts
 * watching within a pass or two.
 *
 * A watched folder that is not on disk, or that the app cannot list and enter, leaves the
 * scope rather than reaching inotifywait, which exits at once on either. It is reported once,
 * re-checked every PRESENCE_RECHECK_SECONDS and at once when the child dies, and rejoins the
 * scope when it is usable again.
 *
 * A watched folder whose share does not answer leaves the scope the same way, with one notice
 * when it goes silent and one when it answers. Its open question is read on every pass, and
 * presence is checked the moment it answers, so a file written right after the share comes
 * back is watched. This duty never asks the filesystem about a
 * library folder from its own process before a {@see PathAnswerPoller} child has heard the
 * folder answer, because a stat on a silent hard NFS mount holds the whole background runner,
 * scheduling included, in the kernel. The scope walk runs in a child for the same reason, see
 * {@see WatchScopeCounter}. A backend that fails to start or exits within
 * QUICK_EXIT_SECONDS is retried after a backoff that doubles up to
 * DORMANT_FATAL_BACKOFF_SECONDS, whatever made it exit.
 *
 * A linked folder a scan entered is watched as an extra backend root, because neither backend
 * reports a change below a link inside a watched tree. The links come from
 * {@see FollowedLinkRecord}, re-read every PRESENCE_RECHECK_SECONDS, and each passes the same
 * presence check as a configured folder. The event mapper sees only the configured folders,
 * so an event below a link maps through its library's title depth. See
 * docs/LIBRARY_SCAN_CONTRACT.md "A linked folder is walked under one path".
 *
 * A host that cannot watch is asked again every UNSUPPORTED_RECHECK_SECONDS, because a person
 * installs the missing tool while the runner goes on, and watching then starts by itself. It is
 * logged once and carries the actionable reason from {@see WatcherCapability::unsupportedReason()}
 * rather than the verdict, because a missing binary is something a user can fix.
 */
class WatchDuty implements BackgroundDuty
{
    /** How often a recoverable dormancy, such as no paths yet, is re-checked. */
    private const int DORMANT_RECHECK_SECONDS = 30;

    /**
     * How often a host that cannot watch is asked again. It is as long as
     * {@see WatcherCapability} keeps a missing tool's answer, so each look is a real one.
     */
    private const int UNSUPPORTED_RECHECK_SECONDS = WatcherCapability::MISSING_TOOL_SECONDS;

    /**
     * How long a dormancy waits when its cause will not fix itself quickly, which is the
     * kernel watch limit or a repeatedly failing inotifywait. A short backoff retries the
     * identical failure and logs the identical error all day, and a longer one keeps the
     * actionable error in the log without burying it under copies of itself.
     */
    private const int DORMANT_FATAL_BACKOFF_SECONDS = 900;

    /**
     * How often a backend that does not watch new folders is re-execed so a newly created deep
     * directory gets watched. It is acted on only when the tree changed, because the re-exec block in
     * {@see tick()} skips a quiet interval.
     */
    private const int PERIODIC_REEXEC_SECONDS = 3600;

    /**
     * How often each configured watch target is checked for being on disk. A folder that
     * disappears or comes back changes the scope within this window.
     */
    private const int PRESENCE_RECHECK_SECONDS = 30;

    /**
     * How long the duty stands down when every watched folder's share is silent. It is short,
     * because the first pass after a share answers is when the files a waiting task or another
     * program writes arrive.
     */
    private const int SILENT_RECHECK_SECONDS = 5;

    /**
     * A child that exits sooner than this after its start counts as a failed start, and the
     * retry waits out a backoff. One that ran longer is restarted at once.
     */
    private const int QUICK_EXIT_SECONDS = 60;

    /** The fill signature while nothing is watched, which no real scope can produce. */
    private const string NOTHING_FILLED = '(nothing watched)';

    private ?WatchBackend $child = null;

    /**
     * The name of the backend built last, which outlives the backend itself, so the message
     * for a failed start or an exit still names it.
     */
    private string $backendName = '';

    private ?WatchDebouncer $debouncer = null;

    /** The looks that follow each watch scan, dropped with the debouncer when the duty stands down. */
    private ?WatchSettleCheck $settleCheck = null;

    /** @var list<array{path: string, title_depth: int, title_folder_exceptions?: list<TitleFolderException>}> */
    private array $targets = [];

    /**
     * The linked folders the current backend watches beside `$targets`, which the mapper never
     * sees.
     *
     * @var list<string>
     */
    private array $linkRoots = [];

    /**
     * The recorded links under the configured targets at the last read, present or not.
     *
     * @var list<string>
     */
    private array $recordedLinkRoots = [];

    /** The monotonic time of the last read of the recorded links, and 0 when none has run. */
    private float $linksReadAt = 0.0;

    /** The signature of the configured targets the last read of the recorded links covered. */
    private string $linksReadFor = '';

    /**
     * The device and inode of each present linked folder at the last presence check, keyed by
     * path. A change means the link leads to another folder, which the backend's open watch
     * does not follow.
     *
     * @var array<string, string>
     */
    private array $linkRootIdentities = [];

    /**
     * The failed starts in a row, which sets the retry backoff. A child that stays up for
     * QUICK_EXIT_SECONDS clears it.
     */
    private int $consecutiveChildFailures = 0;

    /** The monotonic time the current child was started. */
    private float $childStartedAt = 0.0;

    private float $lastReExecAt = 0.0;

    /**
     * The configured watch targets found missing at the last presence check, keyed by path.
     * Each was reported when it went missing and is reported again only when it comes back.
     *
     * @var array<string, true>
     */
    private array $missingPaths = [];

    /**
     * The configured watch targets on disk that the app could not list or enter at the last
     * presence check, keyed by path. Each was reported once, the way a missing one is.
     *
     * @var array<string, true>
     */
    private array $unreadablePaths = [];

    /**
     * The configured watch targets whose share had not answered at the last presence check,
     * keyed by path. Each was noted once when it went silent and is noted again when it
     * answers.
     *
     * @var array<string, true>
     */
    private array $silentPaths = [];

    /** The monotonic time of the last presence check, and 0 when none has run. */
    private float $presenceCheckedAt = 0.0;

    /** The signature of the configured targets the last presence check covered. */
    private string $presenceSignature = '';

    /**
     * The device id of each present target at the last presence check, keyed by path. An
     * unmount leaves the mount point behind as an empty directory, so a changed device is
     * the only sign that a share went away or came back.
     *
     * @var array<string, int>
     */
    private array $targetDevices = [];

    /**
     * True when a present target changed filesystem, or a linked folder leads to another
     * folder, so the child restarts on this pass.
     */
    private bool $targetDeviceChanged = false;

    /**
     * Whether any raw inotify line has arrived since the current child was spawned. It drives
     * the quiet-skip in the periodic re-exec block.
     */
    private bool $eventsSinceSpawn = false;

    /** The monotonic time before which this duty does nothing, and 0 when it is active. */
    private float $dormantUntil = 0.0;

    /** Log the "host cannot watch" reason once, not on every re-check, until the host can watch. */
    private bool $loggedUnsupported = false;

    /**
     * Whether the operator has been told that nothing is being watched.
     *
     * The runner's startup banner names every duty it hosts, whether or not each can act, so
     * the banner reads as a claim that watching is live and an install with monitoring
     * switched off everywhere would look identical to a working one. The recheck runs every
     * DORMANT_RECHECK_SECONDS, so the notice is latched to the state change rather than
     * repeated on every pass.
     */
    private bool $loggedNoPaths = false;

    /**
     * The directory-count label for the current watch scope, measured when that scope is
     * established and reused for every later spawn of the same scope.
     *
     * The walk behind it stats the whole library tree, which measured about 15 s and roughly
     * 1.5M syscalls on a 90k-directory library, so it does not ride along with the periodic
     * re-exec, which respawns the child against an unchanged scope. Null means no count is
     * available and there is no kernel limit to compare against.
     */
    private ?string $directoryCountLabel = null;

    /**
     * Each counted target's folder count, its linked folders included, keyed by the target and
     * its links. A count is reused until its scope changes or the limit changes, because the
     * walk is the most expensive thing this duty does.
     *
     * @var array<string, WatchScopeCount>
     */
    private array $pathCounts = [];

    /** The present scope and limit the last fill covered, and empty when none has run. */
    private string $fillSignature = '';

    /** The kernel limit the last fill was made against. */
    private ?int $filledLimit = null;

    /**
     * The targets the last fill kept.
     *
     * @var list<array{path: string, title_depth: int, title_folder_exceptions?: list<TitleFolderException>}>
     */
    private array $fitTargets = [];

    /**
     * The linked folders under the targets the last fill kept.
     *
     * @var list<string>
     */
    private array $fitLinks = [];

    /**
     * The targets the last fill left out, keyed by path. Each was warned about once.
     *
     * @var array<string, true>
     */
    private array $unfitPaths = [];

    /**
     * The targets left out after the kernel refused a watch while the fill said they fit, keyed
     * by path. Another program of the same account can hold watches the count does not see. A
     * changed limit clears them, and so does DORMANT_FATAL_BACKOFF_SECONDS, after which the
     * fill tries them again.
     *
     * @var array<string, true>
     */
    private array $evictedPaths = [];

    /** The monotonic time the first path in `$evictedPaths` was left out. */
    private float $evictedAt = 0.0;

    /**
     * The watched folders that came back since the last pass, keyed by path: present, readable,
     * or answering again, or on another filesystem. Each queues one watch scan, because a change
     * made while it was away raised no event.
     *
     * @var array<string, true>
     */
    private array $cameBack = [];

    /**
     * The ids of the tasks that rewrite files, memoized for the process lifetime.
     *
     * {@see TaskRegistry::all()} re-scans the task directory and re-reads every `#[Task]`
     * attribute on each call, and code decides the answer, so it cannot change while this
     * process lives. Null means it has not been looked up yet.
     *
     * @var string[]|null
     */
    private ?array $mutatingTaskKeys = null;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly LibraryRegistry            $libraryRegistry,
        private readonly TaskHandler                $taskHandler,
        private readonly TaskQueueRepository        $taskQueueRepository,
        private readonly TaskRegistry               $taskRegistry,
        private readonly ScanExclusionPolicyFactory $exclusionPolicyFactory,
        private readonly WatcherCapability          $capability,
        private readonly ResultHandler              $resultHandler,
        private readonly LoggerInterface            $logger,
        private readonly Config                     $config,
        private readonly FilePermissions            $filePermissions,
        private readonly FolderAccessAdvice         $folderAccessAdvice,
        private readonly PathAnswerPoller           $pathAnswerPoller,
        private readonly WatchScopeCounter          $scopeCounter,
        private readonly WatchBackendFactory        $backendFactory,
        private readonly FollowedLinkRecord         $followedLinkRecord,
        private readonly WatchScopeRecord           $scopeRecord,
        private readonly FirstScanHold              $firstScanHold,
        private readonly ScanFoldersOwedRepository  $owedFolders,
    ) {}

    public function name(): string
    {
        return 'watch';
    }

    public function secondsUntilNextTick(): int
    {
        if ($this->dormantUntil > 0) {
            return (int) ceil(max(0, $this->dormantUntil - $this->monotonicClock->now()));
        }

        // The duty is active. The read below blocks for up to WATCHER_READ_TIMEOUT_SECONDS,
        // so this duty paces the loop and the host comes straight back.
        return 0;
    }

    /**
     * One watch pass, which keeps the child alive and scoped, drains its events, debounces
     * them into title folders, and enqueues the scans whose quiet window has elapsed.
     *
     * @return Result<null>
     */
    public function tick(): Result
    {
        if ($this->dormantUntil > $this->monotonicClock->now()) {
            return Result::success('Dormant.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $this->dormantUntil = 0;

        if (!$this->capability->isSupported()) {
            return $this->standDownUntilTheHostCanWatch();
        }
        $this->loggedUnsupported = false;

        $configuredTargets = $this->readTargets();
        if ($configuredTargets === []) {
            $this->missingPaths = [];
            $this->unreadablePaths = [];
            $this->silentPaths = [];
            $this->targetDevices = [];
            $this->presenceSignature = '';
            $this->recordedLinkRoots = [];
            $this->linksReadFor = '';
            $this->linkRootIdentities = [];
            $this->recordNothingWatched();
            if (!$this->loggedNoPaths) {
                $this->loggedNoPaths = true;
                $this->logger->info(
                    'Filesystem monitoring is idle: no library path has monitoring enabled. '
                    . 'Enable it per path under ' . NameMark::of(SettingsPath::Libraries->value) . '.',
                    LogCategory::forClass(self::class),
                );
            }

            return $this->goDormant(
                'no library path has monitoring enabled',
                self::DORMANT_RECHECK_SECONDS,
                LogLevel::Debug,
            );
        }

        if ($this->loggedNoPaths) {
            $this->loggedNoPaths = false;
            // Claims the state change and nothing more. The child spawn is attempted a few
            // lines below and can fail, so a line saying monitoring resumed would be
            // contradicted by the warnings that follow it.
            $this->logger->info(sprintf(
                'Filesystem monitoring re-enabled on %s. Starting the watcher.',
                CountFormatter::withNoun(count($configuredTargets), 'path', 'paths'),
            ), LogCategory::forClass(self::class));
        }

        if ($this->child !== null && !$this->child->isRunning()) {
            // A child that died may have died on a folder that just went missing or became
            // unreadable. Reading presence now restarts it without that folder, rather than
            // leaving every library unwatched for a backoff.
            $this->presenceCheckedAt = 0;
        }
        if ($this->aSilentTargetAnswered()) {
            $this->presenceCheckedAt = 0;
        }

        $recordedLinks = $this->recordedLinkRoots($configuredTargets);
        $freshTargets = $this->presentTargets($configuredTargets, $recordedLinks);
        if ($freshTargets === []) {
            // Each folder was reported as it left the scope, so this stands down quietly.
            return $this->goDormant(
                'every watched library folder is missing, unreadable or not answering',
                $this->silentPaths === [] ? self::PRESENCE_RECHECK_SECONDS : self::SILENT_RECHECK_SECONDS,
                LogLevel::Debug,
            );
        }

        [$freshTargets, $freshLinks] = $this->fitToWatchLimit(
            $freshTargets,
            $this->presentLinkRoots($recordedLinks, $freshTargets),
        );
        if ($freshTargets === []) {
            // Each path was warned about as the fill left it out. The fill is kept, so the
            // re-check reads the limit and walks nothing until the scope or the limit changes.
            return $this->goDormant(
                'no watched library folder fits under the kernel inotify watch limit',
                self::PRESENCE_RECHECK_SECONDS,
                LogLevel::Debug,
            );
        }

        // Establish the child for the current scope, or re-establish it.
        if ($this->child === null) {
            $this->targets = $freshTargets;
            $this->linkRoots = $freshLinks;
            // `??=` rather than a fresh debouncer every time. A child that died leaves the
            // debouncer holding folders whose events were seen and whose quiet window had not
            // elapsed, and {@see noteChildFailure()} keeps that state across its short
            // stand-down. Recreating the debouncer on the retry would discard those folders
            // with no symptom, because the events are gone from the pipe and nothing would
            // ever scan them, which is the watcher looking healthy while doing nothing.
            // Standing down for real goes through {@see goDormant()}, which nulls the
            // debouncer so the next activation starts clean.
            $this->debouncer ??= new WatchDebouncer($this->currentDebounceSeconds());
            if (!$this->startChild($this->targets, $this->linkRoots)) {
                return $this->noteChildFailure($this->backendName . ' could not be started');
            }
            $this->lastReExecAt = $this->monotonicClock->now();
        } elseif ($this->targetDeviceChanged
            || $this->scopeSignature($freshTargets, $freshLinks) !== $this->scopeSignature($this->targets, $this->linkRoots)) {
            $this->logger->verbose('The watched folders changed, so ' . LogText::name($this->backendName) . ' restarts with the new set.', LogCategory::forClass(self::class));
            $this->child->stop();
            $this->child = null;
            $this->targets = $freshTargets;
            $this->linkRoots = $freshLinks;
            if (!$this->startChild($this->targets, $this->linkRoots)) {
                return $this->noteChildFailure($this->backendName . ' could not be started');
            }
            $this->lastReExecAt = $this->monotonicClock->now();
            $this->eventsSinceSpawn = false;
        } elseif (!$this->child->isRunning()) {
            $ranFor = $this->monotonicClock->now() - $this->childStartedAt;
            if ($this->releaseExitedChild()) {
                return $this->leaveOutAfterLimitRefusal();
            }
            if ($ranFor < self::QUICK_EXIT_SECONDS) {
                return $this->noteChildFailure(sprintf('%s exited %d s after it started', $this->backendName, $ranFor));
            }
            $this->logger->warning(sprintf('%s exited after running for %d s. Restarting it.', LogText::name($this->backendName), $ranFor), LogCategory::forClass(self::class));
            if (!$this->startChild($this->targets, $this->linkRoots)) {
                return $this->noteChildFailure($this->backendName . ' could not be started');
            }
            $this->eventsSinceSpawn = false;
        }

        $child = $this->child;
        $debouncer = $this->debouncer;
        if ($child === null || $debouncer === null) {
            // Unreachable, because every branch above either sets both or returns. It is
            // kept so the types stay honest rather than asserted away.
            return Result::logicFailure('Child or debouncer missing after setup.')->withCategory(LogCategory::forClass(self::class));
        }

        // A streak of failed starts ends only once a child has stayed up, because a child that
        // exits at once still starts cleanly every time.
        if ($this->consecutiveChildFailures > 0 && ($this->monotonicClock->now() - $this->childStartedAt) >= self::QUICK_EXIT_SECONDS) {
            $this->consecutiveChildFailures = 0;
            $this->logger->info(LogText::name($this->backendName) . ' has stayed up after its earlier failed starts. Watching normally again.', LogCategory::forClass(self::class));
        }
        $quietSeconds = $this->currentDebounceSeconds();
        $debouncer->setDebounceSeconds($quietSeconds);
        $this->settleCheck()->setQuietSeconds($quietSeconds);
        $now = $this->monotonicClock->now();

        // Drain the available events, map them to title folders and debounce them.
        $output = $child->readLines(SettingsRegistry::WATCHER_READ_TIMEOUT_SECONDS);
        // Recorded on the raw lines, ahead of the exclusion and mapping filters below,
        // because an event that maps to nothing scannable still proves the tree changed,
        // which is all the re-exec decision needs.
        if ($output['events'] !== []) {
            $this->eventsSinceSpawn = true;
        }
        if ($this->handleErrorLines($output['errors'], $child)) {
            return $this->leaveOutAfterLimitRefusal();
        }
        $this->handleEventLines($output['events'], $this->targets, $debouncer, $now);
        $this->scanWhatCameBack($debouncer, $now);

        // Coalesce storms, then fire everything whose window has elapsed.
        $this->coalesceStorms($this->targets, $debouncer, $now);
        $this->fireDueScans($debouncer, $this->monotonicClock->now());

        // The periodic re-exec picks up deep directories created after the last spawn.
        if (!$child->watchesNewDirectories() && ($this->monotonicClock->now() - $this->lastReExecAt) >= self::PERIODIC_REEXEC_SECONDS) {
            $this->lastReExecAt = $this->monotonicClock->now();
            if (!$this->eventsSinceSpawn) {
                // Every directory that existed at spawn time is watched, so the topmost
                // ancestor of anything created since was itself created inside a watched
                // directory and raised an event. No events at all therefore means no
                // unwatched subtree exists, and a re-exec would tear down and rebuild every
                // watch to find nothing.
                //
                // The gap that leaves is a filesystem mounted onto an already-watched empty
                // directory, which raises no inotify event. Scheduled scans and the daily
                // recycle cover it, because the watcher is a latency optimization rather than
                // the authority on what the library contains.
                $this->logger->debug('No events since the last spawn — skipping the periodic re-exec.', LogCategory::forClass(self::class));
            } else {
                $this->logger->debug('Periodic re-exec of ' . LogText::name($this->backendName) . ' (picks up newly-created subtrees).', LogCategory::forClass(self::class));
                $child->stop();
                $this->child = null;
                if (!$this->startChild($this->targets, $this->linkRoots)) {
                    return $this->noteChildFailure($this->backendName . ' could not be started');
                }
                $this->eventsSinceSpawn = false;
            }
        }

        // Silent, as an empty-message Success. This duty blocks about 1 s on its inotify
        // pipe and then tells the host it is already paced, so the host comes straight back
        // and a per-pass line here would be about 86k lines a day. It is also the one line in
        // the pass with no content, because everything consequential above logs for itself:
        // an ignored event, an event mapped to a title folder, a coalesced storm, an enqueued
        // scan, a re-exec, a dormancy and a child restart. Liveness survives, because the
        // duties share one thread and a wedge here also stops SchedulingDuty's 30-second
        // pass-complete line.
        return Result::success();
    }

    /**
     * Stops the backend and ends any question still open about a watched folder.
     * It is safe when none was started, and safe twice.
     */
    public function shutdown(): void
    {
        $this->child?->stop();
        $this->child = null;
        $this->pathAnswerPoller->close();
    }

    /**
     * Stands down for a while, releasing the child. The reason is logged at the caller's
     * chosen level, because no paths configured is routine and a watch-limit failure is not.
     *
     * @return Result<null>
     */
    private function goDormant(string $reason, int $seconds, LogLevel $level): Result
    {
        $this->child?->stop();
        $this->child = null;
        $this->debouncer = null;
        $this->settleCheck = null;
        $this->targets = [];
        $this->linkRoots = [];
        $this->directoryCountLabel = null;
        $this->eventsSinceSpawn = false;
        $this->dormantUntil = $this->monotonicClock->now() + $seconds;

        $message = 'Not watching: ' . $reason . ' (re-checking in ' . $seconds . 's).';
        if ($level === LogLevel::Warning) {
            $this->logger->warning($message, LogCategory::forClass(self::class));
        }

        return Result::success($message, $level)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The host cannot watch, which a missing tool can change while this process lives, so it is
     * asked again later. It is logged once with the actionable reason.
     *
     * @return Result<null>
     */
    private function standDownUntilTheHostCanWatch(): Result
    {
        $this->dormantUntil = $this->monotonicClock->now() + self::UNSUPPORTED_RECHECK_SECONDS;
        $this->child?->stop();
        $this->child = null;
        $this->recordNothingWatched();

        $reason = $this->capability->unsupportedReason();
        if (!$this->loggedUnsupported) {
            $this->loggedUnsupported = true;
            // Carries the reason rather than restating the verdict. Saying the host does
            // not support inotify misleads, because inotify is a kernel facility present on
            // every Linux host, so it reads as a kernel or filesystem fault when the truth is
            // an uninstalled inotify-tools package.
            $this->logger->info('Filesystem monitoring inactive on this host: ' . $reason . '.', LogCategory::forClass(self::class));
        }

        return Result::success('Not watching: ' . $reason . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records a failed start and stands down for the backoff it earns. Only the first failure
     * in a streak is a warning, so a cause that persists is one Events row.
     *
     * The stand-down leaves the debouncer alone, because a folder already waiting out its
     * quiet window survives a retry and the events that armed it are gone from the pipe.
     *
     * @return Result<null>
     */
    private function noteChildFailure(string $reason): Result
    {
        $this->consecutiveChildFailures++;
        $seconds = self::retryBackoffSeconds($this->consecutiveChildFailures);
        $this->dormantUntil = $this->monotonicClock->now() + $seconds;

        $message = sprintf('Not watching: %s. Retrying in %d s.', $reason, $seconds);
        if ($this->consecutiveChildFailures === 1) {
            $this->logger->warning(sprintf(
                'Not watching, because %s. The watcher retries in %d s and doubles the wait up to %d s while starts keep failing.',
                $reason,
                $seconds,
                self::DORMANT_FATAL_BACKOFF_SECONDS,
            ), LogCategory::forClass(self::class));
        }

        return Result::success($message, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** The wait before the next start after `$failures` failed starts in a row. */
    private static function retryBackoffSeconds(int $failures): int
    {
        $seconds = self::DORMANT_RECHECK_SECONDS << min(max(0, $failures - 1), 10);

        return min($seconds, self::DORMANT_FATAL_BACKOFF_SECONDS);
    }

    /**
     * Stops a child that has exited and classifies what it wrote to stderr on the way out.
     * It returns true when that was the watch-limit failure.
     */
    private function releaseExitedChild(): bool
    {
        $child = $this->child;
        $this->child = null;
        if ($child === null) {
            return false;
        }
        $leftover = $child->readLines(0.0);
        $child->stop();
        if ($leftover['events'] !== [] && $this->debouncer !== null) {
            $this->handleEventLines($leftover['events'], $this->targets, $this->debouncer, $this->monotonicClock->now());
        }

        return $this->handleErrorLines($leftover['errors'], $child);
    }

    /**
     * The configured targets that are on disk. A target that went missing is warned about
     * once and one that came back is noted once, so a missing folder costs one Events row.
     *
     * Presence is re-read every PRESENCE_RECHECK_SECONDS and whenever the configured set or
     * the recorded links change, rather than every pass, because these are library roots on
     * network mounts. The recorded links are checked in the same pass, and
     * {@see presentLinkRoots()} reads their answer.
     *
     * @param list<array{path: string, title_depth: int, title_folder_exceptions?: list<TitleFolderException>}> $configured
     * @param list<string> $links
     * @return list<array{path: string, title_depth: int, title_folder_exceptions?: list<TitleFolderException>}>
     */
    private function presentTargets(array $configured, array $links): array
    {
        $signature = $this->scopeSignature($configured, $links);
        $now = $this->monotonicClock->now();
        if ($signature !== $this->presenceSignature || ($now - $this->presenceCheckedAt) >= self::PRESENCE_RECHECK_SECONDS) {
            $this->recheckPresence($configured, $links);
            $this->presenceSignature = $signature;
            $this->presenceCheckedAt = $now;
        }

        return array_values(array_filter(
            $configured,
            fn(array $target): bool => $this->passedPresence($target['path']),
        ));
    }

    /**
     * The recorded links that passed the last presence check and lie under a present target.
     *
     * @param list<string> $links
     * @param list<array{path: string, title_depth: int, title_folder_exceptions?: list<TitleFolderException>}> $presentTargets
     * @return list<string>
     */
    private function presentLinkRoots(array $links, array $presentTargets): array
    {
        $roots = array_map(static fn(array $target): string => $target['path'], $presentTargets);

        return array_values(array_filter(
            $links,
            fn(string $link): bool => $this->passedPresence($link) && self::isUnderAny($link, $roots),
        ));
    }

    /** Whether a path was on disk, readable and answering at the last presence check. */
    private function passedPresence(string $path): bool
    {
        return !isset($this->missingPaths[$path])
            && !isset($this->unreadablePaths[$path])
            && !isset($this->silentPaths[$path]);
    }

    /**
     * The recorded links under the configured targets, re-read every PRESENCE_RECHECK_SECONDS
     * and whenever the configured set changes. A failed read keeps the last answer, because
     * dropping the links would restart the backend without them.
     *
     * @param list<array{path: string, title_depth: int, title_folder_exceptions?: list<TitleFolderException>}> $configured
     * @return list<string>
     */
    private function recordedLinkRoots(array $configured): array
    {
        $signature = $this->signature($configured);
        $now = $this->monotonicClock->now();
        if ($signature === $this->linksReadFor && ($now - $this->linksReadAt) < self::PRESENCE_RECHECK_SECONDS) {
            return $this->recordedLinkRoots;
        }

        $paths = array_map(static fn(array $target): string => $target['path'], $configured);
        $read = $this->followedLinkRecord->linksUnder($paths)->log($this->resultHandler, __METHOD__);
        if ($read->isSuccess()) {
            // A configured path that is itself a link is watched already.
            $this->recordedLinkRoots = array_values(array_diff($read->getValue(), $paths));
        }
        $this->linksReadFor = $signature;
        $this->linksReadAt = $now;

        return $this->recordedLinkRoots;
    }

    /**
     * Stats every configured target and recorded link that answers, and logs each change
     * since the last check.
     *
     * The poller is asked first, and a path it has not heard answer keeps what the last check
     * knew about it, because nothing new is known. A path whose child did not start keeps its
     * silence too, so a slow start neither drops nor restores it, and so does a path that answered
     * only after an earlier pass stopped waiting. Such an answer may be a stat that failed after a
     * long wait, as on a share a Linux CIFS client has marked down, where each stat fails after
     * 10.24 s, and the stat below would wait as long again in the runner, so the path waits for
     * the next pass, whose question answers in time once the share is back. The stat cache is cleared
     * first, because this process lives for a day and PHP would otherwise answer a single
     * watched path from its cache on every check.
     *
     * A link that is gone or unreadable is noted rather than warned about, because the scan
     * that meets it warns. Its row is kept, so it rejoins the scope when its target opens.
     *
     * @param list<array{path: string, title_depth: int, title_folder_exceptions?: list<TitleFolderException>}> $configured
     * @param list<string> $links
     */
    private function recheckPresence(array $configured, array $links): void
    {
        clearstatcache();
        $paths = [...array_map(static fn(array $target): string => $target['path'], $configured), ...$links];
        $isLink = array_fill_keys($links, true);
        $silences = $this->pathAnswerPoller->silentPaths($paths, SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS);
        $silent = $silences->silent;
        $missing = [];
        $unreadable = [];
        $nowSilent = [];
        $devices = [];
        $identities = [];
        foreach ($paths as $path) {
            $linked = isset($isLink[$path]);
            if (isset($silences->unchecked[$path]) || $silences->answeredLate($path)) {
                $this->carryOver($path, $missing, $unreadable, $devices, $identities);
                if (isset($this->silentPaths[$path])) {
                    $nowSilent[$path] = true;
                }
                continue;
            }
            if (isset($silent[$path])) {
                $nowSilent[$path] = true;
                $this->carryOver($path, $missing, $unreadable, $devices, $identities);
                if (!isset($this->silentPaths[$path])) {
                    $this->logger->notice(sprintf(
                        'Not watching %s, because it has not answered for %d s.%s The watcher keeps watching'
                        . ' any other library folders and adds this one when it answers.',
                        LogText::path($path),
                        (int) $silent[$path],
                        PathAnswerWait::promptSuffix($path),
                    ), LogCategory::forClass(self::class));
                }
                continue;
            }
            $answersAgain = isset($this->silentPaths[$path]);
            if ($answersAgain) {
                $this->logger->notice(LogText::path($path) . ' answers again, so the watcher checks it and adds it back.', LogCategory::forClass(self::class));
            }
            $stat = is_dir($path) ? @stat($path) : false;
            $refusesEntry = $stat !== false && !$this->filePermissions->canEnter($path);
            // A Mac leaves a share's mount point behind for a moment while it unmounts, as a
            // folder no one may list. Nothing is mounted there, so it is missing, not unreadable.
            if ($refusesEntry && !$linked && PathReachability::isEmptyMacMountPoint($path)) {
                $stat = false;
                $refusesEntry = false;
            }
            if ($refusesEntry) {
                $unreadable[$path] = true;
                if (isset($this->unreadablePaths[$path])) {
                    continue;
                }
                if ($linked) {
                    $this->logger->notice(
                        'Not watching the linked folder ' . LogText::path($path) . ', because Tabularr cannot read it.'
                        . ' The watcher adds it back when it can read it.',
                        LogCategory::forClass(self::class),
                    );
                } else {
                    $this->warnUnreadable($path);
                }
                continue;
            }
            if ($stat !== false) {
                if ($linked) {
                    $identities[$path] = $stat['dev'] . ':' . $stat['ino'];
                } else {
                    $devices[$path] = $stat['dev'];
                }
                if (isset($this->missingPaths[$path])) {
                    $this->logger->info(LogText::path($path) . ' exists again, so the watcher adds it back and scans it.', LogCategory::forClass(self::class));
                    $this->cameBack[$path] = true;
                } elseif (isset($this->unreadablePaths[$path])) {
                    $this->logger->info('Tabularr can read ' . LogText::path($path) . ' again, so the watcher adds it back and scans it.', LogCategory::forClass(self::class));
                    $this->cameBack[$path] = true;
                } elseif (!$linked && isset($this->targetDevices[$path]) && $this->targetDevices[$path] !== $stat['dev']) {
                    $this->logger->info(LogText::path($path) . ' is on a different filesystem than before, as after a mount or an unmount, so the watcher scans it.', LogCategory::forClass(self::class));
                    $this->targetDeviceChanged = true;
                    $this->cameBack[$path] = true;
                } elseif ($answersAgain) {
                    $this->cameBack[$path] = true;
                } elseif ($linked && isset($this->linkRootIdentities[$path]) && $this->linkRootIdentities[$path] !== $identities[$path]) {
                    // The backend's open watch stays on the folder it opened, which the link no
                    // longer leads to.
                    $this->logger->info('The linked folder ' . LogText::path($path) . ' leads to another folder than before, so the watcher restarts with it.', LogCategory::forClass(self::class));
                    $this->targetDeviceChanged = true;
                }
                continue;
            }
            $missing[$path] = true;
            if (isset($this->missingPaths[$path])) {
                continue;
            }
            if ($linked) {
                $this->logger->notice(
                    'Not watching the linked folder ' . LogText::path($path) . ', because the link or its target is gone.'
                    . ' The watcher adds it back when it opens again.',
                    LogCategory::forClass(self::class),
                );
                continue;
            }
            // A warning, because it becomes an Events row. It is the only one this folder
            // produces until it comes back.
            $this->logger->warning(
                'Not watching ' . LogText::path($path) . ', because the folder does not exist. The watcher keeps'
                . ' watching any other library folders and adds this one when it exists again.'
                . ' Check that the drive or share is mounted.',
                LogCategory::forClass(self::class),
            );
        }
        $this->missingPaths = $missing;
        $this->unreadablePaths = $unreadable;
        $this->silentPaths = $nowSilent;
        $this->targetDevices = $devices;
        $this->linkRootIdentities = $identities;
    }

    /**
     * Queues one watch scan of each watched folder that came back, folded into a queued watch
     * scan like any other. A folder that is gone again by then is left to the next presence check.
     */
    private function scanWhatCameBack(WatchDebouncer $debouncer, float $now): void
    {
        foreach (array_keys($this->cameBack) as $path) {
            $path = (string) $path;
            if ($this->passedPresence($path)) {
                $debouncer->touch($path, $now);
                $this->logger->verbose('Scheduling a watch scan of ' . LogText::path($path) . ', which came back.', LogCategory::forClass(self::class));
            }
        }
        $this->cameBack = [];
    }

    /**
     * Whether a target that was silent at the last presence check has answered since. It reads
     * the open questions without waiting, so it costs a pass nothing while they stay open.
     */
    private function aSilentTargetAnswered(): bool
    {
        if ($this->silentPaths === []) {
            return false;
        }
        $silent = array_map('strval', array_keys($this->silentPaths));

        $silences = $this->pathAnswerPoller->silentPaths($silent, 0.0);

        return count($silences->silent) + count($silences->unchecked) < count($silent);
    }

    /**
     * Keeps what the last check knew about a target that did not answer this time, so it is
     * not reported missing or unreadable again when it answers in the same state.
     *
     * @param array<string, true> $missing
     * @param array<string, true> $unreadable
     * @param array<string, int> $devices
     * @param array<string, string> $identities
     */
    private function carryOver(string $path, array &$missing, array &$unreadable, array &$devices, array &$identities): void
    {
        if (isset($this->missingPaths[$path])) {
            $missing[$path] = true;
        }
        if (isset($this->unreadablePaths[$path])) {
            $unreadable[$path] = true;
        }
        if (isset($this->targetDevices[$path])) {
            $devices[$path] = $this->targetDevices[$path];
        }
        if (isset($this->linkRootIdentities[$path])) {
            $identities[$path] = $this->linkRootIdentities[$path];
        }
    }

    /**
     * The one warning for a watched folder the app cannot list or enter. On a Linux package it
     * names the owning account and group and the commands that join that group.
     */
    private function warnUnreadable(string $path): void
    {
        if (PathReachability::isPrivacyRefusal($path)) {
            $this->logger->warning(
                'Not watching ' . LogText::path($path) . ', because ' . PathReachability::privacyAdvice($path)
                . ' The watcher keeps watching any other library folders and adds this one when it can read it.',
                LogCategory::forClass(self::class),
            );

            return;
        }

        $owner = $this->folderAccessAdvice->ownerAndGroup($path);
        $joinAdvice = $this->folderAccessAdvice->joinCommands($this->folderAccessAdvice->groupsToJoin([$path]));

        $this->logger->warning(
            'Not watching ' . LogText::path($path) . ', because Tabularr cannot read it.'
            . ($owner === '' ? '' : ' It belongs to ' . $owner . '.')
            . ' ' . ($joinAdvice !== '' ? $joinAdvice : 'Check its ownership and permissions.')
            . ' The watcher keeps watching any other library folders and adds this one when it can read it.',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The watched paths with their title depth and title folder exceptions, for the mapper,
     * re-read through VersionedCache so a library-settings save shows on the next pass.
     *
     * @return list<array{path: string, title_depth: int, title_folder_exceptions?: list<TitleFolderException>}>
     */
    private function readTargets(): array
    {
        $targets = [];
        foreach ($this->libraryRegistry->getInotifyEnabledPaths() as $entry) {
            $targets[] = [
                'path'                    => $entry['path'],
                'title_depth'             => $entry['title_depth'],
                'title_folder_exceptions' => $entry['title_folder_exceptions'],
            ];
        }

        return $targets;
    }

    /**
     * Starts a backend for the given targets, logging the watch scope with the count the fill
     * measured. It returns false when the backend could not be started, after stopping it so
     * nothing it acquired leaks.
     *
     * The backend watches the linked folders as roots of their own, after the targets.
     *
     * @param list<array{path: string, title_depth: int, title_folder_exceptions?: list<TitleFolderException>}> $targets
     * @param list<string> $linkRoots
     */
    private function startChild(array $targets, array $linkRoots): bool
    {
        $paths = [...array_map(static fn(array $t): string => $t['path'], $targets), ...$linkRoots];

        $child = $this->backendFactory->forPaths($paths);
        $this->backendName = $child->name();
        $start = $child->start()->log($this->resultHandler, __METHOD__);
        if ($start->isFailure()) {
            $child->stop();
            return false;
        }
        if (!$child->hasWatchLimit()) {
            $this->directoryCountLabel = null;
        }
        $this->logWatchScope($paths, count($linkRoots));
        $this->child = $child;
        $this->childStartedAt = $this->monotonicClock->now();
        $this->targetDeviceChanged = false;

        return true;
    }

    /**
     * Maps each event line to its title folder and arms the debounce window. The event path is
     * kept for the look that follows the folder's scan.
     *
     * @param list<string> $events
     * @param list<array{path: string, title_depth: int, title_folder_exceptions?: list<TitleFolderException>}> $targets
     */
    private function handleEventLines(array $events, array $targets, WatchDebouncer $debouncer, float $now): void
    {
        // Read once per batch rather than per line. It is a VersionedCache lookup, and the
        // host has already called beginRequest() for this pass, so every line in the batch is
        // answered by the policy the scan would use.
        $exclusions = $this->exclusionPolicyFactory->current();
        // A file in Files to Skip that the scan reads for its values. It is asked only of an event
        // the skip rules would drop.
        $nfoPaths = new NfoReadingPaths($this->libraryRegistry->getLibraries());
        $overflowRoots = [];

        foreach ($events as $line) {
            // The format is "<events>|<full path>", split on the first pipe.
            $pipePos = strpos($line, '|');
            $tokens = $pipePos === false ? [] : explode(',', substr($line, 0, $pipePos));
            $eventPath = $pipePos === false ? $line : substr($line, $pipePos + 1);
            if (in_array('OVERFLOW', $tokens, true)) {
                foreach ($targets as $target) {
                    if ($eventPath === '' || PathNormalizer::normalize($eventPath) === PathNormalizer::normalize($target['path'])) {
                        $overflowRoots[$target['path']] = true;
                    }
                }
                // A backend that watches each root apart names a linked folder's overflow by the
                // link, so the folder the link maps to is scanned rather than its whole library.
                $folder = $this->isLinkRoot($eventPath) ? WatchEventMapper::mapToScanFolder($eventPath, $targets) : null;
                if ($folder !== null) {
                    $debouncer->touch($folder, $now);
                    $this->logger->verbose('Event queue overflow, scheduling a scan of ' . LogText::path($folder) . '.', LogCategory::forClass(self::class));
                }
                continue;
            }
            if ($eventPath === '') {
                continue;
            }
            // The app's own write probe, created and deleted in a library root within a few
            // milliseconds. It is dropped ahead of the exclusion gate below, because that gate
            // is skipped on an install with no ignore rules. Mapped, it names a title folder
            // that is gone before the scan runs, and the scan walks nothing for it. A move
            // into a library's `.trash` is dropped for the same reason, because mapped it names
            // `.trash` as a title folder, and so is a change inside a trash, temp, or transcode folder
            // a person chose, or inside a NAS recycle bin or snapshot, which the walk never descends.
            if (TempDirectoryNames::isWriteProbe($eventPath)
                || TrashDirectoryNames::isInsideTrash($eventPath)
                || $exclusions->isAppFolder($eventPath)
                || SystemFolderNames::isInsideSystemFolder($eventPath)) {
                continue;
            }
            // Tier A means the file is never indexed, so scanning for it finds nothing.
            //
            // Without this the watcher debounces the event, waits out the window and enqueues
            // a full targeted scan of the title folder, which walks the tree and discovers
            // nothing. An `@image` rule on a music library turns every embedded-cover write
            // into one of those.
            //
            // The verdict is taken on the event path rather than the folder, so a folder
            // holding one excluded file and one real one still scans when the real one
            // changes. Dropping the line here leaves that untouched, because the real file
            // raises its own event.
            //
            // A directory event is asked a different question. A folder name has no
            // extension, so a Tier-A only-list would call every directory ignored, and an
            // atomic `mv` of a season folder into the library raises one event, ISDIR on that
            // folder, with no per-file events behind it. Judging it by isIgnored() would lose
            // the whole show. isIgnoredDirectory() applies the path globs, which are the only
            // Tier-A rules written about a folder. The ISDIR token rides in the events half of
            // the line, and it is the only thing that tells a folder from a file here, because
            // `moved_from` and `delete` name a path that is already gone and is_dir() would
            // answer for neither. KIND_UNKNOWN takes the directory verdict too, because a
            // share root's lines carry no kind, and judging a removed season folder there as
            // a file would let an extension only-list discard its event.
            //
            // Tier B is absent, because a no-enrich file is still indexed and its event still
            // has discovery work behind it.
            if ($exclusions->hasIgnoreRules()
                && $this->eventIsIgnored($exclusions, $tokens, $eventPath)
                && !$nfoPaths->reads(PathNormalizer::normalize($eventPath))) {
                $this->logger->debug('Event on an excluded path, ignoring: ' . LogText::path($eventPath), LogCategory::forClass(self::class));
                continue;
            }
            $folder = WatchEventMapper::mapToScanFolder($eventPath, $targets);
            if ($folder === null) {
                $this->logger->debug('Event outside any watched path, ignoring: ' . LogText::path($eventPath), LogCategory::forClass(self::class));
                continue;
            }
            // A share's lines carry no kind, so a folder modified only because a scan opened it
            // after a file was added inside arrives as a changed file. A path an event already
            // named a file under is a folder, and its own change reports nothing new, as a
            // modified folder on a local disk reports nothing new and is dropped there.
            if (in_array('CLOSE_WRITE', $tokens, true) && in_array('KIND_UNKNOWN', $tokens, true)
                && $this->settleCheck()->holdsAPathUnder($folder, $eventPath)) {
                $this->logger->debug('A folder modified under ' . LogText::path($folder) . ' holds no change of its own, ignoring: ' . LogText::path($eventPath), LogCategory::forClass(self::class));
                continue;
            }
            $this->logger->debug('Event → title folder ' . LogText::path($folder), LogCategory::forClass(self::class));
            $debouncer->touch($folder, $now);
            $this->settleCheck()->noteEvent($folder, $eventPath);
        }

        // Collapse after the batch so events on either side of an overflow share its root scan.
        foreach (array_keys($overflowRoots) as $root) {
            $this->settleCheck()->foldInto($debouncer->pendingUnder($root), $root);
            $debouncer->forget($debouncer->pendingUnder($root));
            $debouncer->touch($root, $now);
            $this->logger->verbose('Event queue overflow, scheduling a full scan of ' . $root . '.', LogCategory::forClass(self::class));
        }
    }

    /**
     * Tier A's verdict on one event, asking the question the path's kind deserves. A
     * directory and a path of unknown kind get the directory question, and a file the file one.
     *
     * @param list<string> $tokens The comma-separated events half of the line, split.
     */
    private function eventIsIgnored(
        ScanExclusionPolicy $exclusions,
        array $tokens,
        string $eventPath,
    ): bool {
        if (in_array('ISDIR', $tokens, true) || in_array('KIND_UNKNOWN', $tokens, true)) {
            return $exclusions->isIgnoredDirectory($eventPath);
        }

        return $exclusions->isIgnored($eventPath);
    }

    /**
     * When one watched path accumulates more than
     * {@see SettingsRegistry::WATCHER_STORM_THRESHOLD} distinct pending folders, from a mass
     * copy or move, they are dropped and the watched path itself is debounced, so the burst
     * collapses into one full scan of that path.
     *
     * A folder that changes while its watched path's scan is pending folds into that scan and
     * re-arms its quiet period. A burst read across several passes, such as the tail of a mass
     * copy, then leaves the root alone in the job's targets.
     *
     * @param list<array{path: string, title_depth: int, title_folder_exceptions?: list<TitleFolderException>}> $targets
     */
    private function coalesceStorms(array $targets, WatchDebouncer $debouncer, float $now): void
    {
        foreach ($targets as $target) {
            $root = $target['path'];
            $under = $debouncer->pendingUnder($root);
            // Only a storm or an overflow pends the root itself, because an event below it maps
            // to a folder below it.
            if (in_array($root, $under, true)) {
                if (count($under) > 1) {
                    $this->settleCheck()->foldInto($under, $root);
                    $debouncer->forget(array_values(array_diff($under, [$root])));
                    $debouncer->touch($root, $now);
                }
                continue;
            }
            if (count($under) <= SettingsRegistry::WATCHER_STORM_THRESHOLD) {
                continue;
            }
            // Collapse the burst into one scan of the watched path. After this the only
            // pending entry under $root is $root itself, a count of 1 that is under the
            // threshold, so the next pass does not re-coalesce.
            $this->logger->verbose(sprintf('Event storm (%s folders) — coalescing to a full scan of %s', CountFormatter::format(count($under)), $root), LogCategory::forClass(self::class));
            $this->settleCheck()->foldInto($under, $root);
            $debouncer->forget($under);
            $debouncer->touch($root, $now);
        }
    }

    /**
     * The configured quiet period, clamped to the registry bounds so a hand-edited row cannot
     * arm a debounce of zero seconds or of an hour.
     */
    private function currentDebounceSeconds(): int
    {
        $seconds = $this->config->settingInt('library.watch_debounce_seconds');
        $bounds = SettingsRegistry::intBounds('library.watch_debounce_seconds');
        if ($bounds['min'] !== null) {
            $seconds = max($bounds['min'], $seconds);
        }
        if ($bounds['max'] !== null) {
            $seconds = min($bounds['max'], $seconds);
        }

        return $seconds;
    }

    /**
     * Fires one scan for every folder whose debounce window has elapsed or whose files stopped
     * changing after its last scan. A still-queued watch scan absorbs the new paths rather than
     * minting another job. A running scan is left alone, because its path set is closed, and the
     * next launch becomes the follow-up that later events fold into. Every folder that goes to a
     * scan starts a check on the files its events named.
     */
    private function fireDueScans(WatchDebouncer $debouncer, float $now): void
    {
        $due = array_values(array_unique([...$debouncer->due($now), ...$this->lookAtSettlingFiles($now)]));
        $due = $this->deferFoldersATaskIsWriting($due, $debouncer, $now);
        $due = $this->deferFoldersThatDoNotAnswer($due, $debouncer, $now);
        // A library whose first scan has not started is scanned by nobody but a person, so
        // its folders are dropped here, before a queued scan could take them in.
        $folders = $this->firstScanHold->foldersToScan($this->reachableScanTargets($due), TaskQueueRepository::WATCH_TRIGGER);
        $this->settleCheck()->forget(array_values(array_diff($due, $folders)));
        if ($folders === []) {
            return;
        }

        $files = $this->filesEventsNamed($folders);
        $absorb = $this->owedFolders->addAutomaticFolders($folders, watchedFiles: $files)
            ->log($this->resultHandler, __METHOD__);
        if ($absorb->isSuccess() && $absorb->getValue() > 0) {
            $this->logger->verbose(sprintf(
                'Added %s to waiting library scan #%d.',
                CountFormatter::withNoun(count($folders), 'folder', 'folders'),
                $absorb->getValue(),
            ), LogCategory::forClass(self::class));
            $this->beginSettleChecks($folders, $now);
            return;
        }

        if ($this->fireScan($folders, $files)) {
            $this->beginSettleChecks($folders, $now);
            return;
        }
        $this->settleCheck()->forget($folders);
    }

    /**
     * The paths the events under these folders named, which the scan reads the edge hash of when
     * a file kept its size and modification time. They are the latest
     * `SettingsRegistry::WATCHER_SETTLE_PATHS_PER_FOLDER` of each folder, the ones its settle check
     * keeps. See docs/FILESYSTEM_WATCHING.md "A file replaced in place".
     *
     * @param list<string> $folders
     * @return list<string>
     */
    private function filesEventsNamed(array $folders): array
    {
        $settleCheck = $this->settleCheck();
        $paths = [];
        foreach ($folders as $folder) {
            foreach ([...$settleCheck->awaitingPaths($folder), ...$settleCheck->pathsOf($folder)] as $path) {
                $paths[$path] = true;
            }
        }

        return array_map(strval(...), array_keys($paths));
    }

    /**
     * Looks again at the files behind each due watch scan, and returns the folders whose files
     * stopped changing. The poller is asked about each folder's {@see answeringRoot()}, never a
     * folder under it, because a question open on such a folder held the root's `CloseHandle`
     * until the share answered. A silent folder is not read and is looked at again after its current gap.
     *
     * @return list<string>
     */
    private function lookAtSettlingFiles(float $now): array
    {
        $settleCheck = $this->settleCheck();
        $due = $settleCheck->dueLooks($now);
        if ($due === []) {
            return [];
        }

        $askFor = [];
        foreach ($due as $folder) {
            $askFor[$folder] = $this->answeringRoot($folder);
        }
        $silences = $this->pathAnswerPoller->silentPaths(
            array_values(array_unique($askFor)),
            SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS,
        );

        $settled = [];
        foreach ($due as $folder) {
            $answer = $silences->answerOf($askFor[$folder]);
            // A late answer may be a stat that failed after a long wait, and reading the files
            // would wait as long again in the runner, so the look waits for the next pass.
            if ($answer !== PathAnswer::Answered || $silences->answeredLate($askFor[$folder])) {
                $settleCheck->postpone($folder, $now);
                $this->logger->debug(LogText::path($folder) . ($answer === PathAnswer::Silent
                    ? ' does not answer, so the look at its files waits until it does.'
                    : ' was not checked, so the look at its files waits until it answers.'), LogCategory::forClass(self::class));
                continue;
            }
            $read = $this->readSettleValues($folder, $settleCheck->pathsOf($folder));
            if (!$read['complete']) {
                $settleCheck->postpone($folder, $now);
                continue;
            }
            $outcome = $settleCheck->look($folder, $read['values'], $now);
            if ($outcome === WatchSettleOutcome::Changing) {
                $this->logger->debug(sprintf(
                    'A file under %s changed since the last look, so the watcher looks again in %d s.',
                    LogText::path($folder),
                    $settleCheck->gapSeconds(),
                ), LogCategory::forClass(self::class));
            } elseif ($outcome === WatchSettleOutcome::Settled) {
                $this->logger->debug('The files under ' . LogText::path($folder) . ' stopped changing, so the watcher scans it again.', LogCategory::forClass(self::class));
                $settled[] = $folder;
            } elseif ($outcome === WatchSettleOutcome::UnchangedThroughTail) {
                $this->logger->debug('The files under ' . LogText::path($folder) . ' stayed unchanged after their rescan, so the watcher stops looking at them.', LogCategory::forClass(self::class));
            }
        }

        return $settled;
    }

    /**
     * Records the files behind each folder that went to a scan, so the look one gap later can
     * tell whether the scan read them mid-write. Each folder answered the poller this pass.
     *
     * @param list<string> $folders
     */
    private function beginSettleChecks(array $folders, float $now): void
    {
        $settleCheck = $this->settleCheck();
        foreach ($folders as $folder) {
            $paths = $settleCheck->awaitingPaths($folder);
            if ($paths !== []) {
                $settleCheck->begin($folder, $this->readSettleValues($folder, $paths)['values'], $now);
            }
        }
    }

    /**
     * The size and modification time of each path, where a path that is gone or is a directory
     * reads as absent. The list stops after a read slower than the patience, because that is a
     * share falling silent and the next read would likely block as long.
     *
     * @param list<string> $paths
     * @return array{values: array<string, array{size: int, mtime: int}|null>, complete: bool}
     */
    private function readSettleValues(string $folder, array $paths): array
    {
        $values = [];
        foreach ($paths as $path) {
            $startedAt = $this->monotonicClock->now();
            $values[$path] = self::settleValueOf($path);
            if ($this->monotonicClock->now() - $startedAt > SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS) {
                $this->logger->debug(sprintf(
                    'Reading %s took longer than %d s, so the watcher reads no more files under %s until its next look.',
                    LogText::path($path),
                    (int) SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS,
                    LogText::path($folder),
                ), LogCategory::forClass(self::class));

                return ['values' => $values, 'complete' => false];
            }
        }

        return ['values' => $values, 'complete' => true];
    }

    /**
     * A file's size and modification time read from an open handle, because the Windows SMB
     * client can answer `stat()` on a growing file with a size a minute old, and an open asks
     * the server. A file that refuses the open, such as a local copy that denies read sharing,
     * is read with `stat()`. A path that is gone or is a directory reads as absent.
     *
     * @return array{size: int, mtime: int}|null
     */
    private static function settleValueOf(string $path): ?array
    {
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return null;
        }
        $handle = @fopen($path, 'rb');
        if ($handle !== false) {
            $stat = fstat($handle);
            fclose($handle);
            if ($stat !== false) {
                return ['size' => $stat['size'], 'mtime' => $stat['mtime']];
            }
        }
        $stat = @stat($path);

        return $stat === false ? null : ['size' => $stat['size'], 'mtime' => $stat['mtime']];
    }

    /** The looks for this watcher run, built on first use. */
    private function settleCheck(): WatchSettleCheck
    {
        return $this->settleCheck ??= new WatchSettleCheck($this->currentDebounceSeconds());
    }

    /**
     * Holds back the folders a running file-mutating task is writing into, re-arming their
     * debounce window so each fires once the task is done.
     *
     * A task that rewrites files is a filesystem event source, and every write it makes looks
     * like a user dropping in a new episode. A batch run over a few hundred files therefore
     * debounces its own output into targeted scans of folders whose changes the task already
     * recorded through `FileInstaller` and `OutputFileReconciler`. Those scans find nothing to
     * reconcile, cost real time, and land while the task still holds the database, which is
     * the contention {@see \App\Web\Repositories\FolderInterleavedPaginator} traced. At
     * volume enough distinct folders trip {@see coalesceStorms()} and one full scan of the
     * watched path is queued for work that changed nothing the app did not know.
     *
     * The folders are deferred rather than dropped, which is the safety argument. Dropping
     * would trust the task to have recorded everything it touched, and a task that crashes
     * mid-write records nothing, leaving the folder stale until the next scheduled scan
     * because the events are gone from the pipe. It would also swallow a third party's
     * writes, such as Sonarr importing an episode into a show a task happens to be
     * processing. Deferring keeps both, at the cost of arriving one quiet period later.
     *
     * A scan-family task does not gate. The task keys come from
     * {@see TaskRegistry::mutatingTaskKeys()}, and
     * {@see \App\Tasks\Execution\Models\TaskDefinition::mutatesFiles()} is
     * scope-authoritative, so a system task answers false. A running library scan, whose scope
     * can be an entire library, therefore defers nothing, which is right on both counts: it
     * writes no files, and the watcher's folders wait in the scan already queued through
     * {@see \App\Tasks\Jobs\ScanFoldersOwedRepository::addAutomaticFolders()}.
     *
     * A failed lookup falls through to scanning, because the scan is idempotent and a wrongly
     * skipped one leaves the library stale.
     *
     * @param list<string> $due
     * @return list<string>
     */
    private function deferFoldersATaskIsWriting(array $due, WatchDebouncer $debouncer, float $now): array
    {
        if ($due === []) {
            return [];
        }

        $mutatingTaskKeys = $this->mutatingTaskKeys();
        if ($mutatingTaskKeys === []) {
            return $due;
        }

        $kept = [];
        foreach ($due as $folder) {
            $active = $this->taskQueueRepository
                ->hasActiveJobForPath($folder, $mutatingTaskKeys, null, true)
                ->log($this->resultHandler, __METHOD__);
            if ($active->isSuccess() && $active->getValue()) {
                $debouncer->touch($folder, $now);
                $this->logger->debug(
                    'A running task is writing under ' . LogText::path($folder)
                    . ' — deferring its scan until the task finishes.',
                    LogCategory::forClass(self::class),
                );
                continue;
            }
            $kept[] = $folder;
        }

        return $kept;
    }

    /**
     * The keys of every file-mutating task, looked up once per process.
     *
     * @return string[]
     */
    private function mutatingTaskKeys(): array
    {
        return $this->mutatingTaskKeys ??= $this->taskRegistry->mutatingTaskKeys();
    }

    /**
     * Holds back the due folders whose share does not answer, or whose asking child did not
     * start, re-arming their debounce window so each fires once it answers.
     *
     * {@see reachableScanTargets()} asks the filesystem about each folder from this process,
     * so the poller hears the folder's {@see answeringRoot()} answer first. The poller is asked
     * about that root, and about the folder only when no root holds it, because a question
     * open on a folder under a watched root held the root's `CloseHandle` until the share
     * answered. A folder is deferred rather than dropped, because its events are gone from
     * the pipe and nothing else would scan it.
     *
     * @param list<string> $due
     * @return list<string>
     */
    private function deferFoldersThatDoNotAnswer(array $due, WatchDebouncer $debouncer, float $now): array
    {
        if ($due === []) {
            return [];
        }

        $askFor = [];
        foreach ($due as $folder) {
            $askFor[$folder] = $this->answeringRoot($folder);
        }
        $silences = $this->pathAnswerPoller->silentPaths(
            array_values(array_unique($askFor)),
            SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS,
        );
        if ($silences->allAnswered()) {
            return $due;
        }

        $kept = [];
        foreach ($due as $folder) {
            $answer = $silences->answerOf($askFor[$folder]);
            if ($answer !== PathAnswer::Answered) {
                $debouncer->touch($folder, $now);
                $this->logger->debug(LogText::path($folder) . ($answer === PathAnswer::Silent
                    ? ' does not answer, so its scan waits until it does.'
                    : ' was not checked, so its scan waits until it answers.'), LogCategory::forClass(self::class));
                continue;
            }
            $kept[] = $folder;
        }

        return $kept;
    }

    /**
     * Drops the due folders that sit on storage this machine cannot reach.
     *
     * A deleted folder is not dropped here. A `delete` or `moved_from` event maps to the
     * folder that has stopped existing, and that folder is handed to the scan unchanged,
     * because reconciling it is what the scan is for.
     * {@see \App\Library\Scanner\ScanScopeResolver} keeps a scope directory that is
     * gone from disk whenever the configured library path owning it is still there, and the
     * pipeline's per-path `file_exists()` confirmation then soft-deletes the rows underneath
     * it. Deleting a title reconciles that title and nothing wider.
     *
     * This makes no judgment about the deletion itself. Escalating a vanished folder to its
     * deepest surviving ancestor, so some directory the scanner would accept could be named,
     * turns the deletion of one title into a scan of the genre folder above it, or of the
     * entire library at `title_depth 1`. That is work nobody asked for, and none of it makes
     * the deletion safe, because reconcile reaches the same rows either way on the same
     * evidence. The scanner accepts a missing directory directly, so the enqueuer reports what
     * happened and stops.
     *
     * What is still checked is the one thing the scanner cannot judge from a single path,
     * whether the watched root is still on disk. The scanner's own library-path check would
     * refuse such a folder anyway, and this avoids minting the job that would be refused and
     * says why in the log where the answer is known.
     *
     * It is checked at fire time rather than in {@see WatchEventMapper}, which is pure, and
     * that is when the answer is current: a mount can drop out after the event was recorded,
     * and a folder deleted and re-created inside one debounce window by a rename or an atomic
     * replace is on disk again by now and needs none of this.
     *
     * A folder passes through byte-identical. Everything downstream compares this spelling
     * against stored paths, so re-spelling one here is how a scan comes to match none of the
     * rows it means to reconcile. ScanScopeResolver's note covers the same hazard.
     *
     * @param list<string> $folders
     * @return list<string>
     */
    private function reachableScanTargets(array $folders): array
    {
        $targets = [];
        foreach ($folders as $folder) {
            // A loose film is its own title path, so a target can be a file.
            if (is_dir($folder) || is_file($folder)) {
                $targets[] = $folder;
                continue;
            }

            $root = $this->owningWatchedRoot($folder);
            if ($root === null) {
                // The library settings changed while the folder sat out its debounce
                // window, so nothing here is watched.
                $this->logger->debug(
                    LogText::path($folder) . ' is gone and no watched path covers it any more — nothing to scan.',
                    LogCategory::forClass(self::class),
                );
                continue;
            }

            if (!is_dir($root)) {
                // Loud, because this is the shape of a mount that dropped out from
                // underneath a live watcher, and the silence that follows, with no scans and
                // no errors, is the watcher looking healthy while doing nothing.
                $this->logger->warning(
                    LogText::path($folder) . ' is gone, but so is the watched path it lives under (' . $root
                    . '). Treating this as unreachable storage rather than a deletion, and scanning nothing. '
                    . 'Check that the drive or share is still mounted.',
                    LogCategory::forClass(self::class),
                );
                continue;
            }

            $this->logger->verbose(
                LogText::path($folder) . ' no longer exists — scanning it anyway so the files indexed'
                . ' under it are reconciled as deleted.',
                LogCategory::forClass(self::class),
            );
            $targets[] = $folder;
        }

        return $targets;
    }


    /**
     * The path the poller is asked about before this process touches a folder: the linked
     * folder or the watched path that holds it, where the longest prefix wins, and the folder
     * itself when neither holds it. A linked folder's target can sit on another share than its
     * library, so it answers for the folders below it.
     */
    private function answeringRoot(string $folder): string
    {
        $best = $this->owningWatchedRoot($folder);
        $bestLength = $best === null ? -1 : strlen(PathNormalizer::normalize($best));
        foreach ($this->linkRoots as $link) {
            $length = strlen(PathNormalizer::normalize($link));
            if ($length > $bestLength && PathNormalizer::isDescendantOrSelf($folder, $link)) {
                $best = $link;
                $bestLength = $length;
            }
        }

        return $best ?? $folder;
    }

    /**
     * The watched path that owns a folder, where the longest prefix wins, which is the rule
     * {@see WatchEventMapper} used to derive the folder. It is null when no watched path
     * contains it.
     */
    private function owningWatchedRoot(string $folder): ?string
    {
        $best = null;
        $bestLength = -1;
        foreach ($this->targets as $target) {
            $root = PathNormalizer::normalize($target['path']);
            if ($root === '' || !PathNormalizer::isDescendantOrSelf($folder, $root)) {
                continue;
            }
            $length = strlen($root);
            if ($length > $bestLength) {
                $best = $target['path'];
                $bestLength = $length;
            }
        }

        return $best;
    }

    /**
     * Enqueues a targeted library scan of the given folders as one job. It is best-effort, so
     * a failure is logged and never retried, and a launch that does nothing is logged at debug
     * because the queue already holds the same work. It returns true when the queue holds a scan
     * of the folders, launched now or already there.
     *
     * @param list<string> $folders
     * @param list<string> $files The paths the events named, see {@see filesEventsNamed()}
     */
    private function fireScan(array $folders, array $files = []): bool
    {
        if ($folders === []) {
            return false;
        }

        $launch = $this->taskHandler->launch([
            'task_key'        => $this->taskRegistry->scanKeyFor('scan'),
            'target_paths'   => $folders,
            'trigger_source' => TaskQueueRepository::WATCH_TRIGGER,
            'scan_gates'     => 'scan',
            TaskHandler::WATCHED_FILES_INPUT => $files,
        ])->log($this->resultHandler, __METHOD__);

        $pathLabel = count($folders) === 1 ? $folders[0] : CountFormatter::format(count($folders)) . ' paths';
        if ($launch->isFailureOrNoOp()) {
            // getStatus() rather than isFailure(), because the isFailureOrNoOp() narrowing
            // to never trips PHPStan's ImpossibleCheckType analysis of isFailure().
            if ($launch->getStatus() === ResultStatus::Failure) {
                $this->logger->warning('Scan launch failed for ' . LogText::name($pathLabel) . ': ' . $launch->getMessage(), LogCategory::forClass(self::class));
                return false;
            }
            $this->logger->debug('Scan already active for ' . LogText::name($pathLabel) . ' — skipped.', LogCategory::forClass(self::class));
            return true;
        }
        $this->logger->verbose('Enqueued watch-triggered scan of ' . LogText::name($pathLabel) . '.', LogCategory::forClass(self::class));

        return true;
    }

    /**
     * The present targets and linked folders that fit under the kernel's inotify watch limit,
     * filled path by path in library order through {@see WatchLimitFill}.
     *
     * Each target is counted with the linked folders under it, in a child, see
     * {@see WatchScopeCounter}, and the count stops just past the limit, so a huge library does
     * not make the walk unbounded. A count is reused until its scope or the limit changes,
     * because the walk is the most expensive thing this duty does and the host's uptime recycle
     * measures again daily. The fill is repeated only when the present scope, the limit or the
     * paths the kernel refused change, so a pass that changes none of them walks nothing.
     *
     * Every fill is written to {@see WatchScopeRecord}, which Settings, Status and the Libraries
     * list read, and each path it leaves out is warned about once. A backend without a watch
     * limit, or a limit this host does not report, keeps every present path and counts nothing.
     *
     * @param list<array{path: string, title_depth: int, title_folder_exceptions?: list<TitleFolderException>}> $present
     * @param list<string> $links
     * @return array{0: list<array{path: string, title_depth: int, title_folder_exceptions?: list<TitleFolderException>}>, 1: list<string>}
     */
    private function fitToWatchLimit(array $present, array $links): array
    {
        $limit = $this->backendFactory->limitsWatches() ? $this->capability->maxUserWatches() : null;
        if ($limit === null || $limit <= 0) {
            $this->directoryCountLabel = null;
            $this->unfitPaths = [];
            $this->filledLimit = null;
            $this->fitTargets = $present;
            $this->fitLinks = $links;

            return [$present, $links];
        }
        if ($this->evictedPaths !== [] && $this->monotonicClock->now() - $this->evictedAt >= self::DORMANT_FATAL_BACKOFF_SECONDS) {
            $this->evictedPaths = [];
        }
        if ($limit !== $this->filledLimit) {
            // A raised limit may fit a path the kernel refused, and a count that stopped at the
            // old limit is too short to fill against the new one.
            $this->evictedPaths = [];
            $this->pathCounts = array_filter($this->pathCounts, static fn(WatchScopeCount $count): bool => $count->complete);
        }
        $signature = $this->scopeSignature($present, $links) . '@' . $limit . '!' . implode('|', array_keys($this->evictedPaths));
        if ($signature === $this->fillSignature) {
            return [$this->fitTargets, $this->fitLinks];
        }

        $owned = $this->linksByOwner($present, $links);
        $entries = [];
        $counts = [];
        foreach ($present as $target) {
            $path = $target['path'];
            $key = $path . "\n" . implode("\n", $owned[$path]);
            $counts[$key] = $this->pathCounts[$key] ?? $this->scopeCounter->count([$path, ...$owned[$path]], $limit + 1);
            $entries[] = ['path' => $path, 'count' => $counts[$key]];
        }
        $this->pathCounts = $counts;

        $fill = WatchLimitFill::fill($entries, $limit, $this->evictedPaths);
        $fit = array_fill_keys($fill['fit'], true);
        $this->fitTargets = array_values(array_filter($present, static fn(array $target): bool => isset($fit[$target['path']])));
        $this->fitLinks = [];
        $complete = true;
        foreach ($entries as $entry) {
            if (isset($fit[$entry['path']])) {
                array_push($this->fitLinks, ...$owned[$entry['path']]);
                $complete = $complete && $entry['count']->complete;
            }
        }
        $this->directoryCountLabel = (new WatchScopeCount($fill['used'], $complete))->label();
        $this->fillSignature = $signature;
        $this->filledLimit = $limit;
        $this->noteFill($entries, $fill, $limit);

        return [$this->fitTargets, $this->fitLinks];
    }

    /**
     * The linked folders under each target, where the deepest target holding a link owns it.
     *
     * @param list<array{path: string, title_depth: int, title_folder_exceptions?: list<TitleFolderException>}> $targets
     * @param list<string> $links
     * @return array<string, list<string>>
     */
    private function linksByOwner(array $targets, array $links): array
    {
        $owned = [];
        foreach ($targets as $target) {
            $owned[$target['path']] = [];
        }
        foreach ($links as $link) {
            $owner = null;
            $ownerLength = -1;
            foreach ($targets as $target) {
                $length = strlen(PathNormalizer::normalize($target['path']));
                if ($length > $ownerLength && PathNormalizer::isAncestorOrEqualOnDisk($target['path'], $link)) {
                    $owner = $target['path'];
                    $ownerLength = $length;
                }
            }
            if ($owner !== null) {
                $owned[$owner][] = $link;
            }
        }

        return $owned;
    }

    /**
     * Writes a fill to {@see WatchScopeRecord} and logs what changed: a warning for each path it
     * newly leaves out, a note for each path that fits again, and a warning when the paths it
     * keeps use most of the limit.
     *
     * @param list<array{path: string, count: WatchScopeCount}> $entries
     * @param array{fit: list<string>, unfit: list<string>, used: int} $fill
     */
    private function noteFill(array $entries, array $fill, int $limit): void
    {
        $unfit = array_fill_keys($fill['unfit'], true);
        $now = DbClock::now();
        $measures = [];
        foreach ($entries as $entry) {
            $measures[] = new WatchPathMeasure(
                $entry['path'],
                isset($unfit[$entry['path']]) ? WatchPathState::LimitReached : WatchPathState::Watched,
                $entry['count']->directories,
                $entry['count']->complete,
                $limit,
                $now,
            );
        }
        $this->scopeRecord->record($measures, $this->configuredPaths())->log($this->resultHandler, __METHOD__);

        foreach ($measures as $measure) {
            if ($measure->state === WatchPathState::LimitReached && !isset($this->unfitPaths[$measure->path])) {
                $this->logger->warning(sprintf(
                    'Not watching %s, because %s The watcher keeps watching the paths that fit. Raise'
                    . ' fs.inotify.max_user_watches as ' . NameMark::of(SettingsPath::Status->value) . ' shows, or turn monitoring off for a path.',
                    LogText::path($measure->path),
                    isset($this->evictedPaths[$measure->path])
                        ? 'the kernel refused a watch while the watcher started it, so another program of this account holds watches too.'
                        : sprintf(
                            'its %s folders would pass the inotify watch limit of %s, of which the other watched paths use %s.',
                            LogText::name($measure->directoriesLabel()),
                            CountFormatter::format($limit),
                            CountFormatter::format($fill['used']),
                        ),
                ), LogCategory::forClass(self::class));
            } elseif ($measure->state === WatchPathState::Watched && isset($this->unfitPaths[$measure->path])) {
                $this->logger->info(LogText::path($measure->path) . ' fits under the inotify watch limit again, so the watcher watches it.', LogCategory::forClass(self::class));
            }
        }
        $this->unfitPaths = $unfit;

        if ($unfit === [] && $fill['used'] >= (int) ($limit * 0.8)) {
            $this->logger->warning(sprintf(
                'Watching %s folders, which is most of fs.inotify.max_user_watches, %s. A path that grows past it'
                . ' stops being watched. Raise the limit as ' . NameMark::of(SettingsPath::Status->value) . ' shows.',
                CountFormatter::format($fill['used']),
                CountFormatter::format($limit),
            ), LogCategory::forClass(self::class));
        }
    }

    /**
     * Leaves out the last path the fill kept after the kernel refused a watch, and restarts with
     * the rest on the next pass. The kernel limit counts every watch the account holds, so a
     * fill that counted right can still meet it. With no limit to fill against, or no path
     * left, the duty stands down for the long backoff instead.
     *
     * @return Result<null>
     */
    private function leaveOutAfterLimitRefusal(): Result
    {
        $this->child?->stop();
        $this->child = null;
        $last = $this->fitTargets === [] ? null : $this->fitTargets[count($this->fitTargets) - 1]['path'];
        if ($last === null || $this->filledLimit === null) {
            return $this->goDormant(
                'the kernel inotify watch limit was reached',
                self::DORMANT_FATAL_BACKOFF_SECONDS,
                LogLevel::Warning,
            );
        }
        if ($this->evictedPaths === []) {
            $this->evictedAt = $this->monotonicClock->now();
        }
        $this->evictedPaths[$last] = true;
        $this->fillSignature = '';

        return Result::success('Not watching ' . $last . ' after the kernel refused a watch. Restarting with the other paths.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records that nothing is watched, once per change, so the watch-limit row and the Watch
     * column stop naming paths this duty no longer fills.
     */
    private function recordNothingWatched(): void
    {
        if ($this->fillSignature === self::NOTHING_FILLED) {
            return;
        }
        $this->fillSignature = self::NOTHING_FILLED;
        $this->unfitPaths = [];
        $this->fitTargets = [];
        $this->fitLinks = [];
        if ($this->backendFactory->limitsWatches()) {
            $this->scopeRecord->record([], $this->configuredPaths())->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Every configured library path, watched or not, so the record keeps their counts and
     * forgets the paths no library holds.
     *
     * @return list<string>
     */
    private function configuredPaths(): array
    {
        $paths = [];
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            foreach ($library->paths as $libraryPath) {
                $paths[] = $libraryPath->path;
            }
        }

        return $paths;
    }

    /**
     * Logs the watch scope for a spawn, using the count measured for this scope.
     *
     * @param list<string> $paths The targets, then the `$linkCount` linked folders.
     */
    private function logWatchScope(array $paths, int $linkCount = 0): void
    {
        $pathList = implode(', ', $paths);
        $pathCount = CountFormatter::withNoun(count($paths) - $linkCount, 'path', 'paths')
            . ($linkCount > 0 ? ' and ' . CountFormatter::withNoun($linkCount, 'linked folder', 'linked folders') : '');
        $limit = $this->directoryCountLabel === null ? null : $this->capability->maxUserWatches();
        if ($limit === null || $limit <= 0) {
            $this->logger->debug(sprintf('Watching %s: %s', $pathCount, $pathList), LogCategory::forClass(self::class));
            return;
        }

        $this->logger->debug(sprintf(
            'Watching %s, %s folders (limit %d): %s',
            $pathCount,
            LogText::name($this->directoryCountLabel),
            $limit,
            $pathList,
        ), LogCategory::forClass(self::class));
    }

    /**
     * A stable fingerprint of the watched-path set, its paths and layouts, used to detect a
     * library-settings change between passes.
     *
     * @param list<array{path: string, title_depth: int, title_folder_exceptions?: list<TitleFolderException>}> $targets
     */
    private function signature(array $targets): string
    {
        $parts = array_map(
            static fn(array $t): string => $t['path'] . ':'
                . (new TitleFolderLayout($t['title_depth'], $t['title_folder_exceptions'] ?? []))->signature(),
            $targets,
        );
        sort($parts);

        return implode('|', $parts);
    }

    /**
     * The fingerprint of a whole watch scope, the targets with their layouts and the linked
     * folders. With no linked folder it is the targets' own signature.
     *
     * @param list<array{path: string, title_depth: int, title_folder_exceptions?: list<TitleFolderException>}> $targets
     * @param list<string> $linkRoots
     */
    private function scopeSignature(array $targets, array $linkRoots): string
    {
        if ($linkRoots === []) {
            return $this->signature($targets);
        }
        sort($linkRoots);

        return $this->signature($targets) . '#' . implode('|', $linkRoots);
    }

    /** Whether a path names one of the linked folders the current backend watches. */
    private function isLinkRoot(string $path): bool
    {
        if ($path === '') {
            return false;
        }
        foreach ($this->linkRoots as $link) {
            if (PathNormalizer::normalize($path) === PathNormalizer::normalize($link)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $roots */
    private static function isUnderAny(string $path, array $roots): bool
    {
        foreach ($roots as $root) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($root, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Classifies a backend's diagnostic lines, returning true when the kernel refused a watch,
     * on which the caller leaves a path out.
     *
     * Each line logs under the backend's name. "Setting up watches" and "Watches established"
     * are inotifywait's routine startup notices, and inotifywait 4.26 also names each folder it
     * adds a watch for, so all three are logged at debug. The upper-limit failure is
     * noted, and only for a backend with a watch limit, because the caller warns about the
     * path it leaves out. Anything else is logged at warning, or at debug during a streak of failed starts,
     * whose first failure already warned.
     *
     * @param list<string> $errors
     */
    private function handleErrorLines(array $errors, WatchBackend $backend): bool
    {
        $category = $backend->name();
        $fatal = false;
        foreach ($errors as $line) {
            if (stripos($line, 'Setting up watches') !== false) {
                // inotifywait writes this routine startup notice to stderr. It is not a
                // failure and appears on every child start, so capturing it at warning level
                // turns an ordinary boot into a permanent Health column.
                $this->logger->debug($line, $category);
                continue;
            }
            if (stripos($line, 'Watches established') !== false) {
                $this->logger->debug($line, $category);
                continue;
            }
            if (str_starts_with($line, 'Watching new directory ')) {
                $this->logger->debug($line, $category);
                continue;
            }
            if ($backend->hasWatchLimit() && preg_match('/upper limit on inotify watches/i', $line) === 1) {
                // A notice, because the caller leaves a path out and warns about it by name,
                // and Settings → Status gives the commands that raise the limit.
                $this->logger->notice(
                    'The kernel refused an inotify watch: ' . trim($line),
                    LogCategory::forClass(self::class),
                );
                $fatal = true;
                continue;
            }
            if ($this->consecutiveChildFailures > 0) {
                $this->logger->debug($line, $category);
                continue;
            }
            $this->logger->warning($line, $category);
        }

        return $fatal;
    }
}
