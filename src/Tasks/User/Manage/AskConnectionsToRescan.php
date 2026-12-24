<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseVerdict;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerCommandFailureReason;
use App\MediaManager\MediaManagerLibraryRescans;
use App\MediaManager\MediaManagerNoItemReason;
use App\MediaManager\MediaManagerOwedReads;
use App\MediaManager\MediaManagerTitles;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\MediaServerNotifier;
use App\MediaServer\Notify\RescanConnections;
use App\Tasks\Batch\Contracts\RunCompletionProcessorInterface;
use App\Tasks\Batch\Contracts\SettlesFoldersInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\TaskOptionValidator;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\RunWait;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\System\MediaManagerRescanHold;
use App\Tasks\System\MediaManagerRescanLauncher;
use App\Tasks\System\RescanAsks;
use App\Tasks\System\TitleWait;

/**
 * Asks the connections that cover each title to look at its folder again.
 *
 * Each title is asked about once, in `beforeBatch()`, and its files share the outcome. The
 * media servers are asked first and never waited on. The media manager is waited on, and when
 * the run ends one Get Latest from Media Managers run reads what it found. A connection's Scan
 * Requests choice is not read, because a person who runs this asked for the rescan.
 *
 * With Skip Files in Use on, a title holding a file in use waits, and the run says what holds
 * it. A run whose every title waits goes back to the queue through {@see RunWait} and looks
 * again as the same run, so one wait is one row on the task list. A run that asked about other
 * titles hands its waiting ones to {@see MediaManagerRescanLauncher::queueHeld()}, and a title
 * another run already waits for is left to that run. One held past the launcher's limit is
 * rescanned whatever is in use.
 *
 * A whole library path costs one request per connection and is not waited on. See
 * docs/MEDIA_MANAGERS.md "Rescan and rename".
 */
#[ReadsConnections(through: [ConnectionRunWatch::class], one: 'its titles were not rescanned', many: 'their titles were not rescanned')]
#[Task(
    resultProfile: TaskResultProfile::Inspection,
    resultWords  : ['blocked' => 'not rescanned'],
    key          : 'eb7dd9e5',
    label        : 'Ask Connections to Rescan',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    changesConnectedApps : true,
    description  : 'Each connection that covers a title is asked to look at its folder again, and Tabularr then reads what the media managers found.',
    icon         : 'fa-satellite-dish',
    category     : 'connections',
    defaults     : [
        'skip_processed'       => false,
        'check_file_use'       => false,
        self::ASK_MEDIA_MANAGERS => true,
        self::ASK_MEDIA_SERVERS  => true,
        self::ASKED_BY_TABULARR  => false,
    ],
    optionsSchema: [
        [
            'key'         => self::ASK_MEDIA_MANAGERS,
            'type'        => 'checkbox',
            'label'       => 'Ask Media Managers',
            'description' => 'The media manager that covers a title rescans it, and the run waits until it finishes.',
            'folded'      => true,
        ],
        [
            'key'         => self::ASK_MEDIA_SERVERS,
            'type'        => 'checkbox',
            'label'       => 'Ask Media Servers',
            'description' => 'The media servers that cover a title scan its folder.',
            'folded'      => true,
        ],
        [
            'key'              => self::ASKED_BY_TABULARR,
            'type'             => 'checkbox',
            'label'            => 'Skip New Artists',
            'description'      => 'Lidarr adds no artist whose files it finds. Tabularr turns this on for a run it starts by itself.',
            'showInTaskPicker' => false,
        ],
    ],
    mutatesFiles : false,
    requiredConnections: [ConnectionRole::MediaManager, ConnectionRole::MediaServer],
    anyRequiredConnection: true,
    reportUnit: ReportUnit::Title,
)]
final class AskConnectionsToRescan extends AbstractBatchProcessor implements RunCompletionProcessorInterface, SettlesFoldersInterface, TaskOptionValidator
{
    public const string ASK_MEDIA_MANAGERS = 'ask_media_managers';
    public const string ASK_MEDIA_SERVERS = 'ask_media_servers';

