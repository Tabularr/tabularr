<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Models;

use App\Core\Utils\RowCast;

/** Catalog row combining a canonical tag with effective/provenance counts. */
final readonly class TitleTagUsage
{
    public TitleTag $tag;
    public int $effectiveTitleCount;
    public int $manualAssignmentCount;
    public int $ruleAssignmentCount;
    public int $integrationAssignmentCount;

    /** @param array<string, mixed> $tagRow */
    private function __construct(
        array $tagRow,
        int $effectiveTitleCount,
        int $manualAssignmentCount,
        int $ruleAssignmentCount,
        int $integrationAssignmentCount,
    ) {
        $this->tag = TitleTag::fromRow($tagRow);
        $this->effectiveTitleCount = $effectiveTitleCount;
        $this->manualAssignmentCount = $manualAssignmentCount;
        $this->ruleAssignmentCount = $ruleAssignmentCount;
        $this->integrationAssignmentCount = $integrationAssignmentCount;
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            tagRow                    : $row,
            effectiveTitleCount       : RowCast::int($row['effective_title_count'] ?? null),
            manualAssignmentCount     : RowCast::int($row['manual_assignment_count'] ?? null),
            ruleAssignmentCount       : RowCast::int($row['rule_assignment_count'] ?? null),
            integrationAssignmentCount: RowCast::int($row['integration_assignment_count'] ?? null),
        );
    }
}
