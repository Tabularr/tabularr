<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Execution\History\OutcomeTally;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Execution\Models\TaskResultSnapshot;

/**
 * Typed model for a run: its row in the jobs table (main DB), and its list of files and its plan, which
 * are in `job_inputs` and are read when a reader first asks, see {@see JobInputs}.
 */
final class TaskJob
{
    /**
     * The option that holds the files a watcher's events named, which a library scan reads the
     * edge hash of. It is engine plumbing, as `scan_gates` is, and a join adds to it.
     */
    public const string WATCHED_FILES_OPTION = 'watched_files';

    /**
     * The staged outputs a run replaces, by `staged_outputs.id`, which Run Again with Other Options
     * and Adjust Cuts name through {@see \App\Tasks\Staging\StagedRerun}. It is engine plumbing that
     * lands on the job past the option sanitizer, and a retry or a repeat of the run leaves it out.
     */
    public const string REPLACES_STAGED_OPTION = 'replaces_staged';

    /**
     * The dry run whose found files a real run takes, which Run for Real on the files a dry run
     * found names in place of their paths, so the run reads them from the dry run's rows a page at
     * a time. The run's targets are the dry run's scope, which its path locks hold. It is engine
     * plumbing that lands on the job past the option sanitizer, and a retry of the run keeps it.
     */
    public const string FOUND_BY_DRY_RUN_OPTION = 'found_by_dry_run';

    /**
     * The mark of a run that Run Again started, which runs the whole task again from the run it
     * names in `retry_of_job_id`, so its row says it runs again from that run where a run that
     * Retry Failed or Retry Blocked started says it retries it. It is engine plumbing that lands on
     * the job past the option sanitizer, only on a retry, and a retry of the run leaves it out.
     */
    public const string RUN_AGAIN_OPTION = 'run_again';

    /**
     * The mark of a run that waits for the end of the startup wait, or would if it were queued then: one
     * {@see \App\Tasks\Execution\AfterStartupLauncher} launched, or a schedule's whose time fell just before
     * Tabularr started. {@see \App\Tasks\Execution\StartupWaitDuty} moves the start of such a run when
     * Tabularr starts again and lets it start once the wait has ended. A run whose start is given another
     * reason, because it went back to the queue or was brought forward, loses the mark. It is engine
     * plumbing that lands on the job past the option sanitizer, and no two launches differ by it.
     */
    public const string STARTUP_WAIT_OPTION = 'startup_wait';

    /**
     * The option that holds the names of the libraries a schedule's scan left out, because
     * their first scan has not started. It is engine plumbing, as `scan_gates` is, and the scan
     * names them in its task log.
     */
    public const string LEFT_OUT_LIBRARIES_OPTION = 'first_scan_left_out';

    /**
     * The option that holds the ids each media server's change gave a folder that Get Recent
     * Changes from Managers and Servers queued a scan of, so the scan fetches the folder's title
     * by those ids rather than search for it by name. It is engine plumbing, as `scan_gates` is,
     * a join adds to it, and it is stored as [connection key, title folder, ids] triples, because
     * a key made only of digits would turn into a number.
     */
    public const string FEED_ITEM_IDS_OPTION = 'feed_item_ids';

    /**
     * The option that holds the titles whose fetch a person's decision on Metadata Matches queued
     * the scan for, each with its folder, so the scan asks the media servers that take the
     * Tabularr Metadata Provider's text to refresh each title once its fetch is done. It is engine
     * plumbing, as `scan_gates` is, and it is stored as [title id, title folder] pairs.
     */
    public const string DECIDED_TITLES_OPTION = 'decided_titles';

    /**
     * The option that marks a queued scan whose folders wait in `scan_owed_folders` rather than in
     * its own target paths, until its worker takes them. It is engine plumbing, as `scan_gates` is.
     * See {@see ScanFoldersOwedRepository}.
     */
    public const string OWED_FOLDERS_OPTION = 'owed_folders';

    /**
     * The option that counts the launches of each trigger source that added folders to a waiting
     * scan after the one that queued it, by source, which the task list names as the scan's
     * sources. It is engine plumbing, as `scan_gates` is.
     */
    public const string SCAN_REQUESTS_OPTION = 'scan_requests';

    /**
     * The option a running library scan writes when it reads the folders waiting scans owe: the
     * number of the last write to `scan_owed_folders` it read, so the task list shows as taken in
     * only the waiting scans whose every folder it read. It is engine plumbing, as `scan_gates` is.
     */
    public const string OWED_READ_OPTION = 'owed_read_seq';

