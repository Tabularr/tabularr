<?php

declare(strict_types=1);

namespace App\MediaProcessing\Extraction;

use App\Core\Files\FileTransfer;
use App\Core\Files\LongNamePolicy;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\TrashCopyRole;
use App\Library\Files\TrashRecordHint;
use App\Library\Rename\SidecarFiles;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

/**
 * Publishes verified outputs and restores earlier destinations when a later move fails.
 *
 * A file an output replaces goes to the trash, and the item records the copy. The trash is the
 * library's or work folder's when one holds the file, and otherwise the configured trash
 * directory or a `.trash` in the file's own folder, as {@see \App\Library\Cleanup\TrashLocations}
 * decides. Its owed record names the output's path, so a stop before the output lands puts it back.
 */
class ExtractionPublisher
{
    public function __construct(
        private readonly FileTransfer $transfer,
        private readonly ResultHandler $resultHandler,
        private readonly LongNamePolicy $namePolicy,
        private readonly TrashPathProvider $trashPaths,
    ) {}

    /** Why a file replaced at this path could not go to the trash, or '' when it can. */
    public function replacementRefusal(string $path): string
    {
        return $this->trashPaths->unavailableReason($path);
    }

    /**
     * @param TaskRunFile $item The source, which records each replaced file kept in the trash.
     * @param list<array{temp: string, path: string}> $outputs
     * @return Result<list<string>>
     */
    public function publish(TaskRunFile $item, array $outputs, bool $overwrite): Result
    {
        $planned = [];
        $reserved = [];
        foreach ($outputs as $output) {
            $extension = preg_match('/\.(video\.mkv|(?:track[0-9]+\.)?[a-z]{2,3}(?:-[a-z0-9]{1,8})*\.mka)$/i', $output['path'], $match) === 1 ? $match[1] : null;
            $fitted = $this->namePolicy->fit($output['path'], SidecarFiles::isVideo($output['path']) ? [] : null, compoundExtension: $extension)->log($this->resultHandler, __METHOD__);
            if ($fitted->isFailure()) {
                return $fitted;
            }
            $path = $fitted->getValue();
            $key = PathNormalizer::onDiskKey($path);
            if (isset($reserved[$key])) {
                return Result::fileSystemFailure('Multiple extracted tracks resolve to: ' . LogText::path($path));
            }
            $reserved[$key] = true;
            $planned[] = ['temp' => $output['temp'], 'path' => $path];
        }
        $outputs = $planned;
        $trashed = [];
        $published = [];
        foreach ($outputs as $output) {
            if ($overwrite && is_file(WindowsLongPath::forPhp($output['path']))) {
                $setAside = new TrashRecordHint(role: TrashCopyRole::REPLACED, originalPath: $output['path'], takenBy: $output['path']);
                $issued = $this->trashPaths->getTrashFile($output['path'], TrashFolder::ofTheRun(), $setAside)->log($this->resultHandler, __METHOD__);
                if ($issued->isFailure()) {
                    return $this->undo($item, $published, $trashed, $issued);
                }
                $aside = $issued->getValue();
                $saved = $this->transfer->move($output['path'], $aside, self::trashOptions($item)->preservingMtime())->log($this->resultHandler, __METHOD__);
                if ($saved->isFailure()) {
                    return $this->undo($item, $published, $trashed, $saved);
                }
                $trashed[$output['path']] = $aside;
            }
            $moved = $this->transfer->move($output['temp'], $output['path'], new TransferOptions(overwrite: $overwrite, label: 'place-extracted-track'))->log($this->resultHandler, __METHOD__);
            if ($moved->isFailure()) {
                return $this->undo($item, $published, $trashed, $moved);
            }
            $published[] = $output;
        }
        foreach ($trashed as $path => $trashFile) {
            $this->recordTrashed($item, $path, $trashFile);
        }
        return Result::successWithArray(array_column($outputs, 'path'));
    }

    /**
     * @param list<array{temp: string, path: string}> $published
     * @param array<string, string> $trashed
     * @param Result<mixed> $failure
     * @return Result<never>
     */
    private function undo(TaskRunFile $item, array $published, array $trashed, Result $failure): Result
    {
        $errors = [];
        foreach (array_reverse($published) as $output) {
            $undone = $this->transfer->move($output['path'], $output['temp'], TransferOptions::labeled('undo-extraction-output'))->log($this->resultHandler, __METHOD__);
            if ($undone->isFailure()) {
                $errors[] = $undone->getMessage();
            }
        }
        foreach ($trashed as $final => $trashFile) {
            $restored = $this->transfer->move($trashFile, $final, TransferOptions::labeled('restore-extraction-output'))->log($this->resultHandler, __METHOD__);
            if ($restored->isFailure()) {
                $errors[] = 'The previous output remains in the trash at ' . $trashFile . '. ' . $restored->getMessage();
                $this->recordTrashed($item, $final, $trashFile);
            }
        }
        return Result::fileSystemFailure($failure->getMessage() . ($errors === [] ? '' : ' Output restoration failed: ' . implode(' ', $errors)))->withCause($failure);
    }

    /** The trash may be on another device, so the move reports its progress on the item. */
    private static function trashOptions(TaskRunFile $item): TransferOptions
    {
        $label = 'trash-extraction-output';
        $progress = $item->getTransferProgressCallback();

        return new TransferOptions(
            progress: $progress === null ? null : static function (int $bytesDone, int $bytesTotal) use ($progress, $label): void {
                $progress($label, $bytesDone, $bytesTotal);
            },
            label: $label,
        );
    }

    /** TrashRetentionSweeper expires only what a ledger names, and Restore reads where the copy was. */
    private function recordTrashed(TaskRunFile $item, string $path, string $trashFile): void
    {
        $item->addTrashFile(TrashCopyRole::REPLACED, $this->trashPaths->toTrashRelative($trashFile), originalPath: $path);
    }
}
