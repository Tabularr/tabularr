<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory\PutBack;

use App\Config\Model\PathMapper;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionReach;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionsNotRead;
use App\Core\AppVersion;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\MediaServer\MediaServerPause;
use App\MediaServer\Notify\LibraryScanAnswer;
use App\MediaServer\Notify\MediaServerNotifier;
use App\MediaServer\Notify\ServerFolderReadWait;
use App\MediaServer\WatchHistory\MediaServerWatchHistories;
use App\MediaServer\WatchHistory\MediaServerWatchHistory;
use App\MediaServer\WatchHistory\RunWatchAccounts;
use App\MediaServer\WatchHistory\SavedWatchMark;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchAccount;
use App\MediaServer\WatchHistory\WatchFileParts;
use App\MediaServer\WatchHistory\WatchHistoryRestorer;
use App\MediaServer\WatchHistory\WatchHistorySave;
use App\MediaServer\WatchHistory\WatchHistorySaver;
use App\MediaServer\WatchHistory\WatchHistoryServers;
use App\MediaServer\WatchHistory\WatchHistoryStore;
use App\MediaServer\WatchHistory\WatchItem;
use App\MediaServer\WatchHistory\WatchRestoreAction;
use App\MediaServer\WatchHistory\WatchRestoreLine;
use App\MediaServer\WatchHistory\WatchRestoreReport;
use App\MediaServer\WatchHistory\WatchRestoreRequest;

/**
 * Saves the watch history of series before their files take other numbers, and puts it back by
 * file after. A run that changes a server's episode order puts its own save back, and leaves what
 * it could not to this.
 *
 * A media server keeps what people watched by the episode, so a file that takes another number
 * takes the marks of that number's old file. Putting back waits until the server lists every file
 * under its new name and its answer holds still, and then makes each file's marks those of the
 * save. It compares them again two minutes later, because a server may read the series once more
 * and drop them. It clears only within the series of the save.
 *
 * Two libraries that number one series in two episode orders show a renamed file as another
 * episode in each for good, which no library scan changes. Their series are put back by episode
 * instead: each mark goes to its own episode in every library that shows it.
 */
class WatchPutBackService
{
    private const string SAVE_GONE = 'The saved watch history or its media server is no longer there.';
    private const string NO_NOTE = 'The data folder took no note of the change, so nothing was changed.';
    /** A put back that finds another server at the connection's address. */
    private const string ANOTHER_SERVER = '%s answers as another server than the one the watch history was saved from, so nothing was put back there. The saved history is in ' . NameMark::OPEN . SettingsPath::Backups->value . NameMark::CLOSE . ', and ' . NameMark::OPEN . 'Restore Watch History' . NameMark::CLOSE . ' with ' . NameMark::OPEN . 'Clear Marks Not in the Save' . NameMark::CLOSE . ' puts it back once that server answers again.';
    /** A server that is not asked to read the renamed files, with the server, the titles, and why. */
    private const string NOT_ASKED = '%1$s does not list the renamed files of %2$s, because %3$s. The watch history is saved. Scan the library in %1$s, and ' . AppVersion::NAME . ' puts the watch history back once the files are listed.';
    private const string BUSY = 'Another run changes %s, or its watch history is being put back. Run this again when that has ended.';
    /** What a put back by episode says, with the server, the series, the libraries, and the marks put back in each. */
    private const string BY_EPISODE = '%s shows %s %s, so each mark was put back on its own episode wherever a library shows that episode: %s.';

    public function __construct(
        private readonly WatchPutBackLedgers $ledgers,
        private readonly WatchHistoryServers $servers,
        private readonly MediaServerWatchHistories $histories,
        private readonly ConnectionRegistry $connections,
        private readonly WatchHistorySaver $saver,
        private readonly WatchHistoryStore $store,
        private readonly WatchHistoryRestorer $restorer,
        private readonly MediaServerNotifier $notifier,
        private readonly MonotonicClock $clock,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly MediaServerPause $pause,
        private readonly ConnectionReach $reach,
        private readonly ServerFolderReadWait $folderReadWait,
    ) {}

    /**
     * Saves what the accounts of each server hold of these series and opens the ledger of the run.
     * Nothing may be renamed when it fails.
     *
     * A history that an earlier run still owes is taken over and not saved again, because the
     * server shows the marks between the two runs on the wrong files.
     *
     * @param list<string> $titlePaths
     * @param array<string, array<array-key, string>> $series The series' names by connection and by the server's id.
     * @return Result<WatchPutBackStart>
     */
    public function begin(array $titlePaths, array $series, string $reason): Result
    {
        $touching = $this->ledgers->touching($titlePaths);
        if ($touching['busy'] !== []) {
            foreach ($touching['free'] as $ledger) {
                $ledger->release();
            }

            return self::busy($touching['busy']);
        }
        $ledger = $this->ledgers->start();
        if ($ledger === null) {
            return Result::fileSystemFailure('The data folder took no note of the rename, so nothing was renamed.')->withCategory(LogCategory::forClass(self::class));
        }
        $owed = [];
        foreach ($touching['free'] as $earlier) {
            foreach ($earlier->contents()->parts as $part) {
                if ($part->done) {
                    continue;
                }
                $owed[$part->connectionKey] = [...$owed[$part->connectionKey] ?? [], ...array_diff($this->store->find($part->save)->seriesIds ?? [], $part->without)];
            }
            if (!$ledger->takeOver($earlier)) {
                return $this->abandoned($ledger, $touching['free'], 'The data folder took no note of the rename, so nothing was renamed.');
            }
        }
        foreach ($titlePaths as $titlePath) {
            $ledger->title($titlePath);
        }
        $saved = [];
        $saves = [];
        $notPermitted = [];
        $unsaved = [];
        $puts = $owed !== [];
        foreach ($this->servers->all() as $connection) {
            $left = array_diff_key($series[$connection->id] ?? [], array_flip($owed[$connection->id] ?? []));
            if ($left === []) {
                continue;
            }
            // A paused server's series ids are the earlier server's.
            $paused = $this->pause->reasonForKey($connection->id, $connection->name);
            if ($paused !== '') {
                return $this->abandoned($ledger, $touching['free'], $paused . ' Nothing was renamed.');
            }
            $save = $this->saver->save($connection, $reason, [], $left, whole: true)->log($this->resultHandler, __METHOD__);
            if ($save->isFailure()) {
                return $this->abandoned($ledger, $touching['free'], $connection->name . ' was not saved. ' . ReaderMessage::of($save));
            }
            array_push($unsaved, ...array_map(static fn(UnreadWatchAccount $account): string => $account->name . ' on ' . $connection->name, $save->getValue()->unread));
            $saved[] = $connection->name;
            $saves[$connection->id] = $save->getValue();
            if (!$connection->allows(ConnectionChange::WatchHistory)) {
                $notPermitted[] = $connection->name;
                continue;
            }
            $shown = $this->shown($connection, $left, null);
            if ($shown->isFailure()) {
                return $this->abandoned($ledger, $touching['free'], $connection->name . ' did not list the series. ' . ReaderMessage::of($shown));
            }
            if ($shown->getValue() === []) {
                continue;
            }
            if (!$ledger->saved($connection->id, $save->getValue()->name, $shown->getValue())) {
                return $this->abandoned($ledger, $touching['free'], 'The data folder took no note of the rename, so nothing was renamed.');
            }
            $puts = true;
        }
        foreach ($touching['free'] as $earlier) {
            $earlier->finish();
        }
        if (!$puts) {
            $ledger->finish();
            $ledger = null;
        }

        return Result::successWithObject(new WatchPutBackStart($saved, $notPermitted, $ledger, $unsaved, $saves), 'Watch history saved.', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Reads the marks of one title of the run again, right before its turn, because a run over many
     * takes hours. Where somebody has another mark by now, they are saved anew and put back instead
     * of those of the start. Nothing of the title may be renamed when it fails.
     *
     * @param array<string, array<array-key, string>> $series The title's names by connection and by the server's id.
     * @return Result<null>
     */
    public function readAgain(WatchPutBackStart $start, string $titlePath, array $series): Result
    {
        foreach ($this->servers->all() as $connection) {
            $before = $start->saves[$connection->id] ?? null;
            // A series an earlier run still owes is in none of this run's saves.
            $of = $before === null ? [] : array_intersect_key($series[$connection->id] ?? [], array_flip($before->seriesIds));
            if ($before === null || $of === []) {
                continue;
            }
            $read = $this->readOneAgain($connection->allows(ConnectionChange::WatchHistory) ? $start->ledger : null, $connection, $before, [$titlePath], $of)->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                return Result::dependencyFailure(LogText::name($connection->name) . ' was not read again. ' . ReaderMessage::of($read), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))->withCause($read);
            }
        }

        return Result::success('The marks are as saved.', LogLevel::Debug);
    }

