<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Model\MediaKind;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;
use App\MediaProcessing\Subtitles\Checks\SubtitleCheckRepository;

/**
 * Keeps a file's line of versions with the file when a task or Sonarr gives the file another season
 * or episode: the line's links move to the new episodes, and the ones it leaves are kept in
 * `media_entry_item_spans`, so its History still lists the other files of the episodes it left.
 *
 * Which renames move a file is decided in {@see MediaItemIdentityResolver::takesOtherEpisodes()}, as
 * it is for a rename a library scan finds. Each file has a line of its own, so a second copy of the
 * episode keeps its line and its episode. A line that another video still shares, as one written
 * before each file had its own, stays with that video, and the file moves to a new line of its own.
 */
readonly class RenumberedItems
{
    public function __construct(
        private MediaFileRepository $files,
        private MediaIdentityRepository $identity,
        private MediaItemIdentityResolver $resolver,
        private MediaWriteTransaction $transaction,
        private SubtitleCheckRepository $checks,
    ) {}

    /**
     * The item of a file, 0 where there is none. A file the database did not answer about is a
     * failure, because 0 would say the file has no item.
     *
     * @return Result<int>
     */
    public function itemOf(int $mediaFileId): Result
    {
        $read = $this->files->findFileById($mediaFileId);
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithInt($read->getValue()->mediaItemId ?? 0, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Puts the file on these episodes, for a file its media manager moved to other episodes, whose name
     * may keep the old numbers, see {@see putOn()}.
     *
     * @param non-empty-list<int> $episodes
     * @return Result<list<int>> The entries the file is on now.
     */
    public function place(int $mediaFileId, int $season, array $episodes): Result
    {
        $item = $this->itemOf($mediaFileId);
        if ($item->isFailure()) {
            return $item;
        }
        if ($item->getValue() < 1) {
            return Result::databaseFailure('The moved file has no item in the library.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $placed = $this->transaction->run(function () use ($mediaFileId, $item, $season, $episodes): Result {
            $now = DbClock::now();
            $entries = $this->resolver->entriesNumbered($item->getValue(), $season, $episodes, $now);
            if ($entries->isFailure()) {
                return $entries;
            }
            $put = $this->putOn($mediaFileId, $entries->getValue(), $now);

            return $put->isFailure() ? $put : $entries;
        });

        return $placed instanceof Result ? $placed : Result::databaseFailure('The moved file was not put on its episodes.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Puts one file on exactly these entries of its title, whatever its name says, inside the caller's
     * {@see MediaWriteTransaction}.
     *
     * The file's own line moves to them, which keeps the file, its earlier versions, and the side files
     * on its line together, unless another video or audio file is on that line, which stays where it is
     * while this file gets a new line of its own. A file of the episodes on another line is a copy and
     * stays on its own line. The entries the file leaves stay, because identity is durable, and its line
     * keeps them in `media_entry_item_spans`. A file that moves to a new line takes its earlier
     * versions at its path and the subtitle checks a person made on it along.
     *
     * @param non-empty-list<int> $entryIds In the order of their numbers.
     * @return Result<array{before: list<int>, from: int, to: int}> The entries the file was on, its item
     *     before, and its item now.
     */
    public function putOn(int $mediaFileId, array $entryIds, string $now): Result
    {
        $itemRead = $this->itemOf($mediaFileId);
        if ($itemRead->isFailure()) {
            return $itemRead;
        }
        $itemId = $itemRead->getValue();
        $held = $this->identity->findMediaItemById($itemId);
        if ($held->isFailure()) {
            return $held;
        }
        $before = $this->identity->findEntryIdsForItem($itemId);
        if ($before->isFailure()) {
            return $before;
        }
        $shared = $this->identity->itemHoldsOtherMedia($itemId, $mediaFileId);
        if ($shared->isFailure()) {
            return $shared;
        }
        $titleId = RowCast::int($held->getValue()['media_title_id'] ?? null);
        if ($titleId < 1) {
            return Result::databaseFailure('The moved file has no item in the library.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        if (array_diff($before->getValue(), $entryIds) === [] && array_diff($entryIds, $before->getValue()) === []) {
            return Result::successWithArray(['before' => $before->getValue(), 'from' => $itemId, 'to' => $itemId], 'The file is on these episodes already.', LogLevel::Debug);
        }
        $part = max(1, RowCast::int($held->getValue()['part_number'] ?? null));
        $target = $shared->getValue()
            ? $this->identity->newLineForEntries($titleId, $entryIds, $part, $now)
            : Result::successWithInt($itemId);
        if ($target->isFailure()) {
            return $target;
        }
        $to = $target->getValue();
        $moved = $to === $itemId
            ? $this->identity->replaceItemEntryLinks($itemId, $titleId, $entryIds, $now)
            : $this->joinItem($mediaFileId, $itemId, $to, RowCast::string($held->getValue()['kind'] ?? null) === MediaItemKind::DEDICATED);

        return $moved->isFailure() ? $moved : Result::successWithArray(['before' => $before->getValue(), 'from' => $itemId, 'to' => $to], 'The file is on these episodes.', LogLevel::Debug);
    }

    /** @return Result<int> */
    private function joinItem(int $mediaFileId, int $from, int $to, bool $withEveryEarlierVersion): Result
    {
        // The checks are copied first, because the trigger that takes a subtitle's row along moves its own check.
        $copied = $this->checks->copyOfVideo($mediaFileId, $from, $to);
        $moved = $copied->isFailure() ? $copied : $this->identity->moveFileToItem($mediaFileId, $from, $to, $withEveryEarlierVersion);

        return $moved->isFailure() || $withEveryEarlierVersion ? $moved : $this->identity->moveEarlierVersionsAtPath($mediaFileId, $from, $to);
    }

    /**
     * Makes the file's item part `$part` of its episode, for a file a rename named as that part, as
     * a library scan does when a part arrives beside the others. Where the episode already has an
     * item of that part, the file's rows move onto it.
     *
     * @return Result<int> The item that holds the file after.
     */
    public function asPart(int $mediaFileId, int $part): Result
    {
        $item = $this->itemOf($mediaFileId);
        if ($item->isFailure()) {
            return $item;
        }
        $title = $this->resolver->titleIdOfItem($item->getValue());
        if ($title->isFailure()) {
            return $title;
        }
        if ($title->getValue() < 1) {
            return Result::databaseFailure('The renamed part has no item in the library.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $parted = $this->transaction->run(fn(): Result => $this->identity->renumberEntryItem($title->getValue(), $item->getValue(), $part, DbClock::now()));

        return $parted instanceof Result ? $parted : Result::databaseFailure('The renamed part\'s item was not renumbered.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Points the file's item at the episodes the new name holds, when the rename takes the file to
     * other episodes. A name that keeps its numbers, or that holds none, changes nothing. It is
     * asked before the library records the rename, so the file's row still holds the old name.
     *
     * `$versionsFollow` says the run gives every version of the episode the same new number, as
     * Rename Files to Episode Order does, so the whole item goes with the first of them. A run that
     * stops between two versions then leaves both on the new number, and the next run renames the rest.
     *
     * @return Result<array{before: list<int>, after: list<int>, shared: bool}> The file's entries before and
     *     after, in order, and whether another file stays on the ones before.
     */
    public function follow(int $mediaFileId, string $newPath, bool $versionsFollow = false): Result
    {
        $read = $this->files->findFileById($mediaFileId);
        if ($read->isFailure()) {
            return $read;
        }
        $file = $read->getValue();
        $itemId = $file->mediaItemId ?? 0;
        if ($file === null || $itemId < 1) {
            return Result::databaseFailure('The renamed file has no item in the library.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $before = $this->identity->findEntryIdsForItem($itemId);
        if ($before->isFailure()) {
            return $before;
        }
        $moves = $this->resolver->takesOtherEpisodes($itemId, $file->filePath, $newPath);
        if ($moves->isFailure()) {
            return $moves;
        }
        if (!$moves->getValue()) {
            return Result::successWithArray(['before' => $before->getValue(), 'after' => $before->getValue(), 'shared' => false], 'The file stays on its episodes.', LogLevel::Debug);
        }
        $shared = $versionsFollow ? Result::successWithBool(false, '', LogLevel::Debug) : $this->identity->itemHoldsOtherMedia($itemId, $mediaFileId);
        if ($shared->isFailure()) {
            return $shared;
        }
        [, $season, $episodes] = $this->resolver->parseFileEntries($newPath);
        $after = $this->transaction->run(fn(): Result => $shared->getValue() && $season !== null && $episodes !== []
            ? $this->joinEpisodes($mediaFileId, $itemId, $season, $episodes, $newPath)
            : $this->resolver->renumberItem($itemId, $newPath, DbClock::now()));
        if (!$after instanceof Result) {
            return Result::databaseFailure('The renamed file\'s item was not renumbered.')->withCategory(LogCategory::forClass(self::class));
        }

        return $after->isFailure() ? $after : Result::successWithArray(['before' => $before->getValue(), 'after' => $after->getValue(), 'shared' => $shared->getValue()], 'Item renumbered.', LogLevel::Debug);
    }

    /**
     * Moves one file off an item it shares with another onto the item of these episodes, which is
     * found or created as a library scan finds it.
     *
     * @param non-empty-list<int> $episodes
     * @return Result<list<int>> The entries of the item the file is on now.
     */
    private function joinEpisodes(int $mediaFileId, int $itemId, int $season, array $episodes, string $newPath): Result
    {
        $title = $this->resolver->titleIdOfItem($itemId);
        if ($title->isFailure()) {
            return $title;
        }
        $joined = $this->resolver->resolveItemIdForEntries($title->getValue(), MediaKind::Series, $season, $episodes, DbClock::now(), filePath: $newPath);
        if ($joined < 1) {
            return Result::databaseFailure('The episodes the file moved to could not be stored.')->withCategory(LogCategory::forClass(self::class));
        }
        $moved = $this->joinItem($mediaFileId, $itemId, $joined, false);

        return $moved->isFailure() ? $moved : $this->identity->findEntryIdsForItem($joined);
    }
}
