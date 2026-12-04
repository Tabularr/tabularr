<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Config\AppSettingsRepository;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;

/**
 * The removal a config sync was stopped from making, as the sync wrote it down.
 *
 * {@see \App\Library\Services\LibraryConfigSyncService} writes the rows when the guard stops it and
 * retires them once a sync or a save has written the libraries. The database keeps its own until then.
 */
final class HeldConfigRemoval
{
    public const string KEY_AFFECTED = 'config_sync.blocked_affected';
    public const string KEY_LIVE_TOTAL = 'config_sync.blocked_live_total';
    public const string KEY_AT = 'config_sync.blocked_at';

    public function __construct(
        private readonly AppSettingsRepository $settings,
        private readonly ResultHandler         $resultHandler,
    ) {}

    /** What was measured when the sync stopped, or null when nothing is held or the rows do not read. */
    public function assessment(): ?BulkDeletionAssessment
    {
        $affected = $this->readInt(self::KEY_AFFECTED);
        $liveTotal = $this->readInt(self::KEY_LIVE_TOTAL);
        if ($affected === null || $liveTotal === null || $affected <= 0) {
            return null;
        }

        // Rebuilt from the two stored counts rather than from a stored sentence, so the wording
        // lives with its reader. The pair of counts is what was measured.
        return new BulkDeletionAssessment($affected, $liveTotal, 100);
    }

    /** The stored counter, or null when it is absent or unreadable. */
    private function readInt(string $key): ?int
    {
        $result = $this->settings->getByKey($key)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return null;
        }

        $row = $result->getValue();
        if ($row === []) {
            return null;
        }

        return Cast::toInt($row['value'] ?? 0);
    }
}
