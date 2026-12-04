<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Core\Utils\RowCast;

/** One `.plexmatch` the app wrote, as `plexmatch_files` holds it. Its lines name files below `$folder`. */
final readonly class PlexmatchRecord
{
    /** @param list<PlexmatchLine> $lines What it tells Plex, or told it before it was emptied. */
    public function __construct(
        public string $folder,
        /** Null once the title it was written for is purged. */
        public ?int $titleId,
        public PlexmatchState $state,
        public string $hash,
        public array $lines,
        public string $order,
        /** Whether Plex has not been seen to read it yet. */
        public bool $readOwed = false,
        public string $writtenAt = '',
    ) {}

    /**
     * The same file while its bytes are replaced, when it may be either one. A run that ends in
     * between leaves a file that is still the app's.
     *
     * @param string $before The hash of the bytes that are replaced, '' for none.
     */
    public function replacing(string $before): self
    {
        return clone($this, ['hash' => trim($this->hash . ' ' . $before), 'readOwed' => true]);
    }

    /** Whether the app wrote bytes with this hash. */
    public function wrote(string $hash): bool
    {
        return in_array($hash, explode(' ', $this->hash), true);
    }

    /** Whether the file is known to hold these lines. */
    public function isSettled(): bool
    {
        return !str_contains($this->hash, ' ');
    }

    /** Whether Plex may have read the file since, which moves the marks of its episodes. */
    public function owesRead(): bool
    {
        return $this->readOwed || $this->state === PlexmatchState::Emptied;
    }

    /** The same file, which Plex was seen to read. */
    public function read(): self
    {
        return clone($this, ['readOwed' => false]);
    }

    /** The same file, in another folder. */
    public function in(string $folder): self
    {
        return clone($this, ['folder' => $folder]);
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            RowCast::string($row['folder_path'] ?? null),
            RowCast::nullableInt($row['media_title_id'] ?? null),
            PlexmatchState::tryFrom(RowCast::string($row['state_kind'] ?? null)) ?? PlexmatchState::Written,
            RowCast::string($row['content_hash'] ?? null),
            PlexmatchLine::fromJson(RowCast::string($row['lines_json'] ?? null)),
            RowCast::string($row['episode_order'] ?? null),
            RowCast::int($row['read_owed'] ?? null) === 1,
            RowCast::string($row['written_at'] ?? null),
        );
    }
}
