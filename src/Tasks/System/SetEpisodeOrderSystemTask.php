<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionReach;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionsNotRead;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SentenceEnd;
use App\MediaServer\EpisodeOrders\EpisodeOrderRunner;
use App\MediaServer\EpisodeOrders\OrderFollowUps;
use App\MediaServer\EpisodeOrders\OrderOutcome;
use App\MediaServer\EpisodeOrders\OrderRequest;
use App\MediaServer\EpisodeOrders\OrderRunReport;
use App\MediaServer\EpisodeOrders\OrderServerFactory;
use App\MediaServer\EpisodeOrders\OrderWish;
use App\MediaServer\MediaServerPause;
use App\Realtime\Mercure\Events\ProviderMatchesChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Jobs\TaskQueueRepository;
use Override;

/**
 * Set Episode Order in Media Servers: sets the order series follow on a media server, with the watch marks saved
 * before and put back after. Where the server did not show a series in its new order yet when the run read it
 * right after the change, the run keeps going and reads the series again 5, 15, 30, and 60 seconds after its
 * change, ending as soon as the server shows every series it set, see {@see OrderFollowUps::readSoon()}.
 * The task runs one at a time, so those reads stop as soon as another run of it waits in the queue, and that
 * run's change starts at once. A series the server still does not show then keeps its first owed read, which
 * Finish Media Server Reads makes, so its card's Updating still clears at that read.
 *
 * What it logs is titles, orders, counts, and account names. Who watched what is in the save alone.
 *
 * A server the connection monitor holds unavailable is asked nothing, and one that does not answer
 * is named first in the message, with why, and the run ends Completed with errors.
 */
