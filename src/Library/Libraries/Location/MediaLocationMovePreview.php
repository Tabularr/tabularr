<?php

declare(strict_types=1);

namespace App\Library\Libraries\Location;

/**
 * What a {@see MediaLocationMove} would do, read without writing anything: the library paths
 * it moves, the rows per store, the sample of files found at the new location, and every
 * refusal, hazard and setting change. A move runs only when it has no refusal.
 */
final readonly class MediaLocationMovePreview
{
    /**
     * @param list<string> $libraryPaths the active library paths the move covers, as stored now
     * @param array<string, int> $rowCounts rows per store, keyed `table.column`
     * @param list<string> $sampleMisses sampled files that were missing or differed
     * @param list<string> $refusals
     * @param list<string> $hazards
     * @param list<MediaLocationSettingChange> $configChanges
     * @param list<string> $disabledConnections disabled connections whose new mapping nothing can test yet
     */
    public function __construct(
        public MediaLocationMove $move,
        public array $libraryPaths,
        public array $rowCounts,
        public int $sampled,
        public int $sampleMatches,
        public array $sampleMisses,
        public array $refusals,
        public array $hazards,
        public array $configChanges,
        public array $disabledConnections,
    ) {}

    public function canRun(): bool
    {
        return $this->refusals === [];
    }
}
