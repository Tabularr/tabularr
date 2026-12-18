<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

use App\Config\Config;
use App\Config\InstallationId;
use App\Core\Files\FileTransfer;
use App\Core\Files\NfoWriteGate;
use App\Core\Files\OutputRoom;
use App\Core\Files\PhpErrorMessage;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\TrashCopyRole;
use App\Library\Files\TrashRecordHint;
use App\Nfo\Reading\NfoLimits;

/**
 * Reads the NFO file at a path, writes one, and puts the one it replaces in the trash. Every byte moves
 * through {@see FileTransfer}.
 *
 * A file that is replaced is copied to the trash first and then written over in one step, so a run that
 * ends in between leaves the file where it was. {@see NfoWriteGate} is asked before the copy, so while
 * Allow Tabularr to Write NFO Files is off a plan writes nothing and copies nothing.
 */
class NfoDisk
{
    private const string LABEL = 'nfo';

    public function __construct(
        private readonly FileTransfer $files,
        private readonly TrashPathProvider $trash,
        private readonly ResultHandler $resultHandler,
        private readonly InstallationId $installation,
        private readonly Config $config,
    ) {}

    /**
     * What stands at the path, judged by this installation.
     *
     * @return Result<NfoFound>
     */
    public function read(string $path): Result
    {
        $named = $this->installation->value();
        if ($named->isFailure()) {
            return $named;
        }
        $installation = $named->getValue();
        $place = $this->installation->place();
        $native = WindowsLongPath::forPhp($path);
        clearstatcache(true, $native);
        if (is_link($native)) {
            return Result::successWithObject(new NfoFound(notAFile: true, installation: $installation, place: $place), '', LogLevel::Debug);
        }
        if (!file_exists($native)) {
            return Result::successWithObject(new NfoFound(installation: $installation, place: $place), '', LogLevel::Debug);
        }
        $size = @filesize($native);
        if (!is_file($native) || ($size !== false && $size > NfoLimits::FILE_BYTES)) {
            return Result::successWithObject(new NfoFound(notAFile: true, installation: $installation, place: $place), '', LogLevel::Debug);
        }
        error_clear_last();
        $bytes = @file_get_contents($native, length: NfoLimits::FILE_BYTES + 1);
        if ($bytes === false) {
            return Result::fileSystemFailure(sprintf("The NFO file could not be read\n%s: %s", LogText::path($path), PhpErrorMessage::last('the system gave no reason')))->withCategory(LogCategory::forClass(self::class));
        }
        // A Windows client of a Samba share whose server changed the file itself hands out the old
        // bytes while the size is already the new one, and a writer meanwhile leaves the same trace.
        clearstatcache(true, $native);
        if ($size !== strlen($bytes) || @filesize($native) !== strlen($bytes)) {
            return Result::fileSystemFailure("The NFO file changed while it was read\n" . LogText::path($path))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(new NfoFound($bytes, installation: $installation, place: $place), '', LogLevel::Debug);
    }

    /**
     * Writes the plan's file, unless what stands there is not what the plan found.
     *
     * @return Result<string> The replaced file's path in the trash, or ''.
     */
    public function write(NfoPlan $plan): Result
    {
        $refused = NfoWriteGate::refusal($this->config, $plan->target->path);
        if ($refused !== null) {
            return $refused;
        }
        $found = $this->read($plan->target->path);
        if ($found->isFailure()) {
            return $found;
        }
        if ($found->getValue()->notAFile || $found->getValue()->hash() !== $plan->foundHash) {
            return Result::fileSystemFailure("The NFO file was changed during the run\n" . LogText::path($plan->target->path))->withCategory(LogCategory::forClass(self::class));
        }
        $trashFile = '';
        $folders = [];
        if ($plan->kind === NfoPlanKind::Replace || $plan->kind === NfoPlanKind::Fill) {
            $copied = $this->copyToTrash($plan->target->path);
            if ($copied->isFailure()) {
                return $copied;
            }
            ['file' => $trashFile, 'folders' => $folders] = $copied->getValue();
        }
        $written = $this->files->writeFile($plan->target->path, $plan->bytes, new TransferOptions(overwrite: $plan->foundHash !== null, label: self::LABEL));
        if ($written->isFailure()) {
            // The file is where it was, so its copy says nothing the trash needs.
            if ($trashFile !== '') {
                @unlink(WindowsLongPath::forPhp($trashFile));
                $this->files->removeCreatedFolders($folders);
            }

            return Result::fileSystemFailure($written->getMessage())->withCause($written)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString($trashFile, 'NFO file written: ' . LogText::path($plan->target->path), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<array{file: string, folders: list<string>}> The copy, and the folders made for it. */
    private function copyToTrash(string $path): Result
    {
        $planned = $this->trash->planTrashFile($path, TrashFolder::ofTheRun());
        if ($planned->isFailure()) {
            return Result::fileSystemFailure($planned->getMessage())->withCause($planned)->withCategory(LogCategory::forClass(self::class));
        }
        // The copy asks the trash disk for its room before a folder is made for it, as every output asks.
        $room = $this->files->roomToCopy($path, $planned->getValue(), OutputRoom::trashCopyOf($path));
        if ($room->isFailure()) {
            return $room;
        }
        // The copy stands for the file the write replaces, which keeps its name throughout.
        $replaced = new TrashRecordHint(role: TrashCopyRole::REPLACED, originalPath: $path, takenBy: $path);
        $folder = $this->trash->prepareFolder($path, $planned->getValue(), $replaced)->log($this->resultHandler, __METHOD__);
        if ($folder->isFailure()) {
            return Result::fileSystemFailure($folder->getMessage())->withCause($folder)->withCategory(LogCategory::forClass(self::class));
        }
        $copied = $this->files->copy($path, $planned->getValue(), new TransferOptions(preserveMtime: true, label: self::LABEL));
        if ($copied->isFailure()) {
            $this->files->removeCreatedFolders($folder->getValue());

            return Result::fileSystemFailure($copied->getMessage())->withCause($copied)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray(['file' => $planned->getValue(), 'folders' => $folder->getValue()], '', LogLevel::Debug);
    }
}