    /**
     * Whether Tabularr started the run by itself, as after a scan found a file a media manager does
     * not list. {@see MediaManagerRescanLauncher::runOptions()} sets it. The trigger source does not
     * say it, because a title a person's run hands on to wait is queued as `auto` too.
     */
    public const string ASKED_BY_TABULARR = 'asked_by_tabularr';

    #[SkipReason(when: 'The file sits directly in a library root, or outside every library, so it has no title folder to rescan.', blocked: true)]
    private const string NO_TITLE_FOLDER = 'The file is not inside a title folder';

    #[SkipReason(when: 'The file is outside the title its batch asked about. A run in title batches, the task\'s default, never gives it.')]
    private const string NOT_IN_TITLE = 'Not part of the title asked about';

    #[SkipReason(when: 'No connection the run asks covers the title, or the media manager that does has no title at its folder. Its answer follows the reason.', blocked: true)]
    private const string NO_CONNECTION = 'No connection could be asked';

    #[SkipReason(when: 'The media manager gives no answer before the wait ends. The rescan may still finish there.', blocked: true)]
    private const string RESCAN_UNFINISHED = 'The rescan did not finish';

    #[SkipReason(when: 'Skip Files in Use is on and another file or folder of the title is in use, such as a copy still arriving. The sentence that follows names what holds the title, and the run looks at it again once that settles.')]
    private const string TITLE_WAITS = 'The title waits for a file in use';

    #[SkipReason(when: '*Skip Files in Use* is on, a file of the title is in use, and another run already waits for the title, so this run leaves it to that one.')]
    private const string WAITS_IN_RUN = 'Task run {run} already waits for the title';

    #[SkipReason(when: '*Skip Files in Use* is on, a file of the title is in use, and another run sent the rescan because the title had been held for 12 hours while this run waited.')]
    private const string SENT_AT_LIMIT = 'Its rescan was sent while this run waited';

    /** The outcome every file of the current title shares. */
    private ?ProcessOutcome $titleOutcome = null;

    /** @var array<string, string> Rescanned title paths, keyed by their on-disk key. */
    private array $rescannedTitles = [];

    /** @var array<string, TitleWait> The titles this run waits for, keyed by their on-disk key. */
    private array $waits = [];

    /** Whether the run asked a connection about a title, or tried to, so it has a result to keep. */
    private bool $asksSent = false;

    /** @var list<string> What holds each title the run ended without, as the sentences its closing line adds. */
    private array $waitSentences = [];

    /** @var array<string, MediaManagerRescanHold> The holds the run recorded, keyed by the title's on-disk key. */
    private array $holds = [];

    /** @var array<string, bool> Whether each title tried past the limit is done with, keyed by its on-disk key. False means its media manager did not take the rescan. */
    private array $pastLimit = [];

    /** Whether the last title's rescan reached a connection. False is a media manager that did not take it, and null a title with nothing to ask. */
    private ?bool $rescanSent = null;

    /** @var list<string> The names of the connections the run asked, or would ask in a dry run. */
    private array $asked = [];

    /** @var list<string> Why a connection was not asked about a whole library path, as sentences. */
    private array $notAsked = [];

    public function __construct(
        Config                              $config,
        LoggerInterface                     $logger,
        ResultHandler                       $resultHandler,
        private readonly TitlePathResolver  $titlePathResolver,
        private readonly MediaManagerTitles $titles,
        private readonly MediaManagerLibraryRescans $libraryRescans,
        private readonly MediaServerNotifier $mediaServerNotifier,
        private readonly RescanConnections  $connections,
        private readonly TaskHandler        $taskHandler,
        private readonly TaskRegistry       $taskRegistry,
        private readonly MediaManagerOwedReads $owedReads,
        private readonly ProcessState       $processState,
        private readonly MediaManagerRescanLauncher $rescanLauncher,
        private readonly TaskRunOptions     $taskRunOptions,
        private readonly TaskDeadline       $deadline,
        private readonly RunWait            $runWait,
        private readonly DateFormatterFactory $dateFormatters,
        /**
         * The run's watch over the media managers, which the closing line names a manager from
         * when it did not answer or the connection monitor holds it unavailable. Optional for the
         * tests, and the container names it.
         */
        private readonly ?ConnectionRunWatch $runWatch = null,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** @param array<string, mixed> $options */
    #[\Override]
    public static function optionRefusal(array $options): ?string
    {
        return Cast::toBool($options[self::ASK_MEDIA_MANAGERS] ?? true) || Cast::toBool($options[self::ASK_MEDIA_SERVERS] ?? true)
            ? null
            : NameMark::fromStars('Turn on *Ask Media Managers* or *Ask Media Servers*.');
    }

    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return BatchMode::TITLE;
    }

