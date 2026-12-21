<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleHistory\TitleChangeCause;
use App\Library\TitleHistory\TitleHistory;
use App\Library\TitleTags\State\TitleTagChange;
use App\Library\TitleTags\State\TitleTagChanges;
use App\Library\TitleTags\State\TitleTagSource;

/**
 * Hands a title's matches to the new titles that took its files, once a scan has left it with no
 * file. A library added inside a removed library's folder at another title depth does that: an
 * artist folder that was one title becomes an album title per album folder, every file row stays,
 * and the scan relinks each file to its new title.
 *
 * Each new title takes, where it holds none of its own, the emptied title's media manager rows
 * (its Sonarr, Radarr, or Lidarr match), its hidings from Metadata Matches and its episode orders,
 * its metadata choices, its manual tags with the pushes they owe, its hidden tag links, and the tag
 * rules taken off it. A TMDB or TheTVDB record names one work, as a person's chosen match with its
 * confirmation and "not on the provider" do, so a new title takes a copy of them only when the
 * emptied title went whole to it: every file row the emptied title holds lies in the new title's
 * folder, and no other title holds a live file in the emptied title's folder. A collection's
 * folder split into a title per film leaves the provider to search each film, as a title split by
 * two scans, or one whose other files a removed library took, does. A media server keys its row by
 * the item it holds, so that row moves rather than copies, and only in the same case. A tag a connection's sync put on
 * the emptied title is read again by that sync.
 *
 * Only a title made by the scan that relinked files to it takes anything, so a title that already
 * had its own matches keeps them, and a new title that took files from several emptied titles
 * takes from the one that gave it the most files first. Nothing is deleted: the emptied title
 * keeps its rows and stays for the usual offer to purge it.
 *
 * Each relink writes the title it left and the line it moved down as an `title-handover` row of the owed work ledger in
 * the transaction that moves the file, see {@see OwedHandoverRepository}, and this works every such
 * row. The scan runs it after its identity pass and after a walk of the folders that changed
 * during the scan, both before its connections read the new titles, so a source that answers
 * about a new title replaces the copy with its own answer. A row whose first title is left with
 * no file is settled and deleted. A row whose first title still holds a file waits, because a
 * killed scan may have relinked only some of its files, and a scan that walks the row's folder to
 * the end deletes it. A scan that was killed, or a hand-over that failed, so leaves its rows for
 * the next scan. See docs/MEDIA_IDENTITY.md "A title emptied by a new title depth hands its
 * matches on".
 */
class EmptiedTitleHandover
{
    public function __construct(
        private readonly TitleHandoverRepository $handovers,
        private readonly TitleFoldRepository     $folds,
        private readonly MediaWriteTransaction   $transaction,
        private readonly TitleTagChanges         $tagChanges,
        private readonly OwedHandoverRepository  $owed,
        private readonly LoggerInterface         $logger,
        private readonly TitleHistory            $history,
    ) {}

