<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\System\HeldFolderScans;
use App\Tasks\User\Rename\MediaManagerRenameLauncher;

/**
 * Stateless factory for {@see GroupCompletionTracker}.
 *
 * The tracker holds per-run mutable accounting state, so a fresh instance is built for
 * every batch run rather than shared as a singleton.
 */
class GroupCompletionTrackerFactory
{
    public function __construct(
        private readonly TitlePathResolver        $titlePathResolver,
        private readonly LibraryChangeBroadcaster $libraryChangeBroadcaster,
        private readonly RunOptions               $runOptions,
        private readonly MediaManagerRenameLauncher $renameLauncher,
        private readonly ResultHandler            $resultHandler,
        private readonly HeldFolderScans          $heldFolders,
    ) {}

    public function create(): GroupCompletionTracker
    {
        return new GroupCompletionTracker(
            $this->titlePathResolver,
            $this->libraryChangeBroadcaster,
            $this->runOptions,
            $this->renameLauncher,
            $this->resultHandler,
            $this->heldFolders,
        );
    }
}
