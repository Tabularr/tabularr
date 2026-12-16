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
     * The record the sync wrote when it stopped, null when nothing is held, or a failure when the
     * rows do not read, which never reads as no hold, because a write of the libraries would then
     * make the removal the guard holds.
     *
     * One read takes both counts, as the sync writes them together, so they are always of the same
     * refusal. A record that holds the count of the files with no live total still holds the
     * libraries, and it reads as a {@see HeldRecord} with no live total, so Settings, Status offers
     * the same two answers for it as for a whole one.
     *
     * @return Result<HeldRecord|null>
     */
    public function record(): Result
    {
        $read = $this->settings->getByKeys([self::KEY_AFFECTED, self::KEY_LIVE_TOTAL])->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        $stored = $read->getValue();
        $affectedCount = Cast::toIntOrNull($stored[self::KEY_AFFECTED] ?? null);
        if ($affectedCount === null || $affectedCount <= 0) {
            return Result::successWithNullableObject(null, HeldRecord::class, 'No removal is held.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithNullableObject(new HeldRecord($affectedCount, Cast::toIntOrNull($stored[self::KEY_LIVE_TOTAL] ?? null)), HeldRecord::class, 'A removal is held.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