    /** Drops what a run that ended before {@see afterRun()} left, because a worker drains many runs through one instance. */
    #[\Override]
    public function prepareDiscovery(): Result
    {
        $this->rescannedTitles = [];
        $this->waits = [];
        $this->asksSent = false;
        $this->waitSentences = [];
        $this->holds = [];
        $this->pastLimit = [];

        return parent::prepareDiscovery();
    }

    /**
     * Asks about each whole library path among the folders, and keeps the folders below one. A
     * run whose filters take part of the files goes title by title.
     *
     * @param list<string> $folders
     * @return list<string>
     */
    #[\Override]
    public function settleFolders(array $folders): array
    {
        $this->asked = [];
        $this->notAsked = [];
        if ($this->filtersFiles()) {
            return $folders;
        }

        $whole = [];
        $rest = [];
        foreach ($folders === [] && $this->runOptions->isRunAll() ? array_column($this->connections->allPaths(), 'path') : $folders as $folder) {
            $under = $this->connections->pathsUnder($folder);
            if ($under === []) {
                $rest[] = $folder;
            }
            foreach ($under as $path) {
                $whole[PathNormalizer::onDiskKey($path->path)] = $path;
            }
        }
        if ($whole !== []) {
            $this->askWholePaths(array_values($whole));
        }

        return $rest;
    }

    #[\Override]
    public function leftFoldersUnsettled(): bool
    {
        return $this->notAsked !== [];
    }

    #[\Override]
    public function closingSentence(): ?string
    {
        $sentence = self::closingSentenceOf($this->runOptions->isDryRun(), $this->asked, $this->notAsked);

        return $this->waitSentences === [] ? $sentence : trim(($sentence ?? '') . ' ' . implode(' ', $this->waitSentences));
    }

    /**
     * The run's closing sentence from the connections and titles it asked, or in a dry run would
     * ask, and the sentences that say why a connection was not asked, or null when there is none.
     * It names at most three of each and counts the rest, because the Task Dashboard row shows it
     * and each title's row in Run Info names what was asked about it.
     *
     * @param list<string> $asked
     * @param list<string> $notAsked
     */
    public static function closingSentenceOf(bool $dryRun, array $asked, array $notAsked): ?string
    {
        $notAsked = array_values(array_unique($notAsked));
        $sentences = array_slice($notAsked, 0, ListWords::LISTED);
        $more = count($notAsked) - count($sentences);
        if ($more > 0) {
            $sentences[] = CountFormatter::withNoun($more, 'more connection was', 'more connections were') . ' not asked.';
        }
        $names = array_values(array_unique($asked));
        if ($names !== []) {
            array_unshift($sentences, ($dryRun ? 'Would ask connections to rescan: ' : 'Asked connections to rescan: ') . ListWords::bounded($names) . '.');
        }

        return $sentences === [] ? null : implode(' ', $sentences);
    }

