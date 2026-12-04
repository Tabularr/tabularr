<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\IdentityDelete;

use App\Core\Database\SqliteConnection;
use App\Library\Identity\MediaIdentityPurgeRepository;

/**
 * Flagged: a scan-time cleanup path deletes identity because the files went away.
 * This is the exact shape of the bug that shipped as
 * `deleteOrphanedMediaTitlesInScope()`. Housekeeping that quietly purges the chain a
 * returning file would have reconnected to.
 */
final class ScanCleanupPurgingIdentity
{
    public function __construct(
        private readonly MediaIdentityPurgeRepository $identity,
    ) {
    }

    /**
     * @param int[] $itemIds
     * @param int[] $titleIds
     */
    public function afterScan(array $itemIds, array $titleIds): void
    {
        $this->identity->deleteOrphanedMediaItems($itemIds)->log();
        $this->identity->deleteOrphanedMediaTitles($titleIds)->log();
    }
}

/**
 * NOT flagged: the sanctioned purge path, allowlisted on the rule. Standing in here for
 * the real `App\Library\Cleanup\LibraryDataPurger`, which the fixture must not
 * redeclare.
 */
final class SanctionedPurger
{
    public function __construct(
        private readonly MediaIdentityPurgeRepository $identity,
    ) {
    }

    /** @param int[] $itemIds */
    public function purgeByPath(array $itemIds): void
    {
        $this->identity->deleteOrphanedMediaItems($itemIds)->log();
    }
}

/**
 * Flagged: raw SQL that never touches the repository at all. This is the likelier shape. 
 * the person writing it is not thinking about identity, they are tidying rows their own
 * feature created. And fencing only the method names would let it straight through.
 */
final class RepositoryDeletingIdentityDirectly
{
    public function __construct(
        private readonly SqliteConnection $db,
    ) {
    }

    /** @param list<int> $ids */
    public function tidy(array $ids): void
    {
        $this->db->exec('DELETE FROM media_titles WHERE id = 1');
        $this->db->exec('DELETE FROM "media_items" WHERE media_title_id = 1');

        // Interpolated, which is how every real one in this repository is written: a
        // copy-paste of one must not evade the check.
        $placeholders = implode(',', array_fill(0, \count($ids), '?'));
        $this->db->prepare("DELETE FROM media_entry_items WHERE media_item_id IN ({$placeholders})");
    }
}

/**
 * NOT flagged: neither statement targets an identity table. `media_files` is deliberately
 * absent from the fenced list. Soft-deleting and purging FILE rows is ordinary work, and
 * keeping `media_item_id` on them is exactly what makes a returning file reconnect.
 * `media_file_events` is a side table, not identity.
 */
final class RepositoryDeletingNonIdentityRows
{
    public function __construct(
        private readonly SqliteConnection $db,
    ) {
    }

    public function tidy(): void
    {
        $this->db->exec('DELETE FROM media_files WHERE id = 1');
        $this->db->exec('DELETE FROM media_file_events WHERE media_file_id = 1');
        $this->db->exec('DELETE FROM media_title_tags WHERE media_title_id = 1');
        $this->db->exec('SELECT 1 FROM media_titles WHERE id = 1');
    }
}

/**
 * NOT flagged: a same-named method on an unrelated repository. The rule checks the
 * receiver's type, so this is not the identity repository's delete.
 */
final class UnrelatedRepository
{
    /** @param int[] $ids */
    public function deleteOrphanedMediaItems(array $ids): int
    {
        return \count($ids);
    }
}

final class MergeServiceCallingSomethingElse
{
    public function __construct(
        private readonly UnrelatedRepository $other,
    ) {
    }

    /** @param int[] $ids */
    public function run(array $ids): int
    {
        return $this->other->deleteOrphanedMediaItems($ids);
    }
}

/**
 * NOT flagged for its SQL: an SQL owner on the rule, standing in for MediaIdentityRepository,
 * rewrites an item's entry links. Flagged for calling a fenced method.
 */
final class ChainRepositoryRewritingLinks
{
    public function __construct(
        private readonly SqliteConnection $db,
        private readonly MediaIdentityPurgeRepository $purge,
    ) {
    }

    /** @param int[] $itemIds */
    public function relink(int $itemId, array $itemIds): void
    {
        $this->db->prepare('DELETE FROM media_entry_items WHERE media_item_id = :item_id');
        $this->purge->deleteOrphanedMediaItems($itemIds)->log();
    }
}