    /**
     * The save that holds the marks of some series of it as they are now: that one, or a new one, which
     * the ledger has put back in their place. A run that puts nothing back on the server hands no ledger.
     *
     * @param list<string> $titlePaths The folders of the series.
     * @param array<array-key, string> $series
     * @return Result<WatchHistorySave>
     */
    public function readOneAgain(?WatchPutBackLedger $ledger, Connection $connection, WatchHistorySave $before, array $titlePaths, array $series, ?RunWatchAccounts $listed = null): Result
    {
        $again = $this->saver->saveAgain($connection, $before, $series, $listed);
        if ($again->isFailure() || $again->getValue() === $before || $ledger === null) {
            return $again;
        }
        $shown = $this->shown($connection, $series, $listed);
        if ($shown->isFailure()) {
            return $shown;
        }

        return $ledger->savedAgain($connection->id, $again->getValue()->name, $shown->getValue(), $before->name, $titlePaths, $again->getValue()->seriesIds)
            ? $again
            : Result::fileSystemFailure(self::NO_NOTE)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether nobody changes these titles and no history of theirs is being put back. A history that
     * waits for a server nobody asks to read the files is not being put back.
     *
     * @param list<string> $titlePaths
     * @return Result<null>
     */
    public function free(array $titlePaths): Result
    {
        $touching = $this->ledgers->touching($titlePaths);
        $owing = false;
        foreach ($touching['free'] as $earlier) {
            $contents = $earlier->contents();
            $owing = $owing || ($contents->owes() && !$contents->isParked());
            $earlier->release();
        }

        return $touching['busy'] === [] && !$owing
            ? Result::success('Nothing is owed.', LogLevel::Debug)
            : self::busy($touching['busy'] !== [] ? $touching['busy'] : $titlePaths);
    }

    /**
     * @param list<string> $titlePaths
     * @return Result<never>
     */
    private static function busy(array $titlePaths): Result
    {
        $names = array_map(basename(...), $titlePaths);

        return Result::runtimeFailure(sprintf(self::BUSY, count($names) > ListWords::LISTED ? ListWords::firstAndMore($names) : ListWords::joined($names)), LogLevel::Notice)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Opens the ledger of a run that changes what a server shows of these series and puts their
     * history back itself. Where the run is ended, or the server goes away, the task puts it back.
     *
     * @param list<string> $titlePaths
     * @return Result<WatchPutBackLedger>
     */
    public function keep(array $titlePaths, Connection $connection, WatchHistorySave $save, ?RunWatchAccounts $listed = null): Result
    {
        $touching = $this->ledgers->touching($titlePaths);
        $held = false;
        foreach ($touching['free'] as $earlier) {
            $held = $held || !$earlier->contents()->isParked();
            $earlier->release();
        }
        if ($touching['busy'] !== [] || $held) {
            return self::busy($touching['busy'] !== [] ? $touching['busy'] : $titlePaths);
        }
        $ledger = $this->ledgers->start();
        if ($ledger === null) {
            return Result::fileSystemFailure(self::NO_NOTE)->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($titlePaths as $titlePath) {
            $ledger->title($titlePath);
        }
        $history = $this->histories->forType($connection->type);
        $baseUrl = $this->connections->buildConnectionBaseUrl($connection);
        $accounts = $history === null ? null : ($listed ?? new RunWatchAccounts())->of($history, $connection, $baseUrl)->log($this->resultHandler, __METHOD__);
        $seen = $history !== null && $accounts?->isSuccess() === true
            ? self::seen($history, $connection, $baseUrl, $accounts->getValue()->accounts, $save->seriesIds)->log($this->resultHandler, __METHOD__)
            : null;
        if ($seen === null || $seen->isFailure()) {
            $ledger->finish();

            return Result::dependencyFailure(LogText::name($connection->name) . ' did not list the series.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $shown = self::paths(array_merge(...array_values($seen->getValue())), (new PathMapper($connection->pathMappings))->withRefusalLog($this->resultHandler, __METHOD__));
        if (!$ledger->saved($connection->id, $save->name, $shown)) {
            $ledger->finish();

            return Result::fileSystemFailure(self::NO_NOTE)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject($ledger, 'The history is kept.', LogLevel::Debug);
    }

    /**
     * Puts back everything a ledger owes. The ledger is finished, or released for another try, or left
     * for the servers that are not asked to read the change, which the tries do not end, because the
     * marks go back as soon as such a server lists the files ({@see listsWhatItWaitedFor()}).
     *
     * @param callable(): bool $stop Whether the run was canceled or is out of time.
     * @param callable(string): void $say What the run is doing.
     * @param callable(): void $pause Waits between two looks at a server.
     * @param ConnectionsNotRead $notRead the servers the run could not read, which a server that
     *                                    did not answer or that the connection monitor holds
     *                                    unavailable is added to, rather than to the problems
     * @return Result<WatchPutBackOutcome>
     */
    public function putBack(WatchPutBackLedger $ledger, int $jobId, callable $stop, callable $say, callable $pause, ConnectionsNotRead $notRead): Result
    {
        $contents = $ledger->contents();
        $ledger->tried($jobId);
        $reports = [];
        $problems = [];
        $notes = [];
        $again = false;
        $waiting = [];
        $byServer = [];
        // The run's restores share it, so a server that kept no mark through one part's wait is
        // not waited for again by each part after it.
        $listed = new RunWatchAccounts();
        foreach ($contents->parts as $part) {
            if ($part->owes()) {
                $byServer[$part->connectionKey][] = $part;
            }
        }
        foreach ($byServer as $connectionKey => $parts) {
            if ($stop()) {
                break;
            }
            $done = $this->putServerBack((string) $connectionKey, $parts, $contents->titlePaths, $contents->isParked(), $stop, $say, $pause, $notRead, $listed);
            $problems = [...$problems, ...$done['problems']];
            $notes = [...$notes, ...$done['notes']];
            $waiting = [...$waiting, ...$done['waiting']];
            if ($done['report'] !== null) {
                $reports[] = ['connection' => (string) $connectionKey, 'server' => $this->servers->find((string) $connectionKey)->name ?? (string) $connectionKey, 'report' => $done['report']];
            }
            // An account the server stopped answering for has its marks where the rename left them.
            $again = $again || $done['again'] || ($done['report'] !== null && $done['report']->unread() !== []);
        }
        $again = $again && !$stop() && $contents->tries + 1 < SettingsRegistry::WATCH_PUT_BACK_TRIES;
        if (!$again && $waiting !== [] && $ledger->parked($waiting, array_values(array_diff(array_column($contents->parts, 'save'), array_column($waiting, 'save'))))) {
            $ledger->release();
        } elseif ($again) {
            $ledger->release();
        } else {
            $ledger->finish();
        }

        return Result::successWithObject(new WatchPutBackOutcome($reports, array_values(array_unique($problems)), $again, array_values(array_unique($notes))), 'Watch history put back.', LogLevel::Debug);
    }

    /**
     * Puts back every save of one server. A run that read a series again has several, and the server
     * reads its files to the end once for all of them.
     *
     * @param list<WatchPutBackPart> $parts
     * @param list<string> $titlePaths
     * @param bool $parked Whether an earlier task left the ledger for servers that are not asked, so a server is asked at once whether it lists the files.
     * @param callable(): bool $stop
     * @param callable(string): void $say
     * @param callable(): void $pause
     * @param RunWatchAccounts $listed What the run's restores share of each server.
     * @return array{report: WatchRestoreReport|null, problems: list<string>, notes: list<string>, again: bool, waiting: list<array{save: string, shown: list<string>, without: list<string>}>}
     *         Whether another try may mend a problem, and what waits for a server that is not asked to read the change.
     */
    private function putServerBack(string $connectionKey, array $parts, array $titlePaths, bool $parked, callable $stop, callable $say, callable $pause, ConnectionsNotRead $notRead, RunWatchAccounts $listed): array
    {
        $connection = $this->servers->find($connectionKey);
        $history = $connection === null ? null : $this->histories->forType($connection->type);
        if ($connection === null || $history === null) {
            return ['report' => null, 'problems' => [self::SAVE_GONE], 'notes' => [], 'again' => false, 'waiting' => []];
        }
        if (!$connection->allows(ConnectionChange::WatchHistory)) {
            return ['report' => null, 'problems' => [ConnectionChange::WatchHistory->label() . ' was turned off in ' . AppVersion::NAME . "'s " . $connection->name . ' connection. The saved history is in ' . NameMark::of(SettingsPath::Backups->value) . '.'], 'notes' => [], 'again' => false, 'waiting' => []];
        }
        $paused = $this->pause->reasonForKey($connection->id, $connection->name);
        if ($paused !== '') {
            return ['report' => null, 'problems' => [$paused], 'notes' => [], 'again' => true, 'waiting' => []];
        }
        // A server the connection monitor holds unavailable is asked nothing and waited for by
        // nobody, and what it owes is tried again, because no request can succeed now.
        if ($this->reach->heldUnavailable($connection, $notRead)) {
            return ['report' => null, 'problems' => [], 'notes' => [], 'again' => true, 'waiting' => []];
        }
        $baseUrl = $this->connections->buildConnectionBaseUrl($connection);
        $saved = array_values(array_unique(array_filter(array_map(fn(WatchPutBackPart $part): string => $this->store->find($part->save)->serverId ?? '', $parts))));
        $accounts = $this->awaitAccounts($history, $connection, $baseUrl, $saved[0] ?? '', $stop, $say, $pause)->log($this->resultHandler, __METHOD__);
        if ($accounts->isFailure()) {
            // A server that did not answer for the whole wait is named once in the sentence that
            // leads the task's message.
            $failure = ConnectionFailure::of($accounts);
            if ($failure !== null) {
                $notRead->failed($connection, $failure);

                return ['report' => null, 'problems' => [], 'notes' => [], 'again' => true, 'waiting' => []];
            }

            return ['report' => null, 'problems' => [ReaderMessage::of($accounts)], 'notes' => [], 'again' => true, 'waiting' => []];
        }
        $report = null;
        $problems = [];
        $notes = [];
        $again = false;
        $waiting = [];
        $steps = [];
        foreach ($parts as $part) {
            $save = $this->store->find($part->save);
            if ($save === null) {
                $problems[] = self::SAVE_GONE;
                continue;
            }
            $seriesIds = array_values(array_diff($save->seriesIds, $part->without));
            if ($seriesIds === []) {
                continue;
            }
            if ($stop()) {
                break;
            }
            /** @var array<string, LibraryScanAnswer> $unasked */
            $unasked = [];
            $step = $this->step($part, $save->limitedTo($seriesIds), $connection, $history, $baseUrl, $accounts->getValue(), $titlePaths, $parked, $stop, $say, $pause, $notes, $unasked, $listed);
            $put = $step()->log($this->resultHandler, __METHOD__);
            if ($unasked !== []) {
                $problems = [...$problems, ...self::notAsked($connection, $unasked)];
                $of = array_map(strval(...), array_keys($unasked));
                $waiting[] = [
                    'save'    => $part->save,
                    'shown'   => array_values(array_filter($part->shown, static fn(string $path): bool => self::titleOf($part->now($path), $of) !== null)),
                    'without' => $put->isSuccess() ? array_values(array_diff($seriesIds, $this->seriesOf($save, $part, $of))) : [],
                ];
                if ($put->isFailure() && $put->getFailureReason() instanceof LibraryScanAnswer) {
                    continue;
                }
            }
            if ($put->isFailure()) {
                $problems[] = ReaderMessage::of($put);
                $again = true;
                continue;
            }
            $report = $report === null ? $put->getValue() : $report->plus($put->getValue());
            $steps[] = $step;
        }
        for ($pass = 1; $steps !== [] && $pass <= SettingsRegistry::WATCH_PUT_BACK_PASSES && $this->settled($connection, $stop, $say, $pause); $pass++) {
            $changed = 0;
            foreach ($steps as $step) {
                $put = $step()->log($this->resultHandler, __METHOD__);
                $changed += $put->isSuccess() ? $put->getValue()->total('changed') : 0;
            }
            if ($changed === 0) {
                break;
            }
            $this->logger->info(LogText::name($connection->name) . ' dropped marks that were put back, so they were put back again.', LogCategory::forClass(self::class));
        }

        // A mark the server refused is still where the rename left it, and one a canceled run did
        // not see the server show yet may be, so the save stays owed.
        $refused = $report !== null && $report->total('failed') + $report->total('unseen') > 0;

        return ['report' => $report, 'problems' => $problems, 'notes' => $notes, 'again' => $again || $refused, 'waiting' => $waiting];
    }

    /**
     * What waits for the files of one save and then makes their marks those of the save. The series
     * whose libraries still show them in two episode orders after the library scan are put back by
     * episode, and the first such put back adds what it did to the notes. So are the series whose
     * libraries showed them in two episode orders when the history was saved, though they agree now,
     * because a file then held the marks of one episode in one library and of another in the other,
     * and putting both back on that file would give one episode the marks of two.
     *
     * @param list<WatchAccount> $accounts
     * @param list<string> $titlePaths
     * @param callable(): bool $stop
     * @param callable(string): void $say
     * @param callable(): void $pause
     * @param list<string> $notes
     * @param array<string, LibraryScanAnswer> $unasked The titles whose files the server does not list and is not asked to read, which are left out.
     * @param RunWatchAccounts $listed What the run's restores share of the server.
     * @return \Closure(): Result<WatchRestoreReport>
     */
    private function step(WatchPutBackPart $part, WatchHistorySave $save, Connection $connection, MediaServerWatchHistory $history, string $baseUrl, array $accounts, array $titlePaths, bool $parked, callable $stop, callable $say, callable $pause, array &$notes, array &$unasked, RunWatchAccounts $listed): \Closure
    {
        $since = $this->clock->now();
        $files = [];
        foreach ($part->moves as [$from]) {
            $files[$from] = $part->now($from);
        }
        $scanned = false;
        $told = false;
        $savedSplit = $this->savedInTwoOrders($save, $history, $connection, $baseUrl, $accounts);

        $held = $save->seriesIds;

        return function () use ($part, &$save, &$held, $connection, $history, $baseUrl, $accounts, $titlePaths, $parked, $since, $files, $stop, $say, $pause, $savedSplit, &$scanned, &$told, &$notes, &$unasked, $listed): Result {
            $waited = $this->awaitFiles($history, $connection, $baseUrl, $accounts, $held, $part, $titlePaths, $parked, $since, $stop, $say, $pause, $scanned, $unasked);
            if ($waited->isFailure()) {
                return $waited;
            }
            $save = $held === [] ? $save : $save->limitedTo($held);
            $without = $unasked === [] ? [] : $this->seriesOf($save, $part, array_map(strval(...), array_keys($unasked)));
            if ($without !== []) {
                $rest = array_values(array_diff($save->seriesIds, $without));
                if ($rest === []) {
                    return Result::successWithObject(new WatchRestoreReport(), 'No mark to put back.', LogLevel::Debug);
                }
                $save = $save->limitedTo($rest);
            }
            $shownSplit = $waited->getValue()->seriesIds;
            $split = array_values(array_intersect($save->seriesIds, [...$shownSplit, ...$savedSplit]));
            $report = null;
            $lines = [];
            foreach ([[array_values(array_diff($save->seriesIds, $split)), false], [$split, true]] as [$seriesIds, $byEpisode]) {
                if ($seriesIds === []) {
                    continue;
                }
                $restored = $this->restorer->restore(
                    $save->limitedTo($seriesIds),
                    $connection,
                    new WatchRestoreRequest(exact: true, movedFiles: $files, clearOnly: $part->expected(), byEpisode: $byEpisode),
                    $byEpisode ? static function (WatchRestoreLine $line) use (&$lines): void {
                        $lines[] = $line;
                    } : null,
                    $stop,
                    static fn(string $account, int $done, int $of) => $say(sprintf('Putting back the marks of %s on %s.', $account, $connection->name)),
                    $listed,
                );
                if ($restored->isFailure()) {
                    return Result::runtimeFailure(LogText::name($connection->name) . ' did not take the marks. ' . ReaderMessage::of($restored), LogLevel::Warning)->withCause($restored)->withCategory(LogCategory::forClass(self::class));
                }
                $report = $report === null ? $restored->getValue() : $report->plus($restored->getValue());
            }
            if ($shownSplit !== [] && !$told) {
                $told = true;
                $notes[] = $this->byEpisodeNote($history, $connection, $baseUrl, $accounts, $waited->getValue(), $lines);
            }

            return Result::successWithObject($report ?? new WatchRestoreReport(), 'Marks put back.', LogLevel::Debug);
        };
    }

    /**
     * The series of a save whose libraries showed them in two episode orders when it was made: a file
     * held a mark under one key in one library and under another key in another. The save holds only
     * what was watched, so this is the sign it can show, and it is the one that matters, because
     * those two marks would meet on the file. Emby names no key, so each of its items stands under its
     * own id, which tells nothing of an order. A save made before the key and the library of each mark
     * were kept, as one 0.2.0 made, tells neither. The library of each item it names is read from
     * the server where the item is still there, because an item stays in its library, and the
     * episode is told by the mark's label, the series title, the number, and the episode title the
     * library showed, because Plex gives an item the episode of its number when the library's order
     * changes, so the item may name another episode now.
     *
     * @param list<WatchAccount> $accounts
     * @return list<string>
     */
    private function savedInTwoOrders(WatchHistorySave $save, MediaServerWatchHistory $history, Connection $connection, string $baseUrl, array $accounts): array
    {
        // A series has an id of its own in each library, so the files are compared across series.
        /** @var array<string, array<string, array<string, true>>> $keys keys by file and library */
        $keys = [];
        /** @var array<string, array<string, true>> $seriesOf series by file */
        $seriesOf = [];
        /** @var array<string, array<string, array{paths: list<string>, seriesId: string, key: string}>> $unkept the marks saved without their library, by item */
        $unkept = [];
        $read = $this->store->readMarks($save, static function (SavedWatchMark $mark) use (&$keys, &$seriesOf, &$unkept): void {
            $key = $mark->stateKey !== '' ? $mark->stateKey : $mark->label;
            // A key that is the item's own id, as Emby's, is another in each library for any series.
            if ($mark->seriesId === '' || $key === '' || $key === $mark->remoteId) {
                return;
            }
            if ($mark->libraryId === '') {
                if ($mark->remoteId !== '') {
                    $unkept[$mark->remoteId][$mark->seriesId . "\0" . $key . "\0" . implode("\0", $mark->paths)] = ['paths' => $mark->paths, 'seriesId' => $mark->seriesId, 'key' => $key];
                }

                return;
            }
            foreach ($mark->paths as $path) {
                $keys[$path][$mark->libraryId][$key] = true;
                $seriesOf[$path][$mark->seriesId] = true;
            }
        })->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return [];
        }
        foreach ($this->itemsNow($history, $connection, $baseUrl, $accounts, array_map(strval(...), array_keys($unkept))) as $item) {
            if ($item->stateKey === $item->remoteId) {
                continue;
            }
            foreach ($unkept[$item->remoteId] ?? [] as $mark) {
                foreach ($mark['paths'] as $path) {
                    $keys[$path][$item->libraryId][$mark['key']] = true;
                    $seriesOf[$path][$mark['seriesId']] = true;
                }
            }
        }
        $split = [];
        foreach ($keys as $path => $libraries) {
            $sets = array_map(static function (array $held): string {
                $held = array_map(strval(...), array_keys($held));
                sort($held);

                return implode("\0", $held);
            }, $libraries);
            if (count(array_unique($sets)) > 1) {
                $split += $seriesOf[$path];
            }
        }

        return array_map(strval(...), array_keys($split));
    }

    /**
     * The items of a save made before the library of each mark was kept, as the server shows them
     * now, read in batches, for the library each is in. An item the server no longer has is left
     * out, and a read that fails leaves out the rest, so those marks go back by file as before.
     *
     * @param list<WatchAccount> $accounts
     * @param list<string> $remoteIds
     * @return list<WatchItem>
     */
    private function itemsNow(MediaServerWatchHistory $history, Connection $connection, string $baseUrl, array $accounts, array $remoteIds): array
    {
        if ($remoteIds === [] || !isset($accounts[0])) {
            return [];
        }
        $started = $this->clock->now();
        $read = $history->readItems($connection, $baseUrl, $accounts[0], $remoteIds)->log($this->resultHandler, __METHOD__);
        $this->logger->debug(sprintf(
            'Read the library of %d items of a save made before the library of each mark was kept from %s in %.1f seconds, to find the libraries that showed its series in two episode orders.',
            count($remoteIds),
            LogText::name($connection->name),
            $this->clock->now() - $started,
        ), LogCategory::forClass(self::class));

        return $read->isSuccess() ? $read->getValue() : [];
    }

    /**
     * What a put back by episode tells the person: the series, the libraries that show them in two
     * episode orders, and how many marks each library got back. A mark of a server that keeps one
     * state for an episode in every library is counted in each library that shows the episode.
     *
     * @param list<WatchAccount> $accounts
     * @param list<WatchRestoreLine> $lines
     */
    private function byEpisodeNote(MediaServerWatchHistory $history, Connection $connection, string $baseUrl, array $accounts, LibrariesInTwoOrders $split, array $lines): string
    {
        $names = [];
        $listed = isset($accounts[0]) ? $history->libraries($connection, $baseUrl, $accounts[0])->log($this->resultHandler, __METHOD__) : null;
        foreach ($listed?->isSuccess() === true ? $listed->getValue() : [] as $library) {
            $names[$library->id] = $library->name;
        }
        $name = static fn(string $id): string => $names[$id] ?? $id;
        $counts = array_fill_keys($split->libraryIds, 0);
        foreach ($lines as $line) {
            if ($line->action !== WatchRestoreAction::Change || $line->problem !== '' || $line->want === null || $line->want->isEmpty()) {
                continue;
            }
            foreach ($split->librariesShowing($line->stateKey) ?: [$line->libraryId] as $libraryId) {
                $counts[$libraryId] = ($counts[$libraryId] ?? 0) + 1;
            }
        }
        uksort($counts, static fn(string|int $a, string|int $b): int => [$counts[$b], $name((string) $a)] <=> [$counts[$a], $name((string) $b)]);
        $each = [];
        foreach ($counts as $libraryId => $count) {
            $each[] = ($count === 0 ? 'none' : CountFormatter::withNoun($count, 'mark', 'marks')) . ' in ' . $name((string) $libraryId);
        }

        return sprintf(self::BY_EPISODE, LogText::name($connection->name), ListWords::joined($split->titles), $split->orders($name), ListWords::joined($each));
    }

    /**
     * The server's accounts, once it answers. It may be restarting, and a try that ended at once
     * would use up the others in the same minute. Another server at the address is waited out the
     * same way and asked nothing, because the marks are owed to the one they were saved from.
     *
     * @param string $serverId The server the history was saved from, '' where the save names none.
     * @param callable(): bool $stop
     * @param callable(string): void $say
     * @param callable(): void $pause
     * @return Result<list<WatchAccount>>
     */
    private function awaitAccounts(MediaServerWatchHistory $history, Connection $connection, string $baseUrl, string $serverId, callable $stop, callable $say, callable $pause): Result
    {
        $began = $this->clock->now();
        while (true) {
            $id = $serverId === '' ? null : $history->serverId($connection, $baseUrl)->log($this->resultHandler, __METHOD__);
            $another = $id !== null && $id->isSuccess() && $id->getValue() !== $serverId;
            $accounts = $id !== null && ($id->isFailure() || $another) ? null : $history->accounts($connection, $baseUrl)->log($this->resultHandler, __METHOD__);
            if ($accounts !== null && $accounts->isSuccess() && $accounts->getValue()->accounts !== []) {
                return Result::successWithArray($accounts->getValue()->accounts, 'Accounts listed.', LogLevel::Debug);
            }
            $failed = $accounts ?? $id;
            if ($stop() || $this->clock->now() - $began >= SettingsRegistry::WATCH_PUT_BACK_WAIT_SECONDS) {
                $kind = !$another && $failed !== null && $failed->isFailure() ? ConnectionFailure::of($failed) : null;
                $ended = Result::runtimeFailure(
                    match (true) {
                        $another                                 => sprintf(self::ANOTHER_SERVER, LogText::name($connection->name)),
                        $failed !== null && $failed->isFailure() => $connection->name . ' could not be asked. ' . ReaderMessage::of($failed),
                        default                                  => $connection->name . ' lists no account.',
                    },
                    LogLevel::Warning,
                )->withCategory(LogCategory::forClass(self::class));

                if ($kind !== null) {
                    $ended = $ended->withFailureReason($kind);
                }

                return $ended;
            }
            $say(sprintf($another ? 'Waiting for %s to answer as the server the watch history was saved from.' : 'Waiting for %s to answer.', $connection->name));
            $pause();
        }
    }

    /**
     * The episodes of these series, each series as the first account that sees any of it. An
     * account may see some libraries alone.
     *
     * @param list<WatchAccount> $accounts
     * @param list<string> $seriesIds
     * @return Result<array<array-key, list<WatchItem>>> By series, one nobody sees left out.
     */
    private static function seen(MediaServerWatchHistory $history, Connection $connection, string $baseUrl, array $accounts, array $seriesIds): Result
    {
        $found = [];
        foreach ($seriesIds as $seriesId) {
            foreach ($accounts as $account) {
                $read = $history->readSeries($connection, $baseUrl, $account, [$seriesId]);
                if ($read->isFailure()) {
                    return $read;
                }
                if ($read->getValue() !== []) {
                    $found[$seriesId] = $read->getValue();
                    break;
                }
            }
        }

        return Result::successWithArray($found, 'Series read.', LogLevel::Debug);
    }

    /**
     * Waits before the marks are compared again, and longer for a server that waits longer before it
     * reads a folder, because Jellyfin reads the series again about its LibraryMonitorDelay after the
     * marks are written and can drop them. False when the run was stopped.
     *
     * @param callable(): bool $stop
     * @param callable(string): void $say
     * @param callable(): void $pause
     */
    private function settled(Connection $connection, callable $stop, callable $say, callable $pause): bool
    {
        $began = $this->clock->now();
        $settle = $this->folderReadWait->after($connection->id, SettingsRegistry::WATCH_PUT_BACK_SETTLE_SECONDS);
        while ($this->clock->now() - $began < $settle) {
            if ($stop()) {
                return false;
            }
            $say(sprintf('Waiting for %s to read the series to its end.', $connection->name));
            $pause();
        }

        return !$stop();
    }

    /**
     * Waits until the server lists each file where it is now, no library of it lists a file under a
     * name the file left, and several answers in a row are alike. A library that still lists an old
     * name has not read the rename yet, as when its library scan waits behind a long scan of its other
     * series, and until it has, nothing tells whether it shows the series in another episode order
     * than a library that has. A server that goes by an NFO file with the old number may show two
     * files as one episode and list one of them, so after a while it is enough that it lists some of
     * the files. A server that shows none of the changes, or still lists an old name, is sent one
     * more library scan, since a run that was stopped asked for nothing.
     *
     * Two libraries that hold the same files may show a file as two episodes, and a server keeps
     * marks by the episode, so a file one library shows as the episode another file is in the other
     * library would take the marks of both if they went by file. Plex shows a series that way after
     * its order changed in one library, and for good where two libraries number it in two episode
     * orders. The server is sent one library scan of the series at the first such answer, whatever
     * the connection's Scan Requests choice says, as the run's own was. The libraries that still
     * disagree once the answers after that scan hold still are handed back, so their series are put
     * back by episode rather than waited for, because no library scan changes an episode order.
     *
     * A server that lists every file where it is now and still lists one at the folder its title left
     * whole is sent one library scan of that old folder, under the conditions of
     * {@see MediaServerNotifier::dropLeftFolder()}, so it drops the old path.
     *
     * A title whose files the server does not list, and whose folder it is not asked to scan, as where
     * the connection's Scan Requests choice is Off, is not waited for. It is named to the caller, and
     * the wait goes on for the other titles of the save alone. The answer tells so at the same moment
     * the server is asked once more, so a server that reads the disk on its own in the meantime is put
     * back as any other, and a save that waited for such a server before is told so at the first look.
     *
     * A series folder renamed whole is a new series item with new episode items on Jellyfin and Emby,
     * so while files are missing the series the server holds at the title folders are read with the
     * saved ones, and the restore reads them too.
     *
     * @param list<WatchAccount> $accounts
     * @param list<string> $seriesIds The series of the save, and those found at the title folders.
     * @param list<string> $titlePaths
     * @param float $since When the first of these waits began, which a file that stays missing is counted from.
     * @param callable(): bool $stop
     * @param callable(string): void $say
     * @param callable(): void $pause
     * @param bool $scanned Whether the library scan of disagreeing libraries was sent, by this wait or an earlier one of the step.
     * @param array<string, LibraryScanAnswer> $unasked The titles that are not waited for, with why.
     * @return Result<LibrariesInTwoOrders>
     */
    private function awaitFiles(MediaServerWatchHistory $history, Connection $connection, string $baseUrl, array $accounts, array &$seriesIds, WatchPutBackPart $part, array $titlePaths, bool $parked, float $since, callable $stop, callable $say, callable $pause, bool &$scanned, array &$unasked): Result
    {
        $began = $this->clock->now();
        $expected = $part->expected();
        $alike = 0;
        $before = '';
        $asked = false;
        $kept = [];
        $dropped = [];
        // A server that waits longer before it reads a folder is asked again only after that wait,
        // because Emby starts its wait over on each request.
        $askAfter = $parked ? 0 : $this->folderReadWait->after($connection->id, SettingsRegistry::WATCH_PUT_BACK_ASK_AFTER_SECONDS);
        $mapper = (new PathMapper($connection->pathMappings))->withRefusalLog($this->resultHandler, __METHOD__);
        while (true) {
            if ($stop()) {
                return Result::runtimeFailure('The run was stopped before ' . LogText::name($connection->name) . ' listed the files.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            $read = self::seen($history, $connection, $baseUrl, $accounts, $seriesIds)->log($this->resultHandler, __METHOD__);
            $bySeries = $read->isSuccess() ? $read->getValue() : [];
            $items = array_merge(...array_values($bySeries));
            $listed = self::paths($items, $mapper);
            $awaited = static fn(string $path): bool => $unasked === [] || self::titleOf($path, array_map(strval(...), array_keys($unasked))) === null;
            $missing = array_filter(array_diff($expected, $listed), $awaited);
            // A save of every series has none to add to.
            $moved = $missing === [] || $seriesIds === [] ? [] : array_values(array_diff($this->seriesAtTitles($history, $connection, $baseUrl, $accounts, $titlePaths, $mapper), $seriesIds));
            if ($moved !== []) {
                $seriesIds = [...$seriesIds, ...$moved];
                continue;
            }
            $old = array_filter(array_intersect($part->left(), $listed), static fn(string $path): bool => $awaited($part->now($path)));
            $stale = $old !== [];
            // A title whose files are all listed where they are now, at two looks in a row, and still at
            // the folder it left whole: Plex keeps the old path of a video that has an identical copy.
            $keptBefore = $kept;
            $kept = $missing === [] ? self::leftFolders($old, $part, $titlePaths) : [];
            foreach (array_diff_key(array_intersect_key($kept, $keptBefore), $dropped) as $from => $to) {
                $dropped[$from] = true;
                $this->notifier->dropLeftFolder($connection->id, $from, $to);
            }
            $split = LibrariesInTwoOrders::of($bySeries, $mapper);
            $elapsed = $this->clock->now() - $began;
            $enough = !$stale && ($missing === [] || ($this->clock->now() - $since >= SettingsRegistry::WATCH_PUT_BACK_PARTIAL_SECONDS && array_intersect($expected, $listed) !== []));
            $now = self::shape($items);
            $alike = $read->isSuccess() && $enough && $now === $before ? $alike + 1 : 0;
            $before = $now;
            if ($alike >= SettingsRegistry::WATCH_PUT_BACK_ALIKE_ANSWERS && ($split->seriesIds === [] || $scanned)) {
                return Result::successWithObject($split, 'The server lists the files.', LogLevel::Debug);
            }
            if ($elapsed >= SettingsRegistry::WATCH_PUT_BACK_WAIT_SECONDS) {
                return Result::runtimeFailure(sprintf('%s did not list the files in time.', LogText::name($connection->name)), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }
            if (!$scanned && $split->seriesIds !== []) {
                $scanned = true;
                $alike = 0;
                // Each line is written only when the request went out, because the connection's
                // Scan Requests choice or the library folder guard can leave the library scan out.
                if ($this->notifier->rescanTitlesFor($connection->id, $titlePaths) !== []) {
                    $this->logger->info('Asking ' . LogText::name($connection->name) . ' for a library scan of the series in each library, because it shows some of their files as other episodes in one library than in another.', LogCategory::forClass(self::class));
                }
            }
            if (!$asked && ($missing !== [] || $stale) && $elapsed >= $askAfter) {
                $asked = true;
                $behind = self::titlesOf([...$missing, ...array_map($part->now(...), $old)], $titlePaths);
                $answers = $this->notifier->askToScanTitles($connection->id, $behind === [] ? $titlePaths : $behind);
                if (in_array(LibraryScanAnswer::Sent, $answers, true)) {
                    $this->logger->info('Asking ' . LogText::name($connection->name) . ' for a library scan of the renamed series again.', LogCategory::forClass(self::class));
                }
                $left = $behind === [] ? [] : array_filter($answers, static fn(LibraryScanAnswer $answer): bool => !$answer->isAwaited());
                if ($left !== []) {
                    $unasked += $left;
                    if (array_filter($expected, static fn(string $path): bool => self::titleOf($path, array_map(strval(...), array_keys($unasked))) === null) === []) {
                        return Result::runtimeFailure(implode(' ', self::notAsked($connection, $unasked)), LogLevel::Info)->withFailureReason(array_values($unasked)[0])->withCategory(LogCategory::forClass(self::class));
                    }
                    $alike = 0;
                    continue;
                }
            }
            $say(sprintf('Waiting for %s to list the files.', $connection->name));
            $pause();
        }
    }

    /**
     * The title folder a file lies in, the deepest one where one title's folder lies in another's, or
     * null when it lies in none of them.
     *
     * @param list<string> $titlePaths
     */
    private static function titleOf(string $path, array $titlePaths): ?string
    {
        $found = null;
        foreach ($titlePaths as $titlePath) {
            if (str_starts_with($path, rtrim($titlePath, '/') . '/') && strlen($titlePath) > strlen($found ?? '')) {
                $found = $titlePath;
            }
        }

        return $found;
    }

    /**
     * The folders that titles left whole and the server still lists a file at, each with the folder the
     * title is in now. A file that took another name in its folder is no such sign.
     *
     * @param array<array-key, string> $old the paths the files left, which the server still lists
     * @param list<string> $titlePaths
     * @return array<string, string> the folder now, by the folder left
     */
    private static function leftFolders(array $old, WatchPutBackPart $part, array $titlePaths): array
    {
        $left = [];
        foreach ($old as $path) {
            $now = $part->now($path);
            $title = self::titleOf($now, $titlePaths);
            $inside = $title === null ? '' : substr($now, strlen(rtrim($title, '/')));
            if ($title !== null && str_ends_with($path, $inside) && substr($path, 0, -strlen($inside)) !== rtrim($title, '/')) {
                $left[substr($path, 0, -strlen($inside))] = $title;
            }
        }

        return $left;
    }

    /**
     * The title folders these files lie in.
     *
     * @param list<string> $paths
     * @param list<string> $titlePaths
     * @return list<string>
     */
    private static function titlesOf(array $paths, array $titlePaths): array
    {
        $titles = [];
        foreach ($paths as $path) {
            $title = self::titleOf($path, $titlePaths);
            if ($title !== null) {
                $titles[$title] = true;
            }
        }

        return array_map(strval(...), array_keys($titles));
    }

    /**
     * The series of a save that hold a mark of a file that now lies in one of these title folders, by
     * the server's id.
     *
     * @param list<string> $titlePaths
     * @return list<string>
     */
    private function seriesOf(WatchHistorySave $save, WatchPutBackPart $part, array $titlePaths): array
    {
        $series = [];
        $this->store->readMarks($save, static function (SavedWatchMark $mark) use (&$series, $part, $titlePaths): void {
            if ($mark->seriesId !== '' && array_any($mark->paths, static fn(string $path): bool => self::titleOf($part->now($path), $titlePaths) !== null)) {
                $series[$mark->seriesId] = true;
            }
        })->log($this->resultHandler, __METHOD__);

        return array_map(strval(...), array_keys($series));
    }

    /**
     * What the person reads of titles whose files the server does not list and is not asked to read,
     * one sentence for each reason.
     *
     * @param array<string, LibraryScanAnswer> $unasked by title folder
     * @return list<string>
     */
    private static function notAsked(Connection $connection, array $unasked): array
    {
        $names = [];
        foreach ($unasked as $titlePath => $answer) {
            $names[$answer->reason()][] = LogText::name(basename($titlePath));
        }
        $sentences = [];
        foreach ($names as $reason => $titles) {
            $sentences[] = sprintf(self::NOT_ASKED, LogText::name($connection->name), count($titles) > ListWords::LISTED ? ListWords::firstAndMore($titles) : ListWords::joined($titles), $reason);
        }

        return $sentences;
    }

    /**
     * Whether a server that a ledger waits for now lists every file where it is and, in no library, under
     * a name it left, so a task can put its marks back. It makes one look and changes nothing. A server that is away, paused, or held
     * unavailable is looked at another time, and one whose connection or save is gone has nothing left
     * to wait for, so the task says so.
     */
    public function listsWhatItWaitedFor(WatchPutBackContents $contents): bool
    {
        foreach ($contents->parts as $part) {
            if (!$part->owes()) {
                continue;
            }
            $connection = $this->servers->find($part->connectionKey);
            $history = $connection === null ? null : $this->histories->forType($connection->type);
            $save = $this->store->find($part->save);
            if ($connection === null || $history === null || $save === null || !$connection->allows(ConnectionChange::WatchHistory)) {
                return true;
            }
            if (!$connection->isUsable() || $this->pause->reasonForKey($connection->id, $connection->name) !== '' || $this->reach->heldUnavailable($connection, $this->reach->notRead())) {
                continue;
            }
            $baseUrl = $this->connections->buildConnectionBaseUrl($connection);
            $accounts = $history->accounts($connection, $baseUrl);
            if ($accounts->isFailure() || $accounts->getValue()->accounts === []) {
                continue;
            }
            $mapper = (new PathMapper($connection->pathMappings))->withRefusalLog($this->resultHandler, __METHOD__);
            $seriesIds = array_values(array_unique([
                ...array_diff($save->seriesIds, $part->without),
                ...$this->seriesAtTitles($history, $connection, $baseUrl, $accounts->getValue()->accounts, $contents->titlePaths, $mapper),
            ]));
            $seen = self::seen($history, $connection, $baseUrl, $accounts->getValue()->accounts, $seriesIds);
            $listed = $seen->isSuccess() ? self::paths(array_merge(...array_values($seen->getValue())), $mapper) : [];
            if ($seen->isSuccess() && array_diff($part->expected(), $listed) === [] && array_intersect($part->left(), $listed) === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The server's ids of the series at the title folders, as the first account sees them, because
     * an id names the same series for every account of Jellyfin and Emby. None where it cannot tell.
     *
     * @param list<WatchAccount> $accounts
     * @param list<string> $titlePaths
     * @return list<string>
     */
    private function seriesAtTitles(MediaServerWatchHistory $history, Connection $connection, string $baseUrl, array $accounts, array $titlePaths, PathMapper $mapper): array
    {
        if ($accounts === [] || $titlePaths === []) {
            return [];
        }
        $folders = array_values(array_unique(array_merge(...array_map($mapper->toRemoteCandidates(...), $titlePaths))));
        $found = $history->seriesAt($connection, $baseUrl, $accounts[0], $folders)->log($this->resultHandler, __METHOD__);

        return $found->isSuccess() ? $found->getValue() : [];
    }

    /**
     * Whether the server has a series for any account.
     *
     * @param list<WatchAccount> $accounts
     * @return Result<bool>
     */
    private static function held(MediaServerWatchHistory $history, Connection $connection, string $baseUrl, array $accounts, string $seriesId): Result
    {
        foreach ($accounts as $account) {
            $holds = $history->holdsSeries($connection, $baseUrl, $account, $seriesId);
            if ($holds->isFailure() || $holds->getValue()) {
                return $holds;
            }
        }

        return Result::successWithBool(false, '', LogLevel::Debug);
    }

    /**
     * The files the server lists of these series, as this app spells them. A series it holds and
     * lists no file of is a failure, because what is watched of it cannot be saved. One it does not
     * hold, as when its library was taken away since the last sync, has nothing to save.
     *
     * @param array<array-key, string> $series The series' names by the server's id.
     * @return Result<list<string>>
     */
    private function shown(Connection $connection, array $series, ?RunWatchAccounts $listed): Result
    {
        $history = $this->histories->forType($connection->type);
        $baseUrl = $this->connections->buildConnectionBaseUrl($connection);
        if ($history === null) {
            return Result::invalidArgumentFailure(LogText::name($connection->name) . ' cannot be asked for watch history.')->withCategory(LogCategory::forClass(self::class));
        }
        $accounts = ($listed ?? new RunWatchAccounts())->of($history, $connection, $baseUrl);
        if ($accounts->isFailure()) {
            return $accounts;
        }
        $seen = self::seen($history, $connection, $baseUrl, $accounts->getValue()->accounts, array_map(strval(...), array_keys($series)));
        if ($seen->isFailure()) {
            return $seen;
        }
        $shown = [];
        $mapper = (new PathMapper($connection->pathMappings))->withRefusalLog($this->resultHandler, __METHOD__);
        foreach ($series as $id => $name) {
            $paths = self::paths($seen->getValue()[$id] ?? [], $mapper);
            if ($paths === []) {
                $held = self::held($history, $connection, $baseUrl, $accounts->getValue()->accounts, (string) $id);
                if ($held->isFailure()) {
                    return $held;
                }
                if (!$held->getValue()) {
                    continue;
                }

                return Result::runtimeFailure(sprintf('It shows no episode of %s yet.', LogText::name($name)), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            $shown = [...$shown, ...$paths];
        }

        return Result::successWithArray($shown, 'Files listed.', LogLevel::Debug);
    }

    /**
     * @param list<WatchItem> $items
     * @return list<string>
     */
    private static function paths(array $items, PathMapper $mapper): array
    {
        $paths = [];
        foreach ($items as $item) {
            $paths += array_fill_keys(WatchFileParts::localPaths($item, $mapper), true);
        }

        return array_map(strval(...), array_keys($paths));
    }

    /**
     * What a server's answer says of the episodes, without what was watched of them.
     *
     * @param list<WatchItem> $items
     */
    private static function shape(array $items): string
    {
        $lines = array_map(static fn(WatchItem $item): string => implode("\t", [$item->remoteId, $item->stateKey, (string) $item->season, (string) $item->episode, $item->name, ...$item->paths]), $items);
        sort($lines);

        return hash('sha256', implode("\n", $lines));
    }

    /**
     * @param list<WatchPutBackLedger> $earlier
     * @return Result<never>
     */
    private function abandoned(WatchPutBackLedger $ledger, array $earlier, string $message): Result
    {
        $ledger->finish();
        foreach ($earlier as $kept) {
            $kept->release();
        }

        return Result::dependencyFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }
}
