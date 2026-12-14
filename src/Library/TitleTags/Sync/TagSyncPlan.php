<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;

/**
 * What one sync of one connection does, row by row, before anything is written.
 *
 * `$catalogIndexed` is false while the connection's catalog holds no tag, and such a plan
 * judges no link as deleted, because an empty catalog is a refresh that has not run.
 */
final readonly class TagSyncPlan
{
    /** @param list<TagSyncPlanRow> $rows */
    private function __construct(
        public TagSyncConnection $connection,
        public TagSyncSettings $settings,
        public bool $catalogIndexed,
        public array $rows,
    ) {}

    /** @param list<TagSyncPlanRow> $rows */
    public static function of(TagSyncConnection $connection, TagSyncSettings $settings, bool $catalogIndexed, array $rows): self
    {
        return new self($connection, $settings, $catalogIndexed, $rows);
    }

    /** @return list<TagSyncPlanRow> */
    public function rowsOf(TagSyncRowKind $kind): array
    {
        return array_values(array_filter($this->rows, static fn(TagSyncPlanRow $row): bool => $row->kind === $kind));
    }

    /**
     * The words that follow "N deleted in the app" when some of those tags were archived
     * rather than deleted, such as "1 of them archived because the tag is still used".
     */
    public static function archivedInUseClause(int $archived): string
    {
        return sprintf(
            '%s of them archived because the %s %s still used',
            CountFormatter::format($archived),
            CountFormatter::noun($archived, 'tag', 'tags'),
            $archived === 1 ? 'is' : 'are',
        );
    }

    /**
     * The preview's tiles: tags created, tags linked by name, remote tags skipped, remote tags
     * waiting for review, links renamed, links whose remote tag was deleted, and the titles
     * the imported remote tags carry. `archived_in_use` counts the deleted ones whose tag is
     * archived rather than deleted because it is still used.
     *
     * @return array{created: int, linked: int, skipped: int, review: int, renamed: int, remote_deleted: int, archived_in_use: int, titles: int}
     */
    public function counts(): array
    {
        $counts = ['created' => 0, 'linked' => 0, 'skipped' => 0, 'review' => 0, 'renamed' => 0, 'remote_deleted' => 0, 'archived_in_use' => 0, 'titles' => 0];
        foreach ($this->rows as $row) {
            match ($row->kind) {
                TagSyncRowKind::Import => $row->resolution?->resolution === TagSyncResolution::Created
                    ? $counts['created']++
                    : $counts['linked']++,
                TagSyncRowKind::Review => $counts['review']++,
                TagSyncRowKind::Skip => $counts['skipped']++,
                TagSyncRowKind::Rename => $counts['renamed']++,
                TagSyncRowKind::RemoteDeleted => $counts['remote_deleted']++,
            };
            if ($row->kind === TagSyncRowKind::Import) {
                $counts['titles'] += $row->titles;
            }
            if ($row->deleteOutcome === TagRemoteDeleteOutcome::ArchiveInsteadOfDelete) {
                $counts['archived_in_use']++;
            }
        }

        return $counts;
    }

    /** @return list<array<string, scalar|null>> */
    public function toArray(): array
    {
        return array_map(static fn(TagSyncPlanRow $row): array => $row->toArray(), $this->rows);
    }

    /**
     * A hash of the rows, which the preview posts back with its confirm so the apply can
     * refuse a plan that changed since the user read it.
     */
    public function fingerprint(): string
    {
        $rows = $this->toArray();
        return hash('sha256', (Json::encodeValue($rows) ?? serialize($rows)));
    }
}
