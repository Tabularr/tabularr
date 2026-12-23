<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Core\Database\Changes\RunEndCount;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\FolderGroupCountCacheRepository;
use App\Library\Libraries\LibraryRepository;
use App\Web\Models\MediaQueryState;
use App\Web\Services\WorkFolderScope;

/**
 * Counts the Folder view's default view again as a task run ends, see {@see RunEndCount}. The
 * default view is every library with no filter and no search, see
 * {@see MediaQueryState::folderViewDefault()}, and its count is kept in `cache_folder_counts`
 * under a stamp that every new file raises, so after a scan that added files the first page of the
 * view counted it again, which takes about 300 ms on a library of more than 500,000 files. The run that
 * wrote the files counts it instead and keeps it for every web worker.
 *
 * Only a view that a page counted before is counted, so a library whose owner never opens the
 * default Folder view costs one read. Every other view, such as a filtered one or one library,
 * keeps being counted by the page that opens it, because its key follows what a person chose.
 */
final class DefaultFolderViewCount implements RunEndCount
{
    public function __construct(
        private readonly FolderInterleavedPaginator $paginator,
        private readonly FolderGroupCountCacheRepository $counts,
        private readonly LibraryRepository $libraries,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
    ) {}

    public function countAfterRun(): void
    {
        $hidden = $this->libraries->listHiddenLibraryIds()->log($this->resultHandler, __METHOD__);
        if ($hidden->isFailure()) {
            return;
        }
        $state = MediaQueryState::folderViewDefault();
        WorkFolderScope::apply($state, $hidden->getValue());
        $kept = $this->counts->isKept($state->cacheKey())->log($this->resultHandler, __METHOD__);
        if ($kept->isFailure() || !$kept->getValue()) {
            return;
        }
        $counted = $this->paginator->countView($state, true)->log($this->resultHandler, __METHOD__);
        if ($counted->isSuccess()) {
            $totals = $counted->getValue();
            $this->logger->debug(sprintf(
                NameMark::fromStars('The default *Folder* view holds %s files in %s folders, read in %.2f ms as the run ends.'),
                CountFormatter::format($totals['files']),
                CountFormatter::format($totals['folders']),
                $totals['ms'],
            ), LogCategory::forClass(self::class));
        }
    }
}
