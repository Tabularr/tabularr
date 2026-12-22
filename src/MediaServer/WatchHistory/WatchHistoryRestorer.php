<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/**
 * Puts a saved watch history back, account by account.
 *
 * A mark goes to the episode the episode map says the file held, else to the same file wherever it
 * is now, else to what stands at its path. One that could reach another episode is left out. A
 * restore after a rename knows where each file went, and puts every mark back on its own file, but
 * where two libraries show the series in two episode orders, each mark goes to its own episode in
 * every library that shows it. An item is written only where its state differs, once per state the
 * server keeps, and read again after. A server can answer a read that follows a write at once with
 * the state before it, and take the write seconds later, so the items that differ are read again once
 * the run wrote every account, at waits that grow, see {@see readAgain()}, before the report says that
 * the server did not keep them.
 */
final class WatchHistoryRestorer
{
    /** What tells an item's id from a path, which never begins with it. */
    private const string ITEM = "\0";

    /** How long one pause of {@see readAgain()} lasts before it asks whether the run was canceled. */
    private const int PAUSE_MILLISECONDS = 200;

    private const string GONE = 'The file is not on the server.';
    private const string ANOTHER = 'The file holds another episode now.';
    private const string SPLIT = 'The server splits the file into other episodes now.';
    private const string NOT_TAKEN = 'The server did not keep it.';
    private const string NOT_SHOWN = 'No library shows its episode now.';
    private const string REPLACED = 'The server shows another episode in its place now, so its episode could not be found.';
    private const string NOT_NOTED = 'The data folder took no note of the write, so it was not made.';
    private const string ANOTHER_PERSON = 'The connection signs in as another person than when this history was saved.';

    /**
     * Why an account takes none of a save's marks when nobody could be asked who it was as the save
     * was made: the marks name nobody, so they could be any person's.
     */
    private const string SAVED_UNCHECKED = 'When this history was saved, Tabularr could not check which person this account signs in as, so its saved marks may be another person\'s, and none of them are put on the account that signs in now. To restore this account, choose a save made at another time, when the check worked.';

    /** Why a restore of chosen titles is refused where the library database is not the save's. */
    public const string OTHER_DATABASE = 'Tabularr\'s library database is not the one this watch history was saved from, as after a restore of an older backup or with a new database, so the titles in the save cannot be chosen. A restore of every title still works, and it finds each file by its path and the episode it holds.';

    /** @var \Closure(int): void sleeps for the given number of microseconds */
    private readonly \Closure $sleep;

    /** @param (callable(int): void)|null $sleep Sleeps for the given number of microseconds. */
    public function __construct(
        private readonly MediaServerWatchHistories $histories,
        private readonly ConnectionRegistry $connections,
        private readonly WatchFileRepository $files,
        private readonly WatchHistoryStore $store,
        private readonly WatchDatabaseIdentityRepository $databases,
        private readonly WatchRestoreRunFactory $runs,
        private readonly ResultHandler $resultHandler,
        ?callable $sleep = null,
    ) {
        $this->sleep = $sleep === null ? static function (int $microseconds): void {
            usleep($microseconds);
        } : \Closure::fromCallable($sleep);
    }

    /**
     * @param null|callable(WatchRestoreLine): void $each Called with every mark that is not already so.
     * @param null|callable(): bool $stop Whether the run was canceled, asked between batches.
     * @param null|callable(string, int, int): void $progress Called with the account and how many of its marks are done, of how many,
     *        before each batch of its marks and after it, so a run that went through every mark says so.
     * @param RunWatchAccounts|null $listed The accounts as the run listed them. An account whose marks fail is looked for in a new listing,
     *        so one that left the server during the run is told as gone.
     * @param null|callable(int, int): void $waiting Called while the restore waits for the marks it wrote to hold, with how many marks
     *        it has written and how many of them it has not seen on the server yet, and once more when the wait ends, so a run
     *        stopped meanwhile can say both.
     * @return Result<WatchRestoreReport>
     */
    public function restore(WatchHistorySave $save, Connection $connection, WatchRestoreRequest $request, ?callable $each = null, ?callable $stop = null, ?callable $progress = null, ?RunWatchAccounts $listed = null, ?callable $waiting = null): Result
    {
        $history = $this->histories->forType($connection->type);
        $baseUrl = $this->connections->buildConnectionBaseUrl($connection);
        if ($history === null || $connection->type !== $save->service || $baseUrl === '' || !$connection->hasUsableApiKey()) {
            return Result::invalidArgumentFailure(LogText::name($connection->name) . ' cannot take this watch history.')->withCategory(LogCategory::forClass(self::class));
        }
        $listed ??= new RunWatchAccounts();
        $accounts = $listed->of($history, $connection, $baseUrl)->log($this->resultHandler, __METHOD__);
        if ($accounts->isFailure()) {
            return $accounts;
        }
        $serverTime = $history->serverTime($connection, $baseUrl)->log($this->resultHandler, __METHOD__);
        if ($serverTime->isFailure()) {
            return $serverTime;
        }
        $serverId = $history->serverId($connection, $baseUrl)->log($this->resultHandler, __METHOD__);
        if ($serverId->isFailure()) {
            return $serverId;
        }
        if ($request->exact && ($save->serverId === '' || $serverId->getValue() !== $save->serverId)) {
            return Result::invalidArgumentFailure(LogText::name($connection->name) . ' is another server than the one this history was saved from, so nothing on it can be cleared. A restore that only adds still works.')->withCategory(LogCategory::forClass(self::class));
        }
        $sameDatabase = $this->databases->holds($save->database)->log($this->resultHandler, __METHOD__);
        if ($sameDatabase->isFailure()) {
            return $sameDatabase;
        }
        if (!$sameDatabase->getValue() && $request->titleIds !== []) {
            return Result::invalidArgumentFailure(self::OTHER_DATABASE)->withCategory(LogCategory::forClass(self::class));
        }
        $written = $this->store->writeLog($connection->id, $serverId->getValue())->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return $written;
        }

