<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Config\Model\PathMapper;
use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/** What the steps of one restore share. */
final class WatchRestoreRun
{
    /** @var null|\Closure(WatchRestoreLine): void */
    private readonly ?\Closure $each;

    /** @var array<string, array<string, Result<list<WatchItem>>>> The episodes of series as each account holds them, by account and by the series asked for. */
    private array $series = [];

    /**
     * @param bool $sameDatabase Whether the library database is the one the save was made from, so its title
     *                           and item numbers name the same titles and files.
     * @param null|callable(WatchRestoreLine): void $each
     */
    public function __construct(
        public readonly MediaServerWatchHistory $history,
        public readonly Connection $connection,
        public readonly string $baseUrl,
        public readonly WatchHistorySave $save,
        public readonly WatchRestoreRequest $request,
        public readonly WatchRestoreReport $report,
        public readonly PathMapper $mapper,
        public readonly WatchWriteLog $written,
        public readonly WatchClock $clock,
        public readonly bool $sameDatabase,
        ?callable $each,
    ) {
        $this->each = $each === null ? null : $each(...);
    }

    /**
     * Every episode of the save's series as the account holds it, read once for each account.
     *
     * @return Result<list<WatchItem>>
     */
    public function seriesItems(WatchAccount $account): Result
    {
        return $this->series($account, $this->save->seriesIds);
    }

    /**
     * The episodes of these series as the account holds them. Each account's are read once a
     * restore, or earlier together with other accounts' by {@see readAhead()}, so a restore asks
     * for no account's series twice.
     *
     * @param list<string> $seriesIds
     * @return Result<list<WatchItem>>
     */
    public function series(WatchAccount $account, array $seriesIds): Result
    {
        $key = implode(',', $seriesIds);
        $read = $this->series[$account->id][$key] ?? null;
        if ($read === null || $read->isFailure()) {
            // A read of several accounts that failed for this one is asked again on its own, as it was before.
            $read = $this->history->readSeries($this->connection, $this->baseUrl, $account, $seriesIds);
            $this->series[$account->id][$key] = $read;
        }

        return $read;
    }

    /**
     * Reads the series of several accounts together, which the server answers a few at a time, so
     * each account's turn finds its read done. A server with dozens of accounts is then not asked
     * for them one after another.
     *
     * @param list<WatchAccount> $accounts
     * @param list<string> $seriesIds
     */
    public function readAhead(array $accounts, array $seriesIds): void
    {
        if ($accounts === [] || $seriesIds === []) {
            return;
        }
        $key = implode(',', $seriesIds);
        foreach ($this->history->readSeriesOfEach($this->connection, $this->baseUrl, $accounts, $seriesIds) as $index => $read) {
            $this->series[$accounts[$index]->id][$key] = $read->isFailure()
                ? $read
                : Result::successWithArray(array_merge(...array_map(array_values(...), array_values($read->getValue()))), 'Series read.', LogLevel::Debug);
        }
    }

    /** Counts a line, and hands it on when there is something to say about it. */
    public function line(WatchRestoreLine $line): void
    {
        $this->report->add($line);
        if ($this->each !== null && $line->action !== WatchRestoreAction::Same) {
            ($this->each)($line);
        }
    }
}
