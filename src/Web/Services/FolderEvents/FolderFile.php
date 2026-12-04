<?php

declare(strict_types=1);

namespace App\Web\Services\FolderEvents;

use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\Library\Extensions\FileTypeService;

/** One file row a folder's events read, live or ended. Both times are Unix seconds. */
final readonly class FolderFile
{
    /**
     * @param string $foundStamp when the row was made, as the database stores it
     * @param string $reason why the row ended, or empty for a live row
     */
    public function __construct(
        public int $id,
        public int $itemId,
        public string $itemKind,
        public string $path,
        public string $filename,
        public string $extension,
        public int $size,
        public ?string $edgeHash,
        public string $foundStamp,
        public int $foundAt,
        public ?int $endedAt,
        public string $reason,
    ) {}

    /**
     * @param array<array-key, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $foundStamp = RowCast::string($row['created_at'] ?? '');
        $ended = RowCast::string($row['deleted_at'] ?? '');

        return new self(
            id: RowCast::int($row['id'] ?? 0),
            itemId: RowCast::int($row['media_item_id'] ?? 0),
            itemKind: RowCast::string($row['item_kind'] ?? ''),
            path: RowCast::string($row['file_path'] ?? ''),
            filename: RowCast::string($row['filename'] ?? ''),
            extension: strtolower(RowCast::string($row['file_extension'] ?? '')),
            size: RowCast::int($row['file_size'] ?? 0),
            edgeHash: isset($row['edge_hash']) ? RowCast::string($row['edge_hash']) : null,
            foundStamp: $foundStamp,
            foundAt: DbClock::parse($foundStamp) ?? 0,
            endedAt: $ended === '' ? null : (DbClock::parse($ended) ?? 0),
            reason: $ended === '' ? '' : strtolower(trim(RowCast::string($row['deleted_reason'] ?? ''))),
        );
    }

    public function category(): string
    {
        return FileTypeService::getCategory($this->extension);
    }

    /** Whether the other row holds the same bytes, by its size and edge hash. */
    public function sameContentAs(self $other): bool
    {
        return $this->edgeHash !== null && $this->edgeHash === $other->edgeHash && $this->size === $other->size;
    }
}
