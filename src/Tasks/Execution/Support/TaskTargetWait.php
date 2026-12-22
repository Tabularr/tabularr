<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

use App\Core\Files\PathAnswerWait;
use App\Core\Logging\LogCategory;
use App\Core\Utils\PathNormalizer;
use App\Library\Access\LibraryPathGuard;

/**
 * Holds a task until the folders its targets live on answer, and puts the folder it waits for
 * on the task's line. {@see PathAnswerWait} does the waiting.
 *
 * It runs in the worker after the job is marked running and before the task first touches a
 * target, which is the task's own `validate()`. A task over a share that does not answer then
 * says so rather than sitting at "Worker started" inside a kernel call.
 *
 * It asks about the library folder or work folder holding each target rather than every
 * target, because one launch can name thousands of files on the same share. The first target
 * is asked about too, which covers a mount inside a library folder. A target that no
 * configured folder holds is asked about directly.
 */
final class TaskTargetWait
{
    private const string LOG_CATEGORY = self::class;

    public function __construct(
        private readonly PathAnswerWait   $wait,
        private readonly LibraryPathGuard $libraryPathGuard,
    ) {}

    /**
     * Returns once every folder the targets live on has answered, and returns whether it
     * had to wait.
     *
     * @param list<string> $targetPaths
     * @param \Closure(string): void $onMessage Receives the waiting line each time it reads differently.
     */
    public function await(array $targetPaths, \Closure $onMessage): bool
    {
        $folders = $this->foldersToAsk($targetPaths);
        if ($folders === []) {
            return false;
        }

        return $this->wait->await($folders, 'task', $onMessage, LogCategory::forClass(self::LOG_CATEGORY));
    }

    /**
     * The folders to ask about, in the order the targets first name them, then the first
     * target.
     *
     * @param list<string> $targetPaths
     * @return list<string>
     */
    public function foldersToAsk(array $targetPaths): array
    {
        return $this->foldersToAskOf(static function (\Closure $each) use ($targetPaths): void {
            foreach ($targetPaths as $target) {
                $each($target);
            }
        });
    }

    /**
     * The same folders for targets that are handed over one at a time, so a list as long as a move of
     * 200,000 files is never held whole to name the few folders it lives in.
     *
     * @param \Closure(\Closure(string): void): void $eachTarget Calls its argument once for each target, in order.
     * @return list<string>
     */
    public function foldersToAskOf(\Closure $eachTarget): array
    {
        $roots = null;
        $folders = [];
        $first = null;
        $eachTarget(function (string $target) use (&$roots, &$folders, &$first): void {
            $roots ??= $this->libraryPathGuard->configuredLibraryRoots(includeWorkFolders: true);
            $first ??= $target;
            $folders[$this->holdingRoot($target, $roots) ?? $target] = true;
        });
        if ($first === null) {
            return [];
        }
        $folders[$first] = true;

        return array_map('strval', array_keys($folders));
    }

    /**
     * The longest configured folder that holds `$target`, or null when none does.
     *
     * @param list<string> $roots
     */
    private function holdingRoot(string $target, array $roots): ?string
    {
        $best = null;
        foreach ($roots as $root) {
            if (PathNormalizer::isDescendantOrSelf($target, $root) && ($best === null || strlen($root) > strlen($best))) {
                $best = $root;
            }
        }

        return $best;
    }
}
