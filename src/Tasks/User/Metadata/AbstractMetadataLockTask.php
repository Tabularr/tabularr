<?php

declare(strict_types=1);

namespace App\Tasks\User\Metadata;

use App\Config\Config;
use App\Connections\Registry\OnlyConnectionOutages;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Paths\TitlePathResolver;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\MetadataLocks\LockField;
use App\MediaServer\MetadataLocks\LockRefusal;
use App\MediaServer\MetadataLocks\LockResult;
use App\MediaServer\MetadataLocks\LockResultKind;
use App\MediaServer\MetadataLocks\LockText;
use App\MediaServer\MetadataLocks\MetadataLockRun;
use App\MediaServer\MetadataLocks\MetadataLockRunFactory;
use App\MediaServer\MetadataLocks\ServerRefusal;
use App\Tasks\Batch\Contracts\LeadsWithConnectionsNotReadInterface;
use App\Tasks\Batch\Contracts\RunStartProcessorInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\RunTitles;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\StartsRunFromTitles;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipNote;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Results\TaskResultRepository;

/**
 * What the two lock tasks share: one request for each series or movie, which covers its chosen
 * files, and the reasons. The tasks report by title, so each series or movie is one row that opens
 * to list its files, and each file carries the outcome of its title's request.
 */
abstract class AbstractMetadataLockTask extends AbstractBatchProcessor implements RunStartProcessorInterface, LeadsWithConnectionsNotReadInterface
{
    use StartsRunFromTitles;

    #[SkipReason(when: 'The file belongs to no series or movie of the library, or lies outside its title folder.')]
    private const string NOT_SERIES = 'The file belongs to no series or movie';

    #[SkipReason(when: '*Set Episode Order in Media Servers*, *Rename Files to Episode Order*, or a .plexmatch task changes the series while its episodes are to be locked, or its watch history is being put back. Which one follows the reason.', blocked: true)]
    private const string BUSY = 'Another task is working on the series';

    #[SkipReason(when: 'No enabled Plex, Jellyfin, or Emby connection holds the series or the movie, as of its last sync.', blocked: true)]
    private const string NOT_THERE = 'It is not in Plex, Jellyfin, or Emby';

    #[SkipReason(when: 'A media server matched the series or the movie to another work, and *Skip Wrong Episodes* is on.', blocked: true)]
    private const string ANOTHER_WORK = 'A media server shows it as another series or movie';

    #[SkipReason(when: '*Allow Locking Metadata* is off in the connection. A dry run needs no permission.', blocked: true)]
    private const string NOT_ALLOWED = "Allow Locking Metadata is off in Tabularr's {server} connection";

    #[SkipReason(when: 'Every media server that holds it shows every chosen episode or movie wrong, with no match, or empty, or shows other items than its last sync or the dry run. The details say which.', blocked: true)]
    private const string NOTHING_TO_LOCK = 'Nothing in the series or movie can be locked';

    #[SkipReason(when: 'Every chosen field is locked in every media server that holds it, by Tabularr, a person, or another app.')]
    private const string LOCKED_ALREADY = 'It is locked already';

    #[SkipReason(when: 'No chosen field is locked, or only locks that the task leaves.')]
    private const string NOTHING_TO_UNLOCK = 'The series or movie has nothing to unlock';

    #[SkipReason(when: 'The connection reaches another server than the one Tabularr locked the series or movie on, by the ID the server gives itself, which Plex calls its machine identifier. Nothing there is unlocked, and the locks stay in the record until that server answers at the connection again, or until Forget Earlier Server in ' . NameMark::OPEN . SettingsPath::Connections->value . NameMark::CLOSE . ' forgets them.', blocked: true)]
    private const string ANOTHER_SERVER = 'Its locks are on another media server';

    #[SkipReason(when: 'The media server did not answer earlier in the run, or the connection monitor holds it unavailable, so the run asks it nothing more. The run\'s message names the server once, and why follows the reason.', blocked: true)]
    private const string NOT_ASKED = '{server} was not asked';

    #[SkipReason(when: 'Several media servers hold the series or the movie, none of them was changed, and not all of them for the same reason. A line for each reason names its media servers.', blocked: true)]
    private const string SERVERS_DIFFER = 'Its {count} media servers stay as they are, for {reasons} reasons';

