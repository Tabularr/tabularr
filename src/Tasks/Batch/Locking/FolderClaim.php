<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Locking;

/**
 * The answer to a claim of a folder and every file below it, which {@see FileMutationClaim::acquireFolder()} gives.
 */
final readonly class FolderClaim
{
    /** @param list<string> $held The folder and the files the run holds. */
    private function __construct(
        public array $held,
        /** The file another run still had in work when the time to wait was over, or '' when the folder is held. */
        public string $inWork,
        public int $waitedSeconds,
    ) {}

    /** @param list<string> $held */
    public static function held(array $held): self
    {
        return new self($held, '', 0);
    }

    public static function keptBy(string $inWork, int $waitedSeconds): self
    {
        return new self([], $inWork, $waitedSeconds);
    }

    /** Whether the run may move the folder. */
    public function isHeld(): bool
    {
        return $this->inWork === '';
    }
}
