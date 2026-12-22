<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\TempFileRegistry;
use App\Core\Files\WaitingFolders;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;

/**
 * A temp-file ledger that records what it was told, without a database.
 *
 * The real registry opens the runtime database in its constructor, which is more than a transfer
 * test needs, and this one does not call it. What FileTransfer asks of the ledger is narrow. A
 * staging file is remembered before a byte is written and forgotten once the file is really
 * gone, so a staging file the filesystem refuses to delete keeps its row and the sweeper can
 * come back to it.
 */
final class FakeTempFileRegistry extends TempFileRegistry
{
    /** @var list<string> */
    public array $remembered = [];

    /** @var list<string> */
    public array $forgotten = [];

    /** @var array<string, string> The file each remembered path was recorded for. */
    public array $sources = [];

    /**
     * @noinspection PhpMissingParentConstructorInspection deliberate: no database here.
     * @param array<string, int> $issued What {@see issuedFor()} answers, as `path => pid`.
     * @param bool $losesFolder Whether the first path it remembers loses its empty folder, as when
     *                          another run that shares the `.tmp/` ends between its making and its use.
     * @param bool $losesFolderAbove Whether the empty folder above it goes with it, as with a share that is gone.
     */
    public function __construct(private readonly array $issued = [], private bool $losesFolder = false, private readonly bool $losesFolderAbove = false) {}

    public function remember(string $path, string $sourcePath): Result
    {
        $this->remembered[] = $path;
        $this->sources[$path] = $sourcePath;
        if ($this->losesFolder) {
            $this->losesFolder = false;
            // The folder goes whole, its `.ignore` file with it, as a share that is gone takes it.
            @unlink(dirname($path) . '/' . WaitingFolders::IGNORE_FILE);
            rmdir(dirname($path));
            if ($this->losesFolderAbove) {
                rmdir(dirname($path, 2));
            }
        }

        return Result::success('remembered');
    }

    public function forget(string $path): Result
    {
        $this->forgotten[] = $path;

        return Result::success('forgotten');
    }

    /** Every name it was told of and not yet to forget belongs to this process, which is alive. */
    public function isAwaitedIn(string $directory): Result
    {
        return Result::successWithBool(array_any(
            array_diff($this->remembered, $this->forgotten),
            static fn(string $path): bool => PathNormalizer::equalsOnDisk(dirname($path), $directory),
        ));
    }

    public function issuedFor(string $sourcePath): Result
    {
        return Result::successWithArray($this->issued);
    }

    public function sourceOf(string $path): Result
    {
        return Result::successWithString($this->sources[$path] ?? '');
    }
}
