<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Core\Utils\RowCast;
use App\MetadataProvider\Models\MetadataProviderMatchKind;
use App\MetadataProvider\Models\MetadataProviderTitleRow;

/** A title's fetched row at one metadata provider connection, with the size of its episode list. */
final readonly class MetadataChoiceProviderRow
{
    public function __construct(
        public string $service,
        public MetadataProviderTitleRow $row,
        public int $seasons,
        public int $episodes,
        public int $orders = 0,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            RowCast::string($row['service'] ?? null),
            MetadataProviderTitleRow::fromRow($row),
            RowCast::int($row['seasons'] ?? null),
            RowCast::int($row['episodes'] ?? null),
            RowCast::int($row['orders'] ?? null),
        );
    }

    /** Whether the row names the title, which a match by name nobody confirmed does not. */
    public function names(): bool
    {
        return $this->row->matchKind !== MetadataProviderMatchKind::Search;
    }
}
