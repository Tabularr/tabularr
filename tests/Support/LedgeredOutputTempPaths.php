<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Models\Result;

/**
 * An {@see OutputTempPathProvider} whose ledger a test can read back.
 *
 * {@see OutputTempPaths} answers with a path and forgets the question, which is right for a test
 * about what ffmpeg was asked to do. This one is for the tests whose subject is the bookkeeping.
 * A path is handed out, and something downstream is supposed to give it back when the file is
 * gone. Five of the seven issuers never did, and the only way to notice that in a test is to be
 * able to ask.
 *
 * The real registry is a `runtime.db` table. Standing in for it here keeps the question of
 * whether a path was released separate from the SQL that answers it in production, which
 * `TempFileRegistry`'s own tests cover.
 */
final class LedgeredOutputTempPaths extends OutputTempPathProvider
{
    /** @var array<string, true> */
    private array $outstanding = [];

    /**
     * @noinspection PhpMissingParentConstructorInspection
     * Nothing below the ledger is used.
     */
    public function __construct(private readonly string $path) {}

    #[\Override]
    public function forSource(string $sourcePath, ?string $extension = null, ?array $sizedBy = null, ?int $outputBytes = null, int $pieceBytes = 0): Result
    {
        $this->outstanding[$this->path] = true;

        return Result::successWithString($this->path);
    }

    #[\Override]
    public function recordWritten(string $path, string $sourcePath): void
    {
        $this->outstanding[$path] = true;
    }

    #[\Override]
    public function release(string $path): void
    {
        unset($this->outstanding[$path]);
    }

    /** A held output is named `held.<ext>` beside its temp, and recorded like any issued path. */
    #[\Override]
    public function heldPathFor(string $tempPath, string $sourcePath): string
    {
        $path = dirname($tempPath) . DIRECTORY_SEPARATOR . 'held.' . pathinfo($tempPath, PATHINFO_EXTENSION);
        $this->outstanding[$path] = true;

        return $path;
    }

    /** Whether the ledger still holds a row for `$path`. */
    public function isRecorded(string $path): bool
    {
        return isset($this->outstanding[$path]);
    }

    /** Record a path as outstanding without going through `forSource()`. */
    public function pretendIssued(string $path): void
    {
        $this->outstanding[$path] = true;
    }
}