#[ReadsConnections]
final readonly class SetEpisodeOrderSystemTask implements ExecutableTask
{
    /** The one connection, by row id. */
    public const string OPTION_CONNECTION = 'connection_ids';

    /** The series with the order each is to follow, such as `123=order:tvdbDvd`. */
    public const string OPTION_SERIES = 'series';

    /** Saves every account's watch history of the series first. */
    public const string OPTION_SAVE = 'save_first';

    /** Puts back what the change moved, which needs the save and the connection's permission. */
    public const string OPTION_PUT_BACK = 'put_back';

    /**
     * The series whose watch history is saved and put back, by title, because their change can move
     * watch marks. Empty means every series of the run.
     */
    public const string OPTION_PRESERVE = 'preserve';

    public const string OPTION_DRY_RUN = 'dry_run';

    /** What a run did about a server it could not read, for a real run and for a dry run. */
    private const string NOT_READ = 'no episode order was set there';
    private const string NOT_READ_DRY_RUN = 'no episode order was checked there';

    public function __construct(
        private OrderServerFactory $servers,
        private ConnectionRegistry $connections,
        private ConnectionRepository $repository,
        private EpisodeOrderRunner $runner,
        private TaskDeadline $deadline,
        private VersionedCache $cache,
        private ResultHandler $resultHandler,
        private MediaServerPause $pause,
        private MercurePublisher $publisher,
        private ConnectionReach $reach,
        private OrderFollowUps $followUps,
        private TaskQueueRepository $queue,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        $asked = $this->asked($context)->log($this->resultHandler, __METHOD__);
        if ($asked->isFailure()) {
            return Result::invalidArgumentFailure(ReaderMessage::of($asked), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $asked = $this->asked($context)->log($this->resultHandler, __METHOD__);
        if ($asked->isFailure()) {
            return $asked;
        }
        [$connection, $request] = $asked->getValue();
        $notRead = $this->reach->notRead();
        if ($this->reach->heldUnavailable($connection, $notRead)) {
            return $this->notRead($notRead, $request->dryRun);
        }
        $withdrawn = '';
        $ran = $this->runner->run(
            $connection,
            $request,
            static fn(string $message, int $percent) => $reporter->emit('running', $percent, $message, null, 'info'),
            function () use ($reporter, $connection, $request, &$withdrawn): bool {
                $withdrawn = $withdrawn === '' ? $this->withdrawn($connection, $request) : $withdrawn;

                return $withdrawn !== '' || $reporter->isCancelRequested() || $this->deadline->runLimitFailure() !== null;
            },
        )->log($this->resultHandler, __METHOD__);
        if ($ran->isFailure()) {
            $failure = ConnectionFailure::of($ran);
            if ($failure !== null) {
                $notRead->failed($connection, $failure);

                return $this->notRead($notRead, $request->dryRun);
            }

            return Result::runtimeFailure(ReaderMessage::of($ran))->withCategory(LogCategory::forClass(self::class));
        }
        $report = $ran->getValue();
        if ($report->setIds !== []) {
            // Every open page draws again a view of Metadata Matches that shows a series the run set,
            // so its card leaves a view it no longer belongs to, in this tab and every other.
            $this->publisher->publishEvent(MercureTopics::tasks(), new ProviderMatchesChangedEvent($report->setIds, redraw: true))
                ->log($this->resultHandler, __METHOD__);
        }
        if (!$request->dryRun && $report->setIds !== []) {
            // The run keeps going while a server is still applying the new order, and reads those series again
            // soon after their change, so a card's Updating clears at the read that finds the server done.
            $queueUnread = false;
            $soon = $this->followUps->readSoon(
                $connection,
                $report->setIds,
                static fn(string $message) => $reporter->emit('running', 99, $message, null, 'info'),
                function () use ($reporter, $context, &$queueUnread): bool {
                    return $reporter->isCancelRequested() || $this->deadline->runLimitFailure() !== null || $this->anotherRunWaits($context, $queueUnread);
                },
                static fn(): float => microtime(true),
                static function (float $seconds): void {
                    usleep((int) ($seconds * 1_000_000));
                },
            );
            $report = $report->afterSoonReads($soon);
        }
        $stopped = $this->deadline->runLimitFailure();
        if ($stopped !== null) {
            return $stopped;
        }
        $message = trim(self::sentence($report, $request) . ($withdrawn === '' ? '' : ' The run ended early. ' . $withdrawn));
        $outcome = new SystemTaskOutcome($message, $report->set !== [] || !$request->dryRun, $withdrawn !== '' || $report->hasWarnings(), count: self::count($report, $request));

        return Result::successWithObject($outcome, $outcome->terminalMessage())
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether another run of this task waits in the queue, which ends the reads soon after the change,
     * because the task runs one at a time and that run's change would otherwise wait up to a minute for
     * them. A queue that cannot be read is logged once and asked nothing more in the run, through
     * `$unread`, so the reads go on as though no run waited.
     */
    private function anotherRunWaits(TaskExecutionContext $context, bool &$unread): bool
    {
        if ($unread) {
            return false;
        }
        $waiting = $this->queue->listQueuedJobsByTaskKeys([$context->getTaskKey()], 1)->log($this->resultHandler, __METHOD__);
        if ($waiting->isFailure()) {
            $unread = true;

            return false;
        }
        if ($waiting->getValue() === []) {
            return false;
        }
        Result::success(NameMark::fromStars('Another run of *Set Episode Order* waits, so this run stops reading the series it set again, and *Finish Media Server Reads* reads those the server does not show in the new order yet.'), LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);

        return true;
    }

    /**
     * The outcome of a run whose server could not be read: the sentence that names it, says why, and
     * says no order was set, Completed with errors.
     *
     * @return Result<TaskOutcome|null>
     */
    private function notRead(ConnectionsNotRead $notRead, bool $dryRun): Result
    {
        $what = $dryRun ? self::NOT_READ_DRY_RUN : self::NOT_READ;
        $message = $notRead->sentences($what, $what);

        return Result::successWithObject(new SystemTaskOutcome($message, false, true, onlyUnavailableConnections: $this->reach->namesOnlyUnavailable($notRead)), $message)->withCategory(LogCategory::forClass(self::class));
    }

    /** Why the run may not go on: its connection was changed or turned off, or its permission is gone. Read from the settings as they are now. */
    private function withdrawn(Connection $began, OrderRequest $request): string
    {
        $this->cache->beginRequest();
        $now = $this->connections->getConnection($began->id);

        return match (true) {
            $now === null || !$now->enabled => $began->name . ' is off or no longer connected.',
            [$now->address, $now->port, $now->ssl, $now->baseUrl, $now->apiKey] !== [$began->address, $began->port, $began->ssl, $began->baseUrl, $began->apiKey] => $now->name . ' was changed while it ran.',
            !$request->dryRun && !$now->allows(ConnectionChange::EpisodeOrders) => ConnectionChange::EpisodeOrders->isOffIn($now),
            !$request->dryRun && $request->putBack && !$now->allows(ConnectionChange::WatchHistory) => ConnectionChange::WatchHistory->isOffIn($now),
            $request->dryRun => '',
            default => $this->pause->reasonForKey($now->id, $now->name),
        };
    }

    /**
     * The run's count, which the results bar shows: the series whose order it set of those it met,
     * the ones that follow their order already included, or null for a run that met none.
     */
    public static function count(OrderRunReport $report, OrderRequest $request): ?SystemTaskCount
    {
        $set = count($report->set);
        $whole = $set + count($report->same);

        return $whole === 0 ? null : new SystemTaskCount($set, $whole, 'series', 'series', $request->dryRun ? 'would be set' : 'set');
    }

    /** The closing line. It names the first series of each kind, and the run's log names every one. */
    public static function sentence(OrderRunReport $report, OrderRequest $request): string
    {
        // The series set of those asked about are the run's count, which the results bar shows, so
        // only a run that met no series says so here.
        $sentences = self::count($report, $request) === null ? [$request->dryRun ? 'No order would be set.' : 'No order was set.'] : [];
        $good = [];
        $warned = 0;
        $told = 0;
        foreach ($report->outcomes as $name => $outcome) {
            if ($outcome->kind === OrderOutcome::WARNING) {
                if (++$warned <= ListWords::LISTED) {
                    $sentences[] = SentenceEnd::of($name . ': ' . ($outcome->briefText !== '' ? $outcome->briefText : $outcome->text));
                }
                continue;
            }
            // What the server showed is said under the series' name, because "Watch history:"
            // speaks only of the marks.
            if ($outcome->shown !== '' && ++$told <= ListWords::LISTED) {
                $sentences[] = SentenceEnd::of($name . ': ' . ($outcome->briefShown !== '' ? $outcome->briefShown : $outcome->shown));
            }
            $marks = $outcome->shown !== '' ? $outcome->marks : $outcome->text;
            if ($marks !== '') {
                $good[] = $marks;
            }
        }
        if ($told > ListWords::LISTED) {
            $sentences[] = 'The log of the run says what the server showed of ' . CountFormatter::withNoun($told - ListWords::LISTED, 'more series', 'more series') . '.';
        }
        if ($warned > ListWords::LISTED) {
            $sentences[] = CountFormatter::withNoun($warned - ListWords::LISTED, 'more series needs a look', 'more series need a look') . ', and the log of the run names ' . ($warned - ListWords::LISTED === 1 ? 'it.' : 'them.');
        }
        if ($good !== []) {
            $sentences[] = count($good) === 1 ? 'Watch history: ' . lcfirst($good[0]) . '.' : 'The watch history of ' . CountFormatter::withNoun(count($good), 'series', 'series') . ' is as saved.';
        }
        if ($report->unsaved !== []) {
            $sentences[] = 'The watch history of ' . ListWords::joined($report->unsaved) . ' was not saved.';
        }
        if ($report->owed) {
            $sentences[] = NameMark::fromStars('*Restore Watch History After Renames* puts back what is left.');
        }
        $left = [];
        foreach ($report->left as $name => $reason) {
            $left[$reason][] = $name;
        }
        foreach ($left as $reason => $names) {
            $sentences[] = (count($names) > ListWords::LISTED ? ListWords::firstAndMore($names) : ListWords::joined($names)) . (count($names) === 1 ? ' was' : ' were') . ' left out. ' . $reason;
        }

        return implode(' ', $sentences);
    }

    /** @return Result<array{Connection, OrderRequest}> */
    private function asked(TaskExecutionContext $context): Result
    {
        $config = $context->getConfig();
        $rowId = Cast::toUniquePositiveIntList($config[self::OPTION_CONNECTION] ?? null)[0] ?? 0;
        $row = $this->repository->resolveById($rowId);
        if ($row->isFailure()) {
            return $row;
        }
        $connection = $this->connections->getConnection($row->getValue()['config_key'] ?? '');
        if ($connection === null || !array_any($this->servers->connections(), static fn(Connection $of): bool => $of->id === $connection->id)) {
            return self::refused('The media server is off, deleted, or has no episode orders.');
        }
        $wishes = [];
        foreach (Cast::toNonEmptyStringList($config[self::OPTION_SERIES] ?? null) as $text) {
            [$titleId, $name] = [...explode('=', $text, 2), ''];
            $wish = OrderWish::of($name);
            if (Cast::toInt($titleId) < 1 || $wish === null) {
                return self::refused('The order ' . $text . ' does not read.');
            }
            $wishes[Cast::toInt($titleId)] = $wish;
        }
        if ($wishes === []) {
            return self::refused('No series was chosen.');
        }
        $request = new OrderRequest(
            $wishes,
            Cast::toBool($config[self::OPTION_SAVE] ?? false),
            Cast::toBool($config[self::OPTION_PUT_BACK] ?? false),
            Cast::toBool($config[self::OPTION_DRY_RUN] ?? false),
            Cast::toUniquePositiveIntList($config[self::OPTION_PRESERVE] ?? null),
        );
        $problem = match (true) {
            $request->dryRun                                                              => '',
            !$connection->allows(ConnectionChange::EpisodeOrders)                         => ConnectionChange::EpisodeOrders->isOffIn($connection),
            $request->putBack && !$request->save                                          => 'Watch history can be put back only when it is saved first.',
            $request->putBack && !$connection->allows(ConnectionChange::WatchHistory)     => ConnectionChange::WatchHistory->isOffIn($connection),
            default                                                                       => $this->pause->reasonForKey($connection->id, $connection->name),
        };

        return $problem === '' ? Result::successWithArray([$connection, $request]) : self::refused($problem);
    }

    /** @return Result<never> */
    private static function refused(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }
}
