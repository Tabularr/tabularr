<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Utils\RowCast;
use App\Library\TitleTags\Sync\TagSyncPlanRow;

/**
 * A connection catalog row for Imported, Skipped or To review, or a Review connection whose
 * list could not load.
 *
 * `$state` is `imported`, `skipped`, `new`, `review` or `error`. A new or review row carries
 * the tag it would land on: `$resolution` says how the sync found it, and
 * `$resolutionConnectionName` names the connection whose link holds or held it.
 */
final readonly class TagViewRemoteRow
{
    /** @param array{field: string, operator: string, value: string|int}|null $filter */
    private function __construct(
        public int $connectionId,
        public string $connectionName,
        public string $connectionType,
        public string $state,
        public string $remoteKey,
        public string $remoteName,
        public int $titleCount,
        public ?int $mappingId,
        public ?int $tagId,
        public ?string $tagLabel,
        public ?int $groupId,
        public ?string $groupName,
        public ?string $direction,
        public ?string $skipReason,
        public ?int $filterNumber,
        public ?array $filter,
        public ?string $tagColor = null,
        public ?string $tagIcon = null,
        public ?string $resolution = null,
        public ?string $resolutionConnectionName = null,
        public bool $restoresTag = false,
        public bool $nameTaken = false,
        public ?string $skippedAt = null,
        public ?string $error = null,
        public ?string $tagKey = null,
    ) {}

    /** @param array<string, mixed> $row */
    public static function imported(array $row): self
    {
        return new self(
            RowCast::int($row['connection_id'] ?? null),
            RowCast::string($row['connection_name'] ?? null),
            RowCast::string($row['connection_type'] ?? null),
            'imported',
            RowCast::string($row['remote_key'] ?? null),
            RowCast::string($row['remote_name'] ?? null),
            RowCast::int($row['title_count'] ?? null),
            RowCast::int($row['mapping_id'] ?? null),
            RowCast::int($row['tag_id'] ?? null),
            RowCast::string($row['tag_label'] ?? null),
            RowCast::nullableInt($row['group_id'] ?? null),
            RowCast::nullableString($row['group_name'] ?? null),
            RowCast::string($row['direction'] ?? null),
            null,
            null,
            null,
            tagColor: RowCast::nullableString($row['tag_color'] ?? null),
            tagIcon: RowCast::nullableString($row['tag_icon'] ?? null),
            tagKey: RowCast::nullableString($row['tag_key'] ?? null),
        );
    }

    /**
     * A saved decision to leave one app tag out of future imports.
     *
     * @param array<string, mixed> $row
     */
    public static function unlinked(array $row): self
    {
        return new self(
            RowCast::int($row['connection_id'] ?? null),
            RowCast::string($row['connection_name'] ?? null),
            RowCast::string($row['connection_type'] ?? null),
            'skipped',
            RowCast::string($row['remote_key'] ?? null),
            RowCast::string($row['remote_name'] ?? null),
            RowCast::int($row['title_count'] ?? null),
            null,
            null,
            null,
            null,
            null,
            null,
            RowCast::string($row['skip_kind'] ?? null),
            null,
            null,
            skippedAt: RowCast::string($row['created_at'] ?? null),
        );
    }

    /**
     * A preview row retains the same skip reason, filter and landing as the sync engine.
     * `$tagColor` and `$tagIcon` are the existing tag's, for a row that lands on one.
     */
    public static function fromPlan(
        int $connectionId,
        string $connectionName,
        string $connectionType,
        TagSyncPlanRow $row,
        string $state,
        ?string $skippedAt = null,
        ?string $tagColor = null,
        ?string $tagIcon = null,
    ): self {
        $landsOnExistingTag = $row->tagId !== null;

        return new self(
            $connectionId,
            $connectionName,
            $connectionType,
            $state,
            $row->remoteKey,
            $row->remoteName,
            $row->titles,
            $row->mappingId,
            $row->tagId,
            $row->tagLabel,
            $row->groupId,
            $row->groupName,
            null,
            $row->skipReason?->value,
            $row->filterNumber,
            $row->filter?->toArray(),
            tagColor: $landsOnExistingTag ? $tagColor : $row->color,
            tagIcon: $landsOnExistingTag ? $tagIcon : $row->icon,
            resolution: $row->resolution?->resolution?->value,
            resolutionConnectionName: $row->resolution?->linkedConnectionName,
            restoresTag: $row->resolution?->restoresTag === true,
            nameTaken: $row->resolution?->nameTaken === true,
            skippedAt: $skippedAt,
        );
    }

    /** A Review connection whose plan failed, listed with the reason in place of its rows. */
    public static function failed(int $connectionId, string $connectionName, string $connectionType, string $message): self
    {
        return new self(
            $connectionId,
            $connectionName,
            $connectionType,
            'error',
            '',
            '',
            0,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            error: $message,
        );
    }

    /** Import and Restore bring a skipped row in by hand. A filtered row imports, a remembered skip restores. */
    public function skipAction(): ?string
    {
        return match ($this->skipReason) {
            'unlinked', 'skipped' => 'restore',
            'filter', 'no_filter_match', 'filter_failed' => 'import',
            default => null,
        };
    }
}
