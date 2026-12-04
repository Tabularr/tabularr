<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Core\Utils\Cast;

/** One saved watch history: which server it is of, when it was read, and whose it holds. */
final readonly class WatchHistorySave
{
    /** The manifest's shape. A save of another one is not listed. */
    private const int FORMAT = 1;

    /**
     * @param string $name The save's folder name, which identifies it. '' before it is written.
     * @param string $connectionKey The connection's key in config.json.
     * @param int $savedAt When reading began, as a Unix time.
     * @param int $serverTime The server's clock then. A play or a rating after it is newer than the save.
     * @param string $reason Why it was made, such as the task that made it.
     * @param list<string> $titles The titles it is limited to, empty for everything.
     * @param list<string> $seriesIds The server's ids of those titles, empty for everything.
     * @param list<string> $accountIds The accounts it was asked for, empty for every account.
     * @param array<string, array{name: string, marks: int, libraries: list<string>, person: string, unchecked: bool}> $accounts Every account read in full, by
     *                          its id, with the server's ids of the libraries it was read in, who it is where its id does not say, and
     *                          whether nobody could be asked who it is when it was read, which makes its marks nobody's.
     * @param list<UnreadWatchAccount> $unread
     * @param string $serverId The server's own id. Its ids of series and libraries mean nothing on another one.
     * @param array<array-key, string> $digests What tells whether the marks of one of the series are still those saved, by the server's id of it.
     * @param WatchDatabaseIdentity|null $database The library database it was made from, whose numbers its titles and files are. Null for none.
     */
    public function __construct(
        public string $name,
        public string $connectionKey,
        public string $connectionName,
        public string $service,
        public int $savedAt,
        public int $serverTime,
        public string $reason,
        public array $titles,
        public array $seriesIds,
        public array $accountIds,
        public array $accounts,
        public array $unread,
        public int $sizeBytes = 0,
        public string $serverId = '',
        public array $digests = [],
        public ?WatchDatabaseIdentity $database = null,
    ) {}

    public function marks(): int
    {
        return array_sum(array_column($this->accounts, 'marks'));
    }

    /** Whether it is limited to titles. Retention counts only a save that is not. */
    public function isOfTitles(): bool
    {
        return $this->seriesIds !== [];
    }

    /**
     * Whether another save holds the same marks of these series.
     *
     * @param list<string> $seriesIds
     */
    public function holdsTheSame(self $other, array $seriesIds): bool
    {
        return array_all($seriesIds, fn(string $id): bool => isset($this->digests[$id]) && $this->digests[$id] === ($other->digests[$id] ?? ''));
    }

    public function named(string $name, int $sizeBytes): self
    {
        return new self($name, $this->connectionKey, $this->connectionName, $this->service, $this->savedAt, $this->serverTime, $this->reason, $this->titles, $this->seriesIds, $this->accountIds, $this->accounts, $this->unread, $sizeBytes, $this->serverId, $this->digests, $this->database);
    }

    /**
     * The same save for some of its series, so a restore that clears reads no other.
     *
     * @param non-empty-list<string> $seriesIds
     */
    public function limitedTo(array $seriesIds): self
    {
        return new self($this->name, $this->connectionKey, $this->connectionName, $this->service, $this->savedAt, $this->serverTime, $this->reason, $this->titles, $seriesIds, $this->accountIds, $this->accounts, $this->unread, $this->sizeBytes, $this->serverId, $this->digests, $this->database);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'format'      => self::FORMAT,
            'connection'  => ['key' => $this->connectionKey, 'name' => $this->connectionName, 'service' => $this->service],
            'saved_at'    => $this->savedAt,
            'server_id'   => $this->serverId,
            'server_time' => $this->serverTime,
            'reason'      => $this->reason,
            'titles'      => $this->titles,
            'series'      => $this->seriesIds,
            'digests'     => $this->digests,
            'database'    => $this->database?->toArray(),
            'chosen'      => $this->accountIds,
            'accounts'    => array_map(static fn(string|int $id, array $account): array => ['id' => (string) $id] + $account, array_keys($this->accounts), $this->accounts),
            'unread'      => array_map(static fn(UnreadWatchAccount $account): array => ['name' => $account->name, 'reason' => $account->reason, 'id' => $account->id, 'failed' => $account->failed], $this->unread),
        ];
    }

    /** @param array<array-key, mixed> $manifest */
    public static function fromArray(string $name, array $manifest, int $sizeBytes): ?self
    {
        $connection = Cast::toStringKeyedArray($manifest['connection'] ?? null);
        $key = Cast::toString($connection['key'] ?? '');
        if (Cast::toInt($manifest['format'] ?? 0) !== self::FORMAT || $key === '') {
            return null;
        }
        $accounts = [];
        foreach (Cast::toList($manifest['accounts'] ?? null) as $account) {
            $account = Cast::toStringKeyedArray($account);
            $id = Cast::toString($account['id'] ?? '');
            if ($id !== '') {
                $accounts[$id] = ['name' => Cast::toString($account['name'] ?? ''), 'marks' => Cast::toInt($account['marks'] ?? 0), 'libraries' => Cast::toNonEmptyStringList($account['libraries'] ?? null), 'person' => Cast::toString($account['person'] ?? ''), 'unchecked' => Cast::toBool($account['unchecked'] ?? false)];
            }
        }
        $unread = [];
        foreach (Cast::toList($manifest['unread'] ?? null) as $account) {
            $account = Cast::toStringKeyedArray($account);
            $unread[] = new UnreadWatchAccount(Cast::toString($account['name'] ?? ''), Cast::toString($account['reason'] ?? ''), Cast::toString($account['id'] ?? ''), Cast::toBool($account['failed'] ?? false));
        }

        return new self(
            $name,
            $key,
            Cast::toString($connection['name'] ?? ''),
            Cast::toString($connection['service'] ?? ''),
            Cast::toInt($manifest['saved_at'] ?? 0),
            Cast::toInt($manifest['server_time'] ?? 0),
            Cast::toString($manifest['reason'] ?? ''),
            Cast::toNonEmptyStringList($manifest['titles'] ?? null),
            Cast::toNonEmptyStringList($manifest['series'] ?? null),
            Cast::toNonEmptyStringList($manifest['chosen'] ?? null),
            $accounts,
            $unread,
            $sizeBytes,
            Cast::toString($manifest['server_id'] ?? ''),
            array_map(static fn(mixed $digest): string => Cast::toString($digest), Cast::toStringKeyedArray($manifest['digests'] ?? null, castIntegerKeys: true)),
            WatchDatabaseIdentity::fromArray($manifest['database'] ?? null),
        );
    }
}