    #[\Override]
    protected function beforeBatch(BatchContext $batch): void
    {
        $this->titleOutcome = null;
        $this->recordDeferredTitles();
        $files = $batch->getTaskRunFiles();
        if ($files === []) {
            return;
        }

        $titlePath = $this->titlePathResolver->getTitlePath($files[0]->getRealPath());
        if ($titlePath === '') {
            $this->titleOutcome = self::skipped(TaskSkip::of(self::NO_TITLE_FOLDER));
        } else {
            $this->titleOutcome = $this->heldOutcome($titlePath) ?? $this->askAbout($titlePath);
        }
        // The title is the task's row, and its files carry the title's outcome.
        if ($this->titleOutcome->report !== null) {
            $this->reportUnit($files[0], $this->titleOutcome->report);
        }
    }

    /**
     * The outcome of a title that waits for a file in use, with Skip Files in Use on, or null
     * for one that does not. Any folder or file below the title that the launcher finds in use
     * holds it, because a copy in progress writes files the scan has not indexed yet, and so does
     * a file admission deferred. Only those paths are in use: the title's other files are free,
     * so they are skipped while the title waits and never counted as deferred. A title another
     * run waits for is left to that run. A title held past the launcher's limit is rescanned now,
     * and one whose rescan another run sent at the limit is left.
     */
    private function heldOutcome(string $titlePath): ?ProcessOutcome
    {
        if (!$this->runOptions->isCheckFileUse()) {
            return null;
        }
        $key = PathNormalizer::onDiskKey($titlePath);
        $deferred = $this->deferredTitles()[$key]['files'] ?? [];
        $wait = $this->titleWait($titlePath, $deferred);
        if ($wait === null) {
            if (!$this->runOptions->isDryRun()) {
                $this->rescanLauncher->endHold($titlePath);
            }

            return null;
        }
        $sentence = $wait->sentence($this->askNames($titlePath));
        $waiting = $this->runWaitingFor($titlePath);
        if ($waiting !== null) {
            $this->logger->info($sentence . ' Task run #' . $waiting . ' already waits for it, so this run leaves it to that run.', LogCategory::forClass(self::class));

            return self::skipped(TaskSkip::of(self::WAITS_IN_RUN, run: '#' . $waiting)->withDetail(FileReportDetail::text($sentence)));
        }

        $hold = $this->hold($titlePath);
        if ($hold->answered) {
            return self::skipped(TaskSkip::of(self::SENT_AT_LIMIT));
        }
        if ($hold->pastLimit !== null) {
            $outcome = $this->rescanPastLimit($titlePath, $deferred[0] ?? $wait->firstPath(), $hold->pastLimit);
            if ($this->pastLimit[$key] ?? false) {
                return $outcome;
            }
        }
        $this->waits[$key] = $wait;
        $this->logger->info($sentence, LogCategory::forClass(self::class));

        return self::skipped(TaskSkip::of(self::TITLE_WAITS)->withDetail(FileReportDetail::text($sentence)));
    }

    /**
     * What holds the title, from a walk of its folder. A file admission deferred that reads free
     * by now still holds it until the run looks again, because the walk came a moment later.
     *
     * @param list<string> $deferred
     */
    private function titleWait(string $titlePath, array $deferred): ?TitleWait
    {
        $wait = $this->rescanLauncher->titleWait($titlePath);
        if ($wait !== null || $deferred === []) {
            return $wait;
        }

        return new TitleWait($titlePath, array_map(
            static fn(string $path): array => ['path' => $path, 'folder' => false, 'verdict' => FileUseVerdict::inUse('admission', 'deferred when the run reached it')],
            $deferred,
        ));
    }

    /** The run that already waits for the title, other than this one, or null. A dry run waits for none. */
    private function runWaitingFor(string $titlePath): ?int
    {
        return $this->runOptions->isDryRun() ? null : $this->rescanLauncher->runWaitingFor($titlePath, $this->asks(), self::jobId());
    }

    /**
     * The names of the connections the run asks about the title once it is free.
     *
     * @return list<string>
     */
    private function askNames(string $titlePath): array
    {
        return $this->connections->namesCovering([$titlePath], $this->asksMediaManagers(), $this->asksMediaServers());
    }

    private static function jobId(): int
    {
        return max(0, (int) getenv('TASK_JOB_ID'));
    }

