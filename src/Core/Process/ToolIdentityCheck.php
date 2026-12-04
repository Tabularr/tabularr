<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * Whether the program found for a tool is that tool.
 *
 * {@see ToolAvailability} asks it once per tool and cache generation, after the file is found.
 * A program that runs and is something else counts as unavailable, so a task that needs the
 * tool is refused with this answer rather than reading every file wrong.
 */
interface ToolIdentityCheck
{
    /**
     * Why the program at `$path` is not `$tool`, as one sentence, or null when it is.
     */
    public function mismatch(ExternalTool $tool, string $path): ?string;
}
