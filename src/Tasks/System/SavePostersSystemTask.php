<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\Cli\RunOptions;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionReach;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionsNotRead;
use App\Connections\Registry\OnlyConnectionOutages;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\ImageCache\ArtworkCacheStore;
use App\Library\Artwork\ArtworkFrom;
use App\Library\Artwork\PosterSave;
use App\Library\Artwork\PosterSaveOutcome;
use App\Library\Artwork\PosterSavesOwed;
use App\Library\Artwork\TitleAgeRepository;
use App\Library\Artwork\TitlePosterSaver;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Execution\BackgroundTaskRoom;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Jobs\ActiveLibraryScans;
use Override;

/**
 * Save Posters: saves the poster of each title a library scan or Get Latest fetched, before a page
 * asks for it. {@see PosterSavesOwed} names the titles, {@see TitlePosterSaver} says which of them
 * a page would wait for and saves each from the source a page reads first, and
 * {@see SavePostersDuty} starts the run.
 *
 * The newest titles go first, because the Recently Added strip shows them, and one poster is
 * fetched at a time, which takes no turn of {@see \App\ImageCache\PosterFetchLane}, so a page never
 * waits for the run.
 *
 * It saves while there is free room, which ends at the size a trim of the artwork cache leaves. The
 * posters of the newest {@see SettingsRegistry::SAVE_POSTERS_ALWAYS_TITLES} titles of the library are
 * saved after that too, and make their room by dropping older images, in the order
 * {@see ArtworkCacheStore::saveAheadRoom()} gives. An image it saved counts as never looked at, so it
 * is dropped before any image a person looked at. The titles left then are no longer owed, because
 * every later run would find the same full cache, and their posters load when a page first shows
 * them. It leaves the posters of a connection that does not answer in the same way. A nearly full
 * disk ends the run whatever the title, and nothing is dropped for it.
 *
 * A run that a library scan, another run that needs the memory, its time limit, or a restart ended keeps its titles owed, so the next
 * run goes on with the posters that are still not saved. A run a person stopped does not.
 */
#[ReadsConnections]
final class SavePostersSystemTask implements ExecutableTask
{
    /** What the run does about the posters of one connection that did not answer, and of several. */
    public const string NOT_READ_ONE = 'its pictures load when a page first shows them';
    public const string NOT_READ_MANY = 'the posters they give load when a page first shows them';

    /** How many posters pass between two progress lines. */
    private const int PROGRESS_EVERY = 10;

    /** @var array<int, Connection|null> the connection of each row id the run met */
    private array $connections = [];

    /** @var array<string, int> how many requests in a row each connection left unanswered, by its id */
    private array $unanswered = [];

    /** @var array<string, true> the connections the run asks no more, by their ids */
    private array $down = [];

    /** @var array<string, true> the connections that left a poster unfetched, by their ids, with '' for one not known */
    private array $missed = [];

    /** @var array<string, string|null> when the first request to each connection reached nothing, by its id, or null once one failed another way */
    private array $silentSince = [];

    /** @var array<string, true> the connections the monitor was asked about since the last look, by their ids */
    private array $askedMonitor = [];

