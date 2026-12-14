<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Cleanup\LibraryDataPurger;
use App\Library\TitleTags\State\TitleTagChange;
use App\Library\TitleTags\State\TitleTagChanges;
use App\Library\TitleTags\State\TitleTagSource;

/**
 * Keeps one title of a pair Metadata Matches offers, once the user confirms it: the title whose
 * files went missing moves to the new folder, and the new title's files join its items.
 *
 * The kept title keeps its id, so its tags, matches, media manager and media server rows and
 * file history stay. It takes the new title's manual tags, hidden tag links, kept folder name
 * and the provider choices it lacks, which a person made and no sync brings back. Each file of
 * the new title moves onto the kept title's item for the same episode, track, part or extra,
 * found or created by the scan's rules, so each item's history runs from the missing version
 * to the new one, and processing is off on it when it was off on either of the two items. The
 * new title, left with no file, goes through {@see LibraryDataPurger::purgeFoldedTitle()} in the
 * same transaction. See docs/MEDIA_IDENTITY.md "A title copied then deleted is offered as a pair".
 */
class MovedTitleFold
{
    public function __construct(
        private readonly MediaTitleMovePairRepository $pairs,
        private readonly TitleFoldRepository      $folds,
        private readonly MediaIdentityRepository  $identity,
        private readonly LibraryDataPurger        $purger,
        private readonly TitleTagChanges          $tagChanges,
        private readonly LoggerInterface          $logger,
    ) {}