    /**
     * Records the hold of each title a file admission deferred holds, as the run reaches it, so
     * a run that waits long on its other titles does not start the count late.
     */
    private function recordDeferredTitles(): void
    {
        foreach ($this->runOptions->isCheckFileUse() ? $this->deferredTitles() : [] as $title) {
            $this->hold($title['path']);
        }
    }

    /** Records the title's hold once per run. A dry run records nothing and holds the title. */
    private function hold(string $titlePath): MediaManagerRescanHold
    {
        if ($this->runOptions->isDryRun()) {
            return new MediaManagerRescanHold();
        }

        return $this->holds[PathNormalizer::onDiskKey($titlePath)] ??= $this->rescanLauncher->hold($titlePath, $this->asks());
    }

    /**
     * Rescans a title held past the limit. One whose media manager did not take the rescan stays
     * held, and the attempt counts as no ask the run sent, so a run whose every title still waits
     * looks again as the same run rather than ending with errors and handing the title to a new run,
     * which a media manager that stays down would repeat every {@see MediaManagerRescanLauncher::OTHER_USE_WAIT_SECONDS}.
     */
    private function rescanPastLimit(string $titlePath, string $busy, int $heldFor): ProcessOutcome
    {
        $sentBefore = $this->asksSent;
        $this->asksSent = true;
        $this->rescanLauncher->sendingPastLimit($titlePath, $this->asks());
        $outcome = $this->askAbout($titlePath);
        $done = $this->rescanSent !== false;
        if (!$done) {
            $this->asksSent = $sentBefore;
        }
        $this->pastLimit[PathNormalizer::onDiskKey($titlePath)] = $done;
        if ($this->rescanSent === true) {
            $this->logger->info(sprintf(
                'Rescanned %s although %s is in use, because its rescan had been held for %s.',
                LogText::path($titlePath),
                LogText::path($busy),
                DurationFormatter::words($heldFor),
            ), LogCategory::forClass(self::class));
        }
        $this->rescanLauncher->sentPastLimit($titlePath, $this->asks(), $done);

        return $outcome;
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return $this->titleOutcome === null ? ItemResult::skipped(TaskSkip::of(self::NOT_IN_TITLE)) : Result::successWithObject($this->titleOutcome);
    }

    /**
     * Lets the titles held for a file in use wait, or rescans one held past the limit, records
     * every title the run rescanned, so a scan does not ask for it again, and queues one read of
     * the media managers over them.
     */
    #[\Override]
    public function afterRun(): void
    {
        $this->queueHeldTitles();

        $titles = array_values($this->rescannedTitles);
        $this->rescannedTitles = [];
        if ($titles === []) {
            return;
        }

        $this->owedReads->markRescanned($titles);
        $this->taskHandler->launch([
            'task_key'        => $this->taskRegistry->scanKeyFor('force-populate-servarr'),
            'target_paths'   => $titles,
            'trigger_source' => 'auto',
            'scan_gates'     => 'force-populate-servarr',
        ])->log($this->resultHandler, __METHOD__);
    }

