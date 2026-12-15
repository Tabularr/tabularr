<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;

/**
 * Keeps a file's item with the file when a task gives the file another season or episode. A rename
 * inside a title keeps the item, and without this the item would keep the old number too.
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
        $placed = $this->transaction->run(fn(): Result => $this->resolver->renumberItemTo($item->getValue(), $season, $episodes, DbClock::now()));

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
     * Points the file's item at the episodes the new name holds.
     *
     * @return Result<array{before: list<int>, after: list<int>}> The item's entries before and after, in order.
     */
    public function follow(int $mediaFileId, string $newPath): Result
    {
        $item = $this->itemOf($mediaFileId);
        if ($item->isFailure()) {
            return $item;
        }
        $itemId = $item->getValue();
        if ($itemId < 1) {
            return Result::databaseFailure('The renamed file has no item in the library.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $before = $this->identity->findEntryIdsForItem($itemId);
        if ($before->isFailure()) {
            return $before;
        }
        $after = $this->transaction->run(fn(): Result => $this->resolver->renumberItem($itemId, $newPath, DbClock::now()));
        if (!$after instanceof Result) {
            return Result::databaseFailure('The renamed file\'s item was not renumbered.')->withCategory(LogCategory::forClass(self::class));
        }

        return $after->isFailure() ? $after : Result::successWithArray(['before' => $before->getValue(), 'after' => $after->getValue()], 'Item renumbered.', LogLevel::Debug);
    }
}
