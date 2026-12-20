<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Connections\Registry\Connection;
use App\Core\Models\Result;
use App\MediaServer\WatchHistory\MediaServerWatchHistory;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchAccount;
use App\MediaServer\WatchHistory\WatchAccountKind;
use App\MediaServer\WatchHistory\WatchAccounts;
use App\MediaServer\WatchHistory\WatchItem;
use App\MediaServer\WatchHistory\WatchLibrary;
use App\MediaServer\WatchHistory\WatchState;
use Override;

/** A media server that keeps watch states in memory, by account and by the key of each item. */
final class FakeWatchHistory implements MediaServerWatchHistory
{
    /** @var array<array-key, array{key: string, title: string, name: string, season: int|null, episode: int|null, paths: list<string>, series: string, library: string}> by remote id */
    public array $items = [];

    /** @var array<array-key, array<array-key, WatchState>> by account id and state key */
    public array $states = [];

    /** @var array<array-key, string> account names by id */
    public array $names = ['1' => 'Robin', '2' => 'Sam'];

    /** @var array<array-key, WatchAccountKind> by account id, a Home user where none is here */
    public array $kinds = [];

    /** @var array<array-key, string> who an account is, by its id, '' for one that does not say */
    public array $persons = [];

    /** @var array<array-key, string> why who the account is cannot be checked now, by account id */
    public array $unchecked = [];

    /** @var array<array-key, string> the key a listing names an item's state by, by item, where it is another than a read of the item names */
    public array $listedKeys = [];

    /** @var list<string> account ids whose reads fail */
    public array $silent = [];

    /** @var list<string> account ids the server deletes when a read of them starts, so they fail and are listed no more */
    public array $deletedWhileRead = [];

    /** @var array<array-key, list<string>> the series an account cannot see, by its id */
    public array $hides = [];

    /** @var list<string> the series the server holds no more */
    public array $gone = [];

    /** @var array<array-key, string> the folder of each series, by its id, as the server names it, for {@see seriesAt()} */
    public array $seriesFolders = [];

    /** Whether the server answers nothing. */
    public bool $away = false;

    /** @var list<UnreadWatchAccount> */
    public array $unread = [];

    /** @var list<string> what was written, as "account item" */
    public array $writes = [];

    public bool $forgets = false;

    /** @var list<string> the items whose written state a read shows only after {@see catchUp()}, as a server does that answers a write before it has stored it */
    public array $late = [];

    /** @var list<array{string, string, WatchState}> the states {@see $late} holds back, each with its account and state key */
    private array $heldBack = [];

    /** Whether every write fails and changes nothing, as a server that refuses marks does. */
    public bool $refuses = false;

    /** @var array<array-key, list<string>> library ids by account id, every library when an account has none here */
    public array $sees = [];

    /** @var list<string> */
    public array $libraries = ['1'];

    public int $clock = 1_000_000;

    public string $id = 'server-1';

    /** @var null|\Closure(): void called whenever items are read */
    public ?\Closure $onRead = null;

    /** How many plays a write makes before the server is gone, null for all. */
    public ?int $diesAfterPlays = null;

    public function add(string $id, string $path, int $season, int $episode, string $name, string $key = '', string $series = '900', string $library = '1'): void
    {
        $this->items[$id] = ['key' => $key === '' ? $id : $key, 'title' => 'Some Show', 'name' => $name, 'season' => $season, 'episode' => $episode, 'paths' => [$path], 'series' => $series, 'library' => $library];
    }

    /** Shows an item as another episode, by the state key of that episode, as a server does after an order changes. */
    public function showAs(string $id, string $key): void
    {
        if (isset($this->items[$id])) {
            $this->items[$id]['key'] = $key;
        }
    }

    public function mark(string $accountId, string $key, WatchState $state): void
    {
        $this->states[$accountId][$key] = $state;
    }