    /**
     * Lets the titles held for a file in use wait. A run that asked about no other title goes
     * back to the queue through {@see RunWait} and looks at them again as the same run, when the
     * first of them settles. A run that asked about others keeps its results and hands the
     * waiting titles to the launcher, which a run that already waits for one of them joins. A
     * title whose every file admission deferred, such as a film being played, forms no batch, so
     * it is reached here alone. One held past the limit is rescanned now, and past the run's time
     * limit no rescan is sent and the title waits.
     */
    private function queueHeldTitles(): void
    {
        if ($this->runOptions->isDryRun()) {
            $this->closeDryRun();

            return;
        }
        $this->recordDeferredTitles();
        foreach ($this->deferredTitles() as $key => $title) {
            if (isset($this->waits[$key]) || isset($this->pastLimit[$key])) {
                continue;
            }
            // The run that waits for the title looks at these files again, so nobody has to.
            if ($this->runWaitingFor($title['path']) !== null) {
                $this->processState->markDeferredRetried();
                continue;
            }
            $hold = $this->holds[$key] ?? new MediaManagerRescanHold();
            if ($hold->answered) {
                $this->logger->verbose('Not held again: the rescan of ' . LogText::path($title['path']) . ' was sent while this run waited.', LogCategory::forClass(self::class));
                continue;
            }
            $wait = $this->titleWait($title['path'], $title['files']);
            if ($wait === null) {
                continue;
            }
            if ($hold->pastLimit !== null && !$this->deadline->runLimitReached()) {
                $this->rescanPastLimit($title['path'], $title['files'][0] ?? $wait->firstPath(), $hold->pastLimit);
                if ($this->pastLimit[$key] ?? false) {
                    continue;
                }
            }
            $this->waits[$key] = $wait;
            $this->logger->info($wait->sentence($this->askNames($title['path'])), LogCategory::forClass(self::class));
        }

        $waits = $this->waits;
        $this->waits = [];
        $this->holds = [];
        $this->pastLimit = [];
        if ($waits === []) {
            return;
        }
        $held = [];
        $sentences = [];
        foreach ($waits as $wait) {
            $held[$wait->titlePath] = $wait->paths();
            $sentences[] = $wait->sentence($this->askNames($wait->titlePath));
        }

        if (!$this->asksSent && !$this->deadline->runLimitReached()) {
            $at = time() + $this->rescanLauncher->looksAgainIn($held, $this->asks());
            // A media manager that did not take a rescan past the limit leads, because it is what the run now waits for.
            $lead = $this->runWatch?->sentences('its titles were not rescanned', 'their titles were not rescanned') ?? '';
            $this->runWait->waitUntil($at, trim($lead . ' ' . implode(' ', $sentences)) . ' This run looks again at ' . $this->timeOfDay($at) . '.');

            return;
        }

        $queued = $this->rescanLauncher->queueHeld($held, options: $this->askOptions())->log($this->resultHandler, __METHOD__);
        if ($queued->isSuccess() || $queued->isNoOp()) {
            $this->processState->markDeferredRetried();
            $this->waitSentences = [...$sentences, count($waits) === 1 ? 'Another run waits for it.' : 'Another run waits for them.'];
            $this->processState->setClosingNote(implode(' ', $this->waitSentences));
            $this->logger->info(sprintf(
                'Handed %s with a file in use to the run that waits for it, to rescan once the file settles.',
                CountFormatter::withNoun(count($held), 'title', 'titles'),
            ), LogCategory::forClass(self::class));
        }
    }

    /**
     * A dry run waits for nothing, and says what a real run would wait for, which also looks at
     * the files in use again by itself.
     */
    private function closeDryRun(): void
    {
        $sentences = [];
        foreach ($this->waits as $wait) {
            $sentences[] = $wait->sentence($this->askNames($wait->titlePath));
        }
        $this->waits = [];
        $this->waitSentences = $sentences;
        if ($sentences !== []) {
            $this->processState->markDeferredRetried();
            $this->processState->setClosingNote(implode(' ', $sentences));
        }
    }

    /** The time of day a person reads, as "3:42 PM", in the configured timezone. */
    private function timeOfDay(int $at): string
    {
        return $this->dateFormatters->create()->dateAndTime($at)['time'] ?? date('H:i', $at);
    }

    /**
     * The titles of the files this run deferred because they were in use, keyed by their
     * on-disk key, each with its title path and those files.
     *
     * @return array<string, array{path: string, files: list<string>}>
     */
    private function deferredTitles(): array
    {
        $titles = [];
        foreach ($this->processState->getDeferredPaths() as $path) {
            $titlePath = $this->titlePathResolver->getTitlePath($path);
            if ($titlePath === '') {
                continue;
            }
            $key = PathNormalizer::onDiskKey($titlePath);
            $titles[$key] ??= ['path' => $titlePath, 'files' => []];
            $titles[$key]['files'][] = $path;
        }

        return $titles;
    }

