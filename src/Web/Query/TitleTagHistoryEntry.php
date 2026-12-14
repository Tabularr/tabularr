<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Utils\RowCast;
use App\Library\TitleTags\State\TitleTagSourceKind;

/** One change of a tag on a title, as the History section of Edit Title Tags lists it. */
final readonly class TitleTagHistoryEntry
{
    public function __construct(
        public string $tagLabel,
        public bool $added,
        public TitleTagSourceKind $sourceKind,
        public string $sourceName,
        public string $viaName,
        public ?int $conflictWith,
        public string $at,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            RowCast::string($row['label'] ?? null),
            RowCast::string($row['change_kind'] ?? null) === 'added',
            TitleTagSourceKind::tryFrom(RowCast::string($row['source_kind'] ?? null)) ?? TitleTagSourceKind::Tabularr,
            RowCast::string($row['source_name'] ?? null),
            RowCast::string($row['via_name'] ?? null),
            RowCast::nullableInt($row['conflict_with'] ?? null),
            RowCast::string($row['at'] ?? null),
        );
    }
}
