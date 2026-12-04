<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Utils\RowCast;
use App\Library\TitleTags\Models\TitleTag;

/** One link available on the edited title, including its local appearance and remote spellings. */
final readonly class TitleAppTagEditorLink
{
    /** @param list<string> $values */
    public function __construct(
        public int $id,
        public int $connectionId,
        public string $remoteKey,
        public string $remoteName,
        public string $direction,
        public bool $enabled,
        public TitleTag $tag,
        public array $values,
    ) {}

    /**
     * @param array<string, mixed> $row
     * @param list<string> $values
     */
    public static function fromRow(array $row, array $values): self
    {
        return new self(
            RowCast::int($row['mapping_id'] ?? null),
            RowCast::int($row['connection_id'] ?? null),
            RowCast::string($row['remote_key'] ?? null),
            RowCast::string($row['remote_name'] ?? null),
            RowCast::string($row['direction'] ?? null),
            RowCast::bool($row['enabled'] ?? null),
            TitleTag::fromRow($row),
            $values,
        );
    }

    public function pushes(): bool
    {
        return $this->enabled && $this->direction !== 'inbound';
    }
}
