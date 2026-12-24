<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\RenumberedItems;
use App\Library\Merge\MetadataMergeService;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\MediaServer\Plexmatch\PlexmatchNumbers;
use App\MediaServer\SeriesWriters\SeriesWriterClaim;
use App\MediaServer\SeriesWriters\SeriesWriters;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackService;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackStart;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeRename\EpisodeRenamePlanner;
use App\MetadataProvider\EpisodeRename\EpisodeRenameRepository;

/**
 * What one run that gives files other episode numbers carries along: the accounts' watch history,
 * a person's answers on the episode map, the app's `.plexmatch`, and what the media servers are told.
 *
 * Watch history is saved before the first rename and read again right before each series' turn, and
 * a task of its own puts it back once the servers have read the series. An answer belongs to the file
 * it was given for, so it moves to the entry the file has after the rename. No other task that moves
 * a series' marks has the series from its turn to the run's end.
 */
final class EpisodeRenameRun
{
    private ?WatchPutBackStart $start = null;

    /** @var array<string, string> By old path. */
    private array $moved = [];

    /** @var array<string, int> Titles by folder. */
    private array $titles = [];

    /** @var array<int, list<array<string, mixed>>> The series' episode matches before the run, by entry. */
    private array $matches = [];

    /** @var array<int, true> The entries a renamed file has. */
    private array $given = [];

    private string $task = '';

    private ?SeriesWriterClaim $claim = null;

    /** @var array<int, array<string, array<array-key, string>>> What each media server calls a title, by title, connection, and its id. */
    private array $names = [];

    /** @var array<string, Result<null>> Whether each title may be renamed, by its folder. */
    private array $turns = [];

    /** @var array<string, array{places: array<string, string>, foreign: bool}> What the app's `.plexmatch` said of each title. */
    private array $plexmatch = [];

    public function __construct(
        private readonly EpisodeRenameRepository $repository,
        private readonly RenumberedItems $items,
        private readonly EpisodeMapRepository $map,
        private readonly MetadataMergeService $merge,
        private readonly WatchPutBackService $watchHistory,
        private readonly LibraryChangeBroadcaster $broadcaster,
        private readonly ResultHandler $resultHandler,
        private readonly EpisodeRenamePlanner $planner,
        private readonly SeriesWriters $writers,
        private readonly PlexmatchNumbers $plexmatchNumbers,
    ) {}

