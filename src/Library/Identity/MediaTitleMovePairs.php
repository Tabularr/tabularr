<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Library\Files\MediaFileRepository;

/**
 * Records the pairs of titles a copy then a delete left, for Metadata Matches to offer as one
 * title. See docs/MEDIA_IDENTITY.md "A title copied then deleted is offered as a pair".
 *
 * A pair is a title that holds no live file and whose most recently removed file a scan found
 * missing or moved, or that left with its library or its library path before the other title
 * was found, a rename being no removal, and a title of the same kind that holds a live
 * file, carries the same folder name, an album's with its artist folder where its library
 * keeps one, and shares a TheTVDB, TMDB or MusicBrainz release group id with no other id that
 * differs. It asks only about the titles a scan changed or marked a file
 * missing for, and makes no request.
 *
 * A title whose every file the scan moved to one other title's folder pairs with that title
 * whatever the two folders are named, when the other holds only the files that moved there and
 * no id that differs, so a folder renamed outside the app is offered too.
 *
 * A title whose every file the scan matched, while the storage holding it listed nothing, to a
 * file of one other title pairs with that title the same way, and the pair is marked as matched
 * while away. The old title keeps its files until its library path is removed, and the pair is
 * offered after that removal although the new title was found before it, because the match
 * shows that the files went to the new folder. A second copy kept on purpose in another library
 * is found while the first library's storage answers, so it makes no such match.
 */
class MediaTitleMovePairs
{
    /**
     * How many of the titles a scan changed are read for the titles they share an id with at a
     * time, so a first scan of a library of 100,000 titles holds the pairs of a thousand at once
     * and not of every title.
     */
    public const int SEEDS_PER_READ = 1000;

    public function __construct(
        private readonly MediaTitleMovePairRepository $pairs,
        private readonly MediaIdentityRepository  $identity,
        private readonly MediaFileRepository      $files,
        private readonly LoggerInterface          $logger,
        private readonly TitleFolderName          $folderName,
    ) {}

    /**
     * Records the pairs these titles are part of: the titles of the files a scan marked
     * missing, the titles at the folders whose files it changed, and the titles at the folders
     * it moved files between.
     *
     * @param list<int> $missingFileIds
     * @param list<string> $changedTitlePaths
     * @param array<string, array<string, int>> $movedFileCounts Each title folder files left, each folder they went to, and how many went
     * @param array<int, string> $awayMatches Each indexed file the scan matched while its storage listed nothing, with the title folder of the file that matched it
     * @return Result<int> The pairs recorded for the first time.
     */
    public function record(array $missingFileIds, array $changedTitlePaths, string $now, array $movedFileCounts = [], array $awayMatches = []): Result
    {
        $away = $this->recordMatchedWhileAway($awayMatches, $now);
        if ($away->isFailure()) {
            return $away;
        }
        $recorded = $this->recordFound($missingFileIds, $changedTitlePaths, $now, $movedFileCounts);
        if ($recorded->isFailure()) {
            return $recorded;
        }

        return Result::successWithInt($away->getValue() + $recorded->getValue());
    }

