<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Model\MediaKind;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;

/**
 * Keeps a file's item with the file when a task gives the file another season or episode. A rename
 * inside a title keeps the item, and without this the item would keep the old number too.
 *
 * Which renames move a file is decided in {@see MediaItemIdentityResolver::takesOtherEpisodes()}, as
 * it is for a rename a library scan finds. Another file on the same item, such as a second version
 * of the episode, keeps the item and its episode when only this file was renamed, and this file then
 * joins the item of its new episodes.
 */
readonly class RenumberedItems
{
    public function __construct(
        private MediaFileRepository $files,
        private MediaIdentityRepository $identity,
        private MediaItemIdentityResolver $resolver,
        private MediaWriteTransaction $transaction,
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
     * Points the file's item at these episodes, for a file its media manager moved to other
     * episodes, whose name may keep the old numbers.
     *
     * @param non-empty-list<int> $episodes
     * @return Result<list<int>> The item's entries now.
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
        $shared = $this->identity->itemHoldsOtherMedia($item->getValue(), $mediaFileId);
        if ($shared->isFailure()) {
            return $shared;
        }
        $placed = $this->transaction->run(fn(): Result => $shared->getValue()
            ? $this->joinEpisodes($mediaFileId, $item->getValue(), $season, $episodes, '')
            : $this->resolver->renumberItemTo($item->getValue(), $season, $episodes, DbClock::now()));

        return $placed instanceof Result ? $placed : Result::databaseFailure('The moved file\'s item was not renumbered.')->withCategory(LogCategory::forClass(self::class));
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
        $moved = $this->identity->moveFileToItem($mediaFileId, $itemId, $joined, false);

        return $moved->isFailure() ? $moved : $this->identity->findEntryIdsForItem($joined);
    }
}