    /**
     * Prepares the run. Nothing may be renamed when it fails.
     *
     * @param list<string> $titlePaths The folders whose files the run renames.
     * @return Result<null>
     */
    public function begin(array $titlePaths, bool $saveWatchHistory, string $reason): Result
    {
        $this->task = $reason;
        foreach ($titlePaths as $titlePath) {
            $ids = $this->repository->titleIdsAt([$titlePath]);
            if ($ids->isFailure()) {
                return $ids;
            }
            $this->titles[$titlePath] = $ids->getValue()[0] ?? 0;
        }
        foreach (array_filter($this->titles) as $titleId) {
            $matches = $this->map->storedMatches($titleId);
            if ($matches->isFailure()) {
                return $matches;
            }
            $this->matches += $matches->getValue();
        }
        if (!$saveWatchHistory) {
            return $this->watchHistory->free($titlePaths);
        }
        $series = $this->repository->seriesOnServers(array_values(array_filter($this->titles)));
        if ($series->isFailure()) {
            return $series;
        }
        foreach ($series->getValue() as $connection => $held) {
            foreach ($held as $remoteId => $one) {
                $this->names[$one['titleId']][$connection][$remoteId] = $one['title'];
            }
        }
        $names = array_map(static fn(array $held): array => array_map(static fn(array $one): string => $one['title'], $held), $series->getValue());
        if ($names === []) {
            return Result::success('No media server holds the series.', LogLevel::Debug);
        }
        $started = $this->watchHistory->begin($titlePaths, $names, $reason);
        if ($started->isFailure()) {
            return $started;
        }
        $this->start = $started->getValue();

        return Result::success('Watch history saved.', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Prepares a run that renames title folders, which keeps the watch history of the series among
     * them alone, as a rename to an episode order does, because a save reads a title's episodes.
     * Nothing may be renamed when it fails.
     *
     * @param list<string> $titlePaths
     * @return Result<null>
     */
    public function beginFolders(array $titlePaths, string $reason): Result
    {
        $series = $this->repository->seriesFoldersAmong($titlePaths);
        if ($series->isFailure()) {
            return $series;
        }

        return $series->getValue() === []
            ? Result::success('No folder of the run is a series folder.', LogLevel::Debug)
            : $this->begin($series->getValue(), true, $reason);
    }

    /**
     * Takes a title for this run and reads its marks again, right before its first rename. Nothing of
     * the title may be renamed when it fails, and a runtime failure says who has it.
     *
     * @return Result<null>
     */
    public function turn(string $titlePath): Result
    {
        return $this->turns[$titlePath] ??= $this->takeTurn($titlePath)->log($this->resultHandler, __METHOD__);
    }

    /** Whether the run began with the title at this folder, so what it saved is of the title as it is now. */
    public function holds(string $titlePath): bool
    {
        return array_key_exists($titlePath, $this->titles);
    }

    /** @return Result<null> */
    private function takeTurn(string $titlePath): Result
    {
        if (!$this->holds($titlePath)) {
            return Result::dependencyFailure('The series changed after the run began.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        if ($this->claim === null) {
            $opened = $this->writers->open($this->task);
            if ($opened->isFailure()) {
                return $opened;
            }
            $this->claim = $opened->getValue();
        }
        $taken = $this->writers->take($this->claim, [$titlePath]);
        if ($taken->isFailure() || $this->start === null || count($this->titles) < 2) {
            return $taken;
        }

        return $this->watchHistory->readAgain($this->start, $titlePath, $this->names[$this->titles[$titlePath] ?? 0] ?? []);
    }

    /**
     * What the app's `.plexmatch` said of a title's files before the run, and whether another one is there.
     *
     * @return array{places: array<string, string>, foreign: bool}
     */
    public function plexmatch(string $titlePath): array
    {
        return $this->plexmatch[$titlePath] ??= $this->plexmatchNumbers->of($titlePath);
    }

    /** @return list<string> The servers whose history was saved. */
    public function saved(): array
    {
        return $this->start->saved ?? [];
    }

    /** @return list<string> The servers whose history was saved and is not put back, because their permission is off. */
    public function notPermitted(): array
    {
        return $this->start->notPermitted ?? [];
    }

    /** @return list<string> The accounts no run can read, whose history is not saved. */
    public function unsaved(): array
    {
        return $this->start->unsaved ?? [];
    }

    /**
     * The files an undo may not give the number back they had, because another file has it now.
     *
     * @param array<string, string> $newPaths By path.
     * @return array<string, string> The number by path.
     */
    public function keptByNumber(array $newPaths): array
    {
        return $this->planner->keptByNumber(array_values(array_filter($this->titles)), $newPaths);
    }

    /**
     * The library's item of a file, 0 where there is none, or the failure of a read the database
     * did not answer.
     *
     * @return Result<int>
     */
    public function itemOf(int $mediaFileId): Result
    {
        return $this->items->itemOf($mediaFileId);
    }

    /** Writes down that a file is about to be renamed, and says whether it may be. */
    public function moving(string $from, string $to): bool
    {
        return $this->start?->ledger?->moving($from, $to) ?? true;
    }

    /**
     * Writes down that files are about to trade names, and says whether they may.
     *
     * @param array<string, string> $moves The new path of each file, by its path now.
     */
    public function trading(array $moves): bool
    {
        return $this->start?->ledger?->trading(array_map(static fn(string $from, string $to): array => [$from, $to], array_map(strval(...), array_keys($moves)), array_values($moves))) ?? true;
    }

    /** Every file of the trade written down last has its new path. */
    public function traded(): void
    {
        $this->start?->ledger?->traded();
    }

    /**
     * Writes down that a folder is about to be renamed, and says whether it may be. Every file in it
     * moves with it, and a title folder's new path becomes a title of the run, because the server
     * finds the series there.
     */
    public function movingFolder(string $from, string $to, bool $titleFolder): bool
    {
        $ledger = $this->start?->ledger;
        if ($ledger === null) {
            return true;
        }

        return (!$titleFolder || $ledger->title($to)) && $ledger->movingFolder($from, $to);
    }

    /** The rename or the trade written down last did not happen. */
    public function stayed(): void
    {
        $this->start?->ledger?->stayed();
    }

    /**
     * A file was renamed. Its item and its episode matches follow it at once, so a run that is ended
     * before its end leaves none of them on another file's number. Numbers may go around in a
     * circle, so a file's matches are those it had before the run. A file named as part `$part` of
     * its episode, 0 for none, makes its item that part.
     */
    public function moved(string $from, string $to, int $mediaFileId, int $part = 0): void
    {
        $this->moved[$from] = $to;
        $followed = $this->items->follow($mediaFileId, $to)->log($this->resultHandler, __METHOD__);
        if ($followed->isFailure()) {
            return;
        }
        if ($part > 0) {
            $this->items->asPart($mediaFileId, $part)->log($this->resultHandler, __METHOD__);
        }
        ['before' => $before, 'after' => $after] = $followed->getValue();
        if ($before === $after) {
            return;
        }
        $given = [];
        foreach (count($before) === count($after) ? $after : [] as $index => $entryId) {
            $given[$entryId] = $this->matches[$before[$index]] ?? [];
        }
        // Another version that is still on the episode keeps its match there, until it is renamed too.
        $others = $this->map->entriesHoldingOtherVideos($before, [$mediaFileId])->log($this->resultHandler, __METHOD__);
        $left = $others->isFailure() ? [] : array_filter(array_diff($before, $others->getValue()), fn(int $entryId): bool => !isset($this->given[$entryId]));
        $this->given += array_fill_keys($after, true);
        $this->map->carry(array_values(array_unique([...$left, ...$after])), $given)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Ends the run: merges what the episodes are now, tells the media servers, and leaves the ledger to the
     * task that puts history back. The read a server owes the renamed files judges what it shows, and the
     * merge does where the run asks no server.
     */
    public function finish(bool $askMediaServers): void
    {
        if ($this->moved !== []) {
            $changed = array_values(array_filter(
                array_keys($this->titles),
                fn(string $titlePath): bool => array_any(array_keys($this->moved), static fn(string $path): bool => str_starts_with($path, $titlePath . '/')),
            ));
            $this->merge->mergeTitles(array_values(array_filter(array_intersect_key($this->titles, array_flip($changed)))), judgeServers: !$askMediaServers)->log($this->resultHandler, __METHOD__);
            $this->broadcaster->afterRenumber($changed, $askMediaServers, array_values($this->moved));
        }
        $this->release();
    }

    /** Leaves the ledger, which a run that renamed nothing leaves empty. */
    public function release(): void
    {
        $ledger = $this->start?->ledger;
        if ($ledger !== null) {
            $ledger->contents()->owes() ? $ledger->release() : $ledger->finish();
        }
        $this->start = null;
        $this->claim?->release();
        $this->claim = null;
    }
}