    /**
     * @param list<int> $missingFileIds
     * @param list<string> $changedTitlePaths
     * @param array<string, array<string, int>> $movedFileCounts
     * @return Result<int>
     */
    private function recordFound(array $missingFileIds, array $changedTitlePaths, string $now, array $movedFileCounts): Result
    {
        $seeds = $this->seedTitleIds($missingFileIds, $changedTitlePaths);
        if ($seeds->isFailure()) {
            return $seeds;
        }

        /** @var array<string, array{0: int, 1: int}> $found */
        $found = [];
        /** @var array<int, string> $paths the folder of each title of a pair, which the log line names */
        $paths = [];
        foreach (array_chunk($seeds->getValue(), self::SEEDS_PER_READ) as $batch) {
            $sharing = $this->pairs->findTitlesSharingAnId($batch);
            if ($sharing->isFailure()) {
                return $sharing;
            }
            if ($sharing->getValue() === []) {
                continue;
            }
            $facts = $this->pairs->findPairFacts(self::titlesOf($sharing->getValue()));
            if ($facts->isFailure()) {
                return $facts;
            }
            foreach ($sharing->getValue() as [$seed, $partner]) {
                $pair = $this->pairOf($seed, $partner, $facts->getValue());
                if ($pair !== null) {
                    $found[$pair[0] . ':' . $pair[1]] = $pair;
                    $paths[$pair[0]] = $facts->getValue()[$pair[0]]['path'];
                    $paths[$pair[1]] = $facts->getValue()[$pair[1]]['path'];
                }
            }
        }

        $moved = $this->movedTitles($movedFileCounts);
        if ($moved->isFailure()) {
            return $moved;
        }
        if ($moved->getValue() !== []) {
            $facts = $this->pairs->findPairFacts(self::titlesOf($moved->getValue()));
            if ($facts->isFailure()) {
                return $facts;
            }
            foreach ($moved->getValue() as [$source, $destination, $files]) {
                if (self::movedWhole($source, $destination, $files, $facts->getValue())) {
                    $found[$source . ':' . $destination] = [$source, $destination];
                    $paths[$source] = $facts->getValue()[$source]['path'];
                    $paths[$destination] = $facts->getValue()[$destination]['path'];
                }
            }
        }
        // A pair one of whose titles the scan changed may have opened or closed, such as a pair
        // whose old title holds a file again, so its stored state is read again from the files
        // now, and the top bar shows it once the scan ends. A pair found below is marked as it is
        // recorded.
        $marked = $this->pairs->markOpenOf([...$seeds->getValue(), ...self::titlesOf($moved->getValue())]);
        if ($marked->isFailure()) {
            return $marked;
        }
        if ($found === []) {
            return Result::successWithInt(0);
        }

        $recorded = $this->pairs->record(array_values($found), $now);
        if ($recorded->isSuccess() && $recorded->getValue() > 0) {
            foreach ($found as [$titleId, $newTitleId]) {
                $this->logger->info(sprintf(
                    'Title %d at "%s" holds no file, and title %d at "%s" holds its files or carries its folder name and ID. Metadata Matches offers them as one title.',
                    $titleId,
                    $paths[$titleId],
                    $newTitleId,
                    $paths[$newTitleId],
                ), LogCategory::forClass(self::class));
            }
        }

        return $recorded;
    }

    /**
     * Both titles of each pair, once each.
     *
     * @param list<array{0: int, 1: int, 2?: int}> $pairs
     * @return list<int>
     */
    private static function titlesOf(array $pairs): array
    {
        $titles = [];
        foreach ($pairs as $pair) {
            $titles[$pair[0]] = true;
            $titles[$pair[1]] = true;
        }

        return array_keys($titles);
    }

