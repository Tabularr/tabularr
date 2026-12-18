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

    /**
     * @noinspection PhpMissingParentConstructorInspection
     * Nothing below the ledger is used.
     */
    public function __construct(private readonly string $directory) {}

    #[\Override]
    public function forSource(string $sourcePath, ?string $extension = null, ?array $sizedBy = null, ?int $outputBytes = null): Result
    {
        $this->issued++;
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
}
