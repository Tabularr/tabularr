<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Core\Utils\RowCast;

/** One lock the app set, with what tells the text it was set on. */
final readonly class FieldLock
{
    public function __construct(
        public int $connectionId,
        public string $serverId,
        public string $showId,
        public string $remoteId,
        public LockItemKind $kind,
        public LockField $field,
        public string $textHash,
        public ?int $jobId,
        /** The row, 0 for one that was not read from the database. */
        public int $row = 0,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            RowCast::int($row['connection_id'] ?? null),
            RowCast::string($row['server_id'] ?? null),
            RowCast::string($row['show_remote_id'] ?? null),
            RowCast::string($row['remote_id'] ?? null),
            LockItemKind::from(RowCast::string($row['kind'] ?? null)),
            LockField::from(RowCast::string($row['field'] ?? null)),
            RowCast::string($row['text_hash'] ?? null),
            RowCast::nullableInt($row['job_id'] ?? null),
            RowCast::int($row['id'] ?? null),
        );
    }

    /** What tells one locked field of a server from another. */
    public function key(): string
    {
        return $this->remoteId . ' ' . $this->field->value;
    }

    /** Whether the item shows the text the app locked. A locked text only changes by a person or another app, whose lock it is then. */
    public function holds(LockItem $item): bool
    {
        return $item->textHash($this->field) === $this->textHash;
    }
}
