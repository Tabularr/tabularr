<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Models;

use App\Core\Utils\RowCast;
use App\Library\TitleTags\State\TitleTagSourceKind;

/**
 * A tag that is on for a title, with its last change: who turned it on, the name of the rule or
 * the connection that did, the connection a person made the change in, and when.
 */
final readonly class EffectiveTitleTag
{
    private function __construct(
        public int $mediaTitleId,
        public TitleTag $tag,
        public TitleTagSourceKind $sourceKind,
        public string $sourceKey,
        public string $sourceName,
        public string $sourceType,
        public string $viaName,
        public string $viaType,
        public string $changedAt,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            mediaTitleId: RowCast::int($row['media_title_id'] ?? null),
            tag: TitleTag::fromRow($row),
            sourceKind: TitleTagSourceKind::tryFrom(RowCast::string($row['source_kind'] ?? null)) ?? TitleTagSourceKind::Tabularr,
            sourceKey: RowCast::string($row['source_key'] ?? null),
            sourceName: RowCast::string($row['source_name'] ?? null),
            sourceType: RowCast::string($row['source_type'] ?? null),
            viaName: RowCast::string($row['via_name'] ?? null),
            viaType: RowCast::string($row['via_type'] ?? null),
            changedAt: RowCast::string($row['changed_at'] ?? null),
        );
    }

    /** Whether a person here gave the tag last. */
    public function givenByAPerson(): bool
    {
        return $this->sourceKind === TitleTagSourceKind::Person;
    }

    /**
     * What turned the tag on, which the detail panel folds tags by: the type of a connection,
     * such as `plex`, `rule` for an Auto Tagging rule, and null for a tag a person or Tabularr
     * gave, which keeps a chip of its own.
     */
    public function automaticOrigin(): ?string
    {
        return match ($this->sourceKind) {
            TitleTagSourceKind::Connection => $this->sourceType !== '' ? $this->sourceType : null,
            TitleTagSourceKind::Rule => 'rule',
            default => null,
        };
    }
}
