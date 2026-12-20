<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Cli\RunEnvironment;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Paths\TitlePathResolver;
use App\Library\TitleHistory\TitleChangeCause;

/**
 * Points a title whose folder was moved out of every library at the folder its files came back to.
 *
 * Moving a title folder points the title at the new folder, also where no library holds that
 * folder, because a library may be made of it later. When the files come back, a scan finds each
 * one's row again by its path and bytes, so the title comes back with the first of them. Without
 * this the title would name a folder that holds no file, and its poster would open that folder.
 * See docs/MEDIA_IDENTITY.md "A title that left every library comes back with its files".
 */
final readonly class ReturnedTitle
{
    public function __construct(
        private MediaIdentityRepository $repository,
        private TitlePathResolver       $titlePathResolver,
        private MediaWriteTransaction   $writeTransaction,
        private ResultHandler           $resultHandler,
        private LoggerInterface         $logger,
    ) {}

    /**
     * Has the title of `$mediaItemId` follow to `$titlePath`, the title folder a file of it is in now,
     * and says whether it did. A title whose own folder is in a library stays, because that folder
     * may hold files, and so does one whose new folder another title holds.
     */
    public function follow(int $mediaItemId, string $titlePath): bool
    {
        $item = $mediaItemId < 1 || $titlePath === '' ? null : $this->repository->findMediaItemById($mediaItemId)->log($this->resultHandler, __METHOD__);
        $titleId = $item?->isSuccess() === true ? RowCast::int($item->getValue()['media_title_id'] ?? 0) : 0;
        $title = $titleId < 1 ? null : $this->repository->findTitleById($titleId)->log($this->resultHandler, __METHOD__);
        $held = $title?->isSuccess() === true ? RowCast::string($title->getValue()['title_path'] ?? '') : '';
        if ($held === '' || $held === $titlePath || $this->titlePathResolver->getTitlePath($held) !== '') {
            return false;
        }
        $there = $this->repository->findTitleByPath($titlePath)->log($this->resultHandler, __METHOD__);
        if ($there->isFailure() || $there->getValue() !== null) {
            return false;
        }

        $moved = $this->writeTransaction->run(fn() => $this->repository->moveTitleToPath($titleId, $titlePath, DbClock::now(), TitleChangeCause::found(RunEnvironment::jobId())));
        if ($moved === null || $moved->log($this->resultHandler, __METHOD__)->isFailure()) {
            return false;
        }
        $this->logger->info(sprintf('Title %d came back to a library with its files: "%s" to "%s".', $titleId, LogText::path($held), LogText::path($titlePath)), LogCategory::forClass(self::class));

        return true;
    }
}
