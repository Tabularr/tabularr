<?php

declare(strict_types=1);

namespace App\Library\Services;

use App\Config\AppSettingsRepository;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\BulkDeletionAssessment;

/**
 * The record of the update that kept the libraries the database held, because importing
 * config.json's would have soft-deleted more files than the bulk deletion guard allows, see
 * {@see LibrariesAndConnectionsStart::moveOutOfConfigJson()}.
 *
 * Settings, Status names it through {@see \App\Library\Health\LibrariesKeptAsideHealthCheck} until a
 * person dismisses the row. The record stays, so the row can say where config.json as it was is kept.
 */
final class LibrariesKeptAside
{
    public const string KEY_AFFECTED = 'one_store.kept_aside_affected';
    public const string KEY_LIVE_TOTAL = 'one_store.kept_aside_live_total';
    public const string KEY_KEPT_FILE = 'one_store.kept_aside_file';
    public const string KEY_AT = 'one_store.kept_aside_at';

    public function __construct(
        private readonly AppSettingsRepository $settings,
        private readonly ResultHandler $resultHandler,
    ) {}

    public function record(BulkDeletionAssessment $removal, string $file): void
    {
        $this->settings->upsertTogether([
            self::KEY_AFFECTED   => (string) $removal->affected,
            self::KEY_LIVE_TOTAL => (string) $removal->liveTotal,
            self::KEY_KEPT_FILE       => $file,
            self::KEY_AT         => gmdate(DATE_ATOM),
        ])->log($this->resultHandler, __METHOD__);
    }

    /**
     * The record, or null when no update kept the libraries aside.
     *
     * @return Result<array{affected: int, live_total: int, file: string, at: string}|array{}>
     */
    public function read(): Result
    {
        $read = $this->settings->getByKeys([self::KEY_AFFECTED, self::KEY_LIVE_TOTAL, self::KEY_KEPT_FILE, self::KEY_AT])->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        $stored = $read->getValue();
        $affected = Cast::toIntOrNull($stored[self::KEY_AFFECTED] ?? null);
        if ($affected === null || $affected <= 0) {
            return Result::successWithArray([], 'No update kept the libraries aside.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray([
            'affected'   => $affected,
            'live_total' => Cast::toIntOrNull($stored[self::KEY_LIVE_TOTAL] ?? null) ?? 0,
            'file'       => Cast::toString($stored[self::KEY_KEPT_FILE] ?? ''),
            'at'         => Cast::toString($stored[self::KEY_AT] ?? ''),
        ], 'An update kept the libraries aside.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
