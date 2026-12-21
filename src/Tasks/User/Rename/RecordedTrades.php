<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Files\FileTransfer;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\NameTradeEnd;
use App\Library\Rename\NameTradeMember;
use App\Library\Rename\NameTrades;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarMove;
use App\Tasks\Results\TaskResultRecorder;

/**
 * Has files of a run trade names through {@see NameTrades} and writes every move down for Undo, and for
 * the saved watch history when the names hold episode numbers.
 *
 * The moves are written down before the first file is renamed, each file's sidecars with it, because the
 * process can end after any step, and the process that finishes the trade then corrects the list by where
 * it finds each file.
 */
final readonly class RecordedTrades
{
    public function __construct(
        private NameTrades $trades,
        private FileTransfer $fileTransfer,
        private SidecarFiles $sidecarFiles,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * What keeps the files from trading names, or null when nothing does. A name that one of them or a
     * file beside it gives up is free, whoever takes it, and every other name that is taken is not.
     *
     * @param list<TradingFile> $files
     */
    public function problem(array $files): ?TradeProblem
    {
        $freed = [];
        foreach ($files as $file) {
            $freed += SidecarFiles::heldKeys([$file->path, ...array_map(static fn(SidecarMove $move): string => $move->oldPath, $file->sidecars)]);
        }
        foreach ($files as $file) {
            if (!isset($freed[PathNormalizer::onDiskKey($file->newPath)]) && $this->isTaken($file->path, $file->newPath)) {
                return new TradeProblem($file->path);
            }
            foreach ($file->sidecars as $move) {
                if (!isset($freed[PathNormalizer::onDiskKey($move->newPath)]) && $this->sidecarFiles->isTaken($move)) {
                    return new TradeProblem($file->path, $move);
                }
                if ($move->isFolder && dirname($move->oldPath) !== dirname($move->newPath) && !$this->fileTransfer->mayRenameFolderInto($move->oldPath, dirname($move->newPath))) {
                    return new TradeProblem($file->path, $move, true);
                }
            }
        }

        return null;
    }

    /** Whether another file has the new path of the file at `$path`. */
    public function isTaken(string $path, string $newPath): bool
    {
        return (file_exists(WindowsLongPath::forPhp($newPath)) || is_link(WindowsLongPath::forPhp($newPath)))
            && !$this->fileTransfer->sameFileUnderAnotherCase($path, $newPath);
    }

    /**
     * Renames the files. `$landed` is told where each file is now and which files beside it went along,
     * both by the path it had, and the failure that ended the trade early, if one did. It is told once
     * every file has a name of its own, also after an error, and the caller has the library list the
     * files there. The value is '' then. It is the reason a file still waits otherwise, and a later
     * process finishes the trade.
     *
     * A failure means that no file was renamed and nothing stays written down.
     *
     * @param list<TradingFile> $files The files of the ring, where each takes the name of the next one
     *     and the last that of the first, and the files of the run that go along with one of them.
     * @param \Closure(TradingFile): Result<mixed> $rename Renames one file of the ring itself.
     * @param \Closure(array<string, string>, array<string, list<SidecarMove>>, Result<mixed>|null): void $landed
     * @param bool $restores Whether the trade gives the files back the names they had, as an undo does.
     * @return Result<string>
     */
    public function carryOut(array $files, \Closure $rename, ?TaskResultRecorder $recorder, ?EpisodeRenameRun $run, \Closure $landed, bool $restores = false): Result
    {
        $ring = array_values(array_filter($files, static fn(TradingFile $file): bool => $file->along === ''));
        $along = array_values(array_filter($files, static fn(TradingFile $file): bool => $file->along !== ''));
        $members = array_map(static fn(TradingFile $file): NameTradeMember => new NameTradeMember($file->path, $file->newPath, true, [
            ...$file->sidecars,
            ...array_map(static fn(TradingFile $one): SidecarMove => new SidecarMove($one->path, $one->newPath), array_values(array_filter($along, static fn(TradingFile $one): bool => $one->along === $file->path))),
        ], $file->mediaFileId), $ring);
        if ($members === []) {
            return Result::invalidArgumentFailure('No file trades names')->withCategory(LogCategory::forClass(self::class));
        }
        if ($run !== null && !$run->trading(array_column($files, 'newPath', 'path'))) {
            return self::notNoted();
        }
        // Each file goes into the list with the sidecars beside it, so a trade stopped at any step leaves
        // Undo knowing every sidecar that went along.
        $written = 0;
        foreach ($files as $file) {
            if (!RenameMoveList::recordWithSidecars($recorder, $file->path, $file->newPath, $file->sidecars, $file->itemId, $file->lines)) {
                $this->takeBack($recorder, $run, $written);

                return self::notNoted();
            }
            $written += 1 + count($file->sidecars);
        }
        $isTold = false;
        $traded = $this->trades->carryOut(
            $members,
            static fn(int $place): Result => $rename($ring[$place]),
            landed: static function (NameTradeEnd $end) use (&$isTold, $files, $ring, $recorder, $run, $landed, $written): void {
                $isTold = true;
                self::land($end, $files, $ring, $recorder, $run, $landed, $written);
            },
            restores: $restores,
        )->log($this->resultHandler, __METHOD__);
        if ($traded->isFailure()) {
            $this->takeBack($recorder, $run, $written);

            return Result::fileSystemFailure('Could not rename the file')->withCause($traded)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString($isTold ? '' : $traded->getValue()->why ?? 'A file still waits for its name', 'The trade of names ended.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<string> */
    private static function notNoted(): Result
    {
        return Result::fileSystemFailure('The data folder took no note of the rename')->withCategory(LogCategory::forClass(self::class));
    }

    /** Takes back what was written down about a trade that did not begin. */
    private function takeBack(?TaskResultRecorder $recorder, ?EpisodeRenameRun $run, int $written): void
    {
        self::dropWritten($recorder, $written);
        $run?->stayed();
    }

    private static function dropWritten(?TaskResultRecorder $recorder, int $count): void
    {
        for ($dropped = 0; $dropped < $count; $dropped++) {
            RenameMoveList::dropLast($recorder);
        }
    }

    /**
     * @param list<TradingFile> $files
     * @param list<TradingFile> $ring
     * @param \Closure(array<string, string>, array<string, list<SidecarMove>>, Result<mixed>|null): void $landed
     * @param int $written How many moves {@see carryOut()} wrote down, the files' and their sidecars'.
     */
    private static function land(NameTradeEnd $end, array $files, array $ring, ?TaskResultRecorder $recorder, ?EpisodeRenameRun $run, \Closure $landed, int $written): void
    {
        $places = array_flip(array_map(static fn(TradingFile $file): string => $file->path, $ring));
        $at = [];
        $sidecars = [];
        foreach ($files as $file) {
            $beside = $end->sidecars[$places[$file->along === '' ? $file->path : $file->along] ?? -1] ?? [];
            if ($file->along !== '') {
                $at[$file->path] = array_find($beside, static fn(SidecarMove $move): bool => $move->oldPath === $file->path)->newPath ?? $file->path;
                continue;
            }
            $at[$file->path] = $end->at[$places[$file->path] ?? -1] ?? $file->path;
            $sidecars[$file->path] = array_values(array_filter($beside, static fn(SidecarMove $move): bool => $move->oldPath !== $move->newPath
                && !array_any($files, static fn(TradingFile $other): bool => $other->path === $move->oldPath)));
        }
        $isAsPlanned = array_all($files, static fn(TradingFile $file): bool => $at[$file->path] === $file->newPath);
        $hasMoved = array_any($files, static fn(TradingFile $file): bool => $at[$file->path] !== $file->path);
        if (!$isAsPlanned) {
            self::dropWritten($recorder, $written);
        }
        $hasMoved ? $run?->traded() : $run?->stayed();
        foreach ($files as $file) {
            $now = $at[$file->path];
            if ($now === $file->path) {
                continue;
            }
            if (!$isAsPlanned) {
                RenameMoveList::record($recorder, $file->path, $now, $file->itemId, $file->lines);
            }
            if ($now !== $file->newPath) {
                $run?->moving($file->newPath, $now);
            }
            // A trade that ended as planned keeps what it wrote before, less a sidecar that did not move.
            $unwritten = $isAsPlanned ? RenameMoveList::settleSidecars($recorder, $file->sidecars, $sidecars[$file->path] ?? [], $now) : $sidecars[$file->path] ?? [];
            foreach ($unwritten as $move) {
                RenameMoveList::recordSidecar($recorder, $move->oldPath, $move->newPath, $now);
            }
        }
        $landed($at, $sidecars, $end->failure);
    }
}
