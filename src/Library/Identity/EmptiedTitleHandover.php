<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Remote\TitleTagPushEnqueuer;

/**
 * Hands a title's matches to the new titles that took its files, once a scan has left it with no
 * file. A library added inside a removed library's folder at another title depth does that: an
 * artist folder that was one title becomes an album title per album folder, every file row stays,
 * and the scan relinks each file to its new title.
 *
 * Each new title takes, where it holds none of its own, the emptied title's media manager rows
 * (its Sonarr, Radarr, or Lidarr match), its TMDB and TheTVDB records, its provider choices, its
 * metadata choices, its manual tags with the pushes they owe, its hidden tag links, and the tag
 * rules taken off it. A media server keys its row by the item it holds, so that row moves rather
 * than copies, and only when every file of the emptied title went to one new title. A tag a
 * connection's sync put on the emptied title is read again by that sync.
 *
 * Only a title the scan made takes anything, so a title that already had its own matches keeps
 * them, and a new title that took files from several emptied titles takes from the one that gave
 * it the most files first. Nothing is deleted: the emptied title keeps its rows and stays for the
 * usual offer to purge it. The scan runs this after its identity pass and before its connections
 * read, so a source that answers about a new title replaces the copy with its own answer. See
 * docs/MEDIA_IDENTITY.md "A title emptied by a new title depth hands its matches on".
 */
class EmptiedTitleHandover
{
    public function __construct(
        private readonly TitleHandoverRepository $handovers,
        private readonly TitleFoldRepository     $folds,
        private readonly MediaWriteTransaction   $transaction,
        private readonly TitleTagPushEnqueuer    $tagPushes,
        private readonly LoggerInterface         $logger,
    ) {}

    /**
     * Hands over the matches of each title the scan's relinks left with no file.
     *
     * @param array<int, array<int, int>> $itemMoves The item a relink took files from => the item it put them on => the files.
     * @param string $since When the scan started, so a title made at or after it is one the scan made.
     * @return Result<int> The new titles that took matches.
     */
    public function handOver(array $itemMoves, string $since, string $now): Result
    {
        if ($itemMoves === []) {
            return Result::successWithInt(0, 'No title was emptied by a relink.', LogLevel::Debug);
        }
        $moves = $this->titleMoves($itemMoves);
        if ($moves->isFailure()) {
            return $moves;
        }
        $titleMoves = $moves->getValue();
        if ($titleMoves === []) {
            return Result::successWithInt(0, 'No relink moved a file to another title.', LogLevel::Debug);
        }

        $emptied = $this->handovers->titlesWithoutLiveFiles(array_keys($titleMoves));
        if ($emptied->isFailure()) {
            return $emptied;
        }
        $targets = [];
        foreach ($emptied->getValue() as $sourceId) {
            foreach ($titleMoves[$sourceId] as $targetId => $files) {
                $targets[$targetId][$sourceId] = $files;
            }
        }
        $made = $this->handovers->titlesMadeSince(array_keys($targets), $since);
        if ($made->isFailure()) {
            return $made;
        }

        $handed = 0;
        foreach ($made->getValue() as $targetId) {
            $sources = $targets[$targetId];
            // The emptied title that gave the most files is asked first, so its row wins.
            uksort($sources, static fn(int $a, int $b): int => [$sources[$b], $a] <=> [$sources[$a], $b]);
            $carried = $this->transaction->run(function () use ($targetId, $sources, $titleMoves, $now): Result {
                $tagIds = [];
                foreach (array_keys($sources) as $sourceId) {
                    $one = $this->carry($sourceId, $targetId, count($titleMoves[$sourceId]) === 1, $now);
                    if ($one->isFailure()) {
                        return $one;
                    }
                    $tagIds = [...$tagIds, ...$one->getValue()];
                }

                return $tagIds === []
                    ? Result::successWithInt(0)
                    : $this->tagPushes->enqueueForTitles([$targetId], array_values(array_unique($tagIds)));
            });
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

        return Result::successWithInt($handed, sprintf('%d new title(s) took the matches of an emptied title.', $handed), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The relinks by title: the title files left => the title they joined => the files.
     *
     * @param array<int, array<int, int>> $itemMoves
     * @return Result<array<int, array<int, int>>>
     */
    private function titleMoves(array $itemMoves): Result
    {
        $itemIds = [];
        foreach ($itemMoves as $fromItem => $toItems) {
            $itemIds[] = $fromItem;
            foreach (array_keys($toItems) as $toItem) {
                $itemIds[] = $toItem;
            }
        }
        $read = $this->handovers->titlesOfItems($itemIds);
        if ($read->isFailure()) {
            return $read;
        }
        $titles = $read->getValue();

        $moves = [];
        foreach ($itemMoves as $fromItem => $toItems) {
            $from = $titles[$fromItem] ?? 0;
            foreach ($toItems as $toItem => $files) {
                $to = $titles[$toItem] ?? 0;
                if ($from > 0 && $to > 0 && $from !== $to) {
                    $moves[$from][$to] = ($moves[$from][$to] ?? 0) + $files;
                }
            }
        }

        return Result::successWithArray($moves);
    }

    /**
     * Copies one emptied title's matches onto one new title, where the new title holds none.
     *
     * @return Result<list<int>> The manual tags carried, which owe pushes.
     */
    private function carry(int $sourceId, int $targetId, bool $wentToOneTitle, string $now): Result
    {
        $steps = [
            fn(): Result => $this->folds->carryHiddenLinks($sourceId, $targetId),
            fn(): Result => $this->folds->carryRuleExclusions($sourceId, $targetId),
            fn(): Result => $this->folds->carryMetadataChoices($sourceId, $targetId),
            fn(): Result => $this->folds->carryProviderChoices($sourceId, $targetId),
            fn(): Result => $this->handovers->carryMediaManagerRows($sourceId, $targetId, $now),
            fn(): Result => $this->handovers->carryProviderRecords($sourceId, $targetId, $now),
        ];
        if ($wentToOneTitle) {
            $steps[] = fn(): Result => $this->handovers->moveMediaServerRows($sourceId, $targetId, $now);
        }
        foreach ($steps as $step) {
            $done = $step();
            if ($done->isFailure()) {
                return $done;
            }
        }

        return $this->folds->carryManualTags($sourceId, $targetId, $now);
    }
}
