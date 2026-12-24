<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Owed\RenamedFileReads;

/**
 * When Tabularr reads each media server again for a series whose files were renamed, which an
 * Episode Matching card shows in place of a count, see {@see RenamedFileReads}. A server that is
 * off in Tabularr, that the no-match check holds, or that no timed read can confirm a change on is left
 * out, so its cell keeps its count.
 */
class RenamedSeriesReads
{
    public function __construct(
        private readonly RenamedFileReads $reads,
        private readonly ReadableMediaServers $servers,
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
        $next = [];
        foreach ($this->confirmed($this->reads->awaited($titleIds)->log($this->resultHandler, __METHOD__)) as $row) {
            $at = DbClock::parse($row['dueAt']) ?? time();
            $next[$row['titleId']][$row['connectionId']] = min($next[$row['titleId']][$row['connectionId']] ?? $at, $at);
        }

        return $next;
    }

    /**
     * The servers that gave no answer when Tabularr read them for renamed files of these series, by
     * series and connection: the Unix time Tabularr tries again, null once the wait has ended and no
     * read is planned, and the one the last of the files was renamed at, because a read from after that
     * knows every new name.
     *
     * @param list<int> $titleIds
     * @return array<int, array<int, array{at: ?int, renamed: int}>>
     */
    public function unanswered(array $titleIds): array
    {
        $silent = [];
        foreach ($this->confirmed($this->reads->unanswered($titleIds)->log($this->resultHandler, __METHOD__)) as $row) {
            $at = $row['dueAt'] === '' ? null : DbClock::parse($row['dueAt']) ?? time();
            $renamed = DbClock::parse($row['renamedAt']) ?? time();
            $known = $silent[$row['titleId']][$row['connectionId']] ?? ['at' => $at, 'renamed' => $renamed];
            $silent[$row['titleId']][$row['connectionId']] = [
                'at'      => $at === null || $known['at'] === null ? $at ?? $known['at'] : min($known['at'], $at),
                'renamed' => max($known['renamed'], $renamed),
            ];
        }

        return $silent;
    }

    /**
     * Since when each of these series has a renamed file that a server is awaited to list, by series and
     * connection, whether its cell says Updating or Not read yet. {@see \App\Library\EpisodeGuard\EpisodeGuard}
     * marks nothing new on such a server, and it judges every other one, because the cards count them. A
     * failed read of the database is logged and holds nothing back, and the next check puts a mark right.
     *
     * @param list<int> $titleIds
     * @return array<int, array<int, string>> The time the first of the files was renamed, as the database stores it.
     */
    public function heldSince(array $titleIds): array
    {
        $since = [];
        foreach ([$this->reads->awaited($titleIds), $this->reads->unanswered($titleIds)] as $read) {
            foreach ($this->confirmed($read->log($this->resultHandler, __METHOD__)) as $row) {
                $since[$row['titleId']][$row['connectionId']] = min($since[$row['titleId']][$row['connectionId']] ?? $row['since'], $row['since']);
            }
        }

        return $since;
    }

    /**
     * The rows of the servers a timed read can confirm the change of the row on.
     *
     * @param Result<list<array{titleId: int, connectionId: int, appChange: bool, dueAt: string, since: string, renamedAt: string}>> $read
     * @return list<array{titleId: int, connectionId: int, appChange: bool, dueAt: string, since: string, renamedAt: string}>
     */
    private function confirmed(Result $read): array
    {
        if ($read->isFailure() || $read->getValue() === []) {
            return [];
        }
        $readable = [true => $this->servers->confirming(true), false => $this->servers->confirming(false)];

        return array_values(array_filter($read->getValue(), static fn(array $row): bool => in_array($row['connectionId'], $readable[$row['appChange']], true)));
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
        $read = $this->reads->notRecordedYet(array_keys($runsSince), $this->servers->confirming($appChange))->log($this->resultHandler, __METHOD__);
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
