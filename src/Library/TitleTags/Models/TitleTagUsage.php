<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Models;

use App\Core\Utils\RowCast;

/** Catalog row combining a canonical tag with effective/provenance counts. */
final readonly class TitleTagUsage
{
    public TitleTag $tag;

    /**
     * The titles the tag is on for, and of them those whose last change was a person's, a rule's,
     * and a connection's.
     *
     * @param array<string, mixed> $tagRow
     */
    private function __construct(
        array $tagRow,
        public int $effectiveTitleCount,
        public int $personTitleCount,
        public int $ruleTitleCount,
        public int $connectionTitleCount,
    ) {
        $this->tag = TitleTag::fromRow($tagRow);
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            tagRow: $row,
            effectiveTitleCount: RowCast::int($row['effective_title_count'] ?? null),
            personTitleCount: RowCast::int($row['person_title_count'] ?? null),
            ruleTitleCount: RowCast::int($row['rule_title_count'] ?? null),
            connectionTitleCount: RowCast::int($row['connection_title_count'] ?? null),
        );
    }
}