        $report = new WatchRestoreReport();
        $run = $this->runs->create($history, $connection, $baseUrl, $save, $request, $report, $written->getValue(), $serverTime->getValue(), $sameDatabase->getValue(), $each);
        $turns = $this->turns($save, $request, $accounts->getValue());
        $ahead = 0;
        $late = [];
        foreach ($save->accounts as $id => $held) {
            $id = (string) $id;
            if ($request->accountIds !== [] && !in_array($id, $request->accountIds, true)) {
                continue;
            }
            $account = $accounts->getValue()->find($id);
            if ($account === null) {
                $report->addUnread($this->whyUnread($id, $held['name'], $accounts->getValue()));
                continue;
            }
            // The report, the progress, and the lines name each account as its row in the save does,
            // which a person recognizes, though the server may call it otherwise by now.
            $name = $held['name'] !== '' ? $held['name'] : $account->name;
            if ($held['unchecked']) {
                $report->addUnread(new UnreadWatchAccount($name, self::SAVED_UNCHECKED, $id, true));
                continue;
            }
            if (!$account->isPerson($held['person'])) {
                $report->addUnread(new UnreadWatchAccount($name, $account->unchecked !== '' ? $account->unchecked : self::ANOTHER_PERSON, $id, true));
                continue;
            }
            $marks = $this->marks($save, $id, $request)->log($this->resultHandler, __METHOD__);
            if ($marks->isFailure()) {
                return $marks;
            }
            $account = $account->named($name);
            // The series of the next accounts are read together, a few accounts at a time, as the save reads them.
            if ($ahead < count($turns) && $turns[$ahead]->id === $account->id) {
                $run->readAhead(array_slice($turns, $ahead, WatchHistorySaver::ACCOUNTS_PER_READ), self::seriesRead($run));
                $ahead += WatchHistorySaver::ACCOUNTS_PER_READ;
            }
            $report->begin($account->id, $account->name);
            $differing = [];
            $done = $this->putBack($run, $account, $marks->getValue()['asked'], $marks->getValue()['others'], $stop, $progress, $differing)->log($this->resultHandler, __METHOD__);
            if ($differing !== []) {
                $late[] = [$account, $differing];
            }
            if ($done->isFailure()) {
                // The run's list may be older than the failure, so an account that left the server since is told as gone.
                $now = $listed->again($history, $connection, $baseUrl)->log($this->resultHandler, __METHOD__);
                $report->addUnread($now->isSuccess() && $now->getValue()->find($id) === null
                    ? $this->whyUnread($id, $name, $now->getValue())
                    : new UnreadWatchAccount($name, ReaderMessage::of($done), $account->id, true));
            }
            if ($stop !== null && $stop()) {
                break;
            }
        }
        $this->readAgain($run, $late, $stop, $listed, $waiting);

