<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;

/**
 * Says why a rename that a stopped run asked Sonarr or Radarr for is still theirs to make.
 *
 * A run that is stopped while it waits for a rename leaves the command with the media manager, which
 * makes it whenever its queue comes to it. So before Tabularr finishes what the run left, it asks the
 * media manager of the title whether such a command is left, and leaves the files alone while one is.
 */
class UnfinishedManagerRenames
{
    public function __construct(
        private readonly TitlePathResolver        $titlePaths,
        private readonly MediaManagerPathContexts $pathContexts,
        private readonly MediaManagerTitles       $titles,
        private readonly MediaManagerFileRenamers $renamers,
        private readonly ResultHandler            $resultHandler,
    ) {}

    /**
     * Why the files of the title of `$path` wait, as it reads after "because", or null when no media
     * manager renames them any more: the title has none, it lists no such title, or it has no such
     * command left. One that does not answer may still rename them, so they wait for its answer.
     */
    public function whyWait(string $path): ?string
    {
        $titlePath = $this->titlePaths->getTitlePath($path);
        $context = $titlePath === '' ? null : $this->pathContexts->contextFor($titlePath);
        $renamer = $context === null ? null : $this->renamers->forType($context->type);
        if ($context === null || $renamer === null) {
            return null;
        }
        $title = $this->titles->resolveTitle($titlePath)->log($this->resultHandler, __METHOD__);
        if ($title->isNoOp() || $title->isInvalidArgumentFailure() || $title->getFailureReason() === MediaManagerNoItemReason::NotMatched) {
            return null;
        }
        $left = $title->isFailure() ? $title : $renamer->mayStillRename($title->getValue())->log($this->resultHandler, __METHOD__);
        if ($left->isFailure()) {
            return $context->displayName() . ' did not answer, and it may still rename the files';
        }

        return $left->getValue() === true ? $context->displayName() . ' has not finished the rename of the files yet' : null;
    }
}
