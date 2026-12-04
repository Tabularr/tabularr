<?php

declare(strict_types=1);

namespace App\Web\Services\FolderEvents;

/** The folder whose events are read: a title's folder, or one season's under it. */
final readonly class FolderEventScope
{
    public function __construct(
        public int $titleId,
        public string $titlePath,
        public string $path,
        public bool $isMovie,
    ) {}

    /** Whether a path lies in the folder. The title's own folder holds every file of the title. */
    public function holds(string $path): bool
    {
        return $this->path === $this->titlePath || str_starts_with($path, $this->path . '/');
    }
}
