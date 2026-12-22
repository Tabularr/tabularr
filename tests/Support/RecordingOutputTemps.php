<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Models\Result;

/**
 * An {@see OutputTempPathProvider} whose ledger a test reads with each path's source: every path
 * handed out with {@see forSource()} or recorded with {@see recordWritten()}, until it is given back.
 * A path is named `<stem>.<n>.<ext>` in the directory the test names, with `n` counting the paths
 * handed out.
 */
final class RecordingOutputTemps extends OutputTempPathProvider
{
    private int $issued = 0;

    /** @var array<string, string> */
    private array $recorded = [];

    /** @var list<int> The bytes of pieces each path was asked with. */
    public array $pieceBytes = [];

    /**
     * @noinspection PhpMissingParentConstructorInspection
     * Nothing below the ledger is used.
     */
    public function __construct(private readonly string $directory) {}

    #[\Override]
    public function forSource(string $sourcePath, ?string $extension = null, ?array $sizedBy = null, ?int $outputBytes = null, int $pieceBytes = 0): Result
    {
        $this->issued++;
        $this->pieceBytes[] = $pieceBytes;
        $path = $this->directory . '/' . pathinfo($sourcePath, PATHINFO_FILENAME) . '.' . $this->issued . '.' . ltrim($extension ?? pathinfo($sourcePath, PATHINFO_EXTENSION), '.');
        $this->recorded[$path] = $sourcePath;

        return Result::successWithString($path);
    }

    #[\Override]
    public function recordWritten(string $path, string $sourcePath): void
    {
        $this->recorded[$path] = $sourcePath;
    }

    #[\Override]
    public function release(string $path): void
    {
        unset($this->recorded[$path]);
    }

    /** @return array<string, string> each recorded path with its source */
    public function recordedFor(): array
    {
        return $this->recorded;
    }

    /** @param non-empty-list<string> $sourcePaths */
    #[\Override]
    public function forSources(array $sourcePaths, string $extension, int $pieceBytes = 0): Result
    {
        return $this->forSource($sourcePaths[0], $extension, pieceBytes: $pieceBytes);
    }

    #[\Override]
    public function heldPathFor(string $tempPath, string $sourcePath): string
    {
        return dirname($tempPath) . '/held.' . pathinfo($tempPath, PATHINFO_EXTENSION);
    }
}
