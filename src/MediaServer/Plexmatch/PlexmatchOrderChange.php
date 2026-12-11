<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Config\Model\PathMapper;
use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/**
 * Empties the `.plexmatch` the app wrote for a series when a media server that reads such files is
 * set to show the series in another order, and has the server scan the series' folder again. Plex
 * keeps the episode number a hint gave a file after the series' order changes, so a file the hints
 * numbered in one order would stand at that number in the other order too, where it is the wrong
 * episode. An emptied file undoes the hints at the server's next scan, and a later Remove .plexmatch
 * Files run deletes it. A file someone else wrote or changed is never touched.
 */
final class PlexmatchOrderChange
{
    public function __construct(
        private readonly PlexmatchReaders $readers,
        private readonly PlexmatchRepository $records,
        private readonly PlexmatchDisk $disk,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Empties each file the app wrote at these series folders whose hints number the files in
     * another order than the one the server is set to, where the server reads such files.
     *
     * @param list<string> $titlePaths
     * @return Result<list<string>> the folders whose file was emptied
     */
    public function emptyFor(Connection $connection, array $titlePaths, string $orderId): Result
    {
        if ($this->readers->forType($connection->type) === null) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $emptied = [];
        foreach ($titlePaths as $titlePath) {
            $found = $this->records->find($titlePath)->log($this->resultHandler, __METHOD__);
            if ($found->isFailure()) {
                return $found;
            }
            $record = $found->getValue();
            if (!$record instanceof PlexmatchRecord || $record->state !== PlexmatchState::Written || $record->order === $orderId) {
                continue;
            }
            $owner = $this->disk->owner($titlePath, $record)->log($this->resultHandler, __METHOD__);
            if ($owner->isFailure()) {
                return $owner;
            }
            if ($owner->getValue() !== PlexmatchOwner::App) {
                continue;
            }
            $now = new PlexmatchRecord($titlePath, $record->titleId, PlexmatchState::Emptied, PlexmatchText::hash(PlexmatchText::EMPTY), $record->lines, $record->order);
            // The record names both files while the bytes are replaced, so a run that ends in between leaves a file that is still the app's.
            $begun = $this->records->save($now->replacing($record->hash))->log($this->resultHandler, __METHOD__);
            if ($begun->isFailure()) {
                return $begun;
            }
            $written = $this->disk->write($titlePath, PlexmatchText::EMPTY)->log($this->resultHandler, __METHOD__);
            if ($written->isFailure()) {
                $this->records->putBack($titlePath, $record)->log($this->resultHandler, __METHOD__);

                return $written;
            }
            $saved = $this->records->save($now)->log($this->resultHandler, __METHOD__);
            if ($saved->isFailure()) {
                return $saved;
            }
            $emptied[] = $titlePath;
        }

        return Result::successWithArray($emptied, '', LogLevel::Debug);
    }

    /**
     * Writes the hints back into each file {@see emptyFor()} emptied whose hints number the files in
     * the order the server goes back to, which Undo does. The file must still be the empty one the
     * app wrote, so a file someone changed or a Remove .plexmatch Files run deleted stays as it is.
     *
     * @param list<string> $titlePaths
     * @return Result<list<string>> the folders whose file holds its hints again
     */
    public function restoreFor(Connection $connection, array $titlePaths, string $orderId): Result
    {
        if ($this->readers->forType($connection->type) === null) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $restored = [];
        foreach ($titlePaths as $titlePath) {
            $found = $this->records->find($titlePath)->log($this->resultHandler, __METHOD__);
            if ($found->isFailure()) {
                return $found;
            }
            $record = $found->getValue();
            if (!$record instanceof PlexmatchRecord || $record->state !== PlexmatchState::Emptied || $record->order !== $orderId || $record->lines === []) {
                continue;
            }
            $owner = $this->disk->owner($titlePath, $record)->log($this->resultHandler, __METHOD__);
            if ($owner->isFailure()) {
                return $owner;
            }
            if ($owner->getValue() !== PlexmatchOwner::App) {
                continue;
            }
            $text = PlexmatchText::of($record->lines);
            $now = new PlexmatchRecord($titlePath, $record->titleId, PlexmatchState::Written, PlexmatchText::hash($text), $record->lines, $record->order, true, $record->writtenAt);
            // The record names both files while the bytes are replaced, so a run that ends in between leaves a file that is still the app's.
            $begun = $this->records->save($now->replacing($record->hash))->log($this->resultHandler, __METHOD__);
            if ($begun->isFailure()) {
                return $begun;
            }
            $written = $this->disk->write($titlePath, $text)->log($this->resultHandler, __METHOD__);
            if ($written->isFailure()) {
                $this->records->putBack($titlePath, $record)->log($this->resultHandler, __METHOD__);

                return $written;
            }
            $saved = $this->records->save($now)->log($this->resultHandler, __METHOD__);
            if ($saved->isFailure()) {
                return $saved;
            }
            $restored[] = $titlePath;
        }

        return Result::successWithArray($restored, '', LogLevel::Debug);
    }

    /**
     * Asks the server to scan each folder in each of these libraries, so it reads the emptied files.
     * A server that does not take the request reads them at its next scan.
     *
     * @param list<string> $libraryKeys
     * @param list<string> $titlePaths
     */
    public function scan(Connection $connection, string $baseUrl, array $libraryKeys, array $titlePaths): void
    {
        $reader = $this->readers->forType($connection->type);
        if ($reader === null) {
            return;
        }
        $mapper = (new PathMapper($connection->pathMappings))->withRefusalLog($this->resultHandler, __METHOD__);
        foreach ($titlePaths as $titlePath) {
            $folder = rtrim($mapper->toRemoteCandidates($titlePath)[0] ?? $titlePath, '/');
            foreach ($libraryKeys as $libraryKey) {
                $reader->scanFolder($connection, $baseUrl, $libraryKey, $folder)->log($this->resultHandler, __METHOD__);
            }
        }
    }
}
