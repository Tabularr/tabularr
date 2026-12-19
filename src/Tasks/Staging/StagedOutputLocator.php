<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Files\DiskOps;
use App\Core\Files\LinkAtEnd;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;

/**
 * Finds a staged output on disk by its row id and its index in that row, for Play.
 *
 * A path never comes from the request. Only an entry the row itself names as a held temp
 * is served, and the archive entry of a split whose stopped install already sent the original
 * to the trash, as {@see SplitOriginalInTrash} finds it, which serves the copy at its trash
 * path while the original's own path holds nothing. Every other original plays through its own
 * `media_files` id.
 *
 * The app writes every output into the source's `.tmp` folder, which it makes itself. A link
 * found there, or a `.tmp` that is a link, is not the app's and is refused, wherever it points.
 * The path served is the output's real path, so the serve refuses a link swapped in after this
 * check.
 */
class StagedOutputLocator
{
    public function __construct(
        private readonly StagedOutputRepository $stagedOutputs,
        private readonly ResultHandler          $resultHandler,
        private readonly UnreachableRootGuard $rootGuard,
    ) {}

    /**
     * The output's real path, null when the row, the entry or the file is gone or is a link, or
     * false when the share that holds it gives no answer. A share is asked from a child.
     */
    public function playablePath(int $stagedId, int $index): string|false|null
    {
        $found = $this->stagedOutputs->find($stagedId)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return null;
        }
        $row = $found->getValue();
        $file = $row?->files[$index] ?? null;
        if ($row === null || $file === null) {
            return null;
        }
        $original = !$file->role->holdsTemp();
        if ($original && SplitOriginalInTrash::archiveIndexOf($row) !== $index) {
            return null;
        }
        $path = $original ? $file->finalPath : $file->tempPath;
        $folder = dirname($path);
        $questions = [
            [DiskOps::READABLE, $path],
            [UnreachableRootGuard::landingOp(), $path],
            [UnreachableRootGuard::landingOp(), $folder],
            [UnreachableRootGuard::landingOp(), dirname($folder)],
        ];
        if ($original) {
            // The copy in the trash plays only while the original's own path holds nothing.
            $questions[] = [DiskOps::IS_FILE, $row->sourcePath];
        }
        $answers = $this->rootGuard->ask($questions);
        if ($answers === []) {
            return false;
        }
        if ($original && ($answers[4] ?? null) !== false) {
            return null;
        }
        $realPath = $answers[1] ?? false;
        $realFolder = $answers[2] ?? false;
        if (
            ($answers[0] ?? false) !== true
            || !is_string($realPath) || $realPath === ''
            || LinkAtEnd::of($path, $realPath, $realFolder)
            || !is_string($realFolder) || LinkAtEnd::of($folder, $realFolder, $answers[3] ?? false)
        ) {
            return null;
        }

        return $realPath;
    }

    /**
     * The real path of the file that waits in the row at `$tempPath`, held to the checks
     * {@see playablePath()} holds an output to, so a file that waits in a Custom Folder outside
     * every library is read where the row itself says it waits. Null when no file of the row
     * waits at that path, and false when the share that holds it gives no answer.
     */
    public function waitingPath(int $stagedId, string $tempPath): string|false|null
    {
        $found = $this->stagedOutputs->find($stagedId)->log($this->resultHandler, __METHOD__);
        $row = $found->isSuccess() ? $found->getValue() : null;
        foreach ($row instanceof StagedOutput ? $row->files : [] as $index => $file) {
            if ($file->role->holdsTemp() && PathNormalizer::equalsOnDisk($file->tempPath, $tempPath)) {
                return $this->playablePath($stagedId, $index);
            }
        }

        return null;
    }
}
