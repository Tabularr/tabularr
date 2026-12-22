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
 *
 * It also keeps which servers kept no mark of a restore of the run through the whole wait for late
 * marks, see {@see keptNoMark()}. Write and Remove .plexmatch Files, the episode order runner, and
 * Restore Watch History After Renames restore each series or part on its own, so a server that keeps
 * no mark would otherwise hold the run for the whole wait once for each of them.
 */
final class RunWatchAccounts
{
    /** @var array<string, WatchAccounts> the accounts by the connection's id */
    private array $listed = [];

    /** @var array<string, true> the connections whose server kept no mark through a whole wait, by id */
    private array $keptNoMark = [];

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
     * Whether a restore of this run waited the whole wait for late marks on the connection's server
     * and the server still showed marks it was given as they were before. A later restore of the
     * run then reads its marks once more without a wait, because the server keeps marks late or
     * not at all, and a server that took a mark late is not marked, so the run waits for it again.
     */
    public function keptNoMark(Connection $connection): bool
    {
        return isset($this->keptNoMark[$connection->id]);
    }

    /** Notes that the connection's server kept no mark through a whole wait, see {@see keptNoMark()}. */
    public function noteKeptNoMark(Connection $connection): void
    {
        $this->keptNoMark[$connection->id] = true;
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
