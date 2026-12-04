<?php

declare(strict_types=1);

namespace App\Config\Migration;

use App\Config\AppSettingsRepository;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/** Retires the global restore monitoring preference through its own migration marker. */
final class RestoreMonitoringMigration
{
    private const string MARKER_KEY = 'ui.migration.retire_monitor_on_restore_v1';

    public function __construct(
        private readonly AppSettingsRepository $settings,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @return Result<null> */
    public function run(): Result
    {
        $marker = $this->settings->getByKey(self::MARKER_KEY)->log($this->resultHandler, __METHOD__);
        if ($marker->isFailure()) {
            return $marker;
        }
        if ($marker->getValue() !== []) {
            return Result::success('Restore monitoring migration already applied.', LogLevel::Debug);
        }

        $retired = $this->settings->softDeleteKeys(['ui.media_manager_monitor_on_restore'])->log($this->resultHandler, __METHOD__);
        if ($retired->isFailure()) {
            return $retired;
        }

        $marked = $this->settings->upsertRaw(self::MARKER_KEY, '1')->log($this->resultHandler, __METHOD__);
        if ($marked->isFailure()) {
            return $marked;
        }

        return Result::success('Restore monitoring preference retired.', LogLevel::Debug);
    }
}