    /**
     * Folds an open pair into its kept title, and returns the pair as the transaction read it.
     *
     * The pair is read once before the transaction, for the title the purge removes, and again
     * inside it. A scan can move the new title while the fold waits for the write lock, so the
     * folder the kept title takes is the one the second read gives.
     *
     * @return Result<MediaTitleMovePair>
     */
    public function fold(int $pairId, string $now): Result
    {
        $offered = $this->openPair($pairId);
        if ($offered->isFailure()) {
            return $offered;
        }
        $pair = $offered->getValue();

        $purged = $this->purger->purgeFoldedTitle(
            $pair->newTitleId,
            function () use ($pairId, &$pair, $now): Result {
                $still = $this->openPair($pairId);
                if ($still->isFailure()) {
                    return $still;
                }
                $pair = $still->getValue();
                $moved = $this->moveFiles($pair, $now);

                return $moved->isFailure() ? $moved : $this->carryChoices($pair, $now);
            },
            function () use (&$pair, $now): Result {
                return $this->takeFolder($pair, $now);
            },
        );
        if ($purged->isFailure()) {
            return $purged;
        }

        $this->logger->info(sprintf(
            'Title %d moved from "%s" to "%s" and took the %d file(s) of title %d, which was removed.',
            $pair->titleId,
            LogText::path($pair->titlePath),
            LogText::path($pair->newTitlePath),
            $pair->newFiles,
            $pair->newTitleId,
        ), LogCategory::forClass(self::class));

        return Result::successWithObject($pair, 'Moved title pair folded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<MediaTitleMovePair> */
    private function openPair(int $pairId): Result
    {
        $found = $this->pairs->findOpen($pairId);
        if ($found->isFailure()) {
            return $found;
        }
        $pair = $found->getValue();
        if (!$pair instanceof MediaTitleMovePair) {
            return Result::invalidArgumentFailure(
                'This pair is no longer offered, because a file came back or a title changed. Reload the page.',
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject($pair, '', LogLevel::Debug);
    }

    /**
     * Moves each file version of the new title onto the kept title's matching item. The caller
     * reads the pair again inside the transaction first, so a scan that ran since the page was
     * drawn cannot fold a pair that stopped being open.
     *
     * @return Result<int> The items whose files moved.
     */
    private function moveFiles(MediaTitleMovePair $pair, string $now): Result
    {
        $items = $this->folds->findItemsWithFiles($pair->newTitleId);
        if ($items->isFailure()) {
            return $items;
        }
        foreach ($items->getValue() as $item) {
            $target = $this->counterpart($pair->titleId, $item, $now);
            if ($target->isFailure()) {
                return $target;
            }
            $moved = $this->folds->moveFiles($item['id'], $target->getValue());
            if ($moved->isFailure()) {
                return $moved;
            }
        }

        return Result::successWithInt(count($items->getValue()), '', LogLevel::Debug);
    }

    /**
     * Carries what a person chose on the new title to the kept title before the purge removes
     * it: its hidden tag links, the tag rules taken off it, its manual tags with the pushes they
     * owe, its kept folder name,
     * its provider choices, and its episode matches, where the kept title holds none. A tag a connection's sync put
     * there is read again by that sync. The hidden links come first, so no push is owed to one.
     *
     * @return Result<int> The choices carried.
     */
    private function carryChoices(MediaTitleMovePair $pair, string $now): Result
    {
        $hidden = $this->folds->carryHiddenLinks($pair->newTitleId, $pair->titleId);
        if ($hidden->isFailure()) {
            return $hidden;
        }
        $ruleExclusions = $this->folds->carryRuleExclusions($pair->newTitleId, $pair->titleId);
        if ($ruleExclusions->isFailure()) {
            return $ruleExclusions;
        }
        $keep = $this->folds->carryFolderChoice($pair->newTitleId, $pair->titleId);
        if ($keep->isFailure()) {
            return $keep;
        }
        $metadata = $this->folds->carryMetadataChoices($pair->newTitleId, $pair->titleId);
        if ($metadata->isFailure()) {
            return $metadata;
        }
        $tags = $this->folds->tagsToCarry($pair->newTitleId, $pair->titleId);
        if ($tags->isFailure()) {
            return $tags;
        }
        if ($tags->getValue() !== []) {
            $carried = $this->tagChanges->applyInTransaction(array_map(
                static fn(int $tagId): TitleTagChange => TitleTagChange::add($pair->titleId, $tagId, TitleTagSource::tabularr()),
                $tags->getValue(),
            ));
            if ($carried->isFailure()) {
                return $carried;
            }
        }

        $choices = $this->folds->carryProviderChoices($pair->newTitleId, $pair->titleId);
        if ($choices->isFailure()) {
            return $choices;
        }

        return $this->folds->carryEpisodeMatches($pair->newTitleId, $pair->titleId, $now);
    }

    /**
     * The kept title's item for what an item of the new title holds, found or created by the
     * rules a scan resolves a file with.
     *
     * @param array{id: int, kind: string, part: int, extraKey: ?string, entries: list<array{volume: ?int, entry: int}>} $item
     * @return Result<int>
     */
    private function counterpart(int $titleId, array $item, string $now): Result
    {
        if ($item['kind'] === MediaItemKind::TITLE) {
            return $this->identity->findOrCreateTitleItem($titleId, $item['part'], $now);
        }
        if ($item['kind'] === MediaItemKind::EXTRA && $item['extraKey'] !== null) {
            return $this->identity->findOrCreateExtraItem($titleId, $item['extraKey'], $now);
        }
        if ($item['kind'] === MediaItemKind::ENTRY && $item['entries'] !== []) {
            $entryIds = [];
            foreach ($item['entries'] as $entry) {
                $volumeId = $this->identity->findOrCreateMediaVolume($titleId, $entry['volume'], $now);
                $entryId = $volumeId < 1 ? null : $this->identity->findOrCreateMediaEntry($titleId, $volumeId, $entry['entry'], $now);
                if ($entryId === null || $entryId < 1) {
                    return Result::databaseFailure('Could not find or create entry ' . $entry['entry'] . ' on title ' . $titleId . '.')->withCategory(LogCategory::forClass(self::class));
                }
                $entryIds[] = $entryId;
            }

            return $this->identity->findOrCreateEntryItem($titleId, $entryIds, $item['part'], $now);
        }

        $created = $this->identity->createMediaItem($titleId, null, $now, $item['part']);

        return $created > 0
            ? Result::successWithInt($created)
            : Result::databaseFailure('Could not create an item on title ' . $titleId . '.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Points the kept title at the new folder, which the purge has just freed, and forgets its
     * other pairs, because it holds files again.
     *
     * @return Result<int>
     */
    private function takeFolder(MediaTitleMovePair $pair, string $now): Result
    {
        $moved = $this->identity->moveTitleToPath($pair->titleId, $pair->newTitlePath, $now);
        if ($moved->isFailure()) {
            return $moved;
        }
        if ($moved->getValue() !== 1) {
            return Result::databaseFailure('Title ' . $pair->titleId . ' did not move to "' . LogText::path($pair->newTitlePath) . '".')->withCategory(LogCategory::forClass(self::class));
        }

        return $this->pairs->forgetPairsOf($pair->titleId);
    }
}