    /**
     * Hands over the matches of each title the written-down relinks left with no file, and
     * deletes the rows it settled: those whose first title holds no file, and those whose title or
     * line is gone.
     *
     * @param (\Closure(string): bool)|null $isLeft Whether the scan leaves a title folder to a running run that moves its files.
     * @return Result<int> The new titles that took matches.
     */
    public function handOverOwed(string $now, ?\Closure $isLeft = null): Result
    {
        $read = $this->owed->all();
        if ($read->isFailure()) {
            return $read;
        }
        $rows = $read->getValue();
        if ($rows === []) {
            return Result::successWithInt(0, 'No relink waits for a hand-over.', LogLevel::Debug);
        }
        $titles = $this->titlesOf($rows);
        if ($titles->isFailure()) {
            return $titles;
        }
        ['lines' => $titleOf, 'titles' => $known] = $titles->getValue();
        $left = $isLeft === null ? Result::successWithArray([]) : $this->titlesLeft([...array_values($known), ...array_values($titleOf)], $isLeft);
        if ($left->isFailure()) {
            return $left;
        }
        $isLeftTitle = array_flip($left->getValue());
        $rows = array_values(array_filter($rows, static fn(OwedHandover $row): bool
            => !isset($isLeftTitle[$known[$row->fromTitleId] ?? 0]) && !isset($isLeftTitle[$titleOf[$row->toItemId] ?? 0])));

        // The relinks by title, and for each new title the start of the earliest scan that
        // relinked a file to it, which is the scan that made it when any did.
        $titleMoves = [];
        $since = [];
        $gone = [];
        foreach ($rows as $row) {
            $from = $known[$row->fromTitleId] ?? 0;
            $to = $titleOf[$row->toItemId] ?? 0;
            if ($from === 0 || $to === 0) {
                $gone[] = $row;
                continue;
            }
            if ($from === $to) {
                continue;
            }
            $titleMoves[$from][$to] = ($titleMoves[$from][$to] ?? 0) + $row->files;
            $since[$to] = min($since[$to] ?? $row->scanStartedAt, $row->scanStartedAt);
        }

        $emptied = $titleMoves === [] ? Result::successWithArray([]) : $this->handovers->titlesWithoutLiveFiles(array_keys($titleMoves));
        if ($emptied->isFailure()) {
            return $emptied;
        }
        $emptiedIds = $emptied->getValue();
        $handed = $this->handOverTitleMoves($titleMoves, $emptiedIds, $since, $now);
        if ($handed->isFailure()) {
            return $handed;
        }

        // A row whose line is in the title it left again moved nothing between titles, so it is settled
        // with the rows of the emptied titles. The emptied titles are a set, because a music
        // library's title depth fix leaves a row for every track of thousands of artists.
        $settled = $gone;
        $isEmptied = array_flip($emptiedIds);
        foreach ($rows as $row) {
            $from = $known[$row->fromTitleId] ?? 0;
            if ($from !== 0 && ($from === ($titleOf[$row->toItemId] ?? 0) || isset($isEmptied[$from]))) {
                $settled[] = $row;
            }
        }
        $forgotten = $this->owed->forget($settled);
        if ($forgotten->isFailure()) {
            return $forgotten;
        }

        return Result::successWithInt($handed->getValue(), sprintf('%s took the matches of an emptied title.', CountFormatter::withNoun($handed->getValue(), 'new title', 'new titles')), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the written-down relinks that wait on a first title that still holds a file, where
     * the new title lies at or under a folder a scan walked to the end, because that walk relinked
     * every file it would. A row of an emptied title stays, as one whose hand-over failed does, so
     * the next scan hands it over.
     *
     * @param list<string> $walkedToTheEnd
     * @param (\Closure(string): bool)|null $isLeft Whether the scan leaves a title folder to a running run that moves its files.
     * @return Result<int> The rows deleted.
     */
    public function forgetWaitingUnder(array $walkedToTheEnd, ?\Closure $isLeft = null): Result
    {
        if ($walkedToTheEnd === []) {
            return Result::successWithInt(0, 'No folder was walked to the end.', LogLevel::Debug);
        }
        $read = $this->owed->all();
        if ($read->isFailure()) {
            return $read;
        }
        $rows = $read->getValue();
        if ($rows === []) {
            return Result::successWithInt(0, 'No relink waits for a hand-over.', LogLevel::Debug);
        }
        $titles = $this->titlesOf($rows);
        if ($titles->isFailure()) {
            return $titles;
        }
        ['lines' => $titleOf, 'titles' => $known] = $titles->getValue();
        $emptied = $this->handovers->titlesWithoutLiveFiles(array_values(array_unique(array_filter(array_map(
            static fn(OwedHandover $row): int => $known[$row->fromTitleId] ?? 0,
            $rows,
        )))));
        if ($emptied->isFailure()) {
            return $emptied;
        }
        $paths = $this->handovers->titlePaths(array_values(array_unique(array_filter(array_map(
            static fn(OwedHandover $row): int => $titleOf[$row->toItemId] ?? 0,
            $rows,
        )))));
        if ($paths->isFailure()) {
            return $paths;
        }
        $pathOf = $paths->getValue();
        $isEmptied = array_flip($emptied->getValue());

        $waited = [];
        foreach ($rows as $row) {
            $from = $known[$row->fromTitleId] ?? 0;
            $path = $pathOf[$titleOf[$row->toItemId] ?? 0] ?? '';
            if ($from === 0 || isset($isEmptied[$from]) || $path === '' || ($isLeft !== null && $isLeft($path))) {
                continue;
            }
            foreach ($walkedToTheEnd as $root) {
                if (PathNormalizer::isDescendantOrSelf($path, $root)) {
                    $waited[] = $row;
                    break;
                }
            }
        }

        return $this->owed->forget($waited);
    }

    /**
     * Those of the titles whose folder the scan leaves to a running run, which moves their files still.
     *
     * @param list<int> $titleIds
     * @param \Closure(string): bool $isLeft
     * @return Result<list<int>>
     */
    private function titlesLeft(array $titleIds, \Closure $isLeft): Result
    {
        $paths = $this->handovers->titlePaths(array_values(array_unique($titleIds)));

        return $paths->isFailure() ? $paths : Result::successWithArray(array_keys(array_filter($paths->getValue(), $isLeft)), '', LogLevel::Debug);
    }

    /**
     * The title each line the rows name is in, and the titles the rows name that are still there.
     *
     * @param list<OwedHandover> $rows
     * @return Result<array{lines: array<int, int>, titles: array<int, int>}> line id => title id, and title id => title id
     */
    private function titlesOf(array $rows): Result
    {
        $lines = $this->handovers->titlesOfItems(array_map(static fn(OwedHandover $row): int => $row->toItemId, $rows));
        $left = $lines->isFailure() ? $lines : $this->handovers->titlePaths(array_values(array_unique(array_map(static fn(OwedHandover $row): int => $row->fromTitleId, $rows))));
        if ($left->isFailure()) {
            return $left;
        }
        $titles = array_keys($left->getValue());

        return Result::successWithArray(['lines' => $lines->getValue(), 'titles' => array_combine($titles, $titles)], 'The titles of the relinks are read.', LogLevel::Debug);
    }

    /**
     * Hands the matches of each emptied title to the titles its files went to that the scan made.
     *
     * @param array<int, array<int, int>> $titleMoves The title files left => the title they joined => the files.
     * @param list<int> $emptiedIds The titles of `$titleMoves` that hold no live file.
     * @param array<int, string> $since Each new title => the start of the earliest scan that relinked a file to it.
     * @return Result<int> The new titles that took matches.
     */
    private function handOverTitleMoves(array $titleMoves, array $emptiedIds, array $since, string $now): Result
    {
        $targets = [];
        foreach ($emptiedIds as $sourceId) {
            foreach ($titleMoves[$sourceId] as $targetId => $files) {
                $targets[$targetId][$sourceId] = $files;
            }
        }
        $made = [];
        $bySince = [];
        foreach (array_keys($targets) as $targetId) {
            $bySince[$since[$targetId]][] = $targetId;
        }
        foreach ($bySince as $scanStartedAt => $targetIds) {
            $read = $this->handovers->titlesMadeSince($targetIds, (string) $scanStartedAt);
            if ($read->isFailure()) {
                return $read;
            }
            $made = [...$made, ...$read->getValue()];
        }
        sort($made);

        $handed = 0;
        foreach ($made as $targetId) {
            $sources = $targets[$targetId];
            // The emptied title that gave the most files is asked first, so its row wins.
            uksort($sources, static fn(int $a, int $b): int => [$sources[$b], $a] <=> [$sources[$a], $b]);
            // The choices it copies are Tabularr's change, which the Title History names.
            $carried = $this->transaction->run(fn(): Result => $this->history->record(TitleChangeCause::tabularr(), function () use ($targetId, $sources, $titleMoves, $now): Result {
                $tagIds = [];
                foreach (array_keys($sources) as $sourceId) {
                    $whole = count($titleMoves[$sourceId]) === 1
                        ? $this->handovers->wentWholeTo($sourceId, $targetId)
                        : Result::successWithBool(false);
                    if ($whole->isFailure()) {
                        return $whole;
                    }
                    $one = $this->carry($sourceId, $targetId, $whole->getValue() === true, $now);
                    if ($one->isFailure()) {
                        return $one;
                    }
                    $tagIds = [...$tagIds, ...$one->getValue()];
                }

                return $tagIds === []
                    ? Result::successWithInt(0)
                    : $this->tagChanges->applyInTransaction(array_map(
                        static fn(int $tagId): TitleTagChange => TitleTagChange::add($targetId, $tagId, TitleTagSource::tabularr()),
                        array_values(array_unique($tagIds)),
                    ));
            }));
            if ($carried === null) {
                return Result::databaseFailure('The transaction handing matches to title ' . $targetId . ' returned nothing.')
                    ->withCategory(LogCategory::forClass(self::class));
            }
            if ($carried->isFailure()) {
                return $carried;
            }
            $handed++;
            $this->logger->info(sprintf(
                'Title %d took the matches of title %s, which a relink of its files to new titles left with no file.',
                $targetId,
                implode(', ', array_keys($sources)),
            ), LogCategory::forClass(self::class));
        }

        return Result::successWithInt($handed);
    }

    /**
     * Copies one emptied title's matches onto one new title, where the new title holds none.
     *
     * @return Result<list<int>> The tags on for the emptied title and off for the new one, which it carries.
     */
    private function carry(int $sourceId, int $targetId, bool $wentWhole, string $now): Result
    {
        $steps = [
            fn(): Result => $this->folds->carryHiddenLinks($sourceId, $targetId),
            fn(): Result => $this->folds->carryRuleExclusions($sourceId, $targetId),
            fn(): Result => $this->folds->carryMetadataChoices($sourceId, $targetId),
            // A person's chosen TMDB or TheTVDB match and "not on the provider" name one work, as
            // the record does, so a title that took only some files takes the hidings and the
            // episode order alone.
            $wentWhole
                ? fn(): Result => $this->folds->carryProviderChoices($sourceId, $targetId)
                : fn(): Result => $this->folds->carryProviderChoicesButTheMatch($sourceId, $targetId),
            fn(): Result => $this->handovers->carryMediaManagerRows($sourceId, $targetId, $now),
        ];
        // A TMDB or TheTVDB record names one work, as a media server's row names one item, so it
        // goes only to a title that took every file. A collection's folder split into a title per
        // film leaves each film without it, and the provider searches each one.
        if ($wentWhole) {
            $steps[] = fn(): Result => $this->handovers->carryProviderRecords($sourceId, $targetId, $now);
            $steps[] = fn(): Result => $this->handovers->moveMediaServerRows($sourceId, $targetId, $now);
        }
        foreach ($steps as $step) {
            $done = $step();
            if ($done->isFailure()) {
                return $done;
            }
        }

        return $this->folds->tagsToCarry($sourceId, $targetId);
    }
}