    /**
     * Records each title whose every live file the scan matched, while the storage holding it
     * listed nothing, to a file of one other title of its kind, which holds only those files
     * and no id that differs. A title some of whose files matched nowhere, or matched files of
     * two titles, makes no pair.
     *
     * @param array<int, string> $awayMatches
     * @return Result<int> The pairs recorded for the first time.
     */
    private function recordMatchedWhileAway(array $awayMatches, string $now): Result
    {
        if ($awayMatches === []) {
            return Result::successWithInt(0);
        }
        $titlesOfFiles = $this->pairs->findTitlesOfFiles(array_keys($awayMatches));
        if ($titlesOfFiles->isFailure()) {
            return $titlesOfFiles;
        }
        /** @var array<int, array<string, int>> $destinations each old title, the title folders its files matched in, and how many */
        $destinations = [];
        foreach ($titlesOfFiles->getValue() as $fileId => $titleId) {
            $folder = $awayMatches[$fileId];
            $destinations[$titleId][$folder] = ($destinations[$titleId][$folder] ?? 0) + 1;
        }
        $whole = array_filter($destinations, static fn(array $folders): bool => count($folders) === 1);
        if ($whole === []) {
            return Result::successWithInt(0);
        }
        $folders = array_values(array_unique(array_map(static fn(array $folders): string => (string) array_key_first($folders), $whole)));
        $titles = $this->identity->findTitleIdentitiesByPaths($folders);
        if ($titles->isFailure()) {
            return $titles;
        }
        $idAt = array_map(static fn(array $title): int => $title['id'], $titles->getValue());
        $candidates = [];
        foreach ($whole as $titleId => $folderCounts) {
            $folder = (string) array_key_first($folderCounts);
            $newTitleId = $idAt[$folder] ?? null;
            if ($newTitleId !== null && $newTitleId !== $titleId) {
                $candidates[] = [$titleId, $newTitleId, $folderCounts[$folder]];
            }
        }
        if ($candidates === []) {
            return Result::successWithInt(0);
        }
        $facts = $this->pairs->findPairFacts(array_merge(array_column($candidates, 0), array_column($candidates, 1)));
        if ($facts->isFailure()) {
            return $facts;
        }

        $found = [];
        foreach ($candidates as [$titleId, $newTitleId, $files]) {
            if (self::matchedWhole($titleId, $newTitleId, $files, $facts->getValue())) {
                $found[] = [$titleId, $newTitleId];
            }
        }
        if ($found === []) {
            return Result::successWithInt(0);
        }
        $recorded = $this->pairs->record($found, $now, matchedWhileAway: true);
        if ($recorded->isSuccess()) {
            foreach ($found as [$titleId, $newTitleId]) {
                $this->logger->info(sprintf(
                    'Every file of title %d at "%s" matches a file of title %d at "%s", while the storage holding the first lists nothing. Metadata Matches offers them as one title once the first title holds no file.',
                    $titleId,
                    LogText::path($facts->getValue()[$titleId]['path']),
                    $newTitleId,
                    LogText::path($facts->getValue()[$newTitleId]['path']),
                ), LogCategory::forClass(self::class));
            }
        }

        return $recorded;
    }

    /**
     * @param list<int> $missingFileIds
     * @param list<string> $changedTitlePaths
     * @return Result<list<int>>
     */
    private function seedTitleIds(array $missingFileIds, array $changedTitlePaths): Result
    {
        $ofMissing = $this->files->collectTitleIdsForFiles($missingFileIds);
        if ($ofMissing->isFailure()) {
            return $ofMissing;
        }
        $atPaths = $this->identity->findTitleIdentitiesByPaths($changedTitlePaths);
        if ($atPaths->isFailure()) {
            return $atPaths;
        }

        return Result::successWithArray(array_values(array_unique([
            ...$ofMissing->getValue(),
            ...array_column($atPaths->getValue(), 'id'),
        ])));
    }

    /**
     * The title at each folder files left and the title at the one folder they all went to, with
     * how many went. A folder whose files went to two folders was split and pairs with neither.
     *
     * @param array<string, array<string, int>> $movedFileCounts
     * @return Result<list<array{0: int, 1: int, 2: int}>>
     */
    private function movedTitles(array $movedFileCounts): Result
    {
        $whole = array_filter($movedFileCounts, static fn(array $destinations): bool => count($destinations) === 1);
        if ($whole === []) {
            return Result::successWithArray([]);
        }
        $paths = [];
        foreach ($whole as $source => $destinations) {
            $paths[] = (string) $source;
            $paths[] = (string) array_key_first($destinations);
        }
        $titles = $this->identity->findTitleIdentitiesByPaths(array_values(array_unique($paths)));
        if ($titles->isFailure()) {
            return $titles;
        }
        $idAt = array_map(static fn(array $title): int => $title['id'], $titles->getValue());
        $moved = [];
        foreach ($whole as $source => $destinations) {
            $destination = (string) array_key_first($destinations);
            $from = $idAt[(string) $source] ?? null;
            $to = $idAt[$destination] ?? null;
            if ($from !== null && $to !== null && $from !== $to) {
                $moved[] = [$from, $to, $destinations[$destination]];
            }
        }

        return Result::successWithArray($moved);
    }