    /**
     * Asks the title's media servers, then its media manager, and waits for the manager. A
     * manager with nothing to ask is no failure while a media server was asked, so its answer
     * follows the summary.
     */
    private function askAbout(string $titlePath): ProcessOutcome
    {
        $this->asksSent = true;
        $servers = match (true) {
            !$this->asksMediaServers() => [],
            $this->runOptions->isDryRun() => $this->connections->namesCovering([$titlePath], mediaManagers: false),
            default => $this->mediaServerNotifier->rescanOnRequest([$titlePath]),
        };
        $this->asked = [...$this->asked, ...$servers];
        $this->rescanSent = $servers === [] ? null : true;
        if (!$this->asksMediaManagers()) {
            return $this->asksDone($servers);
        }

        $resolved = $this->titles->resolveTitle($titlePath)->log($this->resultHandler, __METHOD__);
        if (!$resolved->isSuccess()) {
            if ($resolved->isFailure() && !$resolved->isInvalidArgumentFailure() && $resolved->getFailureReason() !== MediaManagerNoItemReason::NotMatched) {
                $this->rescanSent = false;
            }

            return $this->asksDone($servers, $resolved->getMessage());
        }

        $title = $resolved->getValue();
        $names = [$title->displayName(), ...$servers];
        if ($this->runOptions->isDryRun()) {
            $this->asked = [$title->displayName(), ...$this->asked];

            return $this->asksDone($names);
        }

        // A rescan with no answer may still finish, so the title is skipped. One that ended
        // unsuccessfully failed.
        $rescanned = $this->titles
            ->rescanAndWait($title, mayAddTitles: !$this->isAskedByTabularr())
            ->log($this->resultHandler, __METHOD__);
        $this->rescanSent = match (true) {
            !$rescanned->isFailure(), $rescanned->isRuntimeFailure() => true,
            $rescanned->isInvalidArgumentFailure() => $this->rescanSent,
            default => $rescanned->getFailureReason() === MediaManagerCommandFailureReason::RanUnsuccessfully,
        };
        if ($rescanned->isRuntimeFailure()) {
            return ProcessOutcome::skipped()->withReport(self::withServers(
                TaskSkip::of(self::RESCAN_UNFINISHED)->withDetail(FileReportDetail::output($rescanned->getMessage())),
                $servers,
            ));
        }
        if ($rescanned->isFailure()) {
            return ProcessOutcome::failed()->withReport(FileReport::failure(Result::commandFailure('The rescan did not finish')->withCause($rescanned)->log($this->resultHandler, __METHOD__)));
        }

        $this->rescannedTitles[PathNormalizer::onDiskKey($titlePath)] = $titlePath;
        $this->asked = [$title->displayName(), ...$this->asked];

        return $this->asksDone($names);
    }

    /**
     * The outcome of a title whose named connections were asked, or the reason none was.
     *
     * @param list<string> $names
     */
    private function asksDone(array $names, string $managerAnswer = ''): ProcessOutcome
    {
        if ($names === []) {
            $skip = TaskSkip::of(self::NO_CONNECTION);

            return ProcessOutcome::skipped()->withReport($managerAnswer === '' ? $skip : $skip->withDetail(FileReportDetail::output($managerAnswer)));
        }
        $asked = FileReportDetail::text(ListWords::joined($names));
        if ($this->runOptions->isDryRun()) {
            return ProcessOutcome::wouldChange()->withReport(FileReport::summary('Would ask connections to rescan')->withDetail($asked));
        }
        $report = FileReport::summary('Asked connections to rescan')->withDetail($asked);

        return ProcessOutcome::evaluated()->withReport($managerAnswer === '' ? $report : $report->withDetail(FileReportDetail::output($managerAnswer)));
    }

    /** @param list<string> $servers */
    private static function withServers(TaskSkip $skip, array $servers): TaskSkip
    {
        return $servers === [] ? $skip : $skip->withDetail(FileReportDetail::output('Asked connections to rescan: ' . ListWords::joined($servers) . '.'));
    }

