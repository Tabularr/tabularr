<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;

/**
 * Keeps a file's line of versions with the file when a task or Sonarr gives the file another season
 * or episode: the line's links move to the new episodes, and the ones it leaves are kept in
 * `media_entry_item_spans`, so its History still lists the other files of the episodes it left.
 *
 * Which renames move a file is decided in {@see MediaItemIdentityResolver::takesOtherEpisodes()}, as
 * it is for a rename a library scan finds. Each file has a line of its own, so a second copy of the
 * episode keeps its line and its episode, see {@see MediaIdentityRepository::lineOf()}.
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
     * Puts the file on these episodes, for a file its media manager moved to other episodes, whose name
     * may keep the old numbers, or a file whose name gives the air date of an episode, see {@see putOn()}.
     *
     * @param non-empty-list<int> $episodes
     * @param list<int> $absoluteNumbers The absolute number of each episode, given to an episode that has none, or none.
     * @return Result<list<int>> The entries the file is on now.
     */
    public function place(int $mediaFileId, int $season, array $episodes, array $absoluteNumbers = []): Result
    {
        $item = $this->itemOf($mediaFileId);
        if ($item->isFailure()) {
            return $item;
        }
        if ($item->getValue() < 1) {
            return Result::databaseFailure('The moved file has no item in the library.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $placed = $this->transaction->run(function () use ($mediaFileId, $item, $season, $episodes, $absoluteNumbers): Result {
            $now = DbClock::now();
            $entries = $this->resolver->entriesNumbered($item->getValue(), $season, $episodes, $now, $absoluteNumbers);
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
     * The file's own line moves to them, which keeps the file and its earlier versions together, and
     * the lines of its side files take the same links. A file of the episodes on another line is a copy
     * and stays on its own line. The entries the file leaves stay, because identity is durable, and its
     * line keeps them in `media_entry_item_spans`.
     *
     * @param non-empty-list<int> $entryIds In the order of their numbers.
     * @return Result<list<int>> The entries the file was on.
     */
    public function putOn(int $mediaFileId, array $entryIds, string $now): Result
    {
        $itemRead = $this->itemOf($mediaFileId);
        if ($itemRead->isFailure()) {
            return $itemRead;
        }
        $held = $this->identity->findMediaItemById($itemRead->getValue());
        $before = $held->isFailure() ? $held : $this->identity->findEntryIdsForItem($itemRead->getValue());
        if ($before->isFailure()) {
            return $before;
        }
        $titleId = RowCast::int($held->getValue()['media_title_id'] ?? null);
        if ($titleId < 1) {
            return Result::databaseFailure('The moved file has no item in the library.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        if (array_diff($before->getValue(), $entryIds) === [] && array_diff($entryIds, $before->getValue()) === []) {
            return Result::successWithArray($before->getValue(), 'The file is on these episodes already.', LogLevel::Debug);
        }
        $line = $this->identity->lineOf(FilePlace::entries($titleId, $entryIds, max(1, RowCast::int($held->getValue()['part_number'] ?? null))), $now, $mediaFileId);

        return $line->isFailure() ? $line : Result::successWithArray($before->getValue(), 'The file is on these episodes.', LogLevel::Debug);
    }

    /**
     * Makes the file part `$part` of its episode, for a file a rename named as that part, as a library
     * scan does when a part arrives beside the others. Its line takes the part.
     *
     * @return Result<int> The line that holds the file after.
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
        $parted = $this->transaction->run(fn(): Result => $this->identity->lineTakesPart($item->getValue(), $part, [], DbClock::now()));

        return $parted instanceof Result ? $parted : Result::databaseFailure('The renamed part\'s item was not renumbered.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Takes the file's line to the episodes the new name holds, when the rename takes the file to other
     * episodes. A name that keeps its numbers, or that holds none, changes nothing. It is asked before
     * the library records the rename, so the file's row still holds the old name.
     *
     * @return Result<array{before: list<int>, after: list<int>}> The file's entries before and after, in order.
     */
    public function follow(int $mediaFileId, string $newPath): Result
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
            return Result::successWithArray(['before' => $before->getValue(), 'after' => $before->getValue()], 'The file stays on its episodes.', LogLevel::Debug);
        }
        $after = $this->transaction->run(fn(): Result => $this->resolver->renumberFile($mediaFileId, $itemId, $newPath, DbClock::now()));
        if (!$after instanceof Result) {
            return Result::databaseFailure('The renamed file\'s item was not renumbered.')->withCategory(LogCategory::forClass(self::class));
        }

        return $after->isFailure() ? $after : Result::successWithArray(['before' => $before->getValue(), 'after' => $after->getValue()], 'Item renumbered.', LogLevel::Debug);
    }
}
