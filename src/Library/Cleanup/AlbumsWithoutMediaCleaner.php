<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\AudioVideoExtensions;
use App\Library\Identity\MediaIdentityPurgeRepository;

/**
 * Lists the albums whose files never held audio or video, and removes the ones a person chose
 * through {@see LibraryDataPurger}, the path Purge Scanned Data takes.
 *
 * A music library makes no album of a cover or an `artist.nfo` alone, and these albums were
 * made before that rule. Their files stay on disk and in the library, and the next scan indexes
 * them without a title. The purge checks the chosen albums again inside its transaction, so an
 * album that gained a track after the list was read rolls the whole removal back.
 */
final readonly class AlbumsWithoutMediaCleaner
{
    /** What the purge answers when an album changed after the list was read. */
    public const string CHANGED = 'An album you chose holds audio or video now, or was removed. Open the list again.';

    public function __construct(
        private MediaIdentityPurgeRepository $repository,
        private AudioVideoExtensions $audioVideoExtensions,
        private LibraryDataPurger $purger,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * Every album that holds a live file and never held audio or video, with its files.
     *
     * @return Result<list<array{id: int, title: string, artist: string, title_path: string, files: list<string>}>>
     */
    public function albums(): Result
    {
        return $this->repository->listAlbumsWithoutMedia($this->audioVideoExtensions->extensions())->log($this->resultHandler, __METHOD__);
    }

    /**
     * Removes the chosen albums with their file records, or none of them when one is no longer
     * an album without audio or video.
     *
     * @param list<int> $titleIds
     * @return Result<array{
     *     files_deleted: int,
     *     mediainfo: int,
     *     mediamanager: int,
     *     mediaserver: int,
     *     events: int,
     *     last_run: int,
     *     job_files: int,
     *     items_deleted: int,
     *     entries_deleted: int,
     *     volumes_deleted: int,
     *     titles_deleted: int,
     *     people_deleted: int
     * }>
     */
    public function remove(array $titleIds): Result
    {
        $chosen = array_values(array_unique(array_filter($titleIds, static fn(int $id): bool => $id > 0)));
        if ($chosen === []) {
            return Result::invalidArgumentFailure('Choose an album to remove.', LogLevel::Notice)->withFailureReason(MessageAudience::Reader);
        }
        $stillListed = fn(): Result => $this->stillListed($chosen);
        $checked = $stillListed();
        if ($checked->isFailure()) {
            return $checked;
        }

        return $this->purger->purgeTitles($chosen, 'albums without audio or video', $stillListed);
    }

    /**
     * Whether every chosen album is still one without audio or video.
     *
     * @param list<int> $chosen
     * @return Result<bool>
     */
    private function stillListed(array $chosen): Result
    {
        $listed = $this->repository->listAlbumsWithoutMedia($this->audioVideoExtensions->extensions(), $chosen)->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return $listed;
        }
        if (count($listed->getValue()) !== count($chosen)) {
            return Result::invalidArgumentFailure(self::CHANGED, LogLevel::Notice)->withFailureReason(MessageAudience::Reader);
        }

        return Result::successWithBool(true, 'The chosen albums hold no audio or video.', LogLevel::Debug);
    }
}
