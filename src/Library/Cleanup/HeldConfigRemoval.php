<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Config\AppSettingsRepository;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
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

    /**
     * What was measured when the sync stopped, null when nothing is held, or a failure when the rows
     * do not read, which never reads as no hold, because a write of the libraries would then make
     * the removal the guard holds.
     *
     * @return Result<BulkDeletionAssessment|null>
     */
    public function assessment(): Result
    {
        $affected = $this->readInt(self::KEY_AFFECTED);
        if ($affected->isFailure()) {
            return $affected;
        }
        $liveTotal = $this->readInt(self::KEY_LIVE_TOTAL);
        if ($liveTotal->isFailure()) {
            return $liveTotal;
        }
        $affectedCount = $affected->getValue();
        $liveCount = $liveTotal->getValue();
        // The sync writes the count of the files first and the live total after it, so a start
        // stopped between the two leaves a count without its total, which holds the libraries.
        if ($affectedCount !== null && $affectedCount > 0 && $liveCount === null) {
            return Result::databaseFailure('The record of the removal that the Bulk Delete Guard holds back is missing the number of files in your libraries, so the libraries stay on hold.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
        }
        if ($affectedCount === null || $liveCount === null || $affectedCount <= 0) {
            return Result::successWithNullableObject(null, BulkDeletionAssessment::class, 'No removal is held.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // Rebuilt from the two stored counts rather than from a stored sentence, so the wording
        // lives with its reader. The pair of counts is what was measured.
        return Result::successWithNullableObject(new BulkDeletionAssessment($affectedCount, $liveCount, 100), BulkDeletionAssessment::class, 'A removal is held.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The stored counter, null when it is absent, or a failure when it does not read.
     *
     * @return Result<int|null>
     */
    private function readInt(string $key): Result
    {
        $result = $this->settings->getByKey($key)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $result;
        }

        $row = $result->getValue();

        return Result::successWithNullableInt($row === [] ? null : Cast::toInt($row['value'] ?? 0), 'Read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