    /**
     * Where the run was started from, which decides how it runs. It is the trigger source for
     * every launch the app makes, and the route's own source for a launch whose caller picks
     * its label, so `triggerSource` stays a label for filtering. A row without one takes its label.
     */
    public readonly string $origin;

    /**
     * The files or folders the run was launched on. A run read from its row reads them from
     * `job_inputs` when they are first asked for, see {@see JobInputs}, and lists none when that read
     * fails, so a caller that acts on them asks {@see readInputs()} first.
     *
     * @var list<string>
     */
    public array $targetPaths {
        get => $this->listedPaths ??= $this->storedTargetPaths();
    }

    /** @var list<string>|null the run's list once it was read */
    private ?array $listedPaths;

    /** @var array<string, mixed>|null the plan, or null until it is asked for */
    private ?array $plan;

    /** How many files or folders the run was launched on, which its row holds. */
    public readonly int $targetCount;

    /** Whether the run was launched with a plan, which its row holds, so the question reads no plan. */
    public readonly bool $hasPlan;

    /**
     * @param list<string>|null         $targetPaths the run's list, or null to read it from `$inputs` when it is asked for
     * @param array<string, mixed>|null $plan        the structured per-file plan, or null to read it from `$inputs` when it is asked for
     */
    public function __construct(
        public readonly int     $id,
        public readonly string  $taskKey,
        public readonly string  $status,
        public readonly int     $percent,
        ?array         $targetPaths,
        public readonly string  $triggerSource,
        public readonly ?string $latestLogLine,
        public readonly ?string $errorMessage,
        public readonly int     $resultTotal,
        public readonly int     $resultEvaluated,
        public readonly int     $resultFailed,
        public readonly int     $resultSkipped,
        public readonly int     $resultChanged,
        /** @var array<string, mixed> per-run option overrides decoded from options_json */
        public readonly array   $options,
        ?array         $plan,
        public readonly ?int    $workerPid,
        public readonly ?string $cancelRequestedAt,
        public readonly ?string $canceledAt,
        public readonly string  $queuedAt,
        public readonly ?string $startedAt,
        public readonly ?string $finishedAt,
        public readonly string  $createdAt,
        public readonly string  $updatedAt,
        public readonly int     $resultMatched = 0,
        public readonly int     $resultWouldChange = 0,
        /**
         * Per-job snapshot of the task's result columns, decoded from result_columns_json.
         * It is [] for a task that declares none until a generic Find run records its own.
         *
         * @var array<int, array{key: string, label: string, type: string, scope: string}>
         */
        public readonly array   $resultColumns = [],
        /** @var list<string> immutable source preset names captured at launch */
        public readonly array   $presetNames = [],
        /** Regular files found in the requested paths before task input rules. */
        public readonly int     $scopeFileCount = 0,
        /**
         * Whether the caller that launched this job had finished writing the paths it
         * named. {@see \App\Library\FileUse\WriterHandoverRegistry} reads it to veto
         * the mtime probe's recency inference for those paths. It is false for every
         * internal launch, and for any query that does not select the column.
         */
        public readonly bool    $writerHandover = false,
        /**
         * The earliest this queued job may be claimed, or null for now.
         *
         * A directory webhook sets it
         * {@see \App\Config\SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS} out, so
         * the file the notification was about is old enough for the mtime probe to allow
         * by the time the run starts.
         */
        public readonly ?string $notBefore = null,
        public readonly ?int $deadlineClock = null,
        public readonly ?string $deadlineReason = null,
        public readonly ?string $targetSummary = null,
        /** When the run was marked reviewed, in DbClock UTC, or null while it is unreviewed. */
        public readonly ?string $reviewedAt = null,
        public readonly ?ReviewSource $reviewSource = null,
        /** The run this one retries, or null for a run that is not a retry. */
        public readonly ?int    $retryOfJobId = null,
        /** The file the run is processing, or null between files and once the run is over. */
        public readonly ?int    $currentMediaFileId = null,
        public readonly int $resultDeferred = 0,
        /** The result profile, words and layout stored at launch, or null for a run from before them. */
        public readonly ?TaskResultSnapshot $resultSnapshot = null,
        string $origin = '',
        /** The dry run this run carries out for real, or null for a run Run for Real did not start. */
        public readonly ?int    $realRunOfJobId = null,
        /** @var list<string|null> the uid of each preset in {@see $presetNames}, null for one deleted since */
        public readonly array   $presetUids = [],
        /** The start mark of the worker in {@see $workerPid}, as {@see ProcessIdentity} keeps it. */
        public readonly string  $workerStartMark = '',
        /** What one row of the run's report stands for, stamped when the run started, File for a run before units. */
        public readonly ReportUnit $reportUnit = ReportUnit::File,
        /** How many of a season or title run's units ended in each tab, empty for a file run. */
        public readonly OutcomeTally $unitCounts = new OutcomeTally(),
        /**
         * The version of the options {@see $options} was saved in, as `options_version` holds it,
         * or null for a query that does not read it. See {@see \App\Tasks\Execution\TaskOptionHistory}.
         */
        public readonly ?int $optionsVersion = null,
        /**
         * Whether {@see $errorMessage} is the failure count sentence alone, which the Task Dashboard
         * shows the run's leading failure reason in place of. False for a query that does not read it.
         */
        public readonly bool $messageIsFailureCount = false,
        /** Where the list and the plan are read from, for a run read from its row. */
        private readonly ?JobInputs $inputs = null,
        ?int $targetCount = null,
        ?bool $hasPlan = null,
    ) {
        $this->origin = $origin !== '' ? $origin : $triggerSource;
        $this->listedPaths = $targetPaths;
        $this->plan = $plan;
        $this->targetCount = $targetCount ?? count($targetPaths ?? []);
        $this->hasPlan = $hasPlan ?? ($plan !== null && $plan !== []);
    }

