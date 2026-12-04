<?php

declare(strict_types=1);

namespace App\Library\Rename;

/**
 * The stem a filename template rendered to, or the reason that file is skipped.
 *
 * A skip is an expected outcome for a missing required token or a blocked field. It is
 * not a Result failure.
 */
final readonly class FilenameTemplateRender
{
    private function __construct(
        public ?string $stem,
        public ?string $skipReason,
    ) {}

    public static function stem(string $stem): self
    {
        return new self($stem, null);
    }

    public static function skip(string $reason): self
    {
        return new self(null, $reason);
    }

    public function isSkip(): bool
    {
        return $this->skipReason !== null;
    }
}
