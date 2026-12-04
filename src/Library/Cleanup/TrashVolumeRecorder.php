<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Library\Files\TrashLedgerCopies;

/**
 * Records the volume of each trash copy that has none, which is every copy trashed before the
 * ledgers recorded it. Record Trash Drives runs it at the first start after an upgrade, and
 * Clean Up Tabularr Data runs it every day for the copies a silent root kept from the first pass.
 *
 * Only a copy found on disk gets a volume, because its folder's volume is then the one it is
 * on. {@see TrashSurvey} asks each root from a child of its own, so a silent root costs the pass
 * its patience and keeps its copies for the next pass. The pass reads the ledger a page at a
 * time, and each page starts after the last row of the one before.
 */
class TrashVolumeRecorder
{
    public function __construct(
        private readonly TrashLedgerCopies $ledger,
        private readonly TrashLocations $locations,
        private readonly TrashSurvey $survey,
        private readonly LoggerInterface $logger,
        private readonly int $batch = SettingsRegistry::TRASH_VOLUME_RECORD_BATCH,
    ) {}

    /**
     * Returns the copies whose volume was recorded, and the copies left for the next pass
     * because their folder did not answer.
     *
     * @return Result<array{recorded: int, waiting: int}>
     */
    public function run(): Result
    {
        $silent = [];
        $recorded = 0;
        $waiting = 0;
        $afterKind = '';
        $afterId = 0;
        do {
            $rows = $this->ledger->withoutVolume($this->batch, $afterKind, $afterId);
            if ($rows->isFailure()) {
                return $rows;
            }
            $questions = [];
            $copies = [];
            foreach ($rows->getValue() as $row) {
                $kind = Cast::toString($row['kind'] ?? '');
                $rowId = Cast::toInt($row['row_id'] ?? 0);
                [$afterKind, $afterId] = [$kind, $rowId];
                $path = $this->locations->recordedPath(Cast::toString($row['trash_path'] ?? ''));
                $root = $path === null ? null : $this->locations->rootOf($path);
                $rootKey = $root === null ? '' : PathNormalizer::onDiskKey($root);
                if ($path === null || $root === null) {
                    continue;
                }
                if (isset($silent[$rootKey])) {
                    $waiting++;
                    continue;
                }
                $copyKey = $kind . ':' . $rowId;
                $questions[$rootKey] ??= ['root' => $root, 'volume' => null, 'paths' => [], 'volumes' => true];
                $questions[$rootKey]['paths'][$copyKey] = $path;
                $copies[$copyKey] = [$kind, $rowId, $rootKey];
            }
            $answers = $questions === [] ? [] : $this->survey->ask($questions);
            foreach ($answers as $rootKey => $answer) {
                if ($answer->isUnreachable() || (!$answer->isGone() && count($answer->present) < count($questions[$rootKey]['paths']))) {
                    $silent[$rootKey] = true;
                }
            }
            foreach ($copies as $copyKey => [$kind, $rowId, $rootKey]) {
                $answer = $answers[$rootKey] ?? null;
                $volume = $answer?->volumes[$copyKey] ?? null;
                if ($volume === null) {
                    // A copy its folder never reached waits. One that answered as missing stays
                    // unrecorded, and Forget clears it.
                    if ($answer === null || $answer->copyPresent($copyKey) === null) {
                        $waiting++;
                    }
                    continue;
                }
                $written = $this->ledger->recordVolume($kind, $rowId, $volume);
                if ($written->isFailure()) {
                    return $written;
                }
                $recorded += $written->getValue();
            }
        } while (count($rows->getValue()) >= $this->batch);
        if ($recorded > 0) {
            $this->logger->info('Recorded the volume of ' . $recorded . ' trash copies.', LogCategory::forClass(self::class));
        }
        if ($silent !== []) {
            $this->logger->warning('Trash folders that did not answer keep their copies for the next pass: ' . count($silent) . '.', LogCategory::forClass(self::class));
        }

        return Result::successWithArray(['recorded' => $recorded, 'waiting' => $waiting], 'Trash copy volumes recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
