<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;

/**
 * Reads what a subtitle manager recorded about the subtitles of New Subtitles rows and stores
 * it, so the page shows each subtitle's provider and score while the subtitle manager is down.
 *
 * It never runs inside the trigger's request, because Bazarr writes its history only after the
 * trigger answered, and never inside a page's request, because a subtitle manager can take a
 * second for each subtitle and the web worker that waits for it answers no other page meanwhile.
 * {@see \App\Tasks\SubtitleChecks\SubtitleDownloadDuty} reads the subtitles a trigger reported,
 * the subtitles an open New Subtitles page asked for, and then every other subtitle that has no
 * read yet, such as one that arrived before the connection existed.
 *
 * It asks every enabled subtitle manager connection about the subtitles of a pass, with the ids
 * the media manager connection it follows holds for each video: the episode ids from the Sonarr
 * it follows, or the movie id from the Radarr. A connection names that media manager in its
 * settings, or leaves it to the media manager the service's own settings name, which
 * {@see SubtitleManagerFollows} reads once per pass. The first answer that lists the download is
 * stored, and a subtitle no connection lists is stored as not listed, which the duty asks about
 * again a few times when a trigger reported it. A connection that does not answer stores
 * nothing, so the subtitle is asked about again in a later pass.
 */
class SubtitleDownloadReader
{
    /** @var array<string, array<string, string>> the followed media managers, per connection, for one pass */
    private array $followedMemo = [];

    public function __construct(
        private readonly SubtitleDownloadRepository $repository,
        private readonly SubtitleDownloadHistories $histories,
        private readonly SubtitleManagerFollowsRegistry $follows,
        private readonly ConnectionRegistry $connections,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /** Whether an enabled connection can answer, so a caller with nothing to ask skips its query. */
    public function hasReader(): bool
    {
        return $this->readers() !== [];
    }

    /**
     * Reads and stores the download of the subtitle of each of these New Subtitles rows whose
     * file may be a subtitle manager's, in one pass.
     *
     * Each connection is asked once about every subtitle of the pass that no earlier connection
     * listed, so it reads its whole history once and not once for every subtitle. Rows that hold
     * the same content are one subtitle, which is asked about once. Once `$deadline` has passed,
     * a connection starts no further request and no further connection is asked, and the
     * subtitles left wait for the next pass.
     *
     * @param list<int> $newSubtitleIds
     * @return Result<list<int>> the rows among these whose subtitle it stored a read of
     */
    public function read(array $newSubtitleIds, ?SubtitleReadDeadline $deadline = null): Result
    {
        $readers = $this->readers();
        if ($readers === [] || $newSubtitleIds === []) {
            return Result::successWithArray([], 'No subtitle download to read.', LogLevel::Debug);
        }
        $rows = $this->repository->rowsToRead($newSubtitleIds)->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return $rows;
        }
        // One entry per subtitle, by the hash of its content: its first row, its kind, and the
        // ids of every row that holds it.
        $rowOf = [];
        $kindOf = [];
        $idsOf = [];
        foreach ($rows->getValue() as $row) {
            $kind = MediaKind::tryFrom($row['kind']);
            if ($row['hash'] === '' || ($kind !== MediaKind::Series && $kind !== MediaKind::Movie)) {
                continue;
            }
            $rowOf[$row['hash']] ??= $row;
            $kindOf[$row['hash']] ??= $kind;
            $idsOf[$row['hash']][] = $row['id'];
        }

        $stored = [];
        $notListedBy = [];
        foreach ($readers as $index => $reader) {
            if ($rowOf === [] || ($index > 0 && $deadline !== null && $deadline->passed())) {
                break;
            }
            // A hash made of digits alone is an integer key, so each lookup is numbered and the
            // subtitle it stands for is kept beside it.
            $lookups = [];
            $asked = [];
            foreach ($rowOf as $row) {
                $lookups[] = new SubtitleDownloadLookup($row['path'], $kindOf[$row['hash']], $this->remoteIds($reader['connection'], $kindOf[$row['hash']], $row));
                $asked[] = $row['hash'];
            }
            $answers = $reader['history']->downloadsOf($reader['connection'], $lookups, $deadline)->log($this->resultHandler, __METHOD__);
            if ($answers->isFailure()) {
                continue;
            }
            foreach ($answers->getValue() as $index => $answer) {
                $hash = $asked[$index] ?? null;
                if ($hash === null) {
                    continue;
                }
                if ($answer->outcome === SubtitleDownloadOutcome::NotListed) {
                    $notListedBy[$hash] ??= $reader['id'];
                    continue;
                }
                if ($this->repository->record($hash, $reader['id'], $answer)->log($this->resultHandler, __METHOD__)->isSuccess()) {
                    $stored = [...$stored, ...$idsOf[$hash]];
                }
                unset($rowOf[$hash]);
            }
        }
        foreach ($rowOf as $row) {
            $listedBy = $notListedBy[$row['hash']] ?? null;
            if ($listedBy !== null
                && $this->repository->record($row['hash'], $listedBy, SubtitleDownloadAnswer::notListed())->log($this->resultHandler, __METHOD__)->isSuccess()) {
                $stored = [...$stored, ...$idsOf[$row['hash']]];
            }
        }

        return Result::successWithArray($stored, sprintf('Read %s.', CountFormatter::withNoun(count($stored), 'subtitle download', 'subtitle downloads')), LogLevel::Debug);
    }

