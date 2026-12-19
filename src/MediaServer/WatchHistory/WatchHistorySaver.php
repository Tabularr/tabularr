<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Config\Model\PathMapper;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;

/**
 * Saves what the accounts of a media server have watched. It changes nothing on the server.
 *
 * An account that cannot be read to the end is named in the save and none of it is kept, so a
 * restore never takes what was not read for what was not watched.
 */
final class WatchHistorySaver
{
    /** What the reason of a save made again adds to that of the one before. */
    public const string AGAIN = ' (marks set since the run began)';

    /** What ends a refusal for an account that can be read and was not. */
    private const string WHAT_TO_DO = 'Run this again later. If it stays so, disable or remove the account on the server, or run this without keeping watch history, and nobody\'s marks are put back.';
    /** Why an account the server no longer lists was not read, the words the restore uses too. */
    public const string GONE = 'The server no longer has this account.';

    private const string WHAT_TO_DO_FOR_ALL = 'Run this again later, or run it without keeping watch history, and nobody\'s marks are put back.';

    /**
     * How many accounts a save of some series reads in one request of several, which the server
     * answers a few at a time. A stop is seen between two such reads, so a stopped save waits for
     * this many accounts at most.
     */
    public const int ACCOUNTS_PER_READ = 16;

    public function __construct(
        private readonly MediaServerWatchHistories $histories,
        private readonly ConnectionRegistry $connections,
        private readonly WatchFileRepository $files,
        private readonly WatchHistoryStore $store,
        private readonly WatchDatabaseIdentityRepository $databases,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Saves the accounts given, every account the server has when none is given.
     *
     * @param list<string> $accountIds
     * @param array<array-key, string> $series Title by the server's id of the series it is limited to,
     *                                         empty for everything the server holds.
     * @param null|callable(string, int, int): void $progress Called with each account as it begins, how many are done, and of how many.
     * @param null|callable(): bool $stop Whether the run ended, asked before each account. Nothing is saved then.
     * @param RunWatchAccounts|null $listed The accounts as the run listed them, which a run that saves and puts back hands each step.
     * @param bool $whole Whether nothing is saved where an account that can be read was not. A change that moves
     *                    marks takes such a save, because what that account watched would be in none.
     * @return Result<WatchHistorySave>
     */
    public function save(Connection $connection, string $reason, array $accountIds = [], array $series = [], ?callable $progress = null, ?callable $stop = null, bool $whole = false, ?RunWatchAccounts $listed = null): Result
    {
        return $this->saved($connection, $reason, $accountIds, $series, $progress, $stop, $whole, null, $listed);
    }

    /**
     * The id of the server the connection reaches now, which a save names and another server at the
     * address does not share.
     *
     * @return Result<string>
     */
    public function serverId(Connection $connection): Result
    {
        $history = $this->histories->forType($connection->type);
        $baseUrl = $this->connections->buildConnectionBaseUrl($connection);
        if ($history === null || $baseUrl === '' || !$connection->hasUsableApiKey()) {
            return Result::invalidArgumentFailure(LogText::name($connection->name) . ' cannot be asked for watch history.')->withCategory(LogCategory::forClass(self::class));
        }

        return $history->serverId($connection, $baseUrl)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Reads the marks of some series of a save again, as right before one of them changes. The answer
     * is that save where every mark is as it holds it, and else a new one of these series alone.
     *
     * @param array<array-key, string> $series Title by the server's id of the series.
     * @return Result<WatchHistorySave>
     */
    public function saveAgain(Connection $connection, WatchHistorySave $before, array $series, ?RunWatchAccounts $listed = null): Result
    {
        return $this->saved($connection, $before->reason . self::AGAIN, [], $series, null, null, true, $before, $listed);
    }

    /**
     * @param list<string> $accountIds
     * @param array<array-key, string> $series
     * @param null|callable(string, int, int): void $progress
     * @param null|callable(): bool $stop
     * @param WatchHistorySave|null $before The save that is the answer where it holds the same marks of the series.
     * @return Result<WatchHistorySave>
     */
    private function saved(Connection $connection, string $reason, array $accountIds, array $series, ?callable $progress, ?callable $stop, bool $whole, ?WatchHistorySave $before, ?RunWatchAccounts $listed): Result
    {
        $history = $this->histories->forType($connection->type);
        $baseUrl = $this->connections->buildConnectionBaseUrl($connection);
        if ($history === null || $baseUrl === '' || !$connection->hasUsableApiKey()) {
            return Result::invalidArgumentFailure(LogText::name($connection->name) . ' cannot be asked for watch history.')->withCategory(LogCategory::forClass(self::class));
        }
        $savedAt = time();
        $serverTime = $history->serverTime($connection, $baseUrl)->log($this->resultHandler, __METHOD__);
        if ($serverTime->isFailure()) {
            return $serverTime;
        }
        $serverId = $history->serverId($connection, $baseUrl)->log($this->resultHandler, __METHOD__);
        if ($serverId->isFailure()) {
            return $serverId;
        }
        $listed ??= new RunWatchAccounts();
        $accounts = $listed->of($history, $connection, $baseUrl)->log($this->resultHandler, __METHOD__);
        if ($accounts->isFailure()) {
            return $accounts;
        }
        $asked = $accounts->getValue()->only($accountIds);
        $unread = $asked->unread;
        foreach (array_diff($accountIds, array_map(static fn(WatchAccount $account): string => $account->id, $asked->accounts)) as $missing) {
            $unread[] = new UnreadWatchAccount($missing, 'The server has no such account that can be read.', $missing, true);
        }
        $database = $this->databases->current()->log($this->resultHandler, __METHOD__);
        if ($database->isFailure()) {
            return $database;
        }
        $opened = $this->store->create($savedAt)->log($this->resultHandler, __METHOD__);
        if ($opened->isFailure()) {
            return $opened;
        }
        $writer = $opened->getValue();

        $seriesIds = array_map(strval(...), array_keys($series));
        $held = [];
        $digests = [];
        $batch = [];
        foreach ($asked->accounts as $done => $account) {
            if ($stop !== null && $stop()) {
                $writer->discard();

                return Result::runtimeFailure('The save of ' . LogText::name($connection->name) . ' was stopped, so nothing was saved.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            // The series of the next accounts are read together, a few accounts at a time.
            if ($seriesIds !== [] && $done % self::ACCOUNTS_PER_READ === 0) {
                $batch = $history->readSeriesOfEach($connection, $baseUrl, array_slice($asked->accounts, $done, self::ACCOUNTS_PER_READ), $seriesIds);
            }
            if ($progress !== null) {
                $progress($account->name, $done, count($asked->accounts));
            }
            $read = $this->read($history, $connection, $baseUrl, $account, $seriesIds, $batch[$done % self::ACCOUNTS_PER_READ] ?? null)->log($this->resultHandler, __METHOD__);
            $marks = $read->isFailure() ? $read : $this->marks($history, $connection, $baseUrl, $account, $read->getValue()['items'], $read->getValue()['series'])->log($this->resultHandler, __METHOD__);
            if ($marks->isFailure()) {
                $unread[] = new UnreadWatchAccount($account->name, $this->whyNotRead($history, $connection, $baseUrl, $listed, $account, $marks), $account->id, true);
                continue;
            }
            foreach ($marks->getValue() as $mark) {
                $writer->add($mark);
            }
            foreach (self::digests($marks->getValue()) as $seriesId => $digest) {
                $digests[$seriesId][] = $digest;
            }
            $held[$account->id] = ['name' => $account->name, 'marks' => count($marks->getValue()), 'libraries' => $read->isSuccess() ? $read->getValue()['libraries'] : [], 'person' => $account->person, 'unchecked' => $account->unchecked !== ''];
        }
        $failed = $whole ? array_find($unread, static fn(UnreadWatchAccount $account): bool => $account->failed) : null;
        if ($failed !== null) {
            $writer->discard();

            return Result::dependencyFailure(sprintf('%s on %s could not be read. %s %s', LogText::name($failed->name), LogText::name($connection->name), $failed->reason, $failed->everyone ? self::WHAT_TO_DO_FOR_ALL : self::WHAT_TO_DO))->withCategory(LogCategory::forClass(self::class));
        }
        if ($held === []) {
            $writer->discard();

            return Result::dependencyFailure('No account of ' . LogText::name($connection->name) . ' could be read, so nothing was saved.')->withCategory(LogCategory::forClass(self::class));
        }

        $digests = array_map(self::joined(...), $digests) + array_fill_keys($seriesIds, self::joined([]));
        $save = new WatchHistorySave('', $connection->id, $connection->name, $connection->type, $savedAt, $serverTime->getValue(), $reason, array_values(array_unique($series)), $seriesIds, $accountIds, $held, $unread, 0, $serverId->getValue(), $digests, $database->getValue());
        if ($before !== null && $before->holdsTheSame($save, $seriesIds)) {
            $writer->discard();

            return Result::successWithObject($before, 'Every mark of the series is as saved.', LogLevel::Debug);
        }

        return $writer->finish($save);
    }

    /**
     * Why an account's read failed, in words a person reads. The run's list of accounts may be
     * older than the failure, so the accounts are listed again, and an account the server no
     * longer lists is said to be gone, because a server answers a read of a deleted account
     * with an error that names nothing, such as Jellyfin's "answered with an error of its own".
     *
     * @param Result<mixed> $failure
     */
    private function whyNotRead(MediaServerWatchHistory $history, Connection $connection, string $baseUrl, RunWatchAccounts $listed, WatchAccount $account, Result $failure): string
    {
        $now = $listed->again($history, $connection, $baseUrl)->log($this->resultHandler, __METHOD__);

        return $now->isSuccess() && $now->getValue()->find($account->id) === null ? self::GONE : ReaderMessage::of($failure);
    }

    /**
     * What an account's marks of each series come to, whatever order the server lists them in.
     *
     * @param list<SavedWatchMark> $marks
     * @return array<array-key, string> By series.
     */
    private static function digests(array $marks): array
    {
        $bySeries = [];
        foreach ($marks as $mark) {
            $bySeries[$mark->seriesId][] = (string) Json::encodeStored($mark->toArray());
        }

        return array_map(self::joined(...), $bySeries);
    }

    /** @param list<string> $parts */
    private static function joined(array $parts): string
    {
        sort($parts, SORT_STRING);

        return hash('sha256', implode("\n", $parts));
    }

    /**
     * The account's items, with the libraries that were read: every one, or those the series are in.
     * A save of some series takes the account's episodes of them from `$ofSeries`, read for several
     * accounts together, and asks the account nothing more here.
     *
     * @param list<string> $seriesIds
     * @param Result<array<array-key, list<WatchItem>>>|null $ofSeries The account's episodes of each series, by the server's id of the series.
     * @return Result<array{items: list<WatchItem>, libraries: list<string>, series: array<array-key, string>}> The series by the server's id of an item.
     */
    private function read(MediaServerWatchHistory $history, Connection $connection, string $baseUrl, WatchAccount $account, array $seriesIds, ?Result $ofSeries): Result
    {
        $items = [];
        $series = [];
        if ($seriesIds !== []) {
            $ofSeries ??= $history->readSeriesOfEach($connection, $baseUrl, [$account], $seriesIds)[0];
            if ($ofSeries->isFailure()) {
                return $ofSeries;
            }
            foreach ($ofSeries->getValue() as $seriesId => $read) {
                foreach ($read as $item) {
                    $items[] = $item;
                    $series[$item->remoteId] = (string) $seriesId;
                }
            }
            $ids = array_map(static fn(WatchItem $item): string => $item->libraryId, $items);

            return Result::successWithArray(['items' => $items, 'libraries' => array_values(array_unique(array_filter($ids, static fn(string $id): bool => $id !== ''))), 'series' => $series]);
        }
        $libraries = $history->libraries($connection, $baseUrl, $account);
        if ($libraries->isFailure()) {
            return $libraries;
        }
        foreach ($libraries->getValue() as $library) {
            $read = $history->readMarked($connection, $baseUrl, $account, $library, static function (WatchItem $item) use (&$items): void {
                $items[] = $item;
            });
            if ($read->isFailure()) {
                return Result::dependencyFailure(LogText::name($library->name) . ' could not be read. ' . ReaderMessage::of($read))->withCategory(LogCategory::forClass(self::class))->withCause($read);
            }
        }
        $ids = array_map(static fn(WatchLibrary $library): string => $library->id, $libraries->getValue());

        return Result::successWithArray(['items' => $items, 'libraries' => array_values(array_unique(array_filter($ids, static fn(string $id): bool => $id !== ''))), 'series' => $series]);
    }

    /**
     * @param list<WatchItem> $items
     * @param array<array-key, string> $series The series by the server's id of an item.
     * @return Result<list<SavedWatchMark>>
     */
    private function marks(MediaServerWatchHistory $history, Connection $connection, string $baseUrl, WatchAccount $account, array $items, array $series): Result
    {
        $mapper = (new PathMapper($connection->pathMappings))->withRefusalLog($this->resultHandler, __METHOD__);
        $marked = array_values(array_filter($items, static fn(WatchItem $item): bool => !$item->state->isEmpty() && $item->paths !== []));
        $paths = [];
        foreach ($marked as $item) {
            array_push($paths, ...WatchFileParts::localPaths($item, $mapper));
        }
        $files = $this->files->atPaths(array_values(array_unique($paths)));
        if ($files->isFailure()) {
            return $files;
        }
        $siblings = $this->siblings($history, $connection, $baseUrl, $account, $files->getValue(), $items);
        if ($siblings->isFailure()) {
            return $siblings;
        }
        $parts = WatchFileParts::of([...$items, ...$siblings->getValue()], $mapper);

        return Result::successWithArray(array_map(
            static fn(WatchItem $item): SavedWatchMark => self::mark($account, $item, $mapper, $parts, $files->getValue(), $series[$item->remoteId] ?? ''),
            $marked,
        ));
    }

    /**
     * The other items of the files that hold several episodes. Where an item stands in its file
     * counts those the account holds nothing about too.
     *
     * @param array<string, WatchFile> $files
     * @param list<WatchItem> $items
     * @return Result<list<WatchItem>>
     */
    private function siblings(MediaServerWatchHistory $history, Connection $connection, string $baseUrl, WatchAccount $account, array $files, array $items): Result
    {
        $several = array_values(array_unique(array_map(
            static fn(WatchFile $file): int => $file->mediaItemId,
            array_filter($files, static fn(WatchFile $file): bool => count($file->episodes) > 1),
        )));
        if ($several === []) {
            return Result::successWithArray([]);
        }
        $ids = $this->files->remoteIds($connection->id, $several);
        if ($ids->isFailure()) {
            return $ids;
        }
        $read = array_map(static fn(WatchItem $item): string => $item->remoteId, $items);

        return $history->readItems($connection, $baseUrl, $account, array_values(array_diff(array_unique(array_merge(...array_values($ids->getValue()))), $read)));
    }

    /** @param array<string, WatchFile> $files */
    private static function mark(WatchAccount $account, WatchItem $item, PathMapper $mapper, WatchFileParts $parts, array $files, string $seriesId): SavedWatchMark
    {
        $paths = WatchFileParts::localPaths($item, $mapper);
        [$part, $count] = $parts->placeOf($item, $paths[0] ?? '');
        $known = array_values(array_filter(array_map(static fn(string $path): ?WatchFile => $files[$path] ?? null, $paths)));

        return new SavedWatchMark(
            $account->id,
            $item->remoteId,
            $item->label(),
            $known[0]->titleId ?? 0,
            $paths,
            $part,
            $count,
            array_values(array_unique(array_map(static fn(WatchFile $file): int => $file->mediaItemId, $known))),
            isset($known[0]) ? $known[0]->idsOfPart($part, $count) : [],
            $item->state,
            $seriesId,
            $item->stateKey,
            $item->libraryId,
        );
    }
}
