<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Utils\RowCast;
use App\Library\TitleTags\Models\TitleTag;

/** A local tag and the columns shown in its selected view. */
final readonly class TagViewTagRow
{
    public TitleTag $tag;
    public ?string $groupName;
    public ?string $archiveConnectionName;
    public ?string $archiveConnectionType;
    public int $titleCount;
    public int $manualAssignmentCount;
    public int $ruleAssignmentCount;
    /** @var list<TagViewLink> */
    public array $links;

    /**
     * @param array<string, mixed> $row
     * @param list<TagViewLink> $links
     */
    private function __construct(array $row, array $links)
    {
        $this->tag = TitleTag::fromRow($row);
        $this->groupName = RowCast::nullableString($row['group_name'] ?? null);
        $this->archiveConnectionName = RowCast::nullableString($row['archive_connection_name'] ?? null);
        $this->archiveConnectionType = RowCast::nullableString($row['archive_connection_type'] ?? null);
        $this->titleCount = RowCast::int($row['title_count'] ?? null);
        $this->manualAssignmentCount = RowCast::int($row['manual_assignment_count'] ?? null);
        $this->ruleAssignmentCount = RowCast::int($row['rule_assignment_count'] ?? null);
        $this->links = $links;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<TagViewLink> $links
     */
    public static function fromRow(array $row, array $links): self
    {
        return new self($row, $links);
    }
}
