<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaServer\WatchHistory\MediaServerWatchHistories;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchAccount;
use App\MediaServer\WatchHistory\WatchAccounts;

/**
 * Reads the watch marks every account has on a series, for the preview of an order change.
 *
 * Each server's list of accounts is kept in memory for
 * {@see SettingsRegistry::SET_EPISODE_ORDER_ACCOUNTS_SECONDS}, because Plex lists them through
 * plex.tv in about a second and every request of an open asks for them. The list holds each
 * account's access, so it is never written anywhere.
 */
final class OrderMarkReader
{
    /** @var array<string, array{signature: string, accounts: WatchAccounts, readAt: float}> by connection */
    private array $listed = [];

    public function __construct(
        private readonly MediaServerWatchHistories $histories,
        private readonly ResultHandler $resultHandler,
        private readonly MonotonicClock $clock,
    ) {}

    /**
     * An account that cannot be read is named and no reason to stop.
     *
     * @param non-empty-list<ServerShow> $shows
     * @param WatchAccounts|null $accounts The server's accounts when they were read already for
     *                                     another series of the same request, so they are listed once.
     * @return Result<OrderMarks>
     */
    public function read(OrderServer $server, array $shows, ?WatchAccounts $accounts = null): Result
    {
        $history = $this->histories->forType($server->connection->type);
        if ($history === null) {
            return Result::successWithObject(new OrderMarks([], [], []), '', LogLevel::Debug);
        }
        $accounts = $accounts === null ? $this->accounts($server)->log($this->resultHandler, __METHOD__) : Result::successWithObject($accounts, '', LogLevel::Debug);
        if ($accounts->isFailure()) {
            return $accounts;
        }
        $seriesIds = array_map(static fn(ServerShow $show): string => $show->remoteId, $shows);
        $names = [];
        $states = [];
        $unread = $accounts->getValue()->unread;
        foreach ($accounts->getValue()->accounts as $account) {
            $items = $history->readSeries($server->connection, $server->baseUrl, $account, $seriesIds)->log($this->resultHandler, __METHOD__);
            if ($items->isFailure()) {
                $unread[] = new UnreadWatchAccount($account->name, ReaderMessage::of($items), $account->id, true);
                continue;
            }
            $names[$account->id] = $account->name;
            foreach ($items->getValue() as $item) {
                if (!$item->state->isEmpty()) {
                    $states[$item->remoteId][$account->id] = $item->state;
                }
            }
        }

        return Result::successWithObject(new OrderMarks($names, $states, $unread), '', LogLevel::Debug);
    }

    /**
     * The server's accounts, none for a server type without watch history. A list read less than
     * {@see SettingsRegistry::SET_EPISODE_ORDER_ACCOUNTS_SECONDS} ago at the same address with the
     * same key is answered from memory, unless `$fresh` asks the server again. A listing that fails
     * is not kept.
     *
     * @return Result<WatchAccounts>
     */
    public function accounts(OrderServer $server, bool $fresh = false): Result
    {
        $connection = $server->connection;
        $history = $this->histories->forType($connection->type);
        if ($history === null) {
            return Result::successWithObject(new WatchAccounts([]), '', LogLevel::Debug);
        }
        $signature = hash('xxh128', $server->baseUrl . "\0" . $connection->apiKey);
        $now = $this->clock->now();
        $known = $this->listed[$connection->id] ?? null;
        if (!$fresh && $known !== null && $known['signature'] === $signature && $now - $known['readAt'] < SettingsRegistry::SET_EPISODE_ORDER_ACCOUNTS_SECONDS) {
            return Result::successWithObject($known['accounts'], '', LogLevel::Debug);
        }
        $this->forgetAccounts($connection);
        $accounts = $history->accounts($connection, $server->baseUrl);
        if ($accounts->isSuccess()) {
            $this->listed[$connection->id] = ['signature' => $signature, 'accounts' => $accounts->getValue(), 'readAt' => $now];
        }

        return $accounts;
    }

    /** Drops the kept list of the connection's accounts, so the next request lists them again. */
    public function forgetAccounts(Connection $connection): void
    {
        unset($this->listed[$connection->id]);
    }

    /**
     * The ids of a server's accounts, those whose marks cannot be read too, sorted and joined by
     * commas, which tells whether an account came or went since the marks of a series were read.
     */
    public static function accountIds(WatchAccounts $accounts): string
    {
        $ids = array_map(static fn(WatchAccount $account): string => $account->id, $accounts->accounts);
        foreach ($accounts->unread as $account) {
            $ids[] = $account->id !== '' ? $account->id : $account->name;
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);

        return implode(',', $ids);
    }
}
