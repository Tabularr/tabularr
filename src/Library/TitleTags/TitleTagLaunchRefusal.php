<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Core\Utils\PathNormalizer;

/** A launch target a safety policy protects, with the policy. */
final readonly class TitleTagLaunchRefusal
{
    public function __construct(
        public TitleTagProtection $protection,
        public string $target,
    ) {}

    /** The name of the file or folder the launch named. */
    public function targetName(): string
    {
        return PathNormalizer::baseName($this->target);
    }

    /** Why the task cannot run, for a launch that has no job yet. */
    public function message(string $taskLabel): string
    {
        return sprintf(
            '%s cannot run: the safety policy "%s" protects %s.',
            $taskLabel,
            $this->protection->policyName,
            $this->targetName(),
        );
    }
}