    /** Shows every state it held back. */
    public function catchUp(): void
    {
        foreach ($this->heldBack as [$accountId, $key, $state]) {
            $this->states[$accountId][$key] = $state;
        }
        $this->heldBack = [];
    }

    public function state(string $accountId, string $key): WatchState
    {
        return $this->states[$accountId][$key] ?? new WatchState();
    }

    #[Override]
    public function types(): array
    {
        return ['plex'];
    }

    #[Override]
    public function keepsDates(): bool
    {
        return false;
    }

    #[Override]
    public function serverId(Connection $connection, string $baseUrl): Result
    {
        return Result::successWithString($this->id);
    }

    #[Override]
    public function serverTime(Connection $connection, string $baseUrl): Result
    {
        return Result::successWithInt($this->clock);
    }

    #[Override]
    public function libraries(Connection $connection, string $baseUrl, WatchAccount $account): Result
    {
        return Result::successWithArray(array_map(static fn(string $id): WatchLibrary => new WatchLibrary($id, 'Library ' . $id), $this->sees[$account->id] ?? $this->libraries));
    }

    #[Override]
    public function staysWithin(Connection $connection, string $baseUrl, WatchAccount $account, WatchItem $item, array $libraryIds): Result
    {
        $sharing = array_filter($this->items, static fn(array $other): bool => $other['key'] === $item->stateKey);

        return Result::successWithBool(array_diff(array_column($sharing, 'library'), $libraryIds) === []);
    }

    /** @var list<list<string>> the items each {@see readItems()} asked for */
    public array $itemReads = [];

    /** @var list<string> the reads asked of it, as "accounts" and "readSeries 1" */
    public array $reads = [];

    #[Override]
    public function accounts(Connection $connection, string $baseUrl): Result
    {
        $this->reads[] = 'accounts';
        if ($this->away) {
            return Result::dependencyFailure('Plex did not answer at 127.0.0.1:32400; nothing is accepting connections there.')->withFailureReason(\App\Connections\Registry\ConnectionFailure::Refused);
        }
        $accounts = [];
        foreach ($this->names as $id => $name) {
            $accounts[] = new WatchAccount((string) $id, $name, $this->kinds[$id] ?? WatchAccountKind::HomeUser, 'access-of-' . $name, $this->persons[$id] ?? '', $this->unchecked[$id] ?? '');
        }

        return Result::successWithObject(new WatchAccounts($accounts, $this->unread));
    }

    #[Override]
    public function readMarked(Connection $connection, string $baseUrl, WatchAccount $account, WatchLibrary $library, callable $each): Result
    {
        if (in_array($account->id, $this->deletedWhileRead, true)) {
            unset($this->names[$account->id]);

            return Result::dependencyFailure('Plex at 127.0.0.1:32400 answered with an error of its own.');
        }
        foreach (array_keys($this->items) as $id) {
            $item = $this->item((string) $id, $account);
            if ($item->libraryId === $library->id && !$item->state->isEmpty()) {
                $each(isset($this->listedKeys[$id]) ? new WatchItem($item->remoteId, $this->listedKeys[$id], $item->title, $item->name, $item->season, $item->episode, $item->paths, $item->state, $item->libraryId) : $item);
            }
        }

        return in_array($account->id, $this->silent, true) ? Result::dependencyFailure('The server went away.') : Result::success();
    }

    #[Override]
    public function holdsSeries(Connection $connection, string $baseUrl, WatchAccount $account, string $seriesId): Result
    {
        return $this->away ? Result::dependencyFailure('The server is away.') : Result::successWithBool(!in_array($seriesId, [...$this->gone, ...$this->hides[$account->id] ?? []], true));
    }

    #[Override]
    public function seriesAt(Connection $connection, string $baseUrl, WatchAccount $account, array $folders): Result
    {
        $this->reads[] = 'seriesAt ' . $account->id;

        return Result::successWithArray(array_values(array_map(strval(...), array_keys(array_filter($this->seriesFolders, static fn(string $folder): bool => in_array($folder, $folders, true))))));
    }

