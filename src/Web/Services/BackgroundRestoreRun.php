<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Auth\RecoveryAccount;
use App\Backup\Recovery\BackgroundRestore;
use App\Backup\Recovery\BackgroundRestoreKind;
use App\Backup\Recovery\RestoreStep;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/**
 * The run of a restore that a gate page started in the background, which
 * `bin/restore-in-background.php` hands the restore of its kind.
 *
 * It records each step in {@see BackgroundRestore} for the progress page. A restore that fails
 * keeps its reason in the record, which the page shows. One that puts the backup in place
 * clears the recovery code, and for a database that did not open the waiting recovery account,
 * because the restored backup brings its own, and then removes the record, so the next request
 * starts Tabularr on the restored database.
 */
final readonly class BackgroundRestoreRun
{
    public function __construct(
        private BackgroundRestore     $record,
        private DatabaseRecoveryCodes $codes,
        private RecoveryAccount       $account,
        private ResultHandler         $resultHandler,
    ) {}

    /**
     * @param \Closure(\Closure(RestoreStep, string): void): Result<string> $restore The restore, told what to call at each step.
     * @return bool Whether the backup is in place.
     */
    public function run(BackgroundRestoreKind $kind, \Closure $restore): bool
    {
        $restored = $restore(function (RestoreStep $step, string $stagingPath): void {
            $this->record->step($step, $stagingPath);
        })->log($this->resultHandler, __METHOD__);
        if ($restored->isFailure()) {
            // Why a restore failed can name folders, which only a browser on this computer reads.
            $this->record->fail(ReaderMessage::of($restored), true);

            return false;
        }

        $this->codes->clear();
        if ($kind === BackgroundRestoreKind::Recovery) {
            $this->account->clear();
        }
        $this->record->clear();

        return true;
    }
}