    /**
     * Whether a title whose files a scan moved to another title's folder is that title at a new
     * folder: it holds no live file and is gone, and the other is of its kind, holds only the
     * files that moved there, and holds no id that differs from its own.
     *
     * @param array<int, array{kind: string, path: string, ids: array<string, string>, live: bool, live_files: int, gone: bool, left_with_library_at: string|null, found_at: string}> $facts
     */
    private static function movedWhole(int $source, int $destination, int $files, array $facts): bool
    {
        $from = $facts[$source] ?? null;
        $to = $facts[$destination] ?? null;
        if ($from === null || $to === null || $from['kind'] !== $to['kind'] || $from['live'] || !$from['gone'] || $to['live_files'] !== $files) {
            return false;
        }
        foreach (array_intersect_key($from['ids'], $to['ids']) as $column => $value) {
            if ($to['ids'][$column] !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a title whose files the scan matched while their storage listed nothing is the
     * other title at a new folder: both are of one kind, every live file of the old title
     * matched, the other holds only the files that matched, and it holds no id that differs.
     *
     * @param array<int, array{kind: string, path: string, ids: array<string, string>, live: bool, live_files: int, gone: bool, left_with_library_at: string|null, found_at: string}> $facts
     */
    private static function matchedWhole(int $source, int $destination, int $files, array $facts): bool
    {
        $from = $facts[$source] ?? null;
        $to = $facts[$destination] ?? null;
        if ($from === null || $to === null || $from['kind'] !== $to['kind'] || $from['live_files'] !== $files || $to['live_files'] !== $files) {
            return false;
        }
        foreach (array_intersect_key($from['ids'], $to['ids']) as $column => $value) {
            if ($to['ids'][$column] !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * The pair two titles that share an id make, the title whose files are gone first, or
     * null when they make none.
     *
     * @param array<int, array{kind: string, path: string, ids: array<string, string>, live: bool, live_files: int, gone: bool, left_with_library_at: string|null, found_at: string}> $facts
     * @return array{0: int, 1: int}|null
     */
    private function pairOf(int $one, int $other, array $facts): ?array
    {
        $a = $facts[$one] ?? null;
        $b = $facts[$other] ?? null;
        if ($a === null || $b === null || $a['kind'] !== $b['kind'] || $a['path'] === '' || $b['path'] === '') {
            return null;
        }
        if ($this->folderName->key($a['path'], $a['kind']) !== $this->folderName->key($b['path'], $b['kind'])) {
            return null;
        }
        foreach (array_intersect_key($a['ids'], $b['ids']) as $column => $value) {
            if ($b['ids'][$column] !== $value) {
                return null;
            }
        }

        return match (true) {
            !$a['live'] && $a['gone'] && $b['live'] => self::foundSince($a, $b) ? [$one, $other] : null,
            !$b['live'] && $b['gone'] && $a['live'] => self::foundSince($b, $a) ? [$other, $one] : null,
            default                                    => null,
        };
    }

    /**
     * Whether the title that holds the files can be the gone title at a new place. A title that
     * left with its library or its library path is at a new place only in a title found at or
     * after that removal, because a title that was there before is a second copy the person kept.
     *
     * @param array{left_with_library_at: string|null, ...} $gone
     * @param array{found_at: string, ...} $holder
     */
    private static function foundSince(array $gone, array $holder): bool
    {
        return $gone['left_with_library_at'] === null || $holder['found_at'] >= $gone['left_with_library_at'];
    }
}
