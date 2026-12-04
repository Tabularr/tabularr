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

    /** @var array{0: string, 1: list<WatchItem>}|null The series' items of the account read last. */
    private ?array $seriesItems = null;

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
        if ($this->seriesItems === null || $this->seriesItems[0] !== $account->id) {
            $read = $this->history->readSeries($this->connection, $this->baseUrl, $account, $this->save->seriesIds);
            if ($read->isFailure()) {
                return $read;
            }
            $this->seriesItems = [$account->id, $read->getValue()];
        }

        return Result::successWithArray($this->seriesItems[1], 'Series read.', LogLevel::Debug);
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
