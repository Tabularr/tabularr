<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

/**
 * The record a config sync wrote when the Bulk Delete Guard stopped it: the count of the files the
 * removal takes, and the count of the files in the libraries when the sync measured them.
 *
 * The sync writes the two counts one after the other, so a start stopped between them leaves a
 * record with no live total. Such a record still holds the libraries, because the removal is
 * measured again from config.json and the tables whenever a page shows it, and only the share of
 * the library it takes is lost.
 */
final readonly class HeldRecord
{
    /**
     * @param int $affected      the files the removal takes, always above zero
     * @param int|null $liveTotal the files in the libraries, or null when the start stopped before it wrote them
     */
    public function __construct(
        public int  $affected,
        public ?int $liveTotal,
    ) {}

    /** The measurement as the sync made it, or null when the record has no live total to measure against. */
    public function assessment(): ?BulkDeletionAssessment
    {
        return $this->liveTotal === null ? null : new BulkDeletionAssessment($this->affected, $this->liveTotal, 100);
    }
}
