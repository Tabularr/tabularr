<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

/**
 * What {@see KeptTitleFolderMove} did with one title folder: the path it moved to, the path a dry
 * run would move it to, or why it keeps its name, as a clause after "because".
 */
final readonly class KeptTitleFolderMoveResult
{
    private function __construct(
        public bool $moved,
        public string $newTitlePath,
        public string $keptReason,
        public bool $isUnfinished = false,
    ) {}

    public static function moved(string $newTitlePath): self
    {
        return new self(true, $newTitlePath, '');
    }

    public static function planned(string $newTitlePath): self
    {
        return new self(false, $newTitlePath, '');
    }

    public static function kept(string $reason): self
    {
        return new self(false, '', $reason);
    }

    /** The media manager took the request and had not finished the move when the run stopped waiting for it. */
    public static function unfinished(string $reason): self
    {
        return new self(false, '', $reason, true);
    }

    /** Whether the folder keeps its name, for {@see $keptReason}. */
    public function keepsName(): bool
    {
        return $this->keptReason !== '';
    }
}
