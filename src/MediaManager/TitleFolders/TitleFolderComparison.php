<?php

declare(strict_types=1);

namespace App\MediaManager\TitleFolders;

/**
 * How one title folder's name compares with the name its media manager suggests.
 *
 * `kinds` holds each difference once, the most serious first, and is empty when the names
 * match. `folderId` and `managerId` read as `tvdb-81189`, and are empty when there is none.
 */
final readonly class TitleFolderComparison
{
    /** @param list<TitleFolderDifference> $kinds */
    public function __construct(
        public string  $currentFolder,
        public ?string $suggestedFolder,
        public array   $kinds,
        public string  $idType = '',
        public string  $folderId = '',
        public string  $managerId = '',
        public ?string $replacementId = null,
    ) {}

    /** The comparison of a folder no Sonarr or Radarr connection holds. */
    public static function notManaged(string $currentFolder): self
    {
        return new self($currentFolder, null, [TitleFolderDifference::NotManaged]);
    }

    public function differs(): bool
    {
        return $this->kinds !== [];
    }

    public function mostSerious(): ?TitleFolderDifference
    {
        return $this->kinds[0] ?? null;
    }

    public function has(TitleFolderDifference $kind): bool
    {
        return in_array($kind, $this->kinds, true);
    }

    /** Whether any difference is about the id, which a kept name still reports. */
    public function hasIdKind(): bool
    {
        foreach ($this->kinds as $kind) {
            if ($kind->isIdKind()) {
                return true;
            }
        }

        return false;
    }

    /** The kinds' labels, the most serious first, as one comma-separated line. */
    public function labels(): string
    {
        return implode(', ', array_map(static fn(TitleFolderDifference $kind): string => $kind->label(), $this->kinds));
    }
}