    #[Override]
    public function readSeries(Connection $connection, string $baseUrl, WatchAccount $account, array $seriesIds): Result
    {
        $this->reads[] = 'readSeries ' . $account->id;

        return $this->seriesOf($connection, $baseUrl, $account, $seriesIds);
    }

    /**
     * @param list<string> $seriesIds
     * @return Result<list<WatchItem>>
     */
    private function seriesOf(Connection $connection, string $baseUrl, WatchAccount $account, array $seriesIds): Result
    {
        $hidden = $this->hides[$account->id] ?? [];
        $items = array_filter($this->items, fn(array $item): bool => in_array($item['series'], $seriesIds, true) && !in_array($item['series'], [...$hidden, ...$this->gone], true));

        return $this->readItems($connection, $baseUrl, $account, array_map(strval(...), array_keys($items)));
    }

    #[Override]
    public function readSeriesOfEach(Connection $connection, string $baseUrl, array $accounts, array $seriesIds): array
    {
        $this->reads[] = 'readSeriesOfEach ' . implode(',', array_map(static fn(WatchAccount $account): string => $account->id, $accounts));

        return array_map(function (WatchAccount $account) use ($connection, $baseUrl, $seriesIds): Result {
            $bySeries = [];
            foreach ($seriesIds as $seriesId) {
                $read = $this->seriesOf($connection, $baseUrl, $account, [$seriesId]);
                if ($read->isFailure()) {
                    return $read;
                }
                $bySeries[$seriesId] = $read->getValue();
            }

            return Result::successWithArray($bySeries);
        }, $accounts);
    }

    #[Override]
    public function readItems(Connection $connection, string $baseUrl, WatchAccount $account, array $remoteIds): Result
    {
        $this->itemReads[] = $remoteIds;
        if ($this->onRead !== null) {
            ($this->onRead)();
        }
        if ($this->away || in_array($account->id, $this->silent, true)) {
            return Result::dependencyFailure('The server went away.');
        }

        return Result::successWithArray(array_map(
            fn(string $id): WatchItem => $this->item($id, $account),
            array_values(array_filter($remoteIds, fn(string $id): bool => isset($this->items[$id]))),
        ));
    }

    #[Override]
    public function write(Connection $connection, string $baseUrl, WatchAccount $account, WatchItem $now, WatchState $want): Result
    {
        $this->writes[] = $account->name . ' ' . $now->remoteId;
        if ($this->forgets) {
            return Result::success();
        }
        if ($this->refuses) {
            return Result::dependencyFailure('The server refused the mark.');
        }
        if ($this->diesAfterPlays !== null) {
            $this->states[$account->id][$now->stateKey] = new WatchState($this->diesAfterPlays > 0, $this->diesAfterPlays, $this->diesAfterPlays > 0 ? $this->clock : null);

            return Result::dependencyFailure('The server went away.');
        }
        $played = $want->plays === 0 ? null : ($want->plays === $now->state->plays ? $now->state->lastPlayedAt : $this->clock);
        $state = new WatchState($want->watched, $want->plays, $played, $want->positionMs, $want->rating, $want->rating === $now->state->rating ? $now->state->ratedAt : $this->clock);
        if (in_array($now->remoteId, $this->late, true)) {
            $this->heldBack[] = [$account->id, $now->stateKey, $state];
        } else {
            $this->states[$account->id][$now->stateKey] = $state;
        }

        return Result::success();
    }

    private function item(string $id, WatchAccount $account): WatchItem
    {
        $item = $this->items[$id];

        return new WatchItem($id, $item['key'], $item['title'], $item['name'], $item['season'], $item['episode'], $item['paths'], $this->states[$account->id][$item['key']] ?? new WatchState(), $item['library']);
    }
}