    /**
     * @param int $cacheLimit The artwork cache's limit, which a test makes smaller.
     */
    public function __construct(
        private readonly PosterSavesOwed $owed,
        private readonly TitlePosterSaver $saver,
        private readonly TitleAgeRepository $ages,
        private readonly ArtworkCacheStore $cache,
        private readonly ConnectionRepository $connectionRows,
        private readonly ConnectionRegistry $registry,
        private readonly ConnectionReach $reach,
        private readonly ActiveLibraryScans $scans,
        private readonly BackgroundTaskRoom $room,
        private readonly TaskDeadline $deadline,
        private readonly RunOptions $runOptions,
        private readonly ResultHandler $resultHandler,
        private readonly int $cacheLimit = SettingsRegistry::MEDIA_ARTWORK_CACHE_MAX_BYTES,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        if ($this->runOptions->isDryRun()) {
            return Result::dryRunNoOp(NameMark::fromStars('*Save Posters* saves nothing during a dry run.'));
        }
        $this->connections = $this->unanswered = $this->down = $this->askedMonitor = $this->missed = $this->silentSince = [];
        $notRead = $this->reach->notRead();
        $owed = $this->owed->owed();
        $ages = $this->ages->newestFirst();
        if ($ages->isFailure()) {
            return $ages;
        }
        $newest = array_slice($ages->getValue(), 0, SettingsRegistry::SAVE_POSTERS_ALWAYS_TITLES);
        $isNewest = array_fill_keys($newest, true);
        $reporter->emit('running', 0, 'Looking for the titles whose poster is not saved yet.', null, 'info');
        $waiting = [];
        $stopped = '';
        foreach (array_chunk(PosterSavesOwed::titlesOf($owed, $ages->getValue()), SettingsRegistry::SAVE_POSTERS_LOOK_TITLES) as $titles) {
            $stopped = $this->stopReason($context, $reporter);
            if ($stopped !== '') {
                break;
            }
            $waiting = [...$waiting, ...$this->saver->waiting($titles)];
        }

        // A look that was ended does not know how many posters are left, so its line names no number.
        $waiting = $stopped === '' ? $waiting : [];
        $total = count($waiting);
        $counts = ['saved' => 0, 'none' => 0, 'unanswered' => 0];
        $dropped = 0;
        $room = null;
        foreach ($waiting as $at => $titleId) {
            if ($at % SettingsRegistry::SAVE_POSTERS_SCAN_LOOK === 0) {
                $stopped = $this->stopReason($context, $reporter);
                $this->askedMonitor = [];
            }
            if ($stopped !== '') {
                break;
            }
            if ($room === null || $at % SettingsRegistry::SAVE_POSTERS_ROOM_LOOK === 0) {
                $dropped += $room?->dropped() ?? 0;
                $room = $this->cache->saveAheadRoom($newest, $this->cacheLimit);
            }
            if (!(isset($isNewest[$titleId]) ? $room->canBeMade() : $room->isFree())) {
                $stopped = 'room';
                break;
            }
            $save = $this->saver->save($titleId, fn(int $connection, ArtworkFrom $source): bool => $this->isDown($connection, $source, $notRead));
            $this->noteAnswers($save, $notRead);
            $this->noteMissed($save);
            if ($save->outcome === PosterSaveOutcome::NotKept) {
                $stopped = $this->cache->hasNearlyFullDisk() ? 'disk' : 'kept';
                break;
            }
            if (isset($isNewest[$titleId])) {
                $room->takeAndMakeRoom($save->bytes);
            } else {
                $room->take($save->bytes);
            }
            $counts[match ($save->outcome) {
                PosterSaveOutcome::Saved    => 'saved',
                PosterSaveOutcome::NoPoster => 'none',
                default                     => 'unanswered',
            }]++;
            if (($at + 1) % self::PROGRESS_EVERY === 0) {
                $reporter->systemCount($at + 1, $total);
                $reporter->emit('running', min(99, intdiv(100 * ($at + 1), $total)), 'Saving the posters that are not saved yet.', null, 'info');
            }
        }

        $dropped += $room?->dropped() ?? 0;

        if ($stopped === 'limit') {
            // The posters it did not reach stay owed, so the next run goes on with them.
            $limit = $this->deadline->runLimitStop('Save Posters', $counts['saved'] > 0 ? 'it saved ' . CountFormatter::withNoun($counts['saved'], 'poster', 'posters') : '');
            if ($limit !== null) {
                return $limit;
            }
        }
        if ($stopped !== 'scan' && $stopped !== 'memory') {
            $this->owed->settle(array_keys($owed));
        }
        if ($stopped === 'canceled') {
            return Result::noOp(self::sentences($stopped, $counts, $total, '', $dropped), LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }
        $message = self::sentences($stopped, $counts, $total, $notRead->sentences(self::NOT_READ_ONE, self::NOT_READ_MANY), $dropped);
        // A run that saved nothing and met no problem is no news, so it adds no row to the Events page.
        $errors = in_array($stopped, ['disk', 'kept'], true) || !$notRead->isEmpty() || $counts['unanswered'] > 0;
        $notable = $counts['saved'] > 0 || $errors;

        // A look that was ended knows no whole, so its run counts nothing.
        $count = $stopped !== '' && $total === 0 ? null : new SystemTaskCount($counts['saved'], $total, 'poster', 'posters', 'saved', $counts['unanswered']);
        $onlyOutages = $stopped !== 'disk' && $stopped !== 'kept' ? $this->onlyOutages($notRead) : null;
        $outcome = new SystemTaskOutcome($message, $notable, $errors, count: $count, onlyOutages: $onlyOutages);

        return Result::successWithObject($outcome, $outcome->terminalMessage(), $notable ? LogLevel::Info : LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The closing sentences under the task's name: the connections that did not answer, what was
     * dropped to make room, and why the rest were not saved. How many posters were saved of how many
     * is the run's {@see SystemTaskCount}, which the results bar shows, so no sentence repeats it.
     * How many older pictures were dropped and how many titles no source has a poster for stay
     * here, because they count other things than the posters the bar counts.
     *
     * @param string $stopped why the run ended early: 'canceled', 'scan', 'memory', 'room', 'disk', 'kept', or '' for a run that reached every title
     * @param array{saved: int, none: int, unanswered: int} $counts
     * @param int $total the titles whose poster was not saved when the run began
     * @param string $lead the sentences that name the connections that did not answer, or ''
     * @param int $dropped the images that were dropped to make room
     */
    public static function sentences(string $stopped, array $counts, int $total, string $lead, int $dropped): string
    {
        if ($total === 0) {
            return match ($stopped) {
                'canceled' => NameMark::fromStars('*Save Posters* was stopped before it saved a poster.'),
                'scan'     => 'Paused for a library scan before it saved a poster. The next run starts after the scan.',
                'memory'   => BackgroundTaskRoom::PAUSED,
                default    => '',
            };
        }
        $left = $total - array_sum($counts);
        $rest = $left === 1 ? 'The one left loads when a page first shows it.' : 'The rest load when a page first shows them.';

        return implode(' ', array_filter([
            $lead,
            $dropped === 0 ? '' : ($dropped === 1
                ? 'To make room, Tabularr dropped 1 older picture, which loads again when a page shows it.'
                : 'To make room, Tabularr dropped ' . CountFormatter::format($dropped) . ' older pictures, which load again when a page shows them.'),
            $counts['none'] === 0 ? '' : 'No source has a poster for ' . CountFormatter::withNoun($counts['none'], 'title', 'titles') . '.',
            $counts['unanswered'] === 0 || $lead !== '' ? '' : ($counts['unanswered'] === 1 ? 'The poster that could not be fetched now loads when a page first shows it.' : 'The posters that could not be fetched now load when a page first shows them.'),
            match ($stopped) {
                'canceled' => NameMark::fromStars('*Save Posters* was stopped. ') . $rest,
                'scan'     => 'Paused for a library scan. The next run goes on after the scan.',
                'memory'   => BackgroundTaskRoom::PAUSED,
                'room'     => NameMark::fromStars('*Save Posters* stopped because the space Tabularr keeps for artwork is full, which then keeps pictures only for the ')
                    . CountFormatter::format(SettingsRegistry::SAVE_POSTERS_ALWAYS_TITLES) . ' newest titles. ' . $rest,
                'disk'     => NameMark::fromStars('*Save Posters* stopped because the disk that holds the data of Tabularr is nearly full. ') . $rest,
                'kept'     => NameMark::fromStars('*Save Posters* stopped because Tabularr could not write to its artwork folder. ') . $rest,
                default    => '',
            },
        ], static fn(string $sentence): bool => $sentence !== ''));
    }

    /** Why the run ends before its next poster: 'canceled', 'limit', 'scan', 'memory', or '' to go on. */
    private function stopReason(TaskExecutionContext $context, TaskProgressReporter $reporter): string
    {
        if ($reporter->isCancelRequested()) {
            return 'canceled';
        }
        if ($this->deadline->runLimitFailure() !== null) {
            return 'limit';
        }
        $scan = $this->scans->any()->log($this->resultHandler, __METHOD__);

        return match (true) {
            $scan->isSuccess() && $scan->getValue() => 'scan',
            $this->room->mustEnd($context->getTaskKey(), $context->getJobId(), $context->getOrigin()) => 'memory',
            default => '',
        };
    }

    /**
     * Whether the run asks the connection nothing more, because it left
     * {@see SettingsRegistry::SAVE_POSTERS_UNANSWERED_MAX} requests in a row unanswered, or because
     * the connection monitor holds it unavailable, which is asked once between two looks for a scan.
     * The monitor says nothing about a metadata provider's images, because it asks the provider's
     * service with a key and the images come from another host that needs none.
     */
    private function isDown(int $rowId, ArtworkFrom $source, ConnectionsNotRead $notRead): bool
    {
        $connection = $this->connection($rowId);
        if ($connection === null) {
            return false;
        }
        if ($source === ArtworkFrom::Sources && !isset($this->down[$connection->id]) && !isset($this->askedMonitor[$connection->id])) {
            $this->askedMonitor[$connection->id] = true;
            if ($this->reach->heldUnavailable($connection, $notRead)) {
                $this->down[$connection->id] = true;
            }
        }

        return isset($this->down[$connection->id]);
    }

    /** Keeps which connections left a poster unfetched, with '' for one no connection is known for. */
    private function noteMissed(PosterSave $save): void
    {
        if ($save->outcome !== PosterSaveOutcome::Unanswered) {
            return;
        }
        $first = $save->connection === null ? null : $this->connection($save->connection);
        foreach ($save->unanswered !== [] ? array_keys($save->unanswered) : [$first->id ?? ''] as $id) {
            $this->missed[$id] = true;
        }
    }

    /**
     * The run's problem when every poster it could not fetch was missed for a connection that gave
     * it nothing to read, else null. A connection with a few such posters has no sentence of its
     * own, and it is judged here as one the run names is.
     */
    private function onlyOutages(ConnectionsNotRead $notRead): ?OnlyConnectionOutages
    {
        $asked = $this->reach->notRead();
        foreach ([...array_keys($this->missed), ...array_column(array_column($notRead->failures() ?? [], 'connection'), 'id')] as $id) {
            $connection = $this->registry->getConnection((string) $id);
            if ($connection === null) {
                return null;
            }
            if (!$notRead->wasLeftOut($connection->id)) {
                $metAt = $this->silentSince[$id] ?? null;
                $asked->failed($connection, $metAt === null ? null : ConnectionFailure::NoAnswer, $metAt);
            }
        }
        if (!$asked->isEmpty()) {
            return $this->reach->onlyOutages($asked);
        }

        return $notRead->isEmpty() ? null : new OnlyConnectionOutages();
    }

    /** Counts the requests in a row a connection left unanswered, and gives it up at the most. */
    private function noteAnswers(PosterSave $save, ConnectionsNotRead $notRead): void
    {
        $first = $save->connection === null ? null : $this->connection($save->connection);
        if ($first !== null && $save->outcome !== PosterSaveOutcome::Unanswered && !isset($save->unanswered[$first->id])) {
            unset($this->unanswered[$first->id]);
        }
        foreach ($save->unanswered as $id => $reachedNothing) {
            $this->silentSince[$id] = $reachedNothing ? (array_key_exists($id, $this->silentSince) ? $this->silentSince[$id] : DbClock::now()) : null;
            $this->unanswered[$id] = ($this->unanswered[$id] ?? 0) + 1;
            $connection = $this->registry->getConnection($id);
            if ($this->unanswered[$id] >= SettingsRegistry::SAVE_POSTERS_UNANSWERED_MAX && $connection !== null) {
                $this->down[$id] = true;
                $notRead->failed($connection, null);
            }
        }
    }

    private function connection(int $rowId): ?Connection
    {
        if (!array_key_exists($rowId, $this->connections)) {
            $row = $this->connectionRows->resolveById($rowId)->log($this->resultHandler, __METHOD__);
            $this->connections[$rowId] = $row->isFailure() || $row->getValue() === null ? null : $this->registry->getConnection($row->getValue()['config_key'] ?? '');
        }

        return $this->connections[$rowId];
    }
}