    #[SkipReason(when: 'The connection or its permission was changed while the task ran, or the media server stopped answering, and every series and movie after that is left.', blocked: true)]
    private const string ENDED = 'The run ended before it reached the series or movie';

    /** What a run keeps of a series or movie it could not finish, so that a retry of its row takes the same. */
    private const string FAILED_GROUP = 'metadata-lock-failed-';
    private const string KEPT_FILES = 'files';
    private const string KEPT_PREVIEWED = 'previewed';
    protected const string KEPT_ITEMS = 'items';

    private ?MetadataLockRun $run = null;

    /** Whether a series or movie of this run could not be finished already. */
    private bool $failedBefore = false;

    /** @var array<string, list<string>> the chosen files, by title folder */
    private array $chosen = [];

    /** @var array<string, LockResult> what the request for each title of the batch did, by title folder */
    private array $settled = [];

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly TitlePathResolver $titlePathResolver,
        private readonly MetadataLockRunFactory $runs,
        private readonly TaskResultRepository $results,
        protected readonly TaskRunOptions $taskRunOptions,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * What this task does to one series or movie.
     *
     * @param list<string> $paths The chosen files of it.
     * @param array<string, string>|null $preview What a dry run showed of it, null for none.
     */
    abstract protected function processSeries(MetadataLockRun $run, string $titlePath, array $paths, ?array $preview): LockResult;

    /**
     * What the dry run this run carries out showed of one series or movie, null where it carries out none.
     *
     * @return Result<array<string, string>|null>
     */
    protected function preview(string $titlePath): Result
    {
        /** @var Result<array<string, string>|null> */
        return Result::success('The run carries out no dry run.', LogLevel::Debug);
    }

    /** The durable note a file's history keeps of it. */
    abstract protected function fact(string $fields): MetadataChangeFact;

    /** What a run does to a series or movie, "locked" or "unlocked", as the counts of its closing line say it. */
    abstract protected function verb(): string;

    /**
     * The sentence that names the media servers the run could not read, a server that did not answer
     * or one the connection monitor holds unavailable, which the run asked nothing more, or ''.
     *
     * It says what the run did about them in the verb the closing line counts with, such as "Lab
     * Jellyfin did not answer, so the run locked nothing more on it." beside "1 of 4 series and
     * movies failed and 3 were not locked.", rather than what happened to every series of the server,
     * because the run may have locked some of them before the server stopped answering. A server the
     * run left out from its start had nothing locked on it, so its sentence says "nothing".
     */
    #[\Override]
    public function connectionsNotReadLead(): string
    {
        $notRead = $this->run?->notRead();
        if ($notRead === null) {
            return '';
        }
        $nothing = $notRead->allLeftOut() ? 'nothing' : 'nothing more';

        return $notRead->sentences(
            sprintf('the run %s %s on it', $this->verb(), $nothing),
            sprintf('the run %s %s on them', $this->verb(), $nothing),
        );
    }

    #[\Override]
    public function connectionsNotReadKeys(): array
    {
        return $this->run?->notRead()?->keys() ?? [];
    }

