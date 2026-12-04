<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Core\Process\RuntimeProcessContext;

/**
 * The folder under the trash root that holds what one task or action moved there, named after
 * that task's class, as `{root}/SplitMultiEpisodeFile/{title}/…`.
 *
 * Every method of {@see TrashPathProvider} that builds a trash path takes one, so no caller can
 * build a path without saying whose it is, and the provider refuses one whose name is empty,
 * which is what {@see ofTheRun()} comes to outside a batch run. A file that a web request or a
 * system task moved would otherwise land at the top of the trash in a folder named after its
 * title, beside the task folders, where nobody can tell which task put it there.
 */
final readonly class TrashFolder
{
    private function __construct(public string $name, private bool $ofTheRun = false) {}

    /**
     * The folder of a task or action, from its class name, of which only the part after the last
     * backslash is kept, so `App\Tasks\User\Manage\SplitMultiEpisodeFile` names the folder
     * `SplitMultiEpisodeFile`.
     */
    public static function of(string $taskClass): self
    {
        $separator = strrpos($taskClass, '\\');

        return new self($separator === false ? $taskClass : substr($taskClass, $separator + 1));
    }

    /**
     * The folder of the batch run that calls, which a service that many tasks share passes, such
     * as the file installer. {@see TrashPathProvider} reads the name from the process when it
     * builds the path, where {@see \App\Tasks\Batch\Processors\BatchProcessor} named it after the
     * running task. Outside a batch run that name is empty, so the move is refused rather than
     * put at the top of the trash.
     */
    public static function ofTheRun(): self
    {
        return new self('', true);
    }

    /** This folder, with the run's own name when it is {@see ofTheRun()}. */
    public function inRun(RuntimeProcessContext $context): self
    {
        return $this->ofTheRun ? new self($context->getMainProcessName()) : $this;
    }

    /**
     * Whether the name can be a folder of the trash: it is not empty, and it holds only letters,
     * digits, underscores, and hyphens, so it can neither climb out of the trash root nor reach
     * into another task's folder.
     */
    public function isUsable(): bool
    {
        return preg_match('/^[A-Za-z0-9_-]+$/', $this->name) === 1;
    }
}