    /**
     * The job with the uid of each of its presets, in the order of {@see $presetNames}.
     *
     * @param list<string|null> $presetUids
     */
    public function withPresetUids(array $presetUids): self
    {
        return clone($this, ['presetUids' => $presetUids]);
    }

    /**
     * The job with its options read as this version names them.
     *
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): self
    {
        return clone($this, ['options' => $options]);
    }

    /**
     * The structured per-file plan, or an empty array when the run has none, or none that can be read,
     * so a caller that acts on it asks {@see readInputs()} first.
     *
     * A run read from its row reads and decodes its plan at the first call and keeps the array, because most
     * readers of a run never ask for it. The plan of a move of 50,000 files is 21 MB of text and takes 48 MB
     * more once decoded.
     *
     * @return array<string, mixed>
     */
    public function plan(): array
    {
        if ($this->plan === null) {
            $read = $this->hasPlan ? $this->inputs?->plan($this->id) : null;
            $this->plan = $read !== null && $read->isSuccess() ? self::decodeOptions($read->getValue(), $problem) : [];
        }

        return $this->plan;
    }

    /**
     * Reads what the run was launched on, and fails when its row says that it has a list or a plan that
     * the database does not give or that is missing or damaged. Whoever runs, repeats, or undoes a run asks this first,
     * because a run without its list would work on its task's whole scope. A run whose task reads its
     * plan in pages, `$planInPages`, asks for the plan without its entries, so the question reads no
     * entry, see {@see \App\Tasks\Plans\PlanReadInPagesInterface}.
     *
     * @return Result<null>
     */
    public function readInputs(bool $planInPages = false): Result
    {
        $missing = null;
        $planMissing = $this->hasPlan && ($planInPages ? $this->planChoices() === [] : $this->plan() === []);
        $unread = match (true) {
            $this->targetPathsUnread()                => $this->inputs?->targetPaths($this->id),
            $planMissing && $planInPages              => $this->inputs?->planChoices($this->id),
            $planMissing                              => $this->inputs?->plan($this->id),
            default                                   => null,
        };
        if ($unread !== null && $unread->isFailure()) {
            return $unread;
        }
        if ($this->targetCount > 0 && $this->targetPaths === []) {
            $missing = 'The list of files of task #' . $this->id . ' is missing or damaged, so no file was changed. Start the task again on the same files or folders.';
        } elseif ($planMissing) {
            $missing = 'The plan of task #' . $this->id . ' is missing or damaged, so no file was changed. Select the files and start the task again.';
        }

        return $missing === null
            ? Result::success('The list and the plan of the run were read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : Result::databaseFailure($missing)->withFailureReason(MessageAudience::Reader)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the database did not give the run's list, so {@see $targetPaths} lists none for want of
     * an answer. Whoever decides by the list which runs may work at once waits for the next time.
     */
    public function targetPathsUnread(): bool
    {
        return $this->targetCount > 0 && $this->targetPaths === [] && ($this->inputs?->targetPaths($this->id)->isFailure() ?? false);
    }

    /**
     * The plan without its entries: the choices of the dialog that hold for every file. A list of runs
     * reads them for all its runs with one query, so a page that shows what a run was asked to do reads
     * no plan.
     *
     * @return array<string, mixed>
     */
    public function planChoices(): array
    {
        if (!$this->hasPlan) {
            return [];
        }
        if ($this->plan !== null || $this->inputs === null) {
            $plan = $this->plan();
            unset($plan['entries']);

            return $plan;
        }
        $read = $this->inputs->planChoices($this->id);

        return $read->isSuccess() ? self::decodeOptions($read->getValue(), $problem) : [];
    }

    /**
     * Hands each path of the run's list to `$onPath`, in order, and says how many it handed over. A run
     * read from its row that has not read its list reads it from the database a path at a time, so the
     * list is never held whole, which a reader that needs only what the list names, such as the
     * folders it lives in, asks for. A read that fails hands over none.
     *
     * @param \Closure(string): void $onPath
     */
    public function eachTargetPath(\Closure $onPath): int
    {
        if ($this->listedPaths !== null || $this->inputs === null || $this->targetCount === 0) {
            foreach ($this->targetPaths as $path) {
                $onPath($path);
            }

            return count($this->targetPaths);
        }
        $read = $this->inputs->eachTargetPath($this->id, $onPath);

        return $read->isSuccess() ? $read->getValue() : 0;
    }

    /** @return list<string> */
    private function storedTargetPaths(): array
    {
        $read = $this->inputs?->targetPaths($this->id);

        return $read !== null && $read->isSuccess() ? self::decodeTargetPaths($read->getValue(), $problem) : [];
    }

    /**
     * @param array<string, mixed> $row raw SQLite ASSOC row, whose `target_paths_json` and `plan_json` the run
     *                                  takes as its list and its plan when the query read them
     * @param JobInputs|null $inputs What the runs of the same read were given, which the run asks for its list and plan
     * @return Result<self>
     */
    public static function fromRow(array $row, ?JobInputs $inputs = null): Result
    {
        $problems = [];
        $targetPaths = null;
        if ($inputs === null || array_key_exists('target_paths_json', $row)) {
            $targetPaths = self::decodeTargetPaths($row['target_paths_json'] ?? null, $problem);
            if ($problem !== null) {
                $problems[] = StoredJsonProblem::row('job_inputs', 'target_paths_json', RowCast::int($row['id'] ?? null), $problem, 'no target paths');
            }
        }
        $plan = null;
        if ($inputs === null || array_key_exists('plan_json', $row)) {
            $plan = self::decodeOptions($row['plan_json'] ?? null, $problem);
            if ($problem !== null) {
                $problems[] = StoredJsonProblem::row('job_inputs', 'plan_json', RowCast::int($row['id'] ?? null), $problem, 'no plan');
            }
        }
        $options = self::decodeOptions($row['options_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('jobs', 'options_json', RowCast::int($row['id'] ?? null), $problem, 'no options');
        }
        $resultColumns = self::decodeResultColumns($row['result_columns_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('jobs', 'result_columns_json', RowCast::int($row['id'] ?? null), $problem, 'no result columns');
        }
        $resultSnapshot = TaskResultSnapshot::fromStored($row['result_snapshot_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('jobs', 'result_snapshot_json', RowCast::int($row['id'] ?? null), $problem, 'no result snapshot');
        }
        $presetNames = self::decodeStringList($row['preset_names_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('jobs', 'preset_names_json', RowCast::int($row['id'] ?? null), $problem, 'no preset names');
        }

        $model = new self(
            targetSummary    : RowCast::nullableString($row['target_summary'] ?? null),
            deadlineClock    : RowCast::nullableInt($row['deadline_clock'] ?? null),
            deadlineReason   : RowCast::nullableString($row['deadline_reason'] ?? null),
            id               : RowCast::int($row['id'] ?? null),
            taskKey           : RowCast::string($row['task_key'] ?? null),
            status           : RowCast::string($row['status'] ?? null),
            percent          : RowCast::int($row['percent'] ?? null),
            targetPaths      : $targetPaths,
            triggerSource    : RowCast::string($row['trigger_source'] ?? null),
            latestLogLine    : RowCast::nullableString($row['latest_log_line'] ?? null),
            errorMessage     : RowCast::nullableString($row['error_message'] ?? null),
            resultTotal      : RowCast::int($row['result_total'] ?? null),
            resultEvaluated  : RowCast::int($row['result_evaluated'] ?? null),
            resultFailed     : RowCast::int($row['result_failed'] ?? null),
            resultSkipped    : RowCast::int($row['result_skipped'] ?? null),
            resultDeferred   : RowCast::int($row['result_deferred'] ?? null),
            resultChanged    : RowCast::int($row['result_changed'] ?? null),
            options          : $options,
            plan             : $plan,
            workerPid        : RowCast::nullableInt($row['worker_pid'] ?? null),
            cancelRequestedAt: RowCast::nullableString($row['cancel_requested_at'] ?? null),
            canceledAt       : RowCast::nullableString($row['canceled_at'] ?? null),
            queuedAt         : RowCast::string($row['queued_at'] ?? null),
            startedAt        : RowCast::nullableString($row['started_at'] ?? null),
            finishedAt       : RowCast::nullableString($row['finished_at'] ?? null),
            createdAt        : RowCast::string($row['created_at'] ?? null),
            updatedAt        : RowCast::string($row['updated_at'] ?? null),
            resultMatched    : RowCast::int($row['result_matched'] ?? null),
            resultWouldChange: RowCast::int($row['result_would_change'] ?? null),
            resultColumns    : $resultColumns,
            presetNames      : $presetNames,
            scopeFileCount   : RowCast::int($row['scope_file_count'] ?? null),
            writerHandover   : RowCast::bool($row['writer_handover'] ?? null),
            notBefore        : RowCast::nullableString($row['not_before'] ?? null),
            reviewedAt       : RowCast::nullableString($row['reviewed_at'] ?? null),
            reviewSource     : ReviewSource::tryFrom(RowCast::string($row['review_source'] ?? null)),
            retryOfJobId     : RowCast::nullableInt($row['retry_of_job_id'] ?? null),
            currentMediaFileId: RowCast::nullableInt($row['current_media_file_id'] ?? null),
            resultSnapshot   : $resultSnapshot,
            origin           : RowCast::string($row['origin'] ?? null),
            realRunOfJobId   : RowCast::nullableInt($row['real_run_of_job_id'] ?? null),
            workerStartMark  : RowCast::string($row['worker_start_mark'] ?? null),
            reportUnit       : ReportUnit::fromStored($row['report_unit'] ?? null),
            unitCounts       : OutcomeTally::fromStored($row['unit_counts_json'] ?? null),
            optionsVersion   : array_key_exists('options_version', $row) ? RowCast::int($row['options_version']) : null,
            messageIsFailureCount: RowCast::bool($row['message_is_failure_count'] ?? null),
            inputs           : $inputs,
            targetCount      : array_key_exists('target_count', $row) ? RowCast::int($row['target_count']) : null,
            hasPlan          : array_key_exists('has_plan', $row) ? RowCast::bool($row['has_plan']) : null,
        );
        return Result::successWithObject($model, implode(' ', $problems), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The run counted in the unit it reports by: a season or title run's counts are its units',
     * and a file run is itself. Every summary of a run reads this, so a title run's headline,
     * history and dashboard say "12 title folders renamed" where its file counts would say every
     * file the titles hold. The file counts stay in the run's row and its API.
     *
     * A unit counts as evaluated when it ended changed, unchanged, staged or blocked, as skipped
     * when it ended skipped or deferred, and as failed when it failed. Its changes read as
     * changes, as would-be changes in a dry run, and as matches, which only a finder's sentence
     * reads.
     */
    public function inReportedUnits(): self
    {
        if (!$this->reportUnit->groupsFiles()) {
            return $this;
        }
        $units = $this->unitCounts;
        // A unit that changed a file and ended in another tab, as a title whose other file was
        // deferred, counts as changed beside that tab, so the run never reads as having done nothing.
        $changed = $units->changedUnits();
        $dryRun = $this->isDryRun();

        return clone($this, [
            'resultTotal'       => $units->total(),
            'resultEvaluated'   => $changed + $units->of(TaskMonitorTab::Unchanged) + $units->of(TaskMonitorTab::Staged) + $units->of(TaskMonitorTab::Blocked),
            'resultFailed'      => $units->of(TaskMonitorTab::Failed),
            'resultSkipped'     => $units->of(TaskMonitorTab::Skipped) + $units->of(TaskMonitorTab::Deferred),
            'resultDeferred'    => $units->of(TaskMonitorTab::Deferred),
            'resultChanged'     => $dryRun ? 0 : $changed,
            'resultWouldChange' => $dryRun ? $changed : 0,
            'resultMatched'     => $changed,
        ]);
    }

    /** The worker this run recorded, with its start mark. */
    public function worker(): ProcessIdentity
    {
        return new ProcessIdentity($this->workerPid ?? 0, $this->workerStartMark);
    }

    /** Whether the run finished without reaching a file because files were busy. */
    public function accomplishedNothingBecauseFilesWereBusy(): bool
    {
        return $this->status === 'completed' && $this->resultEvaluated === 0
            && $this->resultFailed === 0 && $this->resultDeferred > 0;
    }

    /** Whether the run carries the reviewed mark. */
    public function isReviewed(): bool
    {
        return $this->reviewedAt !== null && $this->reviewedAt !== '';
    }

    /** Whether the run's status is one the reviewed mark applies to, failed or completed with errors. */
    public function isReviewable(): bool
    {
        return in_array($this->status, TaskJobRepository::ERROR_STATUSES, true);
    }

    /**
     * Whether a person started the run with `bin/run.php`, whose process runs it in that person's
     * console rather than in a task worker of Tabularr's own.
     */
    public function startedOnTheCommandLine(): bool
    {
        return $this->triggerSource === 'cli';
    }

    /** Whether the run was launched as a dry run, which reports and changes no file. */
    public function isDryRun(): bool
    {
        return Cast::toBool($this->options['dry_run'] ?? false);
    }

    /** Whether the run covers its task's whole scope, which the launch asked for with `run_all`. */
    public function runsWholeScope(): bool
    {
        return Cast::toBool($this->options['run_all'] ?? false);
    }

    /**
     * The scan kind the run recorded, such as `scan` or `scan-and-update`, or null for a run
     * that records none: a task outside the scan family, or a scan written before every scan
     * job recorded its kind. Two kinds run under Library Scan's task, and this tells them
     * apart.
     */
    /**
     * The files a watcher's events named in a run's options, as non-empty strings.
     *
     * @param array<array-key, mixed> $options
     * @return list<string>
     */
    public static function watchedFilesOf(array $options): array
    {
        $files = $options[self::WATCHED_FILES_OPTION] ?? [];
        if (!is_array($files)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(Cast::toString(...), $files), static fn(string $file): bool => $file !== '')));
    }

    /**
     * The dry run whose found files the run takes, from a run's options, or 0 for a run of its own
     * scope. See {@see FOUND_BY_DRY_RUN_OPTION}.
     *
     * @param array<string, mixed> $options
     */
    public static function foundByDryRunOf(array $options): int
    {
        return max(0, Cast::toInt($options[self::FOUND_BY_DRY_RUN_OPTION] ?? 0));
    }

    /**
     * Whether a run's options mark it as started by Run Again. See {@see RUN_AGAIN_OPTION}.
     *
     * @param array<string, mixed> $options
     */
    public static function ranAgainOf(array $options): bool
    {
        return ($options[self::RUN_AGAIN_OPTION] ?? false) === true;
    }

    /** Whether Run Again started this run from the run it retries. See {@see RUN_AGAIN_OPTION}. */
    public function ranAgain(): bool
    {
        return $this->retryOfJobId !== null && self::ranAgainOf($this->options);
    }

    /** The dry run whose found files this run takes, or 0. See {@see FOUND_BY_DRY_RUN_OPTION}. */
    public function foundByDryRun(): int
    {
        return self::foundByDryRunOf($this->options);
    }

    /**
     * The paths a page lists as the run's scope. A real run on the files a dry run found lists
     * none, because its targets are the dry run's folders, which only its path locks read, and its
     * target summary names the files it takes.
     *
     * @return list<string>
     */
    public function listedTargetPaths(): array
    {
        return $this->foundByDryRun() > 0 ? [] : $this->targetPaths;
    }

    /**
     * The staged outputs a run replaces, from its options, as ids above zero.
     *
     * @param array<array-key, mixed> $options
     * @return list<int>
     */
    public static function replacedStagedIdsOf(array $options): array
    {
        $ids = $options[self::REPLACES_STAGED_OPTION] ?? [];
        if (!is_array($ids)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(Cast::toInt(...), $ids), static fn(int $id): bool => $id > 0)));
    }

    /**
     * The names of the libraries a schedule's scan left out, from a run's options, as non-empty
     * strings.
     *
     * @param array<array-key, mixed> $options
     * @return list<string>
     */
    public static function leftOutLibrariesOf(array $options): array
    {
        $names = $options[self::LEFT_OUT_LIBRARIES_OPTION] ?? [];
        if (!is_array($names)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(Cast::toString(...), $names), static fn(string $name): bool => $name !== '')));
    }

    /**
     * The ids each media server's change gave a queued folder, from a run's options, by
     * connection key and then by title folder. A triple of another shape is left out.
     *
     * @param array<array-key, mixed> $options
     * @return array<string, array<string, list<string>>>
     */
    public static function feedItemIdsOf(array $options): array
    {
        $triples = $options[self::FEED_ITEM_IDS_OPTION] ?? [];
        if (!is_array($triples)) {
            return [];
        }
        $ids = [];
        foreach ($triples as $triple) {
            if (!is_array($triple) || !isset($triple[0], $triple[1])) {
                continue;
            }
            $connection = Cast::toString($triple[0]);
            $titlePath = Cast::toString($triple[1]);
            $titleIds = Cast::toNonEmptyStringList($triple[2] ?? null);
            if ($connection === '' || $titlePath === '' || $titleIds === []) {
                continue;
            }
            $ids[$connection][$titlePath] = array_values(array_unique([...($ids[$connection][$titlePath] ?? []), ...$titleIds]));
        }

        return $ids;
    }

    /**
     * The ids of `$ids` as the triples {@see FEED_ITEM_IDS_OPTION} holds, which
     * {@see feedItemIdsOf()} reads back.
     *
     * @param array<string, array<string, list<string>>> $ids
     * @return list<array{string, string, list<string>}>
     */
    public static function feedItemIdsOption(array $ids): array
    {
        $triples = [];
        foreach ($ids as $connection => $byTitle) {
            foreach ($byTitle as $titlePath => $titleIds) {
                if ($titleIds !== []) {
                    $triples[] = [(string) $connection, (string) $titlePath, array_values($titleIds)];
                }
            }
        }

        return $triples;
    }

    /**
     * The titles a person's decision queued the run for, each with its folder, from a run's
     * options or a launch's input, keyed by title id. A pair of another shape is left out.
     *
     * @param array<array-key, mixed> $options
     * @return array<int, string>
     */
    public static function decidedTitlesOf(array $options): array
    {
        $pairs = $options[self::DECIDED_TITLES_OPTION] ?? [];
        if (!is_array($pairs)) {
            return [];
        }
        $titles = [];
        foreach ($pairs as $pair) {
            if (!is_array($pair) || !isset($pair[0], $pair[1])) {
                continue;
            }
            $titleId = Cast::toInt($pair[0]);
            $folder = trim(Cast::toString($pair[1]));
            if ($titleId > 0 && $folder !== '') {
                $titles[$titleId] = $folder;
            }
        }

        return $titles;
    }

    /**
     * The decided titles as the option stores them, [title id, title folder] pairs.
     *
     * @param array<int, string> $titles The folder of each title, keyed by title id.
     * @return list<array{int, string}>
     */
    public static function decidedTitlesOption(array $titles): array
    {
        $pairs = [];
        foreach ($titles as $titleId => $folder) {
            $pairs[] = [$titleId, $folder];
        }

        return $pairs;
    }

    public function scanGates(): ?string
    {
        $gates = trim(Cast::toString($this->options['scan_gates'] ?? ''));

        return $gates !== '' ? $gates : null;
    }

    /**
     * The run's task options without `run_all`, `scan_gates`, the watcher's
     * {@see WATCHED_FILES_OPTION}, a schedule's {@see LEFT_OUT_LIBRARIES_OPTION}, and the ids of
     * {@see FEED_ITEM_IDS_OPTION}, the {@see DECIDED_TITLES_OPTION}, which the launch writes beside them,
     * the waiting scan's {@see OWED_FOLDERS_OPTION}, {@see SCAN_REQUESTS_OPTION}, and
     * {@see OWED_READ_OPTION}, and the {@see STARTUP_WAIT_OPTION}. A retry reads the first two from {@see $options}, and an answer
     * reports each as its own field. A retry is a person's scan, which leaves no library out.
     *
     * @return array<string, mixed>
     */
    public function taskOptions(): array
    {
        $options = $this->options;
        unset($options['run_all'], $options['scan_gates'], $options[self::REPLACES_STAGED_OPTION], $options[self::FOUND_BY_DRY_RUN_OPTION], $options[self::RUN_AGAIN_OPTION], $options[self::WATCHED_FILES_OPTION], $options[self::LEFT_OUT_LIBRARIES_OPTION], $options[self::FEED_ITEM_IDS_OPTION], $options[self::DECIDED_TITLES_OPTION]);
        unset($options[self::OWED_FOLDERS_OPTION], $options[self::SCAN_REQUESTS_OPTION], $options[self::OWED_READ_OPTION], $options[self::STARTUP_WAIT_OPTION]);

        return $options;
    }

    /** Whether this queued scan's folders wait in `scan_owed_folders`, see {@see OWED_FOLDERS_OPTION}. */
    public function holdsOwedFolders(): bool
    {
        return Cast::toBool($this->options[self::OWED_FOLDERS_OPTION] ?? false);
    }

    /**
     * The launches of each trigger source that added folders to this scan after the one that
     * queued it, see {@see SCAN_REQUESTS_OPTION}.
     *
     * @return array<string, int>
     */
    public function scanRequests(): array
    {
        $requests = $this->options[self::SCAN_REQUESTS_OPTION] ?? [];
        $counts = [];
        foreach (is_array($requests) ? $requests : [] as $source => $launches) {
            if (is_string($source) && $source !== '' && is_int($launches) && $launches > 0) {
                $counts[$source] = $launches;
            }
        }

        return $counts;
    }

    /**
     * The number of the last write to `scan_owed_folders` this running scan read, or null while it
     * has not read them, see {@see OWED_READ_OPTION}.
     */
    public function owedReadSeq(): ?int
    {
        $seq = $this->options[self::OWED_READ_OPTION] ?? null;

        return is_int($seq) ? $seq : null;
    }

    /**
     * Decodes the result_columns_json snapshot into a typed list of column definitions,
     * dropping any malformed entry. A missing or invalid value yields an empty list,
     * meaning no result columns.
     *
     * @return array<int, array{key: string, label: string, type: string, scope: string}>
     */
    private static function decodeResultColumns(mixed $value, ?string &$problem): array
    {
        $problem = null;
        $s = is_scalar($value) ? (string) $value : '';
        if (trim($s) === '') {
            return [];
        }
        $decoded = Json::decodeStored($s, $jsonError);
        if ($jsonError !== null || !is_array($decoded)) {
            $problem = $jsonError ?? 'Expected an array or object.';
        }
        if (!is_array($decoded)) {
            return [];
        }
        $columns = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $key = trim(is_scalar($entry['key'] ?? null) ? (string) $entry['key'] : '');
            if ($key === '') {
                continue;
            }
            $label = is_scalar($entry['label'] ?? null) ? (string) $entry['label'] : $key;
            $type = trim(is_scalar($entry['type'] ?? null) ? (string) $entry['type'] : '');
            $scope = trim(is_scalar($entry['scope'] ?? null) ? (string) $entry['scope'] : '');
            $columns[] = [
                'key'   => $key,
                'label' => $label,
                'type'  => $type !== '' ? $type : 'text',
                'scope' => $scope !== '' ? $scope : 'file',
            ];
        }
        return $columns;
    }

    /**
     * Decodes the per-run options_json object into a typed map. A malformed or non-object
     * value yields an empty array, meaning no overrides.
     *
     * @return array<string, mixed>
     */
    private static function decodeOptions(mixed $value, ?string &$problem): array
    {
        $problem = null;
        $s = is_scalar($value) ? (string) $value : '';
        if (trim($s) === '') {
            return [];
        }
        $decoded = Json::decodeStored($s, $jsonError);
        if ($jsonError !== null || !is_array($decoded)) {
            $problem = $jsonError ?? 'Expected an array or object.';
        }
        if (!is_array($decoded)) {
            return [];
        }
        return Cast::toStringKeyedArray($decoded);
    }

    /**
     * @return list<string>
     */
    private static function decodeTargetPaths(mixed $value, ?string &$problem): array
    {
        $problem = null;
        $s = is_scalar($value) ? (string) $value : '';
        if (trim($s) === '') {
            return [];
        }
        $decoded = Json::decodeStored($s, $jsonError);
        if ($jsonError !== null || !is_array($decoded)) {
            $problem = $jsonError ?? 'Expected an array or object.';
        }
        if (!is_array($decoded)) {
            return [];
        }
        $paths = [];
        foreach (Cast::toStringList($decoded) as $path) {
            if (!PathNormalizer::isBlank($path)) {
                $paths[] = $path;
            }
        }
        return array_values(array_unique($paths));
    }

    /** @return list<string> */
    private static function decodeStringList(mixed $value, ?string &$problem): array
    {
        $problem = null;
        $s = is_scalar($value) ? (string) $value : '';
        if (trim($s) === '') {
            return [];
        }
        $decoded = Json::decodeStored($s, $jsonError);
        if ($jsonError !== null || !is_array($decoded)) {
            $problem = $jsonError ?? 'Expected an array or object.';
        }
        if (!is_array($decoded)) {
            return [];
        }
        return Cast::toTrimmedNonEmptyStringList($decoded);
    }
}