        return Result::successWithObject($report);
    }

    /**
     * The accounts whose marks the restore puts back, in the order of the save, without any it
     * leaves out.
     *
     * @return list<WatchAccount>
     */
    private function turns(WatchHistorySave $save, WatchRestoreRequest $request, WatchAccounts $accounts): array
    {
        $turns = [];
        foreach ($save->accounts as $id => $held) {
            $account = $accounts->find((string) $id);
            if ($account !== null && ($request->accountIds === [] || in_array((string) $id, $request->accountIds, true)) && !$held['unchecked'] && $account->isPerson($held['person'])) {
                $turns[] = $account;
            }
        }

        return $turns;
    }

    /**
     * The series a restore reads of each account: those of the save where marks follow their files,
     * those asked for, or those an exact restore of a save of titles clears in. None where it reads
     * only the items of the marks.
     *
     * @return list<string>
     */
    private static function seriesRead(WatchRestoreRun $run): array
    {
        return match (true) {
            $run->request->movedFiles !== null || $run->request->byEpisode => $run->save->seriesIds,
            $run->request->seriesIds !== []    => $run->request->seriesIds,
            $run->request->exact && $run->save->isOfTitles() => $run->save->seriesIds,
            default                            => [],
        };
    }

    /**
     * One account's marks of the save, those played longest ago first, with those of titles the run
     * was not asked for apart. A server dates each write as today's, so the ones played last are
     * written last and stay on top of what it lists by date.
     *
     * @return Result<array{asked: list<SavedWatchMark>, others: list<SavedWatchMark>}>
     */
    private function marks(WatchHistorySave $save, string $accountId, WatchRestoreRequest $request): Result
    {
        $marks = [];
        $others = [];
        $read = $this->store->readMarks($save, static function (SavedWatchMark $mark) use (&$marks, &$others, $accountId, $request, $save): void {
            $left = $mark->seriesId !== '' && $save->isOfTitles() && !in_array($mark->seriesId, $save->seriesIds, true);
            if ($mark->accountId !== $accountId || $left) {
                return;
            }
            if ($request->titleIds === [] || in_array($mark->titleId, $request->titleIds, true)) {
                $marks[] = $mark;
            } else {
                $others[] = $mark;
            }
        });
        if ($read->isFailure()) {
            return $read;
        }
        usort($marks, static fn(SavedWatchMark $a, SavedWatchMark $b): int => ($a->state->lastPlayedAt ?? 0) <=> ($b->state->lastPlayedAt ?? 0));

        return Result::successWithArray(['asked' => $marks, 'others' => $others]);
    }

    private function whyUnread(string $id, string $name, WatchAccounts $accounts): UnreadWatchAccount
    {
        // A list of accounts that was not read to its end is no list this one is missing from.
        $known = array_find($accounts->unread, static fn(UnreadWatchAccount $account): bool => $account->name === $name)
            ?? array_find($accounts->unread, static fn(UnreadWatchAccount $account): bool => $account->everyone);

        return new UnreadWatchAccount($name, $known !== null ? $known->reason : WatchHistorySaver::GONE, $id, true);
    }

    /**
     * Writes an account's marks, and clears what an exact restore clears. Two marks that meet on one
     * item are both put back, so neither takes the other's away.
     *
     * @param list<SavedWatchMark> $marks
     * @param list<SavedWatchMark> $others the account's marks the run was not asked for
     * @param null|callable(): bool $stop
     * @param null|callable(string, int, int): void $progress
     * @param array<array-key, array{WatchState, WatchItem, WatchRestoreDecision}> $differing see {@see write()}
     * @return Result<null>
     */
    private function putBack(WatchRestoreRun $run, WatchAccount $account, array $marks, array $others, ?callable $stop, ?callable $progress, array &$differing): Result
    {
        $handled = [];
        $keep = self::kept($others, $run->request);
        $scope = $this->scope($run, $account);
        if ($scope->isFailure()) {
            return $scope;
        }
        $marks = $this->ofSeries($run, $account, $marks);
        if ($marks->isFailure()) {
            return $marks;
        }
        $marks = $marks->getValue();
        foreach (array_chunk($marks, SettingsRegistry::WATCH_HISTORY_RESTORE_BATCH_SIZE) as $batch => $chunk) {
            if ($progress !== null) {
                $progress($account->name, $batch * SettingsRegistry::WATCH_HISTORY_RESTORE_BATCH_SIZE, count($marks));
            }
            if ($stop !== null && $stop()) {
                return Result::success();
            }
            $found = $this->find($run, $account, $chunk);
            if ($found->isFailure()) {
                return $found;
            }
            $pairs = [];
            foreach ($found->getValue() as [$mark, $item, $problem]) {
                if ($item === null) {
                    $keep += self::kept([$mark], $run->request);
                    $run->line(new WatchRestoreLine($account->id, $account->name, $mark->label, $mark->state, null, null, $problem));
                    continue;
                }
                $before = $handled[$item->stateKey] ?? $handled[self::ITEM . $item->remoteId] ?? null;
                $state = $before === null ? $mark->state : $before->with($mark->state);
                if ($before !== null && WatchRestoreDecision::same($before, $state)) {
                    continue;
                }
                $handled[$item->stateKey] = $state;
                $handled[self::ITEM . $item->remoteId] = $state;
                $pairs[$item->stateKey] = [$state, $item];
            }
            $this->write($run, $account, array_values($pairs), $scope->getValue(), $differing);
            if ($progress !== null) {
                $progress($account->name, min(($batch + 1) * SettingsRegistry::WATCH_HISTORY_RESTORE_BATCH_SIZE, count($marks)), count($marks));
            }
        }

        return $run->request->exact ? $this->clear($run, $account, $handled, $keep, $scope->getValue(), $stop, $differing) : Result::success();
    }

    /**
     * The marks saved from the series asked for, every mark when none is. A server keeps an item's
     * id when its order changes, so the items it holds now name the marks.
     *
     * @param list<SavedWatchMark> $marks
     * @return Result<list<SavedWatchMark>>
     */
    private function ofSeries(WatchRestoreRun $run, WatchAccount $account, array $marks): Result
    {
        if ($run->request->seriesIds === []) {
            return Result::successWithArray($marks);
        }
        $read = $run->series($account, $run->request->seriesIds);
        if ($read->isFailure()) {
            return $read;
        }
        $held = array_fill_keys(array_map(static fn(WatchItem $item): string => $item->remoteId, $read->getValue()), true);

        return Result::successWithArray(array_values(array_filter($marks, static fn(SavedWatchMark $mark): bool => isset($held[$mark->remoteId]))));
    }

    /**
     * The account's libraries now that the save read in full, and whether it has others too. The
     * second tells whether a state may be shared with a library the save does not cover.
     *
     * @return Result<array{covered: list<WatchLibrary>, others: bool}>
     */
    private function scope(WatchRestoreRun $run, WatchAccount $account): Result
    {
        if (!$run->request->exact) {
            return Result::successWithArray(['covered' => [], 'others' => true]);
        }
        $libraries = $run->history->libraries($run->connection, $run->baseUrl, $account);
        if ($libraries->isFailure()) {
            return $libraries;
        }
        $saved = $run->save->accounts[$account->id]['libraries'] ?? [];
        $covered = array_values(array_filter($libraries->getValue(), static fn(WatchLibrary $library): bool => in_array($library->id, $saved, true)));

        return Result::successWithArray(['covered' => $covered, 'others' => count($covered) < count($libraries->getValue())]);
    }

    /**
     * Clears what the account holds now and the save does not, in the libraries the save read in
     * full. A file or an item a mark of the save could not be placed on is left alone, because its
     * mark may be the one that stands on another item. So is an item with no file, which no save holds.
     *
     * @param array<array-key, WatchState> $handled by state, and by item, because Jellyfin names one state by another key from one read to the next
     * @param array<string, true> $keep by path, and by item as {@see kept()} spells it
     * @param array{covered: list<WatchLibrary>, others: bool} $scope
     * @param null|callable(): bool $stop
     * @param array<array-key, array{WatchState, WatchItem, WatchRestoreDecision}> $differing see {@see write()}
     * @return Result<null>
     */
    private function clear(WatchRestoreRun $run, WatchAccount $account, array $handled, array $keep, array $scope, ?callable $stop, array &$differing): Result
    {
        $items = [];
        if ($run->save->isOfTitles()) {
            $seriesIds = $run->request->seriesIds === [] ? $run->save->seriesIds : array_values(array_intersect($run->save->seriesIds, $run->request->seriesIds));
            // The read the account's turn began with: an item this turn did not write holds what it held then.
            $read = $run->series($account, $seriesIds);
            if ($read->isFailure()) {
                return $read;
            }
            $items = $read->getValue();
        }
        foreach ($run->save->isOfTitles() ? [] : $scope['covered'] as $library) {
            $read = $run->history->readMarked($run->connection, $run->baseUrl, $account, $library, static function (WatchItem $item) use (&$items): void {
                $items[] = $item;
            });
            if ($read->isFailure()) {
                return $read;
            }
        }
        $chosen = $this->ofTitles($run, $items);
        if ($chosen->isFailure()) {
            return $chosen;
        }

        $pairs = [];
        $only = $run->request->clearOnly === null ? null : array_fill_keys($run->request->clearOnly, true);
        foreach ($chosen->getValue() as $item) {
            $paths = WatchFileParts::localPaths($item, $run->mapper);
            $unplaced = isset($keep[self::ITEM . $item->remoteId])
                || array_any($paths, static fn(string $path): bool => isset($keep[$path]))
                || ($only !== null && !array_any($paths, static fn(string $path): bool => isset($only[$path])));
            if (!isset($handled[$item->stateKey]) && !isset($handled[self::ITEM . $item->remoteId]) && !$item->state->isEmpty() && $item->paths !== [] && !$unplaced) {
                $handled[$item->stateKey] = new WatchState();
                $pairs[] = [new WatchState(), $item];
            }
        }
        foreach (array_chunk($pairs, SettingsRegistry::WATCH_HISTORY_RESTORE_BATCH_SIZE) as $chunk) {
            if ($stop !== null && $stop()) {
                break;
            }
            $this->write($run, $account, $chunk, $scope, $differing);
        }

        return Result::success();
    }

    /**
     * The files and items of marks that were not put anywhere, so nothing on them is cleared.
     *
     * @param list<SavedWatchMark> $marks
     * @return array<string, true>
     */
    private static function kept(array $marks, WatchRestoreRequest $request): array
    {
        $keep = [];
        foreach ($marks as $mark) {
            $keep[self::ITEM . $mark->remoteId] = true;
            foreach ($mark->paths as $path) {
                $keep[$request->movedFiles[$path] ?? $path] = true;
            }
        }

        return $keep;
    }

    /**
     * The items whose files are of the titles asked for, every item when none is.
     *
     * @param list<WatchItem> $items
     * @return Result<list<WatchItem>>
     */
    private function ofTitles(WatchRestoreRun $run, array $items): Result
    {
        if ($run->request->titleIds === []) {
            return Result::successWithArray($items);
        }
        $files = $this->files->ofTitles($run->request->titleIds);
        if ($files->isFailure()) {
            return $files;
        }

        return Result::successWithArray(array_values(array_filter(
            $items,
            static fn(WatchItem $item): bool => array_any(WatchFileParts::localPaths($item, $run->mapper), static fn(string $path): bool => isset($files->getValue()[$path])),
        )));
    }

    /**
     * The item each mark goes to, or why there is none.
     *
     * @param list<SavedWatchMark> $marks
     * @return Result<list<array{SavedWatchMark, WatchItem|null, string}>>
     */
    private function find(WatchRestoreRun $run, WatchAccount $account, array $marks): Result
    {
        if ($run->request->byEpisode) {
            return $this->findByEpisode($run, $account, $marks);
        }
        if ($run->request->movedFiles !== null) {
            return $this->findByFile($run, $account, $marks, $run->request->movedFiles);
        }
        if (!$run->sameDatabase) {
            $unnumbered = $this->unnumbered($marks);
            if ($unnumbered->isFailure()) {
                return $unnumbered;
            }
            $marks = $unnumbered->getValue();
        }
        $ofTitles = $this->files->ofTitles(array_values(array_unique(array_filter(array_map(static fn(SavedWatchMark $mark): int => $mark->titleId, $marks)))));
        if ($ofTitles->isFailure()) {
            return $ofTitles;
        }
        $paths = array_merge(...array_map(static fn(SavedWatchMark $mark): array => $mark->paths, $marks));
        $atPaths = $this->files->atPaths(array_values(array_diff(array_unique($paths), array_keys($ofTitles->getValue()))));
        if ($atPaths->isFailure()) {
            return $atPaths;
        }
        $targets = new WatchTargets($ofTitles->getValue() + $atPaths->getValue());
        $remoteIds = $this->files->remoteIds($run->connection->id, $targets->mediaItemIds($marks));
        if ($remoteIds->isFailure()) {
            return $remoteIds;
        }
        $ask = array_merge(
            array_map(static fn(SavedWatchMark $mark): string => $mark->remoteId, $marks),
            ...array_values($remoteIds->getValue()),
        );
        $items = $run->history->readItems($run->connection, $run->baseUrl, $account, array_values(array_unique($ask)));
        if ($items->isFailure()) {
            return $items;
        }
        $parts = WatchFileParts::of($items->getValue(), $run->mapper);

        return Result::successWithArray(array_map(static fn(SavedWatchMark $mark): array => self::place($mark, $targets, $parts), $marks));
    }

    /**
     * The marks without the numbers of the database the save was made from, which name other titles
     * and files in this one. Each takes the title of the file at one of its paths, so its episode is
     * looked for among that title's files, and its files are found by their paths alone.
     *
     * @param list<SavedWatchMark> $marks
     * @return Result<list<SavedWatchMark>>
     */
    private function unnumbered(array $marks): Result
    {
        $paths = array_merge(...array_map(static fn(SavedWatchMark $mark): array => $mark->paths, $marks));
        $files = $this->files->atPaths(array_values(array_unique($paths)));
        if ($files->isFailure()) {
            return $files;
        }

        $found = $files->getValue();

        return Result::successWithArray(array_map(static function (SavedWatchMark $mark) use ($found): SavedWatchMark {
            $path = array_find($mark->paths, static fn(string $path): bool => isset($found[$path]));

            return $mark->renumbered($path === null ? 0 : $found[$path]->titleId, []);
        }, $marks));
    }

    /**
     * The item of each mark's own file, wherever a rename took it. The server's series are read
     * anew, because the app may not know the items of the new names yet.
     *
     * A file that was one item then and is several now goes by the mark's library where that library
     * has one item for it. Two libraries hold the file so when one of them had not read an earlier rename
     * at the save and listed it under another name.
     *
     * @param list<SavedWatchMark> $marks
     * @param array<string, string> $movedFiles
     * @return Result<list<array{SavedWatchMark, WatchItem|null, string}>>
     */
    private function findByFile(WatchRestoreRun $run, WatchAccount $account, array $marks, array $movedFiles): Result
    {
        $items = $run->seriesItems($account);
        if ($items->isFailure()) {
            return $items;
        }
        $parts = WatchFileParts::of($items->getValue(), $run->mapper);

        return Result::successWithArray(array_map(static function (SavedWatchMark $mark) use ($parts, $movedFiles): array {
            $problem = self::GONE;
            foreach ($mark->paths as $path) {
                $held = $parts->at($movedFiles[$path] ?? $path);
                if (count($held) === $mark->parts) {
                    return [$mark, $held[$mark->part] ?? null, ''];
                }
                $own = $mark->parts === 1 && $mark->libraryId !== ''
                    ? array_values(array_filter($held, static fn(WatchItem $item): bool => $item->libraryId === $mark->libraryId))
                    : [];
                if (count($own) === 1) {
                    return [$mark, $own[0], ''];
                }
                $problem = $held === [] ? $problem : self::SPLIT;
            }

            return [$mark, null, $problem];
        }, $marks));
    }

    /**
     * The item that shows each mark's own episode now, found by the key the server kept the
     * episode's state under, which is the same in every library of a server that shares one state
     * between them. A mark saved without that key goes to the server's own item it was saved from,
     * but only while that item still shows the episode it showed then, because Plex keeps an item
     * for each number of a library and gives it another episode when the library's order changes.
     * Where that item is gone or shows another episode, as when Plex made a new item for the file at
     * its new number, the mark goes to the item that shows its episode now, told by the series title
     * and the episode title of the mark's label, where every such item keeps one state. An item with
     * no file is shown by no library, so it takes no mark.
     *
     * @param list<SavedWatchMark> $marks
     * @return Result<list<array{SavedWatchMark, WatchItem|null, string}>>
     */
    private function findByEpisode(WatchRestoreRun $run, WatchAccount $account, array $marks): Result
    {
        $items = $run->seriesItems($account);
        if ($items->isFailure()) {
            return $items;
        }
        $byKey = [];
        $byId = [];
        /** @var array<string, array<string, WatchItem>> $byEpisode the items by their episode, then by their key */
        $byEpisode = [];
        foreach ($items->getValue() as $item) {
            if ($item->paths !== []) {
                $byKey[$item->stateKey] ??= $item;
                $byId[$item->remoteId] = $item;
                $episode = self::episodeOf($item->label());
                if ($episode !== null) {
                    $byEpisode[$episode][$item->stateKey] ??= $item;
                }
            }
        }

        return Result::successWithArray(array_map(static function (SavedWatchMark $mark) use ($byKey, $byId, $byEpisode): array {
            if ($mark->stateKey !== '') {
                $item = $byKey[$mark->stateKey] ?? null;

                return [$mark, $item, $item === null ? self::NOT_SHOWN : ''];
            }
            $item = $byId[$mark->remoteId] ?? null;
            if ($item !== null && $item->label() === $mark->label) {
                return [$mark, $item, ''];
            }
            $episode = self::episodeOf($mark->label);
            $now = $episode === null ? [] : $byEpisode[$episode] ?? [];
            if (count($now) === 1) {
                return [$mark, array_values($now)[0], ''];
            }

            return [$mark, null, $item !== null ? self::REPLACED : self::NOT_SHOWN];
        }, $marks));
    }

    /**
     * The series title and the episode title of an item's label, without the number a library gives
     * the episode, or null for a label with no number or no episode title, which names no episode.
     */
    private static function episodeOf(string $label): ?string
    {
        $parts = preg_split('/ (S\d+E\d+) /', $label, 2);

        return is_array($parts) && count($parts) === 2 && $parts[1] !== '' ? $parts[0] . "\0" . $parts[1] : null;
    }

    /** @return array{SavedWatchMark, WatchItem|null, string} */
    private static function place(SavedWatchMark $mark, WatchTargets $targets, WatchFileParts $parts): array
    {
        $problem = self::GONE;
        foreach ($targets->byEpisode($mark) as $file) {
            $held = $parts->at($file->path);
            if ($held === []) {
                continue;
            }
            $part = $file->partOf($mark->providerIds, count($held));
            if ($part !== null) {
                return [$mark, $held[$part], ''];
            }
            $problem = self::SPLIT;
        }
        // The item numbers of a save are those of the database it was made on. A restored backup or
        // a new database gives a number to another file, so where the server's own item of the mark
        // still holds a path the mark was saved with, the mark goes by that path alone.
        $stayed = array_values(array_filter(
            $mark->paths,
            static fn(string $path): bool => array_any($parts->at($path), static fn(WatchItem $item): bool => $item->remoteId === $mark->remoteId),
        ));
        foreach ($stayed !== [] ? $stayed : $targets->byFile($mark) as $path) {
            $held = $parts->at($path);
            if ($held === []) {
                continue;
            }
            if (count($held) !== $mark->parts) {
                $problem = self::SPLIT;
                continue;
            }
            $file = $targets->file($path);
            if ($file !== null && WatchFile::disagree($file->idsOfPart($mark->part, $mark->parts), $mark->providerIds)) {
                $problem = self::ANOTHER;
                continue;
            }

            return [$mark, $held[$mark->part], ''];
        }

        return [$mark, null, $problem];
    }

    /**
     * Writes these items, reads them back, and tells each that the server holds as written or that it
     * refused. One it holds otherwise is added to `$differing`, which {@see readAgain()} tells.
     *
     * @param list<array{WatchState, WatchItem}> $pairs the saved state and the item it goes to
     * @param array{covered: list<WatchLibrary>, others: bool} $scope
     * @param array<array-key, array{WatchState, WatchItem, WatchRestoreDecision}> $differing by item
     */
    private function write(WatchRestoreRun $run, WatchAccount $account, array $pairs, array $scope, array &$differing): void
    {
        $written = [];
        foreach ($pairs as [$saved, $item]) {
            $decision = WatchRestoreDecision::of(
                $saved,
                $item->state,
                $run->save->serverTime,
                $run->request->exact,
                $run->written->wrote($account->id, $item, $item->state->lastPlayedAt),
                $run->written->wrote($account->id, $item, $item->state->ratedAt),
            );
            $action = $decision->action;
            if ($action === WatchRestoreAction::Change && WatchRestoreDecision::takesAway($item->state, $decision->want) && !$this->staysWithin($run, $account, $item, $scope)) {
                $action = WatchRestoreAction::OutsideTheSave;
            }
            if ($action !== WatchRestoreAction::Change || $run->request->dryRun) {
                $run->line(new WatchRestoreLine($account->id, $account->name, $item->label(), $saved, $item->state, $action, want: $decision->want, libraryId: $item->libraryId, stateKey: $item->stateKey));
                continue;
            }
            $began = $run->clock->now();
            if (!$run->written->begin($account->id, $item, $began)) {
                $run->line(new WatchRestoreLine($account->id, $account->name, $item->label(), $saved, $item->state, $action, self::NOT_NOTED, $decision->want, $item->libraryId, $item->stateKey));
                continue;
            }
            $wrote = $run->history->write($run->connection, $run->baseUrl, $account, $item, $decision->want)->log($this->resultHandler, __METHOD__);
            $run->written->end($account->id, $item, $began, $run->clock->now());
            $written[$item->remoteId] = [$saved, $item, $decision, $wrote->isFailure() ? ReaderMessage::of($wrote) : ''];
        }
        if ($written === []) {
            return;
        }
        $states = $this->statesOf($run, $account, array_keys($written));
        foreach ($written as $remoteId => [$saved, $item, $decision, $problem]) {
            if ($problem === '' && !self::holds($states, $remoteId, $decision)) {
                $differing[$remoteId] = [$saved, $item, $decision];
                continue;
            }
            $run->line(self::written($account, $saved, $item, $decision, $problem, $problem === ''));
        }
    }

    /**
     * Reads again the marks of every account that differed from what was written, once the run wrote
     * them all, and tells each. A server can take a mark seconds after it answered the write, so the
     * reads wait twice as long each time, from {@see SettingsRegistry::WATCH_HISTORY_READ_AGAIN_AFTER_MILLISECONDS},
     * and stop once every mark holds. A mark that still differs after
     * {@see SettingsRegistry::WATCH_HISTORY_READ_AGAIN_FOR_MILLISECONDS} in all is one the server did not
     * take. The wait is one for the whole restore, however many accounts and marks differ, and one for
     * the whole run where the run restores again and again on one server: once a server kept no mark
     * through a whole wait, a later restore of the run reads its marks once more without a wait, see
     * {@see RunWatchAccounts::keptNoMark()}. A canceled run stops waiting at once and reads once more,
     * and a mark it still does not see is told as not seen yet, because the server may still take it.
     *
     * @param list<array{WatchAccount, array<array-key, array{WatchState, WatchItem, WatchRestoreDecision}>}> $late the marks that differ, by account and item
     * @param null|callable(): bool $stop
     * @param null|callable(int, int): void $waiting see {@see restore()}
     */
    private function readAgain(WatchRestoreRun $run, array $late, ?callable $stop, RunWatchAccounts $listed, ?callable $waiting): void
    {
        $whole = $listed->keptNoMark($run->connection) ? 0 : SettingsRegistry::WATCH_HISTORY_READ_AGAIN_FOR_MILLISECONDS;
        $waited = 0;
        $stopped = false;
        $notTaken = false;
        for ($wait = SettingsRegistry::WATCH_HISTORY_READ_AGAIN_AFTER_MILLISECONDS; $late !== []; $wait *= 2) {
            if ($waiting !== null) {
                $pending = array_sum(array_map(static fn(array $account): int => count($account[1]), $late));
                $waiting($run->report->total('written') + $pending, $pending);
            }
            $wait = min($wait, $whole - $waited);
            for ($left = $wait; $left > 0 && !($stopped = $stop !== null && $stop()); $left -= self::PAUSE_MILLISECONDS) {
                ($this->sleep)(min($left, self::PAUSE_MILLISECONDS) * 1000);
                $waited += min($left, self::PAUSE_MILLISECONDS);
            }
            $stopped = $stopped || ($stop !== null && $stop());
            $last = $waited >= $whole || $stopped;
            foreach ($late as $index => [$account, $differing]) {
                foreach (array_chunk($differing, SettingsRegistry::WATCH_HISTORY_RESTORE_BATCH_SIZE, true) as $chunk) {
                    $states = $this->statesOf($run, $account, array_keys($chunk));
                    foreach ($chunk as $remoteId => [$saved, $item, $decision]) {
                        $holds = self::holds($states, $remoteId, $decision);
                        if ($holds || $last) {
                            $notTaken = $notTaken || (!$holds && !$stopped);
                            $run->line(self::written($account, $saved, $item, $decision, match (true) {
                                $holds   => '',
                                $stopped => WatchRestoreLine::NOT_SEEN_YET,
                                default  => self::NOT_TAKEN,
                            }, true));
                            unset($differing[$remoteId]);
                        }
                    }
                }
                if ($differing === []) {
                    unset($late[$index]);
                } else {
                    $late[$index] = [$account, $differing];
                }
            }
        }
        if ($notTaken) {
            $listed->noteKeptNoMark($run->connection);
        }
        if ($waiting !== null) {
            $waiting($run->report->total('written'), $run->report->total('unseen'));
        }
    }

    /**
     * What the account holds about these items now, none of them where the server does not answer.
     *
     * @param list<array-key> $remoteIds
     * @return array<array-key, WatchState> by item
     */
    private function statesOf(WatchRestoreRun $run, WatchAccount $account, array $remoteIds): array
    {
        $read = $run->history->readItems($run->connection, $run->baseUrl, $account, array_map(strval(...), $remoteIds))->log($this->resultHandler, __METHOD__);
        $states = [];
        foreach ($read->isSuccess() ? $read->getValue() : [] as $item) {
            $states[$item->remoteId] = $item->state;
        }

        return $states;
    }

    /** @param array<array-key, WatchState> $states by item */
    private static function holds(array $states, int|string $remoteId, WatchRestoreDecision $decision): bool
    {
        return isset($states[$remoteId]) && WatchRestoreDecision::same($states[$remoteId], $decision->want);
    }

    /** @param bool $written Whether the server was given the mark and answered the write. */
    private static function written(WatchAccount $account, WatchState $saved, WatchItem $item, WatchRestoreDecision $decision, string $problem, bool $written): WatchRestoreLine
    {
        return new WatchRestoreLine($account->id, $account->name, $item->label(), $saved, $item->state, $decision->action, $problem, $decision->want, $item->libraryId, $item->stateKey, $written);
    }

    /** @param array{covered: list<WatchLibrary>, others: bool} $scope */
    private function staysWithin(WatchRestoreRun $run, WatchAccount $account, WatchItem $item, array $scope): bool
    {
        if (!$scope['others']) {
            return true;
        }
        $ids = array_map(static fn(WatchLibrary $library): string => $library->id, $scope['covered']);
        $stays = $run->history->staysWithin($run->connection, $run->baseUrl, $account, $item, $ids)->log($this->resultHandler, __METHOD__);

        return $stays->isSuccess() && $stays->getValue() === true;
    }
}