    /** @param list<LibraryPath> $paths */
    private function askWholePaths(array $paths): void
    {
        if ($this->asksMediaManagers()) {
            foreach ($this->connections->mediaManagersOf($paths) as $connection) {
                $this->askForWholeLibrary($connection);
            }
        }
        if (!$this->asksMediaServers()) {
            return;
        }
        $folders = array_column($paths, 'path');
        $servers = $this->runOptions->isDryRun()
            ? $this->connections->namesCovering($folders, mediaManagers: false)
            : $this->mediaServerNotifier->rescanOnRequest($folders);
        $this->asked = [...$this->asked, ...$servers];
        if ($this->asked === [] && $this->notAsked === []) {
            $this->notAsked[] = 'No connection covers these folders.';
        }
    }

    /**
     * Sends one rescan of everything the media manager holds and does not wait for it. A
     * manager moving titles is not asked, because the rescan would record the files the move
     * is still copying.
     */
    private function askForWholeLibrary(Connection $connection): void
    {
        $name = RescanConnections::nameOf($connection);
        $rescan = $this->libraryRescans->forType($connection->type);
        if ($rescan === null) {
            return;
        }
        if ($this->runOptions->isDryRun()) {
            $this->asked[] = $name;

            return;
        }
        // The closing line leads with a manager the run does not ask, and why, once.
        if (!$this->mayAsk($connection)) {
            return;
        }

        $move = $rescan->runningMove($connection)->log($this->resultHandler, __METHOD__);
        if (!$move->isSuccess()) {
            if ($this->mayAsk($connection)) {
                $this->notAsked[] = $name . ' could not be asked: ' . $move->getMessage();
            }

            return;
        }
        if ($move->getValue() !== '') {
            $this->notAsked[] = $name . ' is moving titles, so it was not asked.';

            return;
        }

        $sent = $rescan->rescanLibrary($connection)->log($this->resultHandler, __METHOD__);
        if (!$sent->isSuccess()) {
            if ($this->mayAsk($connection)) {
                $this->notAsked[] = $name . ' could not be asked: ' . $sent->getMessage();
            }

            return;
        }
        $this->asked[] = $name;
    }

    /**
     * Whether the run may ask the media manager: not one that did not answer earlier in the run or
     * that the connection monitor holds unavailable, which the closing line names instead. A
     * request that fails changes the answer, so it is read again after each request.
     *
     * @phpstan-impure
     */
    private function mayAsk(Connection $connection): bool
    {
        return $this->runWatch?->mayAsk($connection->id) ?? true;
    }

    /** Whether the run's filters take part of the files, so a whole path is not what it asks about. */
    private function filtersFiles(): bool
    {
        $options = $this->runOptions;

        return [
            ...$options->getIncludeExtensions(), ...$options->getExcludeExtensions(),
            ...$options->getIncludeFilenames(), ...$options->getExcludeFilenames(),
            ...$options->getIncludePaths(), ...$options->getExcludePaths(),
        ] !== [];
    }

    /** @return array<string, bool> */
    private function askOptions(): array
    {
        return [
            self::ASK_MEDIA_MANAGERS => $this->asksMediaManagers(),
            self::ASK_MEDIA_SERVERS  => $this->asksMediaServers(),
            self::ASKED_BY_TABULARR  => $this->isAskedByTabularr(),
        ];
    }

    private function isAskedByTabularr(): bool
    {
        return Cast::toBool($this->taskRunOptions->get(self::ASKED_BY_TABULARR, false), false);
    }

    private function asks(): RescanAsks
    {
        return RescanAsks::fromOptions($this->askOptions());
    }

    private function asksMediaManagers(): bool
    {
        return Cast::toBool($this->taskRunOptions->get(self::ASK_MEDIA_MANAGERS, true), true);
    }

    private function asksMediaServers(): bool
    {
        return Cast::toBool($this->taskRunOptions->get(self::ASK_MEDIA_SERVERS, true), true);
    }

    private static function skipped(TaskSkip $reason): ProcessOutcome
    {
        return ProcessOutcome::skipped()->withReport($reason);
    }
}