    /**
     * The subtitle manager connection to ask about the subtitle of one New Subtitles row that
     * Bazarr reported, the lookup of the subtitle with the ids the media manager it follows holds,
     * and the subtitle's path: the connection that recorded its download when that one is still
     * turned on, else the first that is. An empty answer means no row of Bazarr's or no
     * connection.
     *
     * The lookup can ask the subtitle manager which media managers it follows, so a page request
     * that only names the connection asks {@see connectionOf()} instead.
     *
     * @return Result<array{connection: Connection, lookup: SubtitleDownloadLookup, path: string}|array{}>
     */
    public function targetOf(int $newSubtitleId): Result
    {
        $found = $this->connectionOf($newSubtitleId);
        if ($found->isFailure()) {
            return $found;
        }
        if ($found->getValue() === []) {
            return Result::successWithArray([]);
        }
        ['connection' => $connection, 'kind' => $kind, 'row' => $row] = $found->getValue();

        return Result::successWithArray([
            'connection' => $connection,
            'lookup' => new SubtitleDownloadLookup($row['path'], $kind, $this->remoteIds($connection, $kind, $row)),
            'path' => $row['path'],
        ]);
    }

    /**
     * The subtitle manager connection {@see targetOf()} asks about the subtitle of one New
     * Subtitles row that Bazarr reported, with the row and the kind of its video, read from the
     * database alone, so nothing is asked of the subtitle manager. An empty answer means no row of
     * Bazarr's or no connection.
     *
     * @return Result<array{connection: Connection, kind: MediaKind, row: array{id: int, hash: string, path: string, itemId: int, titleId: int, kind: string}}|array{}>
     */
    public function connectionOf(int $newSubtitleId): Result
    {
        $rows = $this->repository->rowsToRead([$newSubtitleId])->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return $rows;
        }
        $row = $rows->getValue()[0] ?? null;
        $kind = $row === null ? null : MediaKind::tryFrom($row['kind']);
        $readers = $this->readers();
        if ($row === null || ($kind !== MediaKind::Series && $kind !== MediaKind::Movie) || $readers === []) {
            return Result::successWithArray([]);
        }
        $recorded = $this->repository->recordedBy($row['hash'])->log($this->resultHandler, __METHOD__);
        $recordedId = $recorded->isSuccess() ? $recorded->getValue() : 0;
        usort($readers, static fn(array $a, array $b): int => ($b['id'] === $recordedId) <=> ($a['id'] === $recordedId));

        return Result::successWithArray(['connection' => $readers[0]['connection'], 'kind' => $kind, 'row' => $row]);
    }

    /**
     * The ids the media manager the subtitle manager follows holds for the row's video, or none
     * when it follows no media manager Tabularr holds for this kind.
     *
     * @param array{id: int, hash: string, path: string, itemId: int, titleId: int, kind: string} $row
     * @return list<string>
     */
    private function remoteIds(Connection $manager, MediaKind $kind, array $row): array
    {
        $followed = $this->followedOf($manager)[$kind->value] ?? '';
        if ($followed === '') {
            return [];
        }
        $id = $this->repository->connectionId($followed)->log($this->resultHandler, __METHOD__);
        if ($id->isFailure() || $id->getValue() <= 0) {
            return [];
        }
        $ids = $this->repository->remoteIds($id->getValue(), $row['itemId'], $row['titleId'], $kind === MediaKind::Series)->log($this->resultHandler, __METHOD__);

        return $ids->isSuccess() ? $ids->getValue() : [];
    }

    /**
     * The media manager connection the subtitle manager follows for each kind: the one its
     * settings name, else the one the service's own settings name.
     *
     * @return array<string, string>
     */
    private function followedOf(Connection $manager): array
    {
        if (isset($this->followedMemo[$manager->id])) {
            return $this->followedMemo[$manager->id];
        }
        $followed = $manager->follows;
        $reader = $this->follows->forType($manager->type);
        if ($reader !== null && count($followed) < 2) {
            $mediaManagers = array_values(array_filter(
                $this->connections->getEnabledConnections(),
                static fn(Connection $connection): bool => ConnectionRole::forType($connection->type) === ConnectionRole::MediaManager,
            ));
            $answered = $reader->followed($manager, $mediaManagers)->log($this->resultHandler, __METHOD__);
            if ($answered->isSuccess()) {
                $followed += $answered->getValue();
            }
        }

        return $this->followedMemo[$manager->id] = $followed;
    }

    /** @return list<array{connection: Connection, history: SubtitleDownloadHistory, id: int}> */
    private function readers(): array
    {
        $this->followedMemo = [];
        $readers = [];
        foreach ($this->connections->getEnabledConnections() as $connection) {
            $history = ConnectionRole::forType($connection->type) === ConnectionRole::SubtitleManager ? $this->histories->forType($connection->type) : null;
            if ($history === null || !$connection->isUsable()) {
                continue;
            }
            $id = $this->repository->connectionId($connection->id)->log($this->resultHandler, __METHOD__);
            if ($id->isFailure() || $id->getValue() <= 0) {
                $this->logger->debug('A subtitle manager connection has no row yet, so its history is read later.', LogCategory::forClass(self::class));
                continue;
            }
            $readers[] = ['connection' => $connection, 'history' => $history, 'id' => $id->getValue()];
        }

        return $readers;
    }
}
