<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Owed\RenamedFileReads;

/**
 * When Tabularr reads each media server again for a series whose files were renamed, which an
 * Episode Matching card shows in place of a count, see {@see RenamedFileReads}. A server that is
 * off, that the no-match check holds, or that no timed read can confirm a change on is left out, so
 * its cell keeps its count.
 */
class RenamedSeriesReads
{
    public function __construct(
        private readonly RenamedFileReads $reads,
        private readonly MediaServerOwedReads $owedReads,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The Unix time of the next read, by series and connection. It only changes what a card says, so
     * a failed read of the database is logged and the cards count as before.
     *
     * @param list<int> $titleIds
     * @return array<int, array<int, int>>
     */
    public function nextReads(array $titleIds): array
    {
        $read = $this->reads->awaited($titleIds)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure() || $read->getValue() === []) {
            return [];
        }
        $readable = [true => $this->owedReads->readableConnections(true), false => $this->owedReads->readableConnections(false)];
        $next = [];
        foreach ($read->getValue() as $row) {
            if (in_array($row['connectionId'], $readable[$row['appChange']], true)) {
                $at = DbClock::parse($row['dueAt']) ?? time();
                $next[$row['titleId']][$row['connectionId']] = min($next[$row['titleId']][$row['connectionId']] ?? $at, $at);
            }
        }

        return $next;
    }

    /**
     * The servers that no read is owed of yet for a file renamed since a run started that still
     * works, by series. The run records its reads once it is done with the title.
     *
     * @param array<int, string> $runsSince When the first run that still works on each series started, as the database stores a time.
     * @param bool $appChange Whether Tabularr renames the files, rather than a scan that found them renamed.
     * @return array<int, list<int>>
     */
    public function duringRuns(array $runsSince, bool $appChange): array
    {
        if ($runsSince === []) {
            return [];
        }
        $read = $this->reads->notRecordedYet(array_keys($runsSince), $this->owedReads->readableConnections($appChange))->log($this->resultHandler, __METHOD__);
        $during = [];
        foreach ($read->isSuccess() ? $read->getValue() : [] as $titleId => $byConnection) {
            foreach ($byConnection as $connectionId => $renamedAt) {
                if ($renamedAt >= $runsSince[$titleId]) {
                    $during[$titleId][] = $connectionId;
                }
            }
        }

        return $during;
    }
}
