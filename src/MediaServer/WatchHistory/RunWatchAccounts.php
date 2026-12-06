<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * The accounts of a server as one run listed them, so a run that saves the watch history, reads
 * it again just before a change, and puts it back lists the accounts once rather than at each
 * step. Listing Plex's accounts asks plex.tv three times, about 0.9 s, which three listings made
 * the longest step of Set Order after Plex's own wait.
 *
 * A run makes its own and hands it to each step, and nothing long-lived keeps one, so the next
 * run lists the accounts afresh. A listing that failed is not kept, so the next step asks again.
 * An account that left the server during the run is still in the kept list, so a step that sees
 * an account's read or write fail calls {@see again()} to learn whether the account left.
 */
final class RunWatchAccounts
{
    /** @var array<string, WatchAccounts> the accounts by the connection's id */
    private array $listed = [];

    /**
     * The server's accounts, listed at the server the first time a step of the run asks.
     *
     * @return Result<WatchAccounts>
     */
    public function of(MediaServerWatchHistory $history, Connection $connection, string $baseUrl): Result
    {
        $kept = $this->listed[$connection->id] ?? null;
        if ($kept !== null) {
            return Result::successWithObject($kept, 'The run listed the accounts already.', LogLevel::Debug);
        }
        $accounts = $history->accounts($connection, $baseUrl);
        if ($accounts->isSuccess()) {
            $this->listed[$connection->id] = $accounts->getValue();
        }

        return $accounts;
    }

    /**
     * The server's accounts listed at the server again, which the rest of the run then uses.
     *
     * @return Result<WatchAccounts>
     */
    public function again(MediaServerWatchHistory $history, Connection $connection, string $baseUrl): Result
    {
        unset($this->listed[$connection->id]);

        return $this->of($history, $connection, $baseUrl);
    }
}
