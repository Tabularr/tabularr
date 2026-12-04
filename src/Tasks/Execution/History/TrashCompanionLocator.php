<?php

declare(strict_types=1);

namespace App\Tasks\Execution\History;

use App\Core\Files\DiskOps;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Cleanup\TrashLocations;
use App\Library\Files\TrashCopy;
use App\Library\Files\TrashCopyRepository;

/**
 * Finds a backup copy on disk by its `task_trash_copies` id, for the task monitor's preview.
 *
 * A path never comes from the request. The path is the one the run recorded, and
 * {@see TrashLocations::resolveEntry()} serves it only when it sits inside a recognized trash
 * root, so neither a crafted id nor a hand-edited row can reach another file.
 */
class TrashCompanionLocator
{
    public function __construct(
        private readonly TrashCopyRepository $copies,
        private readonly TrashLocations      $locations,
        private readonly UnreachableRootGuard $rootGuard,
    ) {}

    /**
     * The copy's readable path, '' when the row or the file is gone, or a failure when the
     * row could not be read. A copy on a share that gives no answer is a file system failure,
     * because the share is asked from a child first and nothing waits on it.
     *
     * @return Result<string>
     */
    public function path(int $copyId): Result
    {
        if ($copyId < 1) {
            return Result::successWithString('', '', LogLevel::Debug);
        }
        $found = $this->copies->find($copyId);
        if ($found->isFailure()) {
            return $found;
        }
        $copy = $found->getValue();
        $recorded = $copy instanceof TrashCopy ? $this->locations->recordedPath($copy->trashPath) : null;
        if ($recorded !== null && $this->rootGuard->answer(DiskOps::STAT, $recorded) === null) {
            return Result::fileSystemFailure('The drive that holds trash copy ' . $copyId . ' is not answering.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString(
            $copy instanceof TrashCopy ? ($this->locations->resolveEntry($copy->trashPath) ?? '') : '',
            '',
            LogLevel::Debug,
        );
    }
}
