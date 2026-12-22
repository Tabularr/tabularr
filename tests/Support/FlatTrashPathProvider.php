<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\FileTransfer;
use App\Core\Files\WrittenFile;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Cleanup\TrashCopyDestination;
use App\Library\Cleanup\TrashFailure;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\TrashRecordHint;
use Closure;

/**
 * A {@see TrashPathProvider} that lays every trashed file out flat inside one directory.
 *
 * The real provider nests by task name and title path, which needs a `TitlePathResolver`, a
 * `UniquePathBuilder`, a `DirectoryMaker` and a library that exists on disk. The tests that use
 * this double are about something else: that a processor asks the provider for its destination
 * instead of hand-building `{trash_dir}/.ORIGINAL_<stamp>_…`, and that it records whatever came
 * back. Wiring the real thing into each of them would add four fixtures per test and assert
 * nothing extra.
 *
 * The directory is resolved through a callback rather than taken as a string, because the tests
 * stub `Config::getTrashDir()` per test method, after `setUp()` has already built the
 * collaborators.
 *
 * It extends rather than mocks, so the type is real and PHPUnit's `createMock()` return-value
 * generation never has to invent a `Result`.
 */
final class FlatTrashPathProvider extends TrashPathProvider
{
    /**
     * What the caller said of each copy it asked a place for, by the variant, so a test can say what the
     * copy's record holds.
     *
     * @var array<string, TrashRecordHint|null>
     */
    public array $hints = [];

    /** @var Closure(): string */
    private Closure $trashDir;

    /**
     * The name of every task folder a caller asked for, in order, so a test can say whose
     * folder a move went to although the layout is flat.
     *
     * @var list<string>
     */
    public array $folders = [];

    /** The run's own folder, which a stand-in batch run names `BatchRun`. */
    public string $runName = 'BatchRun';

    /**
     * @param Closure(): string $trashDir Resolves the trash root at call time. Return ''
     *     to simulate trash being disabled, which every method reports as a failure
     *     as the real provider does.
     * @param FileTransfer|null $room Asked for the room of a copy kept in the trash, as the real
     *     provider asks before it makes the copy's folder, for a test about a disk without room.
     *     No room is asked without it.
     */
    public function __construct(Closure $trashDir, private readonly ?FileTransfer $room = null)
    {
        // parent::__construct() is not called. The parent's collaborators are only touched by
        // the methods overridden below, so constructing them would have no effect on what these
        // tests observe.
        $this->trashDir = $trashDir;
    }

    public function unavailableReason(string $realPath): string
    {
        return ($this->trashDir)() === '' ? 'Trash is unavailable.' : '';
    }

    /** @return Result<string> */
    public function getTrashFile(string $realPath, TrashFolder $folder, ?TrashRecordHint $hint = null): Result
    {
        return $this->flatPath(basename($realPath), $folder);
    }

    /** @return Result<string> */
    public function planTrashFile(string $realPath, TrashFolder $folder): Result
    {
        return $this->flatPath(basename($realPath), $folder);
    }

    /** @return Result<list<string>> */
    public function prepareFolder(string $realPath, string $trashFile, ?TrashRecordHint $hint = null): Result
    {
        return Result::successWithArray([], '', LogLevel::Debug);
    }

    /**
     * Mirrors the real provider's filename convention, `stem.VARIANT.ext`, even though the
     * directory layout is flattened. The tests glob for these names, so matching the production
     * shape here is what lets those assertions document it.
     *
     * The anchor is ignored, because the layout is flat, but it is still declared, so a caller
     * that forgets to pass one fails here the same way it fails in production. The copy's room is
     * asked only of the transfer a test gave, and a refusal is the real provider's `NoRoom`. The
     * name comes from the backed-up path, and a leading temp dot is dropped, both as the real
     * provider does.
     *
     * @return Result<string>
     */
    public function getTrashVariantFile(string $anchorRealPath, string $backedUpRealPath, string $variant, TrashFolder $folder, ?TrashRecordHint $hint = null, ?WrittenFile $copy = null): Result
    {
        $this->hints[$variant] = $hint;
        $basename = ltrim(basename($backedUpRealPath), '.');
        $extension = pathinfo($basename, PATHINFO_EXTENSION);
        $stem = pathinfo($basename, PATHINFO_FILENAME);
        $path = $this->flatPath($stem . '.' . strtoupper($variant) . ($extension === '' ? '' : '.' . $extension), $folder);
        if ($path->isFailure() || $copy === null || $this->room === null) {
            return $path;
        }
        $room = $this->room->roomToCopy($backedUpRealPath, $path->getValue(), $copy);

        return $room->isFailure()
            ? Result::fileSystemFailure($room->getMessage())->withCause($room)->withFailureReason(TrashFailure::NoRoom)->withCategory('FlatTrashPathProvider')
            : $path;
    }

    /**
     * {@see getTrashVariantFile()}'s flat name, already there when a file of the same bytes and
     * modified time is at it, as the real provider answers.
     *
     * @return Result<TrashCopyDestination>
     */
    public function getTrashVariantFileReusing(string $anchorRealPath, string $backedUpRealPath, string $variant, TrashFolder $folder, ?TrashRecordHint $hint = null, ?WrittenFile $copy = null): Result
    {
        $path = $this->getTrashVariantFile($anchorRealPath, $backedUpRealPath, $variant, $folder, $hint, $copy);
        if ($path->isFailure()) {
            return $path;
        }
        $there = $path->getValue();
        $same = is_file($there) && filemtime($there) === filemtime($backedUpRealPath) && file_get_contents($there) === file_get_contents($backedUpRealPath);

        return Result::successWithObject(new TrashCopyDestination($there, $same), '', LogLevel::Debug);
    }

    /** Records nothing, as it notes nothing. */
    public function forgetMove(string $trashFile): void {}

    public function toTrashRelative(string $absolutePath): string
    {
        return basename($absolutePath);
    }

    /** Deletes the copy of that name in the flat trash folder, which toTrashRelative() names by its base name. */
    public function takeBackCopy(string $entry): bool
    {
        $path = rtrim(($this->trashDir)(), '/\\') . '/' . basename($entry);

        return !is_file($path) || unlink($path);
    }

    public function getTrashRelativePath(string $realPath): string
    {
        return basename($realPath);
    }

    /**
     * The flat destination, or a failure for a folder with no usable name, which the real
     * provider refuses too.
     *
     * @return Result<string>
     */
    private function flatPath(string $name, TrashFolder $folder): Result
    {
        $run = new \App\Core\Process\RuntimeProcessContext();
        $run->setMainProcessName($this->runName);
        $folder = $folder->inRun($run);
        $this->folders[] = $folder->name;
        if (!$folder->isUsable()) {
            return Result::logicFailure('A move to the trash named no task folder.')->withCategory('FlatTrashPathProvider');
        }
        $dir = rtrim(($this->trashDir)(), '/\\');
        if ($dir === '') {
            return Result::invalidArgumentFailure('Trash is disabled.')->withCategory('FlatTrashPathProvider');
        }

        return Result::successWithString($dir . '/' . $name, '', LogLevel::Debug);
    }
}