    #[\Override]
    public function leadOnlyOutages(): ?OnlyConnectionOutages
    {
        return $this->run?->onlyOutages();
    }

    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return BatchMode::TITLE;
    }

    /** Starts the run with no request made. */
    #[\Override]
    public function beforeRunOfTitles(RunTitles $titles, ?\Closure $report = null): void
    {
        $this->run = null;
        $this->chosen = [];
        $this->settled = [];
        $this->failedBefore = false;
    }

    /** The files of each title of the batch, which its one request covers. */
    #[\Override]
    protected function beforeBatch(BatchContext $batch): void
    {
        $this->chosen = [];
        $this->settled = [];
        foreach ($batch->getTaskRunFiles() as $file) {
            $titlePath = $this->titlePathResolver->getTitlePath($file->getRealPath());
            if ($titlePath !== '') {
                $this->chosen[$titlePath][] = $file->getRealPath();
            }
        }
    }

    /**
     * The first file of a title makes the title's one request, and every file of the title carries
     * its outcome. Each file keeps the change in its own history, because its series is what changed,
     * and the folder's history shows the run's changes to its files as one.
     */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $titlePath = $this->titlePathResolver->getTitlePath($taskRunFile->getRealPath());
        if ($titlePath === '') {
            return ItemResult::skipped(TaskSkip::of(self::NOT_SERIES));
        }
        $this->run ??= $this->runs->create();
        if ($this->run->ended() !== '' && !isset($this->settled[$titlePath])) {
            return ItemResult::skipped(TaskSkip::of(self::ENDED)->withDetail(FileReportDetail::text($this->run->ended())));
        }
        $first = !isset($this->settled[$titlePath]);
        if ($first) {
            $paths = $this->chosen[$titlePath] ?? [$taskRunFile->getRealPath()];
            $this->settled[$titlePath] = $this->settleSeries($this->run, $titlePath, $taskRunFile->getRealPath(), $paths);
        }
        $result = $this->settled[$titlePath];
        if ($first && $result->kind !== LockResultKind::Refused) {
            $this->reportUnit($taskRunFile, self::report($result));
        }

        return match ($result->kind) {
            LockResultKind::Failed  => $this->failed($result, basename(PathNormalizer::toUnix($titlePath)), $first),
            LockResultKind::Refused => $this->refused($result, $taskRunFile, $first),
            LockResultKind::Would   => Result::successWithObject(new ProcessOutcomeBuilder()->markWouldChange()->report(self::report($result))->build()),
            LockResultKind::Done    => Result::successWithObject(new ProcessOutcomeBuilder()->recordMetadataChange($this->fact($result->fields))->report(self::report($result))->build()),
        };
    }

    /**
     * A series or movie the run could not finish. The run's message names the server and why once,
     * so only the first such series is an error row, which names the series on the line after "A
     * series or movie could not be finished:", and the rest are in the task log. The failure the row of the
     * run shows keeps the words every such row shares, because the row names its series already.
     *
     * @return Result<never>
     */
    private function failed(LockResult $result, string $name, bool $first): Result
    {
        $cause = $result->failure ?? Result::runtimeFailure('The run ended early');
        if ($first && !$this->failedBefore) {
            Result::commandFailure("A series or movie could not be finished:\n" . LogText::name($name), LogLevel::Error)
                ->withCause($cause)
                ->withCategory(LogCategory::forClass(self::class))
                ->log($this->resultHandler, __METHOD__);
        }
        $this->failedBefore = $this->failedBefore || $first;

        return Result::commandFailure('The series or movie could not be finished', LogLevel::Debug)
            ->withCause($cause)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A series or movie with what a run that could not finish it had, where this one retries it. That run's row
     * stands for its chosen files, and the retry is given the row's own file alone.
     *
     * @param list<string> $paths
     */
    private function settleSeries(MetadataLockRun $run, string $titlePath, string $file, array $paths): LockResult
    {
        $retried = $this->runOptions->getRetriedJobId();
        $kept = $retried === null ? Result::successWithArray([], '', LogLevel::Debug) : $this->keptBy($retried, self::FAILED_GROUP . hash('sha256', $titlePath));
        if ($kept->isFailure()) {
            return LockResult::failed($kept);
        }
        $shown = $this->preview($titlePath);
        if ($shown->isFailure()) {
            return LockResult::failed($shown);
        }
        $preview = $shown->getValue();
        $files = Cast::toNonEmptyStringList($kept->getValue()[self::KEPT_FILES] ?? []);
        if (in_array($file, $files, true)) {
            $paths = array_values(array_unique([...$paths, ...$files]));
            $preview ??= Cast::toBool($kept->getValue()[self::KEPT_PREVIEWED] ?? false) ? self::items($kept->getValue()) : null;
        }
        $result = $this->processSeries($run, $titlePath, $paths, $preview);
        if ($result->kind === LockResultKind::Failed) {
            $this->recorder()?->recordGroup(self::FAILED_GROUP . hash('sha256', $titlePath), null, [self::KEPT_FILES => $paths, self::KEPT_PREVIEWED => $preview !== null, self::KEPT_ITEMS => $preview ?? []]);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, string>
     */
    protected static function items(array $values): array
    {
        return array_map(Cast::toString(...), Cast::toStringKeyedArray($values[self::KEPT_ITEMS] ?? []));
    }

    /**
     * @param array<string, LockField> $switches The options that choose a field, by key.
     * @return list<LockField>
     */
    protected function fields(array $switches): array
    {
        $fields = [];
        foreach ($switches as $option => $field) {
            if (Cast::toBool($this->taskRunOptions->get($option, true))) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    /** The run's recorder, whose values the run it is a preview of reads. Null on the command line. */
    protected function recorder(): ?TaskResultRecorder
    {
        return $this->getResultRecorder();
    }

    /**
     * What a run kept under a name, null where it kept nothing.
     *
     * @return Result<array<string, mixed>>
     */
    protected function keptBy(int $jobId, string $groupKey): Result
    {
        return $this->results->findGroupValues($jobId, $groupKey)->log($this->resultHandler, __METHOD__);
    }

    /** @return Result<ProcessOutcome> */
    private function refused(LockResult $result, TaskRunFile $taskRunFile, bool $first): Result
    {
        $reasons = [];
        $servers = [];
        foreach ($result->refusals as $refusal) {
            $reason = self::reason($refusal->refusal, $refusal->server);
            $reasons[$reason->reason] = $reason;
            $servers[$reason->reason][] = $refusal->server;
        }
        $details = self::details($result);
        if (count($reasons) > 1) {
            // The line of the reason says that the server shows another series or movie, so its own line does not.
            $another = array_map(static fn(ServerRefusal $refusal): string => $refusal->server . ': ', array_filter($result->refusals, static fn(ServerRefusal $refusal): bool => $refusal->refusal === LockRefusal::AnotherWork));
            $details = array_filter($details, static fn(FileReportDetail $detail): bool => !str_ends_with($detail->text, LockText::SHOWN_AS_ANOTHER_WORK) || !array_any($another, static fn(string $server): bool => str_starts_with($detail->text, $server)));
            $notes = [];
            foreach ($reasons as $text => $reason) {
                $line = ListWords::joined($servers[$text]) . ': ' . $text;
                // A detail that gives the reason with where to act on it stands for the reason's line.
                $said = array_find_key($details, static fn(FileReportDetail $detail): bool => str_starts_with(NameMark::plain($detail->text), NameMark::plain($line)));
                $notes[] = new SkipNote($reason, $said === null ? $line . '.' : $details[$said]);
                if ($said !== null) {
                    unset($details[$said]);
                }
            }
            $skip = TaskSkip::fromNotes(self::SERVERS_DIFFER, $notes, count: count($result->refusals));
        } else {
            $skip = self::reason($result->refusal, $result->server);
        }
        foreach ($details as $detail) {
            $skip = $skip->withDetail($detail);
        }
        if ($first) {
            $this->reportUnit($taskRunFile, $skip);
        }

        // Reasons that differ are never all done, so the row says that something is left to do.
        return count($reasons) < 2 && $result->refusal?->isDone() === true ? ItemResult::unchanged($skip) : ItemResult::skipped($skip);
    }

    private static function reason(?LockRefusal $refusal, string $server): TaskSkip
    {
        return match ($refusal) {
            LockRefusal::Busy            => TaskSkip::of(self::BUSY),
            LockRefusal::NotThere, null  => TaskSkip::of(self::NOT_THERE),
            LockRefusal::AnotherWork     => TaskSkip::of(self::ANOTHER_WORK),
            LockRefusal::NotAllowed      => TaskSkip::of(self::NOT_ALLOWED, server: $server),
            LockRefusal::NothingToLock   => TaskSkip::of(self::NOTHING_TO_LOCK),
            LockRefusal::LockedAlready   => TaskSkip::of(self::LOCKED_ALREADY),
            LockRefusal::NothingToUnlock => TaskSkip::of(self::NOTHING_TO_UNLOCK),
            LockRefusal::AnotherServer   => TaskSkip::of(self::ANOTHER_SERVER),
            LockRefusal::NotAsked        => TaskSkip::of(self::NOT_ASKED, server: $server),
        };
    }

    private static function report(LockResult $result): FileReport
    {
        $report = FileReport::summary($result->summary);
        foreach (self::details($result) as $detail) {
            $report = $report->withDetail($detail);
        }

        return $report;
    }

    /** @return list<FileReportDetail> */
    private static function details(LockResult $result): array
    {
        $details = array_map(FileReportDetail::text(...), $result->details);
        foreach ($result->episodes as $label => $episodes) {
            $details[] = FileReportDetail::tags($label, $episodes, FileReportTagTone::Kept);
        }

        return $details;
    }
}
