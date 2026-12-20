<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The folder each title of a Title History dialog had at any row of the history, so a row about
 * another title names the folder that title had then rather than the one it has now.
 */
final readonly class TitleFolderTimeline
{
    /**
     * @param array<int, array{path: string, ...}> $titles Each title with its folder now, by id.
     * @param array<int, list<array{id: int, folder: string}>> $rows Each title's folder rows, oldest first: the row's id, and the folder it had until then.
     */
    public function __construct(
        private array $titles,
        private array $rows,
    ) {}

    /** The folder title `$titleId` had when row `$eventId` was written, or null for a title that was removed. */
    public function folderAt(int $titleId, int $eventId): ?string
    {
        $next = array_find($this->rows[$titleId] ?? [], static fn(array $row): bool => $row['id'] > $eventId);

        return $next['folder'] ?? ($this->titles[$titleId]['path'] ?? null);
    }
}
