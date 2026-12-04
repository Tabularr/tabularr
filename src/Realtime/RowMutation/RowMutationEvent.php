<?php

declare(strict_types=1);

namespace App\Realtime\RowMutation;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * A typed Mercure event that tells the browser which DOM row operation to perform.
 *
 * Seven factory methods cover the row-manipulation patterns, from a single-row replace to a
 * batched multi-row insert and remove.
 */
final readonly class RowMutationEvent implements MercureEvent
{
    private const int VERSION = 1;

    /**
     * @param int[] $mediaFileIds
     */
    private function __construct(
        private RowAction $action,
        private int       $mediaFileId,
        private array     $mediaFileIds,
        private ?int      $oldMediaFileId,
        private ?string   $scanJobId,
    ) {}

    // Single-row factories.

    public static function replace(int $mediaFileId, ?string $scanJobId = null): self
    {
        return new self(RowAction::Replace, $mediaFileId, [], null, $scanJobId);
    }

    public static function insert(int $mediaFileId, ?string $scanJobId = null): self
    {
        return new self(RowAction::Insert, $mediaFileId, [], null, $scanJobId);
    }

    public static function remove(int $mediaFileId, ?string $scanJobId = null): self
    {
        return new self(RowAction::Remove, $mediaFileId, [], null, $scanJobId);
    }

    // Add and remove: one new row replacing one old row.

    public static function addRemove(
        int     $newMediaFileId,
        int     $oldMediaFileId,
        ?string $scanJobId = null,
    ): self {
        return new self(RowAction::AddRemove, $newMediaFileId, [], $oldMediaFileId, $scanJobId);
    }

    // Batched multi-row factories.

    /**
     * @param int[] $mediaFileIds
     */
    public static function replaceMany(array $mediaFileIds, ?string $scanJobId = null): self
    {
        return new self(RowAction::ReplaceMany, 0, array_values($mediaFileIds), null, $scanJobId);
    }

    /**
     * @param int[] $mediaFileIds
     */
    public static function insertMany(array $mediaFileIds, ?string $scanJobId = null): self
    {
        return new self(RowAction::InsertMany, 0, array_values($mediaFileIds), null, $scanJobId);
    }

    /**
     * @param int[] $newMediaFileIds
     */
    public static function addRemoveMany(
        array   $newMediaFileIds,
        int     $oldMediaFileId,
        ?string $scanJobId = null,
    ): self {
        return new self(
            RowAction::AddRemoveMany,
            0,
            array_values($newMediaFileIds),
            $oldMediaFileId,
            $scanJobId,
        );
    }

    // The MercureEvent contract.

    public function eventType(): string
    {
        return MercureEvents::ROW_MUTATION;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'version'           => self::VERSION,
            'event_type'        => MercureEvents::ROW_MUTATION,
            'action'            => $this->action->value,
            'media_file_id'     => $this->mediaFileId,
            'media_file_ids'    => $this->mediaFileIds,
            'old_media_file_id' => $this->oldMediaFileId,
            'scan_job_id'       => $this->scanJobId,
            'timestamp'         => date(DATE_ATOM),
        ];
    }
}
